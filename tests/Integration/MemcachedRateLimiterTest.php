<?php

declare(strict_types=1);

namespace RateLimiter\Tests\Integration;

use RateLimiter\Enum\CacheEnum;
use RateLimiter\Service\AbstractRateLimiterService;
use RateLimiter\Tests\Integration\Contract\AbstractRateLimiterContractTestCase;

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
 * Integration tests for the Memcached backend (php-memcached native
 * extension). Requires a Memcached server reachable at memcache-server:11211.
 *
 * TTL-expiration, limit-counting, clear-nonexistent-key and the whole ban
 * lifecycle are inherited from AbstractRateLimiterContractTestCase. The ban
 * tests used to be duplicated here because each backend needed its own way of
 * proving which TTL had been applied to the rate key — Memcached exposes no
 * remaining TTL at all, unlike Redis's ttl() or APCu's creation-time
 * apcu_key_info(). A ban no longer touches the rate key's TTL, so there is
 * nothing backend-specific left to assert and one shared test covers all four.
 *
 * What stays here is genuinely Memcached-only: fail-closed handling and the
 * 30-day exptime threshold.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 *
 * @example ./vendor/bin/phpunit tests/Integration/MemcachedRateLimiterTest.php
 */
final class MemcachedRateLimiterTest extends AbstractRateLimiterContractTestCase
{
    private \Memcached $memcached;

    /**
     * Skips the entire suite (with markTestSkipped) when the memcached
     * extension is missing or the server is unreachable. Does NOT call
     * parent::setUpBeforeClass() to avoid the APCu check that is irrelevant
     * for a Memcached-only test class.
     */
    #[\Override]
    public static function setUpBeforeClass(): void
    {
        set_error_handler(static function (int $errno, string $errstr, string $errfile, int $errline): false {
            if (0 === error_reporting()) {
                return false;
            }
            throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
        });

        if (!\extension_loaded('memcached')) {
            self::markTestSkipped('The memcached extension is not available.');
        }

        $memcached = new \Memcached();
        $memcached->addServer('memcache-server', 11211);

        $versions = $memcached->getVersion();

        if (false === $versions || \in_array(needle: false, haystack: $versions, strict: true)) {
            self::markTestSkipped('Cannot connect to Memcached at memcache-server:11211.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->memcached = new \Memcached('rl_test');
        if (!$this->memcached->getServerList()) {
            $this->memcached->addServer('memcache-server', 11211);
        }
        $this->memcached->flush();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->memcached->flush();
    }

    #[\Override]
    protected function makeLimiter(): AbstractRateLimiterService
    {
        return AbstractRateLimiterService::factory(CacheEnum::MEMCACHED, $this->memcached);
    }

    /**
     * Like APCu, Memcached has no type system to object to a key collision the
     * way Redis's WRONGTYPE does, so an unnamespaced limiter would increment
     * the application's own value in place and read a meaningless count back
     * out — corrupting data with no error anywhere.
     */
    public function testApplicationKeyOfTheSameNameIsUntouched(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('collision');

        $this->memcached->set($key, 'application value', 60);

        $this->assertFalse($limiter->isLimited($key, 5, 60));
        $this->assertTrue($limiter->clearRateLimitedKey($key));

        $this->assertSame('application value', $this->memcached->get($key));
    }

    // -------------------------------------------------------------------------
    // Backend failure handling — specific to Memcached
    // -------------------------------------------------------------------------

    /**
     * Regression test for atomicIncrement(): before the fix, a genuine
     * Memcached backend error (as opposed to a simple cache miss) was
     * indistinguishable from "key doesn't exist yet" and silently treated as
     * the first-ever request, letting traffic through unlimited (fail-open).
     * A rate limiter is a security control, so a real backend error must now
     * fail closed by throwing instead.
     */
    public function testMemcachedFailsClosedOnBackendError(): void
    {
        $memcached = new \Memcached('rl_test_unreachable_' . microtime(as_float: true));
        // Tight timeouts so the test fails fast instead of hanging.
        $memcached->setOption(\Memcached::OPT_CONNECT_TIMEOUT, 200);
        $memcached->setOption(\Memcached::OPT_SEND_TIMEOUT, 200000);
        $memcached->setOption(\Memcached::OPT_RECV_TIMEOUT, 200000);
        $memcached->setOption(\Memcached::OPT_POLL_TIMEOUT, 200);
        $memcached->addServer('127.0.0.1', 19999); // nothing listens here

        $limiter = AbstractRateLimiterService::factory(CacheEnum::MEMCACHED, $memcached);

        $this->expectException(\RuntimeException::class);
        $limiter->isLimited($this->uniqueKey('unreachable'), 5, 60);
    }

    /**
     * Regression test for normalizeTtl(): Memcached's protocol treats an
     * exptime greater than 30 days (2,592,000s) as an absolute Unix timestamp
     * rather than a relative offset. Before the fix, a TTL just over that
     * threshold was silently reinterpreted as a moment already in the past
     * (1970-01-30 UTC), so the key was effectively never actually stored.
     */
    public function testMemcachedTtlAboveThirtyDaysIsNormalized(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('ttl30d');
        $overThirtyDays = 2_592_001; // 30 days + 1 second

        $limiter->isLimited($key, 5, $overThirtyDays);

        // The key must actually persist with a real future expiry instead of
        // being dropped/never stored.
        $this->assertSame(1, (int) $this->memcached->get($this->physicalKey($key)));
    }
}
