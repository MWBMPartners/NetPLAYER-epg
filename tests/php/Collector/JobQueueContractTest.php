<?php
/**
 * Proves the job queue, the dead-letter repository and the worker lock on every engine (collector design
 * section 2, step 8). Runs migrations 0001 to 0009 from `_sql/migrations/`.
 *
 * A subclass supplies an empty database for one engine. Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Collector\DeadLetterNotOpen;
use NetPlayerEpg\Collector\DeadLetterRepository;
use NetPlayerEpg\Collector\EnqueueOutcome;
use NetPlayerEpg\Collector\EnqueueResult;
use NetPlayerEpg\Collector\Job;
use NetPlayerEpg\Collector\JobQueue;
use NetPlayerEpg\Collector\JobSpec;
use NetPlayerEpg\Collector\LostJobClaim;
use NetPlayerEpg\Collector\RequeueRefused;
use NetPlayerEpg\Collector\WorkerLock;
use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Exception\DatabaseException;
use NetPlayerEpg\Database\Migration\MigrationRunner;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\SettingsRepository;
use NetPlayerEpg\Epg\ChannelRepository;
use NetPlayerEpg\Tests\Database\FixedClock;
use PHPUnit\Framework\TestCase;

/**
 * Shared queue, dead-letter and lock tests. Abstract, so PHPUnit does not run it directly.
 */
abstract class JobQueueContractTest extends TestCase
{
    /** The frozen time everything is written at. */
    protected const NOW = 1797811200;

    /** @var DatabaseGateway The database under test. */
    protected DatabaseGateway $gateway;

    /** @var string A throw-away folder for the runner's lock file. */
    private string $folder = '';

    /** @var JobQueue The queue under test. */
    private JobQueue $queue;

    /** @var DeadLetterRepository The dead-letter repository under test. */
    private DeadLetterRepository $letters;

    /** @var WorkerLock The lock under test. */
    private WorkerLock $lock;

    /** @var SettingsRepository Settings, so tests can change a limit. */
    private SettingsRepository $settings;

    /** @var int A made-up provider. */
    private int $sourceA = 0;

    /** @var int A second made-up provider. */
    private int $sourceB = 0;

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
        $this->gateway = $this->createGateway(new SchemaCatalog($schema), new FixedClock(self::NOW));
        $this->dropEverything($this->gateway); // clean slate even after an aborted run
        $this->folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'npe-queue-' . bin2hex(random_bytes(6));
        mkdir($this->folder, 0700, true);
        $runner = new MigrationRunner(
            $this->gateway,
            new FixedClock(self::NOW),
            $base . DIRECTORY_SEPARATOR . 'migrations',
            $this->folder . DIRECTORY_SEPARATOR . 'migrate.lock',
            $schema,
        );
        $runner->up(); // creates every table and the seeds
        $this->settings = new SettingsRepository($this->gateway, new FixedClock(self::NOW));
        $this->queue = new JobQueue($this->gateway, $this->settings);
        $this->letters = new DeadLetterRepository($this->gateway, $this->queue);
        $this->lock = new WorkerLock($this->gateway);
        $this->sourceA = $this->makeSource('prov-a', 10);
        $this->sourceB = $this->makeSource('prov-b', 20);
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

    // ---- JobSpec ------------------------------------------------------------------------------------------------

    /** The dedupe key is kind:source:channel-or-0:day-or-dash. */
    public function testDedupeKeyShape(): void
    {
        self::assertSame('fetch_day:7:3:2027-03-28', (new JobSpec('fetch_day', 7, 3, '2027-03-28', 100, null))->dedupeKey());
        self::assertSame('discover:7:0:-', (new JobSpec('discover', 7, null, null, 100, null))->dedupeKey());
    }

    /** A spec that the table could not hold is refused when it is built. */
    public function testSpecValidation(): void
    {
        $bad = [
            'kind' => ['nope', 1, null, null, 100, null],
            'source' => ['fetch_day', 0, null, null, 100, null],
            'channel' => ['fetch_day', 1, 0, null, 100, null],
            'day text' => ['fetch_day', 1, null, '2027-3-1', 100, null],
            'day not real' => ['fetch_day', 1, null, '2027-02-30', 100, null],
            'priority low' => ['fetch_day', 1, null, null, -1, null],
            'priority high' => ['fetch_day', 1, null, null, 1001, null],
            'payload not json' => ['fetch_day', 1, null, null, 100, '{nope'],
            'payload too big' => ['fetch_day', 1, null, null, 100, '"' . str_repeat('a', 8191) . '"'],
        ];
        foreach ($bad as $label => $args) {
            try {
                new JobSpec(...$args);
                self::fail('Expected a refusal for: ' . $label);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1); // refused, as wanted
            }
        }
        new JobSpec('fetch_day', 1, 1, '2028-02-29', 0, '"' . str_repeat('a', 8190) . '"'); // leap day and exactly 8192 bytes are fine
        self::addToAssertionCount(1);
    }

    // ---- enqueue ------------------------------------------------------------------------------------------------

    /** A new job is stored queued, with no attempts, due now, with the configured attempt limit. */
    public function testEnqueueAddsJob(): void
    {
        $result = $this->queue->enqueue($this->spec('fetch_day', $this->sourceA, null, '2027-01-05', 100, '{"a":1}'), self::NOW);
        self::assertSame(EnqueueOutcome::Added, $result->outcome);
        self::assertNotNull($result->jobId);
        $job = $this->queue->find($result->jobId);
        self::assertNotNull($job);
        self::assertSame('queued', $job->status);
        self::assertSame(0, $job->attempts);
        self::assertSame(8, $job->maxAttempts);
        self::assertSame(self::NOW, $job->nextTryAt);
        self::assertSame(100, $job->priority);
        self::assertSame('fetch_day:' . $this->sourceA . ':0:2027-01-05', $job->dedupeKey);
        self::assertSame('{"a":1}', $job->payloadJson);
        self::assertNull($job->lockedBy);
        self::assertNull($job->finishedAt);
    }

    /** The attempt limit is read from the setting at queue time. */
    public function testMaxAttemptsFollowsSetting(): void
    {
        $this->settings->set('collector.max_attempts', 3, 'test');
        $id = $this->add('fetch_day', $this->sourceA, '2027-01-05');
        $job = $this->queue->find($id);
        self::assertNotNull($job);
        self::assertSame(3, $job->maxAttempts);
    }

    /** The same work queued twice gives one row. */
    public function testEnqueueDeduplicates(): void
    {
        $first = $this->queue->enqueue($this->spec('fetch_day', $this->sourceA, null, '2027-01-05'), self::NOW);
        $second = $this->queue->enqueue($this->spec('fetch_day', $this->sourceA, null, '2027-01-05'), self::NOW + 5);
        self::assertSame(EnqueueOutcome::AlreadyQueued, $second->outcome);
        self::assertSame($first->jobId, $second->jobId);
        self::assertSame(1, $this->rowCount('jobs'));
    }

    /** Different day, provider or channel is different work. */
    public function testDifferentWorkIsNotDeduplicated(): void
    {
        $channel = $this->makeChannel('chan-one');
        $ids = [
            $this->add('fetch_day', $this->sourceA, '2027-01-05'),
            $this->add('fetch_day', $this->sourceA, '2027-01-06'),
            $this->add('fetch_day', $this->sourceB, '2027-01-05'),
            $this->queue->enqueue($this->spec('fetch_day', $this->sourceA, $channel, '2027-01-05'), self::NOW)->jobId,
        ];
        self::assertCount(4, array_unique($ids));
    }

    /** A more urgent request makes a waiting job more urgent, and pulls a never-tried job forward. */
    public function testPriorityBump(): void
    {
        $spec = new JobSpec('fetch_day', $this->sourceA, null, '2027-01-05', 100, null);
        $id = (int) $this->queue->enqueue($spec, self::NOW + 500)->jobId; // due in the future (queued at +500)
        $this->gateway->update('jobs', ['next_try_at' => self::NOW + 900], ['id' => $id]);
        $again = $this->queue->enqueue($spec->withPriority(50), self::NOW + 10);
        self::assertSame(EnqueueOutcome::AlreadyQueued, $again->outcome);
        $job = $this->queue->find($id);
        self::assertNotNull($job);
        self::assertSame(50, $job->priority);
        self::assertSame(self::NOW + 10, $job->nextTryAt, 'a never-tried job is pulled forward to now');
        // A less urgent request changes nothing.
        $this->queue->enqueue($spec->withPriority(200), self::NOW + 20);
        $job = $this->queue->find($id);
        self::assertNotNull($job);
        self::assertSame(50, $job->priority);
        self::assertSame(self::NOW + 10, $job->nextTryAt);
    }

    /** A job waiting out a retry back-off keeps its wait even when made more urgent. */
    public function testBumpKeepsBackOff(): void
    {
        $id = $this->add('fetch_day', $this->sourceA, '2027-01-05');
        $job = $this->claim();
        $this->queue->retryLater($job, self::NOW + 3000, 'boom', self::NOW);
        $this->queue->enqueue($this->spec('fetch_day', $this->sourceA, null, '2027-01-05', 10), self::NOW + 1);
        $after = $this->queue->find($id);
        self::assertNotNull($after);
        self::assertSame(10, $after->priority);
        self::assertSame(self::NOW + 3000, $after->nextTryAt);
    }

    /** A running job is never bumped, and queueing its work again is refused as already queued. */
    public function testRunningJobIsNotBumped(): void
    {
        $id = $this->add('fetch_day', $this->sourceA, '2027-01-05');
        $this->claim();
        $again = $this->queue->enqueue($this->spec('fetch_day', $this->sourceA, null, '2027-01-05', 1), self::NOW);
        self::assertSame(EnqueueOutcome::AlreadyQueued, $again->outcome);
        $job = $this->queue->find($id);
        self::assertNotNull($job);
        self::assertSame(100, $job->priority);
        self::assertSame('running', $job->status);
    }

    /** A provider at its queue limit gets no new job; others, and repeats of queued work, are unaffected. */
    public function testQueueCapRefusal(): void
    {
        $this->settings->set('collector.max_queued_per_source', 2, 'test');
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $this->add('fetch_day', $this->sourceA, '2027-01-02');
        $refused = $this->queue->enqueue($this->spec('fetch_day', $this->sourceA, null, '2027-01-03'), self::NOW);
        self::assertSame(EnqueueOutcome::Refused, $refused->outcome);
        self::assertNull($refused->jobId);
        self::assertSame(EnqueueResult::REASON_QUEUE_CAP, $refused->reason);
        self::assertSame(2, $this->rowCount('jobs'));
        // Another provider has its own allowance.
        self::assertSame(EnqueueOutcome::Added, $this->queue->enqueue($this->spec('fetch_day', $this->sourceB, null, '2027-01-03'), self::NOW)->outcome);
        // Work already queued is still "already queued", not refused.
        self::assertSame(EnqueueOutcome::AlreadyQueued, $this->queue->enqueue($this->spec('fetch_day', $this->sourceA, null, '2027-01-01'), self::NOW)->outcome);
        // Finished jobs do not count towards the cap.
        $job = $this->claim();
        $this->queue->complete($job, self::NOW);
        self::assertSame(EnqueueOutcome::Added, $this->queue->enqueue($this->spec('fetch_day', $this->sourceA, null, '2027-01-03'), self::NOW)->outcome);
    }

    /** A missing provider is a real error, not a quiet "already queued". */
    public function testUnknownSourceIsAnError(): void
    {
        $this->expectException(DatabaseException::class);
        $this->queue->enqueue($this->spec('fetch_day', 987654, null, '2027-01-05'), self::NOW);
    }

    // ---- run now ------------------------------------------------------------------------------------------------

    /** "Run now" queues at priority 10 and writes one audit row. */
    public function testRunNowAddsJobAndAuditRow(): void
    {
        $result = $this->queue->enqueueRunNow($this->spec('fetch_day', $this->sourceA, null, '2027-01-05', 100), 'admin-one', self::NOW);
        self::assertSame(EnqueueOutcome::Added, $result->outcome);
        $job = $this->queue->find((int) $result->jobId);
        self::assertNotNull($job);
        self::assertSame(10, $job->priority);
        $audit = $this->gateway->fetchAll('SELECT `actor_type`, `actor_label`, `action`, `target_type`, `target_id`, `occurred_at` FROM `audit_log`');
        self::assertCount(1, $audit);
        self::assertSame('admin', $audit[0]['actor_type']);
        self::assertSame('admin-one', $audit[0]['actor_label']);
        self::assertSame('collector.run_now', $audit[0]['action']);
        self::assertSame('job', $audit[0]['target_type']);
        self::assertSame((string) $result->jobId, $audit[0]['target_id']);
        self::assertSame(self::NOW, (int) $audit[0]['occurred_at']);
    }

    /** "Run now" on queued work makes it urgent and still audits. */
    public function testRunNowBumpsExistingJob(): void
    {
        $id = $this->add('fetch_day', $this->sourceA, '2027-01-05');
        $result = $this->queue->enqueueRunNow($this->spec('fetch_day', $this->sourceA, null, '2027-01-05'), 'admin-one', self::NOW);
        self::assertSame(EnqueueOutcome::AlreadyQueued, $result->outcome);
        self::assertSame($id, $result->jobId);
        $job = $this->queue->find($id);
        self::assertNotNull($job);
        self::assertSame(10, $job->priority);
        self::assertSame(1, $this->rowCount('audit_log'));
    }

    /** Only the accepted requests of the last hour count towards the limit, and refusals are not audited. */
    public function testRunNowRateLimit(): void
    {
        $this->settings->set('collector.run_now_per_hour', 2, 'test');
        // An old request (just over an hour ago) does not count.
        $this->gateway->insert('audit_log', ['occurred_at' => self::NOW - 3600, 'actor_type' => 'admin', 'actor_id' => null, 'actor_label' => 'x', 'action' => 'collector.run_now', 'target_type' => null, 'target_id' => null, 'details_json' => null]);
        // Other actions do not count.
        $this->gateway->insert('audit_log', ['occurred_at' => self::NOW, 'actor_type' => 'admin', 'actor_id' => null, 'actor_label' => 'x', 'action' => 'something.else', 'target_type' => null, 'target_id' => null, 'details_json' => null]);
        $one = $this->queue->enqueueRunNow($this->spec('fetch_day', $this->sourceA, null, '2027-01-01'), 'a', self::NOW);
        $two = $this->queue->enqueueRunNow($this->spec('fetch_day', $this->sourceA, null, '2027-01-02'), 'a', self::NOW + 1);
        $three = $this->queue->enqueueRunNow($this->spec('fetch_day', $this->sourceA, null, '2027-01-03'), 'a', self::NOW + 2);
        self::assertSame(EnqueueOutcome::Added, $one->outcome);
        self::assertSame(EnqueueOutcome::Added, $two->outcome);
        self::assertSame(EnqueueOutcome::Refused, $three->outcome);
        self::assertSame(EnqueueResult::REASON_RUN_NOW_LIMIT, $three->reason);
        self::assertSame(2, $this->rowCount('jobs'));
        self::assertSame(4, $this->rowCount('audit_log'), 'two old or unrelated rows plus two accepted; the refusal wrote none');
        // An hour and a second later the first two have aged out.
        $later = $this->queue->enqueueRunNow($this->spec('fetch_day', $this->sourceA, null, '2027-01-03'), 'a', self::NOW + 3602);
        self::assertSame(EnqueueOutcome::Added, $later->outcome);
    }

    /** A run-now refused by the queue cap writes no audit row and does not use up the allowance. */
    public function testRunNowCapRefusalIsNotAudited(): void
    {
        $this->settings->set('collector.max_queued_per_source', 1, 'test');
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $result = $this->queue->enqueueRunNow($this->spec('fetch_day', $this->sourceA, null, '2027-01-02'), 'a', self::NOW);
        self::assertSame(EnqueueOutcome::Refused, $result->outcome);
        self::assertSame(EnqueueResult::REASON_QUEUE_CAP, $result->reason);
        self::assertSame(0, $this->rowCount('audit_log'));
    }

    /** The actor label must be 1 to 100 characters. */
    public function testRunNowActorLabelValidation(): void
    {
        foreach (['', str_repeat('a', 101)] as $label) {
            try {
                $this->queue->enqueueRunNow($this->spec('fetch_day', $this->sourceA, null, '2027-01-01'), $label, self::NOW);
                self::fail('Expected a refusal');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame(0, $this->rowCount('jobs'));
    }

    // ---- claim --------------------------------------------------------------------------------------------------

    /** Nothing is claimed for an empty provider list, and bad arguments are refused. */
    public function testClaimArguments(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        self::assertNull($this->queue->claimNext([], 'w1', self::NOW, 70));
        foreach ([['', 70, [1]], [str_repeat('w', 65), 70, [1]], ['w1', 0, [1]], ['w1', 70, [0]]] as [$worker, $seconds, $ids]) {
            try {
                $this->queue->claimNext($ids, $worker, self::NOW, $seconds);
                self::fail('Expected a refusal');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /** queued to running: attempts + 1, worker and claim time stored. */
    public function testClaimMovesJobToRunning(): void
    {
        $id = $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $job = $this->queue->claimNext([$this->sourceA], 'worker-1', self::NOW + 5, 70);
        self::assertNotNull($job);
        self::assertSame($id, $job->id);
        self::assertSame('running', $job->status);
        self::assertSame(1, $job->attempts);
        self::assertSame('worker-1', $job->lockedBy);
        self::assertSame(self::NOW + 75, $job->lockedUntil);
        self::assertSame($job->dedupeKey, 'fetch_day:' . $this->sourceA . ':0:2027-01-01', 'the key stays while the job is open');
        self::assertNull($this->queue->claimNext([$this->sourceA], 'worker-2', self::NOW + 5, 70), 'nothing else is due');
    }

    /** Most urgent first; then earliest due; then lowest id. Future jobs and other providers are skipped. */
    public function testClaimOrderAndFilters(): void
    {
        $low = $this->add('fetch_day', $this->sourceA, '2027-01-01', 100);
        $urgent = $this->add('fetch_day', $this->sourceA, '2027-01-02', 10);
        $sameLater = $this->add('fetch_day', $this->sourceA, '2027-01-03', 100);
        $this->gateway->update('jobs', ['next_try_at' => self::NOW - 100], ['id' => $sameLater]); // due earlier than $low
        $future = $this->add('fetch_day', $this->sourceA, '2027-01-04', 1);
        $this->gateway->update('jobs', ['next_try_at' => self::NOW + 1], ['id' => $future]);
        $other = $this->add('fetch_day', $this->sourceB, '2027-01-05', 1);
        $order = [];
        for ($i = 0; $i < 4; $i++) {
            $job = $this->queue->claimNext([$this->sourceA], 'w', self::NOW, 70);
            if ($job === null) {
                break;
            }
            $order[] = $job->id;
        }
        self::assertSame([$urgent, $sameLater, $low], $order);
        // The provider that was not allowed is still queued, and is served when allowed.
        $got = $this->queue->claimNext([$this->sourceB], 'w', self::NOW, 70);
        self::assertNotNull($got);
        self::assertSame($other, $got->id);
        // The future job becomes due later.
        self::assertNull($this->queue->claimNext([$this->sourceA], 'w', self::NOW, 70));
        $late = $this->queue->claimNext([$this->sourceA], 'w', self::NOW + 1, 70);
        self::assertNotNull($late);
        self::assertSame($future, $late->id);
    }

    /** Several allowed providers are served together, still most urgent first. */
    public function testClaimAcrossProviders(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01', 100);
        $b = $this->add('fetch_day', $this->sourceB, '2027-01-01', 50);
        $job = $this->queue->claimNext([$this->sourceA, $this->sourceB], 'w', self::NOW, 70);
        self::assertNotNull($job);
        self::assertSame($b, $job->id);
    }

    // ---- complete -----------------------------------------------------------------------------------------------

    /** running to done clears the key, the claim and the error, so the work can be queued again. */
    public function testComplete(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $job = $this->claim();
        $this->queue->complete($job, self::NOW + 9);
        $row = $this->queue->find($job->id);
        self::assertNotNull($row);
        self::assertSame('done', $row->status);
        self::assertSame(self::NOW + 9, $row->finishedAt);
        self::assertNull($row->dedupeKey);
        self::assertNull($row->lockedBy);
        self::assertNull($row->lockedUntil);
        self::assertNull($row->lastError);
        self::assertSame(1, $row->attempts, 'the attempt stays counted');
        self::assertSame(EnqueueOutcome::Added, $this->queue->enqueue($this->spec('fetch_day', $this->sourceA, null, '2027-01-01'), self::NOW)->outcome);
    }

    /** Completing clears an error left by an earlier failed attempt. */
    public function testCompleteClearsEarlierError(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $this->queue->retryLater($this->claim(), self::NOW, 'earlier failure', self::NOW);
        $job = $this->claim();
        $this->queue->complete($job, self::NOW);
        $row = $this->queue->find($job->id);
        self::assertNotNull($row);
        self::assertNull($row->lastError);
        self::assertSame(2, $row->attempts);
    }

    /** A job already finished, or claimed by another worker, cannot be completed by this one. */
    public function testCompleteWithoutClaimFails(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $job = $this->claim();
        $stranger = new Job($job->id, $job->kind, $job->sourceId, $job->channelId, $job->targetDay, $job->dedupeKey, 'running', $job->priority, $job->attempts, $job->maxAttempts, $job->nextTryAt, 'someone-else', $job->lockedUntil, null, null, null);
        try {
            $this->queue->complete($stranger, self::NOW);
            self::fail('Expected LostJobClaim');
        } catch (LostJobClaim) {
            self::addToAssertionCount(1);
        }
        $this->queue->complete($job, self::NOW);
        $this->expectException(LostJobClaim::class);
        $this->queue->complete($job, self::NOW); // already done
    }

    // ---- retryLater ---------------------------------------------------------------------------------------------

    /** running to queued: the failure stays counted, the key stays, the error is saved and cut. */
    public function testRetryLater(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $job = $this->claim();
        $status = $this->queue->retryLater($job, self::NOW + 600, str_repeat('é', 1200), self::NOW);
        self::assertSame('queued', $status);
        $row = $this->queue->find($job->id);
        self::assertNotNull($row);
        self::assertSame('queued', $row->status);
        self::assertSame(1, $row->attempts);
        self::assertSame(self::NOW + 600, $row->nextTryAt);
        self::assertSame(str_repeat('é', 1000), $row->lastError);
        self::assertNotNull($row->dedupeKey);
        self::assertNull($row->lockedBy);
        self::assertNull($row->lockedUntil);
        self::assertNull($this->queue->claimNext([$this->sourceA], 'w', self::NOW + 599, 70), 'not due yet');
        self::assertNotNull($this->queue->claimNext([$this->sourceA], 'w', self::NOW + 600, 70));
    }

    /** Broken UTF-8 in an error is made valid rather than failing the write. */
    public function testRetryLaterScrubsBrokenText(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $job = $this->claim();
        $this->queue->retryLater($job, self::NOW, "bad \xC3\x28 bytes", self::NOW);
        $row = $this->queue->find($job->id);
        self::assertNotNull($row);
        self::assertNotNull($row->lastError);
        self::assertTrue(mb_check_encoding($row->lastError, 'UTF-8'));
        self::assertStringStartsWith('bad ', $row->lastError);
    }

    /** When the attempts are used up, a retry buries the job with a dead letter instead. */
    public function testRetryLaterAtMaxAttemptsBuries(): void
    {
        $this->settings->set('collector.max_attempts', 2, 'test');
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        self::assertSame('queued', $this->queue->retryLater($this->claim(), self::NOW, 'first', self::NOW));
        $job = $this->claim();
        self::assertSame(2, $job->attempts);
        self::assertSame('dead', $this->queue->retryLater($job, self::NOW, 'second', self::NOW + 1));
        $row = $this->queue->find($job->id);
        self::assertNotNull($row);
        self::assertSame('dead', $row->status);
        self::assertNull($row->dedupeKey);
        $letters = $this->letters->listOpen(10, 0);
        self::assertCount(1, $letters);
        self::assertSame('second', $letters[0]->lastError);
        self::assertSame(2, $letters[0]->attempts);
        self::assertSame($job->id, $letters[0]->jobId);
    }

    /** A job this worker no longer holds cannot be retried. */
    public function testRetryLaterWithoutClaimFails(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $job = $this->claim();
        $this->queue->complete($job, self::NOW);
        $this->expectException(LostJobClaim::class);
        $this->queue->retryLater($job, self::NOW, 'late', self::NOW);
    }

    // ---- defer --------------------------------------------------------------------------------------------------

    /** running to queued with the attempt given back: a deferral is not a failure. */
    public function testDeferGivesAttemptBack(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $job = $this->claim();
        self::assertSame(1, $job->attempts);
        $this->queue->defer($job, self::NOW + 120, 'budget', self::NOW);
        $row = $this->queue->find($job->id);
        self::assertNotNull($row);
        self::assertSame('queued', $row->status);
        self::assertSame(0, $row->attempts);
        self::assertSame(self::NOW + 120, $row->nextTryAt);
        self::assertSame('budget', $row->lastError);
        self::assertNull($row->lockedBy);
        self::assertNotNull($row->dedupeKey);
    }

    /** Deferring for ever never uses the attempts up. */
    public function testRepeatedDeferNeverBuries(): void
    {
        $this->settings->set('collector.max_attempts', 2, 'test');
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        for ($i = 0; $i < 5; $i++) {
            $this->queue->defer($this->claim(), self::NOW, 'paused', self::NOW);
        }
        self::assertSame(0, $this->rowCount('dead_letters'));
        $row = $this->gateway->fetchOne('SELECT `status`, `attempts` FROM `jobs`');
        self::assertNotNull($row);
        self::assertSame('queued', $row['status']);
        self::assertSame(0, (int) $row['attempts']);
    }

    /** A job this worker no longer holds cannot be deferred. */
    public function testDeferWithoutClaimFails(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $job = $this->claim();
        $this->queue->defer($job, self::NOW, 'x', self::NOW);
        $this->expectException(LostJobClaim::class);
        $this->queue->defer($job, self::NOW, 'x', self::NOW); // now queued, not running
    }

    // ---- bury ---------------------------------------------------------------------------------------------------

    /** running to dead plus a dead-letter row copying the job. */
    public function testBury(): void
    {
        $channel = $this->makeChannel('chan-bury');
        $this->queue->enqueue($this->spec('fetch_day', $this->sourceA, $channel, '2027-01-01', 100, '{"k":"v"}'), self::NOW);
        $job = $this->claim();
        $letterId = $this->queue->bury($job, 'robots said no', self::NOW + 3);
        $row = $this->queue->find($job->id);
        self::assertNotNull($row);
        self::assertSame('dead', $row->status);
        self::assertSame(self::NOW + 3, $row->finishedAt);
        self::assertNull($row->dedupeKey);
        self::assertNull($row->lockedBy);
        self::assertSame('robots said no', $row->lastError);
        $letter = $this->letters->find($letterId);
        self::assertNotNull($letter);
        self::assertSame($job->id, $letter->jobId);
        self::assertSame('fetch_day', $letter->kind);
        self::assertSame($this->sourceA, $letter->sourceId);
        self::assertSame($channel, $letter->channelId);
        self::assertSame('2027-01-01', $letter->targetDay);
        self::assertSame('{"k":"v"}', $letter->payloadJson);
        self::assertSame(1, $letter->attempts);
        self::assertSame('robots said no', $letter->lastError);
        self::assertSame(self::NOW + 3, $letter->failedAt);
        self::assertNull($letter->resolvedAt);
        // The dead job no longer blocks the same work being queued.
        self::assertSame(EnqueueOutcome::Added, $this->queue->enqueue($this->spec('fetch_day', $this->sourceA, $channel, '2027-01-01'), self::NOW)->outcome);
    }

    /** A job can only be buried once, and only by the worker that holds it. */
    public function testBuryTwiceFails(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $job = $this->claim();
        $this->queue->bury($job, 'x', self::NOW);
        try {
            $this->queue->bury($job, 'x', self::NOW);
            self::fail('Expected LostJobClaim');
        } catch (LostJobClaim) {
            self::addToAssertionCount(1);
        }
        self::assertSame(1, $this->rowCount('dead_letters'));
    }

    /** If the dead-letter write fails, the job stays running and no half change is kept. */
    public function testBuryRollsBackBothRowsOnFailure(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $job = $this->claim();
        $this->gateway->executeScript('DROP TABLE `dead_letters`;'); // makes the second write fail
        try {
            $this->queue->bury($job, 'x', self::NOW);
            self::fail('Expected a database error');
        } catch (DatabaseException) {
            self::addToAssertionCount(1);
        }
        $row = $this->queue->find($job->id);
        self::assertNotNull($row);
        self::assertSame('running', $row->status, 'the job change was rolled back');
        self::assertNotNull($row->dedupeKey);
        self::assertSame('worker-1', $row->lockedBy);
        self::assertNull($row->finishedAt);
        self::assertFalse($this->gateway->inTransaction());
    }

    // ---- recoverStale -------------------------------------------------------------------------------------------

    /** An expired claim is taken back; the crashed attempt stays counted. */
    public function testRecoverStaleRequeues(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $job = $this->claim(); // locked until NOW + 70
        self::assertSame(0, $this->queue->recoverStale(self::NOW + 70), 'still held at the exact expiry time');
        self::assertSame(1, $this->queue->recoverStale(self::NOW + 71));
        $row = $this->queue->find($job->id);
        self::assertNotNull($row);
        self::assertSame('queued', $row->status);
        self::assertSame(1, $row->attempts);
        self::assertNull($row->lockedBy);
        self::assertNull($row->lockedUntil);
        self::assertNotNull($row->lastError);
        self::assertSame(self::NOW + 71, $row->nextTryAt);
        self::assertNotNull($row->dedupeKey);
        self::assertSame(0, $this->rowCount('dead_letters'));
    }

    /** The worker that lost its claim cannot finish the job any more. */
    public function testOldWorkerCannotFinishRecoveredJob(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $job = $this->claim();
        $this->queue->recoverStale(self::NOW + 100);
        $this->expectException(LostJobClaim::class);
        $this->queue->complete($job, self::NOW + 101);
    }

    /** Jobs that are queued, done, dead or still held are left alone. */
    public function testRecoverStaleIgnoresOtherJobs(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $this->add('fetch_day', $this->sourceA, '2027-01-02');
        $this->add('fetch_day', $this->sourceA, '2027-01-03');
        $this->add('fetch_day', $this->sourceA, '2027-01-04');
        $done = $this->claim();
        $this->queue->complete($done, self::NOW);
        $dead = $this->claim();
        $this->queue->bury($dead, 'x', self::NOW);
        $held = $this->queue->claimNext([$this->sourceA], 'worker-9', self::NOW + 500, 70);
        self::assertNotNull($held);
        self::assertSame(0, $this->queue->recoverStale(self::NOW + 510));
        self::assertSame(1, $this->rowCount('jobs', 'queued'));
    }

    /** A job that has used all its attempts is buried when its worker vanishes. */
    public function testRecoverStaleAtMaxAttemptsBuries(): void
    {
        $this->settings->set('collector.max_attempts', 1, 'test');
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $job = $this->claim();
        self::assertSame(1, $this->queue->recoverStale(self::NOW + 100));
        $row = $this->queue->find($job->id);
        self::assertNotNull($row);
        self::assertSame('dead', $row->status);
        self::assertNull($row->dedupeKey);
        $letters = $this->letters->listOpen(10, 0);
        self::assertCount(1, $letters);
        self::assertSame($job->id, $letters[0]->jobId);
        self::assertSame(1, $letters[0]->attempts);
    }

    /** A job that crashes its worker every time ends as a dead letter (threat model T6). */
    public function testPoisonJobEndsAsDeadLetter(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $now = self::NOW;
        for ($i = 0; $i < 20; $i++) {
            $job = $this->queue->claimNext([$this->sourceA], 'w', $now, 70);
            if ($job === null) {
                break;
            }
            $now += 100; // the worker "crashes"; time passes
            $this->queue->recoverStale($now);
        }
        self::assertSame(1, $this->rowCount('dead_letters'));
        self::assertSame(1, $this->rowCount('jobs', 'dead'));
        $letter = $this->letters->listOpen(1, 0)[0];
        self::assertSame(8, $letter->attempts);
    }

    // ---- dead letters -------------------------------------------------------------------------------------------

    /** listOpen pages by id, hides resolved rows and bounds its page. */
    public function testListOpenPaging(): void
    {
        $ids = [];
        for ($i = 1; $i <= 3; $i++) {
            $this->add('fetch_day', $this->sourceA, '2027-01-0' . $i);
            $ids[] = $this->queue->bury($this->claim(), 'e' . $i, self::NOW);
        }
        $first = $this->letters->listOpen(2, 0);
        self::assertSame([$ids[0], $ids[1]], [$first[0]->id, $first[1]->id]);
        $next = $this->letters->listOpen(2, $first[1]->id);
        self::assertCount(1, $next);
        self::assertSame($ids[2], $next[0]->id);
        $this->letters->discard($ids[0], 'tester', self::NOW);
        $all = $this->letters->listOpen(1000, 0);
        self::assertSame([$ids[1], $ids[2]], [$all[0]->id, $all[1]->id]);
        foreach ([[0, 0], [1, -1]] as [$limit, $after]) {
            try {
                $this->letters->listOpen($limit, $after);
                self::fail('Expected a refusal');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertNull($this->letters->find(999999));
    }

    /** requeue makes a fresh job with no attempts and marks the letter requeued. */
    public function testRequeue(): void
    {
        $channel = $this->makeChannel('chan-requeue');
        $this->queue->enqueue($this->spec('fetch_day', $this->sourceA, $channel, '2027-01-01', 100, '{"k":1}'), self::NOW);
        $letterId = $this->queue->bury($this->claim(), 'gave up', self::NOW);
        $jobId = $this->letters->requeue($letterId, 'admin-two', self::NOW + 50);
        $job = $this->queue->find($jobId);
        self::assertNotNull($job);
        self::assertSame('queued', $job->status);
        self::assertSame(0, $job->attempts);
        self::assertSame(20, $job->priority);
        self::assertSame($channel, $job->channelId);
        self::assertSame('2027-01-01', $job->targetDay);
        self::assertSame('{"k":1}', $job->payloadJson);
        self::assertSame(self::NOW + 50, $job->nextTryAt);
        $letter = $this->letters->find($letterId);
        self::assertNotNull($letter);
        self::assertSame(self::NOW + 50, $letter->resolvedAt);
        self::assertSame('requeued', $letter->resolution);
        self::assertSame('admin-two', $letter->resolvedBy);
        self::assertSame([], $this->letters->listOpen(10, 0));
        // It cannot be resolved twice.
        $this->expectException(DeadLetterNotOpen::class);
        $this->letters->requeue($letterId, 'admin-two', self::NOW + 60);
    }

    /** When the same work is already open, requeue joins it instead of making a second job. */
    public function testRequeueJoinsExistingOpenJob(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $letterId = $this->queue->bury($this->claim(), 'gave up', self::NOW);
        $open = $this->add('fetch_day', $this->sourceA, '2027-01-01'); // the planner queued it again
        $jobId = $this->letters->requeue($letterId, 'admin', self::NOW);
        self::assertSame($open, $jobId);
        self::assertSame(2, $this->rowCount('jobs'));
        $job = $this->queue->find($open);
        self::assertNotNull($job);
        self::assertSame(20, $job->priority, 'made more urgent');
        $letter = $this->letters->find($letterId);
        self::assertNotNull($letter);
        self::assertSame('requeued', $letter->resolution);
    }

    /** When the queue is full for the provider, requeue is refused and nothing changes. */
    public function testRequeueRefusedByCap(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $letterId = $this->queue->bury($this->claim(), 'gave up', self::NOW);
        $this->settings->set('collector.max_queued_per_source', 1, 'test');
        $this->add('fetch_day', $this->sourceA, '2027-01-02');
        try {
            $this->letters->requeue($letterId, 'admin', self::NOW);
            self::fail('Expected RequeueRefused');
        } catch (RequeueRefused $e) {
            self::assertSame(EnqueueResult::REASON_QUEUE_CAP, $e->reason());
        }
        $letter = $this->letters->find($letterId);
        self::assertNotNull($letter);
        self::assertNull($letter->resolvedAt);
        self::assertCount(1, $this->letters->listOpen(10, 0));
        self::assertSame(2, $this->rowCount('jobs'));
    }

    /** An unknown dead letter cannot be requeued or discarded; the "by" text is checked. */
    public function testDeadLetterErrors(): void
    {
        foreach (['requeue', 'discard'] as $action) {
            try {
                $this->letters->{$action}(424242, 'admin', self::NOW);
                self::fail('Expected DeadLetterNotOpen');
            } catch (DeadLetterNotOpen) {
                self::addToAssertionCount(1);
            }
        }
        foreach (['', str_repeat('a', 101)] as $by) {
            try {
                $this->letters->discard(1, $by, self::NOW);
                self::fail('Expected a refusal');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /** discard closes the letter without a new job, once. */
    public function testDiscard(): void
    {
        $this->add('fetch_day', $this->sourceA, '2027-01-01');
        $letterId = $this->queue->bury($this->claim(), 'gave up', self::NOW);
        $this->letters->discard($letterId, 'admin-three', self::NOW + 7);
        $letter = $this->letters->find($letterId);
        self::assertNotNull($letter);
        self::assertSame('discarded', $letter->resolution);
        self::assertSame('admin-three', $letter->resolvedBy);
        self::assertSame(self::NOW + 7, $letter->resolvedAt);
        self::assertSame(1, $this->rowCount('jobs'), 'no new job');
        $this->expectException(DeadLetterNotOpen::class);
        $this->letters->discard($letterId, 'admin-three', self::NOW + 8);
    }

    // ---- worker lock --------------------------------------------------------------------------------------------

    /** A free lock is taken; a second owner is refused while it is live, even at the exact expiry time. */
    public function testLockAcquireAndRefuse(): void
    {
        self::assertTrue($this->lock->tryAcquire('collector.worker', 'run-a', self::NOW, 90));
        self::assertFalse($this->lock->tryAcquire('collector.worker', 'run-b', self::NOW + 10, 90));
        self::assertFalse($this->lock->tryAcquire('collector.worker', 'run-b', self::NOW + 90, 90), 'held through the expiry second');
        self::assertFalse($this->lock->tryAcquire('collector.worker', 'run-a', self::NOW + 10, 90), 'the same owner must renew, not re-acquire');
        self::assertSame('run-a', $this->lockOwner('collector.worker'));
        // Another name is independent.
        self::assertTrue($this->lock->tryAcquire('other.lock', 'run-b', self::NOW, 90));
    }

    /** Takeover happens only after the expiry, and then only one taker wins. */
    public function testLockTakeoverOnlyAfterExpiry(): void
    {
        self::assertTrue($this->lock->tryAcquire('collector.worker', 'run-a', self::NOW, 90));
        self::assertTrue($this->lock->tryAcquire('collector.worker', 'run-b', self::NOW + 91, 90));
        self::assertSame('run-b', $this->lockOwner('collector.worker'));
        self::assertSame(self::NOW + 181, $this->lockExpiry('collector.worker'));
        self::assertFalse($this->lock->tryAcquire('collector.worker', 'run-c', self::NOW + 92, 90), 'the new holder is live');
        self::assertSame(1, $this->rowCount('locks'));
    }

    /** Renew works for the holder and not for anyone else; a taken-over holder learns the lock is lost. */
    public function testLockRenewAndLost(): void
    {
        $this->lock->tryAcquire('collector.worker', 'run-a', self::NOW, 90);
        self::assertTrue($this->lock->renew('collector.worker', 'run-a', self::NOW + 30, 90));
        self::assertSame(self::NOW + 120, $this->lockExpiry('collector.worker'));
        self::assertFalse($this->lock->renew('collector.worker', 'run-b', self::NOW + 30, 90));
        self::assertSame(self::NOW + 120, $this->lockExpiry('collector.worker'), 'a stranger changes nothing');
        // run-a stalls past its expiry and run-b takes over; run-a's next renew reports the loss.
        self::assertTrue($this->lock->tryAcquire('collector.worker', 'run-b', self::NOW + 121, 90));
        self::assertFalse($this->lock->renew('collector.worker', 'run-a', self::NOW + 122, 90));
        self::assertSame('run-b', $this->lockOwner('collector.worker'));
        // Nothing to renew once released.
        $this->lock->release('collector.worker', 'run-b');
        self::assertFalse($this->lock->renew('collector.worker', 'run-b', self::NOW + 123, 90));
    }

    /** A lapsed lock that nobody has taken can still be renewed by its owner. */
    public function testLockRenewAfterLapseWhenUntaken(): void
    {
        $this->lock->tryAcquire('collector.worker', 'run-a', self::NOW, 90);
        self::assertTrue($this->lock->renew('collector.worker', 'run-a', self::NOW + 500, 90));
        self::assertFalse($this->lock->tryAcquire('collector.worker', 'run-b', self::NOW + 501, 90));
    }

    /** Only the owner can release; after release anyone can acquire at once. */
    public function testLockRelease(): void
    {
        $this->lock->tryAcquire('collector.worker', 'run-a', self::NOW, 90);
        $this->lock->release('collector.worker', 'run-b'); // not the owner: nothing happens
        self::assertSame('run-a', $this->lockOwner('collector.worker'));
        $this->lock->release('collector.worker', 'run-a');
        self::assertSame(0, $this->rowCount('locks'));
        self::assertTrue($this->lock->tryAcquire('collector.worker', 'run-b', self::NOW + 1, 90));
        $this->lock->release('collector.worker', 'run-a'); // old owner again: nothing happens
        self::assertSame('run-b', $this->lockOwner('collector.worker'));
    }

    /** Bad names, owners and lifetimes are refused. */
    public function testLockArgumentValidation(): void
    {
        $calls = [
            fn () => $this->lock->tryAcquire('', 'o', self::NOW, 90),
            fn () => $this->lock->tryAcquire('n', '', self::NOW, 90),
            fn () => $this->lock->tryAcquire(str_repeat('n', 65), 'o', self::NOW, 90),
            fn () => $this->lock->tryAcquire('n', 'has space', self::NOW, 90),
            fn () => $this->lock->tryAcquire('n', "caf\u{e9}", self::NOW, 90),
            fn () => $this->lock->tryAcquire('n', 'o', self::NOW, 0),
            fn () => $this->lock->renew('n', 'o', self::NOW, 0),
            fn () => $this->lock->release('', 'o'),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                self::fail('Expected a refusal');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame(0, $this->rowCount('locks'));
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /**
     * @param string      $kind     Job kind.
     * @param int         $sourceId Provider id.
     * @param int|null    $channel  Channel id or null.
     * @param string|null $day      Schedule day or null.
     * @param int         $priority Priority.
     * @param string|null $payload  Payload JSON or null.
     * @return JobSpec The spec.
     */
    private function spec(string $kind, int $sourceId, ?int $channel, ?string $day, int $priority = 100, ?string $payload = null): JobSpec
    {
        return new JobSpec($kind, $sourceId, $channel, $day, $priority, $payload);
    }

    /**
     * Queues a plain job and returns its id.
     *
     * @param string $kind     Job kind.
     * @param int    $sourceId Provider id.
     * @param string $day      Schedule day.
     * @param int    $priority Priority.
     * @return int The new job id.
     */
    private function add(string $kind, int $sourceId, string $day, int $priority = 100): int
    {
        $result = $this->queue->enqueue($this->spec($kind, $sourceId, null, $day, $priority), self::NOW);
        self::assertSame(EnqueueOutcome::Added, $result->outcome);
        self::assertNotNull($result->jobId);
        return $result->jobId;
    }

    /**
     * Claims the next due job for provider A as worker-1, at the frozen time.
     *
     * @return Job The claimed job.
     */
    private function claim(): Job
    {
        $job = $this->queue->claimNext([$this->sourceA], 'worker-1', self::NOW, 70);
        self::assertNotNull($job, 'a job was due');
        return $job;
    }

    /**
     * @param string      $table  Table name.
     * @param string|null $status Count only jobs with this status (jobs table only).
     * @return int Row count.
     */
    private function rowCount(string $table, ?string $status = null): int
    {
        if ($status !== null) {
            return (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `' . $table . '` WHERE `status` = ?', [$status]);
        }
        return (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `' . $table . '`');
    }

    /**
     * @param string $name Lock name.
     * @return string The owner stored for it.
     */
    private function lockOwner(string $name): string
    {
        return (string) $this->gateway->fetchValue('SELECT `owner` FROM `locks` WHERE `name` = ?', [$name]);
    }

    /**
     * @param string $name Lock name.
     * @return int The expiry stored for it.
     */
    private function lockExpiry(string $name): int
    {
        return (int) $this->gateway->fetchValue('SELECT `expires_at` FROM `locks` WHERE `name` = ?', [$name]);
    }

    /**
     * @param string $code Made-up source code.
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
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ]);
    }

    /**
     * @param string $code Made-up channel code.
     * @return int The new channel id.
     */
    private function makeChannel(string $code): int
    {
        $manual = $this->gateway->fetchValue('SELECT `id` FROM `sources` WHERE `code` = ?', ['manual']);
        self::assertNotNull($manual);
        $channels = new ChannelRepository($this->gateway, new FixedClock(self::NOW));
        return $channels->create($code, 'Made-up channel ' . $code, 'tv', 'Europe/London', (int) $manual);
    }
}
