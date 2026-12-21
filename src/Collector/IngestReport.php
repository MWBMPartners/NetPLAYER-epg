<?php
/**
 * What writing one parsed day did (docs/COLLECTOR-DESIGN.md sections 3 and 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;

/**
 * Counts returned by `GuideWriter::ingestDay()`. It is also what a replay returns: `SnapshotIngester::ingest()` may
 * narrow its return type to this class.
 */
final readonly class IngestReport
{
    /**
     * @param int      $inserted   New airings or listings created.
     * @param int      $updated    Existing ones whose values changed.
     * @param int      $unchanged  Existing ones seen again with nothing new.
     * @param int      $withdrawn  Listings the source no longer shows, marked withdrawn.
     * @param int|null $snapshotId The snapshot the day came from, if any.
     * @throws InvalidArgumentException When a count is negative.
     */
    public function __construct(
        public int $inserted, // created
        public int $updated, // changed
        public int $unchanged, // same
        public int $withdrawn, // taken out
        public ?int $snapshotId = null // snapshot row
    ) {
        if ($inserted < 0 || $updated < 0 || $unchanged < 0 || $withdrawn < 0) {
            throw new InvalidArgumentException('Report counts must be zero or more.');
        }
    }

    /**
     * @return int Airings the day showed (everything except withdrawn ones).
     */
    public function seen(): int
    {
        return $this->inserted + $this->updated + $this->unchanged;
    }
}
