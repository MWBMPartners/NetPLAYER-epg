<?php
/**
 * Reads and writes `channel_source_map`: which sources carry a channel, under which id (step 9).
 *
 * Only the DatabaseGateway interface is used, with bound parameters. Times come from the injected Clock.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Epg;

use InvalidArgumentException;
use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;

/**
 * Channel-to-source mappings.
 */
final class ChannelSourceMapRepository
{
    /** Columns read for every mapping. */
    private const COLUMNS = '`id`, `channel_id`, `source_id`, `source_channel_ref`, `source_channel_name`, `rank`, `is_enabled`, `options_json`, `last_seen_at`, `created_at`, `updated_at`';

    /**
     * @param DatabaseGateway $gateway The database to use.
     * @param Clock           $clock   Source of `created_at` and `updated_at` times.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Creates or replaces the mapping of one channel to one source (unique on channel and source).
     *
     * @param int                       $channelId   Channel id.
     * @param int                       $sourceId    Source id.
     * @param string                    $channelRef  The source's own id for the channel (non-ASCII percent-encoded).
     * @param string|null               $channelName The source's own name for the channel.
     * @param int|null                  $rank        Rank for this channel that overrides the source's default (lower wins), or null.
     * @param bool                      $isEnabled   Whether the mapping is switched on.
     * @param array<array-key, mixed>|null $options  Per-mapping options, stored as JSON.
     * @param int|null                  $lastSeenAt  When the source last listed the channel, Unix seconds.
     * @throws InvalidArgumentException When a value is not allowed.
     */
    public function set(int $channelId, int $sourceId, string $channelRef, ?string $channelName, ?int $rank, bool $isEnabled, ?array $options = null, ?int $lastSeenAt = null): void
    {
        Validation::assertKey($channelRef, 'The source channel reference', 255); // issue #96
        if ($channelName !== null) {
            Validation::assertText($channelName, 'The source channel name', 200);
        }
        if ($lastSeenAt !== null) {
            Validation::assertTime($lastSeenAt, 'The last-seen time');
        }
        $optionsJson = null; // stored as NULL when there are no options
        if ($options !== null) {
            $optionsJson = json_encode($options, JSON_THROW_ON_ERROR);
        }
        $now = $this->clock->now(); // one time for both stamps
        $enabled = 0; // bool stored as 0 or 1
        if ($isEnabled) {
            $enabled = 1;
        }
        // Insert, or overwrite everything except the creation time when the pair already exists.
        $this->gateway->upsert(
            'channel_source_map',
            [
                'channel_id' => $channelId,
                'source_id' => $sourceId,
                'source_channel_ref' => $channelRef,
                'source_channel_name' => $channelName,
                'rank' => $rank,
                'is_enabled' => $enabled,
                'options_json' => $optionsJson,
                'last_seen_at' => $lastSeenAt,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['channel_id', 'source_id'],
            ['source_channel_ref', 'source_channel_name', 'rank', 'is_enabled', 'options_json', 'last_seen_at', 'updated_at'],
        );
    }

    /**
     * @param int $channelId Channel id.
     * @param int $sourceId  Source id.
     * @return array<string, int|float|string|null>|null The mapping row, or null.
     */
    public function find(int $channelId, int $sourceId): ?array
    {
        return $this->gateway->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM `channel_source_map` WHERE `channel_id` = ? AND `source_id` = ?',
            [$channelId, $sourceId],
        );
    }

    /**
     * Finds the mapping for a source's own channel id.
     *
     * @param int    $sourceId   Source id.
     * @param string $channelRef The source's own id for the channel.
     * @return array<string, int|float|string|null>|null The mapping row, or null.
     * @throws InvalidArgumentException When the reference is not a valid key.
     */
    public function findBySourceRef(int $sourceId, string $channelRef): ?array
    {
        Validation::assertKey($channelRef, 'The source channel reference', 255); // issue #96
        return $this->gateway->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM `channel_source_map` WHERE `source_id` = ? AND `source_channel_ref` = ?',
            [$sourceId, $channelRef],
        );
    }

    /**
     * @param int $channelId Channel id.
     * @return list<array<string, int|float|string|null>> Every mapping of the channel, by source id.
     */
    public function listForChannel(int $channelId): array
    {
        return $this->gateway->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM `channel_source_map` WHERE `channel_id` = ? ORDER BY `source_id`',
            [$channelId],
        );
    }
}
