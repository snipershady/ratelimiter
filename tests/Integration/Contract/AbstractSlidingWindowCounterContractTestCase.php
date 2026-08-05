<?php

declare(strict_types=1);

namespace RateLimiter\Tests\Integration\Contract;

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
 * Shared contract for the two sliding-window-counter backends (Memcached and
 * APCu — see AbstractSlidingWindowCounterService). Ban-lifecycle behaviour
 * uses the same plain fixed-window violation counter on both, so those
 * assertions are shared here verbatim instead of duplicated per backend,
 * mirroring AbstractRedisFamilyContractTestCase's role for the two Redis
 * backends.
 *
 * testTtlExpiration() is overridden rather than inherited as-is from
 * AbstractRateLimiterContractTestCase: that parent version sleeps exactly
 * $ttl+1 seconds and expects a hard reset, which is a fixed-window-specific
 * assumption. A sliding-window counter deliberately keeps a fading, bounded
 * contribution from the immediately-preceding bucket after crossing a single
 * boundary (that smoothing is the entire point of the feature — see
 * testBoundaryIsSmoothedNotHardReset() below) and only guarantees a clean
 * reset once a full two bucket-widths have elapsed.
 *
 * Every test below that cares about exactly where a boundary falls calls
 * {@see alignToBucketBoundary()} first, so its outcome is a deterministic
 * function of the chosen sleep()s instead of depending on where in its own
 * bucket the test happened to start relative to wall-clock time.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
abstract class AbstractSlidingWindowCounterContractTestCase extends AbstractRateLimiterContractTestCase
{
    /**
     * Sleeps until time() is an exact multiple of $ttl, so every subsequent
     * isLimited() call in the test starts from a known, controlled position
     * within its bucket (elapsedFraction ~ 0) instead of an arbitrary one.
     */
    private function alignToBucketBoundary(int $ttl): void
    {
        $remainder = time() % $ttl;

        if (0 !== $remainder) {
            sleep($ttl - $remainder);
        }
    }

    /**
     * {@inheritDoc}
     *
     * Same assertions as the parent version, but sleeps 2*ttl+1 seconds
     * instead of ttl+1: after two full bucket widths, the bucket that was
     * active during the first half of the test is no longer "previous" for
     * the new current bucket (it's two indices behind), so its contribution
     * is guaranteed to be zero regardless of exactly where in its own bucket
     * the test happened to start — unlike sleeping only ttl+1, whose outcome
     * would otherwise depend on wall-clock phase alignment.
     */
    #[\Override]
    public function testTtlExpiration(): void
    {
        $limit = 2;
        $ttl = 3;
        $key = $this->uniqueKey();
        $limiter = $this->makeLimiter();

        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));
        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));

        $this->assertTrue($limiter->isLimited($key, $limit, $ttl)); // limit reached
        $this->assertTrue($limiter->isLimited($key, $limit, $ttl)); // limit reached

        sleep((2 * $ttl) + 1);

        $this->assertFalse($limiter->isLimited($key, $limit, $ttl)); // new window, no residual weight
        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));

        $this->assertTrue($limiter->isLimited($key, $limit, $ttl)); // limit reached again
        $this->assertTrue($limiter->isLimited($key, $limit, $ttl));
    }

    /**
     * clearRateLimitedKey() must leave no trace behind, including the internal
     * bucket-ttl metadata entry this algorithm keeps in order to know which
     * buckets belong to a key.
     *
     * That entry deliberately outlives the buckets it describes (3 * $ttl
     * against their 2 * $ttl), so leaving it behind is not self-correcting on
     * the timescale that matters: a later clear would keep finding it, keep
     * deriving bucket keys from it, and keep reporting "nothing to clear" for
     * a key that genuinely has nothing left — while the orphan itself lingered.
     */
    public function testClearingAKeyAlsoRemovesItsBucketMetadata(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('meta_orphan');
        $ttl = 3;

        $limiter->isLimited($key, 5, $ttl);
        $this->assertTrue($limiter->clearRateLimitedKey($key));

        // With the metadata gone there is nothing left to locate buckets from,
        // so a second clear correctly reports that the key is already clean.
        $this->assertFalse($limiter->clearRateLimitedKey($key));
    }

    /**
     * The defining behavioural difference from the fixed window: right after
     * crossing exactly one bucket boundary, a client that was previously at
     * the limit is still partially restricted by the decaying weight of the
     * old bucket, instead of getting a completely clean slate. This is what
     * eliminates the fixed window's "2x $limit at the boundary" burst.
     */
    public function testBoundaryIsSmoothedNotHardReset(): void
    {
        $limit = 3;
        $ttl = 3;
        $key = $this->uniqueKey();
        $limiter = $this->makeLimiter();

        $this->alignToBucketBoundary($ttl);

        // Fill the current bucket right up to the limit.
        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));
        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));
        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));

        sleep($ttl); // land right at the start of the next bucket: elapsedFraction ~ 0

        // A fixed window would allow $limit more requests here. The sliding
        // counter instead still carries almost the full weight of the
        // previous (filled) bucket: weighted ~= 3*(1-~0) + 1 = ~4 > 3.
        $this->assertTrue($limiter->isLimited($key, $limit, $ttl));
    }
}
