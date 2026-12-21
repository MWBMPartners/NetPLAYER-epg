<?php
/**
 * What a connected database can and cannot do, so callers adapt without engine checks.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database;

/**
 * Read-only facts about one connected database.
 */
final readonly class Capabilities
{
    /**
     * @param bool   $transactionalDdl   SQLite true; MySQL false (each DDL statement commits at once).
     * @param bool   $concurrentWriters  MySQL true; SQLite false (one writer at a time).
     * @param bool   $skipLocked         MySQL 8.0.1+ / MariaDB 10.6+ true; SQLite false.
     * @param bool   $savepoints         True on both.
     * @param int    $maxPlaceholders    MySQL 65535; SQLite 32766 (insertMany chunks by this).
     * @param int    $maxIdentifierLength 63 on both.
     * @param string $serverVersion      For example "8.4.3", "11.4.4-MariaDB" or "3.46.1".
     */
    public function __construct(
        public bool $transactionalDdl, // DDL can be rolled back
        public bool $concurrentWriters, // several writers at once
        public bool $skipLocked, // SELECT ... SKIP LOCKED available
        public bool $savepoints, // nested transactions via savepoints
        public int $maxPlaceholders, // most ? marks in one statement
        public int $maxIdentifierLength, // longest table or column name
        public string $serverVersion, // version text from the server
    ) {
    }
}
