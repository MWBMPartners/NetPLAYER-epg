<?php
/**
 * One migration: a numbered pair of SQL files for one engine.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database\Migration;

/**
 * Value object describing `NNNN_name.up.sql` and `NNNN_name.down.sql`.
 */
final readonly class MigrationFile
{
    /**
     * @param int    $version  The number NNNN as an integer.
     * @param string $name     The lower-case short name.
     * @param string $upPath   Full path of the up file.
     * @param string $downPath Full path of the down file.
     * @param string $checksum SHA-256 of the up file with LF line endings.
     */
    public function __construct(
        public int $version,
        public string $name,
        public string $upPath,
        public string $downPath,
        public string $checksum,
    ) {
    }
}
