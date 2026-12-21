<?php
/**
 * The real millisecond clock: reads the server's time.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Production millisecond clock.
 */
final class SystemMilliClock implements MilliClock
{
    /**
     * @return int Current time in Unix seconds.
     */
    public function now(): int
    {
        // Whole seconds are the milliseconds divided by 1000 (rounded down).
        return intdiv($this->nowMs(), 1000);
    }

    /**
     * @return int Current time in Unix milliseconds.
     */
    public function nowMs(): int
    {
        // microtime(true) is seconds with a fraction; times 1000 and floored gives milliseconds.
        // Docs: https://www.php.net/manual/en/function.microtime.php
        return (int) floor(microtime(true) * 1000);
    }
}
