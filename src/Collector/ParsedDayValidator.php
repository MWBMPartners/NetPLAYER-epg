<?php
/**
 * Checks a parsed day before it reaches the guide (docs/COLLECTOR-DESIGN.md section 5, threat model T6).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Epg\FieldCatalog;
use InvalidArgumentException;

/**
 * Pure checks, no I/O. `validate()` returns a cleaned copy (airings sorted by start, control characters removed)
 * or throws `ParsedDayInvalid`. `assertRemovalAllowed()` is the removal guard.
 */
final class ParsedDayValidator
{
    /** The longest a programme may last, in seconds (24 hours). */
    public const MAX_DURATION = 86400;

    /** How far outside the coverage a start may fall, in seconds (6 hours). */
    public const START_SLACK = 21600;

    /** The most airings one day may hold; more means a runaway or hostile reply. */
    public const MAX_AIRINGS = 5000;

    /** The longest `source_item_ref` the schema holds. */
    private const REF_MAX = 255;

    /** Control characters (C0 and DEL). */
    private const CONTROL = '/[\x00-\x1F\x7F]/';

    /** Control characters except tab, line feed and carriage return, which long text may keep. */
    private const CONTROL_KEEP_WHITESPACE = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    /**
     * @param FieldCatalog $catalog The known fields, types and limits.
     */
    public function __construct(private readonly FieldCatalog $catalog)
    {
    }

    /**
     * @param ParsedDay $day The day an adapter produced.
     * @return ParsedDay A cleaned copy, airings sorted by start time.
     * @throws ParsedDayInvalid When any rule is broken.
     */
    public function validate(ParsedDay $day): ParsedDay
    {
        // Coverage must be a real span.
        if ($day->coverageFrom < 0 || $day->coverageTo <= $day->coverageFrom) {
            throw new ParsedDayInvalid('The coverage span is not valid.');
        }
        if (count($day->airings) > self::MAX_AIRINGS) {
            throw new ParsedDayInvalid('The day holds too many airings.');
        }
        $clean = []; // airings after per-airing checks
        foreach ($day->airings as $index => $airing) {
            $clean[] = $this->cleanAiring($day, $airing, $index);
        }
        // The overlap check needs time order (usort is stable from PHP 8.0).
        usort($clean, static fn (NormalisedAiring $a, NormalisedAiring $b): int => $a->startAt <=> $b->startAt);
        $previous = null; // the airing just before, in time order
        foreach ($clean as $index => $airing) {
            // The next one may start exactly when the last ends, never earlier.
            if ($previous !== null && $airing->startAt < $previous->endAt) {
                throw new ParsedDayInvalid('Airings overlap (airing ' . $index . ' in time order).');
            }
            $previous = $airing;
        }
        return new ParsedDay($day->coverageFrom, $day->coverageTo, $clean);
    }

    /**
     * The removal guard. Holds the day when the source had N > 0 airings in the span and the new list has fewer
     * than N x (1 - percent / 100). Whole-number arithmetic, so there is no rounding doubt.
     *
     * @param int $existing         Airings this source already has in the span.
     * @param int $incoming         Airings the new list holds.
     * @param int $maxRemovalPercent `collector.max_removal_percent` (0 to 100).
     * @throws RemovalHeld              When too many would disappear.
     * @throws InvalidArgumentException When a number is out of range.
     */
    public function assertRemovalAllowed(int $existing, int $incoming, int $maxRemovalPercent): void
    {
        if ($existing < 0 || $incoming < 0 || $maxRemovalPercent < 0 || $maxRemovalPercent > 100) {
            throw new InvalidArgumentException('Counts must be zero or more and the percent 0 to 100.');
        }
        // Nothing there before means nothing can be removed.
        if ($existing === 0) {
            return;
        }
        // incoming < existing * (100 - percent) / 100, kept in whole numbers.
        if ($incoming * 100 < $existing * (100 - $maxRemovalPercent)) {
            throw new RemovalHeld('The new list drops too many airings (held for review).');
        }
    }

    /**
     * @param ParsedDay       $day     The day (for coverage).
     * @param NormalisedAiring $airing One airing.
     * @param int             $index   Its position in the adapter's list, for messages.
     * @return NormalisedAiring The airing with control characters removed.
     * @throws ParsedDayInvalid When a rule is broken.
     */
    private function cleanAiring(ParsedDay $day, NormalisedAiring $airing, int $index): NormalisedAiring
    {
        $where = 'airing ' . $index; // used in messages
        // End after start, and no longer than a day.
        if ($airing->endAt <= $airing->startAt) {
            throw new ParsedDayInvalid($where . ' ends before or when it starts.');
        }
        if ($airing->endAt - $airing->startAt > self::MAX_DURATION) {
            throw new ParsedDayInvalid($where . ' lasts more than 24 hours.');
        }
        // Start within coverage plus or minus six hours. The end of coverage is excluded, so it counts as outside
        // only beyond the slack.
        if ($airing->startAt < $day->coverageFrom - self::START_SLACK || $airing->startAt >= $day->coverageTo + self::START_SLACK) {
            throw new ParsedDayInvalid($where . ' starts outside the coverage.');
        }
        if ($airing->startAt < 0) {
            throw new ParsedDayInvalid($where . ' has a negative start.');
        }
        $ref = $airing->sourceItemRef; // may be null
        if ($ref !== null) {
            // The column is ASCII only, so the id must be printable ASCII with no spaces.
            if (preg_match('/^[\x21-\x7E]{1,' . self::REF_MAX . '}$/D', $ref) !== 1) {
                throw new ParsedDayInvalid($where . ' has a source id that is not 1 to 255 printable ASCII characters.');
            }
        }
        $fields = []; // cleaned values
        foreach ($airing->fields as $name => $value) {
            $name = (string) $name; // PHP turns numeric keys into ints
            if (!$this->catalog->has($name)) {
                throw new ParsedDayInvalid($where . ' has an unknown field.');
            }
            // The times are carried by the airing itself, so a duplicate would be ambiguous.
            if ($name === 'start' || $name === 'end') {
                throw new ParsedDayInvalid($where . ' repeats its times as a field.');
            }
            // Bad UTF-8 is checked before cleaning, so a bad byte is never silently dropped.
            if (!mb_check_encoding($value, 'UTF-8')) {
                throw new ParsedDayInvalid($where . ' field ' . $name . ' is not valid UTF-8.');
            }
            $text = $this->stripControl($name, $value); // controls removed
            $max = $this->catalog->maxLengthOf($name); // null when unlimited
            if ($max !== null && mb_strlen($text, 'UTF-8') > $max) {
                throw new ParsedDayInvalid($where . ' field ' . $name . ' is too long.');
            }
            try {
                $this->catalog->assertValue($name, $text);
            } catch (InvalidArgumentException) {
                // The catalogue's message may quote nothing sensitive, but it is not needed: name the field only.
                throw new ParsedDayInvalid($where . ' field ' . $name . ' does not fit its type.');
            }
            $fields[$name] = $text;
        }
        return new NormalisedAiring($airing->startAt, $airing->endAt, $ref, $fields);
    }

    /**
     * @param string $field The field name.
     * @param string $value The raw value.
     * @return string The value without control characters (long text keeps tab, line feed and carriage return).
     */
    private function stripControl(string $field, string $value): string
    {
        $pattern = self::CONTROL; // strip everything by default
        if ($this->catalog->typeOf($field) === FieldCatalog::TYPE_TEXT) {
            $pattern = self::CONTROL_KEEP_WHITESPACE; // descriptions keep their line breaks
        }
        $clean = preg_replace($pattern, '', $value); // null only on a regex failure, which UTF-8 input cannot cause
        if ($clean === null) {
            throw new ParsedDayInvalid('A field could not be cleaned.');
        }
        return $clean;
    }
}
