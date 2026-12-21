<?php
/**
 * Reads and creates the per-provider state row used by the breaker, the budget and the throttle (collector design section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;

/**
 * Owns the `source_state` row. One row per provider, created on first use with safe defaults. Only one worker runs
 * at a time (the `collector.worker` lock, design section 2), so a plain read then write is enough.
 */
final class SourceStateStore
{
    /**
     * First pause after the breaker opens, in seconds (30 minutes).
     */
    public const INITIAL_PAUSE_SECONDS = 1800;

    /**
     * First wait after a 429 or 503 that has no Retry-After, in seconds (15 minutes).
     */
    public const INITIAL_THROTTLE_SECONDS = 900;

    /**
     * @param DatabaseGateway $gateway The database.
     * @param Clock $clock Source of `updated_at` times.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway, // database
        private readonly Clock $clock // time
    ) {
    }

    /**
     * @param int $sourceId The provider's `sources.id`.
     * @return array<string, int|float|string|null> The row (created with defaults when missing). A `budget_refilled_ms`
     *         of 0 means the budget bucket has not been started yet.
     */
    public function row(int $sourceId): array
    {
        // Look for the row.
        $row = $this->gateway->fetchOne('SELECT * FROM `source_state` WHERE `source_id` = ?', [$sourceId]);
        // Found.
        if ($row !== null) {
            return $row;
        }
        // Create it: breaker closed, nothing failed, bucket not started, no legal hold.
        $this->gateway->insert('source_state', [
            'source_id' => $sourceId,
            'breaker_state' => 'closed',
            'consecutive_failures' => 0,
            'breaker_pause_seconds' => self::INITIAL_PAUSE_SECONDS,
            'throttle_seconds' => self::INITIAL_THROTTLE_SECONDS,
            'budget_milli' => 0,
            'budget_refilled_ms' => 0,
            'legal_hold' => false,
            'updated_at' => $this->clock->now(),
        ]);
        // Read it back so the caller sees the stored types.
        $created = $this->gateway->fetchOne('SELECT * FROM `source_state` WHERE `source_id` = ?', [$sourceId]);
        // A missing row right after the insert is a database fault.
        if ($created === null) {
            throw new \RuntimeException('The provider state row could not be created.');
        }
        return $created;
    }

    /**
     * @param int $sourceId The provider's `sources.id`.
     * @param array<string, int|float|string|bool|null> $set Columns to change.
     */
    public function update(int $sourceId, array $set): void
    {
        // Make sure the row exists first.
        $this->row($sourceId);
        // Every change stamps the time.
        $set['updated_at'] = $this->clock->now();
        // Write.
        $this->gateway->update('source_state', $set, ['source_id' => $sourceId]);
    }
}
