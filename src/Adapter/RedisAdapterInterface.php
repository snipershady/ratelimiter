<?php

declare(strict_types=1);

namespace RateLimiter\Adapter;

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
 * Abstracts the differences between Predis and the php-redis extension,
 * exposing only the operations required by the rate-limiter business logic.
 *
 * Implementations must guarantee that increment() is atomic (Redis INCR
 * is natively atomic, so no MULTI/EXEC is required for that operation alone).
 * expireAndGet() wraps EXPIRE + GET in a single transaction so the TTL is
 * always set before the value is read back.
 *
 * Every method fails closed: any backend fault must surface as a
 * {@see \RateLimiter\Exception\BackendException}, never as a fabricated 0 or a
 * silently skipped write. Both are the same mistake in different disguises —
 * a count of 0 reads as "well under the limit", and a skipped EXPIRE leaves a
 * counter that can never expire.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
interface RedisAdapterInterface
{
    /**
     * Atomically increment the counter for $key and return the new value.
     * Redis INCR is atomic by design; no MULTI/EXEC wrapper is needed.
     *
     * @throws \RateLimiter\Exception\BackendException
     */
    public function increment(string $key): int;

    /**
     * Set the TTL on $key and return its current value in a single transaction.
     * Called only on the first request of a window (counter == 1) to bind the
     * expiry to the key before any concurrent reader can observe it without a TTL.
     *
     * @throws \RateLimiter\Exception\BackendException
     */
    public function expireAndGet(string $key, int $ttl): int;

    /**
     * Return the current integer value of $key, or 0 if the key does not exist.
     * A backend fault must throw rather than be reported as that same 0.
     *
     * @throws \RateLimiter\Exception\BackendException
     */
    public function get(string $key): int;

    /**
     * Set the TTL on $key only if it does not already have one (Redis EXPIRE ... NX),
     * without reading its value. Used to bind the observation window to the violation
     * counter. Safe to call unconditionally on every increment: NX makes it a no-op
     * once the window is bound, and self-healing if a prior crash left the key
     * incremented but without a TTL (which a plain "increment, then conditionally
     * expire" step cannot guarantee).
     *
     * Requires Redis >= 7.0, which introduced the NX flag on EXPIRE. On an
     * older server this fails rather than degrading quietly, because a
     * counter that never gets a TTL never expires.
     *
     * @throws \RateLimiter\Exception\BackendException
     */
    public function expire(string $key, int $ttl): void;

    /**
     * Delete $key and return the number of keys actually removed (0 or 1).
     *
     * @throws \RateLimiter\Exception\BackendException
     */
    public function del(string $key): int;

    /**
     * Remaining lifetime of $key in seconds, as Redis reports it: a positive
     * number, -1 for a key with no expiry, or -2 for a key that does not
     * exist. Callers are expected to interpret the two negatives themselves,
     * since what they mean depends on what is being asked.
     *
     * Read-only: used by peek() to report `Retry-After`, never on the path
     * that decides whether a request is limited.
     *
     * @throws \RateLimiter\Exception\BackendException
     */
    public function ttl(string $key): int;
}
