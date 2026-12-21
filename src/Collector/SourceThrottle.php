<?php
/**
 * The source-wide wait after a 429 or 503 (collector design section 1, FETCH-ETIQUETTE section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Writes `source_state.retry_after_until`. With a Retry-After header the wait is exactly that. Without one the wait
 * is `throttle_seconds` (900 at first), which doubles each time up to 24 hours and is reset by CircuitBreaker::recordSuccess().
 * The provider's budget is halved for 24 hours as well.
 */
final class SourceThrottle
{
    /**
     * Longest wait before a person must be told, in seconds (24 hours).
     */
    public const LIMIT_SECONDS = 86400;

    /**
     * @param SourceStateStore $state The provider state rows.
     * @param TokenBucket $bucket The budget, halved after a throttle.
     */
    public function __construct(
        private readonly SourceStateStore $state, // state rows
        private readonly TokenBucket $bucket // budget
    ) {
    }

    /**
     * @param int $sourceId The provider's `sources.id`.
     * @return int|null Unix seconds before which nothing may be sent, or null when no wait is set.
     */
    public function retryAfterUntil(int $sourceId): ?int
    {
        // The stored wait.
        $row = $this->state->row($sourceId);
        if ($row['retry_after_until'] === null) {
            return null;
        }
        return (int) $row['retry_after_until'];
    }

    /**
     * @param int $sourceId The provider's `sources.id`.
     * @param int|null $retryAfterSeconds Seconds from the Retry-After header, or null when there was none.
     * @param int $nowSec Current Unix seconds.
     * @return ThrottleDecision The wait that was set.
     */
    public function record(int $sourceId, ?int $retryAfterSeconds, int $nowSec): ThrottleDecision
    {
        // The stored escalation step.
        $row = $this->state->row($sourceId);
        $step = (int) $row['throttle_seconds'];
        // The wait: exactly what the provider said, or the escalating default.
        $wait = $step;
        $nextStep = min(self::LIMIT_SECONDS, $step * 2);
        if ($retryAfterSeconds !== null) {
            $wait = $retryAfterSeconds;
            $nextStep = $step;
        }
        // Store the wait and the next step.
        $this->state->update($sourceId, ['retry_after_until' => $nowSec + $wait, 'throttle_seconds' => $nextStep]);
        // Half the budget for the next 24 hours.
        $this->bucket->halveUntil($sourceId, $nowSec + self::LIMIT_SECONDS);
        // Report.
        return new ThrottleDecision($wait, $nowSec + $wait, $wait > self::LIMIT_SECONDS);
    }
}
