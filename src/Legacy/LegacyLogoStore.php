<?php
/**
 * Stores a legacy logo (a `data:` URI) as a file named by its hash plus a `logos` row (docs/DATABASE-DESIGN.md
 * section 4, step 11; section 2 `logos`).
 *
 * Every logo is stored with `is_sanitised` = 0 (quarantined, never served until the M6 sanitiser has cleaned it).
 * Files go under `<storage root>/logos/<sha256>.<ext>`; the stored path is relative to the storage root. Nothing is
 * ever deleted or overwritten. In a dry run no file is written.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Legacy;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;

/**
 * Decodes, checks and stores one logo.
 */
final class LegacyLogoStore
{
    /** Longest logo accepted, in bytes. */
    public const DEFAULT_MAX_BYTES = 2097152;

    /** Media type => stored format. */
    private const FORMATS = [
        'image/svg+xml' => 'svg',
        'image/png' => 'png',
        'image/jpeg' => 'jpeg',
        'image/jpg' => 'jpeg',
        'image/webp' => 'webp',
    ];

    /**
     * @param DatabaseGateway $gateway     The database.
     * @param Clock           $clock       Source of `created_at`.
     * @param string          $storageRoot Folder that holds `logos/` (outside the web root).
     * @param int             $maxBytes    Largest logo accepted.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway,
        private readonly Clock $clock,
        private readonly string $storageRoot,
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
    ) {
    }

    /**
     * @param string $dataUri The `data:<type>;base64,<bytes>` text from the old database.
     * @param bool   $dryRun  True to leave the file system alone.
     * @return array{0: int, 1: bool} The `logos` row id and whether the row was newly made.
     * @throws LegacyRowSkipped When the value is not a usable logo.
     * @throws LegacyImportException When the file cannot be written.
     */
    public function store(string $dataUri, bool $dryRun): array
    {
        if (preg_match('/^data:([A-Za-z0-9.+\/-]+);base64,(.*)$/Ds', trim($dataUri), $found) !== 1) {
            throw new LegacyRowSkipped('logo-not-a-data-uri');
        }
        $type = strtolower($found[1]);
        if (!array_key_exists($type, self::FORMATS)) {
            throw new LegacyRowSkipped('logo-unsupported-type');
        }
        $format = self::FORMATS[$type];
        $compact = preg_replace('/\s+/', '', $found[2]); // base64 may be wrapped over lines
        if (!is_string($compact)) {
            throw new LegacyRowSkipped('logo-bad-base64');
        }
        $bytes = base64_decode($compact, true);
        if ($bytes === false || $bytes === '') {
            throw new LegacyRowSkipped('logo-bad-base64');
        }
        if (strlen($bytes) > $this->maxBytes) {
            throw new LegacyRowSkipped('logo-too-large');
        }
        if (!self::looksLike($format, $bytes)) {
            throw new LegacyRowSkipped('logo-content-mismatch');
        }
        $hash = hash('sha256', $bytes);
        $existing = $this->gateway->fetchValue('SELECT `id` FROM `logos` WHERE `sha256` = ?', [$hash]);
        if ($existing !== null) {
            return [(int) $existing, false]; // the same picture is already stored
        }
        [$width, $height] = $this->size($format, $bytes);
        $relative = 'logos/' . $hash . '.' . $format; // relative to the storage root
        if (!$dryRun) {
            $this->writeFile($relative, $bytes);
        }
        $id = $this->gateway->insert('logos', [
            'sha256' => $hash,
            'format' => $format,
            'width' => $width,
            'height' => $height,
            'bytes' => strlen($bytes),
            'storage_path' => $relative,
            'original_url' => null,
            'is_sanitised' => 0,
            'last_used_at' => null,
            'created_at' => $this->clock->now(),
        ]);
        return [$id, true];
    }

    /**
     * @param string $format png, jpeg, webp or svg.
     * @param string $bytes  The decoded content.
     * @return bool True when the first bytes fit the format.
     */
    private static function looksLike(string $format, string $bytes): bool
    {
        if ($format === 'png') {
            return str_starts_with($bytes, "\x89PNG\r\n\x1A\n");
        }
        if ($format === 'jpeg') {
            return str_starts_with($bytes, "\xFF\xD8\xFF");
        }
        if ($format === 'webp') {
            return strlen($bytes) > 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP';
        }
        // SVG is text that contains an <svg element.
        return preg_match('//u', $bytes) === 1 && stripos($bytes, '<svg') !== false;
    }

    /**
     * @param string $format The format.
     * @param string $bytes  The decoded content.
     * @return array{0: int|null, 1: int|null} Width and height, or nulls when they cannot be read.
     */
    private function size(string $format, string $bytes): array
    {
        if ($format === 'svg') {
            return [null, null];
        }
        // getimagesizefromstring can raise a warning on damaged pictures; swallow it for this one call.
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $info = getimagesizefromstring($bytes);
        } finally {
            restore_error_handler();
        }
        if ($info === false) {
            return [null, null];
        }
        return [$info[0], $info[1]];
    }

    /**
     * Writes the file once. An existing file is left alone.
     *
     * @param string $relative Path under the storage root.
     * @param string $bytes    The content.
     * @throws LegacyImportException When the folder or file cannot be made.
     */
    private function writeFile(string $relative, string $bytes): void
    {
        $path = rtrim($this->storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (is_file($path)) {
            return; // never overwrite
        }
        $folder = dirname($path);
        if (!is_dir($folder) && !mkdir($folder, 0750, true) && !is_dir($folder)) {
            throw new LegacyImportException('The logo folder could not be created.');
        }
        $temporary = $path . '.tmp' . bin2hex(random_bytes(4));
        if (file_put_contents($temporary, $bytes, LOCK_EX) === false || !rename($temporary, $path)) {
            if (is_file($temporary)) {
                unlink($temporary); // remove our own half-written file
            }
            throw new LegacyImportException('A logo file could not be written.');
        }
    }
}
