<?php
/**
 * How a job handler says a job ended (collector design section 2).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * The four ways a job can end. The worker turns each into one JobQueue call.
 * Docs on enums: https://www.php.net/manual/en/language.enumerations.php
 */
enum JobResultKind: string
{
    /**
     * Finished: `JobQueue::complete()`.
     */
    case Done = 'done';

    /**
     * Failed for now, try again later: `JobQueue::retryLater()` (counts as an attempt; dead at the maximum).
     */
    case RetryLater = 'retry_later';

    /**
     * Not a failure, just not allowed yet: `JobQueue::defer()` (gives the attempt back).
     */
    case Defer = 'defer';

    /**
     * Cannot ever work, a person must look: `JobQueue::bury()` (dead letter).
     */
    case Bury = 'bury';
}
