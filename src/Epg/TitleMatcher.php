<?php
/**
 * Turns programme titles into matching keys and scores how alike two keys are (docs/DATABASE-DESIGN.md section 4,
 * step 10; D-005). Pure PHP, no database.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Epg;

/**
 * Title keys and title similarity for the merge engine.
 */
final class TitleMatcher
{
    /** The key used when a programme has no usable title, so every untitled programme is alike. */
    public const UNTITLED = 'untitled';

    /** The longest key, matching `airings.title_key`. */
    public const KEY_MAX = 200;

    /**
     * Makes the matching key of a title: ASCII letters lower-cased (so the result is the same on every PHP install,
     * whether or not mbstring exists), every run of anything that is not a letter or digit collapsed to one space,
     * edges trimmed, cut to 200 characters. Docs: https://www.php.net/manual/en/function.preg-replace.php
     *
     * @param string $title The title as a source gave it.
     * @return string The key (never empty: `untitled` when nothing is left).
     */
    public static function key(string $title): string
    {
        $lower = strtolower($title); // ASCII only; other letters keep their case
        // Letters and digits of any script stay; everything else becomes one space. `u` also refuses bad UTF-8.
        $clean = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $lower);
        if (!is_string($clean)) {
            return self::UNTITLED; // invalid UTF-8: treat as no usable title
        }
        $trimmed = trim($clean); // no edge spaces
        // Cut to the column limit by characters, not bytes.
        if (preg_match('/^.{0,' . self::KEY_MAX . '}/su', $trimmed, $found) === 1) {
            $trimmed = rtrim($found[0]); // a cut can leave a trailing space
        }
        if ($trimmed === '') {
            return self::UNTITLED;
        }
        return $trimmed;
    }

    /**
     * Scores how alike two keys are, 0 (nothing in common) to 100 (identical), using PHP's similar_text.
     * Docs: https://www.php.net/manual/en/function.similar-text.php
     *
     * @param string $a A key from `key()`.
     * @param string $b Another key.
     * @return int Whole-number score, 0 to 100.
     */
    public static function similarity(string $a, string $b): int
    {
        if ($a === $b) {
            return 100; // identical, including two untitled programmes
        }
        $percent = 0.0; // filled in by similar_text
        similar_text($a, $b, $percent);
        return (int) round($percent);
    }
}
