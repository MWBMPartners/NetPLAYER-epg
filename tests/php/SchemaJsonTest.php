<?php
/**
 * Tests for the canonical schema file _sql/schema/schema.json.
 *
 * The schema file is the identifier allowlist and the expected structure for the
 * database (docs/DATABASE-DESIGN.md sections 2 and 3). These tests check that it
 * parses, names every table that section 2 defines, and that every key, index and
 * foreign key points at columns and tables that really exist.
 * PHPUnit docs: https://docs.phpunit.de/
 * JSON docs: https://www.php.net/manual/en/function.json-decode.php
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1); // Strict types: scalar arguments must match their declared types (https://www.php.net/manual/en/language.types.declarations.php#language.types.declarations.strict)

namespace NetPlayerEpg\Tests; // Test classes live in the NetPlayerEpg\Tests namespace (PSR-4, see composer.json)

use PHPUnit\Framework\TestCase; // Base class for PHPUnit tests (https://docs.phpunit.de/en/12.0/writing-tests-for-phpunit.html)

/**
 * Checks the structure of _sql/schema/schema.json.
 */
final class SchemaJsonTest extends TestCase
{
    /**
     * Every table that section 2 of docs/DATABASE-DESIGN.md defines (23 tables), plus the four collector state tables
     * that docs/COLLECTOR-DESIGN.md section 6 (step 1, migration 0008) adds: 27 tables in all.
     */
    private const EXPECTED_TABLES = [
        'sources', // Reference data
        'organisations', // Reference data
        'channels', // Reference data
        'channel_numbers', // Reference data
        'channel_source_map', // Reference data
        'channel_priorities', // Reference data
        'airings', // Guide data
        'airing_sources', // Guide data
        'airing_values', // Guide data
        'resolved_airings', // Guide data
        'logos', // Logos
        'channel_logos', // Logos
        'partners', // API access
        'api_keys', // API access
        'api_key_scopes', // API access
        'jobs', // Running the system
        'dead_letters', // Running the system
        'locks', // Running the system
        'snapshots', // Running the system
        'settings', // Running the system
        'audit_log', // Running the system
        'request_logs', // Running the system
        'schema_migrations', // Running the system (the migration ledger)
        'source_state', // Collector state (migration 0008, docs/COLLECTOR-DESIGN.md section 6)
        'host_state', // Collector state (migration 0008)
        'http_cache', // Collector state (migration 0008)
        'fetch_state', // Collector state (migration 0008)
    ];

    /**
     * The naming rule from docs/DATABASE-DESIGN.md: lower-case snake_case, starting with a letter, at most 63 characters.
     * Regex docs: https://www.php.net/manual/en/book.pcre.php
     */
    private const NAME_PATTERN = '/^[a-z][a-z0-9_]{0,62}$/';

    /**
     * The logical column types that section 2 allows.
     */
    private const ALLOWED_TYPES = ['id', 'ref', 'unix', 'big', 'int', 'bool', 'str', 'key', 'text', 'json'];

    /**
     * Read and parse the schema file. Fails the test if the file is missing or is not valid JSON.
     *
     * @return array<mixed, mixed> The decoded top-level object.
     */
    private function loadSchema(): array
    {
        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'schema.json'; // Path from tests/php up to the repository root
        if (!is_file($path)) { // The file must exist before anything else can be checked
            $this->fail('schema.json is missing: ' . $path); // Stop with a clear message
        }
        $text = file_get_contents($path); // Read the whole file as one string (https://www.php.net/manual/en/function.file-get-contents.php)
        if (!is_string($text)) { // Reading can fail, which returns false
            $this->fail('schema.json could not be read'); // Stop with a clear message
        }
        $decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR); // Parse as arrays; any syntax error throws (https://www.php.net/manual/en/function.json-decode.php)
        if (!is_array($decoded)) { // The top level of the file must be a JSON object
            $this->fail('schema.json top level is not an object'); // Stop with a clear message
        }
        return $decoded; // Hand the parsed schema back to the caller
    }

    /**
     * Return the tables block of the schema, keyed by table name.
     *
     * @return array<string, array<mixed, mixed>> Each table's definition.
     */
    private function tables(): array
    {
        $schema = $this->loadSchema(); // Parse the whole file first
        if (!array_key_exists('tables', $schema) || !is_array($schema['tables'])) { // The file must have a tables object
            $this->fail('schema.json has no "tables" object'); // Stop with a clear message
        }
        $tables = []; // Collected table definitions
        foreach ($schema['tables'] as $name => $definition) { // Each table in the file
            if (!is_array($definition)) { // Each table must itself be an object
                $this->fail('Table definition is not an object: ' . (string) $name); // Stop with the table name
            }
            $tables[(string) $name] = $definition; // Keep it under its name as a string key
        }
        return $tables; // Hand back every table
    }

    /**
     * Return the column names of one table, in file order.
     *
     * @param array<string, array<mixed, mixed>> $tables All tables.
     * @param string $table The table to read.
     * @return list<string> The column names.
     */
    private function columnNames(array $tables, string $table): array
    {
        if (!array_key_exists($table, $tables)) { // The table itself must exist
            $this->fail('Table not found: ' . $table); // Stop with the table name
        }
        $columns = $this->columnDefinitions($tables, $table); // Read the column objects
        $names = []; // Collected names
        foreach (array_keys($columns) as $name) { // Each column key
            $names[] = (string) $name; // Keep it as a string
        }
        return $names; // Hand back the names
    }

    /**
     * Return the column definitions of one table, keyed by column name.
     *
     * @param array<string, array<mixed, mixed>> $tables All tables.
     * @param string $table The table to read.
     * @return array<string, array<mixed, mixed>> Each column's definition.
     */
    private function columnDefinitions(array $tables, string $table): array
    {
        if (!array_key_exists($table, $tables)) { // The table itself must exist
            $this->fail('Table not found: ' . $table); // Stop with the table name
        }
        $definition = $tables[$table]; // The table's object
        if (!array_key_exists('columns', $definition) || !is_array($definition['columns'])) { // It must have a columns object
            $this->fail('Table has no "columns" object: ' . $table); // Stop with the table name
        }
        $columns = []; // Collected column definitions
        foreach ($definition['columns'] as $name => $column) { // Each column in the file
            if (!is_array($column)) { // Each column must itself be an object
                $this->fail('Column definition is not an object: ' . $table . '.' . (string) $name); // Stop with the names
            }
            $columns[(string) $name] = $column; // Keep it under its name
        }
        return $columns; // Hand back the column definitions
    }

    /**
     * Turn a JSON value into a list of strings, failing the test if it is not one.
     *
     * @param mixed $value The JSON value to check.
     * @param string $label What the value is, for the failure message.
     * @return list<string> The strings.
     */
    private function stringsOf(mixed $value, string $label): array
    {
        if (!is_array($value)) { // The value must be a JSON array
            $this->fail($label . ' is not a list'); // Stop with a clear message
        }
        $strings = []; // Collected strings
        foreach ($value as $item) { // Each entry of the array
            if (!is_string($item)) { // Each entry must be a string (a name)
                $this->fail($label . ' contains a value that is not a name'); // Stop with a clear message
            }
            $strings[] = $item; // Keep the name
        }
        return $strings; // Hand back the names
    }

    /**
     * Read a list of lists (used for unique and index definitions) from one table.
     *
     * @param array<mixed, mixed> $definition One table's definition.
     * @param string $key The key to read: "unique" or "indexes".
     * @param string $table The table name, for the failure message.
     * @return list<list<string>> Each inner list is the columns of one unique key or index.
     */
    private function nestedLists(array $definition, string $key, string $table): array
    {
        if (!array_key_exists($key, $definition) || !is_array($definition[$key])) { // The key must be present as a list
            $this->fail('Table ' . $table . ' has no "' . $key . '" list'); // Stop with a clear message
        }
        $groups = []; // Collected groups
        foreach ($definition[$key] as $group) { // Each unique key or index
            $groups[] = $this->stringsOf($group, $table . ' ' . $key); // Check it and keep its column names
        }
        return $groups; // Hand back the groups
    }

    /**
     * Read the foreign keys of one table.
     *
     * @param array<mixed, mixed> $definition One table's definition.
     * @param string $table The table name, for the failure message.
     * @return list<array<mixed, mixed>> Each foreign key object.
     */
    private function foreignKeys(array $definition, string $table): array
    {
        if (!array_key_exists('foreign_keys', $definition) || !is_array($definition['foreign_keys'])) { // The list must be present
            $this->fail('Table ' . $table . ' has no "foreign_keys" list'); // Stop with a clear message
        }
        $keys = []; // Collected foreign keys
        foreach ($definition['foreign_keys'] as $key) { // Each foreign key object
            if (!is_array($key)) { // Each one must be an object
                $this->fail('Foreign key in ' . $table . ' is not an object'); // Stop with the table name
            }
            $keys[] = $key; // Keep it
        }
        return $keys; // Hand back the foreign keys
    }

    /**
     * The file parses and has the version and tables sections.
     */
    public function testFileParsesWithVersionAndTables(): void
    {
        $schema = $this->loadSchema(); // Parse with JSON_THROW_ON_ERROR (fails the test on bad JSON)
        $this->assertArrayHasKey('version', $schema); // The file must say which schema version it is
        $this->assertArrayHasKey('tables', $schema); // The file must list its tables
        $this->assertSame(1, $schema['version'], 'The first schema version is 1'); // The version must be the one this step writes
    }

    /**
     * Every table that section 2 names exists, and there are no extra tables.
     */
    public function testEveryExpectedTableExists(): void
    {
        $tables = $this->tables(); // All tables in the file
        foreach (self::EXPECTED_TABLES as $name) { // Each table that section 2 names
            $this->assertArrayHasKey($name, $tables, 'Table missing from schema.json: ' . $name); // Fail if it is absent
        }
        $this->assertCount(count(self::EXPECTED_TABLES), $tables, 'schema.json holds a table that section 2 does not name'); // Catch extra tables too
    }

    /**
     * Every table name and column name matches the naming pattern.
     */
    public function testEveryNameMatchesThePattern(): void
    {
        $tables = $this->tables(); // All tables in the file
        foreach ($tables as $tableName => $definition) { // Each table
            $this->assertMatchesRegularExpression(self::NAME_PATTERN, $tableName, 'Bad table name'); // The table name must match
            foreach ($this->columnNames($tables, $tableName) as $columnName) { // Each column of the table
                $this->assertMatchesRegularExpression(self::NAME_PATTERN, $columnName, 'Bad column name in ' . $tableName); // The column name must match
            }
        }
    }

    /**
     * Every column has one of the logical types that section 2 allows, and a boolean nullable flag.
     */
    public function testEveryColumnHasAnAllowedTypeAndNullableFlag(): void
    {
        $tables = $this->tables(); // All tables in the file
        foreach ($tables as $tableName => $definition) { // Each table
            foreach ($this->columnDefinitions($tables, $tableName) as $columnName => $column) { // Each column
                $label = $tableName . '.' . $columnName; // Name used in failure messages
                $this->assertArrayHasKey('type', $column, 'No type on ' . $label); // The type must be written
                $this->assertContains($column['type'], self::ALLOWED_TYPES, 'Unknown type on ' . $label); // The type must be one of the allowed ones
                $this->assertArrayHasKey('nullable', $column, 'No nullable flag on ' . $label); // The nullable flag must be written
                $this->assertIsBool($column['nullable'], 'nullable is not true or false on ' . $label); // It must be a real boolean
            }
        }
    }

    /**
     * Every table has a primary key with at least one column.
     */
    public function testEveryTableHasAPrimaryKey(): void
    {
        $tables = $this->tables(); // All tables in the file
        foreach ($tables as $tableName => $definition) { // Each table
            $primary = $this->stringsOfKey($definition, 'primary_key', $tableName); // The primary key columns
            $this->assertNotEmpty($primary, 'No primary key on ' . $tableName); // A table with no primary key is a fault
        }
    }

    /**
     * Every primary key, unique, index and foreign key column exists in its own table.
     */
    public function testKeyAndIndexColumnsExist(): void
    {
        $tables = $this->tables(); // All tables in the file
        foreach ($tables as $tableName => $definition) { // Each table
            $names = $this->columnNames($tables, $tableName); // The columns that really exist
            $primary = $this->stringsOfKey($definition, 'primary_key', $tableName); // The primary key columns
            foreach ($primary as $column) { // Each primary key column
                $this->assertContains($column, $names, 'Primary key column missing: ' . $tableName . '.' . $column); // It must exist
            }
            foreach ($this->nestedLists($definition, 'unique', $tableName) as $group) { // Each unique key
                foreach ($group as $column) { // Each column in it
                    $this->assertContains($column, $names, 'Unique column missing: ' . $tableName . '.' . $column); // It must exist
                }
            }
            foreach ($this->nestedLists($definition, 'indexes', $tableName) as $group) { // Each index
                foreach ($group as $column) { // Each column in it
                    $this->assertContains($column, $names, 'Index column missing: ' . $tableName . '.' . $column); // It must exist
                }
            }
            foreach ($this->foreignKeys($definition, $tableName) as $key) { // Each foreign key
                $columns = $this->stringsOfKey($key, 'columns', $tableName); // The columns the foreign key uses
                foreach ($columns as $column) { // Each column the key uses
                    $this->assertContains($column, $names, 'Foreign key column missing: ' . $tableName . '.' . $column); // It must exist
                }
            }
        }
    }

    /**
     * Every foreign key points at a table and column that exist.
     */
    public function testForeignKeyTargetsExist(): void
    {
        $tables = $this->tables(); // All tables in the file
        foreach ($tables as $tableName => $definition) { // Each table
            foreach ($this->foreignKeys($definition, $tableName) as $key) { // Each foreign key
                $this->assertArrayHasKey('references', $key, 'Foreign key without a target in ' . $tableName); // The target must be written
                $reference = $key['references']; // The "table.column" text
                $this->assertIsString($reference, 'Foreign key target is not text in ' . $tableName); // It must be text
                $parts = explode('.', $reference); // Split "table.column" into its two halves (https://www.php.net/manual/en/function.explode.php)
                $this->assertCount(2, $parts, 'Foreign key target must be table.column: ' . $reference); // There must be exactly one dot
                $targetTable = $parts[0]; // The table the key points at
                $targetColumn = $parts[1]; // The column the key points at
                $this->assertArrayHasKey($targetTable, $tables, 'Foreign key target table missing: ' . $reference); // The target table must exist
                $this->assertContains($targetColumn, $this->columnNames($tables, $targetTable), 'Foreign key target column missing: ' . $reference); // The target column must exist
            }
        }
    }

    /**
     * Every string and key column has a positive length, and no other column type has one.
     */
    public function testStringAndKeyColumnsHaveLengths(): void
    {
        $tables = $this->tables(); // All tables in the file
        foreach ($tables as $tableName => $definition) { // Each table
            foreach ($this->columnDefinitions($tables, $tableName) as $columnName => $column) { // Each column
                $label = $tableName . '.' . $columnName; // Name used in failure messages
                if ($column['type'] === 'str' || $column['type'] === 'key') { // Only these two types carry a length
                    $this->assertArrayHasKey('length', $column, 'No length on ' . $label); // The length must be written
                    $this->assertIsInt($column['length'], 'Length is not a whole number on ' . $label); // It must be a whole number
                    $this->assertGreaterThan(0, $column['length'], 'Length must be above zero on ' . $label); // And above zero
                }
            }
        }
    }

    /**
     * Read a list of column names from a table definition, failing the test if it is missing.
     *
     * @param array<mixed, mixed> $definition One table's definition.
     * @param string $key The key to read, for example "primary_key".
     * @param string $table The table name, for the failure message.
     * @return list<string> The column names.
     */
    private function stringsOfKey(array $definition, string $key, string $table): array
    {
        if (!array_key_exists($key, $definition)) { // The key must be present
            $this->fail('Table ' . $table . ' has no "' . $key . '"'); // Stop with a clear message
        }
        return $this->stringsOf($definition[$key], $table . ' ' . $key); // Check it is a list of names and return it
    }
}
