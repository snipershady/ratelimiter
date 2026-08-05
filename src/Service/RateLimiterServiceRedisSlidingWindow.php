<?php

declare(strict_types=1);

namespace RateLimiter\Service;

use RateLimiter\Adapter\RedisAdapterInterface;
use RateLimiter\Adapter\SlidingLogAdapterInterface;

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
 * Redis-backed sliding-window-log rate limiter: every request's timestamp is
 * recorded in a per-key sorted set (ZSET), timestamps older than $ttl seconds
 * are evicted on every call, and the remaining cardinality is the exact
 * count of requests within the trailing $ttl-second window. Unlike the fixed
 * window, there is no boundary-burst effect (up to 2x $limit requests
 * passing across a single window boundary) — at the cost of one ZSET entry
 * per request instead of a single integer.
 *
 * Works with both the Predis library and the php-redis native extension via
 * the RedisAdapterInterface (ban counter) and SlidingLogAdapterInterface
 * (sliding log) abstractions — PredisAdapter and PhpRedisAdapter both
 * implement both. The correct adapter is injected by
 * AbstractRateLimiterService::factory(), so callers never need to
 * instantiate this class directly.
 *
 * The ban bookkeeping (isLimitedWithBan()'s violation counter and lockout
 * marker) intentionally stays fixed-window, identical to
 * RateLimiterServiceRedis — see RedisBanTrait.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
class RateLimiterServiceRedisSlidingWindow extends AbstractRateLimiterService
{
    use RedisBanTrait;

    /**
     * Distinguishes this PHP process from every other one writing to the same
     * Redis key, drawn once per process rather than once per request.
     */
    private static ?string $processSeed = null;

    /**
     * Distinguishes requests within this process, since two of them can share
     * a microsecond.
     */
    private static int $memberSequence = 0;

    public function __construct(private readonly RedisAdapterInterface&SlidingLogAdapterInterface $adapter, string $keyPrefix = self::DEFAULT_KEY_PREFIX)
    {
        parent::__construct($keyPrefix);
    }

    /**
     * The per-process half of a ZSET member's uniqueness.
     *
     * Members previously carried 8 fresh random bytes each, which is a CSPRNG
     * call on the hot path for a value that needs to be unique, not
     * unpredictable — nobody can enumerate these, they live inside a sorted
     * set the caller never sees. Drawing the random part once per process and
     * pairing it with a per-process counter gives the same guarantee: a
     * collision would need two processes to draw the same 8 bytes AND reach
     * the same sequence number AND land on the same microsecond.
     *
     * The saving is small next to a Redis round trip. The robustness is the
     * better reason: random_bytes() throws when the system entropy source is
     * unavailable, and this turns "every request fails" into "process startup
     * fails".
     */
    private function processSeed(): string
    {
        return self::$processSeed ??= bin2hex(random_bytes(8));
    }

    /**
     * {@inheritDoc}
     *
     * $now/$cutoff use microtime(true) (seconds with microsecond precision)
     * rather than time(), so two requests within the same second are still
     * ordered/evicted correctly against a precise cutoff — time()'s
     * whole-second resolution would quantize the window boundary, defeating
     * the point of an exact sliding log. $member is unique per call (not
     * just $now) so two requests scored at the same instant don't collide
     * into a single ZSET entry and undercount.
     *
     * $limit is forwarded to the adapter as well as being compared against
     * here: it is what bounds the log's memory, capping the stored set at
     * $limit + 1 entries instead of letting it grow once per request for as
     * long as a client keeps knocking (see
     * SlidingLogAdapterInterface::recordAndCount()). The returned count is
     * saturated at that cap, which leaves this comparison exact.
     */
    #[\Override]
    public function isLimited(string $key, int $limit, int $ttl): bool
    {
        $this->checkIsLimitedArguments($key, $limit, $ttl);

        $now = microtime(as_float: true);
        $cutoff = $now - $ttl;
        $member = \sprintf('%.6F:%s:%d', $now, $this->processSeed(), ++self::$memberSequence);

        $count = $this->adapter->recordAndCount($this->cacheKey($key), $now, $member, $cutoff, $ttl, $limit);

        return $count > $limit;
    }

    /**
     * {@inheritDoc}
     * Counts the entries still inside the trailing window without recording
     * one, so peek() never consumes the quota it is reporting on.
     */
    #[\Override]
    protected function peekUsage(string $key, int $ttl): int
    {
        return $this->adapter->countSince($this->cacheKey($key), microtime(as_float: true) - $ttl);
    }

    /**
     * {@inheritDoc}
     * An upper bound, and deliberately so. A sliding log frees quota gradually
     * as individual timestamps age out, so the exact answer is "when the
     * OLDEST in-window entry expires" — which would need a separate ZRANGE
     * with scores. The key's own TTL is refreshed to $ttl on every recorded
     * request, so it is never shorter than that exact answer, and over-stating
     * Retry-After is the safe direction.
     */
    #[\Override]
    protected function peekResetSeconds(string $key, int $ttl): int
    {
        $remaining = $this->adapter->ttl($this->cacheKey($key));

        return $remaining > 0 ? $remaining : $ttl;
    }

    #[\Override]
    public function clearRateLimitedKey(string $key): bool
    {
        $this->checkKey($key);

        return (bool) $this->adapter->del($this->cacheKey($key));
    }
}
