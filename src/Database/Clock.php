<?php
/**
 * Source of the current time, so tests can freeze it (design rule 8).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database;

/**
 * Gives the current time as Unix seconds (whole seconds since 1 January 1970 UTC).
 */
interface Clock
{
    /**
     * @return int Current time in Unix seconds.
     */
    public function now(): int;
}
