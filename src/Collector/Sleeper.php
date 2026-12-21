<?php
/**
 * Something that waits, so tests can skip the waiting (collector design section 0).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Pauses the program for a number of milliseconds.
 */
interface Sleeper
{
    /**
     * @param int $ms How many milliseconds to wait (zero or less means do not wait).
     */
    public function sleepMs(int $ms): void;
}
