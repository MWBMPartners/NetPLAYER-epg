<?php
/**
 * The real clock: reads the server's time.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database;

/**
 * Production clock.
 */
final class SystemClock implements Clock
{
    /**
     * @return int Current time in Unix seconds.
     */
    public function now(): int
    {
        // time() returns whole seconds since the Unix epoch. Docs: https://www.php.net/manual/en/function.time.php
        return time();
    }
}
