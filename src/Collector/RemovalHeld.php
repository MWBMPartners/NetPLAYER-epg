<?php
/**
 * A parsed day that would remove too much (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use RuntimeException;

/**
 * The removal guard fired: the job is buried with `held_for_review` so a person decides.
 */
final class RemovalHeld extends RuntimeException
{
}
