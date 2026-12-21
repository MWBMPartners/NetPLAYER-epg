<?php
/**
 * Why a snapshot was taken, passed in by the code that fetched the reply (docs/COLLECTOR-DESIGN.md section 3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;

/**
 * Value object: which source, which job, which address and the non-secret context of one fetched reply.
 */
final class SnapshotContext
{
    /**
     * @param int                  $sourceId     The `sources` row the reply came from.
     * @param string               $requestUrl   The address fetched (it is redacted before it is stored).
     * @param int|null             $jobId        The `jobs` row that asked for it, when there is one.
     * @param array<string,string> $context      Non-secret facts: any of `kind`, `channel_code`, `target_day`, `step`.
     * @param list<string>         $redactParams Extra query parameter names that hold secrets for this provider.
     * @throws InvalidArgumentException When the source id is not positive or a context key is not allowed.
     */
    public function __construct(
        public readonly int $sourceId,
        public readonly string $requestUrl,
        public readonly ?int $jobId = null,
        public readonly array $context = [],
        public readonly array $redactParams = [],
    ) {
        // A source id is a database id, so it is positive.
        if ($sourceId < 1) {
            throw new InvalidArgumentException('The source id must be positive.');
        }
        // Only the four documented keys may be stored, so a secret cannot ride along under a new name.
        foreach (array_keys($context) as $key) {
            if (!in_array($key, ['kind', 'channel_code', 'target_day', 'step'], true)) {
                throw new InvalidArgumentException('A snapshot context key must be kind, channel_code, target_day or step.');
            }
        }
    }
}
