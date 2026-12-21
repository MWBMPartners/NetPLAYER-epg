<?php
/**
 * Runs the collector state contract on SQLite, always, on an in-memory database.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Tests\Collector\Support\SqliteEngineTrait;

/**
 * Sqlite run of the collector state contract.
 */
final class SqliteCollectorStateTest extends CollectorStateContractTest
{
    use SqliteEngineTrait;
}
