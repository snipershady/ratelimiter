<?php

declare(strict_types=1);

namespace RateLimiter\Service;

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
 * Sliding window counter: a lightweight, O(1)-memory approximation of the
 * sliding-window-log algorithm, used by the Memcached and APCu backends
 * (see AlgorithmEnum::SLIDING_WINDOW — neither backend can maintain an
 * unbounded per-request log atomically). Centralizes the bucket math once so
 * it cannot drift between backends; each concrete backend only supplies four
 * small primitives it already needs for its fixed-window counterpart:
 * atomic increment-with-TTL-on-create, plain read, plain write, and delete.
 *
 * Algorithm: time is divided into fixed $ttl-second buckets identified by
 * floor(now / $ttl) — a pure function of wall-clock time, so every
 * concurrent request independently computes the same bucket key for the
 * same instant with no coordination step (unlike a "detect rollover and
 * rotate" scheme, which would need one, reopening the exact CAS-loop hazard
 * this design avoids). Each request atomically bumps the counter for the
 * CURRENT bucket, and reads (without incrementing) the counter for the
 * PREVIOUS bucket. The two are combined with a linear weight equal to how
 * much of the previous bucket's span still overlaps the trailing
 * $ttl-second window from now:
 *
 *   weightedCount = previousCount * (1 - elapsedFractionOfCurrentBucket) + currentCount
 *
 * This smooths the fixed window's boundary-burst problem (up to 2x $limit
 * requests passing across a single window boundary) down to a small,
 * bounded overcount, without ever storing more than two integers per key.
 *
 * The exact same {@see incrementBucket()}/{@see getBucketCount()} primitives
 * also implement the ban-violation counter, which intentionally stays
 * fixed-window (see the class-level note on
 * AbstractRateLimiterService::isLimitedWithBan()): readCounter() is just a
 * plain bucket read, bumpCounter() is just a bucket increment — both on
 * single, un-bucketed keys, exactly like the fixed-window backends.
 *
 * clearRateLimitedKey()/clearBan() need to know which bucket(s) belong to a
 * key, but $ttl — the bucket size — is only ever passed to isLimited(), not
 * to these two administrative methods (by design: RateLimiterInterface's
 * four method signatures never change based on algorithm or backend). To
 * resolve this without widening the public contract, isLimited() also writes
 * a small metadata entry recording the $ttl it was last called with for that
 * key (with a generous TTL of its own, so it outlives both buckets it
 * describes); clearRateLimitedKey()/clearBan() read it back to locate the
 * current and previous bucket. A key that was never rate-limited has no
 * metadata, so clearing it correctly reports "nothing to clear". That write
 * happens only when a bucket is actually created, not on every request — see
 * {@see rememberBucketTtl()}.
 *
 * Known limitation: bucket keys are namespaced by $ttl (floor(now / $ttl)),
 * so calling isLimited() for the same $key with a *different* $ttl than
 * before starts counting in a fresh namespace rather than rewriting the old
 * one in place. The old namespace's buckets are left to expire on their own,
 * bounded by their own $ttl * 2 storage lifetime, rather than being eagerly
 * deleted on every mismatch — eager deletion would mean a scan or a second
 * metadata entry per $ttl ever used, to reclaim keys that are already
 * self-expiring. In practice a $key alternating between two $ttl values in
 * quick succession may see a small, temporary residual count from the
 * abandoned namespace for up to that namespace's own $ttl * 2 seconds —
 * never longer, and never a permanent leak.
 *
 * This used to be reachable through isLimitedWithBan(), which swapped $banTtl
 * in as the window and so re-bucketed the key on every ban. It no longer
 * does: a ban is a lockout in front of the counter and never changes $ttl
 * (see AbstractRateLimiterService::isLimitedWithBan()), so reaching this now
 * takes a caller genuinely passing two different $ttl values for one $key.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
abstract class AbstractSlidingWindowCounterService extends AbstractRateLimiterService
{
    /**
     * Suffix for the metadata key that records the last $ttl a key was
     * bucketed with — see the class-level note above.
     */
    private const string BUCKET_TTL_SUFFIX = ':bucket_ttl';

    /**
     * Metadata TTL is a multiple of the bucket $ttl so it always outlives
     * both the current and previous bucket, which can each live up to
     * $ttl * 2 seconds (see incrementBucket()'s call in isLimited()).
     */
    private const int BUCKET_TTL_METADATA_MULTIPLIER = 3;

    /**
     * Atomically increments the counter at $bucketKey, creating it with TTL
     * $ttl if it doesn't exist yet. Same contract as each backend's existing
     * fixed-window increment primitive.
     */
    abstract protected function incrementBucket(string $bucketKey, int $ttl): int;

    /**
     * Plain read of the counter at $bucketKey, or 0 if it doesn't exist.
     * Never increments, never creates the key.
     */
    abstract protected function getBucketCount(string $bucketKey): int;

    /**
     * Unconditionally (over)writes $key with $value, applying TTL $ttl.
     * Used only for the bucket-ttl metadata entry — never needs to be atomic
     * with a concurrent read/write of the same key, since it merely records
     * "the most recent $ttl this key was used with", and only ever on the
     * request that creates a bucket ({@see rememberBucketTtl()}).
     */
    abstract protected function setKey(string $key, int $value, int $ttl): void;

    // deleteKey() is declared by AbstractRateLimiterService, which needs the
    // same primitive to clear the violation counter and the ban marker. The
    // bucket deletions below reuse it rather than declaring a second one.

    #[\Override]
    public function isLimited(string $key, int $limit, int $ttl): bool
    {
        $this->checkIsLimitedArguments($key, $limit, $ttl);

        $now = time();
        $bucketIndex = intdiv($now, $ttl);
        $elapsedFraction = ($now % $ttl) / $ttl;

        // Bucket TTL is ttl*2: the previous bucket must still be readable
        // for the whole lifetime of the current one before it's no longer needed.
        $currentCount = $this->incrementBucket($this->bucketKey($key, $ttl, $bucketIndex), $ttl * 2);

        if (1 === $currentCount) {
            $this->rememberBucketTtl($key, $ttl);
        }

        $previousCount = $this->getBucketCount($this->bucketKey($key, $ttl, $bucketIndex - 1));

        $weightedCount = $previousCount * (1 - $elapsedFraction) + $currentCount;

        return $weightedCount > $limit;
    }

    /**
     * {@inheritDoc}
     * Repeats isLimited()'s weighting without the increment, so peek() reports
     * the same quantity the limit decision is actually taken on.
     *
     * Rounded UP, deliberately. The weighted count is a float, and a caller
     * reads `remaining` as "requests I may still make": rounding 2.4 down to 2
     * against a limit of 3 would promise one more request that the very next
     * call would refuse (2.4 + 1 > 3). Rounding up makes
     * `limit - used` equal to floor(limit - weighted), which is exactly how
     * many further requests fit.
     */
    #[\Override]
    protected function peekUsage(string $key, int $ttl): int
    {
        $now = time();
        $bucketIndex = intdiv($now, $ttl);
        $elapsedFraction = ($now % $ttl) / $ttl;

        $currentCount = $this->getBucketCount($this->bucketKey($key, $ttl, $bucketIndex));
        $previousCount = $this->getBucketCount($this->bucketKey($key, $ttl, $bucketIndex - 1));

        return (int) ceil($previousCount * (1 - $elapsedFraction) + $currentCount);
    }

    /**
     * {@inheritDoc}
     * The full window, as an upper bound. This algorithm's quota is not
     * released at an instant but bleeds back continuously as the previous
     * bucket's weight decays, so there is no single "reset" moment to report;
     * $ttl is the point by which the current bucket has certainly stopped
     * counting against the caller.
     */
    #[\Override]
    protected function peekResetSeconds(string $key, int $ttl): int
    {
        return $ttl;
    }

    #[\Override]
    protected function readCounter(string $counterKey): int
    {
        return $this->getBucketCount($counterKey);
    }

    /**
     * {@inheritDoc}
     *
     * Neither the violation counter nor the ban marker is bucketed like the
     * main counter: both use the plain fixed-window primitive directly on a
     * single un-bucketed key, since the ban's own bookkeeping is fixed-window
     * by design (see the class-level note on
     * AbstractRateLimiterService::isLimitedWithBan()).
     */
    #[\Override]
    protected function bumpCounter(string $counterKey, int $ttl): int
    {
        return $this->incrementBucket($counterKey, $ttl);
    }

    /**
     * {@inheritDoc}
     *
     * Deletes both the current and previous bucket for $key, located via the
     * bucket-ttl metadata isLimited() maintains — deleting only the current
     * bucket would leave a stale, decaying contribution from the previous
     * one instead of genuinely resetting the key. Returns false if $key was
     * never rate-limited (no metadata to locate its buckets from).
     */
    #[\Override]
    public function clearRateLimitedKey(string $key): bool
    {
        $this->checkKey($key);

        return $this->clearBuckets($key);
    }

    // clearBan() is inherited from AbstractRateLimiterService: it is
    // clearRateLimitedKey() plus the two counter deletions, and
    // clearRateLimitedKey() above already knows how to find this algorithm's
    // buckets. There is nothing bucket-specific left for an override to add.

    /**
     * Records which $ttl this key is currently bucketed with, for
     * clearRateLimitedKey()/clearBan() to find later.
     *
     * Called only when the increment above returned 1, i.e. only by the
     * request that just created a bucket — not by every request. The write is
     * pure overhead on the hot path (an extra Memcached round trip per
     * request, for a value that is almost always identical to what is already
     * stored), and a new bucket appears at most once per $ttl seconds per key,
     * so this collapses it from once-per-request to once-per-window under any
     * load worth rate limiting.
     *
     * The metadata still outlives every bucket it describes, which is the only
     * property clearBuckets() needs. A bucket created at T lives until T + 2 *
     * $ttl; the metadata written at that same T lives until T + 3 * $ttl. That
     * holds for the previous bucket too, whose own creation wrote its own
     * metadata one window earlier.
     *
     * Two consequences worth naming, both bounded and self-correcting:
     * the write now happens just after the increment rather than just before
     * it, so a clear landing in that gap sees a bucket with no metadata yet;
     * and a write that fails leaves the key without metadata until the next
     * bucket rollover rewrites it. In both cases clearRateLimitedKey() reports
     * "nothing to clear" for at most one $ttl, and the counter itself keeps
     * expiring normally regardless — the buckets carry their own TTLs and
     * never depend on this entry.
     */
    private function rememberBucketTtl(string $key, int $ttl): void
    {
        $this->setKey($this->bucketTtlMetaKey($key), $ttl, $ttl * self::BUCKET_TTL_METADATA_MULTIPLIER);
    }

    private function clearBuckets(string $key): bool
    {
        $ttl = $this->readBucketTtl($key);

        if (null === $ttl) {
            return false;
        }

        return $this->clearBucketsForTtl($key, $ttl);
    }

    /**
     * The metadata entry goes with the buckets it describes. Left behind it
     * would outlive them by design (its TTL is deliberately longer), so a
     * later clear would keep finding it, keep deriving bucket keys from it,
     * and keep reporting "nothing to clear" for a key that genuinely has
     * nothing left — while the entry itself lingered for up to 3 * $ttl.
     * Deleting it makes the key's state after a clear identical to its state
     * before it was ever rate-limited.
     */
    private function clearBucketsForTtl(string $key, int $ttl): bool
    {
        $bucketIndex = intdiv(time(), $ttl);
        $deletedCurrent = $this->deleteKey($this->bucketKey($key, $ttl, $bucketIndex));
        $deletedPrevious = $this->deleteKey($this->bucketKey($key, $ttl, $bucketIndex - 1));
        $this->deleteKey($this->bucketTtlMetaKey($key));

        return $deletedCurrent || $deletedPrevious;
    }

    /**
     * A stored ttl is always a positive integer (enforced by checkTTL() in
     * isLimited()), so a read of 0 unambiguously means "no metadata" —
     * either $key was never rate-limited, or its metadata has since expired
     * naturally (which only happens well after both of its buckets already
     * have too, since the metadata TTL outlives them).
     */
    private function readBucketTtl(string $key): ?int
    {
        $ttl = $this->getBucketCount($this->bucketTtlMetaKey($key));

        return $ttl > 0 ? $ttl : null;
    }

    /**
     * $ttl is embedded in the bucket key (not just $bucketIndex) so that two
     * different $ttl values used for the same $key — e.g. isLimitedWithBan()
     * swapping in $banTtl — can never coincidentally collide on the same
     * physical bucket merely because floor(now / ttlA) == floor(now / ttlB)
     * for some particular instant.
     */
    private function bucketKey(string $key, int $ttl, int $bucketIndex): string
    {
        return $this->cacheKey($key) . ':' . $ttl . ':' . $bucketIndex;
    }

    private function bucketTtlMetaKey(string $key): string
    {
        return $this->cacheKey($key) . self::BUCKET_TTL_SUFFIX;
    }
}
