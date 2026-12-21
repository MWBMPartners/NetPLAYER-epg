<?php
/**
 * Tests the row reader with made-up SQL text (B5: no real data).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Legacy;

use NetPlayerEpg\Legacy\IncompleteSql;
use NetPlayerEpg\Legacy\LegacyParseException;
use NetPlayerEpg\Legacy\SqlTupleParser;
use PHPUnit\Framework\TestCase;

/**
 * SqlTupleParser behaviour.
 */
final class SqlTupleParserTest extends TestCase
{
    /** Numbers, strings, NULL and the comma terminator. */
    public function testReadsPlainValues(): void
    {
        [$values, $next, $end] = SqlTupleParser::parseOne("\t(1, 'abc', NULL, 2.5),\n", 0);
        self::assertSame(['1', 'abc', null, '2.5'], $values);
        self::assertSame(',', $end);
        self::assertGreaterThan(0, $next);
    }

    /** Backslash escapes, doubled quotes, and brackets or commas inside strings. */
    public function testReadsEscapes(): void
    {
        [$values, , $end] = SqlTupleParser::parseOne("(1,'it\\'s, (ok)\\n','two''s','a\\\\b','\\%x');", 0);
        self::assertSame(['1', "it's, (ok)\n", "two's", 'a\\b', '\\%x'], $values);
        self::assertSame(';', $end);
    }

    /** Hex literals and _binary strings. */
    public function testReadsHexAndBinary(): void
    {
        [$values] = SqlTupleParser::parseOne("(0x4142,_binary 'zz',0x);", 0);
        self::assertSame(['AB', 'zz', ''], $values);
    }

    /** A string with a raw line break is incomplete until the next line is added. */
    public function testIncompleteWhenStringContinues(): void
    {
        $this->expectException(IncompleteSql::class);
        SqlTupleParser::parseOne("(1,'first line\n", 0);
    }

    /** Joined text then parses. */
    public function testJoinedLinesParse(): void
    {
        [$values] = SqlTupleParser::parseOne("(1,'first line\nsecond line'),\n", 0);
        self::assertSame(['1', "first line\nsecond line"], $values);
    }

    /** Text that is not a row is refused with a message that holds none of the text. */
    public function testRefusesGarbage(): void
    {
        try {
            SqlTupleParser::parseOne('SECRET-WORD', 0);
            self::fail('Expected an exception.');
        } catch (LegacyParseException $e) {
            self::assertStringNotContainsString('SECRET', $e->getMessage());
        }
    }

    /** Two rows on one line are read one after the other. */
    public function testTwoRowsOnOneLine(): void
    {
        [$first, $next] = SqlTupleParser::parseOne("(1,'a'),(2,'b');", 0);
        [$second, , $end] = SqlTupleParser::parseOne("(1,'a'),(2,'b');", $next);
        self::assertSame(['1', 'a'], $first);
        self::assertSame(['2', 'b'], $second);
        self::assertSame(';', $end);
    }
}
