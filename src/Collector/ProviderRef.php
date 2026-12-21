<?php
/**
 * Everything PoliteFetcher needs to know about one provider (collector design section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;

/**
 * Immutable description of a provider, built from its register entry and its `sources` row.
 */
final readonly class ProviderRef
{
    /**
     * @param int $sourceId The `sources.id`.
     * @param string $code The `sources.code` (the register code).
     * @param int $tier 1 official, 2 provider by provider, 3 any URL (D-002).
     * @param HostPolicy $policy Hosts, size, time and redirect limits.
     * @param int $minGapMs The register's `min_gap_ms` (0 when none).
     * @param int $dailyBudget Requests per day from the register (at least 1).
     * @throws InvalidArgumentException When a value cannot be used.
     */
    public function __construct(
        public int $sourceId, // sources.id
        public string $code, // sources.code
        public int $tier, // tier
        public HostPolicy $policy, // host limits
        public int $minGapMs, // minimum gap
        public int $dailyBudget // requests per day
    ) {
        // A source id is positive.
        if ($sourceId < 1) {
            throw new InvalidArgumentException('The source id must be positive.');
        }
        // A code is needed for switches and records.
        if ($code === '') {
            throw new InvalidArgumentException('The provider code must not be empty.');
        }
        // Only the three tiers exist.
        if ($tier < 1 || $tier > 3) {
            throw new InvalidArgumentException('The tier must be 1, 2 or 3.');
        }
        // The gap cannot be negative.
        if ($minGapMs < 0) {
            throw new InvalidArgumentException('The minimum gap must not be negative.');
        }
        // A budget of zero would mean no request ever.
        if ($dailyBudget < 1) {
            throw new InvalidArgumentException('The daily budget must be at least 1.');
        }
    }
}
