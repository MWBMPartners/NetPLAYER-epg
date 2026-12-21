<?php
/**
 * The `gap_scan` job: run the nightly gap finder (collector design section 4).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * The scan only reads the guide and queues fetch jobs; it makes no request to a provider, so it needs no
 * politeness checks of its own (the queued jobs get them).
 */
final class GapScanHandler implements JobHandler
{
    /**
     * @param GapFinder  $finder The gap finder.
     * @param MilliClock $clock  Time.
     */
    public function __construct(
        private readonly GapFinder $finder, // gap finder
        private readonly MilliClock $clock // time
    ) {
    }

    /**
     * @param Job $job        The claimed job.
     * @param int $deadlineMs Unix milliseconds by which the handler must be finished (unused: the scan is quick).
     * @return JobResult How the job ended.
     */
    public function handle(Job $job, int $deadlineMs): JobResult
    {
        if ($job->kind !== JobSpec::KIND_GAP_SCAN) {
            return JobResult::bury('A gap_scan handler was given another kind of job.');
        }
        $report = $this->finder->scan($this->clock->now());
        return JobResult::done('gaps=' . $report->gaps . ' queued=' . $report->queued . ' already=' . $report->alreadyQueued . ' refused=' . $report->refused);
    }
}
