# AGENTS_RL.md — Integrating `snipershady/ratelimiter`

Instructions for coding agents (and humans) that integrate this library into a
host project through Composer. Everything here comes from the library's source
code (`src/`) and its test suite. Where this file and `README.md` disagree,
trust this file and the source.

> Location after install: `vendor/snipershady/ratelimiter/AGENTS_RL.md`.
> `README.md` is excluded from the Composer dist archive (`.gitattributes`
> `export-ignore`), so this file may be the only documentation in `vendor/`.

---

## 1. TL;DR for agents

1. `composer require snipershady/ratelimiter` (see §2 for version constraints).
2. Pick a backend (`CacheEnum`) and an algorithm (`AlgorithmEnum`), see §4.
3. Build **one** limiter with `AbstractRateLimiterService::factory(...)` and
   register it as a shared service. Type-hint **`RateLimiterInterface`**
   everywhere, never a concrete class.
4. Call `isLimited()` / `isLimitedWithBan()` **before** the protected action.
   `true` means "block this request" (respond with HTTP 429 or similar).
5. **Put the client identity in `$key`** if you want per-client limits (§6.1).
   `$clientIp` alone does **not** isolate the request counter.
6. Handle backend exceptions explicitly. They differ per backend (§8).
7. In the host project's tests, mock `RateLimiterInterface` (§11).

---

## 2. Installation and version constraints

```bash
composer require snipershady/ratelimiter
```

| Constraint | Value |
|---|---|
| PHP | `^8.3` |
| Hard Composer dependency | `predis/predis ^3.2`. It is always installed, even if you never use `CacheEnum::REDIS` |
| Native extensions | Only `suggest`ed, never required. Install only what your chosen backend needs |
| Namespace / autoload | PSR-4 `RateLimiter\` → `src/` |
| License | GPL-3.0-or-later (copyleft). Check that it is compatible with the host project's license before you distribute the host project |

### Version note (important)

The last tag is **`v1.0.3`**. It contains only `CacheEnum::APCU` / `CacheEnum::REDIS`,
requires `ext-apcu` + `ext-redis`, and has no `RateLimiterInterface`, `clearBan()`,
`CacheEnum::PHP_REDIS`, `CacheEnum::MEMCACHED` or `AlgorithmEnum`.

Everything this document describes is on `main` **after** `v1.0.3`. Until a new
tag is published, the host project must require it explicitly:

```bash
composer require snipershady/ratelimiter:dev-main
```

Once a newer tag exists, prefer a caret constraint on that tag. Before writing
code, check what the installed copy actually provides:

```bash
test -f vendor/snipershady/ratelimiter/src/Enum/AlgorithmEnum.php && echo "modern API" || echo "legacy v1.0.x API"
```

### Declare the extensions in the host's `composer.json`

The library only *suggests* extensions, so Composer cannot check the platform
for you. Add the one you actually use to the **host** project's `require`:

```json
{
    "require": {
        "snipershady/ratelimiter": "...",
        "ext-redis": "*"
    }
}
```

| Backend | Add to host `require` | Debian/Ubuntu package |
|---|---|---|
| `CacheEnum::APCU` | `"ext-apcu": "*"` | `php8.x-apcu` |
| `CacheEnum::PHP_REDIS` | `"ext-redis": "*"` | `php8.x-redis` |
| `CacheEnum::MEMCACHED` | `"ext-memcached": "*"` (note the **d**) | `php8.x-memcached` |
| `CacheEnum::REDIS` (Predis) | nothing (Predis is already a dependency) | — |

For APCu in CLI scripts, workers or tests, set `apc.enable_cli=1` (see §8.4 for
why this matters).

---

## 3. Public API (the only surface to depend on)

### Classes and enums

| Symbol | Role |
|---|---|
| `RateLimiter\Service\RateLimiterInterface` | **The contract to type-hint against.** |
| `RateLimiter\Service\AbstractRateLimiterService::factory()` | The only supported way to build a limiter. |
| `RateLimiter\Enum\CacheEnum` | `APCU`, `REDIS` (Predis), `PHP_REDIS` (ext-redis), `MEMCACHED` |
| `RateLimiter\Enum\AlgorithmEnum` | `FIXED_WINDOW` (default), `SLIDING_WINDOW` |

Concrete classes (`RateLimiterService*`), adapters (`RateLimiter\Adapter\*`) and
traits are implementation details. Do not instantiate them directly and do not
extend them.

### Factory

```php
public static function factory(
    CacheEnum $cacheEnum,
    Predis\Client|\Redis|\Memcached|null $client = null,
    AlgorithmEnum $algorithmEnum = AlgorithmEnum::FIXED_WINDOW,
): AbstractRateLimiterService; // implements RateLimiterInterface
```

| `CacheEnum` | `$client` must be | Otherwise |
|---|---|---|
| `APCU` | ignored (pass `null`) | — |
| `REDIS` | `Predis\Client` | `\InvalidArgumentException` |
| `PHP_REDIS` | connected `\Redis` | `\InvalidArgumentException` |
| `MEMCACHED` | `\Memcached` with servers added | `\InvalidArgumentException` |

The factory does **not** connect or ping. A wrong host or port shows up only on
the first `isLimited*()` call.

### Interface methods

```php
interface RateLimiterInterface
{
    public function isLimited(string $key, int $limit, int $ttl): bool;

    public function isLimitedWithBan(
        string $key, int $limit, int $ttl,
        int $maxAttempts, int $banTimeFrame, int $banTtl,
        ?string $clientIp,          // required parameter (nullable), no default
    ): bool;

    public function clearRateLimitedKey(string $key): bool;

    public function clearBan(string $key, ?string $clientIp = null): bool;
}
```

| Method | Returns |
|---|---|
| `isLimited` | `true` = limit exceeded, **block**. `false` = allowed. Every call counts as a hit, including blocked ones. |
| `isLimitedWithBan` | Same as `isLimited`, plus progressive ban (§6.2). |
| `clearRateLimitedKey` | `true` if something was deleted. Does **not** lift a ban. |
| `clearBan` | `true` if the request counter or the violation counter was deleted. Lifts the ban immediately. |

Named arguments are safe to use. The parameter names (`key`, `limit`, `ttl`,
`maxAttempts`, `banTimeFrame`, `banTtl`, `clientIp`) are part of the contract.

### Input validation (throws `\InvalidArgumentException` before touching the backend)

| Parameter | Rule |
|---|---|
| `$key` | non-empty, at most **128 bytes** (`strlen`, not characters) |
| `$clientIp` | `null` or at most **45 bytes** |
| `$ttl`, `$banTtl`, `$banTimeFrame` | `> 0` |
| `$maxAttempts` | `> 0` |
| `$limit` | **not validated.** `$limit <= 0` means every request is limited. Validate it yourself if it comes from configuration. |

---

## 4. Choosing backend and algorithm

| Backend | Shared across servers | Survives restart | Sliding window precision | Errors seen by your code |
|---|---|---|---|---|
| `APCU` | No, per host / per FPM pool | No | Approximation | none: fails **open** silently (§8.4) |
| `MEMCACHED` | Yes | No | Approximation | `\RuntimeException` (fail closed) |
| `REDIS` (Predis) | Yes | Optional (RDB/AOF) | **Exact** | `Predis\PredisException` subclasses |
| `PHP_REDIS` (ext-redis) | Yes | Optional (RDB/AOF) | **Exact** | `\RuntimeException` (fail closed) |

Decision rules for agents:

- Several app servers, containers or a load balancer → **not APCu**.
- The host already uses Redis and ext-redis is available → `PHP_REDIS`.
- Redis is available but extensions cannot be installed (shared hosting, slim images) → `REDIS`.
- Security-sensitive limits (login, OTP, password reset) → Redis (`PHP_REDIS` preferred) so bans survive and are shared.
- Single host, CLI tool, cheap per-node throttling → `APCU` is fine.

| Algorithm | Behaviour | Cost |
|---|---|---|
| `FIXED_WINDOW` | One counter per key that resets when its TTL expires. Up to `2 × $limit` requests can pass across a window boundary. | 1 integer per key |
| `SLIDING_WINDOW` on Redis | Exact log: a sorted set of timestamps over the trailing `$ttl` seconds. | **1 ZSET entry per request in the window**: memory grows with `$limit × active keys` |
| `SLIDING_WINDOW` on APCu/Memcached | Two-bucket weighted approximation with a small, bounded overcount. | 2 integers + 1 metadata key per key |

Sliding-window nuance: on Redis, **rejected requests are recorded too**. A client
that keeps hammering stays blocked until it pauses for `$ttl` seconds. With a
fixed window, it is unblocked when the window expires.

The ban violation counter is **always fixed-window**, whichever algorithm you choose.

---

## 5. Creating the client and the limiter

Create the limiter **once** per process/container and reuse it. It is stateless
apart from the client it holds. That makes it safe as a singleton, including in
long-running workers (RoadRunner, Swoole, FrankenPHP worker mode), provided the
underlying client reconnects.

```php
use Predis\Client;
use RateLimiter\Enum\AlgorithmEnum;
use RateLimiter\Enum\CacheEnum;
use RateLimiter\Service\AbstractRateLimiterService;
use RateLimiter\Service\RateLimiterInterface;

// APCu
$limiter = AbstractRateLimiterService::factory(CacheEnum::APCU);

// Redis via Predis
$limiter = AbstractRateLimiterService::factory(
    CacheEnum::REDIS,
    new Client(['scheme' => 'tcp', 'host' => 'redis', 'port' => 6379, 'persistent' => true]),
);

// Redis via ext-redis
$redis = new \Redis();
$redis->pconnect('redis', 6379, 2.0, 'rl');
$limiter = AbstractRateLimiterService::factory(CacheEnum::PHP_REDIS, $redis, AlgorithmEnum::SLIDING_WINDOW);

// Memcached (the persistent_id + getServerList() guard avoids adding the server twice)
$mc = new \Memcached('rl');
if (!$mc->getServerList()) {
    $mc->addServer('memcached', 11211);
}
$limiter = AbstractRateLimiterService::factory(CacheEnum::MEMCACHED, $mc);
```

### Key namespacing / collisions

The library writes **raw keys** into the store with no prefix: your `$key`,
`BAN_violation_count_<key>[_<ip>]`, and for sliding-window counters
`<key>:<ttl>:<bucket>` and `<key>:bucket_ttl`. When the store is shared with
other application data:

- use a dedicated Redis DB (`select`) or a client-level prefix:
  Predis `new Client($params, ['prefix' => 'rl:'])`, ext-redis
  `$redis->setOption(\Redis::OPT_PREFIX, 'rl:')`, Memcached
  `$mc->setOption(\Memcached::OPT_PREFIX_KEY, 'rl:')`. Prefixes are transparent
  to the library;
- and/or always start your keys with an app-specific namespace (`'myapp:login:'`).

Never call `FLUSHDB`/`flush()` to reset limits. Use `clearRateLimitedKey()` / `clearBan()`.

---

## 6. Using it correctly

### 6.1 Designing `$key` (the most common integration bug)

The request counter is keyed **only by `$key`**. `$clientIp` in
`isLimitedWithBan()` scopes **only the violation (ban) counter**, never the
request counter. So:

```php
// WRONG for per-client limiting: all clients share one budget of 5 requests/min,
// and a banned client's $banTtl window can be applied to everyone on that key.
$limiter->isLimitedWithBan(__METHOD__, 5, 60, 3, 300, 3600, $ip);

// RIGHT: per-client request counter + per-client ban counter.
$key = 'login:' . hash('xxh128', $ip);          // short, fixed length, safe chars
$limiter->isLimitedWithBan($key, 5, 60, 3, 300, 3600, $ip);
```

Rules for building keys:

- Global limit (protect a resource whatever the caller) → a constant key, `$clientIp = null`.
- Per client → include the identity (IP, user id, API key id) in `$key`, and pass the IP as `$clientIp`.
- Per client per action → `"<namespace>:<action>:<identity>"`.
- Stay under **128 bytes**. Hash long or untrusted parts (`hash('xxh128', ...)`, `sha1`).
  `__METHOD__` plus a raw IPv6 address can exceed the limit for long class names.
- Memcached rejects keys with spaces or control characters. Hashing avoids that.
- Use the **same `$key` and `$clientIp`** later in `clearRateLimitedKey()` / `clearBan()`.

### 6.2 `isLimitedWithBan` semantics

```
$limit / $ttl   normal budget: at most $limit requests per $ttl seconds
$maxAttempts    number of "limited" responses (violations) tolerated…
$banTimeFrame   …within this fixed window, starting from the FIRST violation
$banTtl         once violations >= $maxAttempts, the NEXT window created for $key lasts $banTtl
```

- A violation is recorded every time the call returns `true`.
- The ban is **not retroactive**. It applies when the key's window is next
  (re)created, so with a long `$ttl` the client keeps the old window until it expires.
- `$banTimeFrame` may be shorter than `$banTtl`. The ban window keeps running
  after the violation counter has expired.
- Under heavy concurrency exactly at the threshold, one extra window may use
  `$ttl` instead of `$banTtl` (documented race, never an indefinite bypass).
- Sliding-window APCu/Memcached: switching between `$ttl` and `$banTtl` uses a
  different bucket namespace, so a small residual count may linger for up to `2 × ttl`.

### 6.3 Resetting

- After a successful login, call `clearRateLimitedKey($key)` if you want to reset the
  budget. It **does not unban**.
- Admin "unban" → `clearBan($key, $clientIp)` with the exact same values used before.
- Sliding window on APCu/Memcached: `clearRateLimitedKey()` returns `false` for a
  key never seen (its metadata is missing). That is expected.

### 6.4 Client IP

- Resolve it with the framework's trusted-proxy logic (`$request->getClientIp()`
  in Symfony, `$request->ip()` in Laravel). Never pass a raw `X-Forwarded-For`
  header: it is spoofable, and a value over 45 bytes throws `\InvalidArgumentException`.
- `REMOTE_ADDR` can be missing in CLI. Decide on a fallback (`'cli'`, or skip limiting).
- Consider limiting IPv6 per /64 prefix (normalize before hashing), because a
  single client usually controls a whole /64.

### 6.5 HTTP response

The library does not expose the remaining TTL. For a `Retry-After` header, use
`$ttl` (or `$banTtl` when you know the client is banned) as an upper bound.

---

## 7. Framework wiring

### Plain PHP / any PSR-11 container

```php
$container->set(RateLimiterInterface::class, static fn () =>
    AbstractRateLimiterService::factory(CacheEnum::PHP_REDIS, $container->get(\Redis::class))
);
```

### Symfony (`config/services.yaml`)

```yaml
services:
    app.rate_limiter.redis:
        class: Redis
        calls:
            - pconnect: ['%env(REDIS_HOST)%', '%env(int:REDIS_PORT)%', 2, 'persistent_id_rl']

    RateLimiter\Service\RateLimiterInterface:
        factory: ['RateLimiter\Service\AbstractRateLimiterService', 'factory']
        arguments:
            - !php/enum RateLimiter\Enum\CacheEnum::PHP_REDIS
            - '@app.rate_limiter.redis'
            - !php/enum RateLimiter\Enum\AlgorithmEnum::FIXED_WINDOW
```

- Do not confuse this library with `symfony/rate-limiter`. They are unrelated, so
  do not mix the two APIs.
- Several limiters (for example strict Redis for login, cheap APCu for an API) →
  register distinct service ids and inject them with `#[Autowire(service: '...')]`.
- A global limit belongs in a `kernel.request` listener (`isMainRequest()` only).
  A per-action limit belongs in the controller or in a dedicated service.

### Laravel (service provider)

```php
use RateLimiter\Enum\CacheEnum;
use RateLimiter\Service\AbstractRateLimiterService;
use RateLimiter\Service\RateLimiterInterface;

public function register(): void
{
    $this->app->singleton(RateLimiterInterface::class, function () {
        $redis = new \Redis();
        $redis->pconnect(config('database.redis.default.host'), (int) config('database.redis.default.port'), 2.0, 'rl');

        return AbstractRateLimiterService::factory(CacheEnum::PHP_REDIS, $redis);
    });
}
```

Do not confuse it with Laravel's built-in `Illuminate\Support\Facades\RateLimiter`
either. Use it from a middleware that returns `429` when `isLimited*()` is `true`.

---

## 8. Error handling (fail-open vs fail-closed)

A rate limiter is a security control. Decide explicitly what happens when the
backend is down, and document that choice in the host project.

| Backend | What is thrown on backend failure |
|---|---|
| `PHP_REDIS` | `\RuntimeException` (the adapter checks `getLastError()`, including WRONGTYPE) |
| `MEMCACHED` | `\RuntimeException` with the Memcached result code/message |
| `REDIS` (Predis) | `Predis\PredisException` subclasses (`Connection\ConnectionException`, `Response\ServerException`, …). These do **not** extend `\RuntimeException` |
| `APCU` | nothing (see §8.4) |
| any | `\InvalidArgumentException` for invalid input or a wrong factory client |

### 8.1 Recommended pattern

```php
try {
    $limited = $limiter->isLimitedWithBan($key, 5, 60, 3, 300, 3600, $ip);
} catch (\InvalidArgumentException $e) {
    throw $e;                       // programming error: fix the caller, never swallow
} catch (\RuntimeException|\Predis\PredisException $e) {
    $logger->error('Rate limiter backend failure', ['exception' => $e]);
    $limited = true;                // fail closed for sensitive endpoints
    // $limited = false;            // or fail open for non-critical traffic, deliberately
}
```

### 8.2 Do not

- do not use a bare `catch (\Throwable)` that silently returns `false`;
- do not treat `InvalidArgumentException` as a backend outage;
- do not assume `catch (\RuntimeException)` covers Predis.

### 8.3 Redis key type conflicts

If your `$key` collides with an existing non-counter Redis key, ext-redis throws
`\RuntimeException` (WRONGTYPE) and Predis throws `ServerException`. Namespacing
(§5) prevents this.

### 8.4 APCu silently fails open

When APCu is disabled (CLI without `apc.enable_cli=1`, extension loaded but
`apc.enabled=0`), `apcu_inc()` returns `false`. The count is then `0`, so
**nothing is ever limited and no exception is thrown**. If you use APCu, check at
boot:

```php
if (!\function_exists('apcu_enabled') || !apcu_enabled()) {
    throw new \LogicException('APCu is not enabled: the rate limiter would never limit.');
}
```

---

## 9. Backend-specific behaviour worth knowing

- **APCu**: one counter set per host / per FPM pool, lost on FPM reload or deploy.
  Never use it behind a load balancer for security limits.
- **Memcached**: TTLs over 30 days are converted to absolute timestamps
  automatically, so pass plain seconds. A restart clears every counter and every
  active ban. Hard key limit is 250 bytes. The library's 128-byte `$key` and
  45-byte `$clientIp` caps keep internal keys under it, but a long
  `OPT_PREFIX_KEY` eats into that margin.
- **Redis**: fixed window uses `INCR` + `EXPIRE` in `MULTI` and self-heals keys
  left without a TTL (`EXPIRE … NX`, Redis ≥ 7.0 required for `NX`). Sliding
  window uses `ZADD/ZREMRANGEBYSCORE/ZCARD/EXPIRE` in one transaction.
- **Redis Cluster**: commands run in `MULTI` on a single key, so it works if the
  client supports cluster mode. The request key and the ban key can live in
  different slots; that is fine because they are never in the same transaction.

---

## 10. Checklist before considering the integration done

- [ ] Correct version constraint (`dev-main` or a tag newer than `v1.0.3`) and the needed `ext-*` in the host `require`.
- [ ] One shared limiter instance, injected as `RateLimiterInterface`.
- [ ] Backend matches the topology (no APCu for multi-node security limits).
- [ ] Keys are namespaced, include the client identity when per-client, are ≤ 128 bytes, and are hashed when untrusted.
- [ ] `$clientIp` comes from trusted-proxy-aware resolution and is ≤ 45 bytes.
- [ ] `$limit` and all TTLs come from validated configuration (`$limit > 0`).
- [ ] Backend failures are handled with an explicit fail-open/fail-closed decision, Predis exceptions included.
- [ ] Blocked requests return `429` (plus `Retry-After` when meaningful).
- [ ] Successful-login reset uses `clearRateLimitedKey()`, admin unban uses `clearBan()` with the same key and IP.
- [ ] Host tests mock `RateLimiterInterface`, and at least one integration test hits the real backend.

---

## 11. Testing in the host project

Unit tests: mock the interface instead of touching a cache.

```php
$limiter = $this->createMock(RateLimiterInterface::class);
$limiter->method('isLimitedWithBan')->willReturn(true);
// assert the controller/middleware responds 429
```

Integration tests against a real backend:

- use unique keys per test (`'test:' . bin2hex(random_bytes(6))`) and clean up with `clearBan()`;
- APCu in PHPUnit needs `apc.enable_cli=1` (for example `php -d apc.enable_cli=1 vendor/bin/phpunit`);
- the windows are wall-clock based (`time()` / `microtime()`), so tests need real
  `sleep()`. Keep TTLs small (1–3 s). For sliding-window APCu/Memcached, align to a
  bucket boundary (`time() % $ttl === 0`) before timing assertions, or the results
  will be flaky.

---

## 12. Things agents must NOT do

- Do not instantiate `RateLimiterService*` or adapters directly. Use `factory()`.
- Do not depend on internal key formats (`BAN_violation_count_*`, `:bucket_ttl`),
  because they may change.
- Do not edit files under `vendor/snipershady/ratelimiter`. Extend behaviour by
  wrapping `RateLimiterInterface` (decorator) in the host project.
- Do not pass user-controlled strings as `$key` unhashed.
- Do not reuse one `$key` with different `$limit`/`$ttl` combinations for
  different purposes.
- Do not put the rate-limit check after the expensive or sensitive operation.
  Check first, then act.
