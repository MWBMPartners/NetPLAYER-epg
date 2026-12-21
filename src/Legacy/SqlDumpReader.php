<?php
/**
 * Streams the allowed tables out of a HeidiSQL / mysqldump style `.sql` file (docs/DATABASE-DESIGN.md section 4,
 * step 11; D-009, D-021).
 *
 * Only `INSERT ... (columns) VALUES (...),(...);` statements are understood, with the column list present. The file
 * must sit inside the folder given as `$allowedRoot` (in real use `_sql/_legacy/`). Inserts for tables that are not on
 * the allowed list are never parsed or kept: only the table name is noted, so the run can list what it skipped.
 * Values are never printed. Docs: https://www.php.net/manual/en/language.generators.overview.php
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Legacy;

use Generator;

/**
 * Reads one dump file, one pass per table.
 */
final class SqlDumpReader implements LegacyReader
{
    /** The longest stretch of an INSERT header searched for the word VALUES. */
    private const HEADER_LIMIT = 20000;

    /** @var string The real path of the dump file. */
    private string $path;

    /** @var array<string, true> Names of tables seen but not allowed. */
    private array $skipped = [];

    /**
     * @param string $file        Path of the dump file.
     * @param string $allowedRoot The only folder the file may sit in (for example `_sql/_legacy`).
     * @throws LegacyImportException When the file is missing or outside the allowed folder.
     */
    public function __construct(string $file, string $allowedRoot)
    {
        $root = realpath($allowedRoot); // resolves symbolic links and ..
        $real = realpath($file);
        if ($root === false || $real === false || !is_file($real)) {
            throw new LegacyImportException('The legacy file or its allowed folder was not found.');
        }
        // The file must be inside the folder, so nothing else on the machine can be fed in by mistake.
        if (!str_starts_with($real, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            throw new LegacyImportException('The legacy file must be inside the _sql/_legacy/ folder.');
        }
        $this->path = $real;
    }

    /**
     * @param string $table One of LegacyTables::ALLOWED.
     * @return Generator<int, array<string, string|null>> The rows of that table.
     * @throws LegacyImportException When the table is not allowed or the file is damaged.
     */
    public function rows(string $table): Generator
    {
        if (!LegacyTables::isAllowed($table)) {
            throw new LegacyImportException('That table is not on the list of tables the importer may read.');
        }
        $handle = fopen($this->path, 'rb');
        if ($handle === false) {
            throw new LegacyImportException('The legacy file could not be opened.');
        }
        try {
            $inWanted = false; // inside an INSERT for the wanted table
            $columns = []; // its column names
            $pending = ''; // text of a row that continues on the next line
            while (($line = fgets($handle)) !== false) {
                $text = ''; // the text to look for rows in
                if ($pending !== '') {
                    $text = $pending . $line; // a row (or string) that spans lines
                    $pending = '';
                } elseif (str_starts_with($line, 'INSERT')) {
                    $inWanted = false;
                    $name = self::tableOf($line);
                    if ($name === null) {
                        continue;
                    }
                    if ($name !== $table) {
                        $this->noteIfNotAllowed($name); // never parsed
                        continue;
                    }
                    [$columns, $text] = self::header($line);
                    $inWanted = true;
                } elseif ($inWanted && strspn($line, " \t(") > 0) {
                    $text = $line; // a continuation line of the wanted INSERT
                } else {
                    $inWanted = false; // some other statement
                    if (str_starts_with($line, 'CREATE TABLE')) {
                        $created = self::tableOf($line);
                        if ($created !== null) {
                            $this->noteIfNotAllowed($created);
                        }
                    }
                    continue;
                }
                $offset = 0; // position inside $text
                $length = strlen($text);
                while ($inWanted) {
                    $offset += strspn($text, " \t\r\n,", $offset);
                    if ($offset >= $length) {
                        break;
                    }
                    if ($text[$offset] === ';') {
                        $inWanted = false;
                        break;
                    }
                    try {
                        [$values, $next, $end] = SqlTupleParser::parseOne($text, $offset);
                    } catch (IncompleteSql $e) {
                        $pending = substr($text, $offset); // add the next line and try again
                        break;
                    }
                    $offset = $next;
                    if (count($values) !== count($columns)) {
                        throw new LegacyParseException('A row has a different number of values than columns.');
                    }
                    yield array_combine($columns, $values);
                    if ($end === ';') {
                        $inWanted = false;
                    }
                }
            }
            if ($pending !== '') {
                throw new LegacyParseException('The file ends in the middle of a row.');
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return list<string> Sorted names of tables found in the file that are not allowed (known after a pass).
     */
    public function skippedTables(): array
    {
        $names = array_keys($this->skipped);
        sort($names);
        return $names;
    }

    /**
     * @param string $name A table name found in the file.
     */
    private function noteIfNotAllowed(string $name): void
    {
        if (!LegacyTables::isAllowed($name)) {
            $this->skipped[$name] = true;
        }
    }

    /**
     * @param string $line A line starting INSERT or CREATE TABLE.
     * @return string|null The table name, or null when it cannot be read.
     */
    private static function tableOf(string $line): ?string
    {
        $head = substr($line, 0, 300); // the name is always near the start
        $pattern = '/^(?:INSERT\s+(?:(?:IGNORE|LOW_PRIORITY|DELAYED|HIGH_PRIORITY)\s+)*(?:INTO\s+)?|CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?)`?([A-Za-z0-9_$]+)`?/i';
        if (preg_match($pattern, $head, $found) !== 1) {
            return null;
        }
        return $found[1];
    }

    /**
     * Splits an INSERT line into its column names and the text after VALUES.
     *
     * @param string $line The INSERT line.
     * @return array{0: list<string>, 1: string} Column names and the rest of the line.
     * @throws LegacyParseException When the line has no column list or no VALUES.
     */
    private static function header(string $line): array
    {
        $cut = stripos(substr($line, 0, self::HEADER_LIMIT), 'VALUES');
        if ($cut === false) {
            throw new LegacyParseException('An INSERT line has no VALUES word.');
        }
        $head = substr($line, 0, $cut);
        if (preg_match('/\((.*)\)\s*$/s', $head, $found) !== 1) {
            throw new LegacyParseException('An INSERT for an allowed table has no column list.');
        }
        $columns = []; // names in order
        foreach (explode(',', $found[1]) as $part) {
            $name = trim($part, " \t\r\n`");
            if ($name === '') {
                throw new LegacyParseException('An INSERT has an empty column name.');
            }
            $columns[] = $name;
        }
        return [$columns, substr($line, $cut + 6)];
    }
}
