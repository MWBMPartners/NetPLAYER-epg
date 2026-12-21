<?php
/**
 * Reads and resolves the `dead_letters` table: failed jobs parked for a person (collector design section 2, #34).
 *
 * A dead letter is never edited except to mark how it was resolved. Rows are written by `JobQueue::bury`.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Database\DatabaseGateway;

/**
 * Dead-letter list, requeue and discard.
 */
final class DeadLetterRepository
{
    /**
     * Priority of a requeued job: after "run now" (10), before gap finding (50) and planning (100), because a
     * person asked for it.
     */
    public const REQUEUE_PRIORITY = 20;

    /**
     * Resolution text for a requeued dead letter.
     */
    public const RESOLUTION_REQUEUED = 'requeued';

    /**
     * Resolution text for a discarded dead letter.
     */
    public const RESOLUTION_DISCARDED = 'discarded';

    /**
     * Most rows `listOpen` returns in one call.
     */
    public const LIST_MAX = 500;

    /**
     * Longest "resolved by" text, in characters.
     */
    private const BY_MAX = 100;

    /**
     * Every `dead_letters` column.
     */
    private const COLUMNS = '`id`, `job_id`, `kind`, `source_id`, `channel_id`, `target_day`, `payload_json`, `attempts`, `last_error`, `failed_at`, `resolved_at`, `resolution`, `resolved_by`';

    /**
     * @param DatabaseGateway $gateway The database to use.
     * @param JobQueue        $queue   The queue used to make the new job; it MUST use the same gateway object, so
     *                                 requeueing is one transaction.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway, // database
        private readonly JobQueue $queue // queue on the same database
    ) {
    }

    /**
     * Lists unresolved dead letters, oldest id first, for paging.
     *
     * @param int $limit   How many to return (1 to 500; a larger number is cut to 500).
     * @param int $afterId Return only ids above this (0 for the first page).
     * @return list<DeadLetter> The open dead letters.
     * @throws InvalidArgumentException When the limit is less than 1 or the id is negative.
     */
    public function listOpen(int $limit, int $afterId): array
    {
        if ($limit < 1 || $afterId < 0) {
            throw new InvalidArgumentException('The limit must be 1 or more and the id 0 or more.');
        }
        if ($limit > self::LIST_MAX) {
            $limit = self::LIST_MAX; // never hand back an unbounded page
        }
        $rows = $this->gateway->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM `dead_letters` WHERE `resolved_at` IS NULL AND `id` > ? ORDER BY `id` LIMIT ?',
            [$afterId, $limit],
        );
        $out = []; // typed rows
        foreach ($rows as $row) {
            $out[] = DeadLetter::fromRow($row);
        }
        return $out;
    }

    /**
     * Reads one dead letter, open or resolved.
     *
     * @param int $id Dead-letter id.
     * @return DeadLetter|null The row, or null when there is none.
     */
    public function find(int $id): ?DeadLetter
    {
        $row = $this->gateway->fetchOne('SELECT ' . self::COLUMNS . ' FROM `dead_letters` WHERE `id` = ?', [$id]);
        if ($row === null) {
            return null;
        }
        return DeadLetter::fromRow($row);
    }

    /**
     * Puts the failed work back in the queue as a NEW job with no attempts used, and marks the dead letter
     * requeued. If an open job for the same work already exists, that job is used (and made more urgent) instead
     * of making a second one. Both changes happen in one transaction.
     *
     * @param int    $id  Dead-letter id.
     * @param string $by  Who did it (1 to 100 characters).
     * @param int    $now Current time, Unix seconds.
     * @return int The id of the new (or already open) job.
     * @throws InvalidArgumentException When `$by` is empty or too long.
     * @throws DeadLetterNotOpen        When the dead letter is missing or already resolved.
     * @throws RequeueRefused           When the queue is full for that provider; nothing is changed.
     */
    public function requeue(int $id, string $by, int $now): int
    {
        $this->assertBy($by);
        $jobId = $this->gateway->transaction(function (DatabaseGateway $db) use ($id, $by, $now): int {
            $letter = $this->openRow($db, $id);
            $spec = new JobSpec($letter->kind, $letter->sourceId, $letter->channelId, $letter->targetDay, self::REQUEUE_PRIORITY, $letter->payloadJson);
            $result = $this->queue->enqueue($spec, $now); // joins this transaction (a savepoint)
            if ($result->jobId === null) {
                throw new RequeueRefused($result->reason); // rolls the transaction back
            }
            $this->resolve($db, $id, self::RESOLUTION_REQUEUED, $by, $now);
            return $result->jobId;
        });
        return (int) $jobId;
    }

    /**
     * Closes a dead letter without queueing anything.
     *
     * @param int    $id  Dead-letter id.
     * @param string $by  Who did it (1 to 100 characters).
     * @param int    $now Current time, Unix seconds.
     * @throws InvalidArgumentException When `$by` is empty or too long.
     * @throws DeadLetterNotOpen        When the dead letter is missing or already resolved.
     */
    public function discard(int $id, string $by, int $now): void
    {
        $this->assertBy($by);
        $this->gateway->transaction(function (DatabaseGateway $db) use ($id, $by, $now): void {
            $this->openRow($db, $id); // proves it exists and is open
            $this->resolve($db, $id, self::RESOLUTION_DISCARDED, $by, $now);
        });
    }

    /**
     * @param DatabaseGateway $db The transaction's gateway.
     * @param int             $id Dead-letter id.
     * @return DeadLetter The open dead letter.
     * @throws DeadLetterNotOpen When it is missing or resolved.
     */
    private function openRow(DatabaseGateway $db, int $id): DeadLetter
    {
        $row = $db->fetchOne('SELECT ' . self::COLUMNS . ' FROM `dead_letters` WHERE `id` = ?', [$id]);
        if ($row === null) {
            throw new DeadLetterNotOpen('Dead letter ' . $id . ' does not exist.');
        }
        $letter = DeadLetter::fromRow($row);
        if ($letter->resolvedAt !== null) {
            throw new DeadLetterNotOpen('Dead letter ' . $id . ' is already resolved.');
        }
        return $letter;
    }

    /**
     * Marks a dead letter resolved. The `resolved_at IS NULL` test stops a second person overwriting the first.
     *
     * @param DatabaseGateway $db         The transaction's gateway.
     * @param int             $id         Dead-letter id.
     * @param string          $resolution requeued or discarded.
     * @param string          $by         Who did it.
     * @param int             $now        Current time.
     * @throws DeadLetterNotOpen When no open row matched.
     */
    private function resolve(DatabaseGateway $db, int $id, string $resolution, string $by, int $now): void
    {
        $changed = $db->update(
            'dead_letters',
            ['resolved_at' => $now, 'resolution' => $resolution, 'resolved_by' => $by],
            ['id' => $id, 'resolved_at' => null],
        );
        if ($changed !== 1) {
            throw new DeadLetterNotOpen('Dead letter ' . $id . ' was resolved by someone else.');
        }
    }

    /**
     * @param string $by The "resolved by" text.
     * @throws InvalidArgumentException When it is empty or longer than 100 characters.
     */
    private function assertBy(string $by): void
    {
        if ($by === '' || mb_strlen($by, 'UTF-8') > self::BY_MAX) {
            throw new InvalidArgumentException('The resolved-by text must be 1 to 100 characters.');
        }
    }
}
