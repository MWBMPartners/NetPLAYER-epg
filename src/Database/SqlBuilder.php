<?php
/**
 * Builds SQL text plus ordered parameters for the gateway's helper methods.
 *
 * Enforces design rules 1 to 3: positional ? placeholders only, allowlisted backticked names, no quote
 * characters in SQL text, and a placeholder count equal to the parameter count.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database;

use NetPlayerEpg\Database\Exception\InvalidQueryException;

/**
 * Pure SQL text builder: it never touches a database.
 *
 * @phpstan-type Param int|float|string|bool|Blob|null
 * @phpstan-type Statement array{sql: string, params: list<int|float|string|bool|Blob|null>}
 */
final class SqlBuilder
{
    /**
     * @param SchemaCatalog $catalog         Allowed table and column names.
     * @param Engine        $engine          Engine family.
     * @param bool          $mariaDb         True for MariaDB (upsert uses VALUES() instead of a row alias).
     * @param int           $maxPlaceholders Most ? marks allowed in one statement.
     */
    public function __construct(
        private readonly SchemaCatalog $catalog, // the name allowlist
        private readonly Engine $engine, // sqlite or mysql family
        private readonly bool $mariaDb, // MariaDB flavour of MySQL
        private readonly int $maxPlaceholders, // chunk limit for insertMany
    ) {
    }

    /**
     * Tell MariaDB from MySQL using the server's version text.
     *
     * @param string $serverVersion For example "11.4.4-MariaDB" or "8.4.3".
     * @return bool True for MariaDB.
     */
    public static function isMariaDb(string $serverVersion): bool
    {
        // MariaDB reports its name inside the version string. Docs: https://www.php.net/manual/en/function.stripos.php
        return stripos($serverVersion, 'mariadb') !== false;
    }

    /**
     * Validate a table name and backtick it.
     *
     * @param string $table Table name.
     * @return string Backticked name.
     * @throws InvalidQueryException When the name is malformed or not in the schema.
     */
    public function quoteTable(string $table): string
    {
        $this->assertName($table); // shape check
        // Must be a known table.
        if (!$this->catalog->hasTable($table)) {
            throw new InvalidQueryException('Unknown table name.'); // refuse and do not echo the name
        }
        return '`' . $table . '`'; // backtick it
    }

    /**
     * Validate a column of a table and backtick it.
     *
     * @param string $table  Table name (already known).
     * @param string $column Column name.
     * @return string Backticked name.
     * @throws InvalidQueryException When the name is malformed or not a column of the table.
     */
    public function quoteColumn(string $table, string $column): string
    {
        $this->assertName($column); // shape check
        // Must be a known column of this table.
        if (!$this->catalog->hasColumn($table, $column)) {
            throw new InvalidQueryException('Unknown column name.'); // refuse and do not echo the name
        }
        return '`' . $column . '`'; // backtick it
    }

    /**
     * Validate a name that may be any table or any column, then backtick it.
     *
     * @param string $name Table or column name.
     * @return string Backticked name.
     * @throws InvalidQueryException When the name is not allowlisted.
     */
    public function quoteIdentifier(string $name): string
    {
        $this->assertName($name); // shape check
        // A table name is fine.
        if ($this->catalog->hasTable($name)) {
            return '`' . $name . '`'; // backtick it
        }
        // Otherwise look for a column of that name in any table.
        foreach ($this->catalog->tableNames() as $table) {
            if ($this->catalog->hasColumn($table, $name)) {
                return '`' . $name . '`'; // backtick it
            }
        }
        throw new InvalidQueryException('Unknown identifier.'); // refuse and do not echo the name
    }

    /**
     * Check caller-supplied SQL: no quote characters, no comment markers, no numeric literals, matching placeholder count, allowed param types.
     *
     * @param string                $sql    SQL text.
     * @param array<mixed>          $params Values in placeholder order.
     * @throws InvalidQueryException On any breach.
     */
    public static function assertSafe(string $sql, array $params): void
    {
        // Rule 2: no string literals, so no ' or ".
        if (strpos($sql, "'") !== false || strpos($sql, '"') !== false) {
            throw new InvalidQueryException('SQL text must not contain quote characters; bind values instead.');
        }
        // Rule 2 (spirit): comment markers can hide the rest of a statement, so they are refused anywhere.
        foreach (['--', '/*', '*/', '#'] as $marker) {
            if (strpos($sql, $marker) !== false) {
                throw new InvalidQueryException('SQL text must not contain comment markers.');
            }
        }
        // Rule 2 (spirit): numbers are values too, so they must be bound. Backticked names may hold digits.
        $withoutNames = preg_replace('/`[^`]*`/', '``', $sql); // drop backtick-quoted identifiers
        // A digit not glued to a word, or a leading-dot decimal, is a number token. Docs: https://www.php.net/manual/en/function.preg-match.php
        if ($withoutNames === null || preg_match('/(?<![A-Za-z0-9_$])[0-9]|(?<![A-Za-z0-9_$])\.[0-9]/', $withoutNames) === 1) {
            throw new InvalidQueryException('SQL text must not contain numeric literals; bind values instead.');
        }
        // The params must be a plain list (positional binding).
        if (!array_is_list($params)) {
            throw new InvalidQueryException('Parameters must be a list.');
        }
        // Every param must be one of the allowed types.
        foreach ($params as $param) {
            if ($param !== null && !is_int($param) && !is_float($param) && !is_string($param) && !is_bool($param) && !($param instanceof Blob)) {
                throw new InvalidQueryException('Parameter has a type that cannot be bound.');
            }
        }
        // Rule 1: placeholders and params must pair up exactly.
        if (substr_count($sql, '?') !== count($params)) {
            throw new InvalidQueryException('Placeholder count does not match parameter count.');
        }
    }

    /**
     * Build an INSERT of one row.
     *
     * @param string                                         $table Table name.
     * @param array<string, int|float|string|bool|Blob|null> $row   Column => value.
     * @return array{sql: string, params: list<int|float|string|bool|Blob|null>}
     */
    public function insert(string $table, array $row): array
    {
        $quotedTable = $this->quoteTable($table); // validated table
        $names = $this->quoteColumns($table, array_keys($row), 'Row'); // validated columns
        $marks = implode(', ', array_fill(0, count($names), '?')); // one ? per column
        $sql = 'INSERT INTO ' . $quotedTable . ' (' . implode(', ', $names) . ') VALUES (' . $marks . ')'; // statement text
        return $this->finish($sql, array_values($row)); // validate and return
    }

    /**
     * Build INSERTs for many rows, split so no statement exceeds maxPlaceholders.
     *
     * @param string                                      $table   Table name.
     * @param list<string>                                $columns Column names.
     * @param list<list<int|float|string|bool|Blob|null>> $rows    Values per row.
     * @return list<array{sql: string, params: list<int|float|string|bool|Blob|null>}> One statement per chunk.
     */
    public function insertMany(string $table, array $columns, array $rows): array
    {
        $quotedTable = $this->quoteTable($table); // validated table
        $names = $this->quoteColumns($table, $columns, 'Column list'); // validated columns
        $width = count($names); // values per row
        $perChunk = intdiv($this->maxPlaceholders, $width); // rows that fit in one statement
        // A single row must fit.
        if ($perChunk < 1) {
            throw new InvalidQueryException('Too many columns for one statement.');
        }
        // Every row must have exactly one value per column.
        foreach ($rows as $row) {
            if (count($row) !== $width) {
                throw new InvalidQueryException('Row width does not match column list.');
            }
        }
        $rowMarks = '(' . implode(', ', array_fill(0, $width, '?')) . ')'; // marks for one row
        $statements = []; // collects the chunks
        // Walk the rows chunk by chunk.
        foreach (array_chunk($rows, $perChunk) as $chunk) {
            $params = []; // values of this chunk
            foreach ($chunk as $row) {
                foreach ($row as $value) {
                    $params[] = $value; // append in order
                }
            }
            $marks = implode(', ', array_fill(0, count($chunk), $rowMarks)); // marks for the chunk
            $sql = 'INSERT INTO ' . $quotedTable . ' (' . implode(', ', $names) . ') VALUES ' . $marks; // statement text
            $statements[] = $this->finish($sql, $params); // validate and store
        }
        return $statements;
    }

    /**
     * Build an UPDATE.
     *
     * @param string                                         $table Table name.
     * @param array<string, int|float|string|bool|Blob|null> $set   Column => new value.
     * @param array<string, int|float|string|bool|Blob|null> $where Column => required value (null = IS NULL).
     * @return array{sql: string, params: list<int|float|string|bool|Blob|null>}
     */
    public function update(string $table, array $set, array $where): array
    {
        $quotedTable = $this->quoteTable($table); // validated table
        $names = $this->quoteColumns($table, array_keys($set), 'Set list'); // validated columns
        $assignments = []; // "`col` = ?" pieces
        foreach ($names as $name) {
            $assignments[] = $name . ' = ?'; // one assignment per column
        }
        $whereParts = $this->buildWhere($table, $where); // WHERE text and params
        $sql = 'UPDATE ' . $quotedTable . ' SET ' . implode(', ', $assignments) . ' WHERE ' . $whereParts['sql']; // statement text
        return $this->finish($sql, array_merge(array_values($set), $whereParts['params'])); // set values first, then where
    }

    /**
     * Build a DELETE.
     *
     * @param string                                         $table Table name.
     * @param array<string, int|float|string|bool|Blob|null> $where Column => required value (null = IS NULL).
     * @return array{sql: string, params: list<int|float|string|bool|Blob|null>}
     */
    public function delete(string $table, array $where): array
    {
        $quotedTable = $this->quoteTable($table); // validated table
        $whereParts = $this->buildWhere($table, $where); // WHERE text and params
        $sql = 'DELETE FROM ' . $quotedTable . ' WHERE ' . $whereParts['sql']; // statement text
        return $this->finish($sql, $whereParts['params']); // validate and return
    }

    /**
     * Build an upsert in the engine's own form (design rule 5).
     *
     * @param string                                         $table           Table name.
     * @param array<string, int|float|string|bool|Blob|null> $row             Column => value.
     * @param list<string>                                   $conflictColumns Columns that identify an existing row.
     * @param list<string>                                   $updateColumns   Columns to overwrite on conflict.
     * @return array{sql: string, params: list<int|float|string|bool|Blob|null>}
     */
    public function upsert(string $table, array $row, array $conflictColumns, array $updateColumns): array
    {
        $insert = $this->insert($table, $row); // base INSERT (validates table, row and params)
        $conflict = $this->quoteColumns($table, $conflictColumns, 'Conflict list'); // validated conflict columns
        $update = $this->quoteColumns($table, $updateColumns, 'Update list'); // validated update columns
        // Conflict and update columns must be columns of the row being written.
        foreach (array_merge($conflictColumns, $updateColumns) as $name) {
            if (!array_key_exists($name, $row)) {
                throw new InvalidQueryException('Upsert column is missing from the row.');
            }
        }
        $assignments = []; // "`col` = <new value>" pieces
        // SQLite form: ON CONFLICT (cols) DO UPDATE SET c = excluded.c
        if ($this->engine === Engine::Sqlite) {
            foreach ($update as $name) {
                $assignments[] = $name . ' = excluded.' . $name; // excluded = the row we tried to insert
            }
            $tail = ' ON CONFLICT (' . implode(', ', $conflict) . ') DO UPDATE SET ' . implode(', ', $assignments);
        } elseif ($this->mariaDb) { // MariaDB has no row alias
            foreach ($update as $name) {
                $assignments[] = $name . ' = VALUES(' . $name . ')'; // VALUES() = the row we tried to insert
            }
            $tail = ' ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments);
        } else { // MySQL 8.0.19+ row alias
            foreach ($update as $name) {
                $assignments[] = $name . ' = `new`.' . $name; // `new` = alias of the inserted row
            }
            $tail = ' AS `new` ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments);
        }
        return $this->finish($insert['sql'] . $tail, $insert['params']); // validate and return
    }

    /**
     * Check a name against the shape rule ^[a-z][a-z0-9_]{0,62}$.
     *
     * @param string $name Candidate name.
     * @throws InvalidQueryException When it does not match.
     */
    private function assertName(string $name): void
    {
        // \z (not $) so a trailing newline cannot slip through. Docs: https://www.php.net/manual/en/function.preg-match.php
        if (preg_match('/^[a-z][a-z0-9_]{0,62}\z/', $name) !== 1) {
            throw new InvalidQueryException('Name has an invalid shape.'); // refuse and do not echo the name
        }
    }

    /**
     * Validate and backtick a non-empty list of columns.
     *
     * @param string       $table Table name.
     * @param array<mixed> $names Candidate column names.
     * @param string       $label Used in the error text.
     * @return list<string> Backticked names.
     */
    private function quoteColumns(string $table, array $names, string $label): array
    {
        // An empty list would give broken SQL.
        if ($names === []) {
            throw new InvalidQueryException($label . ' must not be empty.');
        }
        $quoted = []; // result
        foreach ($names as $name) {
            // Integer keys come from list-shaped input where a map was expected.
            if (!is_string($name)) {
                throw new InvalidQueryException($label . ' must use column names.');
            }
            $quoted[] = $this->quoteColumn($table, $name); // validate and backtick
        }
        return $quoted;
    }

    /**
     * Build "`a` = ? AND `b` IS NULL"; null values are not bound.
     *
     * @param string                                         $table Table name.
     * @param array<string, int|float|string|bool|Blob|null> $where Column => value.
     * @return array{sql: string, params: list<int|float|string|bool|Blob|null>}
     */
    private function buildWhere(string $table, array $where): array
    {
        // An empty where would touch every row, so it is refused.
        if ($where === []) {
            throw new InvalidQueryException('Where must not be empty.');
        }
        $names = $this->quoteColumns($table, array_keys($where), 'Where'); // validated columns
        $parts = []; // condition pieces
        $params = []; // bound values
        $index = 0; // position in $names
        foreach ($where as $value) {
            if ($value === null) {
                $parts[] = $names[$index] . ' IS NULL'; // null is compared with IS NULL and not bound
            } else {
                $parts[] = $names[$index] . ' = ?'; // everything else is bound
                $params[] = $value; // keep order
            }
            $index++; // next column
        }
        return ['sql' => implode(' AND ', $parts), 'params' => $params];
    }

    /**
     * Run the final safety check over built SQL and return it.
     *
     * @param string                                $sql    SQL text.
     * @param list<int|float|string|bool|Blob|null> $params Values.
     * @return array{sql: string, params: list<int|float|string|bool|Blob|null>}
     */
    private function finish(string $sql, array $params): array
    {
        self::assertSafe($sql, $params); // same rules as caller SQL
        return ['sql' => $sql, 'params' => $params];
    }
}
