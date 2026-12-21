<?php
/**
 * End-to-end proof of the collector (collector design section 6, step 13): a queued day for the RadioDNS adapter goes
 * through the worker, the polite fetcher, the snapshot store, the validator and the merge engine, and ends as rows in
 * `resolved_airings`. Replaying the stored reply gives the same content hashes, and a second run changes nothing.
 *
 * SQLite only, no network, fake clocks. The provider is switched on only inside this test's own register file and its
 * own `sources` row; `config/sources/register.json` is never touched. Made-up data only (B5).
 * PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Collector\CollectorFactory;
use NetPlayerEpg\Collector\CollectorServices;
use NetPlayerEpg\Collector\FetchStateStore;
use NetPlayerEpg\Collector\JobQueue;
use NetPlayerEpg\Collector\JobSpec;
use NetPlayerEpg\Collector\RefreshPlanner;
use NetPlayerEpg\Collector\RobotsPolicy;
use NetPlayerEpg\Collector\RunReport;
use NetPlayerEpg\Collector\WorkerLock;
use NetPlayerEpg\Epg\ChannelRepository;
use NetPlayerEpg\Epg\ChannelSourceMapRepository;
use NetPlayerEpg\Providers\RadioDns\RadioDnsProvider;
use NetPlayerEpg\Tests\Collector\Support\ArrayCredentialSource;
use NetPlayerEpg\Tests\Collector\Support\CollectorDbTestCase;
use NetPlayerEpg\Tests\Collector\Support\FakeReply;
use NetPlayerEpg\Tests\Collector\Support\FakeResolver;
use NetPlayerEpg\Tests\Collector\Support\FakeSleeper;
use NetPlayerEpg\Tests\Collector\Support\FakeTransport;
use NetPlayerEpg\Tests\Collector\Support\SqliteEngineTrait;
use NetPlayerEpg\Tests\Database\FixedClock;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Runs the whole collector on SQLite with the RadioDNS fixture served by a fake network, then again.
 */
final class EndToEndTest extends CollectorDbTestCase
{
    use SqliteEngineTrait;

    /** A made-up public address for the SPI host (the fake resolver answers with it). */
    private const IP = '93.184.216.34';

    /** A made-up SPI host, registered only inside this test's own register file. */
    private const HOST = 'spi.example.test';

    /** The schedule day of the fixture file (2027-03-28, the UK clock-change day: a 23-hour day). */
    private const DAY = '2027-03-28';

    /** The RadioDNS bearer of the made-up station, as the channel mapping holds it. */
    private const BEARER = 'dab:ce1.ce15.c224.0';

    /** A made-up ClientID. It must never appear in a stored snapshot, a job or a database row. */
    private const CLIENT_ID = 'made-up-clientid-for-tests-only';

    /** How long the planner gate is held, so the planner queues nothing this test does not script (3 days). */
    private const PLANNER_HOLD_SECONDS = 259200;

    /** @var int The `sources.id` of the RadioDNS adapter row made for this test. */
    private int $sourceId = 0;

    /** @var int The `manual` source, the origin of the made-up channel. */
    private int $manualId = 0;

    /** @var FakeTransport The fake network. */
    private FakeTransport $transport;

    /** @var FakeSleeper The fake sleeper. */
    private FakeSleeper $sleeper;

    /**
     * Makes the adapter's `sources` row, the manual source and a fake network, and records an "allow all" robots.txt
     * for the made-up host, so no robots request is needed.
     */
    protected function setUp(): void
    {
        parent::setUp();
        // The adapter's own source row, as the register points at it.
        $this->sourceId = $this->makeSource(RadioDnsProvider::CODE);
        // The manual source, used as the origin of the made-up channel.
        $this->manualId = (int) $this->gateway->fetchValue('SELECT `id` FROM `sources` WHERE `code` = ?', ['manual']);
        $this->transport = new FakeTransport($this->clock);
        $this->sleeper = new FakeSleeper($this->clock);
        // A 404 for robots.txt means "no rules": stored once, with no request made.
        (new RobotsPolicy($this->gateway, $this->settings, $this->clock))->recordReply(self::HOST, 404, '', self::NOW);
    }

    /**
     * A queued day is fetched, snapshotted, validated and merged into `resolved_airings`; the fetch record is kept; the
     * stored reply replays to the same content hashes; and a second run of the same day changes nothing.
     */
    public function testQueuedRadioDnsDayEndsInResolvedAirings(): void
    {
        // Keep the planner quiet: it would queue days this test does not script. Only the queued day runs.
        self::assertTrue((new WorkerLock($this->gateway))->tryAcquire(RefreshPlanner::GATE, 'end-to-end-hold', self::NOW, self::PLANNER_HOLD_SECONDS));
        $channel = $this->mappedChannel();
        $services = $this->services();
        $this->enqueueDay($channel, self::DAY);
        $this->scriptFixture();
        // First run: the job is done and the merge engine has written the airings.
        $report = $services->worker->run($this->clock->nowMs());
        self::assertSame(RunReport::STOP_NO_JOBS, $report->stopReason);
        self::assertSame(1, $report->done);
        self::assertSame(0, $report->crashed);
        self::assertCount(1, $this->transport->requests);
        $request = $this->transport->requests[0];
        self::assertSame($this->expectedUrl(), $request->url);
        // The ClientID travels only in the request to the registered host, and nowhere it is stored.
        self::assertArrayHasKey('Authorization', $request->headers);
        self::assertSame(self::CLIENT_ID, $request->headers['Authorization']);
        $hashes = $this->resolvedHashes();
        self::assertNotSame([], $hashes, 'the merge engine wrote resolved airings');
        $state = $this->fetchState($channel, self::DAY);
        self::assertSame('ok', $state['last_outcome']);
        self::assertNotNull($state['last_snapshot_id']);
        $this->assertClientIdNeverStored();
        // Replaying the stored reply gives the same content hashes and changes nothing.
        $replay = $services->replayer->replay((int) $state['last_snapshot_id']);
        self::assertSame(0, $replay->inserted);
        self::assertSame(0, $replay->updated);
        self::assertSame(0, $replay->withdrawn);
        self::assertSame(count($hashes), $replay->unchanged);
        self::assertSame($hashes, $this->resolvedHashes());
        // A second run of the same day, with the same reply, changes nothing.
        $this->clock->advanceMs(3600 * 1000);
        $job = $this->enqueueDay($channel, self::DAY);
        $this->scriptFixture();
        $second = $services->worker->run($this->clock->nowMs());
        self::assertSame(1, $second->done);
        self::assertSame('done', $this->jobStatus($job));
        self::assertSame('unchanged', $this->fetchState($channel, self::DAY)['last_outcome']);
        self::assertSame($hashes, $this->resolvedHashes());
        self::assertCount(2, $this->transport->requests);
    }

    /**
     * Builds the whole collector from the factory, over the fakes. The only adapter is the RadioDNS one, given the
     * made-up host; the real merge engine writes the airings.
     *
     * @return CollectorServices The built parts.
     */
    private function services(): CollectorServices
    {
        $config = [
            'contact_url' => 'https://guide-team.org/bot',
            'contact_mailbox' => 'epg@guide-team.org',
            'register_path' => $this->writeRegister(),
            'snapshot_root' => $this->folder . DIRECTORY_SEPARATOR . 'snap',
            'disabled_providers_file' => $this->folder . DIRECTORY_SEPARATOR . 'disabled-providers.txt',
        ];
        return (new CollectorFactory(
            $this->gateway,
            $config,
            $this->folder,
            $this->transport,
            new FakeResolver([self::HOST => [self::IP]]),
            $this->clock,
            $this->sleeper,
            new Randomizer(new Mt19937(17)),
            new ArrayCredentialSource([RadioDnsProvider::CREDENTIAL_NAME => self::CLIENT_ID]),
            null, // the audit-only alert sink
            null, // no fake guide writer: the real merge engine
            [new RadioDnsProvider([self::HOST])], // the one adapter, with the made-up host registered
            0, // no start-up wait
            'test-worker'
        ))->build();
    }

    /**
     * Writes the register for this test only. The adapter is signed off and enabled here, and nowhere else.
     *
     * @return string The path of the register file written for the test.
     */
    private function writeRegister(): string
    {
        $register = [
            'sources' => [
                [
                    'id' => RadioDnsProvider::CODE,
                    'name' => 'Made-up RadioDNS test entry',
                    'tier' => 1,
                    'signed_off' => true,
                    'signed_off_by' => 'Made Up',
                    'signed_off_on' => '2026-12-01',
                    'enabled' => true,
                    'source_doc' => 'docs/sources/radioplayer-radiodns.md',
                    'terms_url' => 'https://feed.test.invalid/terms',
                    'hosts' => [self::HOST],
                    'http_hosts' => null,
                    'auth_hosts' => [self::HOST], // the ClientID may travel to this host only
                    'min_gap_ms' => 1000,
                    'daily_budget' => 1000,
                    'max_bytes' => null,
                    'redact_params' => null,
                ],
            ],
        ];
        $path = $this->folder . DIRECTORY_SEPARATOR . 'register.json';
        file_put_contents($path, json_encode($register, JSON_THROW_ON_ERROR));
        return $path;
    }

    /**
     * Makes the made-up channel and maps it to the adapter, with the SPI host in the mapping's options.
     *
     * @return int The channel id.
     */
    private function mappedChannel(): int
    {
        $clock = new FixedClock(self::NOW);
        $channel = (new ChannelRepository($this->gateway, $clock))->create('e2e1', 'Made-up channel e2e1', 'tv', 'Europe/London', $this->manualId);
        (new ChannelSourceMapRepository($this->gateway, $clock))->set($channel, $this->sourceId, self::BEARER, null, null, true, ['spi_host' => self::HOST]);
        return $channel;
    }

    /**
     * Queues one day for the channel.
     *
     * @param int    $channel The channel.
     * @param string $day     The schedule day.
     * @return int The job id.
     */
    private function enqueueDay(int $channel, string $day): int
    {
        $result = (new JobQueue($this->gateway, $this->settings))
            ->enqueue(new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, $channel, $day, 100, null), $this->clock->now());
        self::assertNotNull($result->jobId);
        return $result->jobId;
    }

    /**
     * Scripts the fixture file as the reply to the day's request.
     */
    private function scriptFixture(): void
    {
        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'radiodns' . DIRECTORY_SEPARATOR . 'pi-2027-03-28.xml';
        $body = file_get_contents($path);
        self::assertIsString($body, 'the fixture is readable');
        $this->transport->script($this->expectedUrl(), new FakeReply(200, ['content-type' => ['application/xml']], $body, self::IP));
    }

    /**
     * @return string The address the adapter must ask for: the SPI file for the bearer and day, on the registered host.
     */
    private function expectedUrl(): string
    {
        return 'https://' . self::HOST . '/radiodns/spi/3.1/dab/ce1/ce15/c224/0/20270328_PI.xml';
    }

    /**
     * Proves the made-up ClientID is in no stored row (jobs, snapshots, fetch records, airings).
     */
    private function assertClientIdNeverStored(): void
    {
        foreach (['jobs', 'snapshots', 'fetch_state', 'resolved_airings', 'audit_log'] as $table) {
            $rows = $this->gateway->fetchAll('SELECT * FROM `' . $table . '`');
            $encoded = json_encode($rows, JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString(self::CLIENT_ID, $encoded, 'the ClientID is not stored in ' . $table);
        }
    }

    /**
     * @param int $id Job id.
     * @return string The job's status.
     */
    private function jobStatus(int $id): string
    {
        return (string) $this->gateway->fetchValue('SELECT `status` FROM `jobs` WHERE `id` = ?', [$id]);
    }

    /**
     * @param int    $channel The channel.
     * @param string $day     The schedule day.
     * @return array{last_outcome: string|null, last_snapshot_id: int|null} The fetch record.
     */
    private function fetchState(int $channel, string $day): array
    {
        $row = (new FetchStateStore($this->gateway))->find($this->sourceId, $channel, $day);
        self::assertNotNull($row, 'a fetch record exists');
        return $row;
    }

    /**
     * @return array<int, string> Content hash of each resolved airing, by airing id.
     */
    private function resolvedHashes(): array
    {
        $hashes = [];
        foreach ($this->gateway->fetchAll('SELECT `airing_id`, `content_hash` FROM `resolved_airings` ORDER BY `airing_id`') as $row) {
            $hashes[(int) $row['airing_id']] = (string) $row['content_hash'];
        }
        return $hashes;
    }
}
