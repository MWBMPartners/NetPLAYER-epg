<?php
/**
 * Proves the per-provider queue cap cannot be overshot by two writers at once (issue #101), on every engine.
 *
 * Two separate connections to one database stand in for two cron runs. The first connection enqueues inside a
 * transaction it has not finished; the second connection's enqueue for the same provider must then be unable to slip a
 * job in beside it. Before the fix, MySQL and MariaDB let the second connection count zero queued jobs (the first
 * one's row was not visible yet) and insert, so a cap of 1 held 2 jobs.
 *
 * A subclass supplies the two connections. Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Collector\EnqueueOutcome;
use NetPlayerEpg\Collector\EnqueueResult;
use NetPlayerEpg\Collector\JobQueue;
use NetPlayerEpg\Collector\JobSpec;
use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Exception\DatabaseException;
use NetPlayerEpg\Database\Migration\MigrationRunner;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\SettingsRepository;
use NetPlayerEpg\Tests\Database\FixedClock;
use PHPUnit\Framework\TestCase;

/**
 * Abstract, so PHPUnit does not run it directly.
 */
abstract class JobQueueRaceContractTest extends TestCase
{
    /** The frozen time everything is written at. */
    protected const NOW = 1797811200;

    /** @var DatabaseGateway The first connection (writer one). */
    protected DatabaseGateway $first;

    /** @var DatabaseGateway The second connection (writer two). */
    protected DatabaseGateway $second;

    /** @var string A throw-away folder (the SQLite file and the runner's lock file live here). */
    protected string $folder = '';

    /** @var int A made-up provider. */
    private int $source = 0;

    /**
     * Opens one more connection to the same database. The database may already hold tables.
     *
     * @param SchemaCatalog $catalog Name allowlist.
     * @param Clock         $clock   Time source.
     * @return DatabaseGateway A new connection that waits only briefly for a lock (so a blocked writer fails fast).
     */
    abstract protected function openConnection(SchemaCatalog $catalog, Clock $clock): DatabaseGateway;

    /**
     * Drops every table the tests can leave behind.
     *
     * @param DatabaseGateway $gateway Connection to drop them through.
     */
    abstract protected function dropEverything(DatabaseGateway $gateway): void;

    /** Opens two connections, applies every migration through the first and makes a provider. */
    protected function setUp(): void
    {
        $base = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_sql';
        $text = file_get_contents($base . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'schema.json');
        self::assertIsString($text);
        $schema = json_decode($text, true);
        self::assertIsArray($schema);
        $this->folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'npe-race-' . bin2hex(random_bytes(6));
        mkdir($this->folder, 0700, true);
        $this->first = $this->openConnection(new SchemaCatalog($schema), new FixedClock(self::NOW));
        $this->dropEverything($this->first);
        (new MigrationRunner(
            $this->first,
            new FixedClock(self::NOW),
            $base . DIRECTORY_SEPARATOR . 'migrations',
            $this->folder . DIRECTORY_SEPARATOR . 'migrate.lock',
            $schema,
        ))->up();
        $this->second = $this->openConnection(new SchemaCatalog($schema), new FixedClock(self::NOW));
        $this->source = $this->first->insert('sources', [
            'code' => 'prov-race',
            'name' => 'Made-up source',
            'kind' => 'provider',
            'default_rank' => 10,
            'is_enabled' => true,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ]);
        (new SettingsRepository($this->first, new FixedClock(self::NOW)))->set('collector.max_queued_per_source', 1, 'test');
    }

    /** Closes both connections, drops the tables and removes the folder. */
    protected function tearDown(): void
    {
        if (isset($this->second)) {
            $this->second->close();
        }
        if (isset($this->first)) {
            $this->dropEverything($this->first);
            $this->first->close();
        }
        if ($this->folder !== '' && is_dir($this->folder)) {
            foreach (glob($this->folder . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->folder);
        }
    }

    /** While one writer's enqueue is unfinished, the other cannot add a job past the cap; afterwards it is refused. */
    public function testSecondWriterCannotOvershootTheCap(): void
    {
        $queueOne = new JobQueue($this->first, new SettingsRepository($this->first, new FixedClock(self::NOW)));
        $queueTwo = new JobQueue($this->second, new SettingsRepository($this->second, new FixedClock(self::NOW)));
        $blocked = false;
        $firstResult = $this->first->transaction(function (DatabaseGateway $db) use ($queueOne, $queueTwo, &$blocked): EnqueueResult {
            // Writer one adds the only job the cap allows; its transaction is still open.
            $added = $queueOne->enqueue($this->spec('2026-12-01'), self::NOW);
            // Writer two now tries for the same provider. It must wait (and give up with an error here) or be refused;
            // it must never add a second job.
            try {
                $result = $queueTwo->enqueue($this->spec('2026-12-02'), self::NOW);
                // Reaching here means writer two was NOT held back; the only acceptable answer is then a refusal.
                self::assertSame(EnqueueOutcome::Refused, $result->outcome);
            } catch (DatabaseException) {
                $blocked = true; // the engine made writer two wait for writer one's lock
            }
            return $added;
        });
        self::assertSame(EnqueueOutcome::Added, $firstResult->outcome);
        // Whatever happened in the middle, the cap held.
        self::assertSame(1, (int) $this->first->fetchValue('SELECT COUNT(*) FROM `jobs` WHERE `source_id` = ? AND `status` = ?', [$this->source, JobQueue::STATUS_QUEUED]));
        // Now that writer one has finished, writer two sees the full queue and is refused.
        $after = $queueTwo->enqueue($this->spec('2026-12-03'), self::NOW);
        self::assertSame(EnqueueOutcome::Refused, $after->outcome);
        self::assertSame(EnqueueResult::REASON_QUEUE_CAP, $after->reason);
        self::assertSame(1, (int) $this->first->fetchValue('SELECT COUNT(*) FROM `jobs` WHERE `source_id` = ?', [$this->source]));
        // The test only means something if writer two really was held back while writer one was unfinished.
        self::assertTrue($blocked, 'The second writer should have been made to wait for the first.');
    }

    /**
     * @param string $day The schedule day.
     * @return JobSpec A fetch_day job for the made-up provider.
     */
    private function spec(string $day): JobSpec
    {
        return new JobSpec(JobSpec::KIND_FETCH_DAY, $this->source, null, $day, 100, null);
    }
}
