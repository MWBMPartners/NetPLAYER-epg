<?php
/**
 * The winning values of one airing, worked out but not yet stored (docs/DATABASE-DESIGN.md section 4, step 10).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Epg;

/**
 * One airing's resolution result. Built by `MergeEngine`, then written to `resolved_airings`.
 */
final readonly class ResolvedDraft
{
    /**
     * @param int         $airingId     Airing id.
     * @param int         $startAt      Winning start, Unix seconds.
     * @param int         $endAt        Winning end, Unix seconds, after the start.
     * @param string|null $title        Winning title, or null.
     * @param string      $dataJson     The winning fields as JSON text, in catalogue order.
     * @param string      $sourcesJson  The winning source code per field group, as JSON text.
     * @param string      $contentHash  SHA-256 of `$dataJson`.
     * @param int         $position     Best place any contributing source holds in the `times` order (0 is best).
     * @param bool        $isWithdrawn  True when the airing itself is withdrawn.
     */
    public function __construct(
        public int $airingId, // airing
        public int $startAt, // winning start
        public int $endAt, // winning end
        public ?string $title, // winning title
        public string $dataJson, // winning fields
        public string $sourcesJson, // winning source per group
        public string $contentHash, // hash of the data
        public int $position, // overlap priority
        public bool $isWithdrawn // airing status
    ) {
    }
}
