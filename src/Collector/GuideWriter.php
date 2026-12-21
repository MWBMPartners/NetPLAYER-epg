<?php
/**
 * Writes one parsed day into the guide (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Defined here; the merge engine (M2 step 10, #27) implements it. The caller has already run `ParsedDayValidator`
 * and the removal guard, so an implementation may trust the day's shape.
 */
interface GuideWriter
{
    /**
     * @param int       $sourceId   The `sources` row the day came from.
     * @param int       $channelId  The `channels` row.
     * @param ParsedDay $day        A validated day.
     * @param int|null  $snapshotId The snapshot it was read from, when there is one.
     * @param int       $observedAt When the reply was seen, Unix seconds.
     * @return IngestReport What was done.
     */
    public function ingestDay(int $sourceId, int $channelId, ParsedDay $day, ?int $snapshotId, int $observedAt): IngestReport;
}
