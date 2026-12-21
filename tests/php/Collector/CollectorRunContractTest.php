<?php
/**
 * Proves the whole collector run on every engine: the time-boxed worker, the planner, the job handlers, the factory and
 * the command-line commands, all on fakes (collector design section 2, step 10).
 *
 * No network and no real waiting: FakeTransport, FakeResolver, FakeMilliClock and FakeSleeper stand in, and the
 * merge engine (or FakeGuideWriter) takes the guide data. A subclass supplies an empty database for one engine.
 * Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Collector\AllowedSources;
use NetPlayerEpg\Collector\CircuitBreaker;
use NetPlayerEpg\Collector\CollectorArguments;
use NetPlayerEpg\Collector\CollectorCommand;
use NetPlayerEpg\Collector\CollectorFactory;
use NetPlayerEpg\Collector\ChannelMapping;
use NetPlayerEpg\Collector\CollectorServices;
use NetPlayerEpg\Collector\DayIngestor;
use NetPlayerEpg\Collector\FetchedBodies;
use NetPlayerEpg\Collector\NoCredentials;
use NetPlayerEpg\Collector\ParsedDayInvalid;
use NetPlayerEpg\Collector\ParsedDayValidator;
use NetPlayerEpg\Epg\FieldCatalog;
use NetPlayerEpg\Tests\Collector\Support\ArrayCredentialSource;
use NetPlayerEpg\Collector\MilliClock;
use NetPlayerEpg\Collector\FetchStateStore;
use NetPlayerEpg\Collector\GuideWriter;
use NetPlayerEpg\Collector\Job;
use NetPlayerEpg\Collector\JobHandler;
use NetPlayerEpg\Collector\JobQueue;
use NetPlayerEpg\Collector\JobResult;
use NetPlayerEpg\Collector\JobSpec;
use NetPlayerEpg\Collector\ProviderCatalog;
use NetPlayerEpg\Collector\ProviderRegistry;
use NetPlayerEpg\Collector\ProviderSwitch;
use NetPlayerEpg\Collector\Redactor;
use NetPlayerEpg\Collector\RefreshPlanner;
use NetPlayerEpg\Collector\RobotsPolicy;
use NetPlayerEpg\Collector\RunReport;
use NetPlayerEpg\Collector\SnapshotStore;
use NetPlayerEpg\Collector\SourceStateStore;
use NetPlayerEpg\Collector\SourceThrottle;
use NetPlayerEpg\Collector\TokenBucket;
use NetPlayerEpg\Collector\Worker;
use NetPlayerEpg\Collector\WorkerLock;
use NetPlayerEpg\Epg\ChannelRepository;
use NetPlayerEpg\Epg\ChannelSourceMapRepository;
use NetPlayerEpg\Tests\Collector\Support\CollectorDbTestCase;
use NetPlayerEpg\Tests\Collector\Support\FakeDayProvider;
use NetPlayerEpg\Tests\Collector\Support\FakeGuideWriter;
use NetPlayerEpg\Tests\Collector\Support\FakeReply;
use NetPlayerEpg\Tests\Collector\Support\FakeResolver;
use NetPlayerEpg\Tests\Collector\Support\FakeSleeper;
use NetPlayerEpg\Tests\Collector\Support\FakeTransport;
use NetPlayerEpg\Tests\Database\FixedClock;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * Shared collector-run tests. Abstract, so PHPUnit does not run it directly.
 */
abstract class CollectorRunContractTest extends CollectorDbTestCase
{
    /**
     * A made-up public address for the provider's host.
     */
    private const IP = '93.184.216.34';

    /**
     * The schedule day every test works on (2026-12-21, the fixed "today").
     */
    private const TODAY = '2026-12-21';

    /**
     * @var int The test provider's `sources.id`.
     */
    private int $sourceId = 0;

    /**
     * @var int The `manual` source, used as the origin of made-up channels.
     */
    private int $manualId = 0;

    /**
     * @var FakeTransport The fake network.
     */
    private FakeTransport $transport;

    /**
     * @var FakeSleeper The fake sleeper.
     */
    private FakeSleeper $sleeper;

    /**
     * @var JobQueue The queue, for set-up and assertions.
     */
    private JobQueue $queue;

    /**
     * Makes the provider, a clean fake network and an "allow all" robots.txt.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->sourceId = $this->makeSource('prov-a');
        $this->manualId = (int) $this->gateway->fetchValue('SELECT `id` FROM `sources` WHERE `code` = ?', ['manual']);
        $this->transport = new FakeTransport($this->clock);
        $this->sleeper = new FakeSleeper($this->clock);
        $this->queue = new JobQueue($this->gateway, $this->settings);
        (new RobotsPolicy($this->gateway, $this->settings, $this->clock))->recordReply(FakeDayProvider::HOST, 404, '', self::NOW);
    }

    // ---- whole runs on fakes ------------------------------------------------------------------------------------

    /** A queued day is fetched, snapshotted, validated and handed to the guide writer, and every record is kept. */
    public function testRunFetchesAndWritesADay(): void
    {
        $writer = new FakeGuideWriter();
        $channel = $this->mappedChannel('c1', 'ref1');
        $services = $this->services($writer);
        $job = $this->enqueueDay($channel, self::TODAY);
        $this->scriptDay('ref1', self::TODAY, "08:00|60|News\n09:00|60|Quiz\n");
        $report = $services->worker->run($this->clock->nowMs());
        self::assertSame(RunReport::STOP_NO_JOBS, $report->stopReason);
        self::assertSame(1, $report->claimed);
        self::assertSame(1, $report->done);
        self::assertSame('done', $this->jobStatus($job));
        self::assertCount(1, $writer->calls);
        self::assertSame($channel, $writer->calls[0]['channelId']);
        self::assertCount(2, $writer->calls[0]['day']->airings);
        $state = $this->fetchState($channel, self::TODAY);
        self::assertSame('ok', $state['last_outcome']);
        self::assertNotNull($state['last_success_at']);
        $snapshot = $this->gateway->fetchOne('SELECT * FROM `snapshots` WHERE `id` = ?', [$state['last_snapshot_id']]);
        self::assertNotNull($snapshot);
        self::assertNotNull($snapshot['parsed_at']);
        self::assertSame('2026.12.1', $snapshot['parser_version']);
        self::assertSame($job, (int) $snapshot['job_id']);
        self::assertCount(1, $this->transport->requests); // robots.txt was stored, so one request only
    }

    /** No job is claimed with less than 15 seconds left; the rest wait for the next run. */
    public function testStopsClaimingWithTheTimeBudgetLeft(): void
    {
        $left = []; // time left when each job started
        $clock = $this->clock;
        $handler = new class ($clock, $left) implements JobHandler {
            /**
             * @param \NetPlayerEpg\Tests\Collector\Support\FakeMilliClock $clock The fake clock.
             * @param list<int> $left Filled with the time left at each start.
             */
            public function __construct(private readonly \NetPlayerEpg\Tests\Collector\Support\FakeMilliClock $clock, public array &$left)
            {
            }

            public function handle(Job $job, int $deadlineMs): JobResult
            {
                $this->left[] = $deadlineMs - $this->clock->nowMs();
                $this->clock->advanceMs(10000); // every job "takes" ten seconds
                return JobResult::done();
            }
        };
        $worker = $this->manualWorker([JobSpec::KIND_FETCH_DAY => $handler]);
        for ($day = 1; $day <= 6; $day++) {
            $this->queue->enqueue(new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, null, '2026-12-0' . $day, 100, null), self::NOW);
        }
        $report = $worker->run($this->clock->nowMs());
        self::assertSame(RunReport::STOP_TIME, $report->stopReason);
        self::assertSame(4, $report->claimed); // at 0, 10, 20 and 30 seconds; at 40 only 10 seconds are left
        self::assertSame(4, $report->done);
        self::assertSame(2, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `jobs` WHERE `status` = ?', ['queued']));
        foreach ($left as $time) {
            self::assertGreaterThanOrEqual(Worker::CLAIM_MARGIN_MS, $time);
        }
    }

    /** A worker that loses its lock stops at once and leaves the other jobs alone. */
    public function testLostLockStopsTheRun(): void
    {
        $gateway = $this->gateway;
        $handler = new class ($gateway) implements JobHandler {
            /**
             * @param \NetPlayerEpg\Database\DatabaseGateway $gateway The database.
             */
            public function __construct(private readonly \NetPlayerEpg\Database\DatabaseGateway $gateway)
            {
            }

            public function handle(Job $job, int $deadlineMs): JobResult
            {
                // Another worker takes the lock while this job runs.
                $this->gateway->update('locks', ['owner' => 'thief'], ['name' => WorkerLock::WORKER]);
                return JobResult::done();
            }
        };
        $worker = $this->manualWorker([JobSpec::KIND_FETCH_DAY => $handler]);
        $this->queue->enqueue(new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, null, '2026-12-01', 100, null), self::NOW);
        $this->queue->enqueue(new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, null, '2026-12-02', 100, null), self::NOW);
        $report = $worker->run($this->clock->nowMs());
        self::assertTrue($report->lockLost);
        self::assertSame(RunReport::STOP_LOCK_LOST, $report->stopReason);
        self::assertSame(1, $report->claimed);
        self::assertSame(1, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `jobs` WHERE `status` = ?', ['queued']));
        // The thief still owns the lock: the lost worker did not delete it.
        self::assertSame('thief', $this->gateway->fetchValue('SELECT `owner` FROM `locks` WHERE `name` = ?', [WorkerLock::WORKER]));
    }

    /** A second run while the lock is held leaves quietly and touches nothing. */
    public function testBusyLockExitsQuietly(): void
    {
        $worker = $this->manualWorker([JobSpec::KIND_FETCH_DAY => $this->doneHandler()]);
        $this->queue->enqueue(new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, null, '2026-12-01', 100, null), self::NOW);
        self::assertTrue((new WorkerLock($this->gateway))->tryAcquire(WorkerLock::WORKER, 'other-worker', self::NOW, 90));
        $report = $worker->run($this->clock->nowMs());
        self::assertSame(RunReport::STOP_LOCK_BUSY, $report->stopReason);
        self::assertSame(0, $report->claimed);
        self::assertSame(1, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `jobs` WHERE `status` = ? AND `attempts` = ?', ['queued', 0]));
        self::assertFalse($report->needsAttention());
        // The other worker's lock is untouched.
        self::assertSame('other-worker', $this->gateway->fetchValue('SELECT `owner` FROM `locks` WHERE `name` = ?', [WorkerLock::WORKER]));
    }

    /** A handler that always throws is retried with a back-off and ends as a dead letter after the maximum attempts. */
    public function testCrashingHandlerEndsAsDeadLetter(): void
    {
        $this->settings->set('collector.max_attempts', 3, 'test');
        $handler = new class implements JobHandler {
            public function handle(Job $job, int $deadlineMs): JobResult
            {
                throw new RuntimeException('boom');
            }
        };
        $worker = $this->manualWorker([JobSpec::KIND_FETCH_DAY => $handler]);
        $job = (int) $this->queue->enqueue(new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, null, '2026-12-01', 100, null), self::NOW)->jobId;
        $first = $worker->run($this->clock->nowMs());
        self::assertSame(1, $first->crashed);
        self::assertSame(1, $first->retried);
        self::assertSame('queued', $this->jobStatus($job));
        $row = $this->gateway->fetchOne('SELECT `attempts`, `next_try_at`, `last_error` FROM `jobs` WHERE `id` = ?', [$job]);
        self::assertNotNull($row);
        self::assertSame(1, (int) $row['attempts']);
        self::assertGreaterThan(self::NOW, (int) $row['next_try_at']); // a back-off, not "now"
        self::assertStringContainsString('RuntimeException: boom', (string) $row['last_error']);
        // A run before the back-off is over does nothing.
        $early = $worker->run($this->clock->nowMs());
        self::assertSame(0, $early->claimed);
        $this->clock->advanceMs(7 * 3600 * 1000); // past the 6-hour ceiling
        $second = $worker->run($this->clock->nowMs());
        self::assertSame(1, $second->retried);
        $this->clock->advanceMs(7 * 3600 * 1000);
        $third = $worker->run($this->clock->nowMs());
        self::assertSame(1, $third->buried);
        self::assertSame('dead', $this->jobStatus($job));
        self::assertSame(1, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `dead_letters` WHERE `job_id` = ?', [$job]));
    }

    /** An unknown kind of job is buried, never retried for ever. */
    public function testJobWithoutAHandlerIsBuried(): void
    {
        $worker = $this->manualWorker([]);
        $job = (int) $this->queue->enqueue(new JobSpec(JobSpec::KIND_DISCOVER, $this->sourceId, null, null, 100, null), self::NOW)->jobId;
        $report = $worker->run($this->clock->nowMs());
        self::assertSame(1, $report->buried);
        self::assertSame('dead', $this->jobStatus($job));
    }

    /** A job stuck in "running" (a crashed run) is recovered at the start of the next run. */
    public function testStaleRunningJobIsRecovered(): void
    {
        $worker = $this->manualWorker([JobSpec::KIND_FETCH_DAY => $this->doneHandler()]);
        $this->queue->enqueue(new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, null, '2026-12-01', 100, null), self::NOW);
        $claimed = $this->queue->claimNext([$this->sourceId], 'crashed-worker', self::NOW, 70);
        self::assertNotNull($claimed);
        $this->clock->advanceMs(120000); // its claim has run out
        $report = $worker->run($this->clock->nowMs());
        self::assertSame(1, $report->recovered);
        self::assertSame(1, $report->done);
        self::assertSame('done', $this->jobStatus($claimed->id));
    }

    /** An unsigned provider is never asked for anything, and its jobs just wait. */
    public function testUnsignedProviderNeverFetches(): void
    {
        $channel = $this->mappedChannel('c1', 'ref1');
        $services = $this->services(new FakeGuideWriter(), false);
        $job = $this->enqueueDay($channel, self::TODAY);
        $report = $services->worker->run($this->clock->nowMs());
        self::assertSame(RunReport::STOP_NO_SOURCES, $report->stopReason);
        self::assertSame(0, $report->claimed);
        self::assertSame([], $this->transport->requests);
        self::assertSame('queued', $this->jobStatus($job));
        self::assertSame(['prov-a' => 'not_signed_off'], $services->catalog->skipped());
    }

    /** The admin switch and the file switch each keep a signed-off provider from being claimed. */
    public function testOffSwitchesStopTheProvider(): void
    {
        $channel = $this->mappedChannel('c1', 'ref1');
        $services = $this->services(new FakeGuideWriter());
        $job = $this->enqueueDay($channel, self::TODAY);
        $this->gateway->update('sources', ['is_enabled' => 0], ['id' => $this->sourceId]);
        self::assertSame(RunReport::STOP_NO_SOURCES, $services->worker->run($this->clock->nowMs())->stopReason);
        $this->gateway->update('sources', ['is_enabled' => 1], ['id' => $this->sourceId]);
        file_put_contents($this->folder . DIRECTORY_SEPARATOR . 'disabled-providers.txt', "# off for now\nprov-a\n");
        self::assertSame(RunReport::STOP_NO_SOURCES, $services->worker->run($this->clock->nowMs())->stopReason);
        self::assertSame([], $this->transport->requests);
        self::assertSame('queued', $this->jobStatus($job));
        // Taking the file switch away lets the provider run again.
        unlink($this->folder . DIRECTORY_SEPARATOR . 'disabled-providers.txt');
        $this->scriptDay('ref1', self::TODAY, "08:00|60|News\n");
        self::assertSame(1, $services->worker->run($this->clock->nowMs())->done);
    }

    /** A reply that is too different from what the provider had is held for review, and the guide keeps the old day. */
    public function testRemovalGuardHoldsTheDay(): void
    {
        $channel = $this->mappedChannel('c1', 'ref1');
        $services = $this->services(null); // the real merge engine
        $this->enqueueDay($channel, self::TODAY);
        $this->scriptDay('ref1', self::TODAY, "08:00|60|One\n09:00|60|Two\n10:00|60|Three\n11:00|60|Four\n");
        self::assertSame(1, $services->worker->run($this->clock->nowMs())->done);
        self::assertSame(4, $this->listedAirings());
        $this->clock->advanceMs(3600 * 1000);
        $job = $this->enqueueDay($channel, self::TODAY);
        $this->scriptDay('ref1', self::TODAY, "08:00|60|One\n");
        $report = $services->worker->run($this->clock->nowMs());
        self::assertSame(1, $report->buried);
        self::assertSame('dead', $this->jobStatus($job));
        $letter = $this->gateway->fetchOne('SELECT `last_error` FROM `dead_letters` WHERE `job_id` = ?', [$job]);
        self::assertNotNull($letter);
        self::assertStringStartsWith('held_for_review', (string) $letter['last_error']);
        self::assertSame(4, $this->listedAirings()); // nothing was taken out
        self::assertSame('held_for_review', $this->fetchState($channel, self::TODAY)['last_outcome']);
    }

    /** Replaying a stored reply gives the same content hashes and changes nothing. */
    public function testReplayGivesTheSameContentHash(): void
    {
        $channel = $this->mappedChannel('c1', 'ref1');
        $services = $this->services(null); // the real merge engine
        $this->enqueueDay($channel, self::TODAY);
        $this->scriptDay('ref1', self::TODAY, "08:00|60|One\n09:00|60|Two\n");
        self::assertSame(1, $services->worker->run($this->clock->nowMs())->done);
        $before = $this->contentHashes();
        self::assertCount(2, $before);
        $snapshotId = $this->fetchState($channel, self::TODAY)['last_snapshot_id'];
        self::assertNotNull($snapshotId);
        $report = $services->replayer->replay($snapshotId);
        self::assertSame(0, $report->inserted);
        self::assertSame(0, $report->updated);
        self::assertSame(0, $report->withdrawn);
        self::assertSame(2, $report->unchanged);
        self::assertSame($before, $this->contentHashes());
        // The command-line tool does the same.
        $out = $this->stream();
        $code = (new CollectorCommand($services, $out))->execute(CollectorArguments::parse(['replay', '--snapshot=' . $snapshotId]));
        self::assertSame(CollectorCommand::EXIT_OK, $code);
        self::assertStringContainsString('replayed: inserted=0 updated=0 unchanged=2 withdrawn=0', $this->read($out));
        self::assertSame($before, $this->contentHashes());
        self::assertCount(1, $this->transport->requests); // the replay made no request
    }

    /** The same reply as last time is recognised and not written again. */
    public function testUnchangedReplyIsNotWrittenAgain(): void
    {
        $writer = new FakeGuideWriter();
        $channel = $this->mappedChannel('c1', 'ref1');
        $services = $this->services($writer);
        $this->enqueueDay($channel, self::TODAY);
        $this->scriptDay('ref1', self::TODAY, "08:00|60|News\n");
        self::assertSame(1, $services->worker->run($this->clock->nowMs())->done);
        $this->clock->advanceMs(7 * 3600 * 1000);
        $job = $this->enqueueDay($channel, self::TODAY);
        $this->scriptDay('ref1', self::TODAY, "08:00|60|News\n");
        $services->worker->run($this->clock->nowMs()); // (the daily gap scan is due by now and runs too)
        self::assertSame('done', $this->jobStatus($job));
        self::assertCount(1, $writer->calls); // not called a second time
        self::assertSame('unchanged', $this->fetchState($channel, self::TODAY)['last_outcome']);
    }

    /** A 429 puts the job back until the time the provider asked for, and counts it as a failed attempt. */
    public function testThrottledReplyWaitsForRetryAfter(): void
    {
        $channel = $this->mappedChannel('c1', 'ref1');
        $services = $this->services(new FakeGuideWriter());
        $job = $this->enqueueDay($channel, self::TODAY);
        $this->transport->script(FakeDayProvider::dayUrl('ref1', self::TODAY), new FakeReply(429, ['retry-after' => ['900']], '', self::IP));
        $report = $services->worker->run($this->clock->nowMs());
        self::assertSame(1, $report->retried);
        $row = $this->gateway->fetchOne('SELECT `status`, `attempts`, `next_try_at`, `last_error` FROM `jobs` WHERE `id` = ?', [$job]);
        self::assertNotNull($row);
        self::assertSame('queued', $row['status']);
        self::assertSame(1, (int) $row['attempts']);
        self::assertGreaterThanOrEqual(self::NOW + 900, (int) $row['next_try_at']);
        self::assertStringStartsWith('throttled: http_429', (string) $row['last_error']);
    }

    /** A 404 for a day that has not happened yet is normal: the job is done and nothing is written. */
    public function testNotPublishedYetIsNotAFailure(): void
    {
        $writer = new FakeGuideWriter();
        $channel = $this->mappedChannel('c1', 'ref1');
        $services = $this->services($writer);
        $job = $this->enqueueDay($channel, '2026-12-22');
        $this->transport->script(FakeDayProvider::dayUrl('ref1', '2026-12-22'), new FakeReply(404, [], '', self::IP));
        $report = $services->worker->run($this->clock->nowMs());
        self::assertSame(1, $report->done);
        self::assertSame('done', $this->jobStatus($job));
        self::assertSame([], $writer->calls);
        $state = $this->fetchState($channel, '2026-12-22');
        self::assertSame('not_published', $state['last_outcome']);
        self::assertNull($state['last_success_at']);
    }

    /** A 404 for a day that should exist is refused: the job is a dead letter for a person. */
    public function testMissingPastDayIsRefused(): void
    {
        $channel = $this->mappedChannel('c1', 'ref1');
        $services = $this->services(new FakeGuideWriter());
        $job = $this->enqueueDay($channel, '2026-12-20');
        $this->transport->script(FakeDayProvider::dayUrl('ref1', '2026-12-20'), new FakeReply(404, [], '', self::IP));
        $report = $services->worker->run($this->clock->nowMs());
        self::assertSame(1, $report->buried);
        $letter = $this->gateway->fetchOne('SELECT `last_error` FROM `dead_letters` WHERE `job_id` = ?', [$job]);
        self::assertNotNull($letter);
        self::assertSame('refused: http_404', $letter['last_error']);
    }

    /** A block (403) switches the provider off and puts the job back without counting a failure. */
    public function testBlockDefersAndSwitchesTheProviderOff(): void
    {
        $channel = $this->mappedChannel('c1', 'ref1');
        $services = $this->services(new FakeGuideWriter());
        $job = $this->enqueueDay($channel, self::TODAY);
        $this->transport->script(FakeDayProvider::dayUrl('ref1', self::TODAY), new FakeReply(403, [], 'no', self::IP));
        $report = $services->worker->run($this->clock->nowMs());
        self::assertSame(1, $report->deferred);
        $row = $this->gateway->fetchOne('SELECT `status`, `attempts` FROM `jobs` WHERE `id` = ?', [$job]);
        self::assertNotNull($row);
        self::assertSame('queued', $row['status']);
        self::assertSame(0, (int) $row['attempts']); // the attempt was given back
        self::assertSame(0, (int) $this->gateway->fetchValue('SELECT `is_enabled` FROM `sources` WHERE `id` = ?', [$this->sourceId]));
        // The provider stays off: the next run claims nothing.
        self::assertSame(RunReport::STOP_NO_SOURCES, $services->worker->run($this->clock->nowMs())->stopReason);
    }

    /** A reply the adapter cannot read is retried and counts against the provider's breaker. */
    public function testGarbledReplyIsRetriedAndCountsAgainstTheBreaker(): void
    {
        $channel = $this->mappedChannel('c1', 'ref1');
        $services = $this->services(new FakeGuideWriter());
        $job = $this->enqueueDay($channel, self::TODAY);
        $this->scriptDay('ref1', self::TODAY, "GARBLED\n");
        $report = $services->worker->run($this->clock->nowMs());
        self::assertSame(1, $report->retried);
        self::assertSame('queued', $this->jobStatus($job));
        self::assertSame('garbled', $this->fetchState($channel, self::TODAY)['last_outcome']);
        self::assertSame(1, (int) $this->gateway->fetchValue('SELECT `consecutive_failures` FROM `source_state` WHERE `source_id` = ?', [$this->sourceId]));
    }

    /** A job whose channel mapping was switched off meanwhile is finished without a request. */
    public function testJobForUnmappedChannelIsDone(): void
    {
        $channel = $this->mappedChannel('c1', 'ref1');
        $services = $this->services(new FakeGuideWriter());
        $job = $this->enqueueDay($channel, self::TODAY);
        $this->gateway->update('channel_source_map', ['is_enabled' => 0], ['channel_id' => $channel]);
        $report = $services->worker->run($this->clock->nowMs());
        self::assertSame(1, $report->done);
        self::assertSame('done', $this->jobStatus($job));
        self::assertSame([], $this->transport->requests);
    }

    /** A discovery job records the matching service in the channel's mapping options and creates nothing else. */
    public function testDiscoveryUpdatesTheMapping(): void
    {
        $channel = $this->mappedChannel('c1', 'bearer-1');
        $services = $this->services(new FakeGuideWriter());
        $job = (int) $this->queue->enqueue(new JobSpec(JobSpec::KIND_DISCOVER, $this->sourceId, $channel, null, 100, null), self::NOW)->jobId;
        $this->transport->script(FakeDayProvider::servicesUrl(), new FakeReply(200, ['content-type' => ['text/plain']], "bearer-1|svc-9\nother|svc-3\n", self::IP));
        $report = $services->worker->run($this->clock->nowMs());
        self::assertSame(1, $report->done);
        self::assertSame('done', $this->jobStatus($job));
        $options = $this->gateway->fetchValue('SELECT `options_json` FROM `channel_source_map` WHERE `channel_id` = ?', [$channel]);
        self::assertIsString($options);
        $decoded = json_decode($options, true);
        self::assertIsArray($decoded);
        self::assertSame('svc-9', $decoded['service_ref']);
        self::assertSame('bearer-1', $this->gateway->fetchValue('SELECT `source_channel_ref` FROM `channel_source_map` WHERE `channel_id` = ?', [$channel]));
        self::assertSame(1, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `channel_source_map`'));
    }

    /** The daily gap scan is queued once, after 02:00 UTC plus up to 30 minutes, and the worker runs it. */
    public function testGapScanRunsOncePerDay(): void
    {
        $services = $this->services(new FakeGuideWriter());
        $this->clock->advanceMs(3 * 3600 * 1000); // 03:00 UTC, past the latest start
        $first = $services->worker->run($this->clock->nowMs());
        self::assertTrue($first->gapScanQueued);
        self::assertSame(1, $first->done);
        self::assertSame('done', $this->gateway->fetchValue('SELECT `status` FROM `jobs` WHERE `kind` = ?', [JobSpec::KIND_GAP_SCAN]));
        $second = $services->worker->run($this->clock->nowMs());
        self::assertFalse($second->gapScanQueued);
        self::assertSame(1, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `jobs` WHERE `kind` = ?', [JobSpec::KIND_GAP_SCAN]));
    }

    /** The scan is not queued before its time, and never when no provider may run. */
    public function testGapScanTiming(): void
    {
        $planner = $this->planner(3);
        self::assertFalse($planner->queueGapScanIfDue(self::NOW + 3600, [$this->sourceId])); // 01:00
        self::assertFalse($planner->queueGapScanIfDue(self::NOW + 3 * 3600, [])); // nobody to run it
        self::assertTrue($planner->queueGapScanIfDue(self::NOW + 3 * 3600, [$this->sourceId]));
        self::assertFalse($planner->queueGapScanIfDue(self::NOW + 4 * 3600, [$this->sourceId])); // once a day
        self::assertTrue($planner->queueGapScanIfDue(self::NOW + 86400 + 3 * 3600, [$this->sourceId])); // next day
    }

    // ---- the planner --------------------------------------------------------------------------------------------

    /** A new mapping gets today and tomorrow at once and the later days spread over the provider's 01:00 to 06:00. */
    public function testPlannerFirstPlan(): void
    {
        $channel = $this->mappedChannel('c1', 'ref1');
        $planner = $this->planner(3);
        self::assertSame(4, $planner->planIfDue(self::NOW, [$this->sourceId]));
        $rows = $this->gateway->fetchAll('SELECT `target_day`, `next_try_at`, `priority` FROM `jobs` WHERE `channel_id` = ? ORDER BY `target_day`', [$channel]);
        self::assertCount(4, $rows);
        self::assertSame(['2026-12-21', '2026-12-22', '2026-12-23', '2026-12-24'], array_map(static fn (array $row): string => (string) $row['target_day'], $rows));
        self::assertSame(self::NOW, (int) $rows[0]['next_try_at']);
        self::assertSame(self::NOW, (int) $rows[1]['next_try_at']);
        foreach ([2, 3] as $index) {
            self::assertGreaterThanOrEqual(self::NOW + 3600, (int) $rows[$index]['next_try_at']); // 01:00
            self::assertLessThan(self::NOW + 6 * 3600, (int) $rows[$index]['next_try_at']); // 06:00
        }
        foreach ($rows as $row) {
            self::assertSame(JobSpec::PRIORITY_PLANNER, (int) $row['priority']);
        }
        // The gate holds for 15 minutes, and open jobs are never queued twice.
        self::assertSame(0, $planner->planIfDue(self::NOW + 60, [$this->sourceId]));
        self::assertSame(0, $planner->planIfDue(self::NOW + 901, [$this->sourceId]));
        self::assertSame(4, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `jobs`'));
    }

    /** Each day is due again after its own rhythm, and yesterday gets one correction. */
    public function testPlannerRhythm(): void
    {
        $channel = $this->mappedChannel('c1', 'ref1');
        $state = new FetchStateStore($this->gateway);
        $hours = 3600;
        $state->recordOutcome($this->sourceId, $channel, '2026-12-21', 'ok', true, null, self::NOW - 3 * $hours); // today: 3 h ago, not due
        $state->recordOutcome($this->sourceId, $channel, '2026-12-22', 'ok', true, null, self::NOW - 7 * $hours); // tomorrow: 7 h ago, due
        $state->recordOutcome($this->sourceId, $channel, '2026-12-23', 'ok', true, null, self::NOW - 10 * $hours); // day 2: 10 h ago, not due
        $state->recordOutcome($this->sourceId, $channel, '2026-12-24', 'ok', true, null, self::NOW - 25 * $hours); // day 3: 25 h ago, due
        $state->recordOutcome($this->sourceId, $channel, '2026-12-20', 'ok', true, null, self::NOW - 20 * $hours); // yesterday, read before it ended: one correction
        $planner = $this->planner(3);
        self::assertSame(3, $planner->planIfDue(self::NOW, [$this->sourceId]));
        $days = $this->gateway->fetchAll('SELECT `target_day` FROM `jobs` ORDER BY `target_day`');
        self::assertSame(['2026-12-20', '2026-12-22', '2026-12-24'], array_map(static fn (array $row): string => (string) $row['target_day'], $days));
    }

    /** A day read after it ended is not corrected again; a failed day waits an hour; a day with an open dead letter is left alone. */
    public function testPlannerLeavesAlone(): void
    {
        $channel = $this->mappedChannel('c1', 'ref1');
        $now = self::NOW + 7200; // 02:00, long after yesterday ended
        $state = new FetchStateStore($this->gateway);
        $state->recordOutcome($this->sourceId, $channel, '2026-12-20', 'ok', true, null, self::NOW + 600); // yesterday, read after it ended
        $state->recordOutcome($this->sourceId, $channel, '2026-12-22', 'garbled', false, null, $now - 600); // failed ten minutes ago
        // An open dead letter for today.
        $this->queue->enqueue(new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, $channel, '2026-12-21', 100, null), $now);
        $claimed = $this->queue->claimNext([$this->sourceId], 'w', $now, 70);
        self::assertNotNull($claimed);
        $this->queue->bury($claimed, 'held_for_review', $now);
        $planner = $this->planner(1);
        self::assertSame(0, $planner->planIfDue($now, [$this->sourceId]));
        // An hour later the failed day is planned again; the parked day still is not.
        self::assertSame(1, $planner->planIfDue($now + 4000, [$this->sourceId]));
        self::assertSame('2026-12-22', $this->gateway->fetchValue('SELECT `target_day` FROM `jobs` WHERE `status` = ?', ['queued']));
    }

    /** Nothing is planned for a provider that is not in the allowed list, or for an empty list. */
    public function testPlannerNeedsAllowedProviders(): void
    {
        $this->mappedChannel('c1', 'ref1');
        $planner = $this->planner(3);
        self::assertSame(0, $planner->planIfDue(self::NOW, []));
        self::assertSame(0, $planner->planIfDue(self::NOW, [$this->sourceId + 100]));
        self::assertSame(0, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `jobs`'));
    }

    // ---- the queue's "not before" time --------------------------------------------------------------------------

    /** A job added with a "not before" time is not claimed earlier; an earlier time or an open job changes nothing. */
    public function testEnqueueNotBefore(): void
    {
        $spec = new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, null, '2026-12-25', 100, null);
        $added = $this->queue->enqueue($spec, self::NOW, self::NOW + 500);
        self::assertNotNull($added->jobId);
        self::assertNull($this->queue->claimNext([$this->sourceId], 'w', self::NOW + 499, 70));
        $job = $this->queue->claimNext([$this->sourceId], 'w', self::NOW + 500, 70);
        self::assertNotNull($job);
        self::assertSame($added->jobId, $job->id);
        $early = $this->queue->enqueue(new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, null, '2026-12-26', 100, null), self::NOW, self::NOW - 1000);
        self::assertSame(self::NOW, $this->queue->find((int) $early->jobId)?->nextTryAt);
        // An open job keeps its own time.
        $again = $this->queue->enqueue(new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, null, '2026-12-26', 100, null), self::NOW, self::NOW + 9000);
        self::assertSame($early->jobId, $again->jobId);
        self::assertSame(self::NOW, $this->queue->find((int) $early->jobId)?->nextTryAt);
    }

    // ---- the factory and the command line -----------------------------------------------------------------------

    /** The collector refuses to start with the example contact details or with none. */
    public function testFactoryRefusesPlaceholders(): void
    {
        $config = ['contact_url' => 'https://example.org/epg-bot', 'contact_mailbox' => 'epg-bot@example.org', 'register_path' => $this->writeRegister(true)];
        try {
            (new CollectorFactory($this->gateway, $config, $this->folder))->build();
            self::fail('The example contact details were accepted.');
        } catch (InvalidArgumentException) {
            // expected
        }
        $this->expectException(InvalidArgumentException::class);
        (new CollectorFactory($this->gateway, ['register_path' => $this->writeRegister(true)], $this->folder))->build();
    }

    /** "Run now" queues one urgent job, writes one audit row and obeys the hourly limit. */
    public function testEnqueueCommand(): void
    {
        $channel = $this->mappedChannel('c1', 'ref1');
        $services = $this->services(new FakeGuideWriter());
        $out = $this->stream();
        $command = new CollectorCommand($services, $out);
        $code = $command->execute(CollectorArguments::parse(['enqueue', '--source=prov-a', '--channel=c1', '--day=2026-12-22', '--by=Alex']));
        self::assertSame(CollectorCommand::EXIT_OK, $code);
        self::assertStringContainsString('added: job ', $this->read($out));
        $row = $this->gateway->fetchOne('SELECT `priority`, `channel_id`, `target_day` FROM `jobs`');
        self::assertNotNull($row);
        self::assertSame(JobSpec::PRIORITY_RUN_NOW, (int) $row['priority']);
        self::assertSame($channel, (int) $row['channel_id']);
        $audit = $this->gateway->fetchOne('SELECT `actor_label`, `action` FROM `audit_log` WHERE `action` = ?', ['collector.run_now']);
        self::assertNotNull($audit);
        self::assertSame('Alex', $audit['actor_label']);
        // The same job again is already queued.
        $out2 = $this->stream();
        self::assertSame(CollectorCommand::EXIT_OK, (new CollectorCommand($services, $out2))->execute(CollectorArguments::parse(['enqueue', '--source=prov-a', '--channel=c1', '--day=2026-12-22'])));
        self::assertStringContainsString('already_queued', $this->read($out2));
        // The hourly limit.
        $this->settings->set('collector.run_now_per_hour', 1, 'test');
        $out3 = $this->stream();
        self::assertSame(CollectorCommand::EXIT_PROBLEM, (new CollectorCommand($services, $out3))->execute(CollectorArguments::parse(['enqueue', '--source=prov-a', '--channel=c1', '--day=2026-12-23'])));
        self::assertStringContainsString('run_now_limit', $this->read($out3));
        // Unknown names and incomplete jobs are refused, not queued.
        $out4 = $this->stream();
        self::assertSame(CollectorCommand::EXIT_PROBLEM, (new CollectorCommand($services, $out4))->execute(CollectorArguments::parse(['enqueue', '--source=nope', '--kind=gap_scan'])));
        $out5 = $this->stream();
        self::assertSame(CollectorCommand::EXIT_PROBLEM, (new CollectorCommand($services, $out5))->execute(CollectorArguments::parse(['enqueue', '--source=prov-a', '--channel=nope', '--day=2026-12-23'])));
        // A gap scan needs no channel and no day.
        $out6 = $this->stream();
        self::assertSame(CollectorCommand::EXIT_PROBLEM, (new CollectorCommand($services, $out6))->execute(CollectorArguments::parse(['enqueue', '--source=prov-a', '--kind=gap_scan'])));
        self::assertStringContainsString('run_now_limit', $this->read($out6)); // still over the hourly limit
    }

    /** `run --quiet` prints nothing when all is well; a plain `run` prints one summary line; `status` lists the providers. */
    public function testRunAndStatusCommands(): void
    {
        $services = $this->services(new FakeGuideWriter());
        $quiet = $this->stream();
        self::assertSame(CollectorCommand::EXIT_OK, (new CollectorCommand($services, $quiet))->execute(CollectorArguments::parse(['run', '--quiet'])));
        self::assertSame('', $this->read($quiet));
        $plain = $this->stream();
        self::assertSame(CollectorCommand::EXIT_OK, (new CollectorCommand($services, $plain))->execute(CollectorArguments::parse(['run'])));
        self::assertStringStartsWith('collector run: ended=no_jobs claimed=0', $this->read($plain));
        $status = $this->stream();
        self::assertSame(CollectorCommand::EXIT_OK, (new CollectorCommand($services, $status))->execute(CollectorArguments::parse(['status'])));
        $text = $this->read($status);
        self::assertStringContainsString('prov-a: ready', $text);
        self::assertStringContainsString('Dead letters waiting for a person: 0', $text);
        // An unsigned provider shows why it may not run.
        $unsigned = $this->services(new FakeGuideWriter(), false);
        $out = $this->stream();
        (new CollectorCommand($unsigned, $out))->execute(CollectorArguments::parse(['status']));
        self::assertStringContainsString('prov-a: not_signed_off', $this->read($out));
    }

    /** A command that fails reports the class name only, never the message. */
    public function testFailureNeverPrintsTheMessage(): void
    {
        $services = $this->services(new FakeGuideWriter());
        $out = $this->stream();
        $logged = [];
        $logger = static function (string $line) use (&$logged): void {
            $logged[] = $line;
        };
        $code = (new CollectorCommand($services, $out, $logger))->execute(CollectorArguments::parse(['replay', '--snapshot=999']));
        self::assertSame(CollectorCommand::EXIT_PROBLEM, $code);
        self::assertSame("FAILED: SnapshotMissing\n", $this->read($out));
        self::assertCount(1, $logged); // the detail goes to the log, not to the screen
        self::assertStringContainsString('SnapshotMissing', $logged[0]);
    }

    /** A failure whose message quotes a provider address with a key never reaches the log with the key. */
    public function testFailureLogNeverHoldsASecretFromTheMessage(): void
    {
        $built = $this->services(new FakeGuideWriter());
        $throwing = new class implements MilliClock {
            public function nowMs(): int
            {
                throw new RuntimeException('GET https://user:pw12345@api.example.invalid/day?apikey=SECRET123&day=2026-12-22#frag failed, token=SECRET123');
            }

            public function now(): int
            {
                return 0;
            }
        };
        $services = new CollectorServices($built->gateway, $built->worker, $built->queue, $built->catalog, $built->allowed, $built->replayer, $throwing);
        $out = $this->stream();
        $logged = [];
        $logger = static function (string $line) use (&$logged): void {
            $logged[] = $line;
        };
        $code = (new CollectorCommand($services, $out, $logger, new Redactor(['SECRET123'])))->execute(CollectorArguments::parse(['run']));
        self::assertSame(CollectorCommand::EXIT_PROBLEM, $code);
        self::assertCount(1, $logged);
        self::assertStringNotContainsString('SECRET123', $logged[0]);
        self::assertStringNotContainsString('pw12345', $logged[0]);
        self::assertStringContainsString('RuntimeException', $logged[0]);
        self::assertStringNotContainsString('SECRET123', $this->read($out));
    }

    /** Even with no known secrets, an address in a message loses its query and user info. */
    public function testFailureLogDropsAddressQueriesWithoutKnownSecrets(): void
    {
        $built = $this->services(new FakeGuideWriter());
        $throwing = new class implements MilliClock {
            public function nowMs(): int
            {
                throw new RuntimeException('failed: https://api.example.invalid/day?apikey=SECRET123');
            }

            public function now(): int
            {
                return 0;
            }
        };
        $services = new CollectorServices($built->gateway, $built->worker, $built->queue, $built->catalog, $built->allowed, $built->replayer, $throwing);
        $logged = [];
        $logger = static function (string $line) use (&$logged): void {
            $logged[] = $line;
        };
        (new CollectorCommand($services, $this->stream(), $logger))->execute(CollectorArguments::parse(['run']));
        self::assertCount(1, $logged);
        self::assertStringNotContainsString('SECRET123', $logged[0]);
        self::assertStringContainsString('https://api.example.invalid/day', $logged[0]);
    }

    // ---- dead-letters command (issue #100) ----------------------------------------------------------------------

    /** `dead-letters list` shows the open ones, `discard` closes one, `requeue` makes a fresh job, and each is final. */
    public function testDeadLettersListRequeueAndDiscard(): void
    {
        $services = $this->services(new FakeGuideWriter());
        $first = $this->buryOne('2026-12-01', 'first failure');
        $second = $this->buryOne('2026-12-02', 'second failure');
        $out = $this->stream();
        self::assertSame(CollectorCommand::EXIT_OK, (new CollectorCommand($services, $out))->execute(CollectorArguments::parse(['dead-letters', 'list'])));
        $text = $this->read($out);
        self::assertStringContainsString((string) $first . ' | fetch_day | ' . $this->sourceId, $text);
        self::assertStringContainsString('2026-12-01', $text);
        self::assertStringContainsString('first failure', $text);
        self::assertStringContainsString('second failure', $text);
        // Paging: a page of one says where the next one starts.
        $page = $this->stream();
        (new CollectorCommand($services, $page))->execute(CollectorArguments::parse(['dead-letters', 'list', '--limit=1']));
        $pageText = $this->read($page);
        self::assertStringContainsString('first failure', $pageText);
        self::assertStringNotContainsString('second failure', $pageText);
        self::assertStringContainsString('--after=' . $first, $pageText);
        // Discard closes the first one and queues nothing.
        $discard = $this->stream();
        self::assertSame(CollectorCommand::EXIT_OK, (new CollectorCommand($services, $discard))->execute(CollectorArguments::parse(['dead-letters', 'discard', (string) $first, '--by=Alex'])));
        self::assertStringContainsString('discarded: dead letter ' . $first, $this->read($discard));
        $row = $this->gateway->fetchOne('SELECT `resolution`, `resolved_by` FROM `dead_letters` WHERE `id` = ?', [$first]);
        self::assertNotNull($row);
        self::assertSame('discarded', $row['resolution']);
        self::assertSame('Alex', $row['resolved_by']);
        self::assertSame(0, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `jobs` WHERE `status` = ?', ['queued']));
        // A second discard of the same one is refused, and changes nothing.
        $again = $this->stream();
        self::assertSame(CollectorCommand::EXIT_PROBLEM, (new CollectorCommand($services, $again))->execute(CollectorArguments::parse(['dead-letters', 'discard', (string) $first])));
        self::assertStringContainsString('REFUSED', $this->read($again));
        // Requeue makes a new queued job and resolves the letter.
        $requeue = $this->stream();
        self::assertSame(CollectorCommand::EXIT_OK, (new CollectorCommand($services, $requeue))->execute(CollectorArguments::parse(['dead-letters', 'requeue', (string) $second])));
        self::assertStringContainsString('requeued: dead letter ' . $second . ' is now job ', $this->read($requeue));
        self::assertSame(1, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `jobs` WHERE `status` = ? AND `target_day` = ? AND `attempts` = ?', ['queued', '2026-12-02', 0]));
        self::assertSame('requeued', $this->gateway->fetchValue('SELECT `resolution` FROM `dead_letters` WHERE `id` = ?', [$second]));
        self::assertSame('collector-cli', $this->gateway->fetchValue('SELECT `resolved_by` FROM `dead_letters` WHERE `id` = ?', [$second]));
        // Nothing is open any more.
        $empty = $this->stream();
        (new CollectorCommand($services, $empty))->execute(CollectorArguments::parse(['dead-letters', 'list']));
        self::assertStringContainsString('No dead letters are waiting.', $this->read($empty));
        // An id that does not exist is refused.
        $missing = $this->stream();
        self::assertSame(CollectorCommand::EXIT_PROBLEM, (new CollectorCommand($services, $missing))->execute(CollectorArguments::parse(['dead-letters', 'requeue', '99999'])));
    }

    /** The list prints only shortened text with secrets hidden, even when an old row was stored unredacted. */
    public function testDeadLetterListShowsOnlyRedactedShortText(): void
    {
        $services = $this->services(new FakeGuideWriter());
        $raw = "boom\r\nGET https://user:pw777@feed.test.invalid/day?apikey=LISTKEY55&x=1#frag " . str_repeat('long text ', 60);
        $this->buryOne('2026-12-03', $raw);
        $out = $this->stream();
        (new CollectorCommand($services, $out))->execute(CollectorArguments::parse(['dead-letters', 'list']));
        $text = $this->read($out);
        self::assertStringNotContainsString('LISTKEY55', $text);
        self::assertStringNotContainsString('pw777', $text);
        self::assertStringContainsString('feed.test.invalid/day?' . Redactor::MASK, $text);
        self::assertStringNotContainsString("\r", $text);
        // One header line plus one row: the error text did not add lines, and it was cut to 120 characters.
        self::assertCount(2, explode("\n", trim($text)));
        $row = explode(' | ', trim(explode("\n", trim($text))[1]));
        self::assertLessThanOrEqual(120, mb_strlen($row[7], 'UTF-8'));
    }

    /** A requeue is refused, and changes nothing, while the provider's queue is full. */
    public function testDeadLetterRequeueRefusedWhenTheQueueIsFull(): void
    {
        $services = $this->services(new FakeGuideWriter());
        $letter = $this->buryOne('2026-12-04', 'failed');
        $this->settings->set('collector.max_queued_per_source', 1, 'test');
        $this->queue->enqueue(new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, null, '2026-12-05', 100, null), self::NOW);
        $out = $this->stream();
        self::assertSame(CollectorCommand::EXIT_PROBLEM, (new CollectorCommand($services, $out))->execute(CollectorArguments::parse(['dead-letters', 'requeue', (string) $letter])));
        self::assertStringContainsString('queue_cap', $this->read($out));
        self::assertNull($this->gateway->fetchValue('SELECT `resolved_at` FROM `dead_letters` WHERE `id` = ?', [$letter]));
        self::assertSame(1, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `jobs` WHERE `status` = ?', ['queued']));
    }

    // ---- secrets never reach the database (issues #102 and #103) -------------------------------------------------

    /** A secret address in an exception, a bury, a retry or a deferral never reaches `jobs` or `dead_letters`. */
    public function testWorkerErrorTextNeverHoldsASecretAddress(): void
    {
        $this->settings->set('collector.max_attempts', 1, 'test');
        $secretText = 'GET https://user:pw5555@feed.test.invalid/day?apikey=DBKEY123&day=1#frag failed';
        $throwing = new class ($secretText) implements JobHandler {
            public function __construct(private readonly string $text)
            {
            }

            public function handle(Job $job, int $deadlineMs): JobResult
            {
                throw new RuntimeException($this->text);
            }
        };
        $burying = new class ($secretText) implements JobHandler {
            public function __construct(private readonly string $text)
            {
            }

            public function handle(Job $job, int $deadlineMs): JobResult
            {
                return JobResult::bury($this->text);
            }
        };
        $retrying = new class ($secretText) implements JobHandler {
            public function __construct(private readonly string $text)
            {
            }

            public function handle(Job $job, int $deadlineMs): JobResult
            {
                return JobResult::retryLater($this->text);
            }
        };
        $deferring = new class ($secretText) implements JobHandler {
            public function __construct(private readonly string $text)
            {
            }

            public function handle(Job $job, int $deadlineMs): JobResult
            {
                return JobResult::defer($this->text, 1797811200 + 600);
            }
        };
        $kinds = [$throwing, $burying, $retrying, $deferring];
        $day = 1;
        foreach ($kinds as $handler) {
            $this->queue->enqueue(new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, null, '2026-12-1' . $day, 100, null), self::NOW);
            $this->manualWorker([JobSpec::KIND_FETCH_DAY => $handler])->run($this->clock->nowMs());
            $day++;
        }
        $texts = [];
        foreach ($this->gateway->fetchAll('SELECT `last_error` FROM `jobs`') as $row) {
            $texts[] = (string) $row['last_error'];
        }
        foreach ($this->gateway->fetchAll('SELECT `last_error` FROM `dead_letters`') as $row) {
            $texts[] = (string) $row['last_error'];
        }
        self::assertGreaterThanOrEqual(5, count($texts)); // four jobs and at least one dead letter
        foreach ($texts as $text) {
            self::assertStringNotContainsString('DBKEY123', $text);
            self::assertStringNotContainsString('pw5555', $text);
            self::assertStringNotContainsString('frag', $text);
        }
        self::assertStringContainsString('feed.test.invalid/day?' . Redactor::MASK, implode("\n", $texts));
    }

    /** A message quoted by an adapter reaches neither the job's error text nor the dead letter with its key (whole run). */
    public function testAdapterMessageSecretNeverReachesTheDatabase(): void
    {
        $channel = $this->mappedChannel('c1', 'ref1');
        $services = $this->services(new FakeGuideWriter());
        $job = $this->enqueueDay($channel, self::TODAY);
        $this->scriptDay('ref1', self::TODAY, "LEAKY\n");
        $services->worker->run($this->clock->nowMs());
        $error = (string) $this->gateway->fetchValue('SELECT `last_error` FROM `jobs` WHERE `id` = ?', [$job]);
        self::assertStringContainsString('garbled reply', $error);
        self::assertStringNotContainsString('LEAKKEY99', $error);
        self::assertStringNotContainsString('pw9secret', $error);
    }

    /** The shared day ingestor hides secrets in an adapter's message before it throws (it does not rely on the worker). */
    public function testDayIngestorRedactsTheAdapterMessage(): void
    {
        $ingestor = new DayIngestor(new ParsedDayValidator(new FieldCatalog()), new FakeGuideWriter(), $this->gateway, $this->settings, new Redactor(['plainsecret1']));
        $channel = $this->mappedChannel('c1', 'ref1');
        try {
            $ingestor->ingest(new FakeDayProvider('prov-a', 0), $this->sourceId, new ChannelMapping($channel, 'c1', 'ref1'), self::TODAY, new FetchedBodies(['day' => "LEAKY\n"]), null, self::NOW);
            self::fail('The leaky adapter message should have been refused.');
        } catch (ParsedDayInvalid $invalid) {
            self::assertStringNotContainsString('LEAKKEY99', $invalid->getMessage());
            self::assertStringNotContainsString('pw9secret', $invalid->getMessage());
            self::assertStringContainsString(FakeDayProvider::HOST . '/day?' . Redactor::MASK, $invalid->getMessage());
        }
    }

    /** A credential value the source holds is masked in the command-line failure log even with no address around it. */
    public function testBareCredentialValueIsMaskedInTheCliErrorLog(): void
    {
        $source = new ArrayCredentialSource(['provider_api_key' => 'bare-secret-value-77']);
        $built = $this->servicesWithCredentials($source);
        self::assertNotNull($built->redactor);
        $throwing = new class implements MilliClock {
            public function nowMs(): int
            {
                throw new RuntimeException('provider said: invalid key bare-secret-value-77 (no address here)');
            }

            public function now(): int
            {
                return 0;
            }
        };
        $services = new CollectorServices($built->gateway, $built->worker, $built->queue, $built->catalog, $built->allowed, $built->replayer, $throwing, $built->redactor);
        $logged = [];
        $logger = static function (string $line) use (&$logged): void {
            $logged[] = $line;
        };
        // No redactor is passed to the command: it takes the one the factory built from the credential source.
        $out = $this->stream();
        $code = (new CollectorCommand($services, $out, $logger))->execute(CollectorArguments::parse(['run']));
        self::assertSame(CollectorCommand::EXIT_PROBLEM, $code);
        self::assertCount(1, $logged);
        self::assertStringNotContainsString('bare-secret-value-77', $logged[0]);
        self::assertStringContainsString(Redactor::MASK, $logged[0]);
        self::assertStringNotContainsString('bare-secret-value-77', $this->read($out));
        // Control: the empty source (the default until the secrets store exists) knows no value, so nothing is masked.
        self::assertSame([], (new NoCredentials())->knownSecretValues());
        self::assertSame(['bare-secret-value-77'], $source->knownSecretValues());
    }

    /** The redactor built from the credential source masks a bare value in the error text the worker stores. */
    public function testBareCredentialValueIsMaskedInStoredErrors(): void
    {
        $built = $this->servicesWithCredentials(new ArrayCredentialSource(['provider_api_key' => 'bare-secret-value-77']));
        $handler = new class implements JobHandler {
            public function handle(Job $job, int $deadlineMs): JobResult
            {
                throw new RuntimeException('provider said: invalid key bare-secret-value-77');
            }
        };
        $worker = $this->manualWorker([JobSpec::KIND_FETCH_DAY => $handler], $built->redactor);
        $job = (int) $this->queue->enqueue(new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, null, '2026-12-01', 100, null), self::NOW)->jobId;
        $worker->run($this->clock->nowMs());
        $error = (string) $this->gateway->fetchValue('SELECT `last_error` FROM `jobs` WHERE `id` = ?', [$job]);
        self::assertStringContainsString('invalid key ' . Redactor::MASK, $error);
        self::assertStringNotContainsString('bare-secret-value-77', $error);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /**
     * @return JobHandler A handler that finishes every job.
     */
    private function doneHandler(): JobHandler
    {
        return new class implements JobHandler {
            public function handle(Job $job, int $deadlineMs): JobResult
            {
                return JobResult::done();
            }
        };
    }

    /**
     * Builds the whole collector from the factory, over the fakes.
     *
     * @param GuideWriter|null $writer    A fake writer, or null for the real merge engine.
     * @param bool             $signedOff Whether the register shows the provider as signed off.
     * @return CollectorServices The built parts.
     */
    private function services(?GuideWriter $writer, bool $signedOff = true): CollectorServices
    {
        $config = [
            'contact_url' => 'https://guide-team.org/bot',
            'contact_mailbox' => 'epg@guide-team.org',
            'register_path' => $this->writeRegister($signedOff),
            'snapshot_root' => $this->folder . DIRECTORY_SEPARATOR . 'snap',
            'disabled_providers_file' => $this->folder . DIRECTORY_SEPARATOR . 'disabled-providers.txt',
        ];
        return (new CollectorFactory(
            $this->gateway,
            $config,
            $this->folder,
            $this->transport,
            new FakeResolver([FakeDayProvider::HOST => [self::IP]]),
            $this->clock,
            $this->sleeper,
            new Randomizer(new Mt19937(11)),
            null,
            null,
            $writer,
            [new FakeDayProvider('prov-a', 0)], // today only, so the planner adds nothing a test did not script
            0,
            'test-worker'
        ))->build();
    }

    /**
     * Queues a day job, claims it and buries it with the given text, so a dead letter exists.
     *
     * @param string $day   The schedule day.
     * @param string $error The raw error text to bury it with.
     * @return int The dead-letter id.
     */
    private function buryOne(string $day, string $error): int
    {
        $this->queue->enqueue(new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, null, $day, 100, null), self::NOW);
        $job = $this->queue->claimNext([$this->sourceId], 'bury-worker', self::NOW, 60);
        self::assertNotNull($job);
        return $this->queue->bury($job, $error, self::NOW);
    }

    /**
     * Same as services() but with a credential source that holds secret values.
     *
     * @param ArrayCredentialSource $credentials The made-up credentials.
     * @return CollectorServices The built parts.
     */
    private function servicesWithCredentials(ArrayCredentialSource $credentials): CollectorServices
    {
        $config = [
            'contact_url' => 'https://guide-team.org/bot',
            'contact_mailbox' => 'epg@guide-team.org',
            'register_path' => $this->writeRegister(true),
            'snapshot_root' => $this->folder . DIRECTORY_SEPARATOR . 'snap',
            'disabled_providers_file' => $this->folder . DIRECTORY_SEPARATOR . 'disabled-providers.txt',
        ];
        return (new CollectorFactory(
            $this->gateway,
            $config,
            $this->folder,
            $this->transport,
            new FakeResolver([FakeDayProvider::HOST => [self::IP]]),
            $this->clock,
            $this->sleeper,
            new Randomizer(new Mt19937(11)),
            $credentials,
            null,
            new FakeGuideWriter(),
            [new FakeDayProvider('prov-a', 0)],
            0,
            'test-worker'
        ))->build();
    }

    /**
     * Builds a worker by hand, so a test can give it its own handlers.
     *
     * @param array<string, JobHandler> $handlers Handlers by job kind.
     * @param Redactor|null             $redactor The secret hider, or null for one that knows no value.
     * @return Worker The worker, with no start-up wait.
     */
    private function manualWorker(array $handlers, ?Redactor $redactor = null): Worker
    {
        if ($redactor === null) {
            $redactor = new Redactor();
        }
        $catalog = $this->catalog();
        $state = new SourceStateStore($this->gateway, $this->clock);
        $bucket = new TokenBucket($this->gateway, $state);
        $allowed = new AllowedSources(
            $this->gateway,
            $catalog,
            new ProviderSwitch($this->gateway, $this->folder . DIRECTORY_SEPARATOR . 'disabled-providers.txt', $catalog->signedOffCodes()),
            new CircuitBreaker($this->gateway, $state, $this->clock),
            new SourceThrottle($state, $bucket)
        );
        $random = new Randomizer(new Mt19937(3));
        $lock = new WorkerLock($this->gateway);
        return new Worker(
            $this->queue,
            $lock,
            $allowed,
            $this->planner(0),
            new SnapshotStore($this->gateway, $this->clock, $this->settings, new Redactor(), $this->folder . DIRECTORY_SEPARATOR . 'snap'),
            $this->settings,
            $this->clock,
            $this->sleeper,
            $random,
            $redactor,
            $handlers,
            'test-worker',
            0
        );
    }

    /**
     * @param int $maxDaysAhead How far ahead the fake adapter publishes.
     * @return RefreshPlanner A planner over the fake adapter.
     */
    private function planner(int $maxDaysAhead): RefreshPlanner
    {
        return new RefreshPlanner(
            $this->gateway,
            $this->queue,
            $this->settings,
            new ProviderRegistry([new FakeDayProvider('prov-a', $maxDaysAhead)]),
            $this->catalog(),
            new FetchStateStore($this->gateway),
            new WorkerLock($this->gateway),
            new Randomizer(new Mt19937(5))
        );
    }

    /**
     * @return ProviderCatalog The catalog with the signed-off test provider.
     */
    private function catalog(): ProviderCatalog
    {
        return ProviderCatalog::fromRegister($this->register(true), ['prov-a' => $this->sourceId], ['prov-a']);
    }

    /**
     * @param bool $signedOff Whether the entry is signed off.
     * @return array{sources: list<array<string, mixed>>} The decoded register.
     */
    private function register(bool $signedOff): array
    {
        $entry = [
            'id' => 'prov-a',
            'name' => 'Made-up provider',
            'tier' => 2,
            'signed_off' => $signedOff,
            'signed_off_by' => null,
            'signed_off_on' => null,
            'enabled' => $signedOff,
            'source_doc' => 'docs/sources/prov-a.md',
            'terms_url' => 'https://feed.test.invalid/terms',
            'hosts' => [FakeDayProvider::HOST],
            'http_hosts' => null,
            'auth_hosts' => null,
            'min_gap_ms' => null,
            'daily_budget' => 1000,
            'max_bytes' => null,
            'redact_params' => ['apikey'],
        ];
        if ($signedOff) {
            $entry['signed_off_by'] = 'Made Up';
            $entry['signed_off_on'] = '2026-12-01';
        }
        return ['sources' => [$entry]];
    }

    /**
     * @param bool $signedOff Whether the entry is signed off.
     * @return string The path of the register file written for the test.
     */
    private function writeRegister(bool $signedOff): string
    {
        $path = $this->folder . DIRECTORY_SEPARATOR . 'register.json';
        file_put_contents($path, json_encode($this->register($signedOff), JSON_THROW_ON_ERROR));
        return $path;
    }

    /**
     * @param string $code Made-up channel code.
     * @param string $ref  The provider's reference for it.
     * @return int The channel id, mapped to the test provider.
     */
    private function mappedChannel(string $code, string $ref): int
    {
        $clock = new FixedClock(self::NOW);
        $channel = (new ChannelRepository($this->gateway, $clock))->create($code, 'Made-up channel ' . $code, 'tv', 'Europe/London', $this->manualId);
        (new ChannelSourceMapRepository($this->gateway, $clock))->set($channel, $this->sourceId, $ref, null, null, true);
        return $channel;
    }

    /**
     * @param int    $channel The channel.
     * @param string $day     The schedule day.
     * @return int The job id (new or already open).
     */
    private function enqueueDay(int $channel, string $day): int
    {
        $result = $this->queue->enqueue(new JobSpec(JobSpec::KIND_FETCH_DAY, $this->sourceId, $channel, $day, 100, null), $this->clock->now());
        self::assertNotNull($result->jobId);
        return $result->jobId;
    }

    /**
     * @param string $ref  The provider's channel reference.
     * @param string $day  The schedule day.
     * @param string $body The reply body.
     */
    private function scriptDay(string $ref, string $day, string $body): void
    {
        $this->transport->script(FakeDayProvider::dayUrl($ref, $day), new FakeReply(200, ['content-type' => ['text/plain']], $body, self::IP));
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
     * @return array{last_attempt_at: int|null, last_success_at: int|null, last_outcome: string|null, last_snapshot_id: int|null} The fetch state.
     */
    private function fetchState(int $channel, string $day): array
    {
        $row = (new FetchStateStore($this->gateway))->find($this->sourceId, $channel, $day);
        self::assertNotNull($row, 'a fetch_state row exists');
        return $row;
    }

    /**
     * @return int How many airings the test provider lists and has not withdrawn.
     */
    private function listedAirings(): int
    {
        return (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `airing_sources` WHERE `source_id` = ? AND `is_withdrawn` = ?', [$this->sourceId, 0]);
    }

    /**
     * @return array<int, string> Content hash of each resolved airing, by airing id.
     */
    private function contentHashes(): array
    {
        $hashes = [];
        foreach ($this->gateway->fetchAll('SELECT `airing_id`, `content_hash` FROM `resolved_airings` ORDER BY `airing_id`') as $row) {
            $hashes[(int) $row['airing_id']] = (string) $row['content_hash'];
        }
        return $hashes;
    }

    /**
     * @return resource A memory stream to capture output.
     */
    private function stream()
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        return $stream;
    }

    /**
     * @param resource $stream A stream from stream().
     * @return string Everything written to it.
     */
    private function read($stream): string
    {
        rewind($stream);
        return (string) stream_get_contents($stream);
    }
}
