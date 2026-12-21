<?php
/**
 * Writes one parsed day into the guide without ever withdrawing anything (D-021, D-023).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * For callers whose rows are only a piece of a larger whole (the legacy importer). A listing the source already has
 * stays as it is even when this day does not show it. `GuideWriter` is unchanged for everyone else.
 */
interface AdditiveGuideWriter
{
    /**
     * @param int       $sourceId   The `sources` row the day came from.
     * @param int       $channelId  The `channels` row.
     * @param ParsedDay $day        A validated day.
     * @param int|null  $snapshotId The snapshot it was read from, when there is one.
     * @param int       $observedAt When the reply was seen, Unix seconds.
     * @return IngestReport What was done (nothing is withdrawn).
     */
    public function ingestDayAdditive(int $sourceId, int $channelId, ParsedDay $day, ?int $snapshotId, int $observedAt): IngestReport;
}
