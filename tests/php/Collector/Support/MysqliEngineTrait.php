<?php
/**
 * Gives a collector database test a MySQL 8.4 or MariaDB 11.4 database when NPE_TEST_MYSQL_HOST is set.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector\Support;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\MysqliDriver;
use NetPlayerEpg\Database\SchemaCatalog;

/**
 * MySQL / MariaDB engine for CollectorDbTestCase subclasses. Reads NPE_TEST_MYSQL_HOST, _PORT, _USER, _PASSWORD and
 * _DATABASE (see MysqliDriverTest). Skips when the host is unset, unless NPE_REQUIRE_DB=1, which turns the skip into a
 * failure. The test drops the schema's tables before and after it runs, so point it only at a throw-away database.
 */
trait MysqliEngineTrait
{
    /**
     * @param SchemaCatalog $catalog Name allowlist.
     * @param Clock $clock Time source.
     * @return DatabaseGateway A connection to the throw-away server database, or a skip or failure when unset.
     */
    protected function createGateway(SchemaCatalog $catalog, Clock $clock): DatabaseGateway
    {
        // No server configured.
        $host = getenv('NPE_TEST_MYSQL_HOST');
        if ($host === false || $host === '') {
            // CI must not skip silently.
            if (getenv('NPE_REQUIRE_DB') === '1') {
                self::fail('NPE_REQUIRE_DB=1 but NPE_TEST_MYSQL_HOST is not set.');
            }
            self::markTestSkipped('NPE_TEST_MYSQL_HOST is not set.');
        }
        // Connection settings.
        $config = [
            'host' => $host,
            'user' => $this->mysqlEnv('NPE_TEST_MYSQL_USER'),
            'password' => $this->mysqlEnv('NPE_TEST_MYSQL_PASSWORD'),
            'database' => $this->mysqlEnv('NPE_TEST_MYSQL_DATABASE'),
        ];
        $port = $this->mysqlEnv('NPE_TEST_MYSQL_PORT');
        if ($port !== '') {
            $config['port'] = (int) $port;
        }
        return new MysqliDriver($config, $catalog);
    }

    /**
     * @param DatabaseGateway $gateway Connection to drop the schema's tables through.
     */
    protected function dropEverything(DatabaseGateway $gateway): void
    {
        // Tables the schema names, children first.
        $order = [
            'fetch_state', 'http_cache', 'source_state', 'host_state',
            'request_logs', 'audit_log', 'api_key_scopes', 'api_keys', 'partners', 'settings', 'snapshots', 'locks',
            'dead_letters', 'jobs', 'channel_logos', 'logos', 'resolved_airings', 'airing_values', 'airing_sources',
            'airings', 'channel_priorities', 'channel_source_map', 'channel_numbers', 'channels', 'organisations',
            'sources', 'schema_migrations',
        ];
        foreach ($order as $table) {
            $gateway->executeScript('DROP TABLE IF EXISTS `' . $table . '`;');
        }
    }

    /**
     * @param string $name An environment variable name.
     * @return string Its value, empty when unset.
     */
    private function mysqlEnv(string $name): string
    {
        // False when unset.
        $value = getenv($name);
        if ($value === false) {
            return '';
        }
        return $value;
    }
}
