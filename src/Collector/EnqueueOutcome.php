<?php
/**
 * What happened when a job was queued (collector design section 2).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * The three results of `JobQueue::enqueue`.
 */
enum EnqueueOutcome: string
{
    /**
     * A new job row was created.
     */
    case Added = 'added';

    /**
     * An open job for the same provider, channel and day already existed (it may have been made more urgent).
     */
    case AlreadyQueued = 'already_queued';

    /**
     * Nothing was queued because a limit was reached.
     */
    case Refused = 'refused';
}
