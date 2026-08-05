<?php

declare(strict_types=1);

namespace RateLimiter\Service;

use RateLimiter\RateLimitStatus;

interface RateLimiterInterface
{
    public function isLimited(string $key, int $limit, int $ttl): bool;

    public function isLimitedWithBan(string $key, int $limit, int $ttl, int $maxAttempts, int $banTimeFrame, int $banTtl, ?string $clientIp): bool;

    /**
     * Reports the current rate-limit state of $key WITHOUT consuming quota, so
     * a caller can emit `X-RateLimit-Remaining` / `Retry-After` alongside the
     * response it is already sending.
     *
     * $limit and $ttl must match the values used with isLimited() for the same
     * $key: neither is stored, so this is a reading of the same counter
     * interpreted against the parameters you supply.
     *
     * `retryAfter` is exact wherever the backend can report a key's remaining
     * lifetime (both Redis backends, APCu) and an upper bound where it cannot
     * (Memcached exposes no remaining TTL at all, and the sliding-window
     * counter's window slides continuously rather than resetting at a point in
     * time). It is never an under-estimate — telling a client to come back too
     * early would have it rejected again, which is the one direction that is
     * genuinely useless to it.
     *
     * A lockout from isLimitedWithBan() is NOT reflected here; this describes
     * the rate window only. Use {@see isBanned()} for that, and prefer $banTtl
     * as the `Retry-After` when it returns true.
     *
     * @throws \RateLimiter\Exception\InvalidArgumentException
     * @throws \RateLimiter\Exception\BackendException
     */
    public function peek(string $key, int $limit, int $ttl): RateLimitStatus;

    /**
     * Whether $clientIp is currently serving a lockout on $key, i.e. whether
     * isLimitedWithBan() would refuse it outright without consulting the rate
     * counter. $clientIp must match the value passed to isLimitedWithBan().
     *
     * @throws \RateLimiter\Exception\InvalidArgumentException
     * @throws \RateLimiter\Exception\BackendException
     */
    public function isBanned(string $key, ?string $clientIp = null): bool;

    public function clearRateLimitedKey(string $key): bool;

    /**
     * Clears both the request counter and the ban violation counter for $key,
     * so a client banned via isLimitedWithBan() is immediately unbanned.
     * $clientIp must match the value passed to isLimitedWithBan() to target
     * the correct per-IP violation counter (or null for the shared counter).
     */
    public function clearBan(string $key, ?string $clientIp = null): bool;
}
