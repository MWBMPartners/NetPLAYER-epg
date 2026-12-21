<?php
/**
 * Reads one `( value, value, ... )` row out of a SQL INSERT statement (docs/DATABASE-DESIGN.md section 4, step 11).
 *
 * Understands quoted strings with backslash escapes and doubled quotes, NULL, hex literals (0x...), `_binary '...'`
 * prefixes and bare numbers. MySQL string rules: https://dev.mysql.com/doc/refman/8.4/en/string-literals.html
 * Error messages never contain text from the file (B5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Legacy;

/**
 * Stateless row reader.
 */
final class SqlTupleParser
{
    /** What a backslash followed by this letter stands for. */
    private const ESCAPES = [
        '0' => "\0",
        'n' => "\n",
        'r' => "\r",
        't' => "\t",
        'b' => "\x08",
        'Z' => "\x1A",
    ];

    /**
     * Reads the first row found at or after $offset.
     *
     * @param string $text   Text holding the row (one or more lines).
     * @param int    $offset Where to start looking.
     * @return array{0: list<string|null>, 1: int, 2: string} The values, the offset after the row (and its comma or
     *                                                         semicolon), and that terminator ('' when there is none).
     * @throws IncompleteSql      When the text ends inside the row.
     * @throws LegacyParseException When the text is not a row.
     */
    public static function parseOne(string $text, int $offset): array
    {
        $length = strlen($text); // bytes in the text
        $pos = self::skipSpace($text, $offset, $length);
        if ($pos >= $length) {
            throw new IncompleteSql('The row has not started.');
        }
        if ($text[$pos] !== '(') {
            throw new LegacyParseException('A row does not start with an opening bracket.');
        }
        $pos++; // past the bracket
        $values = []; // values read so far
        while (true) {
            $pos = self::skipSpace($text, $pos, $length);
            if ($pos >= $length) {
                throw new IncompleteSql('The row is not finished.');
            }
            [$value, $pos] = self::readValue($text, $pos, $length);
            $values[] = $value;
            $pos = self::skipSpace($text, $pos, $length);
            if ($pos >= $length) {
                throw new IncompleteSql('The row is not finished.');
            }
            $mark = $text[$pos]; // comma = another value, bracket = end of row
            if ($mark === ',') {
                $pos++;
                continue;
            }
            if ($mark === ')') {
                $pos++;
                break;
            }
            throw new LegacyParseException('A value is followed by something unexpected.');
        }
        $pos = self::skipSpace($text, $pos, $length);
        if ($pos >= $length) {
            return [$values, $pos, ''];
        }
        $end = $text[$pos]; // comma = more rows follow, semicolon = statement ends
        if ($end === ',' || $end === ';') {
            return [$values, $pos + 1, $end];
        }
        throw new LegacyParseException('A row is followed by something unexpected.');
    }

    /**
     * @param string $text   The text.
     * @param int    $pos    Where to start.
     * @param int    $length Length of the text.
     * @return int The offset of the first byte that is not white space.
     */
    private static function skipSpace(string $text, int $pos, int $length): int
    {
        // Spaces, tabs and line ends sit between values.
        $skip = strspn($text, " \t\r\n", $pos);
        $next = $pos + $skip;
        if ($next > $length) {
            return $length;
        }
        return $next;
    }

    /**
     * @param string $text   The text.
     * @param int    $pos    Offset of the value's first byte.
     * @param int    $length Length of the text.
     * @return array{0: string|null, 1: int} The value and the offset after it.
     * @throws IncompleteSql When the value is cut off.
     */
    private static function readValue(string $text, int $pos, int $length): array
    {
        $first = $text[$pos];
        if ($first === "'") {
            return self::readString($text, $pos + 1, $length);
        }
        // A character-set introducer such as _binary or _utf8mb4 may come before a string.
        if ($first === '_' && preg_match('/\G_[A-Za-z0-9]+\s*/', $text, $found, 0, $pos) === 1) {
            $next = $pos + strlen($found[0]);
            if ($next < $length && $text[$next] === "'") {
                return self::readString($text, $next + 1, $length);
            }
        }
        // Anything else is a bare token: NULL, a number or a hex literal.
        $size = strcspn($text, ',)', $pos);
        if ($pos + $size >= $length) {
            throw new IncompleteSql('A value is cut off.');
        }
        $token = trim(substr($text, $pos, $size));
        if (strcasecmp($token, 'NULL') === 0) {
            return [null, $pos + $size];
        }
        if (preg_match('/^0x([0-9A-Fa-f]*)$/D', $token, $hex) === 1 && strlen($hex[1]) % 2 === 0) {
            $bytes = hex2bin($hex[1]);
            if ($bytes === false) {
                throw new LegacyParseException('A hex value is not valid.');
            }
            return [$bytes, $pos + $size];
        }
        return [$token, $pos + $size];
    }

    /**
     * @param string $text   The text.
     * @param int    $pos    Offset just after the opening quote.
     * @param int    $length Length of the text.
     * @return array{0: string, 1: int} The unescaped string and the offset after the closing quote.
     * @throws IncompleteSql When the closing quote is missing.
     */
    private static function readString(string $text, int $pos, int $length): array
    {
        $buffer = ''; // the string so far
        while (true) {
            // Copy everything up to the next quote or backslash in one go (strings can be very long).
            $run = strcspn($text, "\\'", $pos);
            if ($pos + $run >= $length) {
                throw new IncompleteSql('A string is not closed.');
            }
            $buffer .= substr($text, $pos, $run);
            $pos += $run;
            if ($text[$pos] === "'") {
                // A doubled quote is one quote inside the string; a single one ends it.
                if ($pos + 1 < $length && $text[$pos + 1] === "'") {
                    $buffer .= "'";
                    $pos += 2;
                    continue;
                }
                return [$buffer, $pos + 1];
            }
            // A backslash: the next byte says what it stands for.
            if ($pos + 1 >= $length) {
                throw new IncompleteSql('A string is not closed.');
            }
            $letter = $text[$pos + 1];
            $pos += 2;
            if (array_key_exists($letter, self::ESCAPES)) {
                $buffer .= self::ESCAPES[$letter];
            } elseif ($letter === '%' || $letter === '_') {
                $buffer .= '\\' . $letter; // MySQL keeps the backslash for these two
            } else {
                $buffer .= $letter; // \\ \' \" and any other letter stand for themselves
            }
        }
    }
}
