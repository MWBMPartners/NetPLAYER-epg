<?php
/**
 * A guide writer that remembers what it was given and writes nothing.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector\Support;

use NetPlayerEpg\Collector\GuideWriter;
use NetPlayerEpg\Collector\IngestReport;
use NetPlayerEpg\Collector\ParsedDay;

/**
 * Test writer: records every call and answers with a report counting each airing as inserted.
 */
final class FakeGuideWriter implements GuideWriter
{
    /**
     * @var list<array{sourceId:int,channelId:int,day:ParsedDay,snapshotId:?int,observedAt:int}> Every call, in order.
     */
    public array $calls = [];

    /**
     * @param int       $sourceId   The source.
     * @param int       $channelId  The channel.
     * @param ParsedDay $day        The day.
     * @param int|null  $snapshotId The snapshot, if any.
     * @param int       $observedAt When seen.
     * @return IngestReport One insert per airing.
     */
    public function ingestDay(int $sourceId, int $channelId, ParsedDay $day, ?int $snapshotId, int $observedAt): IngestReport
    {
        // Remember the call so tests can assert on it.
        $this->calls[] = ['sourceId' => $sourceId, 'channelId' => $channelId, 'day' => $day, 'snapshotId' => $snapshotId, 'observedAt' => $observedAt];
        return new IngestReport(count($day->airings), 0, 0, 0, $snapshotId);
    }
}
