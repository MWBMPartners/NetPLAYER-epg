<?php
/**
 * Gives a collector database test an in-memory SQLite database.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector\Support;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\Sqlite3Driver;

/**
 * SQLite engine for CollectorDbTestCase subclasses. Runs on every machine (no server needed).
 */
trait SqliteEngineTrait
{
    /**
     * @param SchemaCatalog $catalog Name allowlist.
     * @param Clock $clock Time source.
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
