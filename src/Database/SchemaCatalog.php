<?php
/**
 * The list of tables and columns that SQL helpers may name (loaded from _sql/schema/schema.json).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database;

use InvalidArgumentException;

/**
 * Allowlist of table and column names. Shape: {"version":1,"tables":{"<table>":{"columns":{"<col>":{...}}}}}.
 */
final class SchemaCatalog
{
    /** @var array<string, array<string, true>> Table name => set of column names. */
    private array $tables = [];

    /**
     * @param array<mixed> $schema Already-decoded schema document.
     * @throws InvalidArgumentException When the document does not have the expected shape.
     */
    public function __construct(array $schema)
    {
        // The "tables" key must hold an array.
        if (!isset($schema['tables']) || !is_array($schema['tables'])) {
            throw new InvalidArgumentException('Schema has no tables list.'); // refuse a malformed document
        }
        // Walk every table entry.
        foreach ($schema['tables'] as $tableName => $table) {
            // Each table needs a name and a columns map.
            if (!is_string($tableName) || !is_array($table) || !isset($table['columns']) || !is_array($table['columns'])) {
                throw new InvalidArgumentException('Schema table entry is malformed.'); // refuse a malformed table
            }
            $columns = []; // collects this table's column names
            // Walk every column entry; only the names matter here.
            foreach (array_keys($table['columns']) as $columnName) {
                $columns[(string) $columnName] = true; // remember the column name
            }
            $this->tables[$tableName] = $columns; // remember the table
        }
    }

    /**
     * Build a catalog from a JSON file.
     *
     * @param string $path Path to schema.json.
     * @return self
     * @throws InvalidArgumentException When the file cannot be read or is not valid JSON.
     */
    public static function fromFile(string $path): self
    {
        // Read the file; @ is avoided, so check existence first.
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException('Schema file cannot be read.'); // refuse a missing file
        }
        $text = file_get_contents($path); // the raw JSON text
        if ($text === false) {
            throw new InvalidArgumentException('Schema file cannot be read.'); // refuse an unreadable file
        }
        // Decode to arrays. Docs: https://www.php.net/manual/en/function.json-decode.php
        $decoded = json_decode($text, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Schema file is not valid JSON.'); // refuse bad JSON
        }
        return new self($decoded); // build from the decoded array
    }

    /**
     * @param string $table Table name.
     * @return bool True when the table is in the schema.
     */
    public function hasTable(string $table): bool
    {
        // array_key_exists also works for names whose value is an empty array.
        return array_key_exists($table, $this->tables);
    }

    /**
     * @param string $table  Table name.
     * @param string $column Column name.
     * @return bool True when the table has that column.
     */
    public function hasColumn(string $table, string $column): bool
    {
        // Unknown table means unknown column.
        if (!$this->hasTable($table)) {
            return false; // no such table
        }
        return array_key_exists($column, $this->tables[$table]); // is the column listed?
    }

    /**
     * @return list<string> Every table name, in file order.
     */
    public function tableNames(): array
    {
        // Keys are table names. Cast keeps them strings even if numeric-looking.
        return array_map('strval', array_keys($this->tables));
    }
}
