<?php
/**
 * Reads and writes `resolved_airings`, the table the API and exporters read (docs/DATABASE-DESIGN.md section 2,
 * step 9; D-015, D-023).
 *
 * Resolved rows are never deleted by this class (D-023). The served window (how far back and ahead) is decided by
 * the caller, which passes the range in. Only the DatabaseGateway interface is used, with bound parameters;
 * `resolved_at` comes from the injected Clock.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Epg;

use InvalidArgumentException;
use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;

/**
 * Resolved (winning-value) airings.
 */
final class ResolvedAiringRepository
{
    /** Columns read for every resolved airing. */
    private const COLUMNS = '`airing_id`, `channel_id`, `start_at`, `end_at`, `title`, `is_hidden`, `data_json`, `sources_json`, `content_hash`, `resolved_at`';

    /**
     * @param DatabaseGateway $gateway The database to use.
     * @param Clock           $clock   Source of `resolved_at`.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Creates or replaces the resolved row of an airing (unique on airing id).
     *
     * @param int         $airingId    Airing id.
     * @param int         $channelId   Channel id.
     * @param int         $startAt     Winning start, Unix seconds.
     * @param int         $endAt       Winning end, Unix seconds, after the start.
     * @param string|null $title       Winning title (at most 500 characters), or null.
     * @param bool        $isHidden    True when a higher-priority airing overlaps and wins.
     * @param string      $dataJson    The winning fields, as JSON text.
     * @param string      $sourcesJson The winning source per group, as JSON text.
     * @param string      $contentHash SHA-256 of `$dataJson`, 64 lower-case hex digits.
     * @throws InvalidArgumentException When a value is not allowed.
     */
    public function upsert(int $airingId, int $channelId, int $startAt, int $endAt, ?string $title, bool $isHidden, string $dataJson, string $sourcesJson, string $contentHash): void
    {
        Validation::assertRange($startAt, $endAt);
        if ($title !== null) {
            Validation::assertText($title, 'The title', 500);
        }
        Validation::assertJson($dataJson, 'The data');
        Validation::assertJson($sourcesJson, 'The sources');
        if (preg_match('/^[0-9a-f]{64}$/D', $contentHash) !== 1) {
            throw new InvalidArgumentException('The content hash must be 64 lower-case hex digits.');
        }
        $hidden = 0; // bool stored as 0 or 1
        if ($isHidden) {
            $hidden = 1;
        }
        // Insert, or overwrite every column except the airing id when the row exists.
        $this->gateway->upsert(
            'resolved_airings',
            [
                'airing_id' => $airingId,
                'channel_id' => $channelId,
                'start_at' => $startAt,
                'end_at' => $endAt,
                'title' => $title,
                'is_hidden' => $hidden,
                'data_json' => $dataJson,
                'sources_json' => $sourcesJson,
                'content_hash' => $contentHash,
                'resolved_at' => $this->clock->now(),
            ],
            ['airing_id'],
            ['channel_id', 'start_at', 'end_at', 'title', 'is_hidden', 'data_json', 'sources_json', 'content_hash', 'resolved_at'],
        );
    }

    /**
     * @param int $airingId Airing id.
     * @return array<string, int|float|string|null>|null The resolved row, or null.
     */
    public function find(int $airingId): ?array
    {
        return $this->gateway->fetchOne('SELECT ' . self::COLUMNS . ' FROM `resolved_airings` WHERE `airing_id` = ?', [$airingId]);
    }

    /**
     * Reads the resolved airings of a channel that overlap a time range. The caller works out the served window
     * (look-back and look-ahead, D-023) and passes it in as the range.
     *
     * @param int  $channelId     Channel id.
     * @param int  $fromAt        Range start, Unix seconds.
     * @param int  $toAt          Range end, Unix seconds, after the start.
     * @param bool $includeHidden True to include rows hidden by an overlap.
     * @return list<array<string, int|float|string|null>> Rows by start time then airing id.
     * @throws InvalidArgumentException When the range is not valid.
     */
    public function listForChannel(int $channelId, int $fromAt, int $toAt, bool $includeHidden = false): array
    {
        Validation::assertRange($fromAt, $toAt);
        $sql = 'SELECT ' . self::COLUMNS . ' FROM `resolved_airings` WHERE `channel_id` = ? AND `start_at` < ? AND `end_at` > ?';
        $params = [$channelId, $toAt, $fromAt]; // placeholders in order
        if (!$includeHidden) {
            $sql .= ' AND `is_hidden` = ?'; // hide overlap losers by default
            $params[] = 0;
        }
        return $this->gateway->fetchAll($sql . ' ORDER BY `start_at`, `airing_id`', $params);
    }
}
