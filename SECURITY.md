# Security Policy

## Supported Versions

| Version | Supported |
|---------|-----------|
| 2.x | ✅ |
| 1.x | ❌ — see the [CHANGELOG](CHANGELOG.md); 1.x fails **open** on several backend faults |

## Reporting a Vulnerability

Report security issues privately to **perrini.stefano@gmail.com** — please do not open a
public issue for anything exploitable.

Include the backend (`CacheEnum`), the algorithm (`AlgorithmEnum`), server versions, and
the smallest reproduction you have. You can expect an acknowledgement within a few days.

## Security model

This library is a **security control**, and its behaviour under failure follows from that.

### It fails closed

Every backend fault — connection refused, `WRONGTYPE` against a colliding key, a Redis
older than 7.0 rejecting `EXPIRE ... NX` — raises
`RateLimiter\Exception\BackendException` instead of being reported as a count of `0`. A
fabricated zero reads as "well under the limit" and would let all traffic through at
exactly the moment the infrastructure is already degraded.

If you would rather stay available than stay protected, catch `BackendException` and make
that trade-off explicitly. The reverse is not possible: a failure swallowed inside the
library cannot be recovered by the caller.

### Untrusted input

`$key`, `$clientIp` and `$keyPrefix` end up in cache keys and are all validated
(see [Input Validation](README.md#input-validation)). In particular `$clientIp` is
accepted only as a well-formed IPv4/IPv6 address, and IPv6 is canonicalised, because in
practice it arrives from a client-controlled header:

- A value containing whitespace or CRLF is rejected by Memcached at the protocol level,
  which without validation would turn a crafted `X-Forwarded-For` into an
  attacker-triggered `500` on every request.
- One IPv6 address has many textual spellings; keyed raw, each would open its own
  violation counter, letting a banned client shed its record by re-spelling its own
  address.

Note that libmemcached validates keys, so CRLF in a key is **not** a protocol-injection
vector — it is a denial-of-service one. Redis's RESP protocol is length-prefixed and not
injectable either.

### Resource bounds

Every algorithm has a bounded footprint per key:

- Fixed window and sliding-window counter: one or two integers, regardless of traffic.
- Redis sliding log: capped at `$limit + 1` sorted-set entries. Without that cap a client
  that keeps knocking grows the key indefinitely *and* keeps refreshing its expiry — a
  single key reached 20 000 members / ~3 MB in testing.

`$key`, `$clientIp`, `$keyPrefix` and all TTLs are length- or range-bounded, so a
caller-supplied value cannot grow the key space or overflow a derived TTL.

### What this library does not do

- It does not decide **who** a client is. If you key on an IP taken from
  `X-Forwarded-For`, you are trusting whatever set that header — validate or strip it at
  your proxy first, or use `$_SERVER['REMOTE_ADDR']`.
- It does not persist state. Counters and active bans live in the cache: a Memcached or
  APCu restart clears them, and Redis clears them too unless you have enabled persistence.
- It does not protect the cache itself. Anyone with write access to the backend can clear
  a counter or a ban.
