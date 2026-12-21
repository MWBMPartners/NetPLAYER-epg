<?php
/**
 * Splits a trusted SQL script (a migration file) into single statements.
 *
 * Used only by the drivers' executeScript() method. The rule is deliberately simple (docs/DATABASE-DESIGN.md
 * section 3): a statement ends with a semicolon at the end of a line, and lines that start with `--` are
 * comments. A semicolon inside a text literal is therefore safe unless it is the last character on a line.
 * There is no quote-character check, because migration SQL legitimately contains literals.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database;

/**
 * Pure text splitter: it never touches a database.
 */
final class SqlScript
{
    /**
     * @param string $sql The whole script.
     * @return list<string> The statements in order, without their final semicolon and without comment lines.
     */
    public static function split(string $sql): array
    {
        $normalised = str_replace(["\r\n", "\r"], "\n", $sql); // one kind of line ending
        $statements = []; // finished statements
        $buffer = []; // lines of the statement being read
        foreach (explode("\n", $normalised) as $line) {
            // Comment-only lines are skipped (the B1 header of a migration file is made of them).
            if (str_starts_with(ltrim($line), '--')) {
                continue; // skip the comment line
            }
            $buffer[] = $line; // keep this line
            // A semicolon at the end of a line closes the statement.
            if (str_ends_with(rtrim($line), ';')) {
                $statements[] = self::finish($buffer); // close it
                $buffer = []; // start the next one
            }
        }
        // A last statement without a closing semicolon still counts.
        if ($buffer !== []) {
            $statements[] = self::finish($buffer);
        }
        // Blank statements (stray semicolons, trailing blank lines) are dropped.
        return array_values(array_filter($statements, static function (string $statement): bool {
            return $statement !== ''; // keep real statements only
        }));
    }

    /**
     * @param list<string> $lines The lines of one statement.
     * @return string The statement text without surrounding blanks or its final semicolon.
     */
    private static function finish(array $lines): string
    {
        $text = trim(implode("\n", $lines)); // join and trim
        if (str_ends_with($text, ';')) {
            $text = trim(substr($text, 0, -1)); // drop the closing semicolon
        }
        return $text;
    }
}
