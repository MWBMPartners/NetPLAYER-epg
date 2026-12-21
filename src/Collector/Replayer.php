<?php
/**
 * Re-runs the parser over a stored reply, with no network (docs/COLLECTOR-DESIGN.md section 3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Replays one snapshot: reads it back (hash checked) and gives it to the ingester.
 */
final class Replayer
{
    /**
     * @param SnapshotStore    $store    Where the replies are kept.
     * @param SnapshotIngester $ingester The parsing and writing side.
     */
    public function __construct(
        private readonly SnapshotStore $store,
        private readonly SnapshotIngester $ingester,
    ) {
    }

    /**
     * @param int $snapshotId The snapshot to replay.
     * @return IngestReport The ingester's report.
     * @throws SnapshotMissing When the row or its file is gone.
     * @throws SnapshotCorrupt When the file fails its checks (nothing is ingested then).
     */
    public function replay(int $snapshotId): IngestReport
    {
        // Load the index row first: a missing id fails here.
        $snapshot = $this->store->find($snapshotId);
        // Read the body; size and SHA-256 are re-checked, so a damaged file never reaches the parser.
        $body = $this->store->read($snapshotId);
        // Hand both over. The ingester has no network access by contract.
        return $this->ingester->ingest($snapshot, $body);
    }
}
