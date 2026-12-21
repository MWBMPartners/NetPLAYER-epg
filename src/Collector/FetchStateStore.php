<?php
/**
 * Remembers what was last fetched for each provider, channel and day (collector design section 2, RefreshPlanner).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Database\DatabaseGateway;

/**
 * Reads and writes the `fetch_state` table. Every value is bound.
 */
final class FetchStateStore
{
    /**
     * Outcome words (the column holds 20 characters at most).
     */
    public const OUTCOME_OK = 'ok';

    /**
     * The reply was the same as the one already read for this day.
     */
    public const OUTCOME_UNCHANGED = 'unchanged';

    /**
     * The provider has not published the day yet.
     */
    public const OUTCOME_NOT_PUBLISHED = 'not_published';

    /**
     * The removal guard held the day for a person.
     */
    public const OUTCOME_HELD = 'held_for_review';

    /**
     * The reply could not be read.
     */
    public const OUTCOME_GARBLED = 'garbled';

    /**
     * Most characters of an outcome word.
     */
    private const OUTCOME_MAX = 20;

    /**
     * @param DatabaseGateway $gateway The database.
     */
    public function __construct(private readonly DatabaseGateway $gateway)
    {
    }

    /**
     * Notes that an attempt is starting.
     *
     * @param int    $sourceId  Provider.
     * @param int    $channelId Channel.
     * @param string $day       Schedule day, YYYY-MM-DD.
     * @param int    $now       Unix seconds.
     */
    public function recordAttempt(int $sourceId, int $channelId, string $day, int $now): void
    {
        $this->gateway->upsert(
            'fetch_state',
            ['source_id' => $sourceId, 'channel_id' => $channelId, 'target_day' => $day, 'last_attempt_at' => $now],
            ['source_id', 'channel_id', 'target_day'],
            ['last_attempt_at'],
        );
    }

    /**
     * Notes how an attempt ended. A success also sets the success time and the snapshot.
     *
     * @param int      $sourceId   Provider.
     * @param int      $channelId  Channel.
     * @param string   $day        Schedule day, YYYY-MM-DD.
     * @param string   $outcome    A short outcome word (20 characters at most).
     * @param bool     $success    True when the day was read and written (or already was).
     * @param int|null $snapshotId The snapshot read, when there is one.
     * @param int      $now        Unix seconds.
     * @throws InvalidArgumentException When the outcome word is empty or too long.
     */
    public function recordOutcome(int $sourceId, int $channelId, string $day, string $outcome, bool $success, ?int $snapshotId, int $now): void
    {
        if ($outcome === '' || strlen($outcome) > self::OUTCOME_MAX) {
            throw new InvalidArgumentException('The outcome word must be 1 to 20 characters.');
        }
        $row = [
            'source_id' => $sourceId,
            'channel_id' => $channelId,
            'target_day' => $day,
            'last_attempt_at' => $now,
            'last_outcome' => $outcome,
        ];
        $update = ['last_attempt_at', 'last_outcome'];
        if ($success) {
            $row['last_success_at'] = $now;
            $update[] = 'last_success_at';
        }
        if ($snapshotId !== null && $success) {
            $row['last_snapshot_id'] = $snapshotId;
            $update[] = 'last_snapshot_id';
        }
        $this->gateway->upsert('fetch_state', $row, ['source_id', 'channel_id', 'target_day'], $update);
    }

    /**
     * @param int    $sourceId  Provider.
     * @param int    $channelId Channel.
     * @param string $day       Schedule day, YYYY-MM-DD.
     * @return array{last_attempt_at: int|null, last_success_at: int|null, last_outcome: string|null, last_snapshot_id: int|null}|null The row, or null.
     */
    public function find(int $sourceId, int $channelId, string $day): ?array
    {
        $row = $this->gateway->fetchOne(
            'SELECT `last_attempt_at`, `last_success_at`, `last_outcome`, `last_snapshot_id` FROM `fetch_state` WHERE `source_id` = ? AND `channel_id` = ? AND `target_day` = ?',
            [$sourceId, $channelId, $day],
        );
        if ($row === null) {
            return null;
        }
        return self::typed($row);
    }

    /**
     * Reads every row of one provider in a span of days, for the planner.
     *
     * @param int    $sourceId Provider.
     * @param string $fromDay  First day, YYYY-MM-DD.
     * @param string $toDay    Last day, YYYY-MM-DD.
     * @return array<string, array{last_attempt_at: int|null, last_success_at: int|null, last_outcome: string|null, last_snapshot_id: int|null}> Rows keyed "channelId:day".
     */
    public function window(int $sourceId, string $fromDay, string $toDay): array
    {
        $rows = $this->gateway->fetchAll(
            'SELECT `channel_id`, `target_day`, `last_attempt_at`, `last_success_at`, `last_outcome`, `last_snapshot_id` FROM `fetch_state` WHERE `source_id` = ? AND `target_day` >= ? AND `target_day` <= ?',
            [$sourceId, $fromDay, $toDay],
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['channel_id'] . ':' . (string) $row['target_day']] = self::typed($row);
        }
        return $out;
    }

    /**
     * @param array<string, int|float|string|null> $row A database row.
     * @return array{last_attempt_at: int|null, last_success_at: int|null, last_outcome: string|null, last_snapshot_id: int|null} Typed values.
     */
    private static function typed(array $row): array
    {
        $outcome = null;
        if ($row['last_outcome'] !== null) {
            $outcome = (string) $row['last_outcome'];
        }
        return [
            'last_attempt_at' => self::optionalInt($row['last_attempt_at']),
            'last_success_at' => self::optionalInt($row['last_success_at']),
            'last_outcome' => $outcome,
            'last_snapshot_id' => self::optionalInt($row['last_snapshot_id']),
        ];
    }

    /**
     * @param int|float|string|null $value A column value.
     * @return int|null The whole number, or null.
     */
    private static function optionalInt(int|float|string|null $value): ?int
    {
        if ($value === null) {
            return null;
        }
        return (int) $value;
    }
}
