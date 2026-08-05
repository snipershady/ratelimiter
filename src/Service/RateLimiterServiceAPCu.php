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
 * APCu-backed rate limiter. Relies on apcu_inc()'s built-in atomicity to
 * safely increment shared counters without requiring a mutex or external
 * locking mechanism.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
class RateLimiterServiceAPCu extends AbstractRateLimiterService
{
    use ApcuAtomicCounterTrait;

    #[\Override]
    public function isLimited(string $key, int $limit, int $ttl): bool
    {
        $this->checkIsLimitedArguments($key, $limit, $ttl);
        $step = 1;

        $actual = $this->getActual($this->cacheKey($key), $step, $ttl);

        return $actual > $limit;
    }

    #[\Override]
    protected function readCounter(string $counterKey): int
    {
        return (int) apcu_fetch($counterKey);
    }

    #[\Override]
    protected function bumpCounter(string $counterKey, int $ttl): int
    {
        // apcu_inc() only applies the TTL at key creation, which is exactly the
        // create-only rule the primitive's contract requires.
        return $this->getActual($counterKey, 1, $ttl);
    }

    #[\Override]
    protected function deleteKey(string $counterKey): bool
    {
        return apcu_delete($counterKey);
    }

    #[\Override]
    protected function peekUsage(string $key, int $ttl): int
    {
        return (int) apcu_fetch($this->cacheKey($key));
    }

    /**
     * {@inheritDoc}
     * Exact. apcu_key_info() reports the TTL the key was CREATED with plus its
     * creation time, not the remaining lifetime the way Redis's ttl() does, so
     * the remainder has to be derived. Anything missing or already elapsed
     * falls back to the full window.
     */
    #[\Override]
    protected function peekResetSeconds(string $key, int $ttl): int
    {
        $info = apcu_key_info($this->cacheKey($key));

        if (!\is_array($info) || !isset($info['creation_time'], $info['ttl'])) {
            return $ttl;
        }

        $remaining = (int) $info['creation_time'] + (int) $info['ttl'] - time();

        return $remaining > 0 ? $remaining : $ttl;
    }

    #[\Override]
    public function clearRateLimitedKey(string $key): bool
    {
        $this->checkKey($key);

        return apcu_delete($this->cacheKey($key));
    }
}
