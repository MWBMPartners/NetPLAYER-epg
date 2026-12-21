<?php
/**
 * Thrown when the migration runner stops on purpose (docs/DATABASE-DESIGN.md section 3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database\Migration;

use RuntimeException;

/**
 * A safe stop: nothing was changed by the check that failed. The reason is one of the REASON_* constants.
 */
final class MigrationException extends RuntimeException
{
    /** Another runner holds the lock. */
    public const REASON_LOCKED = 'locked';

    /** A file name or an up/down pair is wrong, or the folder is missing. */
    public const REASON_BAD_FILES = 'bad_files';

    /** A ledger row names a migration whose file is gone. */
    public const REASON_MISSING_FILE = 'missing_file';

    /** An applied migration's file has changed since it ran. */
    public const REASON_CHECKSUM = 'checksum';

    /** A ledger row says `applying`: an earlier run stopped half way. */
    public const REASON_APPLYING = 'applying';

    /** A pending migration has a lower number than one already applied. */
    public const REASON_OUT_OF_ORDER = 'out_of_order';

    /** The caller asked for something that does not make sense (for example a down target above the head). */
    public const REASON_BAD_REQUEST = 'bad_request';

    /**
     * @param string $reason  One of the REASON_* constants.
     * @param string $message Plain-English explanation (never holds secrets or values).
     */
    public function __construct(private readonly string $reason, string $message)
    {
        parent::__construct($message); // the text people read
    }

    /** @return string One of the REASON_* constants. */
    public function reason(): string
    {
        return $this->reason; // what kind of stop this was
    }
}
