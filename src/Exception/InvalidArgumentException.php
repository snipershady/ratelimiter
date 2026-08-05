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
 * A caller passed an argument the rate limiter cannot honour (empty or
 * oversized key, non-positive or absurdly large TTL, and so on). Always a bug
 * in the calling code, never a runtime condition — it is raised before any
 * backend is touched, so it never means "the limit could not be evaluated".
 *
 * Extends the SPL \InvalidArgumentException it replaced, so code already
 * catching that keeps working unchanged.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
class InvalidArgumentException extends \InvalidArgumentException implements RateLimiterExceptionInterface
{
}
