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
 * Redis primitive needed by the sliding-window-log algorithm: record the
 * current request's timestamp in a per-key sorted set, evict everything
 * older than the window, and return the resulting count — atomically, so
 * concurrent requests never observe a partially-updated set.
 *
 * Kept separate from RedisAdapterInterface (INCR/EXPIRE/GET/DEL, used by the
 * fixed-window algorithm) because it is a different, unrelated primitive:
 * folding it into that interface would force every existing implementer to
 * also support sorted sets it may never use. PredisAdapter and
 * PhpRedisAdapter both implement this interface in addition to
 * RedisAdapterInterface.
 *
 * @author Stefano Perrini <perrini.stefano@gmail.com> aka La Matrigna
 */
interface SlidingLogAdapterInterface
{
    /**
     * Atomically, in a single transaction:
     *   1. ZADD key $score $member           — record this request
     *   2. ZREMRANGEBYSCORE key -inf ($cutoff — evict entries older than the window
     *   3. ZREMRANGEBYRANK key 0 -($limit+2) — evict all but the $limit + 1 newest
     *                                           entries still in the window (see below)
     *   4. ZCARD key                         — count what's left (includes the new member)
     *   5. EXPIRE key $ttl                   — bound the key's lifetime so an inactive
     *                                          key doesn't linger in memory forever
     *      (ZREMRANGEBYSCORE only trims when a new request arrives, so a key with no
     *      further traffic would otherwise never be cleaned up)
     *
     * Step 3 is what keeps this algorithm's memory bounded. Without it the set
     * grows once per request for as long as a client keeps knocking — including
     * for requests that are already being blocked, which also keep refreshing
     * the EXPIRE in step 5, so the key never gets the chance to fall out on its
     * own. A single key under sustained load reached 20k members / ~3 MB in
     * testing and would have kept going; a handful of such keys is enough to
     * push a Redis instance into eviction or OOM. The fixed-window and
     * bucket-counter algorithms have no equivalent exposure — they store one
     * integer per key regardless of traffic.
     *
     * Capping at $limit + 1 keeps the "is it over the limit?" answer exact: a
     * caller only ever compares the result against $limit, so any count above
     * $limit is equivalent, and one spare member is all that is needed to
     * distinguish "exactly at the limit" from "over it". The entries dropped
     * are always the OLDEST in the window, which are also the first that would
     * have aged out by score anyway, so the count never decays sooner than it
     * would have without the cap.
     *
     * @param string $member a value unique per call, so two requests scored at the
     *                       same instant don't collide into a single ZSET entry
     * @param int    $limit  the caller's threshold, used only to size the cap in
     *                       step 3; implementations must treat a non-positive
     *                       value as 0 rather than computing a negative cap
     *
     * @return int the cardinality after trimming, i.e. the number of requests
     *             still inside the sliding window (including this one), saturated
     *             at $limit + 1
     *
     * @throws \RateLimiter\Exception\BackendException if the transaction could not be completed
     */
    public function recordAndCount(string $key, float $score, string $member, float $cutoff, int $ttl, int $limit): int;

    /**
     * How many entries of $key still fall inside the window, i.e. score newer
     * than $cutoff — WITHOUT recording anything or evicting anything.
     *
     * Deliberately does not trim first: peek() must not have side effects, and
     * stale entries are excluded by the score range anyway, so the answer is
     * the same as the one recordAndCount() would give.
     *
     * @return int the number of requests inside the trailing window, capped in
     *             practice by recordAndCount()'s own memory trim
     *
     * @throws \RateLimiter\Exception\BackendException
     */
    public function countSince(string $key, float $cutoff): int;
}
