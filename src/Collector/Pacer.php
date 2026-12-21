<?php
/**
 * The minimum gap between two requests to the same host (collector design section 1, FETCH-ETIQUETTE section 3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use Random\Randomizer;

/**
 * Remembers, per host, the earliest moment the next request may be sent (`host_state.next_allowed_ms`). After each
 * request the gap is set to the largest of the tier default, the provider's own `min_gap_ms`, robots.txt Crawl-delay
 * and a 1 second code floor, plus a random 0 to 20 percent so requests never fall into a fixed rhythm.
 */
final class Pacer
{
    /**
     * The code floor: no gap is ever shorter than this (1 second).
     */
    public const FLOOR_MS = 1000;

    /**
     * Largest random extra, in percent of the gap.
     */
    public const MAX_JITTER_PERCENT = 20;

    /**
     * Default gap per tier (D-002): official 1 s, provider by provider 5 s, any URL 10 s.
     */
    private const TIER_GAP_MS = [1 => 1000, 2 => 5000, 3 => 10000];

    /**
     * @param DatabaseGateway $gateway The database.
     * @param Clock $clock Source of `updated_at` times.
     * @param Randomizer $random Source of the jitter (a seeded engine in tests).
     */
    public function __construct(
        private readonly DatabaseGateway $gateway, // database
        private readonly Clock $clock, // time
        private readonly Randomizer $random // jitter
    ) {
    }

    /**
     * @param int $tier The provider's tier (1, 2 or 3). An unknown tier gets the slowest default.
     * @param int $minGapMs The provider's own minimum gap from the register.
     * @param int $crawlDelayMs The host's robots.txt Crawl-delay in milliseconds (0 when none).
     * @return int The gap before jitter, in milliseconds.
     */
    public static function gapMs(int $tier, int $minGapMs, int $crawlDelayMs): int
    {
        // The tier default; an unknown tier is treated as tier 3.
        $default = self::TIER_GAP_MS[3];
        if (isset(self::TIER_GAP_MS[$tier])) {
            $default = self::TIER_GAP_MS[$tier];
        }
        // The largest of everything that applies.
        return max($default, $minGapMs, $crawlDelayMs, self::FLOOR_MS);
    }

    /**
     * @param string $host The (lower-case) host name.
     * @param int $nowMs Current Unix milliseconds.
     * @return int Milliseconds to wait before a request may go (0 when none).
     */
    public function waitMs(string $host, int $nowMs): int
    {
        // The stored earliest time.
        $value = $this->gateway->fetchValue('SELECT `next_allowed_ms` FROM `host_state` WHERE `host` = ?', [$host]);
        // Never seen: no wait.
        if ($value === null) {
            return 0;
        }
        // Wait until that time.
        return max(0, (int) $value - $nowMs);
    }

    /**
     * Sets the earliest time of the next request, after one has been made.
     *
     * @param string $host The (lower-case) host name.
     * @param int $gapMs The gap before jitter (see gapMs()).
     * @param int $nowMs Current Unix milliseconds.
     */
    public function mark(string $host, int $gapMs, int $nowMs): void
    {
        // Random extra, whole percent from 0 to 20.
        $percent = $this->random->getInt(0, self::MAX_JITTER_PERCENT);
        // Gap with the extra added.
        $total = $gapMs + intdiv($gapMs * $percent, 100);
        // Insert the host row or move its time on, leaving the robots columns alone.
        $this->gateway->upsert(
            'host_state',
            ['host' => $host, 'next_allowed_ms' => $nowMs + $total, 'updated_at' => $this->clock->now()],
            ['host'],
            ['next_allowed_ms', 'updated_at']
        );
    }
}
