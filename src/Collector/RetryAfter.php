<?php
/**
 * Reads a Retry-After header: a number of seconds or an HTTP date (collector design section 1, RFC 9110 section 10.2.3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Pure helper: turns the header text into whole seconds to wait. Docs: https://www.rfc-editor.org/rfc/rfc9110#section-10.2.3
 */
final class RetryAfter
{
    /**
     * The longest wait ever believed (one year, in seconds). A larger value is lowered to this, so a hostile
     * or broken header can never overflow a sum.
     */
    public const MAX_SECONDS = 31536000;

    /**
     * The three HTTP date forms (RFC 9110 section 5.6.7): the current form, the old RFC 850 form and asctime.
     */
    private const DATE_FORMATS = [
        'D, d M Y H:i:s \G\M\T',
        'l, d-M-y H:i:s \G\M\T',
        'D M j H:i:s Y',
    ];

    /**
     * @param string $value The header value.
     * @param int $nowSec The current time in Unix seconds (used for the date form).
     * @return int|null Whole seconds to wait (zero when the date is already past), or null when the header is not understood.
     */
    public static function parse(string $value, int $nowSec): ?int
    {
        // Surrounding spaces mean nothing.
        $text = trim($value);
        // An empty header says nothing.
        if ($text === '') {
            return null;
        }
        // A plain number of seconds: digits only (no sign, no decimals).
        if (ctype_digit($text)) {
            // Very long digit strings are simply "very long".
            if (strlen($text) > 9) {
                return self::MAX_SECONDS;
            }
            // Convert and lower to the ceiling.
            return min((int) $text, self::MAX_SECONDS);
        }
        // The asctime form pads the day with two spaces; collapse runs of spaces so one format fits.
        $collapsed = preg_replace('/ {2,}/', ' ', $text);
        // A failed replace means the text is not understood.
        if ($collapsed === null) {
            return null;
        }
        // Try each date form in turn.
        foreach (self::DATE_FORMATS as $format) {
            // Parse as UTC. Docs: https://www.php.net/manual/en/datetimeimmutable.createfromformat.php
            $date = DateTimeImmutable::createFromFormat($format, $collapsed, new DateTimeZone('UTC'));
            // Not this form.
            if ($date === false) {
                continue;
            }
            // Leftover text or an impossible date counts as a failed parse.
            $problems = DateTimeImmutable::getLastErrors();
            if ($problems !== false && ($problems['warning_count'] > 0 || $problems['error_count'] > 0)) {
                continue;
            }
            // Seconds from now; a date in the past means "no wait".
            $seconds = $date->getTimestamp() - $nowSec;
            if ($seconds < 0) {
                return 0;
            }
            // Lower to the ceiling.
            return min($seconds, self::MAX_SECONDS);
        }
        // Not a number and not a date: ignore the header.
        return null;
    }
}
