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
 * Memcached-backed rate limiter using the php-memcached native extension.
 *
 * TTL semantics: Memcached's increment() never resets a key's expiry, so the
 * window is always fixed from the moment the key is first created. This gives
 * the same fixed-window behaviour as the APCu backend.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
class RateLimiterServiceMemcached extends AbstractRateLimiterService
{
    use MemcachedAtomicCounterTrait;

    public function __construct(private readonly \Memcached $client, string $keyPrefix = self::DEFAULT_KEY_PREFIX)
    {
        parent::__construct($keyPrefix);
    }

    #[\Override]
    public function isLimited(string $key, int $limit, int $ttl): bool
    {
        $this->checkIsLimitedArguments($key, $limit, $ttl);

        return $this->atomicIncrement($this->cacheKey($key), $ttl) > $limit;
    }

    #[\Override]
    protected function readCounter(string $counterKey): int
    {
        return $this->fetchCount($counterKey);
    }

    #[\Override]
    protected function bumpCounter(string $counterKey, int $ttl): int
    {
        // atomicIncrement() only applies the TTL at key creation, which is
        // exactly the create-only rule the primitive's contract requires.
        return $this->atomicIncrement($counterKey, $ttl);
    }

    #[\Override]
    protected function deleteKey(string $counterKey): bool
    {
        return $this->client->delete($counterKey);
    }

    #[\Override]
    protected function peekUsage(string $key, int $ttl): int
    {
        return $this->fetchCount($this->cacheKey($key));
    }

    /**
     * {@inheritDoc}
     * The full window, always — an upper bound rather than a reading.
     * Memcached exposes no way to ask how long a key has left: neither the
     * text nor the binary protocol returns a remaining exptime, which is also
     * why this backend's own tests verify ban windows behaviourally instead of
     * by introspection. Over-stating Retry-After keeps the answer safe; the
     * client simply waits longer than it strictly had to.
     */
    #[\Override]
    protected function peekResetSeconds(string $key, int $ttl): int
    {
        return $ttl;
    }

    #[\Override]
    public function clearRateLimitedKey(string $key): bool
    {
        $this->checkKey($key);

        return $this->client->delete($this->cacheKey($key));
    }
}
