<?php
/**
 * One stored conditional-request record (collector design section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Immutable copy of an `http_cache` row.
 */
final readonly class CacheEntry
{
    /**
     * @param string $requestUrl The address, secrets hidden.
     * @param string|null $etag The ETag the provider sent.
     * @param string|null $lastModified The Last-Modified the provider sent.
     * @param int|null $maxAgeUntil Unix seconds until which the copy is fresh, or null.
     * @param int|null $lastSnapshotId The stored snapshot of the last reply, or null when none is recorded yet.
     * @param string|null $lastSha256 Hash of the last reply body.
     * @param int $lastFetchedAt Unix seconds of the last fetch or check.
     */
    public function __construct(
        public string $requestUrl, // redacted address
        public ?string $etag, // validator
        public ?string $lastModified, // validator
        public ?int $maxAgeUntil, // freshness end
        public ?int $lastSnapshotId, // stored copy
        public ?string $lastSha256, // body hash
        public int $lastFetchedAt // last fetch
    ) {
    }
}
