<?php

declare(strict_types=1);

namespace RateLimiter\Service;

use Predis\Client;
use RateLimiter\Adapter\PhpRedisAdapter;
use RateLimiter\Adapter\PredisAdapter;
use RateLimiter\Enum\AlgorithmEnum;
use RateLimiter\Enum\CacheEnum;
use RateLimiter\Exception\InvalidArgumentException;
use RateLimiter\RateLimitStatus;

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
 * Base class for all rate limiter backends. Provides shared input-validation
 * helpers and the backward-compatible factory() entry point.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
abstract class AbstractRateLimiterService implements RateLimiterInterface
{
    /**
     * Namespace applied to every key this library writes, so the limiter's
     * counters can never land on top of whatever else the application keeps
     * in the same APCu segment, Memcached pool or Redis database.
     *
     * Without it, a $key that happens to match an application key is not a
     * theoretical collision but an immediate fault: on Redis, INCR against an
     * existing hash or list aborts the request with WRONGTYPE, and on
     * APCu/Memcached — which have no type system to object — the limiter
     * silently increments the application's own value, corrupting it while
     * reading a meaningless count back. The reverse direction is just as bad:
     * clearRateLimitedKey() issues an unconditional delete of the composed
     * key, which without a namespace is a delete of a caller-named entry in
     * shared storage.
     *
     * @see AbstractRateLimiterService::__construct() to override it
     */
    public const string DEFAULT_KEY_PREFIX = 'rl:';

    /**
     * Bounds $key so that the composed internal ban-tracking key
     * (prefix + "BAN_violation_count_" + key + "_" + clientIp, see
     * buildViolationCountKey()) stays safely under Memcached's hard 250-byte
     * key limit, and guards every backend against unbounded key-space growth
     * from a caller-controlled $key.
     */
    private const int MAX_KEY_LENGTH = 128;

    /**
     * Generous enough for any IPv6 literal (45 bytes covers the longest form,
     * including an IPv4-mapped suffix), while still rejecting a caller who
     * mistakenly passes an unbounded string (e.g. a raw X-Forwarded-For
     * header) as $clientIp.
     */
    private const int MAX_CLIENT_IP_LENGTH = 45;

    /**
     * Leaves the 250-byte Memcached budget intact for the longest key this
     * library composes: 32 + 20 ("BAN_violation_count_") + 128 ($key) + 1 +
     * 45 ($clientIp) = 226 bytes.
     */
    private const int MAX_KEY_PREFIX_LENGTH = 32;

    /**
     * One year. An upper bound is needed because the sliding-window counter
     * derives further TTLs from this one (2x for the buckets, 3x for the
     * metadata entry): past roughly a third of PHP_INT_MAX those products
     * overflow into float and the call dies with a TypeError deep inside a
     * backend primitive, and Memcached's normalizeTtl() has the same exposure
     * on time() + $ttl. A window measured in years is meaningless for rate
     * limiting anyway, so rejecting it up front costs nothing and turns a
     * confusing crash into a clear message.
     */
    private const int MAX_TTL = 31_536_000;

    private readonly string $keyPrefix;

    /**
     * @param string $keyPrefix <p>Namespace for every key written by this limiter. Defaults to
     *                          {@see DEFAULT_KEY_PREFIX}. Pass a distinct value to keep several
     *                          limiters apart in one cache, or '' to opt out of namespacing
     *                          entirely — only safe when the backend is dedicated to this limiter.</p>
     *
     * @throws InvalidArgumentException
     */
    public function __construct(string $keyPrefix = self::DEFAULT_KEY_PREFIX)
    {
        $this->checkKeyPrefix($keyPrefix);

        $this->keyPrefix = $keyPrefix;
    }

    /**
     * @param string $key   <p>Name of the function you want to limit. You can use __FUNCTION__ or __METHOD__ inside a subroutine to avoid collision</p>
     * @param int    $limit <p>Limit</p>
     * @param int    $ttl   <p>Timeframe</p>
     */
    #[\Override]
    abstract public function isLimited(string $key, int $limit, int $ttl): bool;

    /**
     * <p>Context: It is necessary to limit access to a specific function, but you are receiving more requests than you'd want to accept from the same client, so you want to punish the client more than the other.
     *
     * </p>
     *
     * A ban is a LOCKOUT, not a longer window: once a client has been limited
     * $maxAttempts times within $banTimeFrame seconds, every request from it
     * is refused outright for the next $banTtl seconds, whatever the rate
     * counter says. The four parameters are therefore fully orthogonal —
     * $ttl sizes the normal window, $banTimeFrame the observation window that
     * counts violations, $maxAttempts the trigger, $banTtl the lockout — which
     * is exactly the model the README always described.
     *
     * The previous design expressed the ban by swapping $banTtl in as the rate
     * window instead. That conflated "how long the punishment lasts" with "how
     * wide the counting window is", and because each algorithm applies a
     * changed window differently, the same call produced three different
     * behaviours at the moment the threshold was crossed: the fixed window
     * kept running out its old window, the sliding log blocked immediately,
     * and the sliding counter re-bucketed into an empty namespace and let the
     * offending client straight through — briefly *less* limited for having
     * earned a ban. Gating in front of isLimited() removes the divergence by
     * construction: the ban no longer touches the rate counter at all, so it
     * cannot interact with how any algorithm stores one.
     *
     * Shared template for all backends: they only implement how to read and
     * atomically bump an expiring counter (readCounter() / bumpCounter()),
     * which serves both the violation counter and the ban marker. This keeps
     * the ban algorithm itself in one place instead of hand-duplicated per
     * backend, where a fix applied to one could be missed in the others.
     *
     * Concurrency: the ban decision is made from bumpCounter()'s atomically
     * returned post-increment value, so concurrent requests crossing the
     * threshold together all observe it and all set the marker. That is
     * harmless — bumpCounter() binds a TTL only when it creates the key, so
     * the lockout runs $banTtl from the first crossing and later ones neither
     * extend nor restart it. The earlier design read the counter *before*
     * incrementing, which left a genuine window where racing requests each
     * picked the wrong ttl; there is nothing left to race here.
     *
     * @param string      $key          <p>Name of the function you want to limit. You can use __FUNCTION__ or __METHOD__ inside a subroutine to avoid collision</p>
     * @param int         $limit        <p>Limit</p>
     * @param int         $ttl          <p>Timeframe</p>
     * @param int         $maxAttempts  <p>Maximum attempts before a client will receive a ban</p>
     * @param int         $banTimeFrame <p>Timeframe during a client cannot be limited more than the max attempts number</p>
     * @param int         $banTtl       <p>How long the lockout lasts once the client is flagged</p>
     * @param string|null $clientIp     <p>Useful to ban a specific client from a function</p>
     */
    #[\Override]
    public function isLimitedWithBan(string $key, int $limit, int $ttl, int $maxAttempts, int $banTimeFrame, int $banTtl, ?string $clientIp): bool
    {
        $this->checkIsLimitedArguments($key, $limit, $ttl);
        $this->checkClientIp($clientIp);
        $this->checkMaxAttempts($maxAttempts);
        $this->checkTTL($banTtl);
        $this->checkTimeFrame($banTimeFrame);

        // Serving a lockout: refuse without consulting — or feeding — the rate
        // counter. Skipping it is the point of a ban rather than an
        // optimisation: a banned client costs one read per request instead of
        // a full count, and its traffic stops keeping the rate key alive.
        if ($this->readCounter($this->buildBanKey($key, $clientIp)) > 0) {
            return true;
        }

        if (!$this->isLimited($key, $limit, $ttl)) {
            return false;
        }

        $violations = $this->bumpCounter($this->buildViolationCountKey($key, $clientIp), $banTimeFrame);

        if ($violations >= $maxAttempts) {
            $this->bumpCounter($this->buildBanKey($key, $clientIp), $banTtl);
        }

        return true;
    }

    /**
     * {@inheritDoc}
     *
     * Assembled here from two backend primitives so the arithmetic that turns
     * a raw count into "remaining" and "retryAfter" — the part a caller will
     * put straight into a response header — is written once rather than five
     * times.
     */
    #[\Override]
    public function peek(string $key, int $limit, int $ttl): RateLimitStatus
    {
        $this->checkIsLimitedArguments($key, $limit, $ttl);

        $used = $this->peekUsage($key, $ttl);
        $remaining = max(0, $limit - $used);

        return new RateLimitStatus(
            limit: $limit,
            used: $used,
            // Quota still available means there is nothing to wait for, so
            // retryAfter is 0 regardless of when the window happens to roll.
            remaining: $remaining,
            retryAfter: $remaining > 0 ? 0 : $this->peekResetSeconds($key, $ttl),
        );
    }

    #[\Override]
    public function isBanned(string $key, ?string $clientIp = null): bool
    {
        $this->checkKey($key);
        $this->checkClientIp($clientIp);

        return $this->readCounter($this->buildBanKey($key, $clientIp)) > 0;
    }

    /**
     * <p>Requests counted against $key inside the current window, WITHOUT
     * consuming any. Returns 0 for a key with no activity.</p>.
     *
     * <p>This is the same quantity isLimited() compares against $limit, so an
     * implementation that computes it differently would make peek() disagree
     * with the decisions actually being taken.</p>
     */
    abstract protected function peekUsage(string $key, int $ttl): int;

    /**
     * <p>Seconds until $key's quota is expected to be available again.</p>.
     *
     * <p>Only ever consulted once the quota is known to be spent, so an
     * implementation need not handle the "nothing recorded" case specially —
     * though returning $ttl there is the correct conservative answer anyway.</p>
     *
     * <p>Implementations that cannot determine this exactly must OVER-estimate
     * (returning the full $ttl is always safe). Under-estimating sends a
     * client back before its quota exists, which is the one error a
     * `Retry-After` must not make.</p>
     */
    abstract protected function peekResetSeconds(string $key, int $ttl): int;

    /**
     * <p>Returns the current value of the expiring counter at $counterKey, or 0
     * if it doesn't exist yet. Never creates the key.</p>.
     *
     * <p>Used for both counters this class maintains: the ban violation count
     * and the ban marker itself, which is simply a counter whose existence
     * means "locked out".</p>
     */
    abstract protected function readCounter(string $counterKey): int;

    /**
     * <p>Atomically increments the expiring counter at $counterKey and returns
     * its new value. Implementations must bind $ttl on creation ONLY — the
     * window is fixed from the first write and must never be renewed by later
     * ones.</p>.
     *
     * <p>That create-only rule is what gives both callers their semantics:
     * the violation counter forgives a client $banTimeFrame seconds after its
     * first offence rather than after its last, and the ban marker expires
     * $banTtl seconds after the lockout began rather than being extended
     * every time the banned client knocks again.</p>
     *
     * <p>The returned count is the true, atomically-observed value at the
     * moment of increment (unlike readCounter(), which is a plain read and can
     * be stale under concurrency). Callers must not discard it if they need an
     * accurate reading of whether this exact call crossed a threshold.</p>
     */
    abstract protected function bumpCounter(string $counterKey, int $ttl): int;

    /**
     * <p>Deletes $counterKey. Returns true if a key was actually removed.</p>.
     */
    abstract protected function deleteKey(string $counterKey): bool;

    /**
     * <p>Delete the limited key</p>.
     *
     * @param string $key <p>key to set free from limiter</p>
     */
    #[\Override]
    abstract public function clearRateLimitedKey(string $key): bool;

    /**
     * <p>Clear an active ban: deletes the lockout marker, the violation
     * counter, and the request counter for $key, so the next request is
     * treated as the first in a fresh window instead of being refused or
     * immediately re-triggering the ban.</p>.
     *
     * <p>All three matter. Dropping only the marker would leave a violation
     * count already at $maxAttempts, so the very next limited request would
     * re-impose the lockout; dropping only the counters would leave the
     * marker still refusing everything.</p>
     *
     * <p>Implemented once here rather than per backend: every backend already
     * supplies clearRateLimitedKey() and deleteKey(), which is all this
     * needs. It used to be four near-identical copies — exactly the shape in
     * which one of them silently drifts (the "clearBan on a never-banned key"
     * gap that existed only for APCu was of that kind).</p>
     *
     * @param string      $key      <p>key to unban</p>
     * @param string|null $clientIp <p>must match the value passed to isLimitedWithBan(), if any</p>
     */
    #[\Override]
    public function clearBan(string $key, ?string $clientIp = null): bool
    {
        $this->checkKey($key);
        $this->checkClientIp($clientIp);

        $mainCleared = $this->clearRateLimitedKey($key);
        $violationCleared = $this->deleteKey($this->buildViolationCountKey($key, $clientIp));
        $banCleared = $this->deleteKey($this->buildBanKey($key, $clientIp));

        return $mainCleared || $violationCleared || $banCleared;
    }

    /**
     * <p>Applies the configured namespace to a caller-supplied $key, producing
     * the actual key written to the cache backend. Every backend must route
     * its main counter through this — a key that skips it is a key that can
     * collide with application data (see {@see DEFAULT_KEY_PREFIX}).</p>.
     */
    protected function cacheKey(string $key): string
    {
        return $this->keyPrefix . $key;
    }

    /**
     * <p>Builds the internal cache key used to track ban violations for $key,
     * optionally scoped to $clientIp so each IP gets its own counter. Mirrors
     * the key naming used by isLimitedWithBan() in each backend, and carries
     * the same namespace as {@see cacheKey()}.</p>.
     *
     * <p>$clientIp is canonicalised here rather than at either call site, so
     * isLimitedWithBan() and clearBan() cannot disagree about which counter a
     * given address maps to — a mismatch would leave clearBan() deleting a key
     * nobody writes, silently failing to lift the ban.</p>
     */
    protected function buildViolationCountKey(string $key, ?string $clientIp): string
    {
        return $this->buildBanScopedKey('BAN_violation_count_', $key, $clientIp);
    }

    /**
     * <p>Builds the internal cache key whose mere existence means "this client
     * is locked out of $key right now". Scoped to $clientIp on exactly the
     * same terms as {@see buildViolationCountKey()}, so a ban applies to the
     * same client the violations were counted against.</p>.
     */
    protected function buildBanKey(string $key, ?string $clientIp): string
    {
        return $this->buildBanScopedKey('BAN_active_', $key, $clientIp);
    }

    private function buildBanScopedKey(string $marker, string $key, ?string $clientIp): string
    {
        $clientIp = $this->normalizeClientIp($clientIp);

        return null !== $clientIp
            ? $this->cacheKey($marker . $key . '_' . $clientIp)
            : $this->cacheKey($marker . $key);
    }

    /**
     * <p>Validates the three arguments every isLimited() implementation receives.
     * Bundled into one call so each backend performs the identical checks in the
     * identical order, instead of five hand-maintained copies where a newly
     * added check can silently reach only some of them.</p>.
     *
     * @throws InvalidArgumentException
     */
    protected function checkIsLimitedArguments(string $key, int $limit, int $ttl): void
    {
        $this->checkKey($key);
        $this->checkLimit($limit);
        $this->checkTTL($ttl);
    }

    /**
     * <p>Verify if <b>$limit</b> parameter is not negative. Throws InvalidArgumentException</p>.
     *
     * Zero is deliberately allowed: `count > 0` is true from the very first
     * request, which is a coherent way to spell "block everything for this
     * key". A negative limit blocks everything too, but no caller ever means
     * that — it is what a computed limit looks like after an arithmetic bug,
     * and silently behaving like 0 would hide it.
     *
     * There is no upper bound. Unlike a TTL, a large limit stays meaningful
     * (a busy API really may allow millions of requests per window); note only
     * that the Redis sliding log sizes its memory cap from this value, so an
     * enormous limit permits an equally large sorted set.
     *
     * @throws InvalidArgumentException
     */
    protected function checkLimit(int $limit): void
    {
        if ($limit < 0) {
            throw new InvalidArgumentException(\sprintf('Limit must not be negative, %d given', $limit));
        }
    }

    /**
     * <p>Verify if <b>ttl</b> parameter is a positive integer within {@see MAX_TTL}.
     * Throws InvalidArgumentException</p>.
     *
     * @throws InvalidArgumentException
     */
    protected function checkTTL(int $ttl): void
    {
        if (!$this->isPositiveInteger($ttl)) {
            throw new InvalidArgumentException(\sprintf('TTL must be a positive integer, %d given', $ttl));
        }

        if ($ttl > self::MAX_TTL) {
            throw new InvalidArgumentException(\sprintf('TTL must be at most %d seconds, %d given', self::MAX_TTL, $ttl));
        }
    }

    /**
     * <p>Verify if <b>$timeFrame</b> parameter is a positive integer within {@see MAX_TTL}.
     * Throws InvalidArgumentException</p>.
     *
     * The same upper bound as checkTTL() applies: $banTimeFrame is handed
     * straight to a backend as the violation counter's TTL.
     *
     * @throws InvalidArgumentException
     */
    protected function checkTimeFrame(int $timeFrame): void
    {
        if (!$this->isPositiveInteger($timeFrame)) {
            throw new InvalidArgumentException(\sprintf('TimeFrame must be a positive integer, %d given', $timeFrame));
        }

        if ($timeFrame > self::MAX_TTL) {
            throw new InvalidArgumentException(\sprintf('TimeFrame must be at most %d seconds, %d given', self::MAX_TTL, $timeFrame));
        }
    }

    /**
     * <p>Verify if <b>$maxAttempts</b> parameter is positive integer. Throws InvalidArgumentException</p>.
     *
     * A non-positive value would make the "violation count >= maxAttempts" check
     * true from the very first request, applying $banTtl unconditionally instead
     * of after genuine repeated offences.
     *
     * @throws InvalidArgumentException
     */
    protected function checkMaxAttempts(int $maxAttempts): void
    {
        if (!$this->isPositiveInteger($maxAttempts)) {
            throw new InvalidArgumentException(\sprintf('MaxAttempts must be a positive integer, %d given', $maxAttempts));
        }
    }

    /**
     * <p>Verify if <b>key</b> parameter is not empty and not unreasonably long. Throws InvalidArgumentException</p>.
     *
     * @throws InvalidArgumentException
     */
    protected function checkKey(string $key): void
    {
        if ('' === $key) {
            throw new InvalidArgumentException(\sprintf('Key cannot be empty, %s given, instead', $key));
        }

        if (\strlen($key) > self::MAX_KEY_LENGTH) {
            throw new InvalidArgumentException(\sprintf('Key must be at most %d bytes, %d given', self::MAX_KEY_LENGTH, \strlen($key)));
        }
    }

    /**
     * <p>Verify that <b>$clientIp</b>, when provided, really is an IP address.
     * Throws InvalidArgumentException</p>.
     *
     * This value ends up verbatim in a cache key, and in practice it comes
     * from a request header (X-Forwarded-For, X-Real-IP) that a client
     * controls end-to-end. A length check alone let anything through: on
     * Memcached, a value containing a space or CRLF is rejected by the
     * protocol and surfaces as a backend failure — i.e. an attacker-triggered
     * 500 on every request — while on Redis and APCu arbitrary values simply
     * accumulate as distinct counters.
     *
     * Accepting only a well-formed IP closes both, and costs nothing: no valid
     * IP literal contains a character any backend objects to.
     *
     * @throws InvalidArgumentException
     */
    protected function checkClientIp(?string $clientIp): void
    {
        if (null === $clientIp) {
            return;
        }

        // Checked first purely for the error message: it names the actual
        // mistake behind an overlong value (a whole X-Forwarded-For chain
        // passed straight through) instead of the generic "not an IP".
        if (\strlen($clientIp) > self::MAX_CLIENT_IP_LENGTH) {
            throw new InvalidArgumentException(\sprintf('Client IP must be at most %d bytes, %d given', self::MAX_CLIENT_IP_LENGTH, \strlen($clientIp)));
        }

        if (false === filter_var($clientIp, \FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException(\sprintf('Client IP must be a valid IPv4 or IPv6 address, "%s" given', $clientIp));
        }
    }

    /**
     * <p>Collapses an IP address to a single canonical spelling, so the same
     * client always lands on the same violation counter.</p>.
     *
     * IPv6 has many textual forms for one address (`::1`,
     * `0:0:0:0:0:0:0:1`, `2001:DB8::1` vs `2001:db8::1`). Used raw, each
     * spelling would key its own counter, letting a client shed an accumulated
     * ban just by re-spelling its own address — the ban is scoped by this
     * value, so a different key means a fresh, empty violation count.
     *
     * inet_pton() reduces the address to its bytes and inet_ntop() writes back
     * the one canonical form, so all spellings converge. IPv4 has no such
     * ambiguity and round-trips unchanged. A malformed value cannot reach
     * this method ({@see checkClientIp()} rejects it first); if one somehow
     * did, it is passed through untouched rather than silently rewritten.
     */
    protected function normalizeClientIp(?string $clientIp): ?string
    {
        if (null === $clientIp) {
            return null;
        }

        $packed = inet_pton($clientIp);

        if (false === $packed) {
            return $clientIp;
        }

        $canonical = inet_ntop($packed);

        return false === $canonical ? $clientIp : $canonical;
    }

    /**
     * <p>Verify that the configured key prefix fits the Memcached key budget and
     * contains only characters every backend accepts verbatim. Throws
     * InvalidArgumentException</p>.
     *
     * Memcached in particular rejects keys containing whitespace or control
     * characters outright, so an unvalidated prefix would turn every single
     * call into a backend failure rather than a clear configuration error at
     * construction time.
     *
     * @throws InvalidArgumentException
     */
    private function checkKeyPrefix(string $keyPrefix): void
    {
        if (\strlen($keyPrefix) > self::MAX_KEY_PREFIX_LENGTH) {
            throw new InvalidArgumentException(\sprintf('Key prefix must be at most %d bytes, %d given', self::MAX_KEY_PREFIX_LENGTH, \strlen($keyPrefix)));
        }

        if (1 !== preg_match('/^[A-Za-z0-9_.:-]*$/', $keyPrefix)) {
            throw new InvalidArgumentException(\sprintf('Key prefix may only contain letters, digits, "_", ".", ":" and "-", "%s" given', $keyPrefix));
        }
    }

    /**
     * $algorithmEnum and $keyPrefix both default to the previous behaviour, so
     * every existing call site keeps compiling and behaving exactly as before
     * — they are pure additions to the factory, not changes to it.
     *
     * @param string $keyPrefix <p>see {@see __construct()}</p>
     *
     * @throws InvalidArgumentException <p>if $client does not match $cacheEnum, or $keyPrefix is unusable</p>
     */
    public static function factory(CacheEnum $cacheEnum, Client|\Redis|\Memcached|null $client = null, AlgorithmEnum $algorithmEnum = AlgorithmEnum::FIXED_WINDOW, string $keyPrefix = self::DEFAULT_KEY_PREFIX): self
    {
        return match ($algorithmEnum) {
            AlgorithmEnum::FIXED_WINDOW => match ($cacheEnum) {
                CacheEnum::APCU => new RateLimiterServiceAPCu($keyPrefix),
                CacheEnum::REDIS => new RateLimiterServiceRedis(
                    new PredisAdapter($client instanceof Client ? $client : throw new InvalidArgumentException('Predis\Client required for REDIS backend. Install it with: composer require predis/predis')),
                    $keyPrefix
                ),
                CacheEnum::PHP_REDIS => new RateLimiterServiceRedis(
                    new PhpRedisAdapter($client instanceof \Redis ? $client : throw new InvalidArgumentException('\Redis instance required for PHP_REDIS backend. It comes from the ext-redis extension')),
                    $keyPrefix
                ),
                CacheEnum::MEMCACHED => new RateLimiterServiceMemcached(
                    $client instanceof \Memcached ? $client : throw new InvalidArgumentException('\Memcached instance required for MEMCACHED backend. It comes from the ext-memcached extension'),
                    $keyPrefix
                ),
            },
            AlgorithmEnum::SLIDING_WINDOW => match ($cacheEnum) {
                CacheEnum::APCU => new RateLimiterServiceAPCuSlidingWindow($keyPrefix),
                CacheEnum::REDIS => new RateLimiterServiceRedisSlidingWindow(
                    new PredisAdapter($client instanceof Client ? $client : throw new InvalidArgumentException('Predis\Client required for REDIS backend. Install it with: composer require predis/predis')),
                    $keyPrefix
                ),
                CacheEnum::PHP_REDIS => new RateLimiterServiceRedisSlidingWindow(
                    new PhpRedisAdapter($client instanceof \Redis ? $client : throw new InvalidArgumentException('\Redis instance required for PHP_REDIS backend. It comes from the ext-redis extension')),
                    $keyPrefix
                ),
                CacheEnum::MEMCACHED => new RateLimiterServiceMemcachedSlidingWindow(
                    $client instanceof \Memcached ? $client : throw new InvalidArgumentException('\Memcached instance required for MEMCACHED backend. It comes from the ext-memcached extension'),
                    $keyPrefix
                ),
            },
        };
    }

    private function isPositiveInteger(int $value): bool
    {
        return $value > 0;
    }
}
