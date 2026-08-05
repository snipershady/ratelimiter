<?php

declare(strict_types=1);

namespace RateLimiter\Tests\Integration\Contract;

use RateLimiter\Service\AbstractRateLimiterService;
use RateLimiter\Tests\AbstractTestCase;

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
 * Shared contract for behaviour that is identical across every cache backend:
 * basic TTL-window expiration, limit counting, and the "nothing to clear"
 * edge cases of clearRateLimitedKey()/clearBan(). Every concrete backend test
 * class (Apcu/Predis/PhpRedis/Memcached) extends this — directly, or via
 * AbstractRedisFamilyContractTestCase — and inherits these tests for free, so a
 * behavioural fix or a new assertion added here automatically applies to all
 * backends instead of risking silent drift between hand-duplicated copies
 * (see the "clearBan on a never-banned key" gap that existed only for APCu
 * before this contract was introduced).
 *
 * Backend-specific behaviour (ban lifecycle, TTL introspection, error
 * handling quirks) is NOT here: APCu and Memcached expose the applied TTL
 * differently from each other and from Redis (see AbstractRedisFamilyContractTestCase
 * and the concrete Apcu/Memcached test classes for why those are not folded
 * into this base too).
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
abstract class AbstractRateLimiterContractTestCase extends AbstractTestCase
{
    abstract protected function makeLimiter(): AbstractRateLimiterService;

    protected function uniqueKey(string $prefix = 'test'): string
    {
        return $prefix . '_' . bin2hex(random_bytes(16));
    }

    /**
     * Translates a logical $key — the one a caller passes to the public API —
     * into the key the limiter actually writes to the backend, so tests that
     * reach past the API to inspect a TTL or a raw counter look in the right
     * place. Every key the limiter writes carries the namespace that keeps its
     * counters off the application's own cache entries (see
     * AbstractRateLimiterService::DEFAULT_KEY_PREFIX).
     */
    protected function physicalKey(string $key): string
    {
        return AbstractRateLimiterService::DEFAULT_KEY_PREFIX . $key;
    }

    /**
     * The physical key of the ban violation counter, mirroring
     * AbstractRateLimiterService::buildViolationCountKey().
     */
    protected function physicalViolationKey(string $key, ?string $clientIp = null): string
    {
        return $this->physicalKey(
            null !== $clientIp
                ? 'BAN_violation_count_' . $key . '_' . $clientIp
                : 'BAN_violation_count_' . $key
        );
    }

    /**
     * The physical key of the lockout marker, mirroring
     * AbstractRateLimiterService::buildBanKey(). Its mere existence is what
     * means "this client is banned right now".
     */
    protected function physicalBanKey(string $key, ?string $clientIp = null): string
    {
        return $this->physicalKey(
            null !== $clientIp
                ? 'BAN_active_' . $key . '_' . $clientIp
                : 'BAN_active_' . $key
        );
    }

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

        sleep($ttl + 1);

        $this->assertFalse($limiter->isLimited($key, $limit, $ttl)); // new window
        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));

        $this->assertTrue($limiter->isLimited($key, $limit, $ttl)); // limit reached again
        $this->assertTrue($limiter->isLimited($key, $limit, $ttl));
    }

    public function testLimitCounting(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey();
        $limit = 2;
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

    public function testClearNonExistentKeyReturnsFalse(): void
    {
        $limiter = $this->makeLimiter();
        $result = $limiter->clearRateLimitedKey($this->uniqueKey('non_existent'));
        $this->assertFalse($result);
    }

    /**
     * Purely behavioural version (no TTL introspection): valid for every
     * backend as-is. AbstractRedisFamilyContractTestCase overrides this with a
     * variant that also asserts the numeric TTL, since Predis/php-redis can
     * expose it and APCu/Memcached either can't (Memcached) or expose a
     * different notion of it (APCu: TTL-at-creation, not remaining).
     */
    public function testLimitAndDeleteKey(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey();
        $limit = 1;
        $ttl = 60;
        $sleep = 5;

        $this->assertFalse($limiter->isLimited($key, $limit, $ttl));
        $this->assertTrue($limiter->isLimited($key, $limit, $ttl));

        sleep($sleep);
        $this->assertTrue($limiter->isLimited($key, $limit, $ttl)); // ttl=60 not yet expired

        $this->assertTrue($limiter->clearRateLimitedKey($key));

        $this->assertFalse($limiter->isLimited($key, $limit, $ttl)); // new window after delete
        $this->assertTrue($limiter->isLimited($key, $limit, $ttl));
    }

    /**
     * A key that was never limited or banned must report "nothing to clear"
     * rather than throwing or claiming success.
     */
    public function testClearBanNonExistentKeyReturnsFalse(): void
    {
        $limiter = $this->makeLimiter();
        $result = $limiter->clearBan($this->uniqueKey('non_existent'));
        $this->assertFalse($result);
    }

    // -------------------------------------------------------------------------
    // peek() / isBanned() — observability, uniform across backends.
    // -------------------------------------------------------------------------

    /**
     * peek() must track the same counter isLimited() decides on, and must not
     * consume any of it — a status call that spent quota would be unusable for
     * the response headers it exists to populate.
     */
    public function testPeekTracksUsageWithoutConsumingIt(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('peek');
        $limit = 3;
        $ttl = 30;

        $status = $limiter->peek($key, $limit, $ttl);
        $this->assertSame($limit, $status->limit);
        $this->assertSame(0, $status->used);
        $this->assertSame($limit, $status->remaining);
        $this->assertFalse($status->isExhausted());
        $this->assertSame(0, $status->retryAfter); // quota available: nothing to wait for

        // Repeated peeks must not move the counter.
        $limiter->peek($key, $limit, $ttl);
        $limiter->peek($key, $limit, $ttl);
        $this->assertSame(0, $limiter->peek($key, $limit, $ttl)->used);

        // And the full allowance really is still there.
        for ($i = 1; $i <= $limit; ++$i) {
            $this->assertFalse($limiter->isLimited($key, $limit, $ttl));
            $this->assertSame($limit - $i, $limiter->peek($key, $limit, $ttl)->remaining);
        }
    }

    /**
     * The reading that matters for a response: once the quota is spent,
     * `remaining` is 0 (never negative, however far over the limit the client
     * has gone) and `retryAfter` is a usable, positive number of seconds.
     */
    public function testPeekReportsExhaustionAndARetryAfter(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('peek_exhausted');
        $limit = 2;
        $ttl = 30;

        for ($i = 0; $i < 6; ++$i) { // well past the limit
            $limiter->isLimited($key, $limit, $ttl);
        }

        $status = $limiter->peek($key, $limit, $ttl);

        $this->assertTrue($status->isExhausted());
        $this->assertSame(0, $status->remaining);
        $this->assertGreaterThan(0, $status->retryAfter);
        // Never an under-estimate, and never nonsense: at most the full window.
        $this->assertLessThanOrEqual($ttl, $status->retryAfter);
    }

    /**
     * peek()'s verdict must agree with the decision isLimited() actually
     * takes. The two are computed separately, so a drift between them would
     * make the headers lie about the very response they accompany — the
     * failure mode a caller could never detect from the outside.
     */
    public function testPeekAgreesWithTheLimitDecision(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('peek_agrees');
        $limit = 3;
        $ttl = 30;

        for ($i = 0; $i < 6; ++$i) {
            $exhaustedBefore = $limiter->peek($key, $limit, $ttl)->isExhausted();

            // isLimited() refuses exactly when peek() said there was nothing left.
            $this->assertSame($exhaustedBefore, $limiter->isLimited($key, $limit, $ttl));
        }
    }

    public function testIsBannedReflectsTheLockout(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('isbanned');
        $limit = 1;
        $maxAttempts = 2;
        $ttl = 60;
        $banTimeFrame = 60;
        $banTtl = 60;
        $offender = '203.0.113.9';
        $bystander = '198.51.100.4';

        $this->assertFalse($limiter->isBanned($key, $offender));

        $limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $offender);
        $limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $offender);
        $limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $offender);

        $this->assertTrue($limiter->isBanned($key, $offender));
        $this->assertFalse($limiter->isBanned($key, $bystander));

        $limiter->clearBan($key, $offender);
        $this->assertFalse($limiter->isBanned($key, $offender));
    }

    // -------------------------------------------------------------------------
    // isLimitedWithBan() — a ban is a lockout, and behaves identically on
    // every backend AND every algorithm.
    //
    // These tests live in the common base precisely because that uniformity is
    // the property worth protecting. They used to be three separate,
    // contradictory tests — one per algorithm — because the ban was expressed
    // by swapping $banTtl in as the rate window, and each algorithm applied a
    // changed window differently: the fixed window kept running out its old
    // one, the sliding log switched instantly, and the sliding counter
    // re-bucketed into an empty namespace and let the offender straight
    // through. Gating in front of the rate counter collapsed all three into
    // the single behaviour asserted below.
    // -------------------------------------------------------------------------

    /**
     * The request that crosses the threshold is refused, and so is every
     * request after it — no free allowance is handed out at any point, on any
     * backend.
     */
    public function testBanLocksTheClientOutFromTheRequestThatEarnsIt(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('lockout');
        $limit = 1;
        $maxAttempts = 2;
        $ttl = 2;
        $banTimeFrame = 60;
        $banTtl = 30;
        $ip = '203.0.113.9';

        $this->assertFalse($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));
        $this->assertTrue($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));  // violation 1
        $this->assertTrue($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));  // violation 2 = threshold, ban starts

        // Well past the point where the normal window would have lapsed and
        // handed out a fresh allowance. Under a lockout it makes no difference.
        sleep($ttl + 1);
        $this->assertTrue($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));
    }

    /**
     * The lockout ends on its own $banTtl seconds after it began, and is not
     * pushed further out by the banned client continuing to knock — the ban
     * marker binds its TTL when created and never renews it.
     */
    public function testBanExpiresOnItsOwnAndIsNotExtendedByFurtherRequests(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('lockout_expiry');
        $limit = 1;
        $maxAttempts = 2;
        $ttl = 2;
        $banTimeFrame = 60;
        $banTtl = 4;
        $ip = '203.0.113.9';

        $limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip);
        $limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip);
        $this->assertTrue($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));

        // Keep knocking throughout the lockout: none of these may push its end
        // further out.
        sleep(2);
        $this->assertTrue($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));

        sleep(3); // now past $banTtl from when the ban started
        $this->assertFalse($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));
    }

    /**
     * clearBan() must lift the lockout AND reset the violation count. Clearing
     * only the marker would leave the count already at $maxAttempts, so the
     * next limited request would immediately re-impose the ban — which would
     * make the method look like it worked while changing nothing durable.
     */
    public function testClearBanLiftsTheLockoutWithoutItReimposingItself(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('lockout_clear');
        $limit = 2;
        $maxAttempts = 2;
        $ttl = 60;
        $banTimeFrame = 60;
        $banTtl = 60;
        $ip = '203.0.113.9';

        for ($i = 0; $i < 4; ++$i) {
            $limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip);
        }

        $this->assertTrue($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));
        $this->assertTrue($limiter->clearBan($key, $ip));

        // A genuinely clean slate: allowed again, and $limit requests still to
        // spend before it could even become a violation.
        $this->assertFalse($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));
        $this->assertFalse($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));
    }

    /**
     * Bans are scoped to $clientIp, so one client reaching the threshold must
     * not lock out another that never did.
     */
    public function testBanIsScopedToTheOffendingClient(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('lockout_scope');
        $limit = 1;
        $maxAttempts = 2;
        $ttl = 60;
        $banTimeFrame = 60;
        $banTtl = 60;
        $offender = '203.0.113.9';
        $bystander = '198.51.100.4';

        $limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $offender);
        $limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $offender);
        $limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $offender);

        $this->assertTrue($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $offender));

        // The bystander shares $key, so it is subject to the same rate counter
        // — but it must not be serving the offender's lockout. Clearing the
        // shared counter isolates the two effects.
        $limiter->clearRateLimitedKey($key);
        $this->assertFalse($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $bystander));

        // And the offender is still locked out regardless of that reset.
        $this->assertTrue($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $offender));
    }

    /**
     * The violation counter is a fixed window starting at the FIRST violation,
     * so violations that never accumulate to $maxAttempts inside
     * $banTimeFrame are forgiven rather than remembered forever. A client that
     * misbehaves occasionally must never be banned by the slow accretion of
     * unrelated offences.
     */
    public function testViolationsExpiringBeforeTheThresholdNeverTriggerABan(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('forgiven');
        $limit = 1;
        $maxAttempts = 3;
        $ttl = 2;
        $banTimeFrame = 4;
        $banTtl = 60;
        $ip = '203.0.113.9';

        // Two violations, then wait out $banTimeFrame so the counter lapses.
        $limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip);
        $this->assertTrue($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));
        $this->assertTrue($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));

        sleep($banTimeFrame + 1);

        // Fresh slate: allowed, and the two earlier violations are gone rather
        // than sitting one short of the threshold.
        $this->assertFalse($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));
        $this->assertTrue($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip)); // violation 1 of a new window

        // Had the old violations persisted, this would already be a lockout.
        // It is merely the normal rate limit, which clearRateLimitedKey() lifts.
        $limiter->clearRateLimitedKey($key);
        $this->assertFalse($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));
    }

    /**
     * A banned client must stop feeding the rate counter entirely: the lockout
     * short-circuits before isLimited() runs. Beyond being the point of a ban
     * (a banned client costs one read, not a full count), this is what stops
     * its traffic from keeping the rate key alive indefinitely.
     *
     * Observed through behaviour rather than through storage. Asking whether
     * the rate key still physically exists is not portable: APCu reclaims
     * expired entries lazily, so a delete of a logically-expired key still
     * reports success, and the sliding-window counter keeps its buckets for
     * 2 * $ttl. What every backend does agree on is the consequence — if the
     * hammering below never reached the counter, it lapsed during the lockout
     * and the client is owed a full fresh allowance the instant the ban ends.
     * Had those requests been counted, the counter would be far above $limit
     * and the client would still be refused.
     */
    public function testBannedClientNoLongerTouchesTheRateCounter(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('lockout_nocount');
        $limit = 1;
        $maxAttempts = 2;
        $ttl = 2;
        $banTimeFrame = 60;
        $banTtl = 8; // comfortably longer than the 2 * $ttl the counter needs to lapse
        $ip = '203.0.113.9';

        $limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip);
        $limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip);
        $this->assertTrue($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));

        // Keep knocking right through the lockout, well past $ttl.
        for ($i = 0; $i < 5; ++$i) {
            sleep(1);
            $this->assertTrue($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));
        }

        sleep(4); // the lockout ends

        // Allowed straight away: the counter lapsed untouched during the ban.
        $this->assertFalse($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $ip));
    }
}
