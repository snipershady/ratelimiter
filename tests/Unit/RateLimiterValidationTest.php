<?php

declare(strict_types=1);

namespace RateLimiter\Tests\Unit;

use RateLimiter\Enum\AlgorithmEnum;
use RateLimiter\Enum\CacheEnum;
use RateLimiter\Exception\InvalidArgumentException;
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
 * Tests for input validation across all public methods.
 * Validation logic lives in AbstractRateLimiterService and is shared by all backends,
 * so APCu is used as the test backend for simplicity.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 *
 * @example ./vendor/bin/phpunit tests/Unit/RateLimiterValidationTest.php
 */
final class RateLimiterValidationTest extends AbstractTestCase
{
    private AbstractRateLimiterService $limiter;

    protected function setUp(): void
    {
        parent::setUp();
        apcu_clear_cache();
        $this->limiter = AbstractRateLimiterService::factory(CacheEnum::APCU);
    }

    // -------------------------------------------------------------------------
    // isLimited() — invalid inputs
    // -------------------------------------------------------------------------

    public function testIsLimitedEmptyKeyThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->isLimited('', 5, 60);
    }

    /**
     * empty('0') === true in PHP, so a naive `empty($key)` check would wrongly
     * reject the legitimate numeric-string key "0" (e.g. a userId cast to string).
     */
    public function testIsLimitedKeyOfLiteralZeroIsAccepted(): void
    {
        $result = $this->limiter->isLimited('0', 5, 60);
        $this->assertFalse($result);
    }

    public function testIsLimitedOverlongKeyThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->isLimited(str_repeat('a', 129), 5, 60);
    }

    public function testIsLimitedZeroTtlThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->isLimited('key', 5, 0);
    }

    public function testIsLimitedNegativeTtlThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->isLimited('key', 5, -1);
    }

    // -------------------------------------------------------------------------
    // isLimitedWithBan() — invalid inputs
    // -------------------------------------------------------------------------

    /**
     * $ttl is validated first inside isLimitedWithBan before touching the cache.
     */
    public function testIsLimitedWithBanZeroTtlThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->isLimitedWithBan('key', 5, 0, 3, 300, 3600, clientIp: null);
    }

    public function testIsLimitedWithBanNegativeTtlThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->isLimitedWithBan('key', 5, -10, 3, 300, 3600, clientIp: null);
    }

    /**
     * $banTtl is the first parameter validated inside isLimitedWithBan.
     */
    public function testIsLimitedWithBanZeroBanTtlThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->isLimitedWithBan('key', 5, 60, 3, 300, 0, clientIp: null);
    }

    public function testIsLimitedWithBanNegativeBanTtlThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->isLimitedWithBan('key', 5, 60, 3, 300, -1, clientIp: null);
    }

    public function testIsLimitedWithBanZeroBanTimeFrameThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->isLimitedWithBan('key', 5, 60, 3, 0, 3600, clientIp: null);
    }

    public function testIsLimitedWithBanNegativeBanTimeFrameThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->isLimitedWithBan('key', 5, 60, 3, -1, 3600, clientIp: null);
    }

    /**
     * $key is validated first, before any cache access, by the shared
     * isLimitedWithBan() template in AbstractRateLimiterService.
     */
    public function testIsLimitedWithBanEmptyKeyThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->isLimitedWithBan('', 5, 60, 3, 300, 3600, clientIp: null);
    }

    public function testIsLimitedWithBanOverlongClientIpThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // 46 bytes: one over the 45-byte cap (the longest possible IPv6 literal).
        $this->limiter->isLimitedWithBan('key', 5, 60, 3, 300, 3600, str_repeat('1', 46));
    }

    /**
     * maxAttempts <= 0 would otherwise make "violation count >= maxAttempts"
     * true from the very first request, applying $banTtl unconditionally.
     */
    public function testIsLimitedWithBanZeroMaxAttemptsThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->isLimitedWithBan('key', 5, 60, 0, 300, 3600, clientIp: null);
    }

    public function testIsLimitedWithBanNegativeMaxAttemptsThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->isLimitedWithBan('key', 5, 60, -3, 300, 3600, clientIp: null);
    }

    // -------------------------------------------------------------------------
    // clearRateLimitedKey() — invalid inputs and edge cases
    // -------------------------------------------------------------------------

    public function testClearRateLimitedKeyEmptyKeyThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->clearRateLimitedKey('');
    }

    /**
     * Deleting a key that does not exist must return false gracefully, not throw.
     */
    public function testClearNonExistentKeyReturnsFalse(): void
    {
        $result = $this->limiter->clearRateLimitedKey('non_existent_key_' . microtime(as_float: true));
        $this->assertFalse($result);
    }

    // -------------------------------------------------------------------------
    // clearBan() — invalid inputs and edge cases
    // -------------------------------------------------------------------------

    public function testClearBanEmptyKeyThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->clearBan('');
    }

    public function testClearBanOverlongClientIpThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->limiter->clearBan('key', str_repeat('1', 46));
    }

    /**
     * Clearing a ban that doesn't exist must return false gracefully, not throw.
     */
    public function testClearBanNonExistentKeyReturnsFalse(): void
    {
        $result = $this->limiter->clearBan('non_existent_key_' . microtime(as_float: true));
        $this->assertFalse($result);
    }

    // -------------------------------------------------------------------------
    // $limit
    // -------------------------------------------------------------------------

    /**
     * A negative limit blocks every request, exactly like 0 does — but no
     * caller ever means that. It is what a computed limit looks like after an
     * arithmetic bug, and behaving like 0 would hide it indefinitely.
     */
    public function testIsLimitedNegativeLimitThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Limit must not be negative');
        $this->limiter->isLimited('key', -1, 60);
    }

    public function testIsLimitedWithBanNegativeLimitThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->limiter->isLimitedWithBan('key', -1, 60, 3, 300, 3600, null);
    }

    /**
     * Zero, on the other hand, is a coherent way to spell "block everything
     * for this key": `count > 0` is true from the very first request. It must
     * not be swept up by the negative check.
     */
    public function testZeroLimitBlocksEveryRequestInsteadOfThrowing(): void
    {
        $this->assertTrue($this->limiter->isLimited('zero_limit', 0, 60));
    }

    /**
     * Every backend must apply the same rule, not just the fixed-window one
     * the other cases here exercise.
     */
    public function testSlidingWindowRejectsNegativeLimit(): void
    {
        $limiter = AbstractRateLimiterService::factory(CacheEnum::APCU, null, AlgorithmEnum::SLIDING_WINDOW);

        $this->expectException(InvalidArgumentException::class);
        $limiter->isLimited('key', -1, 60);
    }

    // -------------------------------------------------------------------------
    // $banTtl and $ttl are independent durations
    // -------------------------------------------------------------------------

    /**
     * A lockout shorter than the rate window is a perfectly coherent
     * configuration and must not be rejected: $banTtl is how long the client
     * is refused outright, $ttl is how wide the normal counting window is, and
     * the two never interact.
     *
     * An earlier design made the ban work by swapping $banTtl in AS the rate
     * window, which did make a short $banTtl nonsense — it handed a banned
     * client a shorter window than a well-behaved one — and that was rejected
     * here. The lockout design removed the reason for the rule, so the rule
     * had to go with it rather than linger as an unexplained restriction.
     */
    public function testBanTtlShorterThanTtlIsAccepted(): void
    {
        $this->assertFalse($this->limiter->isLimitedWithBan('short_ban', 5, 3600, 3, 300, 60, null));
    }

    // -------------------------------------------------------------------------
    // TTL upper bound
    // -------------------------------------------------------------------------

    /**
     * Without an upper bound, the sliding-window counter's derived TTLs
     * (2x $ttl for its buckets, 3x for its metadata entry) overflow into float
     * past roughly a third of PHP_INT_MAX, and the call dies with a TypeError
     * from inside a backend primitive instead of a usable error. A window
     * measured in years is meaningless for rate limiting anyway.
     */
    public function testIsLimitedOverlongTtlThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('TTL must be at most');
        $this->limiter->isLimited('key', 5, 31_536_001);
    }

    public function testIsLimitedMaximumTtlIsAccepted(): void
    {
        $this->assertFalse($this->limiter->isLimited('key_max_ttl', 5, 31_536_000));
    }

    /**
     * The overflow this guards against is reachable through the sliding-window
     * counter, not just the fixed window, so the bound must hold there too —
     * that backend is where the multiplication actually happens.
     */
    public function testSlidingWindowRejectsOverlongTtl(): void
    {
        $limiter = AbstractRateLimiterService::factory(CacheEnum::APCU, null, AlgorithmEnum::SLIDING_WINDOW);

        $this->expectException(InvalidArgumentException::class);
        $limiter->isLimited('key', 5, \PHP_INT_MAX);
    }

    public function testIsLimitedWithBanOverlongBanTtlThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->limiter->isLimitedWithBan('key', 5, 60, 3, 30, 31_536_001, null);
    }

    /**
     * $banTimeFrame is handed straight to a backend as the violation counter's
     * TTL, so it carries the same exposure and the same bound.
     */
    public function testIsLimitedWithBanOverlongTimeFrameThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('TimeFrame must be at most');
        $this->limiter->isLimitedWithBan('key', 5, 60, 3, 31_536_001, 120, null);
    }

    // -------------------------------------------------------------------------
    // $clientIp
    // -------------------------------------------------------------------------

    /**
     * $clientIp lands verbatim in a cache key and in practice comes from a
     * request header the client controls end-to-end. On Memcached a value
     * containing a space or CRLF is rejected by the protocol and surfaces as a
     * backend failure — an attacker-triggered 500 on every request.
     *
     * @param non-empty-string $clientIp
     */
    #[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'malformedClientIpProvider')]
    public function testMalformedClientIpThrowsException(string $clientIp): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Client IP must be a valid IPv4 or IPv6 address');
        $this->limiter->isLimitedWithBan('key', 5, 60, 3, 300, 3600, $clientIp);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedClientIpProvider(): iterable
    {
        yield 'space' => ['192.168.0 1'];
        yield 'CRLF injection attempt' => ["1.2.3.4\r\nset x 0 0 1"];
        yield 'null byte' => ["1.2.3.4\0"];
        yield 'not an address at all' => ['not-an-ip'];
        yield 'empty string' => [''];
        yield 'octet out of range' => ['999.1.1.1'];
    }

    /**
     * @param non-empty-string $clientIp
     */
    #[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'validClientIpProvider')]
    public function testValidClientIpIsAccepted(string $clientIp): void
    {
        $this->assertFalse($this->limiter->isLimitedWithBan('ip_ok_' . md5($clientIp), 5, 60, 3, 300, 3600, $clientIp));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validClientIpProvider(): iterable
    {
        yield 'IPv4' => ['203.0.113.9'];
        yield 'IPv6' => ['2001:db8::1'];
        yield 'IPv6 loopback' => ['::1'];
        yield 'IPv4-mapped IPv6' => ['::ffff:192.0.2.1'];
    }

    /**
     * clearBan() must reject the same values isLimitedWithBan() does, or the
     * two would disagree about which inputs are addressable at all.
     */
    public function testClearBanMalformedClientIpThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->limiter->clearBan('key', 'not-an-ip');
    }

    /**
     * IPv6 has many textual forms for one address. Used raw, each spelling
     * would key its own violation counter, letting a client shed an
     * accumulated ban just by re-spelling its own address.
     */
    public function testEquivalentIpv6SpellingsShareOneViolationCounter(): void
    {
        $key = 'ipv6_norm';

        // $limit = 0 makes every request a violation, so each call below adds
        // exactly one to whichever counter its spelling resolves to.
        foreach (['2001:db8::1', '2001:0db8:0000:0000:0000:0000:0000:0001', '2001:DB8::1'] as $spelling) {
            $this->limiter->isLimitedWithBan($key, 0, 60, 5, 300, 3600, $spelling);
        }

        // All three must have landed on the one canonical counter. Without
        // normalisation this reads 1: each spelling would have opened its own
        // counter, and a banned client could shed its record by re-spelling
        // its own address.
        $this->assertSame(3, $this->violationCount($key, '2001:db8::1'));
    }

    /**
     * IPv4 has no equivalent ambiguity and must round-trip untouched.
     */
    public function testIpv4IsUsedVerbatim(): void
    {
        $key = 'ipv4_norm';
        $this->limiter->isLimitedWithBan($key, 0, 60, 5, 300, 3600, '203.0.113.9');

        $this->assertSame(1, $this->violationCount($key, '203.0.113.9'));
    }

    /**
     * Reads the physical ban violation counter for ($key, $clientIp), mirroring
     * AbstractRateLimiterService::buildViolationCountKey(). Asserting on the
     * counter itself is what makes the normalisation test above meaningful:
     * clearBan()'s return value cannot distinguish the two cases, since it is
     * already true from the main counter alone.
     */
    private function violationCount(string $key, string $clientIp): int
    {
        return (int) apcu_fetch(
            AbstractRateLimiterService::DEFAULT_KEY_PREFIX . 'BAN_violation_count_' . $key . '_' . $clientIp
        );
    }

    // -------------------------------------------------------------------------
    // Key prefix
    // -------------------------------------------------------------------------

    /**
     * The prefix eats into the same 250-byte Memcached key budget as $key and
     * $clientIp, so it is bounded for the same reason they are — and validated
     * once at construction rather than on every call.
     */
    public function testOverlongKeyPrefixThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Key prefix must be at most');
        AbstractRateLimiterService::factory(CacheEnum::APCU, null, AlgorithmEnum::FIXED_WINDOW, str_repeat('p', 33));
    }

    /**
     * Memcached rejects keys containing whitespace or control characters
     * outright, so an unvalidated prefix would turn every single call into a
     * backend failure instead of a clear configuration error up front.
     */
    public function testKeyPrefixWithIllegalCharactersThrowsException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Key prefix may only contain');
        AbstractRateLimiterService::factory(CacheEnum::APCU, null, AlgorithmEnum::FIXED_WINDOW, "bad prefix\r\n");
    }

    /**
     * An empty prefix is a deliberate opt-out for a backend dedicated to the
     * limiter, not a mistake — it must not be rejected alongside the malformed
     * ones above.
     */
    public function testEmptyKeyPrefixIsAccepted(): void
    {
        $limiter = AbstractRateLimiterService::factory(CacheEnum::APCU, null, AlgorithmEnum::FIXED_WINDOW, '');

        $this->assertFalse($limiter->isLimited('unprefixed', 5, 60));
        $this->assertSame(1, apcu_fetch('unprefixed'));
    }
}
