<?php
/**
 * A test clock that moves forward on every call, so any write on a later run would show up as a changed time.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Legacy\Support;

use NetPlayerEpg\Database\Clock;

/**
 * Returns start, start + 1, start + 2 and so on.
 */
final class AdvancingClock implements Clock
{
    /** @var int The next time to give. */
    private int $next;

    /**
     * @param int $start The first time, Unix seconds.
     */
    public function __construct(int $start)
    {
        $this->next = $start;
    }

    /**
     * @return int The next time (and the clock moves on).
     */
    public function now(): int
    {
        $value = $this->next;
        $this->next++;
        return $value;
    }
}
