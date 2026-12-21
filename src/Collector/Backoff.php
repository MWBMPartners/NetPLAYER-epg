<?php
/**
 * Retry delays with jitter (collector design section 1, FETCH-ETIQUETTE section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use Random\Randomizer;

/**
 * Pure helper: a random wait between half and all of min(6 hours, 1 minute x 2^attempt). The random part
 * ("jitter") spreads retries out so they never fall in step. Docs: https://www.php.net/manual/en/class.random-randomizer.php
 */
final class Backoff
{
    /**
     * The longest base wait: 6 hours in seconds.
     */
    public const CEILING_SECONDS = 21600;

    /**
     * The base wait for attempt 0: one minute.
     */
    public const BASE_SECONDS = 60;

    /**
     * @param int $attempt How many attempts have failed so far (0 for the first retry).
     * @param Randomizer $random Source of randomness (a seeded engine in tests).
     * @return int Seconds to wait.
     */
    public static function delaySeconds(int $attempt, Randomizer $random): int
    {
        // A negative count is treated as zero.
        $count = max(0, $attempt);
        // Beyond 20 doublings the ceiling applies anyway; this stops the shift growing silly.
        $count = min($count, 20);
        // The base wait before jitter, never above the ceiling.
        $base = min(self::CEILING_SECONDS, self::BASE_SECONDS * (1 << $count));
        // Half of it, rounded up.
        $low = intdiv($base + 1, 2);
        // A random whole number of seconds from half to all.
        return $random->getInt($low, $base);
    }
}
