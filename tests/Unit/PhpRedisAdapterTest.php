<?php

declare(strict_types=1);

namespace RateLimiter\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RateLimiter\Adapter\PhpRedisAdapter;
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
 * Unit tests for PhpRedisAdapter in isolation, against a mocked \Redis client.
 * A pure unit test suite: no live Redis server is needed, and it runs in
 * milliseconds instead of the multi-second sleeps required by the integration
 * suite (RateLimitPhpRedisTest / RateLimitPhpRedisBanTest).
 *
 * It exists specifically to reach failure branches that a real, healthy,
 * single-process Redis server essentially never produces on demand — e.g. the
 * EXPIRE/GET transaction itself failing outright (as opposed to a WRONGTYPE
 * reply inside it), which requires the connection to drop mid-MULTI/EXEC.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 *
 * @example ./vendor/bin/phpunit tests/Unit/PhpRedisAdapterTest.php
 */
final class PhpRedisAdapterTest extends TestCase
{
    public function testIncrementReturnsIncrementedValue(): void
    {
        $redis = $this->createMock(\Redis::class);
        $redis->expects($this->once())->method('clearLastError');
        $redis->expects($this->once())->method('incr')->with('key')->willReturn(3);

        $adapter = new PhpRedisAdapter($redis);

        $this->assertSame(3, $adapter->increment('key'));
    }

    /**
     * \Redis::incr() has no legitimate false outcome (a missing key is
     * created at 1), so any false return is a genuine backend error and must
     * fail closed rather than being cast to 0.
     */
    public function testIncrementThrowsOnBackendError(): void
    {
        $redis = $this->createStub(\Redis::class);
        $redis->method('incr')->willReturn(false);
        $redis->method('getLastError')->willReturn('WRONGTYPE Operation against a key holding the wrong kind of value');

        $adapter = new PhpRedisAdapter($redis);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Redis INCR failed for key "key"');
        $adapter->increment('key');
    }

    public function testExpireAndGetReturnsCurrentValue(): void
    {
        $redis = $this->createStub(\Redis::class);
        $redis->method('multi')->willReturnSelf();
        $redis->method('expire')->willReturnSelf();
        $redis->method('get')->willReturnSelf();
        $redis->method('exec')->willReturn([true, '4']);

        $adapter = new PhpRedisAdapter($redis);

        $this->assertSame(4, $adapter->expireAndGet('key', 30));
    }

    /**
     * Regression coverage: the EXPIRE/GET transaction itself failing (exec()
     * returning false, e.g. a dropped connection mid-MULTI/EXEC) must fail
     * closed. This branch is not reachable through the integration suite
     * against a healthy live server.
     */
    public function testExpireAndGetThrowsWhenTransactionFails(): void
    {
        $redis = $this->createStub(\Redis::class);
        $redis->method('multi')->willReturnSelf();
        $redis->method('expire')->willReturnSelf();
        $redis->method('get')->willReturnSelf();
        $redis->method('exec')->willReturn(false);
        $redis->method('getLastError')->willReturn('connection lost');

        $adapter = new PhpRedisAdapter($redis);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Redis EXPIRE/GET transaction failed for key "key"');
        $adapter->expireAndGet('key', 30);
    }

    /**
     * The key is guaranteed to exist at this point (increment() just
     * created/bumped it), so a false GET result inside the transaction can
     * only be a genuine error, never a legitimate miss.
     */
    public function testExpireAndGetThrowsWhenGetResultIsFalse(): void
    {
        $redis = $this->createStub(\Redis::class);
        $redis->method('multi')->willReturnSelf();
        $redis->method('expire')->willReturnSelf();
        $redis->method('get')->willReturnSelf();
        $redis->method('exec')->willReturn([true, false]);
        $redis->method('getLastError')->willReturn('WRONGTYPE ...');

        $adapter = new PhpRedisAdapter($redis);

        $this->expectException(\RuntimeException::class);
        $adapter->expireAndGet('key', 30);
    }

    public function testGetReturnsZeroOnLegitimateCacheMiss(): void
    {
        $redis = $this->createStub(\Redis::class);
        $redis->method('get')->willReturn(false);
        $redis->method('getLastError')->willReturn(null);

        $adapter = new PhpRedisAdapter($redis);

        $this->assertSame(0, $adapter->get('missing'));
    }

    public function testGetReturnsValueOnHit(): void
    {
        $redis = $this->createStub(\Redis::class);
        $redis->method('get')->willReturn('7');

        $adapter = new PhpRedisAdapter($redis);

        $this->assertSame(7, $adapter->get('key'));
    }

    /**
     * A false GET result is ambiguous by itself (miss vs. WRONGTYPE); only
     * getLastError() disambiguates. This must fail closed, not be silently
     * treated as a count of 0.
     */
    public function testGetThrowsOnGenuineBackendError(): void
    {
        $redis = $this->createStub(\Redis::class);
        $redis->method('get')->willReturn(false);
        $redis->method('getLastError')->willReturn('WRONGTYPE Operation against a key holding the wrong kind of value');

        $adapter = new PhpRedisAdapter($redis);

        $this->expectException(\RuntimeException::class);
        $adapter->get('key');
    }

    public function testExpireDelegatesWithNxFlag(): void
    {
        $redis = $this->createMock(\Redis::class);
        $redis->expects($this->once())->method('expire')->with('key', 60, 'NX')->willReturn(true);

        $adapter = new PhpRedisAdapter($redis);
        $adapter->expire('key', 60);
    }

    /**
     * php-redis maps EXPIRE's integer 0 reply onto false, and with the NX flag
     * that 0 is the ordinary outcome on every request after the first one of a
     * window: the key already has a TTL, so there is nothing to do. It must
     * stay a silent no-op, or the limiter would throw on almost every request.
     */
    public function testExpireTreatsFalseWithoutErrorAsNoOp(): void
    {
        $redis = $this->createStub(\Redis::class);
        $redis->method('expire')->willReturn(false);
        $redis->method('getLastError')->willReturn(null);

        $adapter = new PhpRedisAdapter($redis);
        $adapter->expire('key', 60);

        $this->assertNull($redis->getLastError()); // reaching here without an exception is the point
    }

    /**
     * The same false, but with an error reply recorded: a genuine failure,
     * most commonly a Redis older than 7.0 rejecting the NX flag. Swallowing
     * it would leave the counter without a TTL, so it could never expire and
     * would lock the key out permanently.
     */
    public function testExpireThrowsOnError(): void
    {
        $redis = $this->createStub(\Redis::class);
        $redis->method('expire')->willReturn(false);
        $redis->method('getLastError')->willReturn('ERR wrong number of arguments');

        $adapter = new PhpRedisAdapter($redis);

        $this->expectException(BackendException::class);
        $this->expectExceptionMessageIsOrContains('Redis EXPIRE ... NX failed for key "key"');
        $adapter->expire('key', 60);
    }

    public function testDelCastsResultToInt(): void
    {
        $redis = $this->createStub(\Redis::class);
        $redis->method('del')->willReturn(1);

        $adapter = new PhpRedisAdapter($redis);

        $this->assertSame(1, $adapter->del('key'));
    }

    /**
     * DEL reports "nothing to delete" as 0, so a false is always a genuine
     * failure. Casting it to that same 0 would make clearBan() report a clean
     * "nothing was banned" while the ban is in fact still in place.
     */
    public function testDelThrowsOnError(): void
    {
        $redis = $this->createStub(\Redis::class);
        $redis->method('del')->willReturn(false);
        $redis->method('getLastError')->willReturn('connection lost');

        $adapter = new PhpRedisAdapter($redis);

        $this->expectException(BackendException::class);
        $this->expectExceptionMessageIsOrContains('Redis DEL failed for key "key"');
        $adapter->del('key');
    }

    // -------------------------------------------------------------------------
    // recordAndCount() — sliding-window-log primitive
    // -------------------------------------------------------------------------

    public function testRecordAndCountReturnsCardinalityAfterTrimming(): void
    {
        $redis = $this->createStub(\Redis::class);
        $redis->method('multi')->willReturnSelf();
        $redis->method('zAdd')->willReturnSelf();
        $redis->method('zRemRangeByScore')->willReturnSelf();
        $redis->method('zRemRangeByRank')->willReturnSelf();
        $redis->method('zCard')->willReturnSelf();
        $redis->method('expire')->willReturnSelf();
        // exec()[0]=zAdd, [1]=zRemRangeByScore, [2]=zRemRangeByRank, [3]=zCard (the count), [4]=expire
        $redis->method('exec')->willReturn([1, 0, 0, 3, true]);

        $adapter = new PhpRedisAdapter($redis);

        $this->assertSame(3, $adapter->recordAndCount('key', 1000.0, 'member', 500.0, 30, 10));
    }

    /**
     * The transaction itself failing outright (e.g. a dropped connection
     * mid-MULTI/EXEC) must fail closed, mirroring expireAndGet()'s handling
     * of the same failure mode.
     */
    public function testRecordAndCountThrowsWhenTransactionFails(): void
    {
        $redis = $this->createStub(\Redis::class);
        $redis->method('multi')->willReturnSelf();
        $redis->method('zAdd')->willReturnSelf();
        $redis->method('zRemRangeByScore')->willReturnSelf();
        $redis->method('zRemRangeByRank')->willReturnSelf();
        $redis->method('zCard')->willReturnSelf();
        $redis->method('expire')->willReturnSelf();
        $redis->method('exec')->willReturn(false);
        $redis->method('getLastError')->willReturn('connection lost');

        $adapter = new PhpRedisAdapter($redis);

        $this->expectException(\RuntimeException::class);
        $adapter->recordAndCount('key', 1000.0, 'member', 500.0, 30, 10);
    }

    /**
     * The ZSET is guaranteed to exist at this point (ZADD just created/bumped
     * it), so a false ZCARD result inside the transaction can only be a
     * genuine error (e.g. WRONGTYPE), never a legitimate empty-set reading
     * (that would be 0, not false).
     */
    public function testRecordAndCountThrowsWhenCardResultIsFalse(): void
    {
        $redis = $this->createStub(\Redis::class);
        $redis->method('multi')->willReturnSelf();
        $redis->method('zAdd')->willReturnSelf();
        $redis->method('zRemRangeByScore')->willReturnSelf();
        $redis->method('zRemRangeByRank')->willReturnSelf();
        $redis->method('zCard')->willReturnSelf();
        $redis->method('expire')->willReturnSelf();
        $redis->method('exec')->willReturn([1, 0, 0, false, true]);
        $redis->method('getLastError')->willReturn('WRONGTYPE ...');

        $adapter = new PhpRedisAdapter($redis);

        $this->expectException(\RuntimeException::class);
        $adapter->recordAndCount('key', 1000.0, 'member', 500.0, 30, 10);
    }
}
