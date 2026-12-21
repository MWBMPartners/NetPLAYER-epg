<?php
/**
 * One programme as an adapter read it (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * An airing in the common shape, before checking. Times are Unix seconds in UTC; field values are the text that
 * would be stored in `airing_values.value_text`, keyed by `FieldCatalog` names (JSON fields hold JSON text).
 */
final readonly class NormalisedAiring
{
    /**
     * @param int                  $startAt       Start, Unix seconds.
     * @param int                  $endAt         End, Unix seconds.
     * @param string|null          $sourceItemRef The provider's own id for the programme, if it has one.
     * @param array<string,string> $fields        Field name => value text.
     */
    public function __construct(
        public int $startAt, // start
        public int $endAt, // end
        public ?string $sourceItemRef, // provider id
        public array $fields // field values
    ) {
    }
}
