<?php
/**
 * Runs the migration runner tests on MySQL or MariaDB.
 *
 * Reads NPE_TEST_MYSQL_HOST, _PORT, _USER, _PASSWORD and _DATABASE (see MysqliDriverTest). Skips when the host
 * is unset, unless NPE_REQUIRE_DB=1, which turns the skip into a failure. Made-up data only (B5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Database\Migration;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\MysqliDriver;
use NetPlayerEpg\Database\SchemaCatalog;

/**
 * MySQL / MariaDB flavour of the shared tests.
 */
final class MysqliMigrationRunnerTest extends MigrationRunnerContractTest
{
    /**
     * @param SchemaCatalog $catalog Name allowlist.
     * @param Clock         $clock   Time source (the MySQL driver does not use it; the runner does).
     * @return DatabaseGateway A connection to the test database.
     */
    protected function createGateway(SchemaCatalog $catalog, Clock $clock): DatabaseGateway
    {
        $host = getenv('NPE_TEST_MYSQL_HOST'); // false when unset
        if ($host === false || $host === '') {
            if (getenv('NPE_REQUIRE_DB') === '1') {
                self::fail('NPE_REQUIRE_DB=1 but NPE_TEST_MYSQL_HOST is not set.'); // CI must not skip silently
            }
            self::markTestSkipped('NPE_TEST_MYSQL_HOST is not set.');
        }
        $config = [
            'host' => $host,
            'user' => $this->env('NPE_TEST_MYSQL_USER'),
            'password' => $this->env('NPE_TEST_MYSQL_PASSWORD'),
            'database' => $this->env('NPE_TEST_MYSQL_DATABASE'),
        ];
        $port = $this->env('NPE_TEST_MYSQL_PORT');
        if ($port !== '') {
            $config['port'] = (int) $port; // optional port
        }
        return new MysqliDriver($config, $catalog);
    }

    /** @param DatabaseGateway $gateway Connection to drop the tables through. */
    protected function dropEverything(DatabaseGateway $gateway): void
    {
        // Children first, because of the foreign key.
        $gateway->executeScript("DROP TABLE IF EXISTS `gadget_notes`;\nDROP TABLE IF EXISTS `gadgets`;\nDROP TABLE IF EXISTS `half_done`;\nDROP TABLE IF EXISTS `stray_things`;\nDROP TABLE IF EXISTS `schema_migrations`;");
    }

    /**
     * @param string $table Table name.
     * @return bool True when it exists.
     */
    protected function tableExists(string $table): bool
    {
        return (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?', [$table]) === 1;
    }

    /** @return string An environment value, empty when unset. */
    private function env(string $name): string
    {
        $value = getenv($name);
        if ($value === false) {
            return '';
        }
        return $value;
    }
}
