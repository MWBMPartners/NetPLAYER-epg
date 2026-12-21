<?php
/**
 * A constraint was broken (unique, foreign key, check or not null).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database\Exception;

/**
 * Thrown when the database refuses a row because of a constraint. Never carries bound values (B5).
 */
final class ConstraintViolationException extends DatabaseException
{
    public const KIND_UNIQUE = 'unique'; // duplicate key
    public const KIND_FOREIGN_KEY = 'foreign_key'; // missing or still-referenced parent row
    public const KIND_CHECK = 'check'; // CHECK rule, type or length error
    public const KIND_NOT_NULL = 'not_null'; // NULL in a required column

    /**
     * @param string $message Text with SQL, engine code and SQLSTATE, never bound values.
     * @param string $kind    One of the KIND_* constants.
     * @param int    $code    Engine error code.
     */
    public function __construct(string $message, private readonly string $kind, int $code = 0)
    {
        // Pass the message and code to RuntimeException. Docs: https://www.php.net/manual/en/class.runtimeexception.php
        parent::__construct($message, $code);
    }

    /**
     * @return string One of unique, foreign_key, check or not_null.
     */
    public function kind(): string
    {
        // Hand back the stored kind.
        return $this->kind;
    }
}
