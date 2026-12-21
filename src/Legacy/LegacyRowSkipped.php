<?php
/**
 * One legacy row was left out, for a stated reason (docs/DATABASE-DESIGN.md section 4, step 11).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Legacy;

use RuntimeException;

/**
 * The reason is a short fixed code such as `no-name`; it never holds a value from the row (B5).
 */
final class LegacyRowSkipped extends RuntimeException
{
    /**
     * @param string $reason A short fixed reason code (lower-case letters and hyphens).
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct('A legacy row was skipped: ' . $reason);
    }
}
