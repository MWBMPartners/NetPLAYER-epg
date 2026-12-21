<?php
/**
 * SQLite run of the collector-run contract (docs/COLLECTOR-DESIGN.md section 2, step 10). Runs on every machine.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Tests\Collector\Support\SqliteEngineTrait;

final class SqliteCollectorRunTest extends CollectorRunContractTest
{
    use SqliteEngineTrait;
}
