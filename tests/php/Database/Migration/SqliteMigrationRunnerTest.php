<?php
/**
 * Runs the migration runner tests on SQLite (in memory).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Database\Migration;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\Sqlite3Driver;

/**
 * SQLite flavour of the shared tests.
 */
final class SqliteMigrationRunnerTest extends MigrationRunnerContractTest
{
    /**
     * @param SchemaCatalog $catalog Name allowlist.
     * @param Clock         $clock   Time source.
     * @return DatabaseGateway A throw-away in-memory database.
     */
    protected function createGateway(SchemaCatalog $catalog, Clock $clock): DatabaseGateway
    {
        return new Sqlite3Driver(Sqlite3Driver::MEMORY, $catalog, $clock);
    }

    /** @param DatabaseGateway $gateway Connection to drop the tables through. */
    protected function dropEverything(DatabaseGateway $gateway): void
    {
        // An in-memory database starts empty and vanishes on close; nothing to do.
    }

    /**
     * @param string $table Table name.
     * @return bool True when it exists.
     */
    protected function tableExists(string $table): bool
    {
        return (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `sqlite_master` WHERE `type` = ? AND `name` = ?', ['table', $table]) === 1;
    }
}
