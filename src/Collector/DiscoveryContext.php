<?php
/**
 * What a discovery run asks about (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Context for `Provider::planDiscovery()`. Open point in the design; the smallest useful shape is used.
 */
final readonly class DiscoveryContext
{
    /**
     * @param int                  $sourceId     The `sources` row.
     * @param string               $channelCode  The channel to find services for.
     * @param array<string,string> $broadcastIds The channel's broadcast ids (from `channels.broadcast_ids_json`).
     */
    public function __construct(
        public int $sourceId, // source row
        public string $channelCode, // channel code
        public array $broadcastIds = [] // broadcast ids
    ) {
    }
}
