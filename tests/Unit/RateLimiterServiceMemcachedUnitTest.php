<?php

declare(strict_types=1);

namespace RateLimiter\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RateLimiter\Exception\BackendException;
use RateLimiter\Exception\RateLimiterExceptionInterface;
use RateLimiter\Service\AbstractRateLimiterService;
use RateLimiter\Service\RateLimiterServiceMemcached;
use RateLimiter\Service\RateLimiterServiceMemcachedSlidingWindow;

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
 * Unit tests for RateLimiterServiceMemcached::atomicIncrement() against a
 * mocked \Memcached client. A pure unit test suite: no live Memcached server
 * is needed and nothing sleeps.
 *
 * It exists specifically to reach the "lost the add() race" retry path: the
 * sequence where increment() misses (key doesn't exist yet), a concurrent
 * process creates the key before our add() runs, and we must retry
 * increment() once more. That interleaving cannot be reliably forced against
 * a live, single-process Memcached server in a deterministic test, so it is
 * simulated here instead. Complements RateLimitMemcachedTest (integration
 * tests against a live Memcached server).
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 *
 * @example ./vendor/bin/phpunit tests/Unit/RateLimiterServiceMemcachedUnitTest.php
 */
final class RateLimiterServiceMemcachedUnitTest extends TestCase
{
    /**
     * The key actually handed to \Memcached for the logical key 'key' used
     * throughout: every key the limiter writes carries the namespace prefix
     * that keeps its counters off the application's own cache entries
     * (see AbstractRateLimiterService::DEFAULT_KEY_PREFIX).
     */
    private const string PHYSICAL_KEY = AbstractRateLimiterService::DEFAULT_KEY_PREFIX . 'key';

    /**
     * Returns a callback usable as a mock return-value callback: it yields
     * each value in $values in order, then keeps repeating the last one.
     * Used for getResultCode()/getResultMessage(), which are called at
     * different decision points that each need a specific value, plus
     * possibly again from memcachedFailure()'s message formatting.
     *
     * @param list<int> $values
     */
    private function sequence(array $values): \Closure
    {
        return static function () use (&$values) {
            return \count($values) > 1 ? array_shift($values) : $values[0];
        };
    }

    /**
     * increment() misses (RES_NOTFOUND), a concurrent process wins the race
     * and creates the key before our add() runs (RES_NOTSTORED), so we retry
     * increment() — which now succeeds against the concurrently-created key.
     * Covers the previously-untested "lost the race, retry succeeds" path.
     */
    public function testLostAddRaceRetriesIncrementSuccessfully(): void
    {
        $memcached = $this->createMock(\Memcached::class);
        $memcached->expects($this->exactly(2))->method('increment')
            ->with(self::PHYSICAL_KEY)
            ->willReturnOnConsecutiveCalls(false, 2);
        $memcached->expects($this->once())->method('add')->willReturn(false);
        $memcached->method('getResultCode')->willReturnCallback($this->sequence([
            \Memcached::RES_NOTFOUND,
            \Memcached::RES_NOTSTORED,
        ]));

        $service = new RateLimiterServiceMemcached($memcached);

        $this->assertFalse($service->isLimited('key', 5, 10)); // count=2 <= limit=5
    }

    /**
     * Same lost-race interleaving, but the retried increment() also fails
     * (e.g. the concurrently-created key vanished again) — must fail closed.
     */
    public function testLostAddRaceThenRetryIncrementFailsThrows(): void
    {
        $memcached = $this->createStub(\Memcached::class);
        $memcached->method('increment')->willReturn(false);
        $memcached->method('add')->willReturn(false);
        $memcached->method('getResultCode')->willReturnCallback($this->sequence([
            \Memcached::RES_NOTFOUND,
            \Memcached::RES_NOTSTORED,
        ]));
        $memcached->method('getResultMessage')->willReturn('mocked failure');

        $service = new RateLimiterServiceMemcached($memcached);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Memcached increment() failed for key "' . self::PHYSICAL_KEY . '"');
        $service->isLimited('key', 5, 10);
    }

    /**
     * increment() misses (RES_NOTFOUND) and add() then fails with a genuine
     * backend error (not RES_NOTSTORED, i.e. not merely "lost the race") —
     * must fail closed instead of being mistaken for a lost race.
     */
    public function testAddGenuineFailureThrows(): void
    {
        $memcached = $this->createStub(\Memcached::class);
        $memcached->method('increment')->willReturn(false);
        $memcached->method('add')->willReturn(false);
        $memcached->method('getResultCode')->willReturnCallback($this->sequence([
            \Memcached::RES_NOTFOUND,
            \Memcached::RES_SERVER_ERROR,
        ]));
        $memcached->method('getResultMessage')->willReturn('mocked failure');

        $service = new RateLimiterServiceMemcached($memcached);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Memcached add() failed for key "' . self::PHYSICAL_KEY . '"');
        $service->isLimited('key', 5, 10);
    }

    /**
     * increment() fails with a genuine backend error on the very first call
     * (not RES_NOTFOUND, i.e. not a simple cache miss) — must fail closed
     * immediately, without ever attempting add().
     */
    public function testIncrementGenuineFailureThrowsWithoutAttemptingAdd(): void
    {
        $memcached = $this->createMock(\Memcached::class);
        $memcached->expects($this->once())->method('increment')->willReturn(false);
        $memcached->expects($this->never())->method('add');
        $memcached->method('getResultCode')->willReturn(\Memcached::RES_SERVER_ERROR);
        $memcached->method('getResultMessage')->willReturn('mocked failure');

        $service = new RateLimiterServiceMemcached($memcached);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Memcached increment() failed for key "' . self::PHYSICAL_KEY . '"');
        $service->isLimited('key', 5, 10);
    }

    /**
     * The straightforward "key doesn't exist yet, add() wins" path — no
     * concurrent writer involved.
     */
    public function testFirstRequestCreatesKeyViaAdd(): void
    {
        $memcached = $this->createStub(\Memcached::class);
        $memcached->method('increment')->willReturn(false);
        $memcached->method('getResultCode')->willReturn(\Memcached::RES_NOTFOUND);
        $memcached->method('add')->willReturn(true);

        $service = new RateLimiterServiceMemcached($memcached);

        $this->assertFalse($service->isLimited('key', 5, 10));
    }

    // -------------------------------------------------------------------------
    // Reads must fail closed too, not just the increment.
    // -------------------------------------------------------------------------

    /**
     * \Memcached::get() reports a cache miss and an unreachable server with
     * the same false return value; only getResultCode() tells them apart. A
     * plain `(int) $client->get(...)` therefore reads an outage as a violation
     * count of 0 — "this client has never been limited" — which silently stops
     * the ban from ever being applied for as long as Memcached is degraded.
     */
    public function testViolationCountFailsClosedOnBackendError(): void
    {
        $memcached = $this->createStub(\Memcached::class);
        $memcached->method('get')->willReturn(false);
        $memcached->method('getResultCode')->willReturn(\Memcached::RES_SERVER_ERROR);
        $memcached->method('getResultMessage')->willReturn('mocked failure');

        $service = new RateLimiterServiceMemcached($memcached);

        $this->expectException(BackendException::class);
        $this->expectExceptionMessageIsOrContains('Memcached get() failed');
        $service->isLimitedWithBan('key', 5, 60, 3, 30, 120, null);
    }

    /**
     * The same false, but from a genuine miss: the violation counter simply
     * does not exist yet, which is the normal state for a client that has
     * never been limited. It must read as 0 and not throw.
     */
    public function testViolationCountTreatsNotFoundAsZero(): void
    {
        $memcached = $this->createStub(\Memcached::class);
        $memcached->method('get')->willReturn(false);
        $memcached->method('increment')->willReturn(false);
        $memcached->method('add')->willReturn(true);
        $memcached->method('getResultCode')->willReturn(\Memcached::RES_NOTFOUND);

        $service = new RateLimiterServiceMemcached($memcached);

        $this->assertFalse($service->isLimitedWithBan('key', 5, 60, 3, 30, 120, null));
    }

    /**
     * The sliding window reads the previous bucket through the same primitive,
     * where a fabricated 0 quietly discards up to half the window's traffic
     * from the count instead of surfacing the outage.
     */
    public function testSlidingWindowBucketReadFailsClosedOnBackendError(): void
    {
        $memcached = $this->createStub(\Memcached::class);
        $memcached->method('set')->willReturn(true);
        $memcached->method('increment')->willReturn(1);
        $memcached->method('get')->willReturn(false);
        $memcached->method('getResultCode')->willReturn(\Memcached::RES_SERVER_ERROR);
        $memcached->method('getResultMessage')->willReturn('mocked failure');

        $service = new RateLimiterServiceMemcachedSlidingWindow($memcached);

        $this->expectException(BackendException::class);
        $service->isLimited('key', 5, 10);
    }

    /**
     * The bucket-ttl metadata write is what clearRateLimitedKey()/clearBan()
     * later use to locate the buckets they must delete. A silently dropped
     * write would make them report "nothing to clear" on a key that is in fact
     * still being limited.
     *
     * increment() returns 1 here, i.e. this request just created the bucket —
     * which is the only case that writes the metadata at all (see below).
     */
    public function testSlidingWindowMetadataWriteFailsClosed(): void
    {
        $memcached = $this->createStub(\Memcached::class);
        $memcached->method('increment')->willReturn(1);
        $memcached->method('set')->willReturn(false);
        $memcached->method('getResultCode')->willReturn(\Memcached::RES_SERVER_ERROR);
        $memcached->method('getResultMessage')->willReturn('mocked failure');

        $service = new RateLimiterServiceMemcachedSlidingWindow($memcached);

        $this->expectException(BackendException::class);
        $this->expectExceptionMessageIsOrContains('Memcached set() failed');
        $service->isLimited('key', 5, 10);
    }

    /**
     * The metadata records which window size a key is bucketed with, so it
     * only ever needs writing when a bucket is created — a new bucket appears
     * at most once per $ttl seconds per key. Writing it on every request was
     * an extra round trip per request for a value already identical to what
     * was stored (measured: 201 write commands per 200 requests, against 2
     * once the write is conditional).
     */
    public function testSlidingWindowSkipsMetadataWriteWhenTheBucketAlreadyExists(): void
    {
        $memcached = $this->createMock(\Memcached::class);
        // > 1 means the bucket was already there: another request in this same
        // window already recorded the metadata.
        $memcached->method('increment')->willReturn(7);
        $memcached->method('get')->willReturn(false);
        $memcached->method('getResultCode')->willReturn(\Memcached::RES_NOTFOUND);
        $memcached->expects($this->never())->method('set');

        $service = new RateLimiterServiceMemcachedSlidingWindow($memcached);

        $this->assertTrue($service->isLimited('key', 5, 10)); // count 7 > limit 5
    }

    /**
     * The complement of the test above: the request that does create the
     * bucket must still record the metadata, or clearRateLimitedKey() would
     * never be able to find that bucket again.
     */
    public function testSlidingWindowWritesMetadataWhenTheBucketIsCreated(): void
    {
        $memcached = $this->createMock(\Memcached::class);
        $memcached->method('increment')->willReturn(1);
        $memcached->method('get')->willReturn(false);
        $memcached->method('getResultCode')->willReturn(\Memcached::RES_NOTFOUND);
        $memcached->expects($this->once())->method('set')
            ->with(AbstractRateLimiterService::DEFAULT_KEY_PREFIX . 'key:bucket_ttl', 10, 30)
            ->willReturn(true);

        $service = new RateLimiterServiceMemcachedSlidingWindow($memcached);

        $this->assertFalse($service->isLimited('key', 5, 10));
    }

    // -------------------------------------------------------------------------
    // Exception contract
    // -------------------------------------------------------------------------

    /**
     * Backend faults must be catchable through the library's own interface, so
     * one catch block serves every backend — and must remain catchable as the
     * \RuntimeException this backend threw before the hierarchy existed.
     */
    public function testBackendExceptionImplementsLibraryInterfaceAndStaysRuntimeException(): void
    {
        $memcached = $this->createStub(\Memcached::class);
        $memcached->method('increment')->willReturn(false);
        $memcached->method('getResultCode')->willReturn(\Memcached::RES_SERVER_ERROR);
        $memcached->method('getResultMessage')->willReturn('mocked failure');

        $service = new RateLimiterServiceMemcached($memcached);

        try {
            $service->isLimited('key', 5, 10);
            $this->fail('Expected a BackendException');
        } catch (BackendException $backendException) {
            $this->assertInstanceOf(RateLimiterExceptionInterface::class, $backendException);
            $this->assertInstanceOf(\RuntimeException::class, $backendException);
        }
    }
}
