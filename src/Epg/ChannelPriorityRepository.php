<?php
/**
 * Reads and writes `channel_priorities`: the per-channel source order for each field group (D-005, step 9).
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
 * Per-channel, per-group source order.
 */
final class ChannelPriorityRepository
{
    /**
     * @param DatabaseGateway $gateway The database to use.
     * @param Clock           $clock   Source of `created_at` and `updated_at` times.
     * @param FieldCatalog    $catalog Tells which group names are real.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway,
        private readonly Clock $clock,
        private readonly FieldCatalog $catalog,
    ) {
    }

    /**
     * Sets the order of sources for one channel and group. The first source gets rank 0, the next rank 1 and so
     * on. Rows for sources not in the list are removed, so the stored order is exactly the list.
     *
     * @param int       $channelId Channel id.
     * @param string    $group     A field group, or `*` for all groups.
     * @param list<int> $sourceIds Source ids, best first, each at most once. An empty list clears the order.
     * @throws InvalidArgumentException When the group is unknown or a source id repeats.
     */
    public function setOrder(int $channelId, string $group, array $sourceIds): void
    {
        $this->assertGroup($group);
        if (count(array_unique($sourceIds)) !== count($sourceIds)) {
            throw new InvalidArgumentException('A source may appear only once in an order.');
        }
        $now = $this->clock->now(); // one time for every row
        // All changes for this channel and group succeed or fail together.
        $this->gateway->transaction(function (DatabaseGateway $db) use ($channelId, $group, $sourceIds, $now): void {
            // Remove the rows for sources that are no longer in the list.
            $existing = $db->fetchAll(
                'SELECT `id`, `source_id` FROM `channel_priorities` WHERE `channel_id` = ? AND `field_group` = ?',
                [$channelId, $group],
            );
            foreach ($existing as $row) {
                if (!in_array((int) $row['source_id'], $sourceIds, true)) {
                    $db->delete('channel_priorities', ['id' => $row['id']]); // not wanted any more
                }
            }
            // Insert or re-rank one row per listed source; the position is the rank.
            foreach ($sourceIds as $rank => $sourceId) {
                $db->upsert(
                    'channel_priorities',
                    [
                        'channel_id' => $channelId,
                        'field_group' => $group,
                        'source_id' => $sourceId,
                        'rank' => $rank,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    ['channel_id', 'field_group', 'source_id'],
                    ['rank', 'updated_at'],
                );
            }
        });
    }

    /**
     * Reads the stored order for one channel and group.
     *
     * @param int    $channelId Channel id.
     * @param string $group     A field group, or `*`.
     * @return list<array{source_id: int, rank: int}> The rows, lowest rank first, ties by source id.
     * @throws InvalidArgumentException When the group is unknown.
     */
    public function readOrder(int $channelId, string $group): array
    {
        $this->assertGroup($group);
        $rows = $this->gateway->fetchAll(
            'SELECT `source_id`, `rank` FROM `channel_priorities` WHERE `channel_id` = ? AND `field_group` = ? ORDER BY `rank`, `source_id`',
            [$channelId, $group],
        );
        $out = []; // typed rows
        foreach ($rows as $row) {
            $out[] = ['source_id' => (int) $row['source_id'], 'rank' => (int) $row['rank']];
        }
        return $out;
    }

    /**
     * @param string $group The group name to check.
     * @throws InvalidArgumentException When it is neither a catalogue group nor `*`.
     */
    private function assertGroup(string $group): void
    {
        if (!$this->catalog->isPriorityGroup($group)) {
            throw new InvalidArgumentException('Unknown field group.');
        }
    }
}
