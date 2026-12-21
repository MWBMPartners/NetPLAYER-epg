<?php
/**
 * The airing field catalogue (docs/DATABASE-DESIGN.md section 2, "Field catalogue"; step 9, issues #26 and #27).
 *
 * Code, not a table: every programme field with its group, type and maximum length. The groups are the units that
 * share one source order (D-005). `airing_values.field` must hold one of these names. Pure PHP, no database.
 *
 * Types: `unix` (whole seconds, UTC), `int`, `bool` (stored as 0 or 1), `str` (free text with a limit), `key`
 * (code-like text with a limit, see Validation), `text` (no limit) and `json` (a JSON list or object).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Epg;

use InvalidArgumentException;

/**
 * Lookup of airing fields and their groups.
 */
final class FieldCatalog
{
    /** The group name that means "every group" in `channel_priorities.field_group`. */
    public const ALL_GROUPS = '*';

    /** Field type: Unix seconds. */
    public const TYPE_UNIX = 'unix';

    /** Field type: whole number. */
    public const TYPE_INT = 'int';

    /** Field type: yes or no, stored as 0 or 1. */
    public const TYPE_BOOL = 'bool';

    /** Field type: free text with a length limit. */
    public const TYPE_STR = 'str';

    /** Field type: code-like text with a length limit. */
    public const TYPE_KEY = 'key';

    /** Field type: long text with no limit. */
    public const TYPE_TEXT = 'text';

    /** Field type: JSON text (a list or an object). */
    public const TYPE_JSON = 'json';

    /** The field groups, in the order the design lists them. */
    private const GROUPS = [
        'times', 'titles', 'descriptions', 'episode', 'credits', 'categories',
        'images', 'flags', 'ratings', 'links', 'language',
    ];

    /**
     * Every field: name => [group, type, maximum length or null when the type has no limit].
     * Fields that the design leaves open (the exact names in `descriptions`, `ratings` and `language`) are named
     * here once, and a new field is added by adding a line.
     */
    private const FIELDS = [
        // times
        'start' => ['times', self::TYPE_UNIX, null],
        'end' => ['times', self::TYPE_UNIX, null],
        // titles
        'title' => ['titles', self::TYPE_STR, 500],
        'subtitle' => ['titles', self::TYPE_STR, 500],
        'series_title' => ['titles', self::TYPE_STR, 500],
        // descriptions
        'description_short' => ['descriptions', self::TYPE_STR, 500],
        'description' => ['descriptions', self::TYPE_TEXT, null],
        // episode (numbers, totals, reference, first broadcast)
        'season_number' => ['episode', self::TYPE_INT, null],
        'season_total' => ['episode', self::TYPE_INT, null],
        'episode_number' => ['episode', self::TYPE_INT, null],
        'episode_total' => ['episode', self::TYPE_INT, null],
        'episode_ref' => ['episode', self::TYPE_KEY, 100],
        'first_broadcast_at' => ['episode', self::TYPE_UNIX, null],
        // credits (a JSON list of person, role and character)
        'credits' => ['credits', self::TYPE_JSON, null],
        // categories (genres, plus keywords)
        'categories' => ['categories', self::TYPE_JSON, null],
        'keywords' => ['categories', self::TYPE_JSON, null],
        // images (a JSON list of picture web addresses and sizes)
        'images' => ['images', self::TYPE_JSON, null],
        // flags
        'is_live' => ['flags', self::TYPE_BOOL, null],
        'is_repeat' => ['flags', self::TYPE_BOOL, null],
        'is_premiere' => ['flags', self::TYPE_BOOL, null],
        'is_last_showing' => ['flags', self::TYPE_BOOL, null],
        'has_subtitles' => ['flags', self::TYPE_BOOL, null],
        'has_audio_description' => ['flags', self::TYPE_BOOL, null],
        'is_hd' => ['flags', self::TYPE_BOOL, null],
        'is_uhd' => ['flags', self::TYPE_BOOL, null],
        'is_hdr' => ['flags', self::TYPE_BOOL, null],
        'is_3d' => ['flags', self::TYPE_BOOL, null],
        'audio_format' => ['flags', self::TYPE_KEY, 20],
        // ratings
        'age_rating' => ['ratings', self::TYPE_STR, 50],
        'star_rating' => ['ratings', self::TYPE_STR, 20],
        // links
        'web_url' => ['links', self::TYPE_STR, 2000],
        'ondemand_links' => ['links', self::TYPE_JSON, null],
        // language
        'language' => ['language', self::TYPE_KEY, 35],
        'original_language' => ['language', self::TYPE_KEY, 35],
    ];

    /**
     * @return list<string> Every group name, in design order.
     */
    public function groups(): array
    {
        return self::GROUPS;
    }

    /**
     * @param string $group A group name.
     * @return bool True when it is a real group (the all-groups mark `*` is not a group).
     */
    public function isGroup(string $group): bool
    {
        return in_array($group, self::GROUPS, true);
    }

    /**
     * @param string $group A group name or the all-groups mark `*`.
     * @return bool True when `channel_priorities.field_group` may hold it.
     */
    public function isPriorityGroup(string $group): bool
    {
        return $group === self::ALL_GROUPS || $this->isGroup($group);
    }

    /**
     * @param string $field A field name.
     * @return bool True when the catalogue has it.
     */
    public function has(string $field): bool
    {
        return array_key_exists($field, self::FIELDS);
    }

    /**
     * @return list<string> Every field name, in catalogue order.
     */
    public function fieldNames(): array
    {
        return array_keys(self::FIELDS);
    }

    /**
     * @param string $field A field name.
     * @return string Its group.
     * @throws InvalidArgumentException When the field is not in the catalogue.
     */
    public function groupOf(string $field): string
    {
        return self::FIELDS[$this->known($field)][0];
    }

    /**
     * @param string $field A field name.
     * @return string Its type, one of the TYPE_ constants.
     * @throws InvalidArgumentException When the field is not in the catalogue.
     */
    public function typeOf(string $field): string
    {
        return self::FIELDS[$this->known($field)][1];
    }

    /**
     * @param string $field A field name.
     * @return int|null Its maximum length in characters, or null when its type has no limit.
     * @throws InvalidArgumentException When the field is not in the catalogue.
     */
    public function maxLengthOf(string $field): ?int
    {
        return self::FIELDS[$this->known($field)][2];
    }

    /**
     * @param string $group A group name.
     * @return list<string> The fields in that group, in catalogue order.
     * @throws InvalidArgumentException When the group does not exist.
     */
    public function fieldsInGroup(string $group): array
    {
        if (!$this->isGroup($group)) {
            throw new InvalidArgumentException('Unknown field group.');
        }
        $names = []; // the fields found
        foreach (self::FIELDS as $name => $definition) {
            // Keep each field whose group matches.
            if ($definition[0] === $group) {
                $names[] = $name;
            }
        }
        return $names;
    }

    /**
     * Checks that a stored value text fits the field's type and length.
     *
     * @param string $field The field name.
     * @param string $value The value as stored in `airing_values.value_text`.
     * @throws InvalidArgumentException When the field is unknown or the value does not fit.
     */
    public function assertValue(string $field, string $value): void
    {
        $type = $this->typeOf($field); // also proves the field exists
        $label = 'The value of ' . $field; // used in messages
        $max = $this->maxLengthOf($field); // null when unlimited
        if ($type === self::TYPE_UNIX || $type === self::TYPE_INT) {
            // A whole number, optionally negative for plain ints, written in digits only.
            if (preg_match('/^-?[0-9]{1,18}$/D', $value) !== 1) {
                throw new InvalidArgumentException($label . ' must be a whole number.');
            }
            if ($type === self::TYPE_UNIX && $value[0] === '-') {
                throw new InvalidArgumentException($label . ' must be zero or more Unix seconds.');
            }
            return;
        }
        if ($type === self::TYPE_BOOL) {
            // Stored as the text 0 or 1.
            if ($value !== '0' && $value !== '1') {
                throw new InvalidArgumentException($label . ' must be 0 or 1.');
            }
            return;
        }
        if ($type === self::TYPE_JSON) {
            Validation::assertJson($value, $label); // must parse
            return;
        }
        if ($type === self::TYPE_KEY && $max !== null) {
            Validation::assertKey($value, $label, $max); // key rules (issue #96)
            return;
        }
        if ($type === self::TYPE_STR && $max !== null) {
            Validation::assertText($value, $label, $max); // length only
        }
        // `text` has no limit.
    }

    /**
     * @param string $field A field name.
     * @return string The same name, once it is known to exist.
     * @throws InvalidArgumentException When the field is not in the catalogue.
     */
    private function known(string $field): string
    {
        if (!array_key_exists($field, self::FIELDS)) {
            throw new InvalidArgumentException('Unknown airing field.');
        }
        return $field;
    }
}
