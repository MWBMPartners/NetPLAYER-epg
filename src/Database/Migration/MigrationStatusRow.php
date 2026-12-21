<?php
/**
 * One line of `bin/migrate.php status`.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database\Migration;

/**
 * Value object: a migration and where it stands.
 */
final readonly class MigrationStatusRow
{
    /** The migration is applied. */
    public const STATE_APPLIED = 'applied';

    /** The migration stopped half way (MySQL only). */
    public const STATE_APPLYING = 'applying';

    /** The migration has not run yet. */
    public const STATE_PENDING = 'pending';

    /** The ledger has a row but the file is gone. */
    public const STATE_MISSING_FILE = 'missing-file';

    /**
     * @param int      $version    Migration number.
     * @param string   $name       Short name.
     * @param string   $state      One of the STATE_* constants.
     * @param int|null $appliedAt  Unix seconds it finished, or null.
     * @param bool     $checksumOk False when the file no longer matches what ran.
     */
    public function __construct(
        public int $version,
        public string $name,
        public string $state,
        public ?int $appliedAt,
        public bool $checksumOk,
    ) {
    }
}
