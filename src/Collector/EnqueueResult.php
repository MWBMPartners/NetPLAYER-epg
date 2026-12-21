<?php
/**
 * The result of queueing a job (collector design section 2).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Outcome plus the job id (when there is one) and the reason (when refused).
 */
final readonly class EnqueueResult
{
    /**
     * Refused because the provider already has the most queued jobs allowed (threat model T6).
     */
    public const REASON_QUEUE_CAP = 'queue_cap';

    /**
     * Refused because "run now" was used too often this hour.
     */
    public const REASON_RUN_NOW_LIMIT = 'run_now_limit';

    /**
     * @param EnqueueOutcome $outcome What happened.
     * @param int|null       $jobId   The new or existing job id; null when refused.
     * @param string         $reason  One of the REASON_* constants when refused, otherwise an empty string.
     */
    public function __construct(
        public EnqueueOutcome $outcome, // result
        public ?int $jobId, // job id or null
        public string $reason // refusal reason or ''
    ) {
    }
}
