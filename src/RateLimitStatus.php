<?php

declare(strict_types=1);

namespace RateLimiter;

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
 * A read-only snapshot of a key's rate-limit state, as returned by
 * {@see Service\RateLimiterInterface::peek()}.
 *
 * It exists so a caller can answer the questions an HTTP response has to
 * answer — how much quota is left, and how long until it comes back — without
 * spending a request to find out. Before it, isLimited() returning a bare bool
 * left no way to emit `X-RateLimit-Remaining` or `Retry-After`, which is most
 * of what makes a rate limiter usable over HTTP: a client that is told only
 * "no" can do nothing smarter than retry blindly.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
final readonly class RateLimitStatus
{
    /**
     * @param int $limit      <p>the $limit the snapshot was taken against, echoed back for convenience</p>
     * @param int $used       <p>requests counted inside the current window. For the Memcached/APCu
     *                        sliding-window counter this is the weighted approximation the algorithm
     *                        actually decides on, rounded — not a raw request tally.</p>
     * @param int $remaining  <p>requests still allowed before the limit bites; never negative</p>
     * @param int $retryAfter <p>seconds until quota is expected to be available again, suitable for a
     *                        `Retry-After` header. 0 when quota is available now. See
     *                        {@see Service\RateLimiterInterface::peek()} for why this is an
     *                        upper bound on some backends, never an under-estimate.</p>
     */
    public function __construct(
        public int $limit,
        public int $used,
        public int $remaining,
        public int $retryAfter,
    ) {
    }

    /**
     * <p>True when the quota is spent, i.e. the next request would be refused.</p>.
     *
     * <p>Note this is not the same reading as the LAST isLimited() call: with
     * $used exactly equal to $limit that call returned false (the request was
     * allowed, being the $limit-th), while this returns true because the next
     * one will not be. That is the reading a response header wants.</p>
     */
    public function isExhausted(): bool
    {
        return 0 === $this->remaining;
    }
}
