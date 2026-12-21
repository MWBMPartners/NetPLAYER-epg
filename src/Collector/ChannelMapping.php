<?php
/**
 * A channel as one provider knows it (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * The row of `channel_source_map` plus the channel's identity, with the options already decoded.
 */
final readonly class ChannelMapping
{
    /**
     * @param int                      $channelId        The `channels` row id.
     * @param string                   $channelCode      The channel's public code.
     * @param string                   $sourceChannelRef The provider's own name or id for the channel.
     * @param array<string,mixed>      $options          The decoded `options_json` (empty when none).
     */
    public function __construct(
        public int $channelId, // channel row id
        public string $channelCode, // public code
        public string $sourceChannelRef, // provider's reference
        public array $options = [] // decoded options
    ) {
    }
}
