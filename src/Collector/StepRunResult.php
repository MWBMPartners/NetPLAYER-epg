<?php
/**
 * What running the fetch steps of one job produced (collector design section 5, "Shared work").
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Either every step was fetched (bodies and snapshot ids are set) or the run stopped early (`stop` is set), or the
 * day is simply not published yet (`notPublished`).
 */
final readonly class StepRunResult
{
    /**
     * @param JobResult|null    $stop         How the job must end now, when a step could not be fetched.
     * @param string            $label        A short outcome word for `fetch_state` when the run stopped early.
     * @param bool              $notPublished True when the provider has not published the day yet.
     * @param FetchedBodies|null $bodies      Every step's body, when all were fetched.
     * @param list<int>         $snapshotIds  The snapshot behind each step, in step order.
     * @param bool              $allUnchanged True when every step was the same as the last time it was read.
     */
    public function __construct(
        public ?JobResult $stop, // early end
        public string $label, // outcome word
        public bool $notPublished, // not yet published
        public ?FetchedBodies $bodies, // bodies by step
        public array $snapshotIds, // snapshots by step
        public bool $allUnchanged // nothing new
    ) {
    }
}
