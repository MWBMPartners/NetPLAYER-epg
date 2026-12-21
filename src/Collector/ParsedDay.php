<?php
/**
 * What an adapter read from one day of one channel (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Coverage span [coverageFrom, coverageTo) in Unix seconds and the airings found. `ParsedDayValidator` checks it.
 */
final readonly class ParsedDay
{
    /**
     * @param int                   $coverageFrom First second the reply speaks for (included).
     * @param int                   $coverageTo   First second after it (excluded).
     * @param list<NormalisedAiring> $airings      The programmes, in any order.
     */
    public function __construct(
        public int $coverageFrom, // coverage start
        public int $coverageTo, // coverage end
        public array $airings // programmes
    ) {
    }
}
