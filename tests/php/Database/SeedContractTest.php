<?php
/**
 * Proves migration 0007 (seed sources and settings) and the SettingsRepository and SourceRepository classes, on
 * every engine. Runs all migrations 0001 to 0009 from `_sql/migrations/` (docs/DATABASE-DESIGN.md section 4, step 8).
 *
 * A subclass supplies an empty database for one engine. Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Database;

use InvalidArgumentException;
use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Migration\MigrationChecker;
use NetPlayerEpg\Database\Migration\MigrationRunner;
use NetPlayerEpg\Database\Migration\UpResult;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\SettingsRepository;
use NetPlayerEpg\Database\SourceRepository;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Shared seed and repository tests. Abstract, so PHPUnit does not run it directly.
 */
abstract class SeedContractTest extends TestCase
{
    /** The frozen time the migrations are applied at. */
    protected const NOW = 1797811200;

    /** The seed time written by migration 0007 (2026-12-21 00:00:00 UTC). */
    private const SEED_TIME = 1797811200;

    /** Every migration number, ascending. */
    private const VERSIONS = [1, 2, 3, 4, 5, 6, 7, 8, 9];

    /** The settings migration 0007 seeds, with the value each one must decode to. */
    private const SEEDED_SETTINGS = [
        'retention.request_log_days' => 365,
        'retention.audit_days' => 365,
        'retention.snapshot_days' => 30,
        'retention.finished_job_days' => 30,
        'retention.unused_logo_days' => 90,
        'retention.partner_after_last_key_days' => 365,
        'served.ahead_days' => 14,
        'served.lookback_default_days' => 1,
        'merge.time_tolerance_seconds' => 300,
        'merge.min_title_similarity' => 60,
        'merge.auto_match_confidence' => 80,
        'collector.run_seconds' => 50,
        'collector.max_queued_per_source' => 5000,
        'collector.run_now_per_hour' => 30,
        'collector.share_window_seconds' => 600,
        'collector.max_removal_percent' => 50,
        'collector.max_attempts' => 8,
        'robots.refresh_seconds' => 86400,
        'gaps.min_gap_minutes' => 30,
        'gaps.max_jobs_per_scan' => 500,
    ];

    /** The collector settings migration 0009 seeds (a subset of SEEDED_SETTINGS). */
    private const COLLECTOR_SETTINGS = [
        'collector.run_seconds',
        'collector.max_queued_per_source',
        'collector.run_now_per_hour',
        'collector.share_window_seconds',
        'collector.max_removal_percent',
        'collector.max_attempts',
        'robots.refresh_seconds',
        'gaps.min_gap_minutes',
        'gaps.max_jobs_per_scan',
    ];

    /** The tables migration 0008 creates. */
    private const COLLECTOR_TABLES = ['source_state', 'host_state', 'http_cache', 'fetch_state'];

    /** @var DatabaseGateway The database under test. */
    protected DatabaseGateway $gateway;

    /** @var string A throw-away folder for the runner's lock file. */
    private string $folder = '';

    /** @var array<mixed> The decoded _sql/schema/schema.json. */
    private array $schema = [];

    /**
     * @param SchemaCatalog $catalog Name allowlist for the database driver.
     * @param Clock         $clock   Time source for the driver.
     * @return DatabaseGateway A connection to an empty database (skips or fails when the engine is not configured).
     */
    abstract protected function createGateway(SchemaCatalog $catalog, Clock $clock): DatabaseGateway;

    /**
     * Drop every table the tests can leave behind.
     *
     * @param DatabaseGateway $gateway Connection to drop them through.
     */
    abstract protected function dropEverything(DatabaseGateway $gateway): void;

    /** Open an empty database, drop anything left over, and make a throw-away lock folder. */
    protected function setUp(): void
    {
        $text = file_get_contents(dirname(__DIR__, 3) . '/_sql/schema/schema.json'); // the real schema
        self::assertIsString($text);
        $decoded = json_decode($text, true); // associative array
        self::assertIsArray($decoded);
        $this->schema = $decoded;
        $this->gateway = $this->createGateway(new SchemaCatalog($this->schema), new FixedClock(self::NOW));
        $this->dropEverything($this->gateway); // clean slate even after an aborted run
        $this->folder = sys_get_temp_dir() . '/npe-seed-' . bin2hex(random_bytes(6)); // unique throw-away folder
        mkdir($this->folder, 0700, true);
    }

    /** Drop the tables, close the connection and remove the throw-away folder. */
    protected function tearDown(): void
    {
        if (isset($this->gateway)) {
            $this->dropEverything($this->gateway);
            $this->gateway->close();
        }
        if ($this->folder !== '' && is_dir($this->folder)) {
            $lock = $this->folder . '/migrate.lock';
            if (is_file($lock)) {
                unlink($lock); // remove the lock file this test made
            }
            rmdir($this->folder); // remove the folder this test made
        }
    }

    /** Every migration 0001 to 0009 applies, the structure matches schema.json, and the checker is clean. */
    public function testAllMigrationsApplyAndVerify(): void
    {
        $result = $this->migrateAll();
        self::assertSame(self::VERSIONS, $result->applied, 'every migration applies in order');
        self::assertSame([], $result->problems, 'no structure problems on up');
        self::assertSame([], $this->runner()->verify(), 'structure matches schema.json (seeds are data only)');
        self::assertSame([], (new MigrationChecker())->check($this->migrationsDir()), 'the migration files pass the static checker');
    }

    /** Both seeded sources are readable, with their kind, rank and enabled flag. */
    public function testBothSourcesAreReadable(): void
    {
        $this->migrateAll();
        $repository = new SourceRepository($this->gateway);
        $manual = $repository->findByCode('manual');
        self::assertNotNull($manual, 'the manual source exists');
        self::assertSame('manual', $manual['kind']);
        self::assertSame(0, $manual['default_rank']);
        self::assertSame(1, $manual['is_enabled']);
        self::assertSame(self::SEED_TIME, $manual['created_at'], 'created_at is the migration constant');
        $legacy = $repository->findByCode('legacy');
        self::assertNotNull($legacy, 'the legacy source exists');
        self::assertSame('legacy', $legacy['kind']);
        self::assertSame(1000000, $legacy['default_rank']);
        self::assertSame(1, $legacy['is_enabled']);
        self::assertNull($repository->findByCode('no-such-source'), 'an unknown code finds nothing');
    }

    /** Manual is first and legacy is last, even when a made-up source ranks between them or manual ranks last. */
    public function testManualFirstAndLegacyLastWhateverTheRanks(): void
    {
        $this->migrateAll();
        // A made-up provider ranked before legacy and after manual.
        $this->gateway->insert('sources', $this->sourceRow('made-up-provider', 'provider', -5));
        $codes = array_column((new SourceRepository($this->gateway))->listEnabled(), 'code');
        self::assertSame(['manual', 'made-up-provider', 'legacy'], $codes, 'manual first, legacy last');
        // Push manual's rank past legacy's: manual must still come first.
        $this->gateway->update('sources', ['default_rank' => 2000000], ['code' => 'manual']);
        $codes = array_column((new SourceRepository($this->gateway))->listEnabled(), 'code');
        self::assertSame('manual', $codes[0], 'manual stays first even with a high rank');
        self::assertSame('legacy', $codes[count($codes) - 1], 'legacy stays last');
        // A disabled source is left out of the list.
        $this->gateway->update('sources', ['is_enabled' => 0], ['code' => 'made-up-provider']);
        $codes = array_column((new SourceRepository($this->gateway))->listEnabled(), 'code');
        self::assertSame(['manual', 'legacy'], $codes, 'a disabled source is not listed');
    }

    /** Every seeded setting is readable, with its seeded value, time and author. */
    public function testEverySeededSettingIsReadable(): void
    {
        $this->migrateAll();
        $settings = new SettingsRepository($this->gateway, new FixedClock(self::NOW));
        foreach (self::SEEDED_SETTINGS as $name => $expected) {
            self::assertSame($expected, $settings->getInt($name), 'seeded value of ' . $name);
        }
        $all = $settings->all();
        // assertEquals ignores key order: all() is sorted by name, the constant is not.
        self::assertEquals(self::SEEDED_SETTINGS, $all, 'all() returns exactly the seeded names and values');
        $row = $this->settingRow('served.ahead_days');
        self::assertSame(self::SEED_TIME, $row['updated_at'], 'seed time is the migration constant');
        self::assertSame('migration', $row['updated_by'], 'seed author is the migration');
    }

    /** A missing setting reads as null, and getInt refuses it. */
    public function testMissingSettingReadsAsNull(): void
    {
        $this->migrateAll();
        $settings = new SettingsRepository($this->gateway, new FixedClock(self::NOW));
        self::assertNull($settings->get('custom.not_there'));
        $this->expectException(UnexpectedValueException::class);
        $settings->getInt('custom.not_there');
    }

    /** Look-back above 7 days, or below 0, is refused and the stored value does not change. */
    public function testLookbackOutsideZeroToSevenRefused(): void
    {
        $this->migrateAll();
        $settings = new SettingsRepository($this->gateway, new FixedClock(self::NOW));
        $settings->set('served.lookback_default_days', 7, 'test'); // the top of the range is allowed
        self::assertSame(7, $settings->getInt('served.lookback_default_days'));
        foreach ([8, 30, -1] as $refused) {
            try {
                $settings->set('served.lookback_default_days', $refused, 'test');
                self::fail('look-back ' . $refused . ' was accepted');
            } catch (InvalidArgumentException) {
                // expected: the value is out of range
            }
        }
        self::assertSame(7, $settings->getInt('served.lookback_default_days'), 'refused values did not replace the stored one');
    }

    /** Look-ahead above 14 days, or below 1, is refused; a value from 1 to 14 is accepted. */
    public function testAheadOutsideOneToFourteenRefused(): void
    {
        $this->migrateAll();
        $settings = new SettingsRepository($this->gateway, new FixedClock(self::NOW));
        $settings->set('served.ahead_days', 1, 'test'); // bottom of the range
        $settings->set('served.ahead_days', 14, 'test'); // top of the range
        self::assertSame(14, $settings->getInt('served.ahead_days'));
        foreach ([15, 0] as $refused) {
            try {
                $settings->set('served.ahead_days', $refused, 'test');
                self::fail('look-ahead ' . $refused . ' was accepted');
            } catch (InvalidArgumentException) {
                // expected: the value is out of range
            }
        }
        self::assertSame(14, $settings->getInt('served.ahead_days'), 'refused values did not replace the stored one');
    }

    /** A value of the wrong type (text for a number, or a decimal) is refused for the served-window settings. */
    public function testServedWindowNeedsWholeNumbers(): void
    {
        $this->migrateAll();
        $settings = new SettingsRepository($this->gateway, new FixedClock(self::NOW));
        foreach (['3', 2.5] as $wrong) {
            try {
                $settings->set('served.ahead_days', $wrong, 'test');
                self::fail('a non-whole value was accepted');
            } catch (InvalidArgumentException) {
                // expected: not a whole number
            }
        }
        self::assertSame(14, $settings->getInt('served.ahead_days'));
    }

    /** Names that do not match the pattern are refused, and a 99-character name is the longest allowed. */
    public function testBadSettingNamesRefused(): void
    {
        $this->migrateAll();
        $settings = new SettingsRepository($this->gateway, new FixedClock(self::NOW));
        $badNames = ['', 'Served.ahead', '1served', 'served ahead', 'served-ahead', 'a' . str_repeat('b', 99)];
        foreach ($badNames as $bad) {
            try {
                $settings->set($bad, 1, 'test');
                self::fail('a bad name was accepted');
            } catch (InvalidArgumentException) {
                // expected: the name does not match
            }
        }
        // 99 characters: one letter then 98 more characters is the longest allowed name.
        $longest = 'a' . str_repeat('b', 98);
        $settings->set($longest, 'ok', 'test');
        self::assertSame('ok', $settings->get($longest), 'a 99-character name is accepted');
    }

    /** An unknown but well-formed name can be stored, read back and listed. */
    public function testUnknownSettingIsStored(): void
    {
        $this->migrateAll();
        $settings = new SettingsRepository($this->gateway, new FixedClock(self::NOW));
        $settings->set('custom.greeting_text', 'hello', 'test');
        self::assertSame('hello', $settings->get('custom.greeting_text'));
        self::assertSame('hello', $settings->all()['custom.greeting_text']);
    }

    /** Setting a name twice replaces the value, and takes the time and author from the latest call. */
    public function testSetReplacesWithInjectedClock(): void
    {
        $this->migrateAll();
        $later = new SettingsRepository($this->gateway, new FixedClock(self::NOW + 60));
        $later->set('merge.min_title_similarity', 75, 'made-up-admin');
        self::assertSame(75, $later->getInt('merge.min_title_similarity'), 'the value was replaced, not duplicated');
        $row = $this->settingRow('merge.min_title_similarity');
        self::assertSame(self::NOW + 60, $row['updated_at'], 'updated_at comes from the injected clock');
        self::assertSame('made-up-admin', $row['updated_by']);
        $count = $this->gateway->fetchValue('SELECT COUNT(*) FROM `settings` WHERE `name` = ?', ['merge.min_title_similarity']);
        self::assertSame(1, (int) $count, 'one row per name');
    }

    /** An empty or over-long changed-by text is refused. */
    public function testChangedByLengthChecked(): void
    {
        $this->migrateAll();
        $settings = new SettingsRepository($this->gateway, new FixedClock(self::NOW));
        foreach (['', str_repeat('x', 101)] as $bad) {
            try {
                $settings->set('custom.note_text', 'x', $bad);
                self::fail('a bad changed-by text was accepted');
            } catch (InvalidArgumentException) {
                // expected
            }
        }
        $settings->set('custom.note_text', 'x', str_repeat('x', 100)); // exactly 100 is allowed
        self::assertSame('x', $settings->get('custom.note_text'));
    }

    /** Down removes exactly the seeded rows (and keeps other settings), then up seeds them again without duplicates. */
    public function testDownThenUpIsIdempotent(): void
    {
        $this->migrateAll();
        $settings = new SettingsRepository($this->gateway, new FixedClock(self::NOW));
        $settings->set('custom.keep_me', 'kept', 'test'); // not a seeded name: must survive the down
        $undone = $this->runner()->down(6); // revert everything after 0006: 0007, 0008 and 0009
        self::assertSame([9, 8, 7], $undone, '0007 and the later migrations are undone');
        self::assertNull((new SourceRepository($this->gateway))->findByCode('manual'), 'the manual source is gone');
        self::assertNull((new SourceRepository($this->gateway))->findByCode('legacy'), 'the legacy source is gone');
        self::assertNull($settings->get('served.ahead_days'), 'seeded settings are gone');
        self::assertSame('kept', $settings->get('custom.keep_me'), 'other settings are untouched');
        $again = $this->runner()->up();
        self::assertSame([7, 8, 9], $again->applied, 'up re-applies 0007 to 0009');
        // assertEquals ignores key order (all() is sorted by name).
        self::assertEquals(self::SEEDED_SETTINGS, $this->seededOnly($settings->all()), 'every seeded setting is back, once');
        self::assertSame(2, count((new SourceRepository($this->gateway))->listEnabled()), 'both sources are back, once each');
        self::assertSame([], $this->runner()->verify(), 'structure still matches after the round trip');
    }

    /** Migration 0008 creates the four collector state tables empty, and its context column exists after 0009. */
    public function testCollectorStateTablesStartEmpty(): void
    {
        $this->migrateAll();
        foreach (self::COLLECTOR_TABLES as $table) { // each new table
            $count = $this->gateway->fetchValue('SELECT COUNT(*) FROM `' . $table . '`'); // rows in it
            self::assertSame(0, (int) $count, $table . ' starts with no rows');
        }
        $snapshotId = $this->gateway->insert('snapshots', $this->snapshotRow()); // a made-up snapshot row without context
        $context = $this->gateway->fetchValue('SELECT `context_json` FROM `snapshots` WHERE `id` = ?', [$snapshotId]); // the new column
        self::assertNull($context, 'context_json is nullable and left empty when not given');
    }

    /** Down to 8 removes only the collector settings from 0009; 0007 seeds, 0008 tables and other settings stay. */
    public function testDownToEightRemovesOnlyCollectorSeeds(): void
    {
        $this->migrateAll();
        $settings = new SettingsRepository($this->gateway, new FixedClock(self::NOW));
        $settings->set('custom.keep_me', 'kept', 'test'); // not a seeded name: must survive
        $undone = $this->runner()->down(8); // revert migration 0009 only
        self::assertSame([9], $undone, 'only 0009 is undone');
        foreach (self::COLLECTOR_SETTINGS as $name) { // each collector seed
            self::assertNull($settings->get($name), $name . ' is gone after down(8)');
        }
        self::assertSame(365, $settings->getInt('retention.audit_days'), 'the 0007 seeds are untouched');
        self::assertSame(14, $settings->getInt('served.ahead_days'), 'the 0007 seeds are untouched');
        self::assertSame('kept', $settings->get('custom.keep_me'), 'other settings are untouched');
        foreach (self::COLLECTOR_TABLES as $table) { // each 0008 table
            $count = $this->gateway->fetchValue('SELECT COUNT(*) FROM `' . $table . '`'); // still there
            self::assertSame(0, (int) $count, $table . ' still exists after down(8)');
        }
        self::assertSame([], $this->runner()->verify(), 'structure still matches schema.json after down(8)');
        $again = $this->runner()->up(); // seed again
        self::assertSame([9], $again->applied, 'up re-applies 0009 only');
        self::assertEquals(self::SEEDED_SETTINGS, $this->seededOnly($settings->all()), 'every seeded setting is back, once');
    }

    /**
     * Reads the stored time and author of one setting, failing the test when the row is missing.
     *
     * @param string $name Setting name.
     * @return array<string, int|float|string|null> The `updated_at` and `updated_by` columns.
     */
    private function settingRow(string $name): array
    {
        $row = $this->gateway->fetchOne('SELECT `updated_at`, `updated_by` FROM `settings` WHERE `name` = ?', [$name]);
        if ($row === null) {
            self::fail('The setting ' . $name . ' is missing.'); // never returns
        }
        return $row;
    }

    /** The migration runner, set to the throw-away lock folder and the real migrations. */
    private function runner(): MigrationRunner
    {
        return new MigrationRunner($this->gateway, new FixedClock(self::NOW), $this->migrationsDir(), $this->folder . '/migrate.lock', $this->schema);
    }

    /**
     * Applies every real migration.
     *
     * @return UpResult The result of up().
     */
    private function migrateAll(): UpResult
    {
        return $this->runner()->up();
    }

    /** @return string The real migrations folder. */
    private function migrationsDir(): string
    {
        return dirname(__DIR__, 3) . '/_sql/migrations';
    }

    /**
     * @param string $code     Made-up source code.
     * @param string $kind     Source kind (must be one the schema allows).
     * @param int    $rank     Default rank.
     * @return array<string, int|float|string|null> One row for the sources table.
     */
    private function sourceRow(string $code, string $kind, int $rank): array
    {
        return [
            'code' => $code,
            'name' => 'Made-up source',
            'kind' => $kind,
            'default_rank' => $rank,
            'is_enabled' => 1,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ];
    }

    /**
     * A made-up snapshot row for the snapshots table (needs a source row first, which migration 0007 seeds).
     *
     * @return array<string, int|float|string|null> One row for the snapshots table, without context_json.
     */
    private function snapshotRow(): array
    {
        $sourceId = $this->gateway->fetchValue('SELECT `id` FROM `sources` WHERE `code` = ?', ['manual']); // the seeded manual source
        return [
            'source_id' => (int) $sourceId, // its id
            'fetched_at' => self::NOW,
            'request_url' => 'https://made-up.example/guide', // a made-up address
            'http_status' => 200,
            'content_type' => 'text/plain',
            'sha256' => str_repeat('a', 64), // a made-up hash
            'bytes_raw' => 10,
            'bytes_gz' => 10,
            'storage_path' => 'made-up/2026/12/' . str_repeat('a', 64) . '.gz', // a made-up path
            'expires_at' => self::NOW + 86400,
        ];
    }

    /**
     * @param array<string, mixed> $all Every setting.
     * @return array<string, mixed> Only the names migration 0007 seeds.
     */
    private function seededOnly(array $all): array
    {
        $only = []; // the seeded names found
        foreach (array_keys(self::SEEDED_SETTINGS) as $name) {
            if (array_key_exists($name, $all)) {
                $only[$name] = $all[$name]; // keep this one
            }
        }
        return $only;
    }
}
