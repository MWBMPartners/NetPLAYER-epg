<?php
/**
 * One row of the snapshots index (docs/DATABASE-DESIGN.md section 2).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Value object: what the index knows about one stored reply. It holds no body.
 */
final class Snapshot
{
    /**
     * @param int                  $id            Row id.
     * @param int                  $sourceId      The source it came from.
     * @param int|null             $jobId         The job that fetched it, if any.
     * @param int                  $fetchedAt     Unix seconds when it was stored.
     * @param string               $requestUrl    The redacted address.
     * @param int                  $httpStatus    The reply status.
     * @param string|null          $contentType   The reply content type, if given.
     * @param string               $sha256        SHA-256 (hex) of the redacted body.
     * @param int                  $bytesRaw      Size of the redacted body.
     * @param int                  $bytesGz       Size of the gzip file.
     * @param string               $storagePath   Path relative to the snapshot root.
     * @param string|null          $parserVersion Parser that last read it, if any.
     * @param int|null             $parsedAt      When it was last parsed, if ever.
     * @param int                  $expiresAt     Unix seconds after which the purge may delete it.
     * @param array<string,string> $context       Non-secret context (kind, channel_code, target_day, step).
     */
    public function __construct(
        public readonly int $id,
        public readonly int $sourceId,
        public readonly ?int $jobId,
        public readonly int $fetchedAt,
        public readonly string $requestUrl,
        public readonly int $httpStatus,
        public readonly ?string $contentType,
        public readonly string $sha256,
        public readonly int $bytesRaw,
        public readonly int $bytesGz,
        public readonly string $storagePath,
        public readonly ?string $parserVersion,
        public readonly ?int $parsedAt,
        public readonly int $expiresAt,
        public readonly array $context,
    ) {
    }
}
