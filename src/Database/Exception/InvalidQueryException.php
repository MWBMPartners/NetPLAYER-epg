<?php
/**
 * Caller bug: name not allowlisted, quote in SQL, wrong ? count, bad param type or empty where.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database\Exception;

/**
 * Caller bug: name not allowlisted, quote in SQL, wrong ? count, bad param type or empty where.
 */
final class InvalidQueryException extends DatabaseException
{
}
