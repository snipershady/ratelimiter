<?php

declare(strict_types=1);

namespace RateLimiter\Service;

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
 * The Memcached primitives shared by every Memcached-backed rate limiter,
 * regardless of algorithm: an atomic increment-with-TTL-on-create, a counter
 * read, and a write. Fixed window and sliding window both need all three.
 * Extracted so the already-tested CAS-like dance (see
 * RateLimiterServiceMemcachedUnitTest) is exercised identically by
 * RateLimiterServiceMemcached and RateLimiterServiceMemcachedSlidingWindow
 * instead of being hand-duplicated.
 *
 * Every method fails closed on a genuine backend fault, which for Memcached
 * takes real care: the extension reports both "not found" and "the server is
 * unreachable" as the same false return value, and only getResultCode()
 * distinguishes them. Reading that false as a count of 0 — as a plain
 * `(int) $client->get(...)` does — turns an outage into "this client has made
 * no requests", which is precisely the reading that disables limiting.
 *
 * Requires the using class to expose a `\Memcached $client` property, as
 * both classes above already do via constructor promotion.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
trait MemcachedAtomicCounterTrait
{
    /**
     * Memcached's protocol treats an exptime greater than 30 days (2,592,000
     * seconds) as an absolute Unix timestamp rather than a relative offset.
     *
     * @see https://github.com/memcached/memcached/wiki/Programming#expiration
     */
    private const int MAX_RELATIVE_TTL = 2_592_000;

    /**
     * Sequence (compatible with both ASCII and binary Memcached protocol):
     *   1. increment() — succeeds if the key already exists.
     *   2. On miss, add() with value 1 and the desired TTL — atomically creates the key
     *      if no concurrent writer has done so between step 1 and now.
     *   3. If add() loses the race (another process created the key first), retry increment().
     *
     * increment() never resets the key TTL, so the expiry window is fixed from creation.
     *
     * Each step distinguishes an expected outcome (key missing, or lost the add() race)
     * from a genuine backend failure via getResultCode(). A rate limiter is a security
     * control: on a real Memcached error we must fail closed (throw) rather than fall
     * back to treating the request as "first ever" and letting it through unlimited.
     */
    private function atomicIncrement(string $key, int $ttl): int
    {
        $count = $this->client->increment($key);

        if (false !== $count) {
            return (int) $count;
        }

        if (\Memcached::RES_NOTFOUND !== $this->client->getResultCode()) {
            throw $this->memcachedFailure('increment', $key);
        }

        // Key does not exist: create it atomically with value 1.
        if ($this->client->add($key, 1, $this->normalizeTtl($ttl))) {
            return 1;
        }

        if (\Memcached::RES_NOTSTORED !== $this->client->getResultCode()) {
            throw $this->memcachedFailure('add', $key);
        }

        // Another process created the key between our increment() miss and add(); retry.
        $count = $this->client->increment($key);

        if (false === $count) {
            throw $this->memcachedFailure('increment', $key);
        }

        return (int) $count;
    }

    /**
     * Plain read of the counter at $key, or 0 if it genuinely does not exist.
     *
     * get() returns false for a cache miss AND for every backend failure
     * (connection refused, host lookup failure, a key the server rejects),
     * so getResultCode() is the only thing that separates the two:
     * RES_NOTFOUND is the miss, anything else is a fault we must not paper
     * over. The distinction matters most for the ban violation counter — a
     * fabricated 0 there reads as "this client has never been limited", so
     * the ban silently stops being applied for as long as Memcached is
     * degraded — and for the sliding window's previous bucket, where it
     * quietly discards up to half the window's traffic from the count.
     *
     * @throws BackendException
     */
    private function fetchCount(string $key): int
    {
        $value = $this->client->get($key);

        if (false !== $value) {
            return (int) $value;
        }

        if (\Memcached::RES_NOTFOUND !== $this->client->getResultCode()) {
            throw $this->memcachedFailure('get', $key);
        }

        return 0;
    }

    /**
     * Unconditionally (over)writes $key with $value, applying TTL $ttl.
     *
     * Fails closed like every other primitive here: this write backs the
     * sliding window's bucket-ttl metadata, and a silently dropped write
     * leaves clearRateLimitedKey()/clearBan() unable to locate the buckets
     * they are supposed to delete, so they would report "nothing to clear"
     * on a key that is in fact still being limited.
     *
     * @throws BackendException
     */
    private function storeValue(string $key, int $value, int $ttl): void
    {
        if (!$this->client->set($key, $value, $this->normalizeTtl($ttl))) {
            throw $this->memcachedFailure('set', $key);
        }
    }

    /**
     * Converts a relative TTL above Memcached's 30-day threshold into an
     * absolute Unix timestamp, so callers can keep passing a plain "seconds
     * from now" value regardless of magnitude, instead of it being silently
     * reinterpreted by Memcached as a moment already in the past.
     */
    private function normalizeTtl(int $ttl): int
    {
        return $ttl > self::MAX_RELATIVE_TTL ? time() + $ttl : $ttl;
    }

    private function memcachedFailure(string $operation, string $key): BackendException
    {
        return new BackendException(\sprintf(
            'Memcached %s() failed for key "%s": %s (code %d)',
            $operation,
            $key,
            $this->client->getResultMessage(),
            $this->client->getResultCode(),
        ));
    }
}
