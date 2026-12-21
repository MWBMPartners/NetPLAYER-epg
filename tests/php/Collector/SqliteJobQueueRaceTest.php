<?php
/**
 * Runs the queue-cap race test on SQLite, always, with two connections to one throw-away database file.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\Sqlite3Driver;

/**
 * SQLite run of the queue-cap race test. Runs on every machine (no server needed).
 */
final class SqliteJobQueueRaceTest extends JobQueueRaceContractTest
{
    /**
     * @param SchemaCatalog $catalog Name allowlist.
     * @param Clock         $clock   Time source.
     * @return DatabaseGateway A connection to the shared file, waiting only 50 ms for a lock.
     */
    protected function openConnection(SchemaCatalog $catalog, Clock $clock): DatabaseGateway
    {
        // The sleeper hook makes the driver's own retry pauses instant, so a blocked writer fails fast.
        return new Sqlite3Driver($this->folder . DIRECTORY_SEPARATOR . 'race.sqlite', $catalog, $clock, 50, static function (int $microseconds): void {
        });
    }

    /**
     * @param DatabaseGateway $gateway Connection (nothing to drop: the folder is removed afterwards).
     */
    protected function dropEverything(DatabaseGateway $gateway): void
    {
        // The throw-away file is deleted with the folder.
    }
}
