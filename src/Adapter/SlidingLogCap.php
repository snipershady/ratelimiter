<?php

declare(strict_types=1);

namespace RateLimiter\Adapter;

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
 * The one piece of arithmetic behind the sliding log's memory cap (see
 * {@see SlidingLogAdapterInterface::recordAndCount()}), shared by PredisAdapter
 * and PhpRedisAdapter.
 *
 * It lives here rather than being written out twice because the two adapters
 * feed it into ZREMRANGEBYRANK, where an off-by-one silently changes the
 * answer instead of failing loudly: keeping one member too few makes a client
 * at exactly the limit look under it forever, and a negative bound would wipe
 * the whole set on every request.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
final class SlidingLogCap
{
    /**
     * How many of the newest members the sliding log must retain for a given
     * $limit: one more than the limit, which is the smallest number that still
     * distinguishes "exactly at the limit" from "over it".
     *
     * A non-positive $limit is clamped to 0 (retaining a single member). Such
     * a limit means "block everything", so the retained count is irrelevant to
     * the answer — but left unclamped it would make the caller's
     * ZREMRANGEBYRANK bound non-negative, which trims from the wrong end and
     * empties the set on every call.
     *
     * $limit has no upper bound (see AbstractRateLimiterService::checkLimit()),
     * so PHP_INT_MAX is a reachable input and the "+ 1" would silently become
     * a float, which this int return type then rejects with a TypeError from
     * inside the transaction. Saturating instead is exact for every practical
     * purpose: a limit that large already means "never trim".
     */
    public static function keep(int $limit): int
    {
        $limit = max($limit, 0);

        return \PHP_INT_MAX === $limit ? \PHP_INT_MAX : $limit + 1;
    }
}
