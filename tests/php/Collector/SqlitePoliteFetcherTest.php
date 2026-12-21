<?php
/**
 * Runs the PoliteFetcher contract on SQLite, always, on an in-memory database.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Tests\Collector\Support\SqliteEngineTrait;

/**
 * Sqlite run of the PoliteFetcher contract.
 */
final class SqlitePoliteFetcherTest extends PoliteFetcherContractTest
{
    use SqliteEngineTrait;
}
