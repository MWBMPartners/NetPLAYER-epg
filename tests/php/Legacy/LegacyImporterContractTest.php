<?php
/**
 * Proves the legacy importer on every engine (docs/DATABASE-DESIGN.md section 4, step 11; D-009, D-021, B5). Runs
 * migrations 0001 onward from `_sql/migrations/`.
 *
 * A subclass supplies an empty database for one engine. Every row below is invented: made-up names, addresses that
 * end in `.invalid` and a one-pixel picture. No real export data is used (B5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Legacy;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Migration\MigrationRunner;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\SettingsRepository;
use NetPlayerEpg\Database\SourceRepository;
use NetPlayerEpg\Epg\AiringRepository;
use NetPlayerEpg\Epg\ChannelPriorityRepository;
use NetPlayerEpg\Epg\ChannelRepository;
use NetPlayerEpg\Epg\ChannelSourceMapRepository;
use NetPlayerEpg\Epg\FieldCatalog;
use NetPlayerEpg\Epg\MergeEngine;
use NetPlayerEpg\Epg\ResolvedAiringRepository;
use NetPlayerEpg\Epg\SourceOrder;
use NetPlayerEpg\Legacy\LegacyImportException;
use NetPlayerEpg\Legacy\LegacyImporter;
use NetPlayerEpg\Legacy\LegacyLogoStore;
use NetPlayerEpg\Legacy\LegacyReader;
use NetPlayerEpg\Legacy\LegacyReport;
use NetPlayerEpg\Legacy\LegacyTables;
use NetPlayerEpg\Legacy\LegacyTimes;
use NetPlayerEpg\Collector\NormalisedAiring;
use NetPlayerEpg\Collector\ParsedDay;
use NetPlayerEpg\Tests\Database\FixedClock;
use NetPlayerEpg\Tests\Legacy\Support\AdvancingClock;
use NetPlayerEpg\Tests\Legacy\Support\ArrayLegacyReader;
use PHPUnit\Framework\TestCase;

/**
 * Shared importer tests. Abstract, so PHPUnit does not run it directly.
 */
abstract class LegacyImporterContractTest extends TestCase
{
    /** The time the database is set up at. */
    protected const NOW = 1797811200;

    /** A one-pixel PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /** Tables whose full contents are compared before and after a second run, and the column to sort each by. */
    private const SNAPSHOT_TABLES = [
        'organisations' => 'id',
        'channels' => 'id',
        'channel_source_map' => 'id',
        'channel_numbers' => 'id',
        'logos' => 'id',
        'channel_logos' => 'id',
        'airings' => 'id',
        'airing_sources' => 'id',
        'airing_values' => 'id',
        'resolved_airings' => 'airing_id',
    ];

    /** @var DatabaseGateway The database under test. */
    protected DatabaseGateway $gateway;

    /** @var string A throw-away folder for the runner's lock file and the logo storage. */
    private string $folder = '';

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

    /** Open an empty database and apply every migration. */
    protected function setUp(): void
    {
        $text = file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'schema.json');
        self::assertIsString($text);
        $schema = json_decode($text, true);
        self::assertIsArray($schema);
        $this->gateway = $this->createGateway(new SchemaCatalog($schema), new FixedClock(self::NOW));
        $this->dropEverything($this->gateway);
        $this->folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'npe-legacy-imp-' . bin2hex(random_bytes(6));
        mkdir($this->folder, 0700, true);
        $runner = new MigrationRunner(
            $this->gateway,
            new FixedClock(self::NOW),
            dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'migrations',
            $this->folder . DIRECTORY_SEPARATOR . 'migrate.lock',
            $schema,
        );
        $runner->up();
    }

    /** Drop the tables, close the connection and remove the throw-away folder. */
    protected function tearDown(): void
    {
        if (isset($this->gateway)) {
            $this->dropEverything($this->gateway);
            $this->gateway->close();
        }
        if ($this->folder !== '' && is_dir($this->folder)) {
            $this->removeTree($this->folder);
        }
    }

    // ---- tests --------------------------------------------------------------------------------------------------

    /** A dry run reports what a real run does, writes no rows and no files. */
    public function testDryRunWritesNothingAndMatchesTheRealRun(): void
    {
        $before = $this->snapshot();
        $dry = $this->importer(true)->run($this->reader(), true);
        self::assertTrue($dry->dryRun);
        self::assertSame($before, $this->snapshot(), 'a dry run must leave every table as it was');
        self::assertFalse(is_dir($this->folder . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logos'), 'a dry run writes no files');
        $real = $this->importer(true)->run($this->reader(), false);
        self::assertSame($dry->counts(), $real->counts());
    }

    /** The made-up export becomes organisations, channels, numbers, logos and legacy-source guide rows. */
    public function testImportsEverythingUnderTheLegacySource(): void
    {
        $report = $this->importer(true)->run($this->reader(), false);
        $legacyId = (int) $this->gateway->fetchValue('SELECT `id` FROM `sources` WHERE `code` = ?', ['legacy']);
        // Organisations: three broadcasters and two networks; the network named like a broadcaster gets another code.
        self::assertSame(5, $report->count('organisations.created'));
        self::assertSame(1, $report->count('skip.organisations.unusable-id'));
        self::assertSame(1, $report->count('organisations.parent-linked'));
        $orbit = $this->gateway->fetchOne('SELECT `id`, `kind`, `country`, `website_url`, `origin_source_id` FROM `organisations` WHERE `code` = ?', ['orbit']);
        self::assertNotNull($orbit);
        self::assertSame('broadcaster', $orbit['kind']);
        self::assertSame('GB', $orbit['country']);
        $films = $this->gateway->fetchOne('SELECT `country` FROM `organisations` WHERE `code` = ?', ['orbit-films']);
        self::assertNotNull($films);
        self::assertNull($films['country'], 'a country that is not two letters is left out');
        $zetaRow = $this->gateway->fetchOne('SELECT `website_url` FROM `organisations` WHERE `code` = ?', ['zeta-media']);
        self::assertNotNull($zetaRow);
        self::assertNull($zetaRow['website_url'], 'only http and https addresses are kept');
        self::assertSame('https://orbit.example', $orbit['website_url']);
        self::assertSame($legacyId, (int) $orbit['origin_source_id']);
        $orbitNetwork = $this->gateway->fetchOne('SELECT `kind` FROM `organisations` WHERE `code` = ?', ['orbit-network']);
        self::assertNotNull($orbitNetwork);
        self::assertSame('network', $orbitNetwork['kind']);
        $zeta = $this->gateway->fetchOne('SELECT `id` FROM `organisations` WHERE `code` = ?', ['zeta-media']);
        self::assertNotNull($zeta);
        $child = $this->gateway->fetchOne('SELECT `parent_id` FROM `organisations` WHERE `code` = ?', ['zeta-radio']);
        self::assertNotNull($child);
        self::assertNull($child['parent_id'], 'a network is not parented to a broadcaster');
        $orbitParent = $this->gateway->fetchOne('SELECT `parent_id` FROM `organisations` WHERE `code` = ?', ['orbit-films']);
        self::assertNotNull($orbitParent);
        self::assertSame((int) $zeta['id'], (int) $orbitParent['parent_id']);
        // Channels and their legacy mapping (ref = the old station number).
        self::assertSame(3, $report->count('channels.created'));
        $one = $this->gateway->fetchOne('SELECT * FROM `channels` WHERE `code` = ?', ['zeta1']);
        self::assertNotNull($one);
        self::assertSame('Zeta One', $one['name']);
        self::assertSame('tv', $one['kind']);
        self::assertSame('active', $one['status']);
        self::assertSame($legacyId, (int) $one['origin_source_id']);
        self::assertSame('Europe/London', $one['time_zone']);
        self::assertSame((int) $zeta['id'], (int) $one['broadcaster_id']);
        $map = $this->gateway->fetchOne('SELECT `source_channel_ref`, `is_enabled` FROM `channel_source_map` WHERE `channel_id` = ? AND `source_id` = ?', [(int) $one['id'], $legacyId]);
        self::assertNotNull($map);
        self::assertSame('1', (string) $map['source_channel_ref']);
        self::assertSame(1, (int) $map['is_enabled']);
        $radio = $this->gateway->fetchOne('SELECT `kind`, `time_zone` FROM `channels` WHERE `code` = ?', ['orbitfm']);
        self::assertNotNull($radio);
        self::assertSame('radio', $radio['kind']);
        self::assertSame('Europe/London', $radio['time_zone'], 'an unknown zone name falls back to UK time');
        // The station that reuses an alias gets a code of its own and the first station keeps the alias.
        $five = $this->gateway->fetchOne('SELECT `id` FROM `channels` WHERE `code` = ?', ['zeta1-5']);
        self::assertNotNull($five);
        self::assertSame(1, $report->count('aliases.ambiguous'));
        // Channel numbers: GB and IE for number 101 with its category; one 'all' number; times read as UK time.
        self::assertSame(3, $report->count('lcns.created'));
        $numbers = $this->gateway->fetchAll('SELECT `region`, `number`, `category`, `valid_from`, `valid_to`, `platform` FROM `channel_numbers` WHERE `channel_id` = ? ORDER BY `region`', [(int) $one['id']]);
        self::assertCount(2, $numbers);
        self::assertSame('GB', $numbers[0]['region']);
        self::assertSame('IE', $numbers[1]['region']);
        self::assertSame(101, (int) $numbers[0]['number']);
        self::assertSame('Entertainment', $numbers[0]['category']);
        self::assertSame('netplayer', $numbers[0]['platform']);
        self::assertSame(gmmktime(11, 0, 0, 7, 1, 2026), (int) $numbers[0]['valid_from']);
        self::assertSame(gmmktime(12, 0, 0, 12, 1, 2026), (int) $numbers[0]['valid_to']);
        $news = $this->gateway->fetchOne('SELECT `region`, `category` FROM `channel_numbers` WHERE `number` = ?', [200]);
        self::assertNotNull($news);
        self::assertSame('all', $news['region']);
        self::assertSame('News', $news['category']);
        // Logos: stored quarantined, one file named by its hash, and the same picture is shared.
        $logos = $this->gateway->fetchAll('SELECT `sha256`, `format`, `is_sanitised`, `storage_path`, `bytes`, `width`, `height` FROM `logos` ORDER BY `id`');
        self::assertCount(2, $logos);
        self::assertSame('png', $logos[0]['format']);
        self::assertSame(0, (int) $logos[0]['is_sanitised']);
        self::assertSame(1, (int) $logos[0]['width']);
        self::assertSame('logos/' . $logos[0]['sha256'] . '.png', $logos[0]['storage_path']);
        self::assertFileExists($this->folder . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logos' . DIRECTORY_SEPARATOR . $logos[0]['sha256'] . '.png');
        self::assertSame('svg', $logos[1]['format']);
        self::assertSame(2, $report->count('logos.created'));
        $tags = $this->gateway->fetchAll('SELECT `tags` FROM `channel_logos` WHERE `channel_id` = ? ORDER BY `tags`', [(int) $one['id']]);
        self::assertSame([['tags' => 'icon'], ['tags' => 'logo']], $tags, 'the graphics row repeats the station logo, so it is linked once');
        self::assertSame(1, $report->count('channel-logos.existing'));
        // Guide: legacy source, UTC times, presenter credit, categories as a list.
        self::assertSame(4, $report->count('guide.created'));
        self::assertSame(10, $report->count('guide.read'));
        $airings = $this->gateway->fetchAll('SELECT `a`.`id`, `a`.`start_at`, `a`.`end_at`, `s`.`source_id`, `s`.`source_item_ref` FROM `airings` `a` INNER JOIN `airing_sources` `s` ON `s`.`airing_id` = `a`.`id` WHERE `a`.`channel_id` = ? ORDER BY `a`.`start_at`, `a`.`end_at`', [(int) $one['id']]);
        self::assertCount(3, $airings);
        foreach ($airings as $airing) {
            self::assertSame($legacyId, (int) $airing['source_id']);
        }
        self::assertSame(gmmktime(10, 0, 0, 12, 1, 2026), (int) $airings[0]['start_at']);
        self::assertSame('1:' . $airings[0]['start_at'] . ':' . $airings[0]['end_at'], $airings[0]['source_item_ref']);
        $values = $this->gateway->fetchAll('SELECT `field`, `value_text` FROM `airing_values` WHERE `airing_id` = ? ORDER BY `field`', [(int) $airings[0]['id']]);
        $byField = [];
        foreach ($values as $value) {
            $byField[(string) $value['field']] = $value['value_text'];
        }
        self::assertSame('Morning Show', $byField['title']);
        self::assertSame('[{"role":"presenter","name":"Presenter Example"}]', $byField['credits']);
        self::assertSame('["Talk","News"]', $byField['categories']);
        self::assertSame('["alpha","beta"]', $byField['keywords']);
        self::assertSame('[{"kind":"image","url":"https://img.example/show.png"}]', $byField['images']);
        self::assertArrayNotHasKey('showSponsor', $byField);
        self::assertSame(1, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `resolved_airings` WHERE `airing_id` = ?', [(int) $airings[0]['id']]));
    }

    /** A second run adds, changes and deletes nothing, even with a clock that moves on. */
    public function testSecondRunChangesNothing(): void
    {
        $first = $this->importer(true)->run($this->reader(), false);
        self::assertGreaterThan(0, $first->count('guide.created'));
        $after = $this->snapshot();
        $second = $this->importer(true)->run($this->reader(), false);
        self::assertSame($after, $this->snapshot());
        self::assertSame(0, $second->count('organisations.created'));
        self::assertSame(0, $second->count('channels.created'));
        self::assertSame(0, $second->count('lcns.created'));
        self::assertSame(0, $second->count('logos.created'));
        self::assertSame(0, $second->count('guide.created'));
        self::assertSame(5, $second->count('organisations.existing'));
        self::assertSame(3, $second->count('channels.existing'));
        self::assertSame(3, $second->count('lcns.existing'));
        self::assertSame(4, $second->count('guide.existing'));
    }

    /** Contact emails, ad ids, social links, geo points, stream and other-station addresses are never stored. */
    public function testPersonalAndBannedColumnsAreNeverStored(): void
    {
        $this->importer(true)->run($this->reader(), false);
        $markers = [
            'contact@zeta.invalid', 'webmaster@zeta.invalid', 'admin@zeta.invalid', 'AD-CLIENT-777', 'twitter.example/zeta',
            '51.5072', '-0.1276', 'stream.example/live', 'Sponsor Example', 'now-playing.example', 'Orbit Contact Person',
        ];
        $tables = array_keys(self::SNAPSHOT_TABLES);
        $tables[] = 'settings';
        $tables[] = 'sources';
        $dump = ''; // every stored value of every table, joined
        foreach ($tables as $table) {
            foreach ($this->gateway->fetchAll('SELECT * FROM `' . $table . '`') as $row) {
                $dump .= json_encode($row) . "\n";
            }
        }
        foreach ($markers as $marker) {
            self::assertStringNotContainsString($marker, $dump, 'a banned value reached the database');
        }
    }

    /** Rows that cannot be used are left out and counted by reason, with no values in the report. */
    public function testSkipsAreCountedByReason(): void
    {
        $report = $this->importer(true)->run($this->reader(), false);
        self::assertSame(2, $report->count('stations.skipped'));
        self::assertSame(1, $report->count('skip.stations.no-name'));
        self::assertSame(1, $report->count('skip.stations.unknown-type'));
        self::assertSame(3, $report->count('lcns.skipped'));
        self::assertSame(1, $report->count('skip.lcns.no-channel'));
        self::assertSame(1, $report->count('skip.lcns.inactive'));
        self::assertSame(1, $report->count('skip.lcns.restricted-not-representable'));
        self::assertSame(1, $report->count('skip.graphics.no-picture-data'));
        self::assertSame(1, $report->count('skip.graphics.no-station'));
        self::assertSame(1, $report->count('skip.logos.logo-unsupported-type'));
        self::assertSame(5, $report->count('guide.skipped'));
        self::assertSame(1, $report->count('skip.guide.no-station'));
        self::assertSame(1, $report->count('skip.guide.bad-time'));
        self::assertSame(1, $report->count('skip.guide.end-not-after-start'));
        self::assertSame(1, $report->count('skip.guide.no-title'));
        self::assertSame(1, $report->count('skip.guide.longer-than-24-hours'));
        self::assertSame(['tblUsers', 'tblStoreOrders'], $report->skippedTables());
        $text = implode("\n", $report->lines());
        self::assertStringContainsString('tblUsers, tblStoreOrders', $text);
        foreach (['Zeta One', 'Orbit FM', 'Presenter Example', 'zeta.invalid'] as $value) {
            self::assertStringNotContainsString($value, $text, 'the report must not hold row data');
        }
    }

    /** A guide row the old table repeats is counted once. */
    public function testGuideDuplicatesAreCounted(): void
    {
        $report = $this->importer(true)->run($this->reader(), false);
        self::assertSame(1, $report->count('guide.duplicate'));
    }

    /** A channel somebody else already owns is never reused or changed. */
    public function testAnotherSourcesChannelIsLeftAlone(): void
    {
        $manualId = (int) $this->gateway->fetchValue('SELECT `id` FROM `sources` WHERE `code` = ?', ['manual']);
        $clock = new FixedClock(self::NOW);
        $channels = new ChannelRepository($this->gateway, $clock);
        $existing = $channels->create('zeta1', 'Manual Zeta', 'tv', 'Europe/London', $manualId);
        $this->importer(true)->run($this->reader(), false);
        $kept = $channels->findById($existing);
        self::assertNotNull($kept);
        self::assertSame('Manual Zeta', $kept['name']);
        self::assertSame($manualId, (int) $kept['origin_source_id']);
        $legacy = $channels->findByCode('zeta1-1');
        self::assertNotNull($legacy, 'the legacy channel takes a code of its own');
        self::assertSame('Zeta One', $legacy['name']);
        self::assertSame(1, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `channels` WHERE `code` = ?', ['zeta1']));
    }

    /** A source that outranks legacy wins a field; legacy only fills what the other leaves empty. */
    public function testLegacyLosesToAHigherSource(): void
    {
        $this->importer(true)->run($this->reader(), false);
        $channelId = (int) $this->gateway->fetchValue('SELECT `id` FROM `channels` WHERE `code` = ?', ['zeta1']);
        $start = LegacyTimes::utc('2026-12-01 10:00:00');
        self::assertNotNull($start);
        $end = $start + 3600;
        $this->gateway->insert('sources', [
            'code' => 'testprov', 'name' => 'Test provider', 'kind' => 'provider', 'default_rank' => 10, 'is_enabled' => 1,
            'paused_until' => null, 'credit_text' => null, 'register_path' => null, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
        $providerId = (int) $this->gateway->fetchValue('SELECT `id` FROM `sources` WHERE `code` = ?', ['testprov']);
        $this->engine(new FixedClock(self::NOW))->ingestDay(
            $providerId,
            $channelId,
            new ParsedDay($start, $start + 1, [new NormalisedAiring($start, $end, 'p-1', ['title' => 'Morning Show Live'])]),
            null,
            self::NOW,
        );
        $airingIds = $this->gateway->fetchAll('SELECT DISTINCT `airing_id` FROM `airing_sources` WHERE `source_id` = ? ORDER BY `airing_id`', [$providerId]);
        self::assertCount(1, $airingIds);
        $resolved = $this->gateway->fetchOne('SELECT `title`, `data_json` FROM `resolved_airings` WHERE `airing_id` = ?', [(int) $airingIds[0]['airing_id']]);
        self::assertNotNull($resolved);
        self::assertSame('Morning Show Live', $resolved['title'], 'the provider outranks legacy');
        self::assertStringContainsString('Morning Show description', (string) $resolved['data_json'], 'legacy still fills the description');
    }

    /** A later export with a different programme at the same start never withdraws what an earlier export brought in. */
    public function testALaterExportNeverWithdrawsAnEarlierListing(): void
    {
        $row = [
            'stationID' => 'zeta1', 'showTitle' => 'Programme X', 'showDateStart' => '2026-12-01 20:00:00', 'showDateEnd' => '2026-12-01 21:00:00',
            'showLastUpdate' => '2026-11-30 09:00:00',
        ];
        $this->importer(false)->run($this->reader([$row]), false);
        $other = array_merge($row, ['showTitle' => 'Programme Y', 'showDateEnd' => '2026-12-01 20:30:00']);
        $this->importer(false)->run($this->reader([$other]), false);
        $start = LegacyTimes::utc('2026-12-01 20:00:00');
        self::assertNotNull($start);
        $rows = $this->gateway->fetchAll('SELECT `is_withdrawn` FROM `airing_sources` WHERE `start_at` = ?', [$start]);
        self::assertCount(2, $rows, 'both programmes are kept');
        foreach ($rows as $found) {
            self::assertSame(0, (int) $found['is_withdrawn'], 'nothing is withdrawn');
        }
        self::assertSame(0, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `airings` WHERE `start_at` = ? AND `status` <> ?', [$start, 'active']));
    }

    /** Without the legacy source the import stops with a plain message. */
    public function testStopsWhenTheLegacySourceIsMissing(): void
    {
        $this->gateway->delete('sources', ['code' => 'legacy']);
        $this->expectException(LegacyImportException::class);
        $this->importer(true)->run($this->reader(), false);
    }

    /** With no logo store, logos are left out and the report says so. */
    public function testWithoutALogoStoreLogosAreLeftOut(): void
    {
        $report = $this->importer(false)->run($this->reader(), false);
        self::assertSame(0, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `logos`'));
        self::assertGreaterThan(0, $report->count('logos.not-imported'));
        self::assertContains('Logos were not imported because no storage folder was given.', $report->notes());
    }

    /** The reader is only asked for allowed tables. */
    public function testOnlyAllowedTablesAreRequested(): void
    {
        $reader = new class () implements LegacyReader {
            /** @var list<string> Tables requested so far. */
            public array $log = [];

            /**
             * @param string $table The table.
             * @return list<array<string, string|null>> Nothing.
             */
            public function rows(string $table): iterable
            {
                $this->log[] = $table;
                return [];
            }

            /** @return list<string> Nothing. */
            public function skippedTables(): array
            {
                return [];
            }
        };
        $this->importer(true)->run($reader, true);
        $asked = $reader->log;
        sort($asked);
        $expected = LegacyTables::ALLOWED;
        sort($expected);
        self::assertSame($expected, $asked);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /**
     * @param bool $withLogos True to give the importer a logo store under the test folder.
     * @return LegacyImporter A fully wired importer on the test database.
     */
    private function importer(bool $withLogos): LegacyImporter
    {
        $clock = new AdvancingClock(self::NOW + 1000);
        $fields = new FieldCatalog();
        $sources = new SourceRepository($this->gateway);
        $airings = new AiringRepository($this->gateway, $clock, $fields);
        $store = null;
        if ($withLogos) {
            $store = new LegacyLogoStore($this->gateway, $clock, $this->folder . DIRECTORY_SEPARATOR . 'storage');
        }
        return new LegacyImporter(
            $this->gateway,
            $clock,
            $sources,
            new ChannelRepository($this->gateway, $clock),
            new ChannelSourceMapRepository($this->gateway, $clock),
            $airings,
            $this->engine($clock),
            $fields,
            $store,
        );
    }

    /**
     * @param Clock $clock The clock for the engine's own writes.
     * @return MergeEngine The merge engine on the test database.
     */
    private function engine(Clock $clock): MergeEngine
    {
        $fields = new FieldCatalog();
        $sources = new SourceRepository($this->gateway);
        $order = new SourceOrder($sources, new ChannelPriorityRepository($this->gateway, $clock, $fields), new ChannelSourceMapRepository($this->gateway, $clock), $fields);
        return new MergeEngine(
            $this->gateway,
            $clock,
            new AiringRepository($this->gateway, $clock, $fields),
            new ResolvedAiringRepository($this->gateway, $clock),
            $order,
            $sources,
            new SettingsRepository($this->gateway, $clock),
            $fields,
        );
    }

    /**
     * @return array<string, list<array<string, int|float|string|null>>> Every row of the tables the importer touches.
     */
    private function snapshot(): array
    {
        $all = [];
        foreach (self::SNAPSHOT_TABLES as $table => $order) {
            $all[$table] = $this->gateway->fetchAll('SELECT * FROM `' . $table . '` ORDER BY `' . $order . '`');
        }
        return $all;
    }

    /**
     * @param list<array<string, string|null>>|null $guide Guide rows to use instead of the standard made-up ones.
     * @return LegacyReader A made-up export that exercises every table, and several kinds of bad row.
     */
    private function reader(?array $guide = null): LegacyReader
    {
        if ($guide === null) {
            $guide = $this->guideRows();
        }
        $svg = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="4" height="4"></svg>');
        $png = 'data:image/png;base64,' . self::PNG;
        $tables = [
            LegacyTables::BROADCASTERS => [
                [
                    'broadcasterUID' => '1', 'broadcasterID' => 'Zeta-Media', 'broadcasterParentID' => null, 'broadcasterName' => 'Zeta Media Ltd',
                    'broadcasterContactEmail' => 'contact@zeta.invalid', 'broadcasterWebmasterEmail' => 'webmaster@zeta.invalid',
                    'broadcasterAdminEmail' => 'admin@zeta.invalid', 'broadcasterAdClient' => 'AD-CLIENT-777',
                    'broadcasterTwitter' => 'twitter.example/zeta', 'broadcasterGeoLat' => '51.5072', 'broadcasterGeoLon' => '-0.1276',
                    'broadcasterWebsiteURL' => 'javascript:alert(1)', 'territoryID' => 'GB',
                ],
                [
                    'broadcasterUID' => '2', 'broadcasterID' => 'orbit', 'broadcasterParentID' => null, 'broadcasterName' => 'Orbit Group',
                    'broadcasterWebsiteURL' => 'https://orbit.example', 'territoryID' => 'gb',
                ],
                [
                    'broadcasterUID' => '3', 'broadcasterID' => 'Orbit-Films', 'broadcasterParentID' => 'zeta-media', 'broadcasterName' => 'Orbit Films',
                    'territoryID' => 'XYZ',
                ],
                ['broadcasterUID' => '4', 'broadcasterID' => '!!!', 'broadcasterParentID' => null, 'broadcasterName' => 'Unusable Id'],
            ],
            LegacyTables::NETWORKS => [
                ['networkUID' => '1', 'networkID' => 'orbit', 'broadcasterID' => 'orbit', 'networkName' => 'Orbit Network', 'networkContactEmail' => 'contact@zeta.invalid'],
                ['networkUID' => '2', 'networkID' => 'zeta-radio', 'broadcasterID' => 'zeta-media', 'networkName' => 'Zeta Radio Network', 'networkNowPlaying' => 'now-playing.example'],
            ],
            LegacyTables::STATIONS => [
                [
                    'stationUID' => '1', 'stationID' => "zeta1\nz1", 'networkID' => 'zeta-radio', 'broadcasterID' => 'zeta-media',
                    'stationName' => 'Zeta One', 'stationCallsign' => 'ZT1', 'stationType' => 'Television', 'stationSynopsis' => 'A made-up channel.',
                    'stationLogoBase64' => $png, 'stationSVGLogoBase64' => null, 'stationIconBase64' => $svg,
                    'stationContactEmail' => 'contact@zeta.invalid', 'stationWebmasterEmail' => 'webmaster@zeta.invalid',
                    'stationAdminEmail' => 'admin@zeta.invalid', 'stationAdClient' => 'AD-CLIENT-777', 'stationTwitter' => 'twitter.example/zeta',
                    'stationGeoLat' => '51.5072', 'stationGeoLon' => '-0.1276', 'stationStreamURLs' => 'https://stream.example/live',
                    'stationMetaNowPlayingJSON' => 'https://now-playing.example/x.json', 'timezoneName' => 'Europe/London', 'territoryID' => 'GB', 'stationLang' => 'en',
                ],
                [
                    'stationUID' => '2', 'stationID' => 'orbitfm', 'networkID' => null, 'broadcasterID' => 'orbit', 'stationName' => 'Orbit FM',
                    'stationType' => 'Radio', 'timezoneName' => 'Nowhere/Land', 'territoryID' => 'GB', 'stationLang' => 'en',
                ],
                ['stationUID' => '3', 'stationID' => 'noname', 'stationName' => '', 'stationType' => 'Radio'],
                ['stationUID' => '4', 'stationID' => 'podcast', 'stationName' => 'Not A Channel', 'stationType' => 'Podcast'],
                ['stationUID' => '5', 'stationID' => 'zeta1', 'stationName' => 'Zeta Five', 'stationType' => 'Television', 'timezoneName' => 'Europe/London'],
            ],
            LegacyTables::LCN_CATEGORIES => [
                ['lcncatUID' => '1', 'lcnrangeStart' => '100', 'lcnrangeEnd' => '199', 'lcncatTitle' => 'Entertainment'],
                ['lcncatUID' => '2', 'lcnrangeStart' => '200', 'lcnrangeEnd' => null, 'lcncatTitle' => 'News'],
            ],
            LegacyTables::LCNS => [
                [
                    'lcnUID' => '1', 'lcnNo' => '101', 'stationUID' => '1', 'lcnLocaleWhitelist' => "GB\nie", 'lcnLocaleBlacklist' => null,
                    'lcnActive' => '1', 'lcnGoLive' => '2026-07-01 12:00:00', 'lcnKillDate' => '2026-12-01 12:00:00',
                ],
                ['lcnUID' => '2', 'lcnNo' => '200', 'stationUID' => '2', 'lcnActive' => '1', 'lcnGoLive' => '0000-00-00 00:00:00'],
                ['lcnUID' => '3', 'lcnNo' => '300', 'stationUID' => '1', 'lcnLocaleBlacklist' => 'FR', 'lcnActive' => '1'],
                ['lcnUID' => '4', 'lcnNo' => '105', 'stationUID' => '99', 'lcnActive' => '1'],
                ['lcnUID' => '5', 'lcnNo' => '106', 'stationUID' => '1', 'lcnActive' => '0'],
            ],
            LegacyTables::GRAPHICS => [
                ['graphicsID' => '1', 'graphicsStationID' => 'z1', 'graphicsType' => 'Logo', 'graphicsDataURI' => $png],
                ['graphicsID' => '2', 'graphicsStationID' => 'z1', 'graphicsType' => 'Thumb', 'graphicsDataURI' => null, 'graphicsURL' => 'https://img.example/t.png'],
                ['graphicsID' => '3', 'graphicsStationID' => 'nobody', 'graphicsType' => 'Logo', 'graphicsDataURI' => $png],
                ['graphicsID' => '4', 'graphicsStationID' => 'orbitfm', 'graphicsType' => 'Icon', 'graphicsDataURI' => 'data:image/gif;base64,R0lGODlhAQABAAAAACw='],
            ],
            LegacyTables::GUIDE => $guide,
        ];
        return new ArrayLegacyReader($tables, ['tblUsers', 'tblStoreOrders']);
    }

    /**
     * @return list<array<string, string|null>> Made-up guide rows, good and bad.
     */
    private function guideRows(): array
    {
        $good = [
            'stationID' => 'zeta1', 'showTitle' => 'Morning Show', 'showHost' => 'Presenter Example', 'showSponsor' => 'Sponsor Example',
            'showDescription' => 'Morning Show description', 'showDateStart' => '2026-12-01 10:00:00', 'showDateEnd' => '2026-12-01 11:00:00',
            'showCategories' => "Talk\nNews", 'showKeywordsTags' => "alpha\nbeta", 'showImageURL' => 'https://img.example/show.png',
            'showImageBase64' => 'AAAA', 'showThumbnailURL' => 'not-a-web-address', 'showLastUpdate' => '2026-11-30 09:00:00',
        ];
        return [
            $good,
            // Same station through its other alias, same start but a longer end: a second airing, not a copy.
            array_merge($good, ['stationID' => 'Z1', 'showTitle' => 'Morning Show Extended', 'showDateEnd' => '2026-12-01 12:00:00', 'showHost' => null]),
            // Same start and end through another alias of the same station: the repeat is counted once.
            array_merge($good, ['stationID' => 'z1']),
            // A later programme.
            array_merge($good, ['showTitle' => 'Lunch', 'showDateStart' => '2026-12-01 12:00:00', 'showDateEnd' => '2026-12-01 13:00:00', 'showHost' => null]),
            // On the radio station.
            array_merge($good, ['stationID' => 'orbitfm', 'showTitle' => 'Drive', 'showDateStart' => '2026-12-01 16:00:00', 'showDateEnd' => '2026-12-01 18:00:00']),
            // Bad rows.
            array_merge($good, ['stationID' => 'nobody']),
            array_merge($good, ['showDateStart' => '0000-00-00 00:00:00']),
            array_merge($good, ['showDateStart' => '2026-12-02 10:00:00', 'showDateEnd' => '2026-12-02 10:00:00']),
            array_merge($good, ['showDateStart' => '2026-12-03 10:00:00', 'showDateEnd' => '2026-12-03 11:00:00', 'showTitle' => '  ']),
            array_merge($good, ['showDateStart' => '2026-12-04 00:00:00', 'showDateEnd' => '2026-12-05 12:00:00']),
        ];
    }

    /**
     * @param string $path A folder made by this test.
     */
    private function removeTree(string $path): void
    {
        $entries = scandir($path);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $path . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($full)) {
                $this->removeTree($full);
            } else {
                unlink($full);
            }
        }
        rmdir($path);
    }
}
