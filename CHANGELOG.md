# Changelog

All notable changes to this project are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this
project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

A correctness and hardening pass over the whole library. **This release contains breaking
changes** — read [Migrating from 1.x](#migrating-from-1x) before upgrading.

### Security

- **The Redis sliding log is now bounded in memory.** It recorded one sorted-set entry per
  request — including for requests it was already blocking, which also refreshed the key's
  expiry, so a client that kept knocking grew the key indefinitely and prevented it from
  ever falling out. A single key reached 20 000 members / ~3 MB in testing. The set is now
  trimmed to the `$limit + 1` newest in-window entries inside the same transaction, which
  leaves the limit decision exact while making storage a function of `$limit` rather than
  of traffic.
- **Memcached reads now fail closed.** `\Memcached::get()` reports a cache miss and an
  unreachable server with the same `false`; the violation counter and the sliding-window
  bucket read both took that as `0`, which reads as "this client has never been limited"
  and silently disabled the ban for as long as the backend was degraded.
- **Predis transactions now fail closed.** A short or aborted `EXEC` reply fell through to
  a default of `0` — "no requests recorded" — where the php-redis adapter on the same code
  path threw.
- **`PhpRedisAdapter::expire()` and `::del()` now report errors.** Both swallowed backend
  failures. A silently failed `EXPIRE` leaves a counter with no TTL, so it never expires
  and locks that key out permanently.
- **Every key is namespaced** (`rl:` by default). Without it a `$key` matching an
  application cache key was an immediate fault, not a remote collision: `WRONGTYPE` on
  Redis, and on APCu/Memcached a silent increment of the application's own value.
- **`$clientIp` is validated as a real IP address and IPv6 is canonicalised.** It normally
  arrives from a client-controlled header. Unvalidated, a value with CRLF became an
  attacker-triggered `500` on Memcached, and the many spellings of one IPv6 address each
  opened their own violation counter — letting a banned client shed its record by
  re-spelling its own address.
- **A ban is now a lockout.** See [Changed](#changed).

### Added

- `peek(string $key, int $limit, int $ttl): RateLimitStatus` — the current usage,
  remaining quota and a `Retry-After` value, without consuming quota. `retryAfter` is exact
  on Redis and APCu and an upper bound on Memcached (which exposes no remaining TTL) and
  for the sliding-window counter (whose quota returns continuously); it is never an
  under-estimate.
- `isBanned(string $key, ?string $clientIp = null): bool`.
- `RateLimiter\Exception\RateLimiterExceptionInterface`, implemented by
  `InvalidArgumentException` and `BackendException`, so one `catch` covers every backend.
  Both extend the SPL classes previously thrown.
- A `$keyPrefix` argument on `factory()` and every service constructor.
- CI (`.github/workflows/ci.yml`): PHPStan, PHP-CS-Fixer and Rector, plus the unit and
  integration suites against live Redis and Memcached, over PHP 8.3/8.4, `highest`/`lowest`
  dependencies, and Redis 7.4 **and 7.0** — so the declared minimum server version is
  enforced rather than asserted.
- `SECURITY.md`, and this changelog.

### Changed

- **A ban is a lockout, not a longer window.** Once a client has been limited
  `$maxAttempts` times within `$banTimeFrame`, every request from it is refused outright
  for `$banTtl` seconds, whatever the rate counter says.

  A ban previously worked by swapping `$banTtl` in as the rate window. That conflated
  punishment duration with counting-window width, and because each algorithm applies a
  changed window differently, the same call produced **three different behaviours** at the
  moment the threshold was crossed: the fixed window kept running out its old window, the
  sliding log switched instantly, and the sliding-window counter re-bucketed into an empty
  namespace and let the offending client straight through — briefly *less* limited for
  having earned a ban. Gating in front of the rate counter removes the divergence by
  construction.

  A banned client is no longer counted at all, so its traffic stops keeping the rate key
  alive, and it costs one read per request instead of a full count.
- **`predis/predis` is no longer a hard dependency.** It is required only by
  `CacheEnum::REDIS`; install it explicitly if you use that backend.
- **Redis >= 7.0 is now a documented, CI-enforced requirement** (`EXPIRE ... NX`).
- `clearBan()` also clears the lockout marker. Clearing only the counters would leave the
  marker refusing everything; clearing only the marker would leave a violation count at
  `$maxAttempts`, so the next limited request would re-impose the ban.
- Validation: `$limit` must not be negative (`0` remains valid and means "block
  everything"); all TTLs are capped at one year, past which the sliding-window counter's
  derived TTLs overflowed into `float` and died with a `TypeError` inside a backend
  primitive.
- The sliding-window counter writes its bucket-ttl metadata only when a bucket is created,
  not on every request — measured at 2 write commands per 200 requests, against 201.
- Sorted-set scores and cutoffs are formatted explicitly instead of relying on the
  `precision` ini setting, which at `precision=6` rendered a timestamp in scientific
  notation and coarsened the window boundary.
- The sliding log's ZSET member uses a per-process random seed plus a counter instead of
  `random_bytes()` per request, so entropy-source failure takes down process startup rather
  than every request.

### Fixed

- `clearRateLimitedKey()` on the sliding-window counter left its bucket-ttl metadata
  behind. That entry deliberately outlives the buckets it describes, so a later clear kept
  finding it and kept reporting "nothing to clear" for an already-clean key.
- The ban decision no longer races. It previously read the violation count *before*
  incrementing it, so concurrent requests at the threshold could each pick the wrong TTL;
  it now uses the atomically returned post-increment value.
- `clearBan()` was four near-identical per-backend copies and is now one shared
  implementation — the shape in which one copy silently drifts from the others.

### Migrating from 1.x

| If you… | Then… |
|---|---|
| use `CacheEnum::REDIS` | run `composer require predis/predis` |
| run Redis < 7.0 | upgrade; the limiter now raises `BackendException` rather than leaving counters without a TTL |
| relied on a banned client still getting `$limit` requests per `$banTtl` | it is now refused outright |
| passed a non-IP discriminator as `$clientIp` | move it into `$key` (`isLimited("$method:$userId", …)`) or give that limiter its own `$keyPrefix` |
| catch `Predis\Response\ServerException` around limiter calls | catch `RateLimiter\Exception\BackendException` instead (the Predis exception is attached as `getPrevious()`) |
| implement `RateLimiterInterface` or extend a service yourself | `peek()`/`isBanned()` are new; `getViolationCount()`/`recordViolation()` are now `readCounter()`/`bumpCounter()`, plus `deleteKey()`, `peekUsage()` and `peekResetSeconds()` |
| implement `SlidingLogAdapterInterface` yourself | `recordAndCount()` takes `$limit`; `countSince()` is new |
| implement `RedisAdapterInterface` yourself | `ttl()` is new |

Existing counters are not migrated: the key prefix changes the physical keys, so in-flight
windows reset once on deploy and the old keys expire on their own. A rate-limit counter is
short-lived by definition, so there is nothing to back-fill.
