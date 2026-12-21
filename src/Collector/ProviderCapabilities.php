<?php
/**
 * What a provider can do and how far it reaches (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;

/**
 * Immutable description of one provider's limits. The gap finder and the planner read it; adapters declare it.
 */
final readonly class ProviderCapabilities
{
    /**
     * @param string       $timeZone      IANA time zone the provider's schedule days are in, e.g. Europe/London.
     * @param int          $maxDaysAhead  Furthest day ahead (from today) the provider publishes, zero or more.
     * @param int          $pastDays      How many days back the provider still serves, zero or more.
     * @param list<string> $expectedTypes Content types its replies should have, e.g. application/xml.
     * @param bool         $hasDiscovery  True when the provider can list its own services.
     * @throws InvalidArgumentException When the zone is unknown or a number is negative.
     */
    public function __construct(
        public string $timeZone, // schedule time zone
        public int $maxDaysAhead, // days ahead
        public int $pastDays, // days back
        public array $expectedTypes, // reply content types
        public bool $hasDiscovery // can discover services
    ) {
        // An unknown zone would make every day boundary wrong, so refuse it now.
        if (!in_array($timeZone, \DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException('The provider time zone is not a known zone.');
        }
        // Negative reach has no meaning.
        if ($maxDaysAhead < 0 || $pastDays < 0) {
            throw new InvalidArgumentException('Days ahead and days back must be zero or more.');
        }
    }
}
