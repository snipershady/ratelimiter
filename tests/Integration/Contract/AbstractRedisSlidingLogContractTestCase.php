<?php

declare(strict_types=1);

namespace RateLimiter\Tests\Integration\Contract;

use RateLimiter\Enum\AlgorithmEnum;
use RateLimiter\Enum\CacheEnum;
use RateLimiter\Service\AbstractRateLimiterService;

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
 * Shared contract for the two Redis backends with AlgorithmEnum::SLIDING_WINDOW
 * (RateLimiterServiceRedisSlidingWindow) — an exact sliding-window log, not
 * the two-bucket approximation used by Memcached/APCu (see
 * AbstractSlidingWindowCounterContractTestCase for that one). Ban-lifecycle
 * behaviour is identical to RateLimiterServiceRedis (same RedisBanTrait), and
 * the sliding log's own EXPIRE is refreshed unconditionally on every call
 * (see SlidingLogAdapterInterface::recordAndCount()), so ttl() introspection
 * is just as reliable here as for the fixed-window Redis contract.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
abstract class AbstractRedisSlidingLogContractTestCase extends AbstractRateLimiterContractTestCase
{
    protected object $redis;

    abstract protected function connect(): object;

    abstract protected function cacheEnum(): CacheEnum;

    protected function setUp(): void
    {
        parent::setUp();
        $this->redis = $this->connect();
        $this->redis->flushall();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->redis->flushall();
    }

    #[\Override]
    protected function makeLimiter(): AbstractRateLimiterService
    {
        return AbstractRateLimiterService::factory($this->cacheEnum(), $this->redis, AlgorithmEnum::SLIDING_WINDOW);
    }

    /**
     * Contrast with AbstractSlidingWindowCounterContractTestCase's
     * testBoundaryIsSmoothedNotHardReset(): the exact log has no
     * approximation to smooth — once every timestamp from the previous
     * period has fallen outside the trailing $ttl-second window, it stops
     * counting immediately, with no residual weight at all.
     */
    public function testBoundaryHasNoResidualWeight(): void
    {
        $limit = 3;
        $ttl = 3;
        $key = $this->uniqueKey();
        $limiter = $this->makeLimiter();

        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));
        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));
        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));

        sleep($ttl + 1); // every previous timestamp is now outside the window

        $this->assertFalse($limiter->isLimited($key, $limit, $ttl)); // fully free, no smoothing
    }

    /**
     * The sliding log stores one sorted-set member per request, and a blocked
     * request is recorded just like an allowed one — while also refreshing the
     * key's EXPIRE, so a client that keeps knocking keeps the key alive
     * indefinitely. Uncapped, that is unbounded memory growth driven purely by
     * attacker traffic: a single key reached 20k members / ~3 MB before this
     * cap existed, and would have kept going.
     *
     * The trim keeps the $limit + 1 newest members, which is the smallest
     * number that still separates "at the limit" from "over it" — so the
     * answer stays exact while storage stops tracking traffic volume.
     */
    public function testSlidingLogMemoryIsCappedUnderSustainedLoad(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('flood');
        $limit = 5;
        $ttl = 60; // long enough that nothing ages out by score during the test

        for ($i = 0; $i < 500; ++$i) {
            $limiter->isLimited($key, $limit, $ttl);
        }

        $this->assertSame($limit + 1, $this->redis->zcard($this->physicalKey($key)));
    }

    /**
     * The cap must not cost accuracy at the boundary it is closest to: a key
     * sitting at exactly $limit requests is still under the limit, and the
     * very next request is over it.
     */
    public function testCapPreservesTheExactLimitBoundary(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('capboundary');
        $limit = 3;
        $ttl = 60;

        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));
        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));
        $this->assertFalse($limiter->isLimited($key, $limit, $ttl)); // exactly at the limit
        $this->assertTrue($limiter->isLimited($key, $limit, $ttl));  // over it
    }

    public function testLimitOneAgainTtlExpire(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey();
        $limit = 1;
        $ttl = 20;
        $sleep = 2;

        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));
        $this->assertSame($ttl, $this->redis->ttl($this->physicalKey($key)));

        sleep($sleep);
        $this->assertTrue($limiter->isLimited($key, $limit, $ttl));
        $this->assertSame($ttl, $this->redis->ttl($this->physicalKey($key))); // EXPIRE is refreshed on every call, unlike the fixed window
    }
}
