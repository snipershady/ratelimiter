<?php

declare(strict_types=1);

namespace RateLimiter\Tests\Integration;

use RateLimiter\Enum\CacheEnum;
use RateLimiter\Exception\BackendException;
use RateLimiter\Tests\Integration\Contract\AbstractRedisFamilyContractTestCase;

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
 * Integration tests for the PHP_REDIS backend (php-redis native extension).
 * Shared behaviour is inherited from AbstractRedisFamilyContractTestCase /
 * AbstractRateLimiterContractTestCase; only the WRONGTYPE fail-closed tests below
 * are specific to php-redis, since \Redis::incr()/get() return false on a
 * backend error instead of throwing like Predis does for the same condition.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 *
 * @example ./vendor/bin/phpunit tests/Integration/PhpRedisRateLimiterTest.php
 */
final class PhpRedisRateLimiterTest extends AbstractRedisFamilyContractTestCase
{
    #[\Override]
    protected function connect(): \Redis
    {
        $redis = new \Redis();
        $redis->pconnect(
            $this->servername,
            $this->port,
            2,
            'persistent_id_rl_test'
        );

        return $redis;
    }

    #[\Override]
    protected function cacheEnum(): CacheEnum
    {
        return CacheEnum::PHP_REDIS;
    }

    // -------------------------------------------------------------------------
    // Backend failure handling — specific to php-redis
    // -------------------------------------------------------------------------

    /**
     * Regression test for PhpRedisAdapter::increment(): \Redis::incr() returns
     * false (not an exception) on a WRONGTYPE error, instead of throwing like
     * Predis does for the same condition. Before the fix, that false was
     * silently cast to 0 and treated as "first request ever", letting traffic
     * through unlimited (fail-open). A rate limiter is a security control, so
     * a real backend error must now fail closed by throwing instead.
     */
    public function testPhpRedisFailsClosedOnWrongTypeIncrement(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('wrongtype');

        // A list value makes INCR fail with WRONGTYPE instead of a numeric result.
        $this->redis->rPush($this->physicalKey($key), 'not_a_counter');

        $this->expectException(\RuntimeException::class);
        $limiter->isLimited($key, 5, 60);
    }

    /**
     * The violation counter must fail closed too. Left to return a fabricated
     * 0, a poisoned counter would read as "no violations yet" on every call
     * and the ban could never accumulate towards its threshold — silently
     * disabling the feature for that client.
     */
    public function testPhpRedisFailsClosedOnWrongTypeViolationCounter(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('wrongtype_ban');

        // A list value makes the counter's INCR fail with WRONGTYPE instead of
        // returning a number.
        $this->redis->rPush($this->physicalViolationKey($key), 'not_a_counter');

        // limit=0 so the very first request is a violation: the violation
        // counter is only touched once the rate limit is actually exceeded, so
        // a request that stays under it would never reach the poisoned key.
        $this->expectException(BackendException::class);
        $limiter->isLimitedWithBan($key, 0, 60, 3, 30, 120, clientIp: null);
    }

    /**
     * The lockout marker is read on EVERY isLimitedWithBan() call, before the
     * rate counter is even consulted, which makes it the most damaging place
     * for a fail-open: reporting "no marker" on a backend error reads as "this
     * client is not banned", handing a banned client its access back precisely
     * while the infrastructure is misbehaving.
     */
    public function testPhpRedisFailsClosedOnWrongTypeBanMarker(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('wrongtype_marker');

        $this->redis->rPush($this->physicalBanKey($key), 'not_a_marker');

        $this->expectException(BackendException::class);
        $limiter->isLimitedWithBan($key, 5, 60, 3, 30, 120, clientIp: null);
    }
}
