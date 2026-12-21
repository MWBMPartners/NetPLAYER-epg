<?php
/**
 * What the circuit breaker says right now.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Immutable snapshot of a provider's breaker.
 */
final readonly class BreakerStatus
{
    /**
     * @param string $state One of closed, open or half_open.
     * @param int|null $pausedUntil Unix seconds until which the provider is paused, or null.
     * @param bool $allowed True when a request may go now (closed, or a pause that has ended so a trial may go).
     */
    public function __construct(
        public string $state, // breaker state
        public ?int $pausedUntil, // pause end
        public bool $allowed // may send
    ) {
    }
}
