<?php
/**
 * Compares a database's real structure with `_sql/schema/schema.json` (docs/DATABASE-DESIGN.md section 3).
 *
 * It reads the structure only through the gateway: on MySQL and MariaDB from `information_schema`; on SQLite from
 * the PRAGMA table-valued functions (`pragma_table_info` and friends). Types are compared as logical types:
 * the check asks "could this physical column have been made from that logical type?". SQLite has only INTEGER
 * and TEXT, so it cannot tell `ref` from `unix` or `str` from `key`; MySQL can tell `key` (ascii) from `str`
 * and checks lengths. CHECK constraints and defaults are not compared.
 * SQLite docs: https://www.sqlite.org/pragma.html#pragfunc
 * MySQL docs: https://dev.mysql.com/doc/refman/8.4/en/information-schema.html
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database\Migration;

use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Engine;

/**
 * Read-only structure comparison.
 *
 * @phpstan-type RealColumn array{kind: string, length: int, ascii: bool, nullable: bool}
 * @phpstan-type RealTable array{columns: array<string, RealColumn>, pk: list<string>, unique: list<string>, indexes: list<string>, fks: list<string>}
 */
final class StructureVerifier
{
    /**
     * @param DatabaseGateway $db The connection to read the structure through.
     */
    public function __construct(private readonly DatabaseGateway $db)
    {
    }

    /**
     * @param array<mixed> $schema The decoded schema.json.
     * @return list<string> Every difference found, in plain words; empty when the structure matches.
     */
    public function verify(array $schema): array
    {
        $expected = $this->expectedTables($schema); // what the schema file says
        $real = $this->realTables(); // what the database has
        $problems = []; // differences found
        foreach ($expected as $table => $spec) {
            // A table the schema names but the database lacks.
            if (!array_key_exists($table, $real)) {
                $problems[] = 'missing table ' . $table;
                continue; // nothing more to compare for it
            }
            foreach ($this->compareTable($table, $spec, $real[$table]) as $problem) {
                $problems[] = $problem; // collect this table's differences
            }
        }
        foreach (array_keys($real) as $table) {
            // A table the database has but the schema does not name.
            if (!array_key_exists($table, $expected)) {
                $problems[] = 'extra table ' . $table;
            }
        }
        return $problems;
    }

    /**
     * Turn the schema document into a checked, typed structure.
     *
     * @param array<mixed> $schema The decoded schema.json.
     * @return array<string, array{columns: array<string, array{type: string, length: int, nullable: bool}>, pk: list<string>, unique: list<string>, indexes: list<string>, fks: list<array{columns: list<string>, signature: string}>}>
     */
    private function expectedTables(array $schema): array
    {
        $tables = []; // result
        $rawTables = [];
        if (isset($schema['tables']) && is_array($schema['tables'])) {
            $rawTables = $schema['tables']; // the tables map
        }
        foreach ($rawTables as $name => $table) {
            if (!is_array($table)) {
                continue; // malformed entry: ignore
            }
            $columns = []; // column => spec
            $rawColumns = [];
            if (isset($table['columns']) && is_array($table['columns'])) {
                $rawColumns = $table['columns'];
            }
            foreach ($rawColumns as $columnName => $column) {
                if (!is_array($column)) {
                    continue; // malformed entry: ignore
                }
                $type = 'str'; // fallback
                if (isset($column['type']) && is_string($column['type'])) {
                    $type = $column['type'];
                }
                $length = 0; // only str and key have a length
                if (isset($column['length']) && is_int($column['length'])) {
                    $length = $column['length'];
                }
                $columns[(string) $columnName] = [
                    'type' => $type,
                    'length' => $length,
                    'nullable' => isset($column['nullable']) && $column['nullable'] === true,
                ];
            }
            $foreignKeys = []; // each: columns plus a signature
            if (isset($table['foreign_keys']) && is_array($table['foreign_keys'])) {
                foreach ($table['foreign_keys'] as $foreignKey) {
                    if (!is_array($foreignKey)) {
                        continue; // malformed entry: ignore
                    }
                    $fkColumns = $this->stringList($this->item($foreignKey, 'columns'));
                    $references = '';
                    if (isset($foreignKey['references']) && is_string($foreignKey['references'])) {
                        $references = $foreignKey['references']; // "table.column"
                    }
                    $targetTable = explode('.', $references)[0]; // the table part
                    $cascade = isset($foreignKey['cascade']) && $foreignKey['cascade'] === true;
                    $foreignKeys[] = [
                        'columns' => $fkColumns,
                        'signature' => implode(',', $fkColumns) . ' -> ' . $targetTable . ' (' . $this->deleteRule($cascade) . ')',
                    ];
                }
            }
            $tables[(string) $name] = [
                'columns' => $columns,
                'pk' => $this->stringList($this->item($table, 'primary_key')),
                'unique' => $this->signatures($this->item($table, 'unique')),
                'indexes' => $this->signatures($this->item($table, 'indexes')),
                'fks' => $foreignKeys,
            ];
        }
        return $tables;
    }

    /**
     * @param array<mixed> $map Any array.
     * @param string       $key Key to read.
     * @return mixed The value, or null when the key is absent.
     */
    private function item(array $map, string $key): mixed
    {
        if (array_key_exists($key, $map)) {
            return $map[$key]; // present
        }
        return null; // absent
    }

    /**
     * @param bool $cascade True for ON DELETE CASCADE.
     * @return string The rule's name.
     */
    private function deleteRule(bool $cascade): string
    {
        if ($cascade) {
            return 'cascade'; // children go with the parent
        }
        return 'restrict'; // the parent cannot be deleted while children exist
    }

    /**
     * @param mixed $value Anything.
     * @return list<string> The strings in it, or an empty list.
     */
    private function stringList(mixed $value): array
    {
        $list = [];
        if (!is_array($value)) {
            return $list; // not a list
        }
        foreach ($value as $item) {
            if (is_string($item)) {
                $list[] = $item; // keep text items
            }
        }
        return $list;
    }

    /**
     * @param mixed $value A list of column lists.
     * @return list<string> One signature per column list (columns joined with commas, order kept).
     */
    private function signatures(mixed $value): array
    {
        $signatures = [];
        if (!is_array($value)) {
            return $signatures;
        }
        foreach ($value as $columns) {
            $signatures[] = implode(',', $this->stringList($columns));
        }
        return $signatures;
    }

    /**
     * Compare one table.
     *
     * @param string                                                                                                                                                                    $table    Table name.
     * @param array{columns: array<string, array{type: string, length: int, nullable: bool}>, pk: list<string>, unique: list<string>, indexes: list<string>, fks: list<array{columns: list<string>, signature: string}>} $spec     Expected structure.
     * @param array{columns: array<string, array{kind: string, length: int, ascii: bool, nullable: bool}>, pk: list<string>, unique: list<string>, indexes: list<string>, fks: list<string>}                  $real     Real structure.
     * @return list<string> Differences.
     */
    private function compareTable(string $table, array $spec, array $real): array
    {
        $problems = [];
        foreach ($spec['columns'] as $column => $want) {
            // A column the schema names but the table lacks.
            if (!array_key_exists($column, $real['columns'])) {
                $problems[] = 'missing column ' . $table . '.' . $column;
                continue;
            }
            $have = $real['columns'][$column];
            if (!$this->typeMatches($want['type'], $want['length'], $have)) {
                $problems[] = 'column ' . $table . '.' . $column . ' has the wrong type: expected ' . $this->logicalText($want['type'], $want['length']) . ', found ' . $this->realText($have);
            }
            // Primary-key columns are skipped: SQLite does not report NOT NULL for an INTEGER key.
            if (!in_array($column, $spec['pk'], true) && $want['nullable'] !== $have['nullable']) {
                $problems[] = 'column ' . $table . '.' . $column . ' should be ' . $this->nullText($want['nullable']) . ' but is ' . $this->nullText($have['nullable']);
            }
        }
        foreach (array_keys($real['columns']) as $column) {
            // A column the table has but the schema does not name.
            if (!array_key_exists($column, $spec['columns'])) {
                $problems[] = 'extra column ' . $table . '.' . $column;
            }
        }
        if ($spec['pk'] !== $real['pk']) {
            $problems[] = 'primary key of ' . $table . ' differs: expected (' . implode(',', $spec['pk']) . '), found (' . implode(',', $real['pk']) . ')';
        }
        $problems = array_merge(
            $problems,
            $this->compareSets('unique index', $table, $spec['unique'], $real['unique']),
        );
        // Indexes the database made by itself for a foreign key are not "extra".
        $implicit = [];
        foreach ($spec['fks'] as $foreignKey) {
            $implicit[] = implode(',', $foreignKey['columns']);
        }
        $realIndexes = array_values(array_filter($real['indexes'], static function (string $signature) use ($spec, $implicit): bool {
            return in_array($signature, $spec['indexes'], true) || !in_array($signature, $implicit, true);
        }));
        $problems = array_merge($problems, $this->compareSets('index', $table, $spec['indexes'], $realIndexes));
        $wantedKeys = [];
        foreach ($spec['fks'] as $foreignKey) {
            $wantedKeys[] = $foreignKey['signature'];
        }
        return array_merge($problems, $this->compareSets('foreign key', $table, $wantedKeys, $real['fks']));
    }

    /**
     * @param string       $label    "index", "unique index" or "foreign key".
     * @param string       $table    Table name.
     * @param list<string> $expected Signatures the schema wants.
     * @param list<string> $real     Signatures the database has.
     * @return list<string> Missing and extra items.
     */
    private function compareSets(string $label, string $table, array $expected, array $real): array
    {
        $problems = [];
        foreach ($expected as $signature) {
            if (!in_array($signature, $real, true)) {
                $problems[] = 'missing ' . $label . ' ' . $table . '(' . $signature . ')';
            }
        }
        foreach ($real as $signature) {
            if (!in_array($signature, $expected, true)) {
                $problems[] = 'extra ' . $label . ' ' . $table . '(' . $signature . ')';
            }
        }
        return $problems;
    }

    /**
     * @param bool $nullable True when NULL is allowed.
     * @return string Words for the message.
     */
    private function nullText(bool $nullable): string
    {
        if ($nullable) {
            return 'nullable';
        }
        return 'NOT NULL';
    }

    /**
     * @param string $type   Logical type.
     * @param int    $length Length (str and key only).
     * @return string Words for the message.
     */
    private function logicalText(string $type, int $length): string
    {
        if ($length > 0) {
            return $type . '(' . $length . ')';
        }
        return $type;
    }

    /**
     * @param array{kind: string, length: int, ascii: bool, nullable: bool} $column The real column.
     * @return string Words for the message.
     */
    private function realText(array $column): string
    {
        $text = $column['kind']; // physical kind
        if ($column['length'] > 0) {
            $text .= '(' . $column['length'] . ')';
        }
        if ($column['ascii']) {
            $text .= ' ascii';
        }
        return $text;
    }

    /**
     * Could the real column have been made from the logical type?
     *
     * @param string                                                        $type   Logical type.
     * @param int                                                           $length Logical length.
     * @param array{kind: string, length: int, ascii: bool, nullable: bool} $column The real column.
     * @return bool True when it fits.
     */
    private function typeMatches(string $type, int $length, array $column): bool
    {
        if ($this->db->engine() === Engine::Sqlite) {
            // SQLite has two storage kinds only.
            if (in_array($type, ['id', 'ref', 'unix', 'big', 'int', 'bool'], true)) {
                return $column['kind'] === 'integer';
            }
            return $column['kind'] === 'text';
        }
        if ($type === 'id' || $type === 'ref' || $type === 'unix' || $type === 'big') {
            return $column['kind'] === 'bigint';
        }
        if ($type === 'int') {
            return $column['kind'] === 'int';
        }
        if ($type === 'bool') {
            return $column['kind'] === 'bool';
        }
        if ($type === 'str') {
            return $column['kind'] === 'varchar' && !$column['ascii'] && $column['length'] === $length;
        }
        if ($type === 'key') {
            return $column['kind'] === 'varchar' && $column['ascii'] && $column['length'] === $length;
        }
        // text and json
        return $column['kind'] === 'mediumtext';
    }

    /**
     * @return array<string, array{columns: array<string, array{kind: string, length: int, ascii: bool, nullable: bool}>, pk: list<string>, unique: list<string>, indexes: list<string>, fks: list<string>}> Real tables.
     */
    private function realTables(): array
    {
        if ($this->db->engine() === Engine::Sqlite) {
            return $this->realSqlite();
        }
        return $this->realMysql();
    }

    /**
     * @return array<string, array{columns: array<string, array{kind: string, length: int, ascii: bool, nullable: bool}>, pk: list<string>, unique: list<string>, indexes: list<string>, fks: list<string>}> Tables read with PRAGMA functions.
     */
    private function realSqlite(): array
    {
        $tables = [];
        $names = $this->db->fetchAll('SELECT `name` FROM `sqlite_master` WHERE `type` = ? AND substr(`name`, ?, ?) <> ? ORDER BY `name`', ['table', 1, 7, 'sqlite_']); // numbers are bound, never written into SQL text
        foreach ($names as $nameRow) {
            $table = (string) $nameRow['name'];
            $columns = []; // column => facts
            $keyed = []; // pk position => column
            $info = $this->db->fetchAll('SELECT `name`, `type`, `notnull`, `pk` FROM pragma_table_info(?) ORDER BY `cid`', [$table]);
            foreach ($info as $row) {
                $columns[(string) $row['name']] = [
                    'kind' => strtolower((string) $row['type']),
                    'length' => 0,
                    'ascii' => false,
                    'nullable' => (int) $row['notnull'] === 0,
                ];
                if ((int) $row['pk'] > 0) {
                    $keyed[(int) $row['pk']] = (string) $row['name']; // position in the key
                }
            }
            ksort($keyed); // key order
            $unique = [];
            $indexes = [];
            $list = $this->db->fetchAll('SELECT `name`, `unique`, `origin`, `partial` FROM pragma_index_list(?)', [$table]);
            foreach ($list as $index) {
                // The key's own automatic index and partial indexes are not compared.
                if ((string) $index['origin'] === 'pk' || (int) $index['partial'] === 1) {
                    continue;
                }
                $parts = [];
                $cols = $this->db->fetchAll('SELECT `name` FROM pragma_index_info(?) ORDER BY `seqno`', [(string) $index['name']]);
                foreach ($cols as $col) {
                    $parts[] = (string) $col['name'];
                }
                if ((int) $index['unique'] === 1) {
                    $unique[] = implode(',', $parts);
                } else {
                    $indexes[] = implode(',', $parts);
                }
            }
            $groups = []; // foreign-key id => ['to' => table, 'cols' => [], 'rule' => rule]
            $fkRows = $this->db->fetchAll('SELECT `id`, `seq`, `table`, `from`, `on_delete` FROM pragma_foreign_key_list(?) ORDER BY `id`, `seq`', [$table]);
            foreach ($fkRows as $row) {
                $id = (int) $row['id'];
                if (!isset($groups[$id])) {
                    $groups[$id] = ['to' => (string) $row['table'], 'cols' => [], 'rule' => strtolower((string) $row['on_delete'])];
                }
                $groups[$id]['cols'][] = (string) $row['from'];
            }
            $fks = [];
            foreach ($groups as $group) {
                $rule = 'restrict'; // SQLite reports "NO ACTION" when none was written
                if ($group['rule'] === 'cascade') {
                    $rule = 'cascade';
                }
                $fks[] = implode(',', $group['cols']) . ' -> ' . $group['to'] . ' (' . $rule . ')';
            }
            $tables[$table] = ['columns' => $columns, 'pk' => array_values($keyed), 'unique' => $unique, 'indexes' => $indexes, 'fks' => $fks];
        }
        return $tables;
    }

    /**
     * @return array<string, array{columns: array<string, array{kind: string, length: int, ascii: bool, nullable: bool}>, pk: list<string>, unique: list<string>, indexes: list<string>, fks: list<string>}> Tables read from information_schema.
     */
    private function realMysql(): array
    {
        $tables = [];
        $names = $this->db->fetchAll('SELECT `TABLE_NAME` AS `t` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_TYPE` = ?', ['BASE TABLE']);
        foreach ($names as $row) {
            $tables[(string) $row['t']] = ['columns' => [], 'pk' => [], 'unique' => [], 'indexes' => [], 'fks' => []];
        }
        $columns = $this->db->fetchAll('SELECT `TABLE_NAME` AS `t`, `COLUMN_NAME` AS `c`, `DATA_TYPE` AS `d`, `COLUMN_TYPE` AS `ct`, `CHARACTER_MAXIMUM_LENGTH` AS `len`, `CHARACTER_SET_NAME` AS `cs`, `IS_NULLABLE` AS `n` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() ORDER BY `TABLE_NAME`, `ORDINAL_POSITION`');
        foreach ($columns as $row) {
            $table = (string) $row['t'];
            if (!isset($tables[$table])) {
                continue; // a view
            }
            $kind = strtolower((string) $row['d']);
            if ($kind === 'tinyint' && str_starts_with(strtolower((string) $row['ct']), 'tinyint(1)')) {
                $kind = 'bool'; // the design's bool type
            }
            $tables[$table]['columns'][(string) $row['c']] = [
                'kind' => $kind,
                'length' => (int) $row['len'],
                'ascii' => strtolower((string) $row['cs']) === 'ascii',
                'nullable' => strtoupper((string) $row['n']) === 'YES',
            ];
        }
        $stats = $this->db->fetchAll('SELECT `TABLE_NAME` AS `t`, `INDEX_NAME` AS `i`, `NON_UNIQUE` AS `nu`, `COLUMN_NAME` AS `c` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() ORDER BY `TABLE_NAME`, `INDEX_NAME`, `SEQ_IN_INDEX`');
        $grouped = []; // table => index name => ['unique' => bool, 'cols' => []]
        foreach ($stats as $row) {
            $table = (string) $row['t'];
            $index = (string) $row['i'];
            if (!isset($grouped[$table][$index])) {
                $grouped[$table][$index] = ['unique' => (int) $row['nu'] === 0, 'cols' => []];
            }
            $grouped[$table][$index]['cols'][] = (string) $row['c'];
        }
        foreach ($grouped as $table => $indexes) {
            if (!isset($tables[$table])) {
                continue;
            }
            foreach ($indexes as $name => $index) {
                if ($name === 'PRIMARY') {
                    $tables[$table]['pk'] = $index['cols']; // the primary key
                } elseif ($index['unique']) {
                    $tables[$table]['unique'][] = implode(',', $index['cols']);
                } else {
                    $tables[$table]['indexes'][] = implode(',', $index['cols']);
                }
            }
        }
        $fkRows = $this->db->fetchAll('SELECT k.`TABLE_NAME` AS `t`, k.`CONSTRAINT_NAME` AS `n`, k.`COLUMN_NAME` AS `c`, k.`REFERENCED_TABLE_NAME` AS `rt`, r.`DELETE_RULE` AS `dr` FROM `information_schema`.`KEY_COLUMN_USAGE` AS k JOIN `information_schema`.`REFERENTIAL_CONSTRAINTS` AS r ON r.`CONSTRAINT_SCHEMA` = k.`CONSTRAINT_SCHEMA` AND r.`CONSTRAINT_NAME` = k.`CONSTRAINT_NAME` AND r.`TABLE_NAME` = k.`TABLE_NAME` WHERE k.`TABLE_SCHEMA` = DATABASE() AND k.`REFERENCED_TABLE_NAME` IS NOT NULL ORDER BY k.`TABLE_NAME`, k.`CONSTRAINT_NAME`, k.`ORDINAL_POSITION`');
        $keys = []; // table => constraint => parts
        foreach ($fkRows as $row) {
            $table = (string) $row['t'];
            $name = (string) $row['n'];
            if (!isset($keys[$table][$name])) {
                $rule = 'restrict'; // RESTRICT and NO ACTION both mean "refuse"
                if (strtoupper((string) $row['dr']) === 'CASCADE') {
                    $rule = 'cascade';
                }
                $keys[$table][$name] = ['to' => (string) $row['rt'], 'rule' => $rule, 'cols' => []];
            }
            $keys[$table][$name]['cols'][] = (string) $row['c'];
        }
        foreach ($keys as $table => $constraints) {
            if (!isset($tables[$table])) {
                continue;
            }
            foreach ($constraints as $constraint) {
                $tables[$table]['fks'][] = implode(',', $constraint['cols']) . ' -> ' . $constraint['to'] . ' (' . $constraint['rule'] . ')';
            }
        }
        return $tables;
    }
}
