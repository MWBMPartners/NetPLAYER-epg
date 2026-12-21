<?php
/**
 * Runs the legacy importer contract on SQLite, always, on an in-memory database.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Legacy;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\Sqlite3Driver;

/**
 * SQLite run of the legacy importer contract. Runs on every machine (no server needed).
 */
final class SqliteLegacyImporterTest extends LegacyImporterContractTest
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

    /**
     * @param DatabaseGateway $gateway Connection (nothing to drop: the memory database vanishes on close).
     */
    protected function dropEverything(DatabaseGateway $gateway): void
    {
        // An in-memory database starts empty and vanishes on close; nothing to do.
    }
}
