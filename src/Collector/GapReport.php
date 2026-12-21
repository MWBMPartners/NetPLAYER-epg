<?php
/**
 * What one gap scan found and did (docs/COLLECTOR-DESIGN.md section 4).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Counts only: no channel names, no titles, nothing a person could be identified by. The same numbers go to
 * `audit_log` action `collector.gap_scan`.
 */
final readonly class GapReport
{
    /**
     * @param int $channels         Active channels that have at least one usable mapping.
     * @param int $gaps             Gaps found (uncovered spans at or above the minimum), over all those channels.
     * @param int $queued           New `fetch_day` jobs created.
     * @param int $alreadyQueued    Jobs that were already open (the queue merged them).
     * @param int $refused          Jobs the queue refused (a provider's own queue cap).
     * @param int $skippedOutOfReach Provider days left out because they are older than `pastDays` or further ahead than `maxDaysAhead`.
     * @param int $skippedByCap     Jobs left unqueued because `gaps.max_jobs_per_scan` was reached.
     * @param int $skippedNoProvider Mappings left out because no adapter is registered for the source.
     */
    public function __construct(
        public int $channels, // channels scanned
        public int $gaps, // gaps found
        public int $queued, // jobs added
        public int $alreadyQueued, // jobs already open
        public int $refused, // jobs refused by the queue
        public int $skippedOutOfReach, // days outside a provider's reach
        public int $skippedByCap, // jobs left over because of the scan cap
        public int $skippedNoProvider // mappings without an adapter
    ) {
    }
}
