<?php

declare(strict_types=1);

namespace RateLimiter\Adapter;

use Predis\Client;
use Predis\PredisException;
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
 * RedisAdapterInterface implementation for the Predis client library.
 *
 * Predis uses transaction()->execute() for MULTI/EXEC blocks.
 * The execute() result is a plain array indexed by command order:
 *   [0] => result of the first command
 *   [1] => result of the second command
 *   ...
 *
 * Unlike php-redis, Predis signals a server error by throwing
 * (Predis\PredisException and its subclasses: ServerException for an error
 * reply, CommunicationException for a dead connection, ClientException for a
 * client-side fault). Every method here translates those into
 * {@see BackendException} so callers can handle a backend outage identically
 * across all four cache backends instead of matching on the concrete client
 * library in use — the original exception stays available via getPrevious().
 *
 * The transaction helpers additionally verify that the expected slot is
 * present in the EXEC reply. A short or aborted reply must not be allowed to
 * fall through to a default of 0: that reads as "no requests recorded", i.e.
 * well under any limit, which would silently disable limiting on exactly the
 * requests where the backend is already misbehaving.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
class PredisAdapter implements RedisAdapterInterface, SlidingLogAdapterInterface
{
    public function __construct(private readonly Client $client)
    {
    }

    /**
     * {@inheritDoc}
     * execute()[0] = ZADD result
     * execute()[1] = ZREMRANGEBYSCORE result
     * execute()[2] = ZREMRANGEBYRANK result
     * execute()[3] = ZCARD result (the count we need)
     * execute()[4] = EXPIRE result.
     */
    #[\Override]
    public function recordAndCount(string $key, float $score, string $member, float $cutoff, int $ttl, int $limit): int
    {
        $result = $this->call(
            'ZADD/ZREMRANGEBYSCORE/ZREMRANGEBYRANK/ZCARD/EXPIRE transaction',
            $key,
            fn (): mixed => $this->client->transaction()
                ->zadd($key, [$member => \sprintf('%.6F', $score)])
                ->zremrangebyscore($key, '-inf', '(' . \sprintf('%.6F', $cutoff))
                ->zremrangebyrank($key, 0, -(SlidingLogCap::keep($limit) + 1))
                ->zcard($key)
                ->expire($key, $ttl)
                ->execute()
        );

        return $this->transactionSlot($result, 3, 'ZCARD', $key);
    }

    #[\Override]
    public function increment(string $key): int
    {
        return (int) $this->call('INCR', $key, fn (): mixed => $this->client->incr($key));
    }

    /**
     * {@inheritDoc}
     * execute()[0] = EXPIRE result (1 = success)
     * execute()[1] = GET result   (the current counter value as a string).
     */
    #[\Override]
    public function expireAndGet(string $key, int $ttl): int
    {
        $result = $this->call(
            'EXPIRE/GET transaction',
            $key,
            fn (): mixed => $this->client->transaction()->expire($key, $ttl)->get($key)->execute()
        );

        return $this->transactionSlot($result, 1, 'GET', $key);
    }

    #[\Override]
    public function get(string $key): int
    {
        // A missing key yields null here, which casts to the 0 the contract
        // asks for. A genuine failure throws instead of reaching this point.
        return (int) $this->call('GET', $key, fn (): mixed => $this->client->get($key));
    }

    #[\Override]
    public function expire(string $key, int $ttl): void
    {
        // EXPIRE ... NX requires Redis >= 7.0; on an older server this raises
        // an error reply, which call() turns into a BackendException rather
        // than leaving the key silently without a TTL forever (see
        // RateLimiterServiceRedis::isLimited() on why that would be a
        // permanent lockout rather than a harmless miss).
        $this->call('EXPIRE ... NX', $key, fn (): mixed => $this->client->expire($key, $ttl, 'NX'));
    }

    #[\Override]
    public function del(string $key): int
    {
        return (int) $this->call('DEL', $key, fn (): mixed => $this->client->del($key));
    }

    #[\Override]
    public function ttl(string $key): int
    {
        return (int) $this->call('TTL', $key, fn (): mixed => $this->client->ttl($key));
    }

    #[\Override]
    public function countSince(string $key, float $cutoff): int
    {
        return (int) $this->call(
            'ZCOUNT',
            $key,
            fn (): mixed => $this->client->zcount($key, '(' . \sprintf('%.6F', $cutoff), '+inf')
        );
    }

    /**
     * Runs $operation, translating any Predis-level failure into the library's
     * own BackendException.
     *
     * @param \Closure(): mixed $command
     *
     * @throws BackendException
     */
    private function call(string $operation, string $key, \Closure $command): mixed
    {
        try {
            return $command();
        } catch (PredisException $predisException) {
            throw new BackendException(\sprintf('Redis %s failed for key "%s": %s', $operation, $key, $predisException->getMessage()), 0, $predisException);
        }
    }

    /**
     * Reads slot $index out of an EXEC reply, failing closed if the reply is
     * not the array of results a completed transaction always produces.
     *
     * @throws BackendException
     */
    private function transactionSlot(mixed $result, int $index, string $command, string $key): int
    {
        if (!\is_array($result) || !isset($result[$index])) {
            throw new BackendException(\sprintf('Redis transaction for key "%s" returned no %s result: the transaction did not complete', $key, $command));
        }

        return (int) $result[$index];
    }
}
