<?php
/**
 * Reads and writes the guide data tables `airings`, `airing_sources` and `airing_values` (docs/DATABASE-DESIGN.md
 * section 2, step 9; issues #26 and #27).
 *
 * D-023: airings and their values are kept for ever. This class has NO delete method; the only way to take an
 * airing out of the guide is to mark it withdrawn. Only the DatabaseGateway interface is used, with bound
 * parameters. Every `*_at` that is not supplied by the caller comes from the injected Clock.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Epg;

use InvalidArgumentException;
use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;

/**
 * Airings, their per-source listings and their per-source field values.
 */
final class AiringRepository
{
    /** Status of a showing that is in the guide. */
    private const STATUS_ACTIVE = 'active';

    /** Status of a showing that has been taken out of the guide (the row stays). */
    private const STATUS_WITHDRAWN = 'withdrawn';

    /** The ways a source listing can have been matched to its airing. */
    private const MATCH_METHODS = ['ref', 'time_title', 'manual', 'import'];

    /** The kind of source that may hide a field. */
    private const MANUAL_KIND = 'manual';

    /** Columns read for every airing. */
    private const AIRING_COLUMNS = '`id`, `channel_id`, `start_at`, `end_at`, `status`, `title_key`, `created_at`, `updated_at`';

    /** Columns read for every source listing. */
    private const SOURCE_COLUMNS = '`id`, `airing_id`, `source_id`, `source_item_ref`, `start_at`, `end_at`, `match_confidence`, `match_method`, `is_withdrawn`, `first_seen_at`, `last_seen_at`, `snapshot_id`, `created_at`, `updated_at`';

    /** Columns read for every value. */
    private const VALUE_COLUMNS = '`id`, `airing_id`, `source_id`, `field`, `value_text`, `is_cleared`, `observed_at`, `snapshot_id`';

    /**
     * @param DatabaseGateway $gateway The database to use.
     * @param Clock           $clock   Source of the times the repository sets itself.
     * @param FieldCatalog    $catalog Names, types and limits of the fields.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway,
        private readonly Clock $clock,
        private readonly FieldCatalog $catalog,
    ) {
    }

    /**
     * Creates an active airing.
     *
     * @param int    $channelId Channel id.
     * @param int    $startAt   Start, Unix seconds.
     * @param int    $endAt     End, Unix seconds, after the start.
     * @param string $titleKey  Normalised title used for matching (1 to 200 characters).
     * @return int The new airing id.
     * @throws InvalidArgumentException When a value is not allowed.
     */
    public function create(int $channelId, int $startAt, int $endAt, string $titleKey): int
    {
        Validation::assertRange($startAt, $endAt);
        Validation::assertText($titleKey, 'The title key', 200);
        $now = $this->clock->now(); // one time for both stamps
        return $this->gateway->insert('airings', [
            'channel_id' => $channelId,
            'start_at' => $startAt,
            'end_at' => $endAt,
            'status' => self::STATUS_ACTIVE,
            'title_key' => $titleKey,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param int $id Airing id.
     * @return array<string, int|float|string|null>|null The airing row, or null.
     */
    public function findById(int $id): ?array
    {
        return $this->gateway->fetchOne('SELECT ' . self::AIRING_COLUMNS . ' FROM `airings` WHERE `id` = ?', [$id]);
    }

    /**
     * Finds the airings of a channel that overlap a time range: those that start before the range ends and end
     * after it starts. An airing that only touches the range at one instant is not included.
     *
     * @param int  $channelId        Channel id.
     * @param int  $fromAt           Range start, Unix seconds.
     * @param int  $toAt             Range end, Unix seconds, after the start.
     * @param bool $includeWithdrawn True to include withdrawn airings too.
     * @return list<array<string, int|float|string|null>> Airing rows by start time then id.
     * @throws InvalidArgumentException When the range is not valid.
     */
    public function findByChannelAndRange(int $channelId, int $fromAt, int $toAt, bool $includeWithdrawn = false): array
    {
        Validation::assertRange($fromAt, $toAt);
        $sql = 'SELECT ' . self::AIRING_COLUMNS . ' FROM `airings` WHERE `channel_id` = ? AND `start_at` < ? AND `end_at` > ?';
        $params = [$channelId, $toAt, $fromAt]; // placeholders in order
        if (!$includeWithdrawn) {
            $sql .= ' AND `status` = ?'; // hide withdrawn rows by default
            $params[] = self::STATUS_ACTIVE;
        }
        return $this->gateway->fetchAll($sql . ' ORDER BY `start_at`, `id`', $params);
    }

    /**
     * Sets the current winning times of an airing (the merge engine calls this after resolving).
     *
     * @param int $id      Airing id.
     * @param int $startAt Start, Unix seconds.
     * @param int $endAt   End, Unix seconds, after the start.
     * @return int Rows matched.
     * @throws InvalidArgumentException When the range is not valid.
     */
    public function setTimes(int $id, int $startAt, int $endAt): int
    {
        Validation::assertRange($startAt, $endAt);
        return $this->gateway->update('airings', ['start_at' => $startAt, 'end_at' => $endAt, 'updated_at' => $this->clock->now()], ['id' => $id]);
    }

    /**
     * Marks an airing withdrawn. The row, its source listings and its values all stay (D-023).
     *
     * @param int $id Airing id.
     * @return int Rows matched.
     */
    public function markWithdrawn(int $id): int
    {
        return $this->gateway->update('airings', ['status' => self::STATUS_WITHDRAWN, 'updated_at' => $this->clock->now()], ['id' => $id]);
    }

    /**
     * Records one source's listing of an airing, creating it or updating it (unique on airing and source). The
     * first-seen time is kept; the last-seen time is now.
     *
     * @param int         $airingId        Airing id.
     * @param int         $sourceId        Source id.
     * @param string|null $sourceItemRef   The source's own id for this showing.
     * @param int         $startAt         Start the source gave, Unix seconds.
     * @param int         $endAt           End the source gave, Unix seconds, after the start.
     * @param int         $matchConfidence 0 to 100.
     * @param string      $matchMethod     `ref`, `time_title`, `manual` or `import`.
     * @param bool        $isWithdrawn     True when the source has dropped the showing.
     * @param int|null    $snapshotId      The stored provider reply it came from, if any.
     * @throws InvalidArgumentException When a value is not allowed.
     */
    public function upsertSource(int $airingId, int $sourceId, ?string $sourceItemRef, int $startAt, int $endAt, int $matchConfidence, string $matchMethod, bool $isWithdrawn, ?int $snapshotId = null): void
    {
        Validation::assertRange($startAt, $endAt);
        if ($sourceItemRef !== null) {
            Validation::assertKey($sourceItemRef, 'The source item reference', 255); // issue #96
        }
        if ($matchConfidence < 0 || $matchConfidence > 100) {
            throw new InvalidArgumentException('The match confidence must be from 0 to 100.');
        }
        if (!in_array($matchMethod, self::MATCH_METHODS, true)) {
            throw new InvalidArgumentException('Unknown match method.');
        }
        $now = $this->clock->now(); // seen now
        $withdrawn = 0; // bool stored as 0 or 1
        if ($isWithdrawn) {
            $withdrawn = 1;
        }
        // Insert, or overwrite everything except the first-seen and creation times.
        $this->gateway->upsert(
            'airing_sources',
            [
                'airing_id' => $airingId,
                'source_id' => $sourceId,
                'source_item_ref' => $sourceItemRef,
                'start_at' => $startAt,
                'end_at' => $endAt,
                'match_confidence' => $matchConfidence,
                'match_method' => $matchMethod,
                'is_withdrawn' => $withdrawn,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
                'snapshot_id' => $snapshotId,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['airing_id', 'source_id'],
            ['source_item_ref', 'start_at', 'end_at', 'match_confidence', 'match_method', 'is_withdrawn', 'last_seen_at', 'snapshot_id', 'updated_at'],
        );
    }

    /**
     * Marks one source's listing withdrawn (the source dropped the showing). The row stays.
     *
     * @param int $airingId Airing id.
     * @param int $sourceId Source id.
     * @return int Rows matched.
     */
    public function markSourceWithdrawn(int $airingId, int $sourceId): int
    {
        return $this->gateway->update(
            'airing_sources',
            ['is_withdrawn' => 1, 'updated_at' => $this->clock->now()],
            ['airing_id' => $airingId, 'source_id' => $sourceId],
        );
    }

    /**
     * @param int $airingId Airing id.
     * @return list<array<string, int|float|string|null>> Every source listing of the airing, by source id.
     */
    public function listSources(int $airingId): array
    {
        return $this->gateway->fetchAll('SELECT ' . self::SOURCE_COLUMNS . ' FROM `airing_sources` WHERE `airing_id` = ? ORDER BY `source_id`', [$airingId]);
    }

    /**
     * Finds the listing that a source's own item id points to (used to match the same showing again).
     *
     * @param int    $sourceId      Source id.
     * @param string $sourceItemRef The source's own id for the showing.
     * @return list<array<string, int|float|string|null>> Matching listings, by airing id.
     * @throws InvalidArgumentException When the reference is not a valid key.
     */
    public function findSourcesByItemRef(int $sourceId, string $sourceItemRef): array
    {
        Validation::assertKey($sourceItemRef, 'The source item reference', 255); // issue #96
        return $this->gateway->fetchAll(
            'SELECT ' . self::SOURCE_COLUMNS . ' FROM `airing_sources` WHERE `source_id` = ? AND `source_item_ref` = ? ORDER BY `airing_id`',
            [$sourceId, $sourceItemRef],
        );
    }

    /**
     * Stores one field value from one source. A newer value from the same source replaces the older one; a value
     * observed earlier than the stored one is ignored; equal times replace (the later call wins).
     *
     * @param int         $airingId   Airing id.
     * @param int         $sourceId   Source id.
     * @param string      $field      A catalogue field name.
     * @param string|null $valueText  The value as text (lists and objects as JSON), or null for no value.
     * @param bool        $isCleared  True to hide the field. Only the manual source may do this.
     * @param int         $observedAt When the source gave this value, Unix seconds.
     * @param int|null    $snapshotId The stored provider reply it came from, if any.
     * @return bool True when the value was stored, false when a newer one was already there.
     * @throws InvalidArgumentException When the field, the value or a clear request is not allowed.
     */
    public function setValue(int $airingId, int $sourceId, string $field, ?string $valueText, bool $isCleared, int $observedAt, ?int $snapshotId = null): bool
    {
        if (!$this->catalog->has($field)) {
            throw new InvalidArgumentException('Unknown airing field.');
        }
        Validation::assertKey($field, 'The field name', 40); // issue #96 (names are keys too)
        Validation::assertTime($observedAt, 'The observed time');
        if ($valueText !== null) {
            $this->catalog->assertValue($field, $valueText); // type and length
        }
        if ($isCleared && !$this->isManual($sourceId)) {
            throw new InvalidArgumentException('Only the manual source may clear a field.');
        }
        $cleared = 0; // bool stored as 0 or 1
        if ($isCleared) {
            $cleared = 1;
        }
        // Read and write together so a concurrent writer cannot slip an older value over a newer one.
        $stored = $this->gateway->transaction(function (DatabaseGateway $db) use ($airingId, $sourceId, $field, $valueText, $cleared, $observedAt, $snapshotId): bool {
            $current = $db->fetchValue(
                'SELECT `observed_at` FROM `airing_values` WHERE `airing_id` = ? AND `source_id` = ? AND `field` = ?',
                [$airingId, $sourceId, $field],
            );
            if ($current !== null && (int) $current > $observedAt) {
                return false; // a newer value from this source is already stored
            }
            $db->upsert(
                'airing_values',
                [
                    'airing_id' => $airingId,
                    'source_id' => $sourceId,
                    'field' => $field,
                    'value_text' => $valueText,
                    'is_cleared' => $cleared,
                    'observed_at' => $observedAt,
                    'snapshot_id' => $snapshotId,
                ],
                ['airing_id', 'source_id', 'field'],
                ['value_text', 'is_cleared', 'observed_at', 'snapshot_id'],
            );
            return true;
        });
        return $stored === true;
    }

    /**
     * @param int $airingId Airing id.
     * @return list<array<string, int|float|string|null>> Every stored value of the airing, by source id then field.
     */
    public function listValues(int $airingId): array
    {
        return $this->gateway->fetchAll('SELECT ' . self::VALUE_COLUMNS . ' FROM `airing_values` WHERE `airing_id` = ? ORDER BY `source_id`, `field`', [$airingId]);
    }

    /**
     * @param int $sourceId Source id.
     * @return bool True when the source exists and is of kind `manual`.
     */
    private function isManual(int $sourceId): bool
    {
        $kind = $this->gateway->fetchValue('SELECT `kind` FROM `sources` WHERE `id` = ?', [$sourceId]);
        return $kind === self::MANUAL_KIND;
    }
}
