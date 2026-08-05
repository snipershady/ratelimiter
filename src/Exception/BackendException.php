<?php

declare(strict_types=1);

namespace RateLimiter\Exception;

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
 * The cache backend could not answer, so the limit could not be evaluated:
 * connection refused, WRONGTYPE against a colliding key, a Redis version too
 * old for a command the limiter issues, and so on.
 *
 * A rate limiter is a security control, so every backend fails closed by
 * throwing this rather than reporting a fabricated count of 0 — which would
 * read as "well under the limit" and silently let all traffic through exactly
 * when the infrastructure is already degraded. Callers that would rather stay
 * available than stay protected can make that trade-off explicitly by
 * catching this exception; the reverse is not possible if the failure is
 * swallowed down here.
 *
 * The originating client exception (Predis\PredisException, and so on) is
 * always attached as `getPrevious()`.
 *
 * Extends \RuntimeException, which php-redis and Memcached backends already
 * threw, so code already catching that keeps working unchanged.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
class BackendException extends \RuntimeException implements RateLimiterExceptionInterface
{
}
