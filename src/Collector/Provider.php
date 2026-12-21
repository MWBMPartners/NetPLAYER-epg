<?php
/**
 * One provider adapter (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * The contract every adapter meets. `planDay`, `parseDay`, `planDiscovery` and `parseDiscovery` are pure: they do
 * no network, file or database work. The shared handler fetches, snapshots, validates and writes.
 */
interface Provider
{
    /**
     * @return string The provider code: equals `sources.code` and the register code.
     */
    public function code(): string;

    /**
     * @return string Parser version, e.g. '2026.12.1'; written to `snapshots.parser_version`.
     */
    public function parserVersion(): string;

    /**
     * @return ProviderCapabilities Time zone, reach and expected reply types.
     */
    public function capabilities(): ProviderCapabilities;

    /**
     * @param string $targetDay Local schedule day, YYYY-MM-DD.
     * @return DayBounds The UTC span [startAt, endAt) that day covers.
     */
    public function dayBounds(string $targetDay): DayBounds;

    /**
     * @param ChannelMapping $map       The channel as this provider knows it.
     * @param string         $targetDay Local schedule day, YYYY-MM-DD.
     * @return list<FetchStep> The requests that fetch the day.
     */
    public function planDay(ChannelMapping $map, string $targetDay): array;

    /**
     * @param ChannelMapping $map       The channel as this provider knows it.
     * @param string         $targetDay Local schedule day, YYYY-MM-DD.
     * @param FetchedBodies  $bodies    The replies, by step name.
     * @return ParsedDay What the replies say.
     */
    public function parseDay(ChannelMapping $map, string $targetDay, FetchedBodies $bodies): ParsedDay;

    /**
     * @param DiscoveryContext $ctx What to look for.
     * @return list<FetchStep> The requests that fetch the service list.
     */
    public function planDiscovery(DiscoveryContext $ctx): array;

    /**
     * @param FetchedBodies $bodies The replies, by step name.
     * @return DiscoveryResult The services found.
     */
    public function parseDiscovery(FetchedBodies $bodies): DiscoveryResult;
}
