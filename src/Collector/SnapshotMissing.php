<?php
/**
 * Thrown when a snapshot's row or file cannot be found (docs/COLLECTOR-DESIGN.md section 3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * No index row for the id, or the row exists but its file is gone.
 */
final class SnapshotMissing extends SnapshotException
{
}
