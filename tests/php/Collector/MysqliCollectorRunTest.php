<?php
/**
 * MySQL and MariaDB run of the collector-run contract. Skipped unless NPE_TEST_MYSQL_HOST is set (CI sets
 * NPE_REQUIRE_DB=1, which turns a skip into a failure).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Tests\Collector\Support\MysqliEngineTrait;

final class MysqliCollectorRunTest extends CollectorRunContractTest
{
    use MysqliEngineTrait;
}
