<?php
/**
 * A clock that always says the same time, so tests can freeze it (design rule 8).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Database;

use NetPlayerEpg\Database\Clock;

/**
 * Test clock with a fixed time.
 */
final class FixedClock implements Clock
{
    /**
     * @param int $now The time to report, in Unix seconds.
     */
    public function __construct(private readonly int $now) // keep the fixed time
    {
    }

    /**
     * @return int The fixed time.
     */
    public function now(): int
    {
        return $this->now; // never changes
    }
}
