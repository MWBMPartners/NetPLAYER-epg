<?php
/**
 * Database engines the gateway supports (docs/DATABASE-DESIGN.md section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database;

/**
 * The two engine families. MariaDB counts as MySql here; the driver tells them apart by server version.
 * Docs: https://www.php.net/manual/en/language.enumerations.backed.php
 */
enum Engine: string
{
    case MySql = 'mysql'; // MySQL and MariaDB, reached through ext mysqli
    case Sqlite = 'sqlite'; // SQLite 3.37+, reached through ext sqlite3
}
