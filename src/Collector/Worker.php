<?php
/**
 * The time-boxed worker that one cron run starts (collector design section 2, "Worker::run").
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Database\SettingsRepository;
use Random\Randomizer;
use Throwable;

/**
 * One run: wait a random moment, take the lock, recover stuck jobs, plan, then claim and handle jobs for as long as
 * enough time is left, purge old snapshots, release the lock.
 *
 * The run's time box is `collector.run_seconds` (50 by default, never more than 55), counted from the process start
 * the caller passes in. No job is claimed with less than 15 seconds left; the purge needs 5. A job that throws never
 * stops the run: it is put back with a jittered back-off, and after `collector.max_attempts` attempts it becomes a
 * dead letter. If the lock cannot be renewed the run stops at once and leaves everything else alone.
 */
final class Worker
{
    /**
     * Most seconds a run may last, whatever the setting says (design: code maximum 55).
     */
    public const RUN_SECONDS_MAX = 55;

    /**
     * No job is claimed when fewer milliseconds than this are left.
     */
    public const CLAIM_MARGIN_MS = 15000;

    /**
     * The snapshot purge runs only when at least this many milliseconds are left.
     */
    public const PURGE_MARGIN_MS = 5000;

    /**
     * Seconds the worker lock lasts without being renewed.
     */
    public const LOCK_SECONDS = 90;

    /**
     * Seconds a claimed job stays reserved for this worker.
     */
    public const CLAIM_SECONDS = 70;

    /**
     * Most snapshots one run purges.
     */
    public const PURGE_LIMIT = 200;

    /**
     * Longest start-up wait, in milliseconds (0 to 10 seconds, so hosts are never hit exactly on the minute).
     */
    public const JITTER_MAX_MS = 10000;

    /**
     * @param JobQueue                  $queue    The job queue.
     * @param WorkerLock                $lock     The worker lock.
     * @param AllowedSources            $allowed  Which providers may be claimed for.
     * @param RefreshPlanner            $planner  Queues the fetches that are due.
     * @param SnapshotStore             $store    Purges old snapshots.
     * @param SettingsRepository        $settings Reads `collector.run_seconds`.
     * @param MilliClock                $clock    Time (a fake in tests).
     * @param Sleeper                   $sleeper  Waits (a fake in tests).
     * @param Randomizer                $random   Jitter and back-off randomness.
     * @param Redactor                  $redactor Hides secrets in error text before it is stored.
     * @param array<string, JobHandler> $handlers Job kind => handler.
     * @param string                    $workerId Names this process in the lock and on claimed jobs (1 to 64 printable characters).
     * @param int                       $jitterMaxMs Longest start-up wait; 0 turns it off (used by "run now" from the command line and by tests).
     */
    public function __construct(
        private readonly JobQueue $queue, // queue
        private readonly WorkerLock $lock, // lock
        private readonly AllowedSources $allowed, // allowed providers
        private readonly RefreshPlanner $planner, // planner
        private readonly SnapshotStore $store, // snapshots
        private readonly SettingsRepository $settings, // settings
        private readonly MilliClock $clock, // time
        private readonly Sleeper $sleeper, // waiting
        private readonly Randomizer $random, // randomness
        private readonly Redactor $redactor, // secret hiding
        private readonly array $handlers, // handlers by kind
        private readonly string $workerId, // this worker
        private readonly int $jitterMaxMs = self::JITTER_MAX_MS // start-up wait
    ) {
    }

    /**
     * Does one run.
     *
     * @param int $startedAtMs Unix milliseconds when the process started (the time box counts from here).
     * @return RunReport What the run did.
     */
    public function run(int $startedAtMs): RunReport
    {
        $report = new RunReport($startedAtMs);
        $runSeconds = $this->settings->getInt('collector.run_seconds');
        $runSeconds = max(1, min($runSeconds, self::RUN_SECONDS_MAX));
        $deadlineMs = $startedAtMs + $runSeconds * 1000;
        // Step 1: a random start-up wait, but never so long that no time is left to claim a job.
        $this->startUpWait($deadlineMs);
        // Step 2: the lock. A busy lock is normal (another run is still going): leave quietly.
        if (!$this->lock->tryAcquire(WorkerLock::WORKER, $this->workerId, $this->clock->now(), self::LOCK_SECONDS)) {
            $report->stopReason = RunReport::STOP_LOCK_BUSY;
            $report->endedAtMs = $this->clock->nowMs();
            return $report;
        }
        try {
            $this->work($report, $deadlineMs);
        } finally {
            // Step 6: release. If the lock was lost this deletes nothing, because the owner no longer matches.
            $this->lock->release(WorkerLock::WORKER, $this->workerId);
            $report->endedAtMs = $this->clock->nowMs();
        }
        return $report;
    }

    /**
     * @param int $deadlineMs The run's end.
     */
    private function startUpWait(int $deadlineMs): void
    {
        if ($this->jitterMaxMs < 1) {
            return;
        }
        $wait = $this->random->getInt(0, $this->jitterMaxMs);
        $room = $deadlineMs - self::CLAIM_MARGIN_MS - $this->clock->nowMs();
        if ($wait > $room) {
            $wait = max(0, $room);
        }
        if ($wait > 0) {
            $this->sleeper->sleepMs($wait);
        }
    }

    /**
     * Steps 3 to 5, with the lock held.
     *
     * @param RunReport $report     The report to fill in.
     * @param int       $deadlineMs The run's end.
     */
    private function work(RunReport $report, int $deadlineMs): void
    {
        // Step 3: stuck jobs, then the planner and the daily gap scan. A failure here must not stop the jobs.
        $report->recovered = $this->guard($report, 'recover_failed', fn (): int => $this->queue->recoverStale($this->clock->now()));
        $ids = $this->allowed->ids($this->clock->now());
        $report->planned = $this->guard($report, 'planner_failed', fn (): int => $this->planner->planIfDue($this->clock->now(), $ids));
        $queued = $this->guard($report, 'gap_scan_failed', fn (): int => (int) $this->planner->queueGapScanIfDue($this->clock->now(), $ids));
        $report->gapScanQueued = $queued === 1;
        // Step 4: claim and handle while enough time is left.
        while (true) {
            if ($deadlineMs - $this->clock->nowMs() < self::CLAIM_MARGIN_MS) {
                $report->stopReason = RunReport::STOP_TIME;
                break;
            }
            // Renewing first means a lost lock stops the run before another job is touched.
            if (!$this->lock->renew(WorkerLock::WORKER, $this->workerId, $this->clock->now(), self::LOCK_SECONDS)) {
                $report->stopReason = RunReport::STOP_LOCK_LOST;
                $report->lockLost = true;
                return; // no purge, no more writes: someone else owns the run now
            }
            $ids = $this->allowed->ids($this->clock->now());
            if ($ids === []) {
                $report->stopReason = RunReport::STOP_NO_SOURCES;
                break;
            }
            $job = $this->queue->claimNext($ids, $this->workerId, $this->clock->now(), self::CLAIM_SECONDS);
            if ($job === null) {
                $report->stopReason = RunReport::STOP_NO_JOBS;
                break;
            }
            $report->claimed++;
            $this->process($job, $deadlineMs, $report);
        }
        // Step 5: purge expired snapshots when there is time for it.
        if ($deadlineMs - $this->clock->nowMs() >= self::PURGE_MARGIN_MS) {
            $report->purged = $this->guard($report, 'purge_failed', fn (): int => $this->store->purgeExpired($this->clock->now(), self::PURGE_LIMIT));
        }
    }

    /**
     * Runs a part whose failure must not stop the run.
     *
     * @param RunReport    $report The report (gets a short note on failure).
     * @param string       $note   The note to add when it fails.
     * @param callable():int $part The part; it returns a count.
     * @return int The count, or 0 when it failed.
     */
    private function guard(RunReport $report, string $note, callable $part): int
    {
        try {
            return $part();
        } catch (Throwable $problem) {
            $report->notes[] = $note . ':' . $this->shortName($problem);
            return 0;
        }
    }

    /**
     * Hands one claimed job to its handler and writes the answer to the queue.
     *
     * @param Job       $job        The claimed job.
     * @param int       $deadlineMs The run's end.
     * @param RunReport $report     The report.
     */
    private function process(Job $job, int $deadlineMs, RunReport $report): void
    {
        if (!array_key_exists($job->kind, $this->handlers)) {
            $result = JobResult::bury('No handler is registered for this kind of job.');
        } else {
            try {
                $result = $this->handlers[$job->kind]->handle($job, $deadlineMs);
            } catch (Throwable $problem) {
                // One bad job never stops the run: it counts as a failed attempt.
                $report->crashed++;
                $result = JobResult::retryLater($this->describe($problem));
            }
        }
        try {
            $this->apply($job, $result, $report);
        } catch (LostJobClaim) {
            // Another worker or a stale recovery changed the job meanwhile; its result is theirs now.
            $report->lostClaims++;
        }
    }

    /**
     * @param Job       $job    The job.
     * @param JobResult $result How it ended.
     * @param RunReport $report The report.
     * @throws LostJobClaim When the job is no longer this worker's.
     */
    private function apply(Job $job, JobResult $result, RunReport $report): void
    {
        $now = $this->clock->now();
        if ($result->kind === JobResultKind::Done) {
            $this->queue->complete($job, $now);
            $report->done++;
            return;
        }
        if ($result->kind === JobResultKind::Defer) {
            $when = $now + 1;
            if ($result->nextTryAt !== null) {
                $when = max($result->nextTryAt, $now + 1);
            }
            $this->queue->defer($job, $when, $this->redactor->message($result->message), $now);
            $report->deferred++;
            return;
        }
        if ($result->kind === JobResultKind::Bury) {
            $this->queue->bury($job, $this->redactor->message($result->message), $now);
            $report->buried++;
            return;
        }
        // RetryLater: the handler's time, or a jittered back-off counted in attempts.
        $when = $now + Backoff::delaySeconds($job->attempts, $this->random);
        if ($result->nextTryAt !== null) {
            $when = max($result->nextTryAt, $now + 1);
        }
        $status = $this->queue->retryLater($job, $when, $this->redactor->message($result->message), $now);
        if ($status === JobQueue::STATUS_DEAD) {
            $report->buried++;
        } else {
            $report->retried++;
        }
    }

    /**
     * @param Throwable $problem What was thrown.
     * @return string The class name and a short, redacted message, for `jobs.last_error`.
     */
    private function describe(Throwable $problem): string
    {
        // Redact first, then cut, so the cut can never leave half a secret behind (#102).
        $clean = preg_replace('/[\x00-\x1F\x7F]/', ' ', $this->redactor->message($problem->getMessage()));
        if ($clean === null) {
            $clean = '';
        }
        return $this->shortName($problem) . ': ' . mb_substr($clean, 0, 300, 'UTF-8');
    }

    /**
     * @param Throwable $problem What was thrown.
     * @return string The class name without its namespace.
     */
    private function shortName(Throwable $problem): string
    {
        $parts = explode('\\', $problem::class);
        return $parts[count($parts) - 1];
    }
}
