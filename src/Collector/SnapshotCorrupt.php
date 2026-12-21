<?php
/**
 * Thrown when a snapshot file or its index row cannot be trusted (docs/COLLECTOR-DESIGN.md section 3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * The file is not valid gzip, is too large once unpacked, does not match its recorded size or SHA-256 hash,
 * or its stored path breaks the path rule (a possible path traversal attempt).
 */
final class SnapshotCorrupt extends SnapshotException
{
}
