<?php
/**
 * Tests for SqlScript, the splitter behind executeScript(). Pure text, no database.
 *
 * PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Database;

use NetPlayerEpg\Database\SqlScript;
use PHPUnit\Framework\TestCase;

/**
 * The splitting rule: a semicolon at a line end closes a statement; `--` lines are skipped.
 */
final class SqlScriptTest extends TestCase
{
    /** Statements are split at line-end semicolons and trimmed. */
    public function testSplitsAtLineEndSemicolons(): void
    {
        $parts = SqlScript::split("CREATE TABLE a (\n    id INT\n);\nDROP TABLE b;  \n");
        self::assertSame(["CREATE TABLE a (\n    id INT\n)", 'DROP TABLE b'], $parts);
    }

    /** Comment lines are skipped, blank statements are dropped and CRLF is understood. */
    public function testSkipsCommentsAndBlanks(): void
    {
        $parts = SqlScript::split("-- header;\r\n  -- indented comment\r\n;\r\nSELECT 1;\r\n\r\n");
        self::assertSame(['SELECT 1'], $parts);
    }

    /** A semicolon inside a line is not a split point; a final statement without one still counts. */
    public function testMidLineSemicolonAndMissingFinalSemicolon(): void
    {
        $parts = SqlScript::split("INSERT INTO t VALUES ('a;b');\nSELECT 2");
        self::assertSame(["INSERT INTO t VALUES ('a;b')", 'SELECT 2'], $parts);
    }

    /** Nothing in, nothing out. */
    public function testEmptyScript(): void
    {
        self::assertSame([], SqlScript::split(''));
    }
}
