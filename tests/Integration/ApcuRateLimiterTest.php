<?php

declare(strict_types=1);

namespace RateLimiter\Tests\Integration;

use RateLimiter\Enum\CacheEnum;
use RateLimiter\Service\AbstractRateLimiterService;
use RateLimiter\Tests\Integration\Contract\AbstractRateLimiterContractTestCase;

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
 * Integration tests for the APCU backend. TTL-expiration, limit-counting,
 * clear-nonexistent-key and the whole ban lifecycle are inherited from
 * AbstractRateLimiterContractTestCase. The ban tests used to be duplicated
 * here because each backend needed its own way of proving which TTL had been
 * applied to the rate key — APCu's apcu_key_info($key)['ttl'] reports the TTL
 * set at creation rather than the remaining one, so the assertion shape
 * differed from Redis's. A ban no longer touches the rate key's TTL, so there
 * is nothing backend-specific left to assert and one shared test covers all
 * four backends.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 *
 * @example ./vendor/bin/phpunit tests/Integration/ApcuRateLimiterTest.php
 */
final class ApcuRateLimiterTest extends AbstractRateLimiterContractTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        apcu_clear_cache();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        apcu_clear_cache();
    }

    #[\Override]
    protected function makeLimiter(): AbstractRateLimiterService
    {
        return AbstractRateLimiterService::factory(CacheEnum::APCU);
    }

    /**
     * APCu is the backend where a key collision does the most damage, because
     * it does the least to announce itself: it has no type system to object
     * the way Redis's WRONGTYPE does, so an unnamespaced limiter would simply
     * increment the application's own value and read a meaningless count back
     * out — corrupting data with no error anywhere.
     */
    public function testApplicationKeyOfTheSameNameIsUntouched(): void
    {
        $limiter = $this->makeLimiter();
        $key = $this->uniqueKey('collision');

        apcu_store($key, 'application value');

        $this->assertFalse($limiter->isLimited($key, 5, 60));
        $this->assertTrue($limiter->clearRateLimitedKey($key));

        $this->assertSame('application value', apcu_fetch($key));
    }
}
