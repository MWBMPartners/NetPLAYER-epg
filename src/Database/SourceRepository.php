<?php
/**
 * Reads the reference table of value sources (docs/DATABASE-DESIGN.md sections 2 and 4, step 8).
 *
 * The source order rule (section 2): `manual` always comes first and `legacy` always comes last, whatever their
 * ranks say. Everything else is ordered by its rank, then by id. Only the DatabaseGateway interface is used, with
 * bound parameters.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database;

/**
 * Source lookups.
 */
final class SourceRepository
{
    /** The code of the source that always ranks first. */
    private const FIRST_KIND = 'manual';

    /** The kind of the source that always ranks last. */
    private const LAST_KIND = 'legacy';

    /** Columns read for every source, in the order they are returned. */
    private const COLUMNS = '`id`, `code`, `name`, `kind`, `default_rank`, `is_enabled`, `paused_until`, `credit_text`, `register_path`, `created_at`, `updated_at`';

    /**
     * @param DatabaseGateway $gateway The database to read from.
     */
    public function __construct(private readonly DatabaseGateway $gateway)
    {
    }

    /**
     * Finds one source by its code.
     *
     * @param string $code The source code, such as `manual`.
     * @return array<string, int|float|string|null>|null The source row, or null when there is none.
     */
    public function findByCode(string $code): ?array
    {
        // Select one row by code (bound value).
        return $this->gateway->fetchOne('SELECT ' . self::COLUMNS . ' FROM `sources` WHERE `code` = ?', [$code]);
    }

    /**
     * Lists the enabled sources in priority order: manual first, legacy last, the rest by rank then id.
     *
     * @return list<array<string, int|float|string|null>> The source rows in order.
     */
    public function listEnabled(): array
    {
        // Enabled flag 1 is bound as an integer; rows come back ordered by rank, then id.
        $rows = $this->gateway->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM `sources` WHERE `is_enabled` = ? ORDER BY `default_rank`, `id`',
            [1],
        );
        $first = []; // manual sources, kept in front
        $middle = []; // every other source, in rank order
        $last = []; // legacy sources, kept at the end
        foreach ($rows as $row) {
            // Sort each row into one of the three groups by its kind.
            if ($row['kind'] === self::FIRST_KIND) {
                $first[] = $row; // always first
            } elseif ($row['kind'] === self::LAST_KIND) {
                $last[] = $row; // always last
            } else {
                $middle[] = $row; // ordered by rank
            }
        }
        // Join the groups in order; array_merge re-indexes the list.
        return array_merge($first, $middle, $last);
    }
}
