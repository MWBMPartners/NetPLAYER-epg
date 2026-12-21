<?php
/**
 * The job queue kept in the `jobs` table (collector design section 2, issue #31).
 *
 * Every state change is one guarded statement, or one transaction, so two workers can never both own a job. Only
 * the DatabaseGateway interface is used and every value (statuses and numbers too) is bound.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Exception\ConstraintViolationException;
use NetPlayerEpg\Database\Engine;
use NetPlayerEpg\Database\Exception\DatabaseException;
use NetPlayerEpg\Database\SettingsRepository;

/**
 * Queue of collector jobs. A job moves queued, running, then done or dead; see the table in the design.
 */
final class JobQueue
{
    /**
     * Job waiting to run.
     */
    public const STATUS_QUEUED = 'queued';

    /**
     * Job claimed by a worker.
     */
    public const STATUS_RUNNING = 'running';

    /**
     * Job finished successfully.
     */
    public const STATUS_DONE = 'done';

    /**
     * Job failed for good and has a dead-letter row.
     */
    public const STATUS_DEAD = 'dead';

    /**
     * The audit action written for each accepted "run now" request.
     */
    public const AUDIT_RUN_NOW = 'collector.run_now';

    /**
     * Longest saved error text, in characters (the column holds 1000).
     */
    public const ERROR_MAX_CHARS = 1000;

    /**
     * Candidates looked at in one claim attempt (others may win some of them).
     */
    private const CLAIM_BATCH = 10;

    /**
     * Stale jobs handled in one `recoverStale` call (the rest wait for the next run).
     */
    private const STALE_BATCH = 200;

    /**
     * Length of the "run now" counting window, in seconds.
     */
    private const RUN_NOW_WINDOW = 3600;

    /**
     * Longest worker id, in characters (the column holds 64).
     */
    private const WORKER_ID_MAX = 64;

    /**
     * Longest actor label, in characters (the audit column holds 100).
     */
    private const ACTOR_MAX = 100;

    /**
     * Error text saved when a worker vanished.
     */
    private const STALE_ERROR = 'The worker stopped before finishing this job (its claim ran out).';

    /**
     * Every `jobs` column the value object needs.
     */
    private const COLUMNS = '`id`, `kind`, `source_id`, `channel_id`, `target_day`, `dedupe_key`, `status`, `priority`, `attempts`, `max_attempts`, `next_try_at`, `locked_by`, `locked_until`, `last_error`, `payload_json`, `finished_at`';

    /**
     * @param DatabaseGateway    $gateway  The database to use.
     * @param SettingsRepository $settings Source of `collector.max_queued_per_source`, `collector.run_now_per_hour`
     *                                     and `collector.max_attempts`, read each time (never cached).
     */
    public function __construct(
        private readonly DatabaseGateway $gateway, // database
        private readonly SettingsRepository $settings // limits
    ) {
    }

    /**
     * Queues a job. When an open job for the same provider, channel and day exists, nothing is added; a queued one
     * that is less urgent is made more urgent.
     *
     * @param JobSpec  $spec      What to queue.
     * @param int      $now       Current time, Unix seconds.
     * @param int|null $notBefore Earliest time the new job may run, or null for "now". It applies only to a job that is
     *                            added: an open job keeps its own time (the refresh planner uses it to spread a first back-fill).
     * @return EnqueueResult Added, AlreadyQueued or Refused (queue cap).
     */
    public function enqueue(JobSpec $spec, int $now, ?int $notBefore = null): EnqueueResult
    {
        // One transaction, so the count, the check and the insert cannot be split by another writer.
        $result = $this->gateway->transaction(function (DatabaseGateway $db) use ($spec, $now, $notBefore): EnqueueResult {
            return $this->enqueueIn($db, $spec, $now, $notBefore);
        });
        return $result; // typed by enqueueIn
    }

    /**
     * Queues a job for a person who pressed "run now": priority 10, at most `collector.run_now_per_hour` per hour,
     * and one audit row for every accepted request. It only queues; the worker still obeys every politeness rule.
     *
     * @param JobSpec $spec       What to queue (its priority is replaced by 10).
     * @param string  $actorLabel Who asked (1 to 100 characters; shown in the audit log).
     * @param int     $now        Current time, Unix seconds.
     * @return EnqueueResult Added, AlreadyQueued or Refused (queue cap or run-now limit).
     * @throws InvalidArgumentException When the label is empty or longer than 100 characters.
     */
    public function enqueueRunNow(JobSpec $spec, string $actorLabel, int $now): EnqueueResult
    {
        if ($actorLabel === '' || mb_strlen($actorLabel, 'UTF-8') > self::ACTOR_MAX) {
            throw new InvalidArgumentException('The actor label must be 1 to 100 characters.');
        }
        $urgent = $spec->withPriority(JobSpec::PRIORITY_RUN_NOW);
        $result = $this->gateway->transaction(function (DatabaseGateway $db) use ($urgent, $actorLabel, $now): EnqueueResult {
            // Count the accepted requests in the last hour. Refused ones are not written, so they do not count.
            $limit = $this->settings->getInt('collector.run_now_per_hour');
            $used = (int) $db->fetchValue(
                'SELECT COUNT(*) FROM `audit_log` WHERE `action` = ? AND `occurred_at` > ?',
                [self::AUDIT_RUN_NOW, $now - self::RUN_NOW_WINDOW],
            );
            if ($used >= $limit) {
                return new EnqueueResult(EnqueueOutcome::Refused, null, EnqueueResult::REASON_RUN_NOW_LIMIT);
            }
            $queued = $this->enqueueIn($db, $urgent, $now);
            if ($queued->jobId !== null) {
                // Details hold only the key and the outcome, never a secret.
                $details = json_encode(['dedupe_key' => $urgent->dedupeKey(), 'outcome' => $queued->outcome->value], JSON_THROW_ON_ERROR);
                $db->insert('audit_log', [
                    'occurred_at' => $now,
                    'actor_type' => 'admin',
                    'actor_id' => null,
                    'actor_label' => $actorLabel,
                    'action' => self::AUDIT_RUN_NOW,
                    'target_type' => 'job',
                    'target_id' => (string) $queued->jobId,
                    'details_json' => $details,
                ]);
            }
            return $queued;
        });
        return $result; // typed by the closure
    }

    /**
     * Claims the most urgent due job for one of the allowed providers. Nothing is claimed for an empty list.
     * The claim is one guarded UPDATE that must change exactly one row, so two workers cannot both win.
     *
     * @param list<int> $sourceIds   Providers the worker may serve right now (worked out by the caller).
     * @param string    $workerId    Who is claiming (1 to 64 characters).
     * @param int       $now         Current time, Unix seconds.
     * @param int       $lockSeconds How long the claim lasts before `recoverStale` may take the job back.
     * @return Job|null The claimed job (status running, attempts already counted), or null when none is due.
     * @throws InvalidArgumentException When an argument cannot be used.
     */
    public function claimNext(array $sourceIds, string $workerId, int $now, int $lockSeconds): ?Job
    {
        if ($workerId === '' || strlen($workerId) > self::WORKER_ID_MAX) {
            throw new InvalidArgumentException('The worker id must be 1 to 64 characters.');
        }
        if ($lockSeconds < 1) {
            throw new InvalidArgumentException('The claim must last at least one second.');
        }
        if ($sourceIds === []) {
            return null; // no provider is allowed, so nothing may be claimed
        }
        foreach ($sourceIds as $sourceId) {
            if ($sourceId < 1) {
                throw new InvalidArgumentException('Source ids must be 1 or more.');
            }
        }
        // One placeholder per allowed provider. Only "?" characters are joined, never a value.
        $marks = implode(', ', array_fill(0, count($sourceIds), '?'));
        $params = [self::STATUS_QUEUED, $now];
        foreach ($sourceIds as $sourceId) {
            $params[] = $sourceId;
        }
        $params[] = self::CLAIM_BATCH;
        $candidates = $this->gateway->fetchAll(
            'SELECT `id` FROM `jobs` WHERE `status` = ? AND `next_try_at` <= ? AND `source_id` IN (' . $marks . ') ORDER BY `priority`, `next_try_at`, `id` LIMIT ?',
            $params,
        );
        foreach ($candidates as $candidate) {
            $id = (int) $candidate['id'];
            // The status test makes the claim exclusive: only one UPDATE can see "queued".
            $changed = $this->gateway->execute(
                'UPDATE `jobs` SET `status` = ?, `attempts` = `attempts` + ?, `locked_by` = ?, `locked_until` = ?, `updated_at` = ? WHERE `id` = ? AND `status` = ?',
                [self::STATUS_RUNNING, 1, $workerId, $now + $lockSeconds, $now, $id, self::STATUS_QUEUED],
            );
            if ($changed === 1) {
                $row = $this->gateway->fetchOne('SELECT ' . self::COLUMNS . ' FROM `jobs` WHERE `id` = ?', [$id]);
                if ($row !== null) {
                    return Job::fromRow($row);
                }
            }
            // Someone else took this one; try the next candidate.
        }
        return null;
    }

    /**
     * running to done. Clears the open-job key, the claim and the last error, so the same work may be queued again.
     *
     * @param Job $job The job as returned by claimNext.
     * @param int $now Current time, Unix seconds.
     * @throws LostJobClaim When the job is no longer running for this worker.
     */
    public function complete(Job $job, int $now): void
    {
        $changed = $this->gateway->update(
            'jobs',
            [
                'status' => self::STATUS_DONE,
                'finished_at' => $now,
                'dedupe_key' => null,
                'locked_by' => null,
                'locked_until' => null,
                'last_error' => null,
                'updated_at' => $now,
            ],
            ['id' => $job->id, 'status' => self::STATUS_RUNNING, 'locked_by' => $this->holder($job)],
        );
        if ($changed !== 1) {
            throw new LostJobClaim('Job ' . $job->id . ' is not running for this worker.');
        }
    }

    /**
     * running to queued, counting the attempt as a failure. When the attempts are used up the job is buried
     * instead (a dead-letter row is written in the same transaction).
     *
     * @param Job    $job       The job as returned by claimNext.
     * @param int    $nextTryAt Earliest time to try again (Unix seconds).
     * @param string $error     Redacted error text; cut to 1000 characters.
     * @param int    $now       Current time, Unix seconds.
     * @return string STATUS_QUEUED, or STATUS_DEAD when no attempts were left.
     * @throws LostJobClaim When the job is no longer running for this worker.
     */
    public function retryLater(Job $job, int $nextTryAt, string $error, int $now): string
    {
        $status = $this->gateway->transaction(function (DatabaseGateway $db) use ($job, $nextTryAt, $error, $now): string {
            $row = $this->lockedRow($db, $job); // checks the claim
            if ($row->attempts >= $row->maxAttempts) {
                $this->buryIn($db, $row, $error, $now); // no attempts left
                return self::STATUS_DEAD;
            }
            $this->requeueIn($db, $row, $nextTryAt, $error, $now, 0);
            return self::STATUS_QUEUED;
        });
        return (string) $status;
    }

    /**
     * running to queued without counting a failure (the attempt is given back). Used when the provider is switched
     * off, paused, out of budget or the run is out of time.
     *
     * @param Job    $job       The job as returned by claimNext.
     * @param int    $nextTryAt Earliest time to try again (Unix seconds).
     * @param string $reason    Why it was put back; cut to 1000 characters.
     * @param int    $now       Current time, Unix seconds.
     * @throws LostJobClaim When the job is no longer running for this worker.
     */
    public function defer(Job $job, int $nextTryAt, string $reason, int $now): void
    {
        $this->gateway->transaction(function (DatabaseGateway $db) use ($job, $nextTryAt, $reason, $now): void {
            $row = $this->lockedRow($db, $job); // checks the claim
            $this->requeueIn($db, $row, $nextTryAt, $reason, $now, 1);
        });
    }

    /**
     * running to dead, and a `dead_letters` row, in one transaction: if either write fails neither is kept.
     *
     * @param Job    $job   The job as returned by claimNext.
     * @param string $error Redacted error text; cut to 1000 characters.
     * @param int    $now   Current time, Unix seconds.
     * @return int The new dead-letter id.
     * @throws LostJobClaim      When the job is no longer running for this worker.
     * @throws DatabaseException When a write fails; both changes are rolled back.
     */
    public function bury(Job $job, string $error, int $now): int
    {
        $id = $this->gateway->transaction(function (DatabaseGateway $db) use ($job, $error, $now): int {
            $row = $this->lockedRow($db, $job); // checks the claim
            return $this->buryIn($db, $row, $error, $now);
        });
        return (int) $id;
    }

    /**
     * Takes back running jobs whose claim has run out (the worker crashed). The crashed attempt stays counted, so a
     * job that keeps crashing its worker ends as a dead letter instead of looping for ever (threat model T6).
     *
     * @param int $now Current time, Unix seconds.
     * @return int Jobs handled (put back in the queue or buried). At most 200 per call.
     */
    public function recoverStale(int $now): int
    {
        $rows = $this->gateway->fetchAll(
            'SELECT `id` FROM `jobs` WHERE `status` = ? AND (`locked_until` IS NULL OR `locked_until` < ?) ORDER BY `id` LIMIT ?',
            [self::STATUS_RUNNING, $now, self::STALE_BATCH],
        );
        $handled = 0;
        foreach ($rows as $candidate) {
            $id = (int) $candidate['id'];
            $done = $this->gateway->transaction(function (DatabaseGateway $db) use ($id, $now): bool {
                // Read again inside the transaction: the job may have been completed or renewed meanwhile.
                $fresh = $db->fetchOne('SELECT ' . self::COLUMNS . ' FROM `jobs` WHERE `id` = ?', [$id]);
                if ($fresh === null) {
                    return false;
                }
                $row = Job::fromRow($fresh);
                if ($row->status !== self::STATUS_RUNNING || ($row->lockedUntil !== null && $row->lockedUntil >= $now)) {
                    return false; // no longer stale
                }
                if ($row->attempts >= $row->maxAttempts) {
                    $this->buryIn($db, $row, self::STALE_ERROR, $now);
                    return true;
                }
                $this->requeueIn($db, $row, $now, self::STALE_ERROR, $now, 0);
                return true;
            });
            if ($done === true) {
                $handled++;
            }
        }
        return $handled;
    }

    /**
     * Reads one job.
     *
     * @param int $id Job id.
     * @return Job|null The job, or null when there is none.
     */
    public function find(int $id): ?Job
    {
        $row = $this->gateway->fetchOne('SELECT ' . self::COLUMNS . ' FROM `jobs` WHERE `id` = ?', [$id]);
        if ($row === null) {
            return null;
        }
        return Job::fromRow($row);
    }

    /**
     * Enqueue work, run inside a transaction the caller opened.
     *
     * @param DatabaseGateway $db   The transaction's gateway.
     * @param JobSpec         $spec What to queue.
     * @param int             $now  Current time.
     * @param int|null        $notBefore Earliest run time for a job that is added, or null for "now".
     * @return EnqueueResult The result.
     */
    private function enqueueIn(DatabaseGateway $db, JobSpec $spec, int $now, ?int $notBefore = null): EnqueueResult
    {
        // A job never runs before it is created; a null or earlier time means "now".
        $firstTry = $now;
        if ($notBefore !== null && $notBefore > $now) {
            $firstTry = $notBefore;
        }
        $key = $spec->dedupeKey();
        // MySQL / MariaDB: take a row lock on the provider's `sources` row FIRST, before any read. Another enqueue
        // for the same provider waits here until this transaction ends, so every read below (the duplicate check
        // and the count) is a locking read that sees all committed rows, not an older snapshot (issue #101).
        // SQLite: the transaction began with BEGIN IMMEDIATE, so this connection is the only writer until it ends.
        // Docs: https://dev.mysql.com/doc/refman/8.4/en/innodb-locking-reads.html
        $locking = $db->engine() === Engine::MySql;
        if ($locking) {
            $db->fetchValue('SELECT `id` FROM `sources` WHERE `id` = ? FOR UPDATE', [$spec->sourceId]);
        }
        // An open job with this key (queued or running) means the work is already in hand.
        $existing = $this->findOpen($db, $key, $locking);
        if ($existing !== null) {
            return $this->bump($db, $existing, $spec, $now);
        }
        // Refuse when the provider already has too many queued jobs (threat model T6, issue #101). The lock taken
        // above keeps the count and the insert together, so two writers cannot both see room for one more.
        $countSql = 'SELECT COUNT(*) FROM `jobs` WHERE `source_id` = ? AND `status` = ?';
        if ($locking) {
            $countSql .= ' FOR UPDATE';
        }
        $max = $this->settings->getInt('collector.max_queued_per_source');
        $queued = (int) $db->fetchValue($countSql, [$spec->sourceId, self::STATUS_QUEUED]);
        if ($queued >= $max) {
            return new EnqueueResult(EnqueueOutcome::Refused, null, EnqueueResult::REASON_QUEUE_CAP);
        }
        try {
            $id = $db->insert('jobs', [
                'kind' => $spec->kind,
                'source_id' => $spec->sourceId,
                'channel_id' => $spec->channelId,
                'target_day' => $spec->targetDay,
                'dedupe_key' => $key,
                'status' => self::STATUS_QUEUED,
                'priority' => $spec->priority,
                'attempts' => 0,
                'max_attempts' => $this->settings->getInt('collector.max_attempts'),
                'next_try_at' => $firstTry,
                'payload_json' => $spec->payloadJson,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (ConstraintViolationException $e) {
            // Another writer queued the same key between our check and our insert: treat it as already queued.
            if ($e->kind() !== ConstraintViolationException::KIND_UNIQUE) {
                throw $e; // a missing provider or channel is a real error
            }
            $raced = $this->findOpen($db, $key, $locking);
            if ($raced === null) {
                throw $e;
            }
            return $this->bump($db, $raced, $spec, $now);
        }
        return new EnqueueResult(EnqueueOutcome::Added, $id, '');
    }

    /**
     * @param DatabaseGateway $db  The transaction's gateway.
     * @param string          $key The dedupe key.
     * @param bool            $locking True on MySQL / MariaDB: read the latest committed row, not an older snapshot.
     * @return Job|null The open job with that key.
     */
    private function findOpen(DatabaseGateway $db, string $key, bool $locking = false): ?Job
    {
        $sql = 'SELECT ' . self::COLUMNS . ' FROM `jobs` WHERE `dedupe_key` = ?';
        if ($locking) {
            $sql .= ' FOR UPDATE';
        }
        $row = $db->fetchOne($sql, [$key]);
        if ($row === null) {
            return null;
        }
        return Job::fromRow($row);
    }

    /**
     * Makes a queued job more urgent when the new request is more urgent. A running job is left alone. A job
     * waiting out a retry back-off keeps its wait (so a person cannot defeat the back-off); a job that has not
     * been tried yet may be pulled forward to now.
     *
     * @param DatabaseGateway $db       The transaction's gateway.
     * @param Job             $existing The open job.
     * @param JobSpec         $spec     The new request.
     * @param int             $now      Current time.
     * @return EnqueueResult AlreadyQueued with the existing id.
     */
    private function bump(DatabaseGateway $db, Job $existing, JobSpec $spec, int $now): EnqueueResult
    {
        if ($existing->status === self::STATUS_QUEUED && $existing->priority > $spec->priority) {
            $nextTry = $existing->nextTryAt;
            if ($existing->attempts === 0 && $nextTry > $now) {
                $nextTry = $now; // never tried: no back-off to respect
            }
            // The status and priority tests stop a racing claim or bump from being overwritten.
            $db->update(
                'jobs',
                ['priority' => $spec->priority, 'next_try_at' => $nextTry, 'updated_at' => $now],
                ['id' => $existing->id, 'status' => self::STATUS_QUEUED, 'priority' => $existing->priority],
            );
        }
        return new EnqueueResult(EnqueueOutcome::AlreadyQueued, $existing->id, '');
    }

    /**
     * Reads the job's current row and proves this worker still holds it.
     *
     * @param DatabaseGateway $db  The transaction's gateway.
     * @param Job             $job The job the caller thinks it holds.
     * @return Job The current row.
     * @throws LostJobClaim When the job is not running for this worker.
     */
    private function lockedRow(DatabaseGateway $db, Job $job): Job
    {
        $row = $db->fetchOne('SELECT ' . self::COLUMNS . ' FROM `jobs` WHERE `id` = ?', [$job->id]);
        if ($row === null) {
            throw new LostJobClaim('Job ' . $job->id . ' does not exist.');
        }
        $current = Job::fromRow($row);
        if ($current->status !== self::STATUS_RUNNING || $current->lockedBy !== $this->holder($job)) {
            throw new LostJobClaim('Job ' . $job->id . ' is not running for this worker.');
        }
        return $current;
    }

    /**
     * @param Job $job A claimed job.
     * @return string The worker id it was claimed by.
     * @throws InvalidArgumentException When the job carries no worker id (it was never claimed).
     */
    private function holder(Job $job): string
    {
        if ($job->lockedBy === null) {
            throw new InvalidArgumentException('The job was not claimed by a worker.');
        }
        return $job->lockedBy;
    }

    /**
     * Writes running to queued.
     *
     * @param DatabaseGateway $db          The transaction's gateway.
     * @param Job             $row         The current row (already proven to be held).
     * @param int             $nextTryAt   Earliest next try.
     * @param string          $text        Error or reason text.
     * @param int             $now         Current time.
     * @param int             $giveBack    Attempts to give back (0 for a failure, 1 for a deferral).
     * @throws LostJobClaim When the guarded update changes no row.
     */
    private function requeueIn(DatabaseGateway $db, Job $row, int $nextTryAt, string $text, int $now, int $giveBack): void
    {
        // The where map also pins the attempt count and the claim, so a change by anyone else makes this match nothing.
        $changed = $db->update(
            'jobs',
            [
                'status' => self::STATUS_QUEUED,
                'attempts' => $row->attempts - $giveBack,
                'next_try_at' => $nextTryAt,
                'last_error' => $this->cut($text),
                'locked_by' => null,
                'locked_until' => null,
                'updated_at' => $now,
            ],
            ['id' => $row->id, 'status' => self::STATUS_RUNNING, 'attempts' => $row->attempts, 'locked_by' => $row->lockedBy],
        );
        if ($changed !== 1) {
            throw new LostJobClaim('Job ' . $row->id . ' changed while it was being put back.');
        }
    }

    /**
     * Writes running to dead and the dead-letter row.
     *
     * @param DatabaseGateway $db    The transaction's gateway.
     * @param Job             $row   The current row (already proven to be held).
     * @param string          $error Redacted error text.
     * @param int             $now   Current time.
     * @return int The dead-letter id.
     * @throws LostJobClaim When the guarded update changes no row.
     */
    private function buryIn(DatabaseGateway $db, Job $row, string $error, int $now): int
    {
        $text = $this->cut($error);
        $changed = $db->update(
            'jobs',
            [
                'status' => self::STATUS_DEAD,
                'finished_at' => $now,
                'dedupe_key' => null,
                'locked_by' => null,
                'locked_until' => null,
                'last_error' => $text,
                'updated_at' => $now,
            ],
            ['id' => $row->id, 'status' => self::STATUS_RUNNING, 'attempts' => $row->attempts, 'locked_by' => $row->lockedBy],
        );
        if ($changed !== 1) {
            throw new LostJobClaim('Job ' . $row->id . ' changed while it was being buried.');
        }
        return $db->insert('dead_letters', [
            'job_id' => $row->id,
            'kind' => $row->kind,
            'source_id' => $row->sourceId,
            'channel_id' => $row->channelId,
            'target_day' => $row->targetDay,
            'payload_json' => $row->payloadJson,
            'attempts' => $row->attempts,
            'last_error' => $text,
            'failed_at' => $now,
        ]);
    }

    /**
     * @param string $text Any text.
     * @return string Valid UTF-8, at most 1000 characters.
     */
    private function cut(string $text): string
    {
        // mb_scrub replaces broken byte sequences, so the database never sees invalid UTF-8.
        return mb_substr(mb_scrub($text, 'UTF-8'), 0, self::ERROR_MAX_CHARS, 'UTF-8');
    }
}
