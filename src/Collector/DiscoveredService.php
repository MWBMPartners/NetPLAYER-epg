<?php
/**
 * One service a provider listed during discovery (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * A service found by discovery. Admins decide whether it becomes a channel; discovery never creates one.
 */
final readonly class DiscoveredService
{
    /**
     * @param string               $serviceRef The provider's id for the service.
     * @param string               $bearer     The bearer text that identifies the broadcast (e.g. a DAB or FM bearer).
     * @param array<string,string> $options    Extra non-secret facts to keep in `channel_source_map.options_json`.
     */
    public function __construct(
        public string $serviceRef, // provider id
        public string $bearer, // bearer text
        public array $options = [] // extra facts
    ) {
    }
}
