<?php
/**
 * Reads the old database's date text (docs/DATABASE-DESIGN.md section 4, step 11; section 5, reading 3).
 *
 * `timestamp` columns are UTC (the dump sets TIME_ZONE='+00:00'); `datetime` columns carry no zone and are read as
 * Europe/London. Docs: https://www.php.net/manual/en/datetimeimmutable.createfromformat.php
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Legacy;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Pure functions.
 */
final class LegacyTimes
{
    /**
     * @param string|null $value `YYYY-MM-DD HH:MM:SS` from a timestamp column.
     * @return int|null Unix seconds, or null for missing, zero or impossible dates.
     */
    public static function utc(?string $value): ?int
    {
        return self::parse($value, 'UTC');
    }

    /**
     * @param string|null $value `YYYY-MM-DD HH:MM:SS` from a datetime column (UK local time).
     * @return int|null Unix seconds, or null for missing, zero or impossible dates.
     */
    public static function london(?string $value): ?int
    {
        return self::parse($value, 'Europe/London');
    }

    /**
     * @param string|null $value The date text.
     * @param string      $zone  The time zone name the text is in.
     * @return int|null Unix seconds, or null when it cannot be read.
     */
    private static function parse(?string $value, string $zone): ?int
    {
        if ($value === null) {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', trim($value), $part) !== 1) {
            return null;
        }
        // Zero dates ('0000-00-00 00:00:00') and impossible ones (31 February) mean "no date".
        if (!checkdate((int) $part[2], (int) $part[3], (int) $part[1]) || (int) $part[1] < 1970) {
            return null;
        }
        if ((int) $part[4] > 23 || (int) $part[5] > 59 || (int) $part[6] > 59) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', trim($value), new DateTimeZone($zone));
        if ($date === false) {
            return null;
        }
        return $date->getTimestamp();
    }
}
