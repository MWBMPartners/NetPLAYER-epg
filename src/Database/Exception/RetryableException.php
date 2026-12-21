<?php
/**
 * Deadlock, lock wait or busy database: the whole transaction may be run again.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database\Exception;

/**
 * Deadlock, lock wait or busy database: the whole transaction may be run again.
 */
final class RetryableException extends DatabaseException
{
}
