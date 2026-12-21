<?php
/**
 * What one worker run did (collector design section 2, step 6).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Counters for one run. The worker fills it in; the command-line tool prints `summary()` as the single log line.
 * It holds counts and short codes only, never a secret or an address.
 */
final class RunReport
{
    /**
     * The run found no more jobs it was allowed to claim.
     */
    public const STOP_NO_JOBS = 'no_jobs';

    /**
     * Not enough time was left to claim another job.
     */
    public const STOP_TIME = 'time';

    /**
     * Another worker holds the lock; nothing was done.
     */
    public const STOP_LOCK_BUSY = 'lock_busy';

    /**
     * The lock could not be renewed (someone took it); the run stopped at once.
     */
    public const STOP_LOCK_LOST = 'lock_lost';

    /**
     * No provider is allowed to be asked for anything right now.
     */
    public const STOP_NO_SOURCES = 'no_sources';

    /**
     * @var string Why the run ended (one of the STOP_* constants).
     */
    public string $stopReason = '';

    /**
     * @var int Jobs found stuck in "running" and put back or buried.
     */
    public int $recovered = 0;

    /**
     * @var int Fetch jobs the planner added.
     */
    public int $planned = 0;

    /**
     * @var bool Whether today's gap scan was queued by this run.
     */
    public bool $gapScanQueued = false;

    /**
     * @var int Jobs claimed.
     */
    public int $claimed = 0;

    /**
     * @var int Jobs that finished.
     */
    public int $done = 0;

    /**
     * @var int Jobs put back for another try.
     */
    public int $retried = 0;

    /**
     * @var int Jobs put back without counting a failure.
     */
    public int $deferred = 0;

    /**
     * @var int Jobs that ended as dead letters.
     */
    public int $buried = 0;

    /**
     * @var int Handlers that threw (each also counts as retried or buried).
     */
    public int $crashed = 0;

    /**
     * @var int Jobs whose claim was lost before the result could be written.
     */
    public int $lostClaims = 0;

    /**
     * @var int Snapshots purged at the end.
     */
    public int $purged = 0;

    /**
     * @var bool True when the lock was lost during the run.
     */
    public bool $lockLost = false;

    /**
     * @var list<string> Short notes about parts that failed without stopping the run (class names only).
     */
    public array $notes = [];

    /**
     * @var int Unix milliseconds when the run ended.
     */
    public int $endedAtMs = 0;

    /**
     * @param int $startedAtMs Unix milliseconds when the process started.
     */
    public function __construct(public readonly int $startedAtMs)
    {
    }

    /**
     * @return bool True when something needs a person's eyes (a lost lock, a crashed or buried job, a failed part).
     */
    public function needsAttention(): bool
    {
        return $this->lockLost || $this->buried > 0 || $this->crashed > 0 || $this->lostClaims > 0 || $this->notes !== [];
    }

    /**
     * @return string The one-line summary written to the log.
     */
    public function summary(): string
    {
        $line = 'collector run: ended=' . $this->stopReason
            . ' claimed=' . $this->claimed
            . ' done=' . $this->done
            . ' retried=' . $this->retried
            . ' deferred=' . $this->deferred
            . ' buried=' . $this->buried
            . ' crashed=' . $this->crashed
            . ' lost_claims=' . $this->lostClaims
            . ' recovered=' . $this->recovered
            . ' planned=' . $this->planned
            . ' purged=' . $this->purged
            . ' elapsed_ms=' . max(0, $this->endedAtMs - $this->startedAtMs);
        if ($this->gapScanQueued) {
            $line .= ' gap_scan=queued';
        }
        if ($this->notes !== []) {
            $line .= ' notes=' . implode(',', $this->notes);
        }
        return $line;
    }
}
