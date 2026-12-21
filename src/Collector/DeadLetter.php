<?php
/**
 * One row of the `dead_letters` table as a value (collector design section 2).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * A failed job parked for a person. It is a copy of the row at the time it was read.
 */
final readonly class DeadLetter
{
    /**
     * @param int         $id         Dead-letter id.
     * @param int|null    $jobId      The job that failed (the job row may have been purged since).
     * @param string      $kind       Job kind.
     * @param int         $sourceId   Provider id.
     * @param int|null    $channelId  Channel id or null.
     * @param string|null $targetDay  Schedule day or null.
     * @param string|null $payloadJson Payload JSON text or null.
     * @param int         $attempts   Attempts used.
     * @param string      $lastError  Redacted error text.
     * @param int         $failedAt   When the job was buried (Unix seconds).
     * @param int|null    $resolvedAt When a person dealt with it, or null while open.
     * @param string|null $resolution requeued or discarded, or null while open.
     * @param string|null $resolvedBy Who dealt with it, or null while open.
     */
    public function __construct(
        public int $id, // dead-letter id
        public ?int $jobId, // original job
        public string $kind, // kind
        public int $sourceId, // provider
        public ?int $channelId, // channel
        public ?string $targetDay, // day
        public ?string $payloadJson, // payload
        public int $attempts, // attempts used
        public string $lastError, // error text
        public int $failedAt, // buried at
        public ?int $resolvedAt, // resolved at
        public ?string $resolution, // requeued or discarded
        public ?string $resolvedBy // who resolved it
    ) {
    }

    /**
     * @param array<string, int|float|string|null> $row A row selected from `dead_letters` (every column).
     * @return self The row as a value.
     */
    public static function fromRow(array $row): self
    {
        // Numbers may arrive as text, so each is cast; null stays null.
        $jobId = null;
        if ($row['job_id'] !== null) {
            $jobId = (int) $row['job_id'];
        }
        $channelId = null;
        if ($row['channel_id'] !== null) {
            $channelId = (int) $row['channel_id'];
        }
        $targetDay = null;
        if ($row['target_day'] !== null) {
            $targetDay = (string) $row['target_day'];
        }
        $payload = null;
        if ($row['payload_json'] !== null) {
            $payload = (string) $row['payload_json'];
        }
        $resolvedAt = null;
        if ($row['resolved_at'] !== null) {
            $resolvedAt = (int) $row['resolved_at'];
        }
        $resolution = null;
        if ($row['resolution'] !== null) {
            $resolution = (string) $row['resolution'];
        }
        $resolvedBy = null;
        if ($row['resolved_by'] !== null) {
            $resolvedBy = (string) $row['resolved_by'];
        }
        return new self(
            (int) $row['id'],
            $jobId,
            (string) $row['kind'],
            (int) $row['source_id'],
            $channelId,
            $targetDay,
            $payload,
            (int) $row['attempts'],
            (string) $row['last_error'],
            (int) $row['failed_at'],
            $resolvedAt,
            $resolution,
            $resolvedBy
        );
    }
}
