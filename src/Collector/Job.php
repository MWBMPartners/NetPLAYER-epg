<?php
/**
 * One row of the `jobs` table as a value (collector design section 2).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * A snapshot of a job at the moment it was read. It is a copy: changing the database does not change it.
 */
final readonly class Job
{
    /**
     * @param int         $id          Job id.
     * @param string      $kind        Job kind (see JobSpec).
     * @param int         $sourceId    Provider id.
     * @param int|null    $channelId   Channel id or null.
     * @param string|null $targetDay   Schedule day YYYY-MM-DD or null.
     * @param string|null $dedupeKey   Open-job key, null once the job is finished.
     * @param string      $status      queued, running, done or dead.
     * @param int         $priority    Lower runs first.
     * @param int         $attempts    Attempts counted so far, including the current one.
     * @param int         $maxAttempts Attempts allowed before the job becomes a dead letter.
     * @param int         $nextTryAt   Earliest time it may run (Unix seconds).
     * @param string|null $lockedBy    The worker holding it, or null.
     * @param int|null    $lockedUntil When that worker's claim runs out, or null.
     * @param string|null $lastError   Redacted error text, or null.
     * @param string|null $payloadJson Payload JSON text, or null.
     * @param int|null    $finishedAt  When it finished, or null.
     */
    public function __construct(
        public int $id, // job id
        public string $kind, // kind
        public int $sourceId, // provider
        public ?int $channelId, // channel
        public ?string $targetDay, // day
        public ?string $dedupeKey, // open-job key
        public string $status, // state
        public int $priority, // urgency
        public int $attempts, // attempts so far
        public int $maxAttempts, // attempts allowed
        public int $nextTryAt, // earliest run time
        public ?string $lockedBy, // worker id
        public ?int $lockedUntil, // claim expiry
        public ?string $lastError, // last error text
        public ?string $payloadJson, // payload
        public ?int $finishedAt // finish time
    ) {
    }

    /**
     * @param array<string, int|float|string|null> $row A row selected from `jobs` with every column of COLUMNS.
     * @return self The row as a value.
     */
    public static function fromRow(array $row): self
    {
        // Database drivers may return numbers as text, so every number is cast.
        return new self(
            (int) $row['id'],
            (string) $row['kind'],
            (int) $row['source_id'],
            self::optionalInt($row['channel_id']),
            self::optionalString($row['target_day']),
            self::optionalString($row['dedupe_key']),
            (string) $row['status'],
            (int) $row['priority'],
            (int) $row['attempts'],
            (int) $row['max_attempts'],
            (int) $row['next_try_at'],
            self::optionalString($row['locked_by']),
            self::optionalInt($row['locked_until']),
            self::optionalString($row['last_error']),
            self::optionalString($row['payload_json']),
            self::optionalInt($row['finished_at'])
        );
    }

    /**
     * @param int|float|string|null $value A column value.
     * @return int|null The value as a whole number, or null.
     */
    private static function optionalInt(int|float|string|null $value): ?int
    {
        if ($value === null) {
            return null;
        }
        return (int) $value;
    }

    /**
     * @param int|float|string|null $value A column value.
     * @return string|null The value as text, or null.
     */
    private static function optionalString(int|float|string|null $value): ?string
    {
        if ($value === null) {
            return null;
        }
        return (string) $value;
    }
}
