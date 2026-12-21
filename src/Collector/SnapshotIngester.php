<?php
/**
 * Hands a stored reply to the parsing code again, without any network (docs/COLLECTOR-DESIGN.md section 3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * The seam between replaying and parsing. `DaySnapshotIngester` is the real one (adapter parse, validator, removal
 * guard and GuideWriter); tests may supply a fake. Implementations must not touch the network.
 */
interface SnapshotIngester
{
    /**
     * @param Snapshot $snapshot The index row of the stored reply.
     * @param string   $body     The stored (already redacted) reply body.
     * @return IngestReport What the ingest did.
     */
    public function ingest(Snapshot $snapshot, string $body): IngestReport;
}
