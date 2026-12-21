<?php
/**
 * A clock that also reports milliseconds, for pacing and deadlines (collector design section 0).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Database\Clock;

/**
 * Adds millisecond time to the whole-second Clock. Tests use FakeMilliClock so nothing really waits.
 */
interface MilliClock extends Clock
{
    /**
     * @return int Current time in Unix milliseconds (thousandths of a second since 1 January 1970 UTC).
     */
    public function nowMs(): int;
}
