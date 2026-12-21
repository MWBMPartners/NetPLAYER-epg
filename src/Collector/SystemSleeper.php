<?php
/**
 * The real sleeper: really waits.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Production sleeper.
 */
final class SystemSleeper implements Sleeper
{
    /**
     * @param int $ms How many milliseconds to wait (zero or less means do not wait).
     */
    public function sleepMs(int $ms): void
    {
        // Nothing to wait for when the number is zero or negative.
        if ($ms <= 0) {
            return;
        }
        // usleep() takes microseconds, so multiply by 1000. Docs: https://www.php.net/manual/en/function.usleep.php
        usleep($ms * 1000);
    }
}
