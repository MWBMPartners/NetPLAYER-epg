<?php
/**
 * Where the importer gets old rows from (docs/DATABASE-DESIGN.md section 4, step 11).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Legacy;

/**
 * A source of old rows. The real one streams a SQL dump file; tests use an in-memory fake.
 */
interface LegacyReader
{
    /**
     * Streams the rows of one allowed table. Values are the raw column text, or null for a database NULL.
     *
     * @param string $table One of LegacyTables::ALLOWED.
     * @return iterable<array<string, string|null>> Rows as column name => value.
     * @throws LegacyImportException When the table is not on the allowed list or the source is damaged.
     */
    public function rows(string $table): iterable;

    /**
     * @return list<string> Names of tables that were present but never read (known after reading).
     */
    public function skippedTables(): array;
}
