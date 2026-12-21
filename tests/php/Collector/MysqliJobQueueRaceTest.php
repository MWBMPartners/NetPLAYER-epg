<?php
/**
 * Runs the queue-cap race test on MySQL 8.4 or MariaDB 11.4 when NPE_TEST_MYSQL_HOST is set.
 *
 * Reads NPE_TEST_MYSQL_HOST, _PORT, _USER, _PASSWORD and _DATABASE (see MysqliDriverTest). Skips when the host is
 * unset, unless NPE_REQUIRE_DB=1, which turns the skip into a failure. The test drops the schema's tables before
 * and after it runs, so point it only at a throw-away database. Made-up data only (B5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\MysqliDriver;
use NetPlayerEpg\Database\SchemaCatalog;

/**
 * MySQL / MariaDB run of the queue-cap race test.
 */
final class MysqliJobQueueRaceTest extends JobQueueRaceContractTest
{
    /** Tables the schema names, children first (same list as MysqliJobQueueTest). */
    private const DROP_ORDER = [
        'fetch_state', 'http_cache', 'source_state', 'host_state',
        'request_logs', 'audit_log', 'api_key_scopes', 'api_keys', 'partners', 'settings', 'snapshots', 'locks',
        'dead_letters', 'jobs', 'channel_logos', 'logos', 'resolved_airings', 'airing_values', 'airing_sources',
        'airings', 'channel_priorities', 'channel_source_map', 'channel_numbers', 'channels', 'organisations',
        'sources', 'schema_migrations',
    ];

    /**
     * @param SchemaCatalog $catalog Name allowlist.
     * @param Clock         $clock   Time source.
     * @return DatabaseGateway A connection to the throw-away server database whose lock wait is one second.
     */
    protected function openConnection(SchemaCatalog $catalog, Clock $clock): DatabaseGateway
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
        $gateway = new MysqliDriver($config, $catalog);
        // A blocked writer gives up after one second instead of the server's default of fifty. Fixed statement, no values.
        $gateway->executeScript('SET SESSION innodb_lock_wait_timeout = 1;');
        return $gateway;
    }

    /**
     * @param DatabaseGateway $gateway Connection to drop the schema's tables through.
     */
    protected function dropEverything(DatabaseGateway $gateway): void
    {
        foreach (self::DROP_ORDER as $table) {
            $gateway->executeScript('DROP TABLE IF EXISTS `' . $table . '`;'); // children first
        }
    }

    /**
     * @param string $name An environment variable name.
     * @return string Its value, empty when unset.
     */
    private function env(string $name): string
    {
        $value = getenv($name); // false when unset
        if ($value === false) {
            return '';
        }
        return $value;
    }
}
