<?php
/**
 * The services a discovery run found (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Result of `Provider::parseDiscovery()`.
 */
final readonly class DiscoveryResult
{
    /**
     * @param list<DiscoveredService> $services The services found.
     */
    public function __construct(
        public array $services // services found
    ) {
    }
}
