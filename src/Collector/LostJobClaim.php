<?php
/**
 * Thrown when a worker acts on a job it no longer holds (collector design section 2).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use RuntimeException;

/**
 * The job is not `running` for this worker any more: its claim ran out and `recoverStale` took it back, or it was
 * finished elsewhere. The worker must stop working on that job and change nothing else for it.
 */
final class LostJobClaim extends RuntimeException
{
}
