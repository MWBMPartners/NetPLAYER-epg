<?php
/**
 * Base class for every snapshot store failure (docs/COLLECTOR-DESIGN.md section 3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use RuntimeException;

/**
 * Something went wrong storing, finding or reading a snapshot. Messages never hold a URL, a body or a full path.
 */
class SnapshotException extends RuntimeException
{
}
