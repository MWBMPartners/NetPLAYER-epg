<?php
/**
 * The answer to "may I take one request from the budget?" (collector design section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Immutable result of TokenBucket::tryTake().
 */
final readonly class BudgetDecision
{
    /**
     * @param bool $taken True when one request's worth was taken.
     * @param int $refillAtMs When one request's worth will be available (Unix milliseconds); the current time when taken.
     */
    public function __construct(
        public bool $taken, // was it taken
        public int $refillAtMs // when it will be available
    ) {
    }
}
