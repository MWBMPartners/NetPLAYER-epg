<?php
/**
 * Runs the real migrations 0001 to 0009 (`_sql/migrations/`) on SQLite and on MySQL / MariaDB.
 *
 * For each engine: `up`, then `verify` (must report no differences against `_sql/schema/schema.json`), then
 * `down` to 0, then `up` again and `verify` again. A channel code with capitals or spaces must be refused by the
 * database itself (the CHECK constraint). MySQL / MariaDB reads NPE_TEST_MYSQL_HOST, _PORT, _USER, _PASSWORD and
 * _DATABASE; it skips when the host is unset, unless NPE_REQUIRE_DB=1, which turns the skip into a failure. The
 * test drops the schema's tables before and after it runs, so point it only at a throw-away database. Made-up data
 * only (B5). docs/DATABASE-DESIGN.md section 4, step 6.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Database\Migration;

use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Exception\ConstraintViolationException;
use NetPlayerEpg\Database\MysqliDriver;
use NetPlayerEpg\Database\Migration\MigrationRunner;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\Sqlite3Driver;
use NetPlayerEpg\Tests\Database\FixedClock;
use PHPUnit\Framework\TestCase;

/**
 * Real migration files, both engines.
 */
final class RealMigrationsTest extends TestCase
{
    /** The frozen time every row gets. */
    private const NOW = 1800000000;

    /** Every migration number, ascending. */
    private const VERSIONS = [1, 2, 3, 4, 5, 6, 7, 8, 9];

    /** Tables the schema names, in an order that lets each one be dropped (children first). */
    private const DROP_ORDER = [
        'fetch_state', 'http_cache', 'source_state', 'host_state',
        'request_logs', 'audit_log', 'api_key_scopes', 'api_keys', 'partners', 'settings', 'snapshots', 'locks',
        'dead_letters', 'jobs', 'channel_logos', 'logos', 'resolved_airings', 'airing_values', 'airing_sources',
        'airings', 'channel_priorities', 'channel_source_map', 'channel_numbers', 'channels', 'organisations',
        'sources', 'schema_migrations',
    ];

    /** Test: SQLite round trip, always run. */
    public function testSqliteRoundTripMatchesSchema(): void
    {
        $schema = $this->schema();
        $gateway = new Sqlite3Driver(Sqlite3Driver::MEMORY, new SchemaCatalog($schema), new FixedClock(self::NOW));
        try {
            $this->roundTrip($gateway, $schema);
        } finally {
            $gateway->close();
        }
    }

    /** Test: MySQL / MariaDB round trip, run when NPE_TEST_MYSQL_HOST is set. */
    public function testMysqlRoundTripMatchesSchema(): void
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
        $schema = $this->schema();
        $gateway = new MysqliDriver($config, new SchemaCatalog($schema));
        try {
            $this->dropSchemaTables($gateway); // clean slate
            $this->roundTrip($gateway, $schema);
        } finally {
            $this->dropSchemaTables($gateway);
            $gateway->close();
        }
    }

    /**
     * Up, verify, down to 0, up, verify, and the channel-code check.
     *
     * @param DatabaseGateway $gateway The empty database under test.
     * @param array<mixed>    $schema  The decoded schema.json.
     */
    private function roundTrip(DatabaseGateway $gateway, array $schema): void
    {
        $folder = sys_get_temp_dir() . '/npe-real-migrations-' . bin2hex(random_bytes(6)); // unique throw-away folder
        mkdir($folder, 0700, true);
        $lockPath = $folder . '/migrate.lock';
        try {
            $runner = new MigrationRunner($gateway, new FixedClock(self::NOW), $this->migrationsDir(), $lockPath, $schema);
            $first = $runner->up();
            self::assertSame(self::VERSIONS, $first->applied, 'first up applies every migration in order');
            self::assertSame([], $first->problems, 'first up reports no structure differences');
            self::assertSame([], $runner->verify(), 'structure matches schema.json after up');
            $this->assertCheckConstraints($gateway);
            self::assertSame(array_reverse(self::VERSIONS), $runner->down(0), 'down to 0 undoes every migration');
            $second = $runner->up();
            self::assertSame(self::VERSIONS, $second->applied, 'second up applies every migration again');
            self::assertSame([], $runner->verify(), 'structure matches schema.json after the second up');
        } finally {
            if (is_file($lockPath)) {
                unlink($lockPath);
            }
            rmdir($folder);
        }
    }

    /**
     * The database itself must refuse a channel code with capitals or spaces, and accept a valid one.
     *
     * @param DatabaseGateway $gateway A database with migrations 0001 to 0009 applied.
     */
    private function assertCheckConstraints(DatabaseGateway $gateway): void
    {
        // Migration 0007 already seeds `manual` and `legacy`, so this made-up source needs its own code.
        $sourceId = $gateway->insert('sources', [
            'code' => 'made-up-source',
            'name' => 'Made-up manual source',
            'kind' => 'manual',
            'default_rank' => 0,
            'is_enabled' => 1,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ]);
        $validId = $gateway->insert('channels', $this->channelRow('demo-one.hd', $sourceId));
        self::assertGreaterThan(0, $validId, 'a valid channel code is accepted');
        // Remove the test channel again, so the down migrations can drop the seeded sources it points at.
        $gateway->delete('channels', ['id' => $validId]);
        try {
            $gateway->insert('channels', $this->channelRow('Bad Code', $sourceId)); // capitals and a space
            self::fail('the database accepted a channel code with capitals and a space');
        } catch (ConstraintViolationException $e) {
            self::assertSame('check', $e->kind(), 'the refusal is a CHECK constraint');
        }
    }

    /**
     * @param string $code     Channel code to store.
     * @param int    $sourceId The made-up source the channel points at.
     * @return array<string, int|float|string|null> One row for the channels table.
     */
    private function channelRow(string $code, int $sourceId): array
    {
        return [
            'code' => $code,
            'name' => 'Made-up channel',
            'kind' => 'tv',
            'status' => 'active',
            'time_zone' => 'Europe/London',
            'origin_source_id' => $sourceId,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ];
    }

    /**
     * Drop every table the schema names (MySQL test database only).
     *
     * @param DatabaseGateway $gateway Connection to the throw-away database.
     */
    private function dropSchemaTables(DatabaseGateway $gateway): void
    {
        foreach (self::DROP_ORDER as $table) {
            $gateway->executeScript('DROP TABLE IF EXISTS `' . $table . '`;');
        }
    }

    /** @return string The folder that holds one sub-folder per engine. */
    private function migrationsDir(): string
    {
        return $this->root() . '/_sql/migrations';
    }

    /** @return string The repository root. */
    private function root(): string
    {
        return dirname(__DIR__, 4);
    }

    /** @return array<mixed> The decoded _sql/schema/schema.json. */
    private function schema(): array
    {
        $text = file_get_contents($this->root() . '/_sql/schema/schema.json');
        self::assertIsString($text);
        $decoded = json_decode($text, true);
        self::assertIsArray($decoded);
        return $decoded;
    }

    /**
     * @param string $name An environment variable name.
     * @return string Its value, empty when unset.
     */
    private function env(string $name): string
    {
        $value = getenv($name);
        if ($value === false) {
            return '';
        }
        return $value;
    }
}
