<?php
/**
 * Proves the nightly gap finder on every engine (collector design section 4, step 11). Runs migrations 0001 to
 * 0009 from `_sql/migrations/`.
 *
 * A subclass supplies an empty database for one engine. Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Collector\ChannelMapping;
use NetPlayerEpg\Collector\DayBounds;
use NetPlayerEpg\Collector\DiscoveryContext;
use NetPlayerEpg\Collector\DiscoveryResult;
use NetPlayerEpg\Collector\FetchedBodies;
use NetPlayerEpg\Collector\GapFinder;
use NetPlayerEpg\Collector\GapReport;
use NetPlayerEpg\Collector\JobQueue;
use NetPlayerEpg\Collector\ParsedDay;
use NetPlayerEpg\Collector\Provider;
use NetPlayerEpg\Collector\ProviderCapabilities;
use NetPlayerEpg\Collector\ProviderRegistry;
use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Migration\MigrationRunner;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\SettingsRepository;
use NetPlayerEpg\Epg\AiringRepository;
use NetPlayerEpg\Epg\ChannelRepository;
use NetPlayerEpg\Epg\ChannelSourceMapRepository;
use NetPlayerEpg\Epg\FieldCatalog;
use NetPlayerEpg\Epg\ResolvedAiringRepository;
use NetPlayerEpg\Tests\Database\FixedClock;
use PHPUnit\Framework\TestCase;

/**
 * Shared gap finder tests. Abstract, so PHPUnit does not run it directly.
 */
abstract class GapFinderContractTest extends TestCase
{
    /** The frozen time the database clock reports. */
    protected const CLOCK = 1797811200;

    /** @var DatabaseGateway The database under test. */
    protected DatabaseGateway $gateway;

    /** @var string A throw-away folder for the runner's lock file. */
    private string $folder = '';

    /** @var SettingsRepository Settings, so tests can change a limit. */
    private SettingsRepository $settings;

    /** @var JobQueue The queue the finder uses. */
    private JobQueue $queue;

    /** @var int Made-up provider A. */
    private int $sourceA = 0;

    /** @var int Made-up provider B. */
    private int $sourceB = 0;

    /** @var int The built-in manual source id (origin of every test channel). */
    private int $manual = 0;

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

    /** Open an empty database, apply every migration and make the shared objects. */
    protected function setUp(): void
    {
        $base = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_sql';
        $text = file_get_contents($base . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'schema.json');
        self::assertIsString($text);
        $schema = json_decode($text, true); // associative array
        self::assertIsArray($schema);
        $this->gateway = $this->createGateway(new SchemaCatalog($schema), new FixedClock(self::CLOCK));
        $this->dropEverything($this->gateway); // clean slate even after an aborted run
        $this->folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'npe-gap-' . bin2hex(random_bytes(6));
        mkdir($this->folder, 0700, true);
        $runner = new MigrationRunner(
            $this->gateway,
            new FixedClock(self::CLOCK),
            $base . DIRECTORY_SEPARATOR . 'migrations',
            $this->folder . DIRECTORY_SEPARATOR . 'migrate.lock',
            $schema,
        );
        $runner->up(); // creates every table and the seeds
        $this->settings = new SettingsRepository($this->gateway, new FixedClock(self::CLOCK));
        $this->queue = new JobQueue($this->gateway, $this->settings);
        $this->sourceA = $this->makeSource('prov-a', 10);
        $this->sourceB = $this->makeSource('prov-b', 20);
        $manual = $this->gateway->fetchValue('SELECT `id` FROM `sources` WHERE `code` = ?', ['manual']);
        self::assertNotNull($manual);
        $this->manual = (int) $manual;
    }

    /** Drop the tables, close the connection and remove the throw-away folder. */
    protected function tearDown(): void
    {
        if (isset($this->gateway)) {
            $this->dropEverything($this->gateway);
            $this->gateway->close();
        }
        if ($this->folder !== '' && is_dir($this->folder)) {
            $lockFile = $this->folder . DIRECTORY_SEPARATOR . 'migrate.lock';
            if (is_file($lockFile)) {
                unlink($lockFile);
            }
            rmdir($this->folder);
        }
    }

    // ---- window, reach ------------------------------------------------------------------------------------------

    /** With an empty guide, only days the provider reaches are queued: 2 back and 3 ahead here, at priority 50. */
    public function testEmptyGuideQueuesOnlyReachableDays(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $now = $this->ts('2027-01-12 12:00:00');
        $report = $this->finder([$this->provider('prov-a', 'Europe/London', 3, 2)])->scan($now);
        self::assertSame(['2027-01-10', '2027-01-11', '2027-01-12', '2027-01-13', '2027-01-14', '2027-01-15'], $this->queuedDays());
        self::assertSame(6, $report->queued);
        self::assertSame(1, $report->channels);
        self::assertSame(1, $report->gaps); // one unbroken hole over the whole window
        self::assertSame(16, $report->skippedOutOfReach); // 22 window days, 6 reachable
        self::assertSame(0, $report->skippedByCap);
        self::assertSame(['50'], $this->distinct('priority'));
        self::assertSame(['fetch_day'], $this->distinct('kind'));
    }

    /** A provider that publishes nothing ahead is never asked for a future day (maxDaysAhead 0). */
    public function testNothingBeyondMaxDaysAhead(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $now = $this->ts('2027-01-12 12:00:00');
        $this->finder([$this->provider('prov-a', 'Europe/London', 0, 7)])->scan($now);
        $days = $this->queuedDays();
        self::assertSame('2027-01-05', $days[0]);
        self::assertSame('2027-01-12', $days[count($days) - 1]); // today is the last day
        self::assertCount(8, $days);
    }

    /** The served-ahead setting also limits the window, even when the provider reaches further. */
    public function testWindowFollowsServedAheadSetting(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $this->settings->set('served.ahead_days', 2, 'test');
        $now = $this->ts('2027-01-12 12:00:00');
        $this->finder([$this->provider('prov-a', 'Europe/London', 14, 0)])->scan($now);
        self::assertSame(['2027-01-12', '2027-01-13', '2027-01-14'], $this->queuedDays());
    }

    /** The look-back is 7 days even when the provider serves more. */
    public function testLookBackIsSevenDays(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $now = $this->ts('2027-01-12 12:00:00');
        $this->finder([$this->provider('prov-a', 'Europe/London', 0, 30)])->scan($now);
        $days = $this->queuedDays();
        self::assertSame('2027-01-05', $days[0]);
    }

    /** A fully covered window queues nothing and finds no gap. */
    public function testFullCoverageQueuesNothing(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $now = $this->ts('2027-01-12 12:00:00');
        $this->cover($channel, $this->ts('2027-01-01 00:00:00'), $this->ts('2027-02-01 00:00:00'));
        $report = $this->finder([$this->provider('prov-a', 'Europe/London', 14, 7)])->scan($now);
        self::assertSame(0, $report->queued);
        self::assertSame(0, $report->gaps);
        self::assertSame([], $this->queuedDays());
    }

    // ---- gap size -----------------------------------------------------------------------------------------------

    /** A hole of 29 minutes is not a gap; 30 minutes is, and only that day is queued. */
    public function testMinimumGapMinutes(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $now = $this->ts('2027-01-12 12:00:00');
        $small = $this->ts('2027-01-13 10:00:00');
        $this->coverExcept($channel, $small, $small + 29 * 60);
        $finder = $this->finder([$this->provider('prov-a', 'Europe/London', 14, 7)]);
        self::assertSame(0, $finder->scan($now)->queued);
        $this->dropAiringsAndJobs();
        $this->coverExcept($channel, $small, $small + 30 * 60);
        $report = $finder->scan($now);
        self::assertSame(1, $report->gaps);
        self::assertSame(['2027-01-13'], $this->queuedDays());
    }

    /** The minimum follows the setting, but an hour with no coverage is always a gap. */
    public function testWholeHourIsAlwaysAGapEvenWithALongMinimum(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $this->settings->set('gaps.min_gap_minutes', 240, 'test');
        $now = $this->ts('2027-01-12 12:00:00');
        $hole = $this->ts('2027-01-13 10:00:00');
        $this->coverExcept($channel, $hole, $hole + 3599);
        $finder = $this->finder([$this->provider('prov-a', 'Europe/London', 14, 7)]);
        self::assertSame(0, $finder->scan($now)->queued);
        $this->dropAiringsAndJobs();
        $this->coverExcept($channel, $hole, $hole + 3600);
        self::assertSame(1, $finder->scan($now)->queued);
    }

    /** A gap that crosses local midnight queues both days. */
    public function testGapAcrossMidnightQueuesBothDays(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $now = $this->ts('2027-01-12 12:00:00');
        $hole = $this->ts('2027-01-13 23:00:00');
        $this->coverExcept($channel, $hole, $hole + 7200);
        $this->finder([$this->provider('prov-a', 'Europe/London', 14, 7)])->scan($now);
        self::assertSame(['2027-01-13', '2027-01-14'], $this->queuedDays());
    }

    /** Hidden airings (overlap losers) are not coverage: the visible ones decide. */
    public function testHiddenAiringsDoNotCover(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $now = $this->ts('2027-01-12 12:00:00');
        $this->cover($channel, $this->ts('2027-01-01 00:00:00'), $this->ts('2027-02-01 00:00:00'), true);
        $report = $this->finder([$this->provider('prov-a', 'Europe/London', 0, 0)])->scan($now);
        self::assertSame(1, $report->queued);
        self::assertSame(['2027-01-12'], $this->queuedDays());
    }

    // ---- clock-change days --------------------------------------------------------------------------------------

    /** 2027-03-28 is 23 hours long in London: its last hour is 22:00 to 23:00 UTC and the next day starts at 23:00 UTC. */
    public function testSpringClockChangeDays(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $now = $this->ts('2027-03-28 12:00:00');
        $providers = [$this->provider('prov-a', 'Europe/London', 3, 3)];
        $lastHour = $this->ts('2027-03-28 22:00:00'); // 23:00 BST on the 28th
        // 22:00 UTC is 23:00 BST on the 28th: the last local hour of the 28th. The 29th starts at 23:00 UTC.
        $this->coverExcept($channel, $lastHour, $lastHour + 3600);
        $this->finder($providers)->scan($now);
        self::assertSame(['2027-03-28'], $this->queuedDays());
        $this->dropAiringsAndJobs();
        $firstHour = $this->ts('2027-03-28 23:00:00'); // 00:00 BST on the 29th
        $this->coverExcept($channel, $firstHour, $firstHour + 3600);
        $this->finder($providers)->scan($now);
        self::assertSame(['2027-03-29'], $this->queuedDays());
        $this->dropAiringsAndJobs();
        // The first hour of the 28th (00:00 GMT = 00:00 UTC) is the 28th, and the last hour of the 27th is the 27th.
        $edge = $this->ts('2027-03-27 23:00:00');
        $this->coverExcept($channel, $edge, $edge + 3600);
        $this->finder($providers)->scan($now);
        self::assertSame(['2027-03-27'], $this->queuedDays());
    }

    /** 2027-10-31 is 25 hours long in London: it starts at 23:00 UTC on the 30th and ends at midnight UTC. */
    public function testAutumnClockChangeDays(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $now = $this->ts('2027-10-31 12:00:00');
        $providers = [$this->provider('prov-a', 'Europe/London', 3, 3)];
        $lastOf30 = $this->ts('2027-10-30 22:00:00'); // 23:00 BST on the 30th
        $this->coverExcept($channel, $lastOf30, $lastOf30 + 3600);
        $this->finder($providers)->scan($now);
        self::assertSame(['2027-10-30'], $this->queuedDays());
        $this->dropAiringsAndJobs();
        $firstOf31 = $this->ts('2027-10-30 23:00:00'); // 00:00 BST on the 31st
        $this->coverExcept($channel, $firstOf31, $firstOf31 + 3600);
        $this->finder($providers)->scan($now);
        self::assertSame(['2027-10-31'], $this->queuedDays());
        $this->dropAiringsAndJobs();
        $lastOf31 = $this->ts('2027-10-31 23:00:00'); // 23:00 GMT on the 31st: the 25th hour of the day
        $this->coverExcept($channel, $lastOf31, $lastOf31 + 3600);
        $this->finder($providers)->scan($now);
        self::assertSame(['2027-10-31'], $this->queuedDays());
        $this->dropAiringsAndJobs();
        $firstOf1 = $this->ts('2027-11-01 00:00:00'); // midnight GMT: the 1st of November
        $this->coverExcept($channel, $firstOf1, $firstOf1 + 3600);
        $this->finder($providers)->scan($now);
        self::assertSame(['2027-11-01'], $this->queuedDays());
    }

    /** "Today" is the provider's own date: late evening UTC is already tomorrow in a zone ahead of UTC. */
    public function testTodayIsTheProvidersLocalDate(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $now = $this->ts('2027-01-12 23:30:00'); // 2027-01-13 10:30 in Sydney
        $this->finder([$this->provider('prov-a', 'Australia/Sydney', 0, 0)])->scan($now);
        self::assertSame(['2027-01-13'], $this->queuedDays());
    }

    // ---- caps and dedupe ----------------------------------------------------------------------------------------

    /** The scan cap stops new jobs, keeps the days nearest today, and counts what it left out. */
    public function testScanCapKeepsNearestDays(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $this->settings->set('gaps.max_jobs_per_scan', 3, 'test');
        $now = $this->ts('2027-01-12 12:00:00');
        $report = $this->finder([$this->provider('prov-a', 'Europe/London', 3, 2)])->scan($now);
        self::assertSame(3, $report->queued);
        self::assertSame(3, $report->skippedByCap); // 6 reachable days, 3 queued
        self::assertSame(['2027-01-11', '2027-01-12', '2027-01-13'], $this->queuedDays()); // today, tomorrow and yesterday
    }

    /** Running the scan again queues nothing twice: open jobs are merged, and the cap counts only new jobs. */
    public function testRescanDedupes(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $now = $this->ts('2027-01-12 12:00:00');
        $finder = $this->finder([$this->provider('prov-a', 'Europe/London', 1, 0)]);
        $first = $finder->scan($now);
        self::assertSame(2, $first->queued);
        $second = $finder->scan($now + 60);
        self::assertSame(0, $second->queued);
        self::assertSame(2, $second->alreadyQueued);
        self::assertSame(2, $this->jobCount());
    }

    /** The queue's own per-provider cap is respected and counted as refused. */
    public function testQueueCapIsCountedAsRefused(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $this->settings->set('collector.max_queued_per_source', 2, 'test');
        $now = $this->ts('2027-01-12 12:00:00');
        $report = $this->finder([$this->provider('prov-a', 'Europe/London', 3, 0)])->scan($now);
        self::assertSame(2, $report->queued);
        self::assertSame(2, $report->refused);
    }

    /** One job per provider that carries the channel and covers the day. */
    public function testEveryMappedProviderIsQueued(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $this->map($channel, $this->sourceB, true);
        $now = $this->ts('2027-01-12 12:00:00');
        $report = $this->finder([
            $this->provider('prov-a', 'Europe/London', 0, 0),
            $this->provider('prov-b', 'Europe/London', 1, 0),
        ])->scan($now);
        self::assertSame(3, $report->queued); // A: today; B: today and tomorrow
        self::assertSame(1, $report->channels);
    }

    // ---- who is scanned -----------------------------------------------------------------------------------------

    /** Disabled mappings, retired channels, disabled or paused providers and unknown adapters are left out. */
    public function testOnlyUsableMappingsAreScanned(): void
    {
        $now = $this->ts('2027-01-12 12:00:00');
        $off = $this->makeChannel('chan-off');
        $this->map($off, $this->sourceA, false); // mapping switched off
        $retired = $this->makeChannel('chan-retired');
        $this->map($retired, $this->sourceA, true);
        $channels = new ChannelRepository($this->gateway, new FixedClock(self::CLOCK));
        $channels->retire($retired);
        $paused = $this->makeChannel('chan-paused');
        $this->map($paused, $this->sourceB, true);
        $this->gateway->execute('UPDATE `sources` SET `paused_until` = ? WHERE `id` = ?', [$now + 3600, $this->sourceB]);
        $unknown = $this->makeChannel('chan-unknown');
        $manualOnly = $this->gateway->insert('sources', [
            'code' => 'prov-nobody',
            'name' => 'Made-up source without an adapter',
            'kind' => 'provider',
            'default_rank' => 30,
            'is_enabled' => 1,
            'created_at' => self::CLOCK,
            'updated_at' => self::CLOCK,
        ]);
        $this->map($unknown, $manualOnly, true);
        $report = $this->finder([
            $this->provider('prov-a', 'Europe/London', 3, 3),
            $this->provider('prov-b', 'Europe/London', 3, 3),
        ])->scan($now);
        self::assertSame(0, $report->queued);
        self::assertSame(0, $report->channels);
        self::assertSame(1, $report->skippedNoProvider);
        self::assertSame(0, $this->jobCount());
    }

    /** One audit row per scan holds counts only. */
    public function testAuditRowHoldsCountsOnly(): void
    {
        $channel = $this->makeChannel('chan-a');
        $this->map($channel, $this->sourceA, true);
        $now = $this->ts('2027-01-12 12:00:00');
        $this->finder([$this->provider('prov-a', 'Europe/London', 0, 0)])->scan($now);
        $row = $this->gateway->fetchOne('SELECT `action`, `actor_type`, `occurred_at`, `details_json` FROM `audit_log` WHERE `action` = ?', ['collector.gap_scan']);
        self::assertNotNull($row);
        self::assertSame('system', $row['actor_type']);
        self::assertSame($now, (int) $row['occurred_at']);
        $details = json_decode((string) $row['details_json'], true);
        self::assertIsArray($details);
        self::assertSame(1, $details['queued']);
        self::assertSame(1, $details['channels']);
        self::assertSame(
            ['channels', 'gaps', 'queued', 'already_queued', 'refused', 'skipped_out_of_reach', 'skipped_by_cap', 'skipped_no_provider'],
            array_keys($details),
        );
    }

    /** The report is a plain value. */
    public function testReportValues(): void
    {
        $report = new GapReport(1, 2, 3, 4, 5, 6, 7, 8);
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8], [$report->channels, $report->gaps, $report->queued, $report->alreadyQueued, $report->refused, $report->skippedOutOfReach, $report->skippedByCap, $report->skippedNoProvider]);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /**
     * @param list<Provider> $providers The adapters to register.
     * @return GapFinder The finder under test.
     */
    private function finder(array $providers): GapFinder
    {
        return new GapFinder(
            $this->gateway,
            $this->queue,
            $this->settings,
            new ProviderRegistry($providers),
            new ResolvedAiringRepository($this->gateway, new FixedClock(self::CLOCK)),
        );
    }

    /**
     * @param string $text A UTC date and time, e.g. '2027-01-12 12:00:00'.
     * @return int Unix seconds.
     */
    private function ts(string $text): int
    {
        $time = strtotime($text . ' UTC');
        self::assertIsInt($time);
        return $time;
    }

    /**
     * @param string $code         Provider code.
     * @param string $zone         Schedule time zone.
     * @param int    $maxDaysAhead Furthest day ahead.
     * @param int    $pastDays     Days back served.
     * @return Provider A minimal adapter.
     */
    private function provider(string $code, string $zone, int $maxDaysAhead, int $pastDays): Provider
    {
        return new class ($code, $zone, $maxDaysAhead, $pastDays) implements Provider {
            /**
             * @param string $code         Provider code.
             * @param string $zone         Time zone.
             * @param int    $maxDaysAhead Days ahead.
             * @param int    $pastDays     Days back.
             */
            public function __construct(
                private readonly string $code,
                private readonly string $zone,
                private readonly int $maxDaysAhead,
                private readonly int $pastDays,
            ) {
            }

            public function code(): string
            {
                return $this->code;
            }

            public function parserVersion(): string
            {
                return '2026.12.1';
            }

            public function capabilities(): ProviderCapabilities
            {
                return new ProviderCapabilities($this->zone, $this->maxDaysAhead, $this->pastDays, [], false);
            }

            public function dayBounds(string $targetDay): DayBounds
            {
                return DayBounds::forLocalDay($targetDay, $this->zone);
            }

            public function planDay(ChannelMapping $map, string $targetDay): array
            {
                return [];
            }

            public function parseDay(ChannelMapping $map, string $targetDay, FetchedBodies $bodies): ParsedDay
            {
                return new ParsedDay(0, 1, []);
            }

            public function planDiscovery(DiscoveryContext $ctx): array
            {
                return [];
            }

            public function parseDiscovery(FetchedBodies $bodies): DiscoveryResult
            {
                return new DiscoveryResult([]);
            }
        };
    }

    /**
     * @param string $code Made-up provider code.
     * @param int    $rank Default rank.
     * @return int The new source id.
     */
    private function makeSource(string $code, int $rank): int
    {
        return $this->gateway->insert('sources', [
            'code' => $code,
            'name' => 'Made-up source',
            'kind' => 'provider',
            'default_rank' => $rank,
            'is_enabled' => 1,
            'created_at' => self::CLOCK,
            'updated_at' => self::CLOCK,
        ]);
    }

    /**
     * @param string $code Made-up channel code.
     * @return int The new channel id.
     */
    private function makeChannel(string $code): int
    {
        $channels = new ChannelRepository($this->gateway, new FixedClock(self::CLOCK));
        return $channels->create($code, 'Made-up channel ' . $code, 'tv', 'Europe/London', $this->manual);
    }

    /**
     * @param int  $channel Channel id.
     * @param int  $source  Source id.
     * @param bool $enabled Whether the mapping is on.
     */
    private function map(int $channel, int $source, bool $enabled): void
    {
        $maps = new ChannelSourceMapRepository($this->gateway, new FixedClock(self::CLOCK));
        $maps->set($channel, $source, 'ref-' . $channel . '-' . $source, null, null, $enabled);
    }

    /**
     * Fills a span with resolved airings in 12-hour blocks.
     *
     * @param int  $channel Channel id.
     * @param int  $from    Span start.
     * @param int  $to      Span end.
     * @param bool $hidden  True to store them as hidden.
     */
    private function cover(int $channel, int $from, int $to, bool $hidden = false): void
    {
        $airings = new AiringRepository($this->gateway, new FixedClock(self::CLOCK), new FieldCatalog());
        $resolved = new ResolvedAiringRepository($this->gateway, new FixedClock(self::CLOCK));
        for ($start = $from; $start < $to; $start += 43200) {
            $end = $start + 43200;
            if ($end > $to) {
                $end = $to;
            }
            $id = $airings->create($channel, $start, $end, 'made-up show');
            $resolved->upsert($id, $channel, $start, $end, 'Made-up show', $hidden, '{}', '{}', hash('sha256', 'x' . $id));
        }
    }

    /**
     * Covers the whole test period except one hole.
     *
     * @param int $channel  Channel id.
     * @param int $holeFrom Hole start.
     * @param int $holeTo   Hole end.
     */
    private function coverExcept(int $channel, int $holeFrom, int $holeTo): void
    {
        $this->cover($channel, $holeFrom - 30 * 86400, $holeFrom);
        $this->cover($channel, $holeTo, $holeTo + 30 * 86400);
    }

    /** Removes every airing and job, so a test can try a second hole. */
    private function dropAiringsAndJobs(): void
    {
        $this->gateway->execute('DELETE FROM `jobs`');
        $this->gateway->execute('DELETE FROM `resolved_airings`');
        $this->gateway->execute('DELETE FROM `airings`');
    }

    /**
     * @return list<string> The target days of every queued job, sorted and without repeats.
     */
    private function queuedDays(): array
    {
        $rows = $this->gateway->fetchAll('SELECT DISTINCT `target_day` FROM `jobs` ORDER BY `target_day`');
        $days = [];
        foreach ($rows as $row) {
            $days[] = (string) $row['target_day'];
        }
        return $days;
    }

    /**
     * @param string $column A `jobs` column.
     * @return list<string> Its distinct values as text.
     */
    private function distinct(string $column): array
    {
        $rows = $this->gateway->fetchAll('SELECT DISTINCT `' . $column . '` AS `v` FROM `jobs` ORDER BY `v`');
        $values = [];
        foreach ($rows as $row) {
            $values[] = (string) $row['v'];
        }
        return $values;
    }

    /**
     * @return int How many jobs exist.
     */
    private function jobCount(): int
    {
        return (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `jobs`');
    }
}
