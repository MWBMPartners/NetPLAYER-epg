<?php
/**
 * One kind of job (collector design section 2).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Does the work of one job kind. A handler decides how the job ended and says so with a JobResult; it never touches
 * the job's own queue row (the worker does that). Anything it throws is treated by the worker as a failed attempt.
 */
interface JobHandler
{
    /**
     * @param Job $job        The claimed job.
     * @param int $deadlineMs Unix milliseconds by which the handler must be finished.
     * @return JobResult How the job ended.
     */
    public function handle(Job $job, int $deadlineMs): JobResult;
}
