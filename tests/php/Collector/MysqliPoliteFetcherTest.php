<?php
/**
 * Runs the PoliteFetcher contract on MySQL 8.4 or MariaDB 11.4 when NPE_TEST_MYSQL_HOST is set (see MysqliEngineTrait).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Tests\Collector\Support\MysqliEngineTrait;

/**
 * Mysqli run of the PoliteFetcher contract.
 */
final class MysqliPoliteFetcherTest extends PoliteFetcherContractTest
{
    use MysqliEngineTrait;
}
