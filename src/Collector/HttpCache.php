<?php
/**
 * The conditional-request cache: ETag, Last-Modified and freshness per address (collector design section 1, FETCH-ETIQUETTE section 6).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Database\DatabaseGateway;

/**
 * Remembers, per provider and per address, what is needed to ask "has it changed?" instead of downloading again.
 * The record is keyed by a hash of the FULL address (secret values included), so two addresses that differ only in a
 * secret value (for example two stations' keys) never share a record. Only the redacted address is stored, for display;
 * a secret never reaches the database, and the hash cannot be turned back into the address. A record is only trusted when a snapshot of that reply is recorded, so a reply that was fetched
 * but never saved cannot cause a later "not modified" with nothing to reuse. Docs: https://www.rfc-editor.org/rfc/rfc9111
 */
final class HttpCache
{
    /**
     * The widest address stored (the column limit).
     */
    private const MAX_URL = 2000;

    /**
     * @param DatabaseGateway $gateway The database.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway // database
    ) {
    }

    /**
     * @param int $sourceId The provider's `sources.id`.
     * @param string $url The full address as requested (secrets included; it is hashed, never stored).
     * @return CacheEntry|null The record, or null when none.
     */
    public function find(int $sourceId, string $url): ?CacheEntry
    {
        // Look up by provider and address hash.
        $row = $this->gateway->fetchOne(
            'SELECT `request_url`, `etag`, `last_modified`, `max_age_until`, `last_snapshot_id`, `last_sha256`, `last_fetched_at` FROM `http_cache` WHERE `source_id` = ? AND `url_hash` = ?',
            [$sourceId, self::hash($url)]
        );
        // None.
        if ($row === null) {
            return null;
        }
        // Convert to typed values.
        return new CacheEntry(
            (string) $row['request_url'],
            $this->text($row['etag']),
            $this->text($row['last_modified']),
            $this->number($row['max_age_until']),
            $this->number($row['last_snapshot_id']),
            $this->text($row['last_sha256']),
            (int) $row['last_fetched_at']
        );
    }

    /**
     * Stores the validators and hash of a 200 reply.
     *
     * @param int $sourceId The provider's `sources.id`.
     * @param string $url The full address as requested (secrets included; it is hashed, never stored).
     * @param string $redactedUrl The same address with secrets hidden: the only form that is stored.
     * @param string|null $etag The ETag header, or null.
     * @param string|null $lastModified The Last-Modified header, or null.
     * @param int|null $maxAgeUntil Unix seconds until which the copy is fresh, or null.
     * @param string $sha256 Hash of the body.
     * @param int|null $snapshotId The existing snapshot when the body is unchanged, or null for a new body (the caller
     *        records its snapshot later with recordSnapshot()).
     * @param int $nowSec Current Unix seconds.
     */
    public function store(int $sourceId, string $url, string $redactedUrl, ?string $etag, ?string $lastModified, ?int $maxAgeUntil, string $sha256, ?int $snapshotId, int $nowSec): void
    {
        // An address too long for the column is simply not cached.
        if (strlen($redactedUrl) > self::MAX_URL) {
            return;
        }
        // Insert or update the whole record.
        $this->gateway->upsert(
            'http_cache',
            [
                'source_id' => $sourceId,
                'url_hash' => self::hash($url),
                'request_url' => $redactedUrl,
                'etag' => $this->validator($etag, 500),
                'last_modified' => $this->validator($lastModified, 100),
                'max_age_until' => $maxAgeUntil,
                'last_snapshot_id' => $snapshotId,
                'last_sha256' => $sha256,
                'last_fetched_at' => $nowSec,
            ],
            ['source_id', 'url_hash'],
            ['request_url', 'etag', 'last_modified', 'max_age_until', 'last_snapshot_id', 'last_sha256', 'last_fetched_at']
        );
    }

    /**
     * After a 304: the stored copy is still current. Moves the check time and freshness on, and takes a new ETag when sent.
     *
     * @param int $sourceId The provider's `sources.id`.
     * @param string $url The full address as requested (secrets included; it is hashed, never stored).
     * @param string|null $etag A new ETag from the 304, or null to keep the old one.
     * @param string|null $lastModified A new Last-Modified from the 304, or null to keep the old one.
     * @param int|null $maxAgeUntil New freshness end, or null for none.
     * @param int $nowSec Current Unix seconds.
     */
    public function refresh(int $sourceId, string $url, ?string $etag, ?string $lastModified, ?int $maxAgeUntil, int $nowSec): void
    {
        // What changes always: the check time and the freshness.
        $set = ['max_age_until' => $maxAgeUntil, 'last_fetched_at' => $nowSec];
        // A new validator replaces the old one.
        $cleanEtag = $this->validator($etag, 500);
        if ($cleanEtag !== null) {
            $set['etag'] = $cleanEtag;
        }
        $cleanModified = $this->validator($lastModified, 100);
        if ($cleanModified !== null) {
            $set['last_modified'] = $cleanModified;
        }
        // Write.
        $this->gateway->update('http_cache', $set, ['source_id' => $sourceId, 'url_hash' => self::hash($url)]);
    }

    /**
     * Records which stored snapshot holds the latest reply. Called by whoever saves the snapshot.
     *
     * @param int $sourceId The provider's `sources.id`.
     * @param string $url The full address as requested (secrets included; it is hashed, never stored).
     * @param int $snapshotId The snapshot id.
     */
    public function recordSnapshot(int $sourceId, string $url, int $snapshotId): void
    {
        // Point the record at the snapshot.
        $this->gateway->update('http_cache', ['last_snapshot_id' => $snapshotId], ['source_id' => $sourceId, 'url_hash' => self::hash($url)]);
    }

    /**
     * Forgets an address (the provider said no-store).
     *
     * @param int $sourceId The provider's `sources.id`.
     * @param string $url The full address as requested (secrets included; it is hashed, never stored).
     */
    public function forget(int $sourceId, string $url): void
    {
        // Delete the record, if any.
        $this->gateway->delete('http_cache', ['source_id' => $sourceId, 'url_hash' => self::hash($url)]);
    }

    /**
     * @param string $url The full address.
     * @return string Its SHA-256 hash in hex.
     */
    private static function hash(string $url): string
    {
        // Docs: https://www.php.net/manual/en/function.hash.php
        return hash('sha256', $url);
    }

    /**
     * @param string|null $value A header value.
     * @param int $max Longest allowed length.
     * @return string|null The value when it is one clean printable-ASCII line within the limit, otherwise null
     *         (a strange validator is dropped rather than risk it being refused when sent back).
     */
    private function validator(?string $value, int $max): ?string
    {
        // Missing or empty.
        if ($value === null || $value === '' || strlen($value) > $max) {
            return null;
        }
        // Printable ASCII only.
        if (preg_match('/^[\x20-\x7e]+$/', $value) !== 1) {
            return null;
        }
        return $value;
    }

    /**
     * @param int|float|string|null $value A database value.
     * @return string|null The text, or null.
     */
    private function text(int|float|string|null $value): ?string
    {
        // Null stays null.
        if ($value === null) {
            return null;
        }
        return (string) $value;
    }

    /**
     * @param int|float|string|null $value A database value.
     * @return int|null The whole number, or null.
     */
    private function number(int|float|string|null $value): ?int
    {
        // Null stays null.
        if ($value === null) {
            return null;
        }
        return (int) $value;
    }
}
