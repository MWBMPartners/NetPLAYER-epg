<?php
/**
 * In-memory stand-in for the dump reader. Holds made-up rows only (B5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Legacy\Support;

use NetPlayerEpg\Legacy\LegacyImportException;
use NetPlayerEpg\Legacy\LegacyReader;
use NetPlayerEpg\Legacy\LegacyTables;

/**
 * Serves rows from arrays, with the same allowed-table rule as the real reader.
 */
final class ArrayLegacyReader implements LegacyReader
{
    /**
     * @param array<string, list<array<string, string|null>>> $tables  Table name => rows.
     * @param list<string>                                     $skipped Names to report as skipped tables.
     */
    public function __construct(private readonly array $tables, private readonly array $skipped = [])
    {
    }

    /**
     * @param string $table An allowed table name.
     * @return list<array<string, string|null>> The rows (empty when none were given).
     * @throws LegacyImportException When the table is not allowed.
     */
    public function rows(string $table): iterable
    {
        if (!LegacyTables::isAllowed($table)) {
            throw new LegacyImportException('That table is not on the list of tables the importer may read.');
        }
        if (!array_key_exists($table, $this->tables)) {
            return [];
        }
        return $this->tables[$table];
    }

    /**
     * @return list<string> The names given at construction.
     */
    public function skippedTables(): array
    {
        return $this->skipped;
    }
}
