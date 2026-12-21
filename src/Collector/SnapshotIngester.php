<?php
/**
 * Hands a stored reply to the parsing code again, without any network (docs/COLLECTOR-DESIGN.md section 3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * The seam between replaying and parsing. Step 9 supplies the real one (adapter parse, validator and GuideWriter);
 * tests supply a fake. Implementations must not touch the network.
 */
interface SnapshotIngester
{
    /**
     * @param Snapshot $snapshot The index row of the stored reply.
     * @param string   $body     The stored (already redacted) reply body.
     * @return object The ingest report (its class belongs to step 9).
     */
    public function ingest(Snapshot $snapshot, string $body): object;
}
