<?php
/**
 * Small text helpers for cleaning old values before they are stored (docs/DATABASE-DESIGN.md section 4, step 11).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Legacy;

/**
 * Pure functions; no database, no files.
 */
final class LegacyText
{
    /**
     * Cleans free text that may span lines: refuses invalid UTF-8, removes control characters other than tab and
     * line ends, trims the ends.
     *
     * @param string|null $value The raw value.
     * @return string|null The cleaned text, or null when nothing usable is left.
     */
    public static function block(?string $value): ?string
    {
        if ($value === null || preg_match('//u', $value) !== 1) {
            return null; // missing, or not valid UTF-8
        }
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        if (!is_string($clean)) {
            return null;
        }
        $clean = trim($clean);
        if ($clean === '') {
            return null;
        }
        return $clean;
    }

    /**
     * Cleans a one-line value: every run of control characters (tab and line ends too) becomes one space.
     *
     * @param string|null $value The raw value.
     * @return string|null The cleaned text, or null when nothing usable is left.
     */
    public static function line(?string $value): ?string
    {
        if ($value === null || preg_match('//u', $value) !== 1) {
            return null;
        }
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);
        if (!is_string($clean)) {
            return null;
        }
        $clean = trim($clean);
        if ($clean === '') {
            return null;
        }
        return $clean;
    }

    /**
     * Cuts a text to at most $max characters (not bytes).
     *
     * @param string $value A valid UTF-8 text.
     * @param int    $max   Most characters to keep.
     * @return string The text, cut and right-trimmed when it was longer.
     */
    public static function fit(string $value, int $max): string
    {
        if (preg_match('/^.{0,' . $max . '}/su', $value, $found) !== 1) {
            return $value;
        }
        if ($found[0] === $value) {
            return $value;
        }
        return rtrim($found[0]);
    }

    /**
     * Splits a line-separated list into clean, non-empty, unique lines, in order.
     *
     * @param string|null $value The raw list.
     * @return list<string> The lines.
     */
    public static function lines(?string $value): array
    {
        if ($value === null) {
            return [];
        }
        $parts = preg_split('/\R/u', $value);
        if ($parts === false) {
            return [];
        }
        $out = []; // lines kept, keyed by text so repeats drop out
        foreach ($parts as $part) {
            $line = self::line($part);
            if ($line !== null) {
                $out[$line] = true;
            }
        }
        return array_map('strval', array_keys($out));
    }

    /**
     * Turns an old id into a code made of lower-case ASCII letters, digits, dots and hyphens that starts with a
     * letter or digit (the shape channel and organisation codes need).
     *
     * @param string $value The old id.
     * @param int    $max   Longest result.
     * @return string The code, or an empty string when nothing usable is left.
     */
    public static function slug(string $value, int $max): string
    {
        $lower = strtolower($value); // ASCII only
        $dashed = preg_replace('/[^a-z0-9.]+/', '-', $lower);
        if (!is_string($dashed)) {
            return '';
        }
        $trimmed = trim($dashed, '-.');
        if (strlen($trimmed) > $max) {
            $trimmed = rtrim(substr($trimmed, 0, $max), '-.');
        }
        return $trimmed;
    }
}
