<?php

declare(strict_types=1);

namespace RateLimiter\Tests\Integration\Contract;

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
 * Shared contract for the two Redis backends (Predis and php-redis). Unlike
 * APCu and Memcached, both expose the applied TTL directly via TTL/ttl(),
 * with identical semantics (remaining seconds) — so, unlike
 * AbstractRateLimiterContractTestCase's parent-level tests, the ban-lifecycle and
 * numeric-TTL assertions here can be shared verbatim between the two
 * backends instead of hand-duplicated. Before this contract existed, the
 * Predis and php-redis test files carried near-identical copies of every one
 * of these tests, and it had already caused real drift: the violation-counter
 * self-heal regression test only existed for Predis, silently leaving the
 * same php-redis code path unverified.
 *
 * $redis is intentionally untyped (object): Predis\Client and \Redis share
 * no common interface for ttl()/incr()/flushall(), but both expose them with
 * compatible call signatures, so calling through a loosely-typed property
 * here is simpler than introducing a test-only adapter for it.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
abstract class AbstractRedisFamilyContractTestCase extends AbstractRateLimiterContractTestCase
{
    protected object $redis;

    abstract protected function connect(): object;

    abstract protected function cacheEnum(): CacheEnum;

    protected function setUp(): void
    {
        parent::setUp();
        $this->redis = $this->connect();
        $this->redis->flushall();
        apcu_clear_cache();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->redis->flushall();
        apcu_clear_cache();
    }

    #[\Override]
    protected function makeLimiter(): AbstractRateLimiterService
    {
        return AbstractRateLimiterService::factory($this->cacheEnum(), $this->redis);
    }

    // -------------------------------------------------------------------------
    // isLimited() — numeric TTL assertions
    // -------------------------------------------------------------------------

    public function testLimitOne(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey();
        $limit = 1;
        $ttl = 3;
        $countFalse = 0;
        $countTrue = 0;
        $attempts = 5;

        for ($i = 0; $i < $attempts; ++$i) {
            $result = $limiter->isLimited($key, $limit, $ttl);
            $countFalse = false === $result ? $countFalse + 1 : $countFalse;
            $countTrue = $result ? $countTrue + 1 : $countTrue;
        }

        $this->assertSame($limit, $countFalse);
        $this->assertSame($attempts - $limit, $countTrue);
    }

    public function testLimitOneAgain(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey();
        $limit = 1;
        $ttl = 2;

        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));
        $this->assertTrue($limiter->isLimited($key, $limit, $ttl));

        sleep($ttl + 1);

        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));
        $this->assertTrue($limiter->isLimited($key, $limit, $ttl));
    }

    /**
     * The limiter shares a Redis database with the rest of the application, so
     * a $key that collides with an application key must be a non-event. Redis
     * is where the collision is loudest — INCR against a hash aborts the whole
     * request with WRONGTYPE — which also makes it the clearest place to prove
     * the namespace actually separates the two.
     */
    public function testApplicationKeyOfTheSameNameIsUntouched(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('collision');

        // Whatever the application already keeps under that exact name.
        $this->redis->hset($key, 'field', 'application value');

        $this->assertFalse($limiter->isLimited($key, 5, 60));
        $this->assertTrue($limiter->clearRateLimitedKey($key));

        // Neither the counting nor the clearing may have reached it.
        $this->assertSame('application value', $this->redis->hget($key, 'field'));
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
        $this->assertSame($ttl - $sleep, $this->redis->ttl($this->physicalKey($key)));
    }

    public function testLimitOneAgainTtlExpireFiveSeconds(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey();
        $limit = 1;
        $ttl = 20;
        $sleep = 5;

        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));
        $this->assertSame($ttl, $this->redis->ttl($this->physicalKey($key)));

        sleep($sleep);
        $this->assertTrue($limiter->isLimited($key, $limit, $ttl));
        $this->assertSame($ttl - $sleep, $this->redis->ttl($this->physicalKey($key)));
    }

    /**
     * Overrides the behavioural-only version in AbstractRateLimiterContractTestCase
     * with one that also asserts the numeric remaining TTL, since both Redis
     * backends expose it identically via TTL/ttl().
     */
    #[\Override]
    public function testLimitAndDeleteKey(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey();
        $limit = 1;
        $ttl = 60;
        $sleep = 5;

        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));
        $this->assertSame($ttl, $this->redis->ttl($this->physicalKey($key)));

        sleep($sleep);
        $this->assertTrue($limiter->isLimited($key, $limit, $ttl));
        $this->assertSame($ttl - $sleep, $this->redis->ttl($this->physicalKey($key)));

        $limiter->clearRateLimitedKey($key);

        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));
        $this->assertTrue($limiter->isLimited($key, $limit, $ttl));
    }

    /**
     * Regression test for isLimited(): before the fix, only the very first
     * request in a window (count <= 1) ever called expire(), via the
     * expireAndGet() transaction. If that first request's process crashed
     * between INCR and expireAndGet(), the key was left incremented but with
     * no TTL at all, permanently stuck above $limit forever. isLimited() now
     * also calls expire() with EXPIRE ... NX on every subsequent request,
     * healing a key a prior crash left without a TTL.
     */
    public function testMainCounterSelfHealsMissingTtl(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('selfheal_main');

        // Simulate a crash that incremented the counter but never reached
        // the expireAndGet() call: the key exists with no TTL at all.
        $this->redis->incr($this->physicalKey($key));
        $this->assertSame(-1, $this->redis->ttl($this->physicalKey($key))); // -1 = key exists, no TTL

        $limit = 5;
        $ttl = 30;

        $limiter->isLimited($key, $limit, $ttl);

        // The counter must now be self-healed with a real TTL instead of living forever.
        $this->assertGreaterThan(0, $this->redis->ttl($this->physicalKey($key)));
    }

    /**
     * Detailed step-by-step verification of the ban state transitions.
     */

    /**
     * Regression test for recordViolation(): before the fix, the violation
     * counter's increment and expire were two separate, unbatched Redis
     * calls. A crash between them left the counter live forever with no TTL,
     * permanently stuck above maxAttempts. recordViolation() now calls
     * expire() with EXPIRE ... NX, which only binds a TTL if the key doesn't
     * already have one — so any later violation "heals" a counter a prior
     * crash left without a TTL.
     */
    public function testViolationCounterSelfHealsMissingTtl(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('selfheal_violation');
        $violationCountKey = $this->physicalViolationKey($key);

        // Simulate a crash that incremented the violation counter but never
        // reached the expire() call: the key exists with no TTL at all.
        $this->redis->incr($violationCountKey);
        $this->assertSame(-1, $this->redis->ttl($violationCountKey)); // -1 = key exists, no TTL

        $limit = 1;
        $maxAttempts = 5; // high enough that these violations alone won't trigger a ban
        $ttl = 60;
        $banTimeFrame = 30;
        $banTtl = 120;

        $limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, clientIp: null); // not limited
        $limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, clientIp: null); // limited -> records a violation

        // The counter must now be self-healed with a real TTL instead of living forever.
        $this->assertGreaterThan(0, $this->redis->ttl($violationCountKey));
    }
}
