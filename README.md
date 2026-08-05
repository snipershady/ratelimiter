# Rate Limiter

[![CI](https://github.com/snipershady/ratelimiter/actions/workflows/ci.yml/badge.svg)](https://github.com/snipershady/ratelimiter/actions/workflows/ci.yml)
[![PHP Version](https://img.shields.io/badge/php-%5E8.3-8892BF.svg)](https://php.net/)
[![License](https://img.shields.io/badge/license-GPL--3.0-blue.svg)](https://www.gnu.org/licenses/gpl-3.0.html)
[![Packagist](https://img.shields.io/packagist/v/snipershady/ratelimiter.svg)](https://packagist.org/packages/snipershady/ratelimiter)

A free and easy-to-use rate limiter for PHP applications.

## Table of Contents

- [Context](#context)
- [Installation](#installation)
- [Requirements](#requirements)
- [Choosing a Backend](#choosing-a-backend)
  - [Predis vs PhpRedis (`ext-redis`)](#predis-vs-phpredis-ext-redis)
- [Algorithms](#algorithms)
- [API Reference](#api-reference)
  - [A ban is a lockout](#a-ban-is-a-lockout)
  - [Observability: `peek()`](#peekstring-key-int-limit-int-ttl-ratelimitstatus)
  - [Key Namespacing](#key-namespacing)
  - [Error Handling](#error-handling)
- [Usage Examples](#usage-examples)
- [Symfony Integration](#symfony-integration)
- [Development](#development)
- [License](#license)
- [Author](#author)

## Context

You need to limit network traffic access to a specific function in a specific timeframe.
Rate limiting may help to stop some kinds of malicious activity such as brute force attacks, DDoS, and API abuse.

## Installation

```bash
composer require snipershady/ratelimiter
```

## Requirements

### Composer packages

| Package | Version | Notes |
|---------|---------|-------|
| PHP | ^8.3 | minimum version |
| predis/predis | ^3.2 | required only for `CacheEnum::REDIS` |

### System extensions

Native PHP extensions are not managed by Composer. Install only the ones needed by the backends you use.

| Extension | Required by |
|-----------|-------------|
| ext-apcu | `CacheEnum::APCU` |
| ext-redis | `CacheEnum::PHP_REDIS` |
| ext-memcached | `CacheEnum::MEMCACHED` |

### Server versions

| Server | Version | Notes |
|--------|---------|-------|
| Redis | **>= 7.0** | required by both `CacheEnum::REDIS` and `CacheEnum::PHP_REDIS` |
| Memcached | >= 1.4 | no version-specific feature is used |

> **Redis 7.0 is a hard requirement**, not a recommendation. The limiter binds the
> expiry of its counters with `EXPIRE ... NX`, a flag introduced in Redis 7.0. `NX`
> is what makes binding the window idempotent: it can be issued on every request,
> is a no-op once the window is set, and heals a counter that a crash left
> incremented but without a TTL — which a plain "increment, then conditionally
> expire" sequence cannot guarantee. On an older server the command is rejected and
> the limiter raises a [`BackendException`](#error-handling) rather than degrading
> quietly: a counter that never receives a TTL never expires, so it would sit
> permanently above `$limit` and lock out all traffic for that key forever.

### Debian / Ubuntu

```bash
PHP_VER=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')

# APCu
apt-get install php${PHP_VER}-apcu

# Redis (php-redis native extension)
apt-get install php${PHP_VER}-redis

# Memcached (php-memcached native extension — note the 'd')
apt-get install php${PHP_VER}-memcached
```

### CLI Usage

For CLI usage, remember to enable APCu in your `php.ini`:

```ini
apc.enable_cli=1
```

## Choosing a Backend

| Backend | Enum | External server? | Shared across app servers? | Survives a restart? | Exact sliding window? |
|---------|------|:---:|:---:|:---:|:---:|
| APCu | `CacheEnum::APCU` | No | No — one counter per PHP process/host | No | No (approximation only) |
| Memcached | `CacheEnum::MEMCACHED` | Yes | Yes | No — cleared on Memcached restart | No (approximation only) |
| Redis via Predis | `CacheEnum::REDIS` | Yes | Yes | Optional (Redis persistence) | Yes |
| Redis via PhpRedis | `CacheEnum::PHP_REDIS` | Yes | Yes | Optional (Redis persistence) | Yes |

All four implement the exact same `RateLimiterInterface`, so switching backend is a
one-line change to the `factory()` call — nothing else in your code needs to change.

**APCu**
- ✅ Zero network latency — reads/writes are in-process shared memory, no round-trip.
- ✅ Nothing to install or operate beyond the `ext-apcu` extension.
- ❌ Not shared across multiple web servers or containers — each instance enforces its
  own, independent limit. Don't use it behind a load balancer unless per-instance
  limiting is actually what you want.
- ❌ Counters are lost whenever the PHP process/worker restarts (deploys, PHP-FPM
  reloads).
- ❌ Only the two-bucket sliding-window *approximation* is available (see
  [Algorithms](#algorithms)), never the exact log.

**Memcached**
- ✅ Shared across every application server pointed at the same Memcached instance —
  good fit if you already run Memcached for object caching.
- ✅ Low operational overhead compared to Redis for a simple counter workload.
- ❌ No exact sliding-window log — same bucket approximation as APCu.
- ❌ No persistence or replication — a Memcached restart silently clears every counter,
  including active bans.

**Redis (`CacheEnum::REDIS` via Predis, or `CacheEnum::PHP_REDIS` via the native extension)**
- ✅ The only backend offering the **exact** sliding-window log (Redis sorted sets) — no
  boundary-burst approximation at all.
- ✅ Optional persistence (RDB/AOF) and replication if counters — including active
  bans — need to survive a restart.
- ✅ Rich enough primitives (`MULTI`/`EXEC`, `EXPIRE ... NX`) to back the atomic
  self-healing behaviour described in the [API Reference](#api-reference).
- ❌ Requires running and operating a Redis server (or a managed instance).
- ❌ Slightly higher latency than APCu's in-process reads, due to the network round-trip.

### Predis vs PhpRedis (`ext-redis`)

Both `CacheEnum::REDIS` and `CacheEnum::PHP_REDIS` talk to the same Redis server and
expose identical rate-limiting behaviour through this library — the difference is purely
in the PHP client underneath (`RateLimiter\Adapter\PredisAdapter` vs
`RateLimiter\Adapter\PhpRedisAdapter`).

| Aspect | Predis (`CacheEnum::REDIS`) | PhpRedis (`CacheEnum::PHP_REDIS`) |
|--------|------------------------------|-------------------------------------|
| Implementation | Pure PHP, distributed as a Composer package | C extension (`ext-redis`), compiled into the PHP runtime |
| Installing it | `composer require predis/predis` — works anywhere Composer works | `pecl install redis` or a distro package (e.g. `php8.3-redis`), plus enabling it in `php.ini` — needs server/root access |
| Raw performance | Slower — the RESP protocol is parsed in userland PHP | Faster — protocol parsing happens in C, less overhead per command |
| Persistent connections | Supported (`'persistent' => true`), reimplemented in userland | Supported natively via `pconnect()`, backed by the extension's own connection pool |
| How failures reach your code | Predis throws `Predis\PredisException` subclasses; `PredisAdapter` translates them | php-redis never throws — it returns `false` and records `getLastError()`; `PhpRedisAdapter` inspects both |
| Best for | Environments where you can't install PHP extensions: shared hosting, minimal Docker base images, quick prototyping | Environments where you control the PHP build and want the lowest possible per-request latency |

> Despite the row above, **both adapters present the identical error contract to your
> code**: every backend failure surfaces as a `RateLimiter\Exception\BackendException`,
> with the original client exception attached as `getPrevious()`. A single
> `catch (BackendException $e)` is correct for all four backends — see
> [Error Handling](#error-handling).

## Algorithms

| Algorithm | Enum | Description |
|-----------|------|--------------|
| Fixed window | `AlgorithmEnum::FIXED_WINDOW` (default) | A single counter per key, reset when its TTL expires. Simple and cheap, but allows up to 2x `$limit` requests to pass across a single window boundary. |
| Sliding window | `AlgorithmEnum::SLIDING_WINDOW` | Smooths that boundary-burst problem. See below for the precision trade-off between backends. |

Select the algorithm with a fourth, optional argument to `factory()` — every existing call site that omits it keeps compiling and behaving exactly as before:

```php
use RateLimiter\Enum\AlgorithmEnum;

$limiter = AbstractRateLimiterService::factory(CacheEnum::PHP_REDIS, $redis, AlgorithmEnum::SLIDING_WINDOW);
```

`isLimited()`, `isLimitedWithBan()`, `clearRateLimitedKey()` and `clearBan()` keep the exact same signatures regardless of algorithm — only the object `factory()` hands you changes.

### Sliding window precision differs by backend

`AlgorithmEnum::SLIDING_WINDOW` is implemented differently depending on the backend, because each one offers different primitives:

- **Redis (`REDIS` / `PHP_REDIS`)** — an **exact** sliding-window log: every request's timestamp is recorded in a per-key sorted set, and only requests within the trailing `$ttl` seconds are ever counted. No approximation. The sorted set is capped at `$limit + 1` entries per key, which bounds its memory without affecting the answer (see below).
- **Memcached / APCu** — a **sliding window counter**: an O(1)-memory approximation using two counters (the current and previous `$ttl`-sized bucket), combined with a linear decay weight. This smooths the fixed window's boundary burst down to a small, bounded overcount, without the unbounded memory growth (or a CAS-loop that can spin forever) that an exact log would require on these backends.

Practical consequence: the **same** `($key, $limit, $ttl)` triple can allow a slightly different number of requests across a window boundary depending on which backend you pick. Neither backend is "wrong" — Redis just affords a data structure (sorted sets) that Memcached/APCu don't, and the counter approximation's error is small and bounded (never worse than the fixed window's own 2x-at-the-boundary behavior).

The ban bookkeeping (`isLimitedWithBan()`'s `$maxAttempts`/`$banTimeFrame` tracking, and the lockout itself) is **always** fixed-window, on every backend and every algorithm — banning is a hard, deliberate action, not something that benefits from smoothing. The choice of algorithm therefore changes how requests are *counted*, never how a ban *behaves*; see [A ban is a lockout](#a-ban-is-a-lockout).

#### Memory of the Redis sliding log

The sorted set behind the Redis sliding log is trimmed to the `$limit + 1` newest entries
still inside the window, on every call, inside the same transaction that records the
request. That is the smallest number that still distinguishes "exactly at the limit" from
"over it", so the answer stays exact while the storage per key stays bounded by `$limit`
rather than by traffic.

The cap is not an optimisation. Without it the set grows once per request for as long as a
client keeps knocking — *including* for requests that are already being blocked, which also
keep refreshing the key's `EXPIRE`, so it never gets the chance to fall out on its own. A
single key under sustained load reached 20 000 members and ~3 MB in testing and would have
kept going; a handful of such keys is enough to push a Redis instance into eviction or OOM.
The fixed-window and bucket-counter algorithms have no equivalent exposure — they store one
integer per key regardless of traffic.

> **Known limitation:** for the Memcached/APCu sliding window counter, calling `isLimited()` with two *different* `$ttl` values for the same `$key` switches to a different internal bucket namespace. The old namespace is left to expire on its own rather than eagerly deleted — eager deletion would mean a scan, or a second metadata entry per `$ttl` ever used, to reclaim keys that are already self-expiring. In practice a `$key` alternating between two `$ttl` values in quick succession may see a small, temporary residual count from the abandoned namespace for up to that namespace's own `2 * $ttl` seconds — never longer, and never a permanent leak.
>
> This used to be reachable through `isLimitedWithBan()`, which swapped `$banTtl` in as the window. It no longer is: a ban never changes `$ttl` (see [A ban is a lockout](#a-ban-is-a-lockout)), so reaching this now takes a caller genuinely passing two different `$ttl` values for one key.

## API Reference

### `isLimited(string $key, int $limit, int $ttl): bool`

Check if a key has exceeded the rate limit.

| Parameter | Type | Description |
|-----------|------|-------------|
| `$key` | string | Unique identifier for the rate limit (e.g., `__METHOD__`) |
| `$limit` | int | Maximum number of attempts allowed |
| `$ttl` | int | Time window in seconds |

**Returns:** `true` if the limit has been exceeded, `false` otherwise.

### `isLimitedWithBan(string $key, int $limit, int $ttl, int $maxAttempts, int $banTimeFrame, int $banTtl, ?string $clientIp): bool`

Check if a key has exceeded the rate limit, with ban support for repeat offenders.
Each violation (a request that exceeds `$limit` within `$ttl`) increments a per-client counter.
When that counter reaches `$maxAttempts` within the `$banTimeFrame` observation window, the client
is locked out: every request from it is refused for the next `$banTtl` seconds, whatever the rate
counter says.

| Parameter | Type | Description |
|-----------|------|-------------|
| `$key` | string | Unique identifier for the rate limit |
| `$limit` | int | Maximum number of requests allowed in `$ttl` seconds |
| `$ttl` | int | Normal time window in seconds |
| `$maxAttempts` | int | Number of violations allowed before a ban is applied |
| `$banTimeFrame` | int | Observation window in seconds during which violations are counted. The violation counter resets after `$banTimeFrame` seconds from the first violation, regardless of subsequent activity (fixed window). |
| `$banTtl` | int | How long the lockout lasts, in seconds, once the client is flagged |
| `$clientIp` | string\|null | When provided, each IP address maintains its own independent violation counter and its own lockout. Pass `null` to apply a shared global counter for the key. |

**Returns:** `true` if the request must be refused — either because the rate limit was
exceeded or because the client is serving a ban — `false` otherwise.

#### A ban is a lockout

Once a client has been limited `$maxAttempts` times within `$banTimeFrame` seconds, **every
request from it is refused outright for the next `$banTtl` seconds**, whatever the rate
counter says. The ban is checked before the rate counter and short-circuits it, so a banned
client is not counted, does not keep the rate key alive, and costs one read per request
instead of a full count.

This behaves **identically on every backend and every algorithm** — that uniformity is
asserted by a shared contract test rather than left to each implementation.

The four parameters are fully orthogonal:

```
$ttl          Normal window: max $limit requests every $ttl seconds
$maxAttempts  How many violations trigger the lockout
$banTimeFrame Observation window: violations are counted within it, and the
              counter resets $banTimeFrame seconds after the FIRST violation
              (fixed window), so occasional offences are forgiven rather than
              accumulated forever
$banTtl       Lockout duration, starting the moment the threshold is crossed
```

**Concrete timeline** — `$limit=1, $ttl=5s, $maxAttempts=2, $banTimeFrame=30s, $banTtl=120s`:

```
 t=0s   Request 1: allowed  (counter=1, within limit)
 t=1s   Request 2: REFUSED  → violation #1 recorded, violation TTL=30s starts
 t=6s   Normal window ($ttl=5s) expired
 t=6s   Request 3: allowed  (new window, violation_count=1 < maxAttempts=2)
 t=7s   Request 4: REFUSED  → violation #2  ← threshold reached, LOCKOUT STARTS
 t=8s   Request 5: REFUSED  (locked out; the rate counter is not even consulted)
 ...    Every request refused, regardless of window boundaries
 t=12s  Normal window would have expired — irrelevant, still locked out
 t=31s  Violation counter expired — irrelevant, the lockout runs on its own clock
 t=127s Lockout ends (t=7 + banTtl=120). Knocking during it did not extend it.
 t=127s Request N: allowed  (clean slate, normal $ttl=5s applies again)
```

Two properties worth stating explicitly, both covered by tests:

- **The lockout starts on the request that earns it.** No free request is handed out at any
  point, on any backend.
- **It is never extended by further requests.** The ban marker binds its TTL when created
  and never renews it, so a banned client hammering the endpoint cannot push its own release
  further out — and cannot be kept banned indefinitely by accident either.

`$banTtl` and `$ttl` are independent durations; a lockout shorter than the rate window is a
perfectly valid configuration.

> **Changed in this version.** A ban used to mean "swap `$banTtl` in as the rate window"
> rather than a lockout. That conflated punishment duration with counting-window width, and
> because each algorithm applies a changed window differently, the same call produced three
> different behaviours at the moment the threshold was crossed — including, on the
> Memcached/APCu sliding-window counter, letting the offending client straight through
> because the wider window started counting in a fresh, empty bucket namespace. If you
> relied on a banned client still being allowed `$limit` requests per `$banTtl`, that no
> longer happens: it is now refused outright.

### `clearRateLimitedKey(string $key): bool`

Remove a rate limit key, resetting its counter. Note: when the key was managed with
`isLimitedWithBan`, this does **not** lift an active ban — the ban violation counter
lives under a separate internal key. Use `clearBan` to actually unban a client.

| Parameter | Type | Description |
|-----------|------|-------------|
| `$key` | string | The key to clear |

**Returns:** `true` on success, `false` on failure.

### `clearBan(string $key, ?string $clientIp = null): bool`

Lifts an active lockout immediately. Clears all three pieces of state for `$key`: the
lockout marker, the violation counter, and the request counter. `$clientIp` must match the
value passed to `isLimitedWithBan` (or be omitted/`null` if a shared global counter was
used), so the correct per-IP state is targeted.

All three have to go. Clearing only the marker would leave a violation count already at
`$maxAttempts`, so the very next limited request would re-impose the lockout — the call
would look like it worked while changing nothing durable.

| Parameter | Type | Description |
|-----------|------|-------------|
| `$key` | string | The key to unban |
| `$clientIp` | string\|null | Must match the `$clientIp` used with `isLimitedWithBan`, if any |

**Returns:** `true` if any of the three was actually cleared, `false` if there was nothing to clear.

### `peek(string $key, int $limit, int $ttl): RateLimitStatus`

Reports the current state of `$key` **without consuming quota**, so you can emit
`X-RateLimit-Remaining` / `Retry-After` alongside the response you are already sending.
`$limit` and `$ttl` must match the values used with `isLimited()` for the same key: neither
is stored, so this reads the same counter interpreted against the parameters you supply.

| Property | Description |
|----------|-------------|
| `$limit` | echoed back for convenience |
| `$used` | requests counted inside the current window |
| `$remaining` | requests still allowed; never negative |
| `$retryAfter` | seconds until quota is expected back; `0` when quota is available now |
| `isExhausted()` | `true` when `$remaining === 0`, i.e. the next request would be refused |

```php
$status = $limiter->peek(__METHOD__, 100, 60);

$response->headers->set('X-RateLimit-Limit', (string) $status->limit);
$response->headers->set('X-RateLimit-Remaining', (string) $status->remaining);

if ($status->isExhausted()) {
    $response->headers->set('Retry-After', (string) $status->retryAfter);
}
```

**`retryAfter` accuracy.** Exact where the backend can report a key's remaining lifetime,
an upper bound where it cannot — never an under-estimate, because sending a client back
before its quota exists is the one error that helps nobody:

| Backend / algorithm | `retryAfter` |
|---|---|
| Redis, fixed window | exact (`TTL`) |
| APCu, fixed window | exact (derived from `apcu_key_info()`) |
| Redis, sliding log | upper bound — quota returns gradually as individual timestamps age out |
| Memcached | upper bound (`$ttl`) — Memcached exposes no remaining TTL at all |
| Sliding-window counter | upper bound (`$ttl`) — the window slides continuously, with no reset instant |

> `isExhausted()` is not the same reading as the *last* `isLimited()` call. With `$used`
> exactly equal to `$limit`, that call returned `false` (it was the `$limit`-th request and
> was allowed) while `isExhausted()` returns `true`, because the next one will not be. That
> is the reading a response header wants.

A lockout from `isLimitedWithBan()` is **not** reflected here — `peek()` describes the rate
window only. Use `isBanned()` for that, and prefer `$banTtl` as the `Retry-After` when it
returns `true`.

### `isBanned(string $key, ?string $clientIp = null): bool`

Whether `$clientIp` is currently serving a lockout on `$key`, i.e. whether
`isLimitedWithBan()` would refuse it outright without consulting the rate counter.
`$clientIp` must match the value passed to `isLimitedWithBan()`.

### Input Validation

Every method validates its arguments and throws
`RateLimiter\Exception\InvalidArgumentException` (which extends `\InvalidArgumentException`)
on the first violation, before touching the cache backend:

| Parameter | Rule |
|-----------|------|
| `$key` | Non-empty, at most 128 bytes |
| `$limit` | Not negative — `0` is allowed and means "block everything for this key" |
| `$clientIp` | When not `null`, a valid IPv4 or IPv6 address (at most 45 bytes) |
| `$ttl`, `$banTtl`, `$banTimeFrame` | Positive integer (`> 0`), at most 31 536 000 (one year) |
| `$banTtl` | Additionally: must be `>= $ttl` |
| `$maxAttempts` | Positive integer (`> 0`) — a non-positive value would otherwise apply `$banTtl` unconditionally from the very first request |
| `$keyPrefix` | At most 32 bytes, characters `A-Z a-z 0-9 _ . : -` only — validated once, at construction |

`$limit` has no upper bound: unlike a TTL, a large limit stays meaningful (a busy API really
may allow millions of requests per window). Note only that the Redis sliding log sizes its
memory cap from this value, so an enormous `$limit` permits an equally large sorted set.
A **negative** limit blocks every request just as `0` does, but no caller ever means that —
it is what a computed limit looks like after an arithmetic bug, and quietly behaving like
`0` would hide it indefinitely.

`$banTtl` must not be shorter than `$ttl`, because it *replaces* `$ttl` once a client is
flagged: a shorter one would hand a banned client a shorter window than a well-behaved one,
so the ban would reward the abuse it exists to punish. Equal values are fine — they mean the
ban does not extend the window, only the violation bookkeeping.

The `$key`/`$clientIp`/`$keyPrefix` length caps exist because the internal ban-tracking key
is built as `<prefix>BAN_violation_count_<key>_<clientIp>`, which must stay safely under
Memcached's hard 250-byte key limit regardless of backend (32 + 20 + 128 + 1 + 45 = 226).

#### `$clientIp` must really be an IP

That value lands verbatim in a cache key, and in practice it comes from a request header
(`X-Forwarded-For`, `X-Real-IP`) that the client controls end-to-end. A length check alone
let anything through: on Memcached a value containing a space or CRLF is rejected by the
protocol and surfaces as a backend failure — an attacker-triggered `500` on *every* request —
while on Redis and APCu arbitrary values simply accumulate as distinct counters. Accepting
only a well-formed address closes both, and costs nothing: no valid IP literal contains a
character any backend objects to.

IPv6 addresses are also **canonicalised** before being used in the key. One address has many
textual forms (`::1` / `0:0:0:0:0:0:0:1`, `2001:DB8::1` / `2001:db8::1`), and used raw each
spelling would key its own violation counter — letting a banned client shed its record just
by re-spelling its own address. IPv4 has no such ambiguity and round-trips unchanged.

> If you were passing a non-IP discriminator (a user ID, an API key) as `$clientIp`, put it
> in `$key` instead — `isLimited("$method:$userId", ...)` — or give that limiter its own
> `$keyPrefix`. `$clientIp` scopes the *ban* counter specifically, and now validates as what
> its name says it is.

The one-year cap on TTLs is not cosmetic: the sliding-window counter derives further TTLs
from `$ttl` (2x for its buckets, 3x for its metadata entry), and beyond roughly a third of
`PHP_INT_MAX` those products overflow into `float` and surface as a `TypeError` from deep
inside a backend primitive rather than as a usable error.

### Key Namespacing

Every key this library writes is prefixed with `rl:` by default
(`AbstractRateLimiterService::DEFAULT_KEY_PREFIX`), so the limiter's counters share an APCu
segment, Memcached pool or Redis database with the rest of your application without ever
landing on top of it.

This matters more than it may look. Without a namespace, a `$key` that happens to match an
application cache key is not a remote collision but an immediate fault:

- On **Redis**, `INCR` against an existing hash or list aborts the request with `WRONGTYPE`.
- On **APCu** and **Memcached**, which have no type system to object, the limiter silently
  increments *your* value — corrupting it, and reading a meaningless count back out.
- In the other direction, `clearRateLimitedKey()` issues an unconditional delete of the
  composed key, which without a namespace is a delete of a caller-named entry in shared
  storage.

Pass a different prefix as the fourth argument of `factory()` (or the last constructor
argument) to keep several limiters apart in one cache:

```php
$loginLimiter = AbstractRateLimiterService::factory(
    CacheEnum::PHP_REDIS,
    $redis,
    AlgorithmEnum::SLIDING_WINDOW,
    'rl:login:'
);
```

Passing `''` opts out of namespacing entirely. Only do that when the backend is dedicated
to the limiter and nothing else writes to it.

> **Upgrade note:** the prefix changes the physical keys, so counters written by an earlier
> version are not seen by this one. In practice a rate-limit counter is short-lived by
> definition, so the effect of the upgrade is that in-flight windows reset once. Existing
> keys expire on their own; nothing is left behind permanently.

### Error Handling

Every exception this library throws implements
`RateLimiter\Exception\RateLimiterExceptionInterface`, so one `catch` covers all backends:

| Exception | Extends | Means |
|-----------|---------|-------|
| `RateLimiter\Exception\InvalidArgumentException` | `\InvalidArgumentException` | a caller passed an unusable argument — always a bug in the calling code, raised before any backend is touched |
| `RateLimiter\Exception\BackendException` | `\RuntimeException` | the cache backend could not answer, so **the limit could not be evaluated** |

Both extend the SPL classes previously thrown, so code already catching
`\InvalidArgumentException` or `\RuntimeException` keeps working unchanged. The originating
client exception (`Predis\PredisException`, and so on) is always attached as
`getPrevious()`.

**Every backend fails closed.** A rate limiter is a security control, so a backend fault
raises `BackendException` rather than reporting a fabricated count of `0` — which reads as
"well under the limit" and would silently let all traffic through at exactly the moment the
infrastructure is already degraded. If you would rather stay available than stay protected,
make that trade-off explicitly:

```php
try {
    if ($limiter->isLimited(__METHOD__, 10, 60)) {
        return new Response('Too Many Requests', 429);
    }
} catch (BackendException $e) {
    // Cache is down. Decide deliberately: fail open (log and continue)
    // or fail closed (return 503). The library cannot decide this for you.
    $this->logger->critical('Rate limiter backend unavailable', ['exception' => $e]);
}
```

The reverse is not possible: a failure swallowed inside the library cannot be recovered by
the caller, because there is nothing left to observe.

## Usage Examples

### Common imports

```php
use Predis\Client;
use RateLimiter\Enum\CacheEnum;
use RateLimiter\Service\AbstractRateLimiterService;
```

---

### APCu

No external server required. Ideal for single-server deployments or CLI tools.

```php
$limiter = AbstractRateLimiterService::factory(CacheEnum::APCU);
$key     = __METHOD__;
$limit   = 2;
$ttl     = 3;

if ($limiter->isLimited($key, $limit, $ttl)) {
    throw new \Exception("LIMIT REACHED: YOU SHALL NOT PASS!");
}
```

---

### Sliding window

Same four methods, same parameters — only the `factory()` call changes. See
[Algorithms](#algorithms) for the precision trade-off between backends.

```php
use RateLimiter\Enum\AlgorithmEnum;

$limiter = AbstractRateLimiterService::factory(CacheEnum::PHP_REDIS, $redis, AlgorithmEnum::SLIDING_WINDOW);
$key     = __METHOD__;
$limit   = 2;
$ttl     = 3;

if ($limiter->isLimited($key, $limit, $ttl)) {
    throw new \Exception("LIMIT REACHED: YOU SHALL NOT PASS!");
}
```

---

### Redis — Predis

Pure-PHP Redis client; no native extension required.

```php
$redis = new Client([
    'scheme'     => 'tcp',
    'host'       => '192.168.0.100',
    'port'       => 6379,
    'persistent' => true,
]);

$limiter = AbstractRateLimiterService::factory(CacheEnum::REDIS, $redis);
$key     = __METHOD__;
$limit   = 2;
$ttl     = 3;

if ($limiter->isLimited($key, $limit, $ttl)) {
    throw new \Exception("LIMIT REACHED: YOU SHALL NOT PASS!");
}
```

---

### Redis — PhpRedis

Native `ext-redis` extension; better raw performance than Predis.

```php
$redis = new \Redis();
$redis->pconnect(
    '192.168.0.100',
    6379,
    2,
    'persistent_id_rl'
);

$limiter = AbstractRateLimiterService::factory(CacheEnum::PHP_REDIS, $redis);
$key     = __METHOD__;
$limit   = 2;
$ttl     = 3;

if ($limiter->isLimited($key, $limit, $ttl)) {
    throw new \Exception("LIMIT REACHED: YOU SHALL NOT PASS!");
}
```

---

### Memcached

Requires `ext-memcached`. Passing a `persistent_id` reuses the connection pool across
requests; the `getServerList()` guard prevents registering the same server twice.

```php
$memcached = new \Memcached('persistent_id_rl');
if (!$memcached->getServerList()) {
    $memcached->addServer('192.168.0.100', 11211);
}

$limiter = AbstractRateLimiterService::factory(CacheEnum::MEMCACHED, $memcached);
$key     = __METHOD__;
$limit   = 2;
$ttl     = 3;

if ($limiter->isLimited($key, $limit, $ttl)) {
    throw new \Exception("LIMIT REACHED: YOU SHALL NOT PASS!");
}
```

**Two Memcached-specific behaviours worth knowing:**

- **Long TTLs just work.** Memcached's protocol treats an `exptime` greater than 30 days
  (2,592,000 seconds) as an absolute Unix timestamp rather than a relative offset. This
  backend automatically converts any `$ttl`/`$banTtl` above that threshold into an absolute
  timestamp internally, so you can pass any plain "seconds from now" value — including a
  multi-month `$banTtl` — without running into that quirk yourself.
- **Backend errors fail closed.** If a genuine Memcached error occurs (server unreachable,
  timeout, etc. — as opposed to a normal cache miss), the library throws a `BackendException`
  instead of silently treating the request as unlimited. This covers reads as well as
  writes: `\Memcached::get()` reports a miss and an unreachable server with the same `false`,
  and reading that as a count of `0` would quietly stop the ban from ever being applied for
  as long as the server is degraded. A rate limiter is a security control, so an
  infrastructure failure should block, not bypass, the check — see
  [Error Handling](#error-handling) if you need custom fallback behaviour during an outage.

---

### Rate Limit with Ban

Use `isLimitedWithBan` when you want to progressively punish repeat offenders with longer
block windows. The only difference between backends is the factory call — the parameters
and behaviour are identical.

#### With APCu

```php
$limiter = AbstractRateLimiterService::factory(CacheEnum::APCU);

$key          = __METHOD__;
$limit        = 5;
$ttl          = 60;
$maxAttempts  = 3;
$banTimeFrame = 300;
$banTtl       = 3600;
$clientIp     = $_SERVER['REMOTE_ADDR'] ?? null;

if ($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $clientIp)) {
    throw new \RuntimeException("Too many login attempts. Please try again later.");
}
```

#### With Predis

```php
$redis = new Client([
    'scheme'     => 'tcp',
    'host'       => '192.168.0.100',
    'port'       => 6379,
    'persistent' => true,
]);

$limiter = AbstractRateLimiterService::factory(CacheEnum::REDIS, $redis);

$key          = __METHOD__;
$limit        = 5;
$ttl          = 60;
$maxAttempts  = 3;
$banTimeFrame = 300;
$banTtl       = 3600;
$clientIp     = $_SERVER['REMOTE_ADDR'] ?? null;

if ($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $clientIp)) {
    throw new \RuntimeException("Too many login attempts. Please try again later.");
}
```

#### With PhpRedis

```php
$redis = new \Redis();
$redis->pconnect('192.168.0.100', 6379, 2, 'persistent_id_rl');

$limiter = AbstractRateLimiterService::factory(CacheEnum::PHP_REDIS, $redis);

$key          = __METHOD__;
$limit        = 5;
$ttl          = 60;
$maxAttempts  = 3;
$banTimeFrame = 300;
$banTtl       = 3600;
$clientIp     = $_SERVER['REMOTE_ADDR'] ?? null;

if ($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $clientIp)) {
    throw new \RuntimeException("Too many login attempts. Please try again later.");
}
```

#### With Memcached

```php
$memcached = new \Memcached('persistent_id_rl');
if (!$memcached->getServerList()) {
    $memcached->addServer('192.168.0.100', 11211);
}

$limiter = AbstractRateLimiterService::factory(CacheEnum::MEMCACHED, $memcached);

$key          = __METHOD__;
$limit        = 5;
$ttl          = 60;
$maxAttempts  = 3;
$banTimeFrame = 300;
$banTtl       = 3600;
$clientIp     = $_SERVER['REMOTE_ADDR'] ?? null;

if ($limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, $clientIp)) {
    throw new \RuntimeException("Too many login attempts. Please try again later.");
}
```

#### Understanding `$banTimeFrame`

`$banTimeFrame` is the **observation window** that determines how long a violation is
"remembered". It answers the question: *"How many times has this client exceeded the limit
in the last N seconds?"*.

```
$ttl          → How long each rate-limit window lasts (normal behaviour)
$banTimeFrame → How long violations are tracked (observation window)
$banTtl       → How long a ban lasts once the client is flagged
```

The violation counter is a fixed window starting at the **first** violation:
- It does **not** reset on each new violation (no sliding window).
- After `$banTimeFrame` seconds it expires and the client is "forgiven".

**Visual example** — `$limit=5, $ttl=60s, $maxAttempts=3, $banTimeFrame=300s, $banTtl=3600s`:

```
 t=0s     6 rapid requests → 5 allowed, 1 REFUSED  → violation #1 (counter TTL = 300s)
 t=60s    Window resets. 6 requests again           → violation #2
 t=120s   Window resets. 6 requests again           → violation #3  ← threshold reached
           violation_count = 3 >= maxAttempts=3
           → LOCKOUT STARTS HERE, on that very request
           → every request refused for the next 3600s
 t=180s   Still refused. The rate window resetting is irrelevant now: the
           lockout is checked first and the rate counter is never consulted.
 t=300s   Violation counter expires (banTimeFrame elapsed from t=0) — the
           lockout runs on its own clock and is unaffected.
 t=3720s  Lockout ends (t=120 + banTtl=3600). Requests during it did not
           extend it.
 t=3720s  Client can try again with a fresh violation counter
```

#### Per-client isolation with `$clientIp`

When `$clientIp` is provided, each IP address has its own independent violation counter.
Banning `192.168.1.1` has no effect on `192.168.1.2`:

```php
// Client A: banned after 3 violations
$limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, '192.168.1.1');

// Client B: unaffected, starts from zero violations
$limiter->isLimitedWithBan($key, $limit, $ttl, $maxAttempts, $banTimeFrame, $banTtl, '192.168.1.2');
```

Pass `null` to use a **shared global counter** for the key (all clients contribute to
the same violation count — useful when you want to protect a resource globally regardless
of origin).

---

### Clearing a Rate Limit Key

`clearRateLimitedKey` resets the counter for a given key immediately. Useful after a
successful authentication or during testing.

```php
// Works identically for every backend — swap the factory call as needed.
$limiter = AbstractRateLimiterService::factory(CacheEnum::APCU);

$key = 'App\Controller\LoginController::login';

if ($limiter->clearRateLimitedKey($key)) {
    // Counter reset; the next request will be treated as the first in a new window.
}
```

When using `isLimitedWithBan`, this method alone does **not** lift an active ban: the
ban violation counter lives under a separate internal key and drives the ban independently
of the request counter. Use `clearBan` instead to actually unban a client.

### Manually Lifting a Ban

`clearBan` clears the lockout marker, the violation counter and the request counter for a key, so the
very next request is treated as the first in a fresh window instead of immediately
re-triggering the ban.

```php
$limiter = AbstractRateLimiterService::factory(CacheEnum::APCU);

$key = 'App\Controller\LoginController::login';
$clientIp = $_SERVER['REMOTE_ADDR'];

if ($limiter->clearBan($key, $clientIp)) {
    // Client is unbanned immediately.
}
```

Pass the same `$clientIp` (or omit it) that was used with `isLimitedWithBan`, so the
correct violation counter — per-IP or shared — is cleared.

---

## Symfony Integration

This library ships no bundle and has no dependency on the Symfony framework — it's a
plain PHP factory, so wiring it into the service container is just a few lines of
`services.yaml`. The example below registers a Redis-backed limiter (via PhpRedis) as
the `RateLimiter\Service\RateLimiterInterface` service, so it can be autowired anywhere.

> **Not to be confused with** Symfony's own `symfony/rate-limiter` component. That
> component solves the same general problem with a different API and storage model; this
> library is an independent implementation, useful when you specifically want its
> APCu/Memcached/Redis backend choice or the `isLimitedWithBan` progressive-ban feature.

### 1. Register the Redis client and the limiter

```yaml
# config/services.yaml
services:
    Redis:
        class: Redis
        calls:
            - pconnect: ['%env(REDIS_HOST)%', 6379, 2, 'persistent_id_rl']

    RateLimiter\Service\RateLimiterInterface:
        factory: ['RateLimiter\Service\AbstractRateLimiterService', 'factory']
        arguments:
            - !php/enum RateLimiter\Enum\CacheEnum::PHP_REDIS
            - '@Redis'
```

Swap `CacheEnum::PHP_REDIS` / `@Redis` for `CacheEnum::REDIS` / a `Predis\Client` service
(or `CacheEnum::APCU` / `CacheEnum::MEMCACHED` with no second argument, or a `Memcached`
service) to use a different backend — nothing else below changes. See
[Choosing a Backend](#choosing-a-backend) for the trade-offs.

### 2. Use it in a controller

```php
<?php

namespace App\Controller;

use RateLimiter\Service\RateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class LoginController
{
    public function __construct(
        private readonly RateLimiterInterface $limiter,
    ) {
    }

    #[Route('/login', name: 'app_login', methods: ['POST'])]
    public function login(Request $request): Response
    {
        $clientIp = $request->getClientIp();

        $limited = $this->limiter->isLimitedWithBan(
            key: __METHOD__,
            limit: 5,
            ttl: 60,
            maxAttempts: 3,
            banTimeFrame: 300,
            banTtl: 3600,
            clientIp: $clientIp,
        );

        if ($limited) {
            throw new TooManyRequestsHttpException(retryAfter: 60, message: 'Too many login attempts.');
        }

        // ... proceed with authentication ...

        return new Response('OK');
    }
}
```

`RateLimiterInterface` is autowired automatically as long as it resolves to exactly one
service in the container (the `services.yaml` snippet above guarantees that). If you need
more than one backend/algorithm combination at once (e.g. a strict Redis limiter for
login, a cheap APCu one for a public API), register each under a distinct, named service
id and inject them by id instead of by interface — `#[Autowire(service: '...')]` on the
constructor argument, or bind an explicit alias.

### 3. Reusable as an event subscriber

For a limit that should apply to every request instead of a single controller, wire the
same `RateLimiterInterface` service into a `kernel.request` listener:

```php
<?php

namespace App\EventSubscriber;

use RateLimiter\Service\RateLimiterInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class GlobalRateLimitSubscriber
{
    public function __construct(
        private readonly RateLimiterInterface $limiter,
    ) {
    }

    #[AsEventListener(event: 'kernel.request', priority: 100)]
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        // getClientIp() returns null when no address could be determined.
        // Pass that null straight through — it selects the shared, un-scoped
        // violation counter. Do NOT substitute a placeholder string like
        // 'unknown': $clientIp is validated as a real IP address and a
        // placeholder would throw (see Input Validation).
        $clientIp = $event->getRequest()->getClientIp();

        $limited = $this->limiter->isLimitedWithBan(
            key: 'global_api',
            limit: 100,
            ttl: 60,
            maxAttempts: 5,
            banTimeFrame: 600,
            banTtl: 1800,
            clientIp: $clientIp,
        );

        if ($limited) {
            throw new TooManyRequestsHttpException(retryAfter: 60);
        }
    }
}
```

---

## Development

### Dev dependencies

| Package | Version | Purpose |
|---------|---------|---------|
| phpunit/phpunit | ^13.2 | test runner |
| phpstan/phpstan | ^2.2 | static analysis (level 8 on `src/`, see `phpstan.dist.neon`) |
| friendsofphp/php-cs-fixer | ^3.95 | code style (`@Symfony` + `@Symfony:risky`) |
| rector/rector | ^2.5.5 | automated refactoring |

### Available Scripts

| Command | Description |
|---------|-------------|
| `composer test` | Run the full PHPUnit suite (unit + integration) |
| `composer test:unit` | Run only the fast unit suite — mocked, no external services, milliseconds |
| `composer test:integration` | Run only the integration suite — needs live APCu/Redis/Memcached, several minutes |
| `composer phpstan` | Run PHPStan static analysis |
| `composer cs-fix` | Fix code style with PHP-CS-Fixer |
| `composer cs-check` | Check code style (dry-run) |
| `composer rector` | Run Rector refactoring |
| `composer rector-dry` | Preview Rector changes |
| `composer quality` | Run all quality tools (Rector + CS-Fixer) |
| `composer quality-check` | Check quality without changes |

### Continuous integration

`.github/workflows/ci.yml` runs on every push and pull request:

- **Static analysis & code style** — PHPStan level 8, PHP-CS-Fixer and Rector, all in
  dry-run/check mode.
- **Tests** — the unit *and* integration suites, against live Redis and Memcached service
  containers with APCu enabled in the CLI SAPI (`apc.enable_cli=1`, without which every
  APCu test would skip silently and the backend would go untested).

The test matrix is deliberately more than "latest of everything":

| Axis | Covered | Why |
|------|---------|-----|
| PHP | 8.3, 8.4 | 8.3 is the declared floor in `composer.json` |
| Dependencies | `highest` and `lowest` | a `^` range that has quietly stopped working at its lower bound fails here, not in a consumer's project |
| Redis | 7.4 and **7.0** | 7.0 is the minimum this library supports, so pinning it keeps that an enforced claim rather than a README assertion |

### Test suite layout

Tests are split into two PHPUnit testsuites (`phpunit.xml`):

- **`tests/Unit/`** — no external services, mocked cache clients, runs in milliseconds.
- **`tests/Integration/`** — exercises real APCu/Redis/Memcached backends with real TTL expiry, so it takes several minutes (`sleep()`-driven).

Within `tests/Integration/`, backend behaviour that is identical across every cache is defined once in `Contract/AbstractRateLimiterContractTestCase` and inherited by each concrete backend class; the two Redis backends (Predis and php-redis) additionally share `Contract/AbstractRedisFamilyContractTestCase`, since both expose the applied TTL identically via `ttl()`. APCu and Memcached implement their own ban-lifecycle tests instead of sharing that second layer, because neither exposes the remaining TTL the same way Redis does. A concrete backend class stays thin — it only wires up a connection and adds tests for genuinely backend-specific behaviour (e.g. php-redis's WRONGTYPE fail-closed handling, or Memcached's 30-day TTL threshold quirk).

`AlgorithmEnum::SLIDING_WINDOW` has its own pair of contract base classes, mirroring the fixed-window ones above but with timing assertions specific to that algorithm's behaviour: `Contract/AbstractRedisSlidingLogContractTestCase` (Predis/php-redis, exact log — `PredisSlidingWindowRateLimiterTest`/`PhpRedisSlidingWindowRateLimiterTest`) and `Contract/AbstractSlidingWindowCounterContractTestCase` (Memcached/APCu, two-bucket approximation — `MemcachedSlidingWindowRateLimiterTest`/`ApcuSlidingWindowRateLimiterTest`). The latter aligns every timing-sensitive test to an exact bucket boundary first (`alignToBucketBoundary()`), so outcomes are a deterministic function of the chosen `sleep()`s instead of depending on wall-clock phase at the moment the test happens to run.

## License

This project is licensed under the GPL-3.0-or-later License - see the [LICENSE](LICENSE) file for details.

## Author

**Stefano Perrini** - [spinfo.it](https://www.spinfo.it)
