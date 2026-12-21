<?php
/**
 * The circuit breaker: an automatic pause after repeated failures (collector design section 1, FETCH-ETIQUETTE section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;

/**
 * Five failures in a row pause the provider for 30 minutes (`sources.paused_until`, state `open`). When the pause
 * ends, one trial request is allowed (`half_open`): success closes the breaker and resets the pause; failure reopens it
 * with the pause doubled, up to 24 hours. While a trial is in flight the provider stays paused for a short time, so
 * a second trial cannot start; if the trial never reports back, another is allowed after that time.
 */
final class CircuitBreaker
{
    /**
     * Failures in a row that open the breaker.
     */
    public const THRESHOLD = 5;

    /**
     * Longest pause, in seconds (24 hours).
     */
    public const MAX_PAUSE_SECONDS = 86400;

    /**
     * How long a trial request holds the provider, in seconds, before another trial may start.
     */
    public const TRIAL_SECONDS = 120;

    /**
     * @param DatabaseGateway $gateway The database.
     * @param SourceStateStore $state The provider state rows.
     * @param Clock $clock Source of `updated_at` times.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway, // database
        private readonly SourceStateStore $state, // state rows
        private readonly Clock $clock // time
    ) {
    }

    /**
     * Looks without changing anything.
     *
     * @param int $sourceId The provider's `sources.id`.
     * @param int $nowSec Current Unix seconds.
     * @return BreakerStatus The state, the pause end and whether a request may go.
     */
    public function peek(int $sourceId, int $nowSec): BreakerStatus
    {
        // The breaker's own row and the provider's pause time.
        $row = $this->state->row($sourceId);
        $pausedUntil = $this->pausedUntil($sourceId);
        // A pause still running blocks everything.
        $allowed = $pausedUntil === null || $pausedUntil <= $nowSec;
        // Report.
        return new BreakerStatus((string) $row['breaker_state'], $pausedUntil, $allowed);
    }

    /**
     * Called just before a request goes. If the breaker was open or half open and its pause has ended, this request
     * becomes the one trial: the state turns half_open and the provider is held for a short time.
     *
     * @param int $sourceId The provider's `sources.id`.
     * @param int $nowSec Current Unix seconds.
     */
    public function startTrial(int $sourceId, int $nowSec): void
    {
        // Only an open or half-open breaker needs a trial.
        $status = $this->peek($sourceId, $nowSec);
        if ($status->state === 'closed' || !$status->allowed) {
            return;
        }
        // Mark the trial and hold the provider until it reports back (or the hold runs out).
        $this->state->update($sourceId, ['breaker_state' => 'half_open']);
        $this->setPausedUntil($sourceId, $nowSec + self::TRIAL_SECONDS);
    }

    /**
     * A request worked (200, 304 or a normal "not published yet"): close the breaker and reset the escalation.
     *
     * @param int $sourceId The provider's `sources.id`.
     * @param int $nowSec Current Unix seconds.
     */
    public function recordSuccess(int $sourceId, int $nowSec): void
    {
        // Back to normal.
        $this->state->update($sourceId, [
            'breaker_state' => 'closed',
            'consecutive_failures' => 0,
            'breaker_pause_seconds' => SourceStateStore::INITIAL_PAUSE_SECONDS,
            'throttle_seconds' => SourceStateStore::INITIAL_THROTTLE_SECONDS,
            'last_success_at' => $nowSec,
        ]);
        // Lift any pause the breaker or its trial set.
        $this->setPausedUntil($sourceId, null);
    }

    /**
     * A request failed (a timeout, a 5xx, a 429 or 503, or a garbled reply).
     *
     * @param int $sourceId The provider's `sources.id`.
     * @param int $nowSec Current Unix seconds.
     * @return BreakerStatus The breaker afterwards.
     */
    public function recordFailure(int $sourceId, int $nowSec): BreakerStatus
    {
        // Current counters.
        $row = $this->state->row($sourceId);
        $failures = (int) $row['consecutive_failures'] + 1;
        $pause = (int) $row['breaker_pause_seconds'];
        $state = (string) $row['breaker_state'];
        // A failed trial reopens with the pause doubled (never above 24 hours).
        if ($state === 'half_open') {
            $pause = min(self::MAX_PAUSE_SECONDS, $pause * 2);
            $state = 'open';
            $this->setPausedUntil($sourceId, $nowSec + $pause);
        } elseif ($failures >= self::THRESHOLD && $state === 'closed') {
            // The fifth failure in a row opens the breaker with the current pause.
            $state = 'open';
            $this->setPausedUntil($sourceId, $nowSec + $pause);
        }
        // Store the new counters.
        $this->state->update($sourceId, [
            'breaker_state' => $state,
            'consecutive_failures' => $failures,
            'breaker_pause_seconds' => $pause,
            'last_failure_at' => $nowSec,
        ]);
        // Report.
        return $this->peek($sourceId, $nowSec);
    }

    /**
     * Pauses the provider until at least the given time (used for a Retry-After of more than 24 hours).
     * An existing longer pause is kept.
     *
     * @param int $sourceId The provider's `sources.id`.
     * @param int $untilSec Unix seconds.
     */
    public function pauseUntil(int $sourceId, int $untilSec): void
    {
        // Never shorten a pause.
        $existing = $this->pausedUntil($sourceId);
        if ($existing !== null && $existing >= $untilSec) {
            return;
        }
        $this->setPausedUntil($sourceId, $untilSec);
    }

    /**
     * @param int $sourceId The provider's `sources.id`.
     * @return int|null The provider's `paused_until`, or null.
     */
    private function pausedUntil(int $sourceId): ?int
    {
        // Read the provider row.
        $value = $this->gateway->fetchValue('SELECT `paused_until` FROM `sources` WHERE `id` = ?', [$sourceId]);
        // No pause.
        if ($value === null) {
            return null;
        }
        return (int) $value;
    }

    /**
     * @param int $sourceId The provider's `sources.id`.
     * @param int|null $untilSec New `paused_until`, or null to lift the pause.
     */
    private function setPausedUntil(int $sourceId, ?int $untilSec): void
    {
        // Write it with the time of the change.
        $this->gateway->update('sources', ['paused_until' => $untilSec, 'updated_at' => $this->clock->now()], ['id' => $sourceId]);
    }
}
