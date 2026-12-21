<?php
/**
 * Finds the mapping of one channel to one provider (collector design section 2).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Database\DatabaseGateway;

/**
 * Reads `channel_source_map` joined to `channels` and returns a ChannelMapping for the adapter.
 */
final class ChannelMappingLookup
{
    /**
     * @param DatabaseGateway $gateway The database.
     */
    public function __construct(private readonly DatabaseGateway $gateway)
    {
    }

    /**
     * The mapping a job needs: it must be switched on and the channel must be active.
     *
     * @param int $sourceId  Provider.
     * @param int $channelId Channel.
     * @return ChannelMapping|null The mapping, or null when it is gone, switched off or the channel is retired.
     */
    public function findActive(int $sourceId, int $channelId): ?ChannelMapping
    {
        $row = $this->gateway->fetchOne(
            'SELECT c.`id` AS `channel_id`, c.`code` AS `channel_code`, m.`source_channel_ref` AS `ref`, m.`options_json` AS `options` '
            . 'FROM `channel_source_map` m INNER JOIN `channels` c ON c.`id` = m.`channel_id` '
            . 'WHERE m.`source_id` = ? AND m.`channel_id` = ? AND m.`is_enabled` = ? AND c.`status` = ?',
            [$sourceId, $channelId, 1, 'active'],
        );
        if ($row === null) {
            return null;
        }
        return self::mapping($row);
    }

    /**
     * The mapping a replay needs: found by channel code, whether or not it is still switched on, because the stored
     * reply was fetched when it was.
     *
     * @param int    $sourceId    Provider.
     * @param string $channelCode The channel's code.
     * @return ChannelMapping|null The mapping, or null.
     */
    public function findByChannelCode(int $sourceId, string $channelCode): ?ChannelMapping
    {
        $row = $this->gateway->fetchOne(
            'SELECT c.`id` AS `channel_id`, c.`code` AS `channel_code`, m.`source_channel_ref` AS `ref`, m.`options_json` AS `options` '
            . 'FROM `channel_source_map` m INNER JOIN `channels` c ON c.`id` = m.`channel_id` '
            . 'WHERE m.`source_id` = ? AND c.`code` = ?',
            [$sourceId, $channelCode],
        );
        if ($row === null) {
            return null;
        }
        return self::mapping($row);
    }

    /**
     * @param array<string, int|float|string|null> $row A joined row.
     * @return ChannelMapping The value object.
     */
    private static function mapping(array $row): ChannelMapping
    {
        $options = [];
        if ($row['options'] !== null && (string) $row['options'] !== '') {
            $decoded = json_decode((string) $row['options'], true);
            if (is_array($decoded)) {
                $options = $decoded;
            }
        }
        return new ChannelMapping((int) $row['channel_id'], (string) $row['channel_code'], (string) $row['ref'], $options);
    }
}
