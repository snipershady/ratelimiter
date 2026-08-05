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
 * Marker implemented by every exception this library throws, so a caller can
 * catch all of them with a single `catch (RateLimiterExceptionInterface $e)`
 * regardless of which backend is in use.
 *
 * Without it, the same underlying fault surfaced as a different class per
 * backend — Predis\Response\ServerException for the Predis client, a bare
 * \RuntimeException for php-redis and Memcached, and nothing at all for APCu —
 * which made it impossible to write one correct error-handling branch in a
 * middleware. See {@see BackendException} and {@see InvalidArgumentException}
 * for the two concrete categories.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
interface RateLimiterExceptionInterface extends \Throwable
{
}
