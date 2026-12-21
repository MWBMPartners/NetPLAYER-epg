<?php
/**
 * Reads and writes the `channels` table (docs/DATABASE-DESIGN.md section 2, step 9).
 *
 * Only the DatabaseGateway interface is used, with bound parameters. Every time comes from the injected Clock.
 * A channel is retired, never deleted. Every `key` value is checked by Validation (issue #96).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Epg;

use InvalidArgumentException;
use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;

/**
 * Channel lookups and changes.
 */
final class ChannelRepository
{
    /** The kinds a channel may have. */
    private const KINDS = ['tv', 'radio'];

    /** The status of a live channel. */
    private const STATUS_ACTIVE = 'active';

    /** The status of a retired channel. */
    private const STATUS_RETIRED = 'retired';

    /** Columns read for every channel. */
    private const COLUMNS = '`id`, `code`, `name`, `short_name`, `kind`, `status`, `retired_at`, `country`, `language`, `time_zone`, `broadcaster_id`, `network_id`, `tagline`, `description`, `branding_json`, `capabilities_json`, `broadcast_ids_json`, `origin_source_id`, `created_at`, `updated_at`';

    /**
     * The optional columns that create() and update() accept: name => [type, maximum length or null].
     * Types: str, key, text, ref (a number), json (an array that is encoded here).
     */
    private const OPTIONAL = [
        'name' => ['str', 200],
        'short_name' => ['str', 60],
        'country' => ['key', 2],
        'language' => ['key', 35],
        'time_zone' => ['key', 64],
        'broadcaster_id' => ['ref', null],
        'network_id' => ['ref', null],
        'tagline' => ['str', 300],
        'description' => ['text', null],
        'branding_json' => ['json', null],
        'capabilities_json' => ['json', null],
        'broadcast_ids_json' => ['json', null],
    ];

    /**
     * @param DatabaseGateway $gateway The database to use.
     * @param Clock           $clock   Source of `created_at`, `updated_at` and `retired_at` times.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Creates an active channel.
     *
     * @param string               $code           Stable public id, matching ^[a-z0-9][a-z0-9.-]*$.
     * @param string               $name           Display name.
     * @param string               $kind           `tv` or `radio`.
     * @param string               $timeZone       IANA time zone name (display only).
     * @param int                  $originSourceId The source that first supplied the channel.
     * @param array<string, mixed> $optional       Any of: short_name, country, language, broadcaster_id, network_id, tagline, description, branding_json, capabilities_json, broadcast_ids_json (JSON ones as arrays).
     * @return int The new channel id.
     * @throws InvalidArgumentException When a value is not allowed.
     */
    public function create(string $code, string $name, string $kind, string $timeZone, int $originSourceId, array $optional = []): int
    {
        Validation::assertChannelCode($code); // code rule
        $this->assertKind($kind); // tv or radio
        $row = [
            'code' => $code,
            'kind' => $kind,
            'status' => self::STATUS_ACTIVE,
            'origin_source_id' => $originSourceId,
        ];
        // Required text columns go through the same checks as optional ones.
        $values = $optional; // the optional values plus the two required ones
        $values['name'] = $name;
        $values['time_zone'] = $timeZone;
        $row = array_merge($row, $this->checkedColumns($values));
        $now = $this->clock->now(); // one time for both stamps
        $row['created_at'] = $now;
        $row['updated_at'] = $now;
        // Insert and return the new id.
        return $this->gateway->insert('channels', $row);
    }

    /**
     * @param string $code Channel code.
     * @return array<string, int|float|string|null>|null The channel row, or null.
     */
    public function findByCode(string $code): ?array
    {
        Validation::assertChannelCode($code); // refuse a bad code before any query
        // Select one row by code (bound value).
        return $this->gateway->fetchOne('SELECT ' . self::COLUMNS . ' FROM `channels` WHERE `code` = ?', [$code]);
    }

    /**
     * @param int $id Channel id.
     * @return array<string, int|float|string|null>|null The channel row, or null.
     */
    public function findById(int $id): ?array
    {
        return $this->gateway->fetchOne('SELECT ' . self::COLUMNS . ' FROM `channels` WHERE `id` = ?', [$id]);
    }

    /**
     * Changes some columns of a channel. The code, the kind and the status cannot be changed here (a retired
     * channel stays retired: use retire()).
     *
     * @param int                  $id      Channel id.
     * @param array<string, mixed> $changes Any of the optional columns of create(), plus name and time_zone.
     * @return int Rows matched (0 when there is no such channel).
     * @throws InvalidArgumentException When nothing is given, or a column or value is not allowed.
     */
    public function update(int $id, array $changes): int
    {
        if ($changes === []) {
            throw new InvalidArgumentException('Give at least one column to change.');
        }
        $set = $this->checkedColumns($changes); // validated columns, JSON encoded
        $set['updated_at'] = $this->clock->now(); // from the injected clock
        return $this->gateway->update('channels', $set, ['id' => $id]);
    }

    /**
     * Retires a channel: status `retired` and the retired time. The row and its guide data stay for ever (D-023).
     *
     * @param int $id Channel id.
     * @return int Rows matched (0 when there is no such channel).
     */
    public function retire(int $id): int
    {
        $now = $this->clock->now(); // one time for both columns
        return $this->gateway->update(
            'channels',
            ['status' => self::STATUS_RETIRED, 'retired_at' => $now, 'updated_at' => $now],
            ['id' => $id],
        );
    }

    /**
     * Lists the active channels of one kind, by name then id.
     *
     * @param string $kind `tv` or `radio`.
     * @return list<array<string, int|float|string|null>> Channel rows.
     * @throws InvalidArgumentException When the kind is not allowed.
     */
    public function listActiveByKind(string $kind): array
    {
        $this->assertKind($kind);
        return $this->gateway->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM `channels` WHERE `status` = ? AND `kind` = ? ORDER BY `name`, `id`',
            [self::STATUS_ACTIVE, $kind],
        );
    }

    /**
     * @param string $kind A channel kind.
     * @throws InvalidArgumentException When it is not `tv` or `radio`.
     */
    private function assertKind(string $kind): void
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('A channel kind must be tv or radio.');
        }
    }

    /**
     * Validates the given optional columns and turns them into database values.
     *
     * @param array<string, mixed> $values Column => value.
     * @return array<string, int|string|null> Column => value ready to store.
     * @throws InvalidArgumentException When a column is unknown or a value is not allowed.
     */
    private function checkedColumns(array $values): array
    {
        $out = []; // the result
        foreach ($values as $column => $value) {
            if (!array_key_exists($column, self::OPTIONAL)) {
                throw new InvalidArgumentException('That channel column cannot be set here.');
            }
            [$type, $max] = self::OPTIONAL[$column]; // how to check this column
            if ($value === null) {
                // Null is allowed only for the columns that are nullable in the schema.
                if ($column === 'name' || $column === 'time_zone') {
                    throw new InvalidArgumentException('The ' . $column . ' column must not be empty.');
                }
                $out[$column] = null;
                continue;
            }
            $out[$column] = $this->checkedValue($column, $type, $max, $value);
        }
        return $out;
    }

    /**
     * @param string   $column Column name (for messages).
     * @param string   $type   str, key, text, ref or json.
     * @param int|null $max    Longest length, or null.
     * @param mixed    $value  The value given.
     * @return int|string The value ready to store.
     * @throws InvalidArgumentException When the value does not fit.
     */
    private function checkedValue(string $column, string $type, ?int $max, mixed $value): int|string
    {
        if ($type === 'ref') {
            if (!is_int($value) || $value < 1) {
                throw new InvalidArgumentException('The ' . $column . ' column must be a row number.');
            }
            return $value;
        }
        if ($type === 'json') {
            if (!is_array($value)) {
                throw new InvalidArgumentException('The ' . $column . ' column must be a list or an object.');
            }
            return json_encode($value, JSON_THROW_ON_ERROR); // text for the JSON column
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException('The ' . $column . ' column must be text.');
        }
        if ($type === 'key' && $max !== null) {
            Validation::assertKey($value, 'The ' . $column . ' column', $max); // issue #96
        } elseif ($type === 'str' && $max !== null) {
            if ($value === '') {
                throw new InvalidArgumentException('The ' . $column . ' column must not be empty.');
            }
            Validation::assertText($value, 'The ' . $column . ' column', $max);
        }
        return $value;
    }
}
