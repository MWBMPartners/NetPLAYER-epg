<?php
/**
 * Shared checks for the guide repositories (docs/DATABASE-DESIGN.md section 2; issue #96).
 *
 * Issue #96: MySQL and MariaDB ignore trailing spaces when they compare `key` columns, but SQLite does not, so
 * 'bbc' and 'bbc ' would collide on one engine and coexist on the other. Every `key` value is therefore refused
 * when it has leading or trailing whitespace or any ASCII control character, before it reaches a database.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Epg;

use InvalidArgumentException;

/**
 * Static validation helpers. No database, no state.
 */
final class Validation
{
    /** The pattern a channel code must match (the stable public channel id). */
    public const CHANNEL_CODE_PATTERN = '/^[a-z0-9][a-z0-9.-]*$/D';

    /** The longest channel code the schema allows. */
    public const CHANNEL_CODE_MAX = 100;

    /** Matches any ASCII control character (0x00 to 0x1F and 0x7F). */
    private const CONTROL_PATTERN = '/[\x00-\x1F\x7F]/';

    /** Matches whitespace at the start or the end of a value. */
    private const EDGE_SPACE_PATTERN = '/^\s|\s$/D';

    /**
     * Refuses a `key` value that is empty, too long, has edge whitespace or has a control character.
     *
     * @param string $value  The value to check.
     * @param string $label  Plain name of the value, used in the error message.
     * @param int    $maxLen Longest length allowed, in characters.
     * @throws InvalidArgumentException When the value is not allowed.
     */
    public static function assertKey(string $value, string $label, int $maxLen): void
    {
        // An empty key is never meaningful.
        if ($value === '') {
            throw new InvalidArgumentException($label . ' must not be empty.');
        }
        // Control characters (tab, newline, NUL and so on) are refused anywhere in the value.
        if (preg_match(self::CONTROL_PATTERN, $value) === 1) {
            throw new InvalidArgumentException($label . ' must not contain control characters.');
        }
        // Whitespace at either end is refused (issue #96). Docs: https://www.php.net/manual/en/function.preg-match.php
        if (preg_match(self::EDGE_SPACE_PATTERN, $value) === 1) {
            throw new InvalidArgumentException($label . ' must not start or end with whitespace.');
        }
        // The length limit comes from the schema.
        if (self::length($value, $label) > $maxLen) {
            throw new InvalidArgumentException($label . ' must be at most ' . $maxLen . ' characters.');
        }
    }

    /**
     * Refuses a channel code that does not match ^[a-z0-9][a-z0-9.-]*$ (and the key rules).
     *
     * @param string $code The channel code.
     * @throws InvalidArgumentException When the code is not allowed.
     */
    public static function assertChannelCode(string $code): void
    {
        self::assertKey($code, 'The channel code', self::CHANNEL_CODE_MAX); // key rules first
        if (preg_match(self::CHANNEL_CODE_PATTERN, $code) !== 1) {
            throw new InvalidArgumentException('The channel code must start with a lower-case letter or digit and use only lower-case letters, digits, dots and hyphens.');
        }
    }

    /**
     * Refuses a free-text value that is longer than the schema allows.
     *
     * @param string $value  The text.
     * @param string $label  Plain name of the value.
     * @param int    $maxLen Longest length allowed, in characters.
     * @throws InvalidArgumentException When the text is too long or is not valid UTF-8.
     */
    public static function assertText(string $value, string $label, int $maxLen): void
    {
        if (self::length($value, $label) > $maxLen) {
            throw new InvalidArgumentException($label . ' must be at most ' . $maxLen . ' characters.');
        }
    }

    /**
     * Refuses an unusable time: it must be a whole number of Unix seconds, zero or more.
     *
     * @param int    $time  Unix seconds.
     * @param string $label Plain name of the value.
     * @throws InvalidArgumentException When the time is negative.
     */
    public static function assertTime(int $time, string $label): void
    {
        if ($time < 0) {
            throw new InvalidArgumentException($label . ' must be zero or more Unix seconds.');
        }
    }

    /**
     * Refuses a time range whose end is not after its start.
     *
     * @param int $startAt Start, Unix seconds.
     * @param int $endAt   End, Unix seconds.
     * @throws InvalidArgumentException When a time is negative or end_at is not greater than start_at.
     */
    public static function assertRange(int $startAt, int $endAt): void
    {
        self::assertTime($startAt, 'The start time'); // start is a valid time
        self::assertTime($endAt, 'The end time'); // end is a valid time
        if ($endAt <= $startAt) {
            throw new InvalidArgumentException('The end time must be after the start time.');
        }
    }

    /**
     * Refuses JSON text that does not parse. Docs: https://www.php.net/manual/en/function.json-validate.php
     *
     * @param string $json  The JSON text.
     * @param string $label Plain name of the value.
     * @throws InvalidArgumentException When the text is not valid JSON.
     */
    public static function assertJson(string $json, string $label): void
    {
        if (!json_validate($json)) {
            throw new InvalidArgumentException($label . ' must be valid JSON.');
        }
    }

    /**
     * Counts the characters of a UTF-8 string without needing the mbstring extension.
     *
     * @param string $value The text.
     * @param string $label Plain name of the value.
     * @return int Number of characters.
     * @throws InvalidArgumentException When the text is not valid UTF-8.
     */
    private static function length(string $value, string $label): int
    {
        // The `u` flag makes preg_* fail on invalid UTF-8, which the databases would refuse too.
        $count = preg_match_all('/./su', $value);
        if ($count === false) {
            throw new InvalidArgumentException($label . ' must be valid UTF-8 text.');
        }
        // preg_match_all stops at an invalid byte only by failing, so a clean count is the character count.
        return $count;
    }
}
