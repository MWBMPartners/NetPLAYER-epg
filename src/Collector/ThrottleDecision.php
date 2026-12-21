<?php
/**
 * What a 429 or 503 means for the next wait.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Immutable result of SourceThrottle::record().
 */
final readonly class ThrottleDecision
{
    /**
     * @param int $waitSeconds How long to wait (from Retry-After, or the escalating default).
     * @param int $retryAtSec Unix seconds before which nothing may be sent to the provider.
     * @param bool $overLimit True when the wait is longer than 24 hours: the provider must be paused and a person told.
     */
    public function __construct(
        public int $waitSeconds, // wait
        public int $retryAtSec, // not before
        public bool $overLimit // longer than a day
    ) {
    }
}
