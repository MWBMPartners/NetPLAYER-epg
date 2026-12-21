<?php
/**
 * Reads and writes the non-secret settings table (docs/DATABASE-DESIGN.md sections 2 and 3, step 8).
 *
 * Every value is stored as JSON text in `value_json`. The class talks to the database only through the
 * DatabaseGateway interface, with bound parameters. Times come from the injected Clock (design rule 8).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database;

use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Settings access: get, typed get, set (upsert) and list all.
 */
final class SettingsRepository
{
    /** Setting names: a lower-case letter, then letters, digits, dots or underscores; 99 characters at most. */
    private const NAME_PATTERN = '/^[a-z][a-z0-9_.]{0,98}$/D';

    /** The setting that says how many days back a request may look by default. */
    private const LOOKBACK_NAME = 'served.lookback_default_days';

    /** Lowest allowed default look-back, in days. */
    private const LOOKBACK_MIN = 0;

    /** Highest allowed look-back, in days (the code constant that caps what a request may widen to). */
    private const LOOKBACK_MAX = 7;

    /** The setting that says how many days ahead the guide is served. */
    private const AHEAD_NAME = 'served.ahead_days';

    /** Lowest allowed look-ahead, in days. */
    private const AHEAD_MIN = 1;

    /** Highest allowed look-ahead, in days. */
    private const AHEAD_MAX = 14;

    /** Longest allowed `updated_by` text (the schema's limit). */
    private const UPDATED_BY_MAX = 100;

    /** Flags for json_decode: associative arrays, depth 512, throw on bad JSON. */
    private const DECODE_FLAGS = JSON_THROW_ON_ERROR;

    /**
     * @param DatabaseGateway $gateway The database to use.
     * @param Clock           $clock   Source of `updated_at` times.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Reads one setting.
     *
     * @param string $name Setting name.
     * @return mixed The decoded value, or null when the setting does not exist.
     * @throws InvalidArgumentException When the name is not a valid setting name.
     */
    public function get(string $name): mixed
    {
        $this->assertName($name); // refuse a bad name before any query
        // Fetch the stored JSON text for this name (bound value, no literals).
        $text = $this->gateway->fetchValue('SELECT `value_json` FROM `settings` WHERE `name` = ?', [$name]);
        if (!is_string($text)) {
            return null; // no such setting
        }
        // Decode the JSON text; a bad value throws JsonException. Docs: https://www.php.net/manual/en/function.json-decode.php
        return json_decode($text, true, 512, self::DECODE_FLAGS);
    }

    /**
     * Reads one setting that must be a whole number.
     *
     * @param string $name Setting name.
     * @return int The value.
     * @throws InvalidArgumentException  When the name is not a valid setting name.
     * @throws UnexpectedValueException  When the setting is missing or is not a whole number.
     */
    public function getInt(string $name): int
    {
        $value = $this->get($name); // decoded value or null
        if (!is_int($value)) {
            throw new UnexpectedValueException('Setting ' . $name . ' is missing or is not a whole number.');
        }
        return $value; // a whole number
    }

    /**
     * Writes one setting, creating it or replacing its value (upsert).
     *
     * @param string $name  Setting name (any valid name; the two served-window names have range checks).
     * @param mixed  $value JSON-encodable value.
     * @param string $by    Who made the change (for example 'migration' or an admin's label); at most 100 characters.
     * @throws InvalidArgumentException When a name, a range or `$by` is not allowed.
     */
    public function set(string $name, mixed $value, string $by): void
    {
        $this->assertName($name); // refuse a bad name
        $this->assertValue($name, $value); // refuse an out-of-range served window
        if ($by === '' || strlen($by) > self::UPDATED_BY_MAX) {
            throw new InvalidArgumentException('The changed-by text must be 1 to 100 characters.'); // length rule
        }
        // Encode the value as JSON text; a value that cannot be encoded throws JsonException.
        $json = json_encode($value, JSON_THROW_ON_ERROR);
        // Insert, or overwrite the value, time and author when the name already exists.
        $this->gateway->upsert(
            'settings',
            [
                'name' => $name,
                'value_json' => $json,
                'updated_at' => $this->clock->now(), // time from the injected clock
                'updated_by' => $by,
            ],
            ['name'],
            ['value_json', 'updated_at', 'updated_by'],
        );
    }

    /**
     * Reads every setting.
     *
     * @return array<string, mixed> Decoded values keyed by setting name, in name order.
     */
    public function all(): array
    {
        // Fetch every name with its stored JSON text, sorted by name.
        $rows = $this->gateway->fetchAll('SELECT `name`, `value_json` FROM `settings` ORDER BY `name`');
        $settings = []; // the result
        foreach ($rows as $row) {
            $name = (string) $row['name']; // the setting name
            $settings[$name] = json_decode((string) $row['value_json'], true, 512, self::DECODE_FLAGS); // decoded value
        }
        return $settings;
    }

    /**
     * @param string $name Setting name to check.
     * @throws InvalidArgumentException When the name does not match the pattern.
     */
    private function assertName(string $name): void
    {
        // preg_match returns 1 on a match. Docs: https://www.php.net/manual/en/function.preg-match.php
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException('A setting name must start with a lower-case letter and use only lower-case letters, digits, dots and underscores.');
        }
    }

    /**
     * Range checks for the two served-window settings. Other names are not range-checked.
     *
     * @param string $name  Setting name.
     * @param mixed  $value Value about to be stored.
     * @throws InvalidArgumentException When the value is not a whole number in its allowed range.
     */
    private function assertValue(string $name, mixed $value): void
    {
        // Look-back: a whole number from 0 to 7 days.
        if ($name === self::LOOKBACK_NAME) {
            if (!is_int($value) || $value < self::LOOKBACK_MIN || $value > self::LOOKBACK_MAX) {
                throw new InvalidArgumentException('served.lookback_default_days must be a whole number from 0 to 7.');
            }
        }
        // Look-ahead: a whole number from 1 to 14 days.
        if ($name === self::AHEAD_NAME) {
            if (!is_int($value) || $value < self::AHEAD_MIN || $value > self::AHEAD_MAX) {
                throw new InvalidArgumentException('served.ahead_days must be a whole number from 1 to 14.');
            }
        }
    }
}
