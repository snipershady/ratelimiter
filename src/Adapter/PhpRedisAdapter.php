<?php

declare(strict_types=1);

namespace RateLimiter\Adapter;

use RateLimiter\Exception\BackendException;

/*
 * Copyright (C) 2022 Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

/**
 * RedisAdapterInterface implementation for the php-redis native extension.
 *
 * php-redis uses multi()->exec() for MULTI/EXEC blocks.
 * The exec() result is a plain array indexed by command order:
 *   [0] => result of the first command
 *   [1] => result of the second command
 *   ...
 *
 * Unlike Predis, php-redis does not throw on a server error reply (e.g.
 * WRONGTYPE when $key already holds a non-numeric value): the failing call
 * simply returns false, with details available via getLastError(). Every
 * method below must therefore check for that false explicitly and fail
 * closed (throw {@see BackendException}) instead of letting
 * `(int) false === 0` be silently mistaken for a legitimate zero count — a
 * rate limiter that goes quiet on a backend error stops limiting instead of
 * blocking traffic. No method here is exempt: the write-only ones
 * (expire(), del()) have no return value a caller could sanity-check
 * downstream, so a swallowed failure there is invisible until it manifests
 * as a stuck key or a ban that would not lift.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
class PhpRedisAdapter implements RedisAdapterInterface, SlidingLogAdapterInterface
{
    public function __construct(private readonly \Redis $client)
    {
    }

    /**
     * {@inheritDoc}
     * exec()[0] = ZADD result
     * exec()[1] = ZREMRANGEBYSCORE result
     * exec()[2] = ZREMRANGEBYRANK result
     * exec()[3] = ZCARD result (the count we need)
     * exec()[4] = EXPIRE result.
     *
     * The ZSET is guaranteed to exist here (ZADD just created/bumped it, and
     * the rank trim always leaves at least that member behind), so a false
     * ZCARD result inside the transaction cannot be a legitimate empty-set
     * reading (that would be 0, not false) and always indicates a genuine
     * backend error.
     */
    #[\Override]
    public function recordAndCount(string $key, float $score, string $member, float $cutoff, int $ttl, int $limit): int
    {
        $this->client->clearLastError();
        $result = $this->client->multi()
            ->zAdd($key, $score, $member)
            ->zRemRangeByScore($key, '-inf', '(' . \sprintf('%.6F', $cutoff))
            ->zRemRangeByRank($key, 0, -(SlidingLogCap::keep($limit) + 1))
            ->zCard($key)
            ->expire($key, $ttl)
            ->exec();

        if (false === $result || false === ($result[3] ?? false)) {
            throw $this->failure('ZADD/ZREMRANGEBYSCORE/ZREMRANGEBYRANK/ZCARD/EXPIRE transaction', $key);
        }

        return (int) $result[3];
    }

    #[\Override]
    public function increment(string $key): int
    {
        $this->client->clearLastError();
        $result = $this->client->incr($key);

        // INCR has no legitimate false outcome (a missing key is created at
        // 1), so any false here is a genuine backend error.
        if (false === $result) {
            throw $this->failure('INCR', $key);
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     * exec()[0] = EXPIRE result (1 = success)
     * exec()[1] = GET result   (the current counter value as a string).
     *
     * Only called right after increment() just created/bumped $key, so the
     * key is guaranteed to exist here: a false GET result inside the
     * transaction cannot be a legitimate miss and always indicates an error.
     */
    #[\Override]
    public function expireAndGet(string $key, int $ttl): int
    {
        $this->client->clearLastError();
        $result = $this->client->multi()->expire($key, $ttl)->get($key)->exec();

        if (false === $result || false === ($result[1] ?? false)) {
            throw $this->failure('EXPIRE/GET transaction', $key);
        }

        return (int) $result[1];
    }

    /**
     * {@inheritDoc}
     * A false result from GET is ambiguous by itself: php-redis returns it
     * both for a legitimate cache miss (key doesn't exist yet, no error) and
     * for a genuine backend error (e.g. WRONGTYPE). getLastError() is what
     * disambiguates the two: it is set only in the error case.
     */
    #[\Override]
    public function get(string $key): int
    {
        $this->client->clearLastError();
        $result = $this->client->get($key);

        if (false === $result && null !== $this->client->getLastError()) {
            throw $this->failure('GET', $key);
        }

        return (int) $result;
    }

    /**
     * {@inheritDoc}
     * A false result is ambiguous here, in the same way it is for get():
     * php-redis maps EXPIRE's integer 0 reply onto false, and that 0 is the
     * ordinary outcome of the NX flag on every request after the first one of
     * a window (the key already carries a TTL, so there is nothing to do).
     * Treating every false as a failure would therefore throw on almost every
     * request. getLastError() is again what separates the two: it is only
     * populated when the server actually replied with an error.
     *
     * The error case must not stay silent, though. This call is the
     * self-healing step RateLimiterServiceRedis::isLimited() relies on to bind
     * a TTL to a counter that somehow lost one, and the most likely error here
     * is a Redis older than 7.0 rejecting the NX flag outright — on which
     * every counter would go without a TTL, never expire, and stay
     * permanently above $limit, locking out legitimate traffic for that key
     * forever.
     */
    #[\Override]
    public function expire(string $key, int $ttl): void
    {
        $this->client->clearLastError();
        $result = $this->client->expire($key, $ttl, 'NX');

        if (false === $result && null !== $this->client->getLastError()) {
            throw $this->failure('EXPIRE ... NX', $key);
        }
    }

    /**
     * {@inheritDoc}
     * DEL returns the number of keys removed, 0 for a key that was not there.
     * false is therefore always an error, never "nothing to delete" — and
     * casting it to that 0 would make clearBan()/clearRateLimitedKey() report
     * a clean "nothing was banned" while the ban is in fact still in place.
     */
    #[\Override]
    public function del(string $key): int
    {
        $this->client->clearLastError();
        $result = $this->client->del($key);

        if (false === $result) {
            throw $this->failure('DEL', $key);
        }

        return (int) $result;
    }

    /**
     * {@inheritDoc}
     * TTL answers with an integer for every key, including the -1/-2 sentinels,
     * so false is unambiguously an error.
     */
    #[\Override]
    public function ttl(string $key): int
    {
        $this->client->clearLastError();
        $result = $this->client->ttl($key);

        if (false === $result) {
            throw $this->failure('TTL', $key);
        }

        return (int) $result;
    }

    /**
     * {@inheritDoc}
     * ZCOUNT answers 0 for a missing key, so false is unambiguously an error.
     */
    #[\Override]
    public function countSince(string $key, float $cutoff): int
    {
        $this->client->clearLastError();
        $result = $this->client->zCount($key, '(' . \sprintf('%.6F', $cutoff), '+inf');

        if (false === $result) {
            throw $this->failure('ZCOUNT', $key);
        }

        return (int) $result;
    }

    private function failure(string $operation, string $key): BackendException
    {
        return new BackendException(\sprintf(
            'Redis %s failed for key "%s": %s',
            $operation,
            $key,
            $this->client->getLastError() ?? 'unknown error',
        ));
    }
}
