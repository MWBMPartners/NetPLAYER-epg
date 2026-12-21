<?php
/**
 * Stores provider replies as gzip files plus an index row, and reads them back safely (docs/COLLECTOR-DESIGN.md section 3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\SettingsRepository;

/**
 * Snapshot storage. Files live at `<root>/<source code>/<YYYY>/<MM>/<sha256>.gz`; the index is the `snapshots` table.
 *
 * Safety rules: the root may not sit under a folder named public_html (rule A20); folders are 0700 and files 0600;
 * a deny-all .htaccess is written into the root as a second layer; every stored path is checked against a strict
 * pattern before any read or delete, so a bad database row cannot reach outside the root (threat model T7).
 */
final class SnapshotStore
{
    /** The only shape a stored path may have. */
    private const PATH_PATTERN = '~^[a-z0-9-]+/\d{4}/\d{2}/[0-9a-f]{64}\.gz$~D';

    /** The only shape a source code may have when it becomes a folder name. */
    private const SOURCE_CODE_PATTERN = '~^[a-z0-9-]+$~D';

    /** Largest body kept for a non-2xx reply, in bytes (64 KiB). */
    public const ERROR_BODY_LIMIT = 65536;

    /** Default cap on an unpacked body, in bytes (20 MiB, the same as the transport cap). */
    public const DEFAULT_MAX_BODY_BYTES = 20971520;

    /** gzip level used when writing. */
    private const GZIP_LEVEL = 6;

    /** Longest value for the `request_url` column. */
    private const URL_MAX = 2000;

    /** Longest value for the `content_type` column. */
    private const CONTENT_TYPE_MAX = 100;

    /** Longest value for the `parser_version` column. */
    private const PARSER_VERSION_MAX = 20;

    /** Seconds in a day. */
    private const DAY_SECONDS = 86400;

    /** Setting that says how many days a snapshot is kept (D-024). */
    private const RETENTION_SETTING = 'retention.snapshot_days';

    /** Highest retention accepted, in days (ten years), so a typo cannot overflow a date. */
    private const RETENTION_MAX_DAYS = 3650;

    /** @var string The snapshot root, absolute, without a trailing separator. */
    private readonly string $root;

    /**
     * @param DatabaseGateway    $db           The database.
     * @param MilliClock         $clock        Time source (whole seconds are used).
     * @param SettingsRepository $settings     Reads `retention.snapshot_days`.
     * @param Redactor           $redactor     Hides secrets in bodies, addresses and context.
     * @param string             $root         Absolute folder for the files (for example storage/snapshots).
     * @param int                $maxBodyBytes Largest body accepted or unpacked, in bytes.
     * @throws InvalidArgumentException When the root is relative, has a `..` or a `public_html` segment, or the cap is below 1.
     */
    public function __construct(
        private readonly DatabaseGateway $db,
        private readonly MilliClock $clock,
        private readonly SettingsRepository $settings,
        private readonly Redactor $redactor,
        string $root,
        private readonly int $maxBodyBytes = self::DEFAULT_MAX_BODY_BYTES,
    ) {
        // A cap of zero or less would refuse everything.
        if ($maxBodyBytes < 1) {
            throw new InvalidArgumentException('The body size cap must be at least 1 byte.');
        }
        // Split the root on both kinds of slash. Docs: https://www.php.net/manual/en/function.preg-split.php
        $segments = preg_split('#[/\\\\]+#', $root);
        if ($segments === false) {
            throw new InvalidArgumentException('The snapshot root cannot be checked.');
        }
        // Rule A20: nothing under a public_html folder, in any letter case.
        foreach ($segments as $segment) {
            if (strtolower($segment) === 'public_html') {
                throw new InvalidArgumentException('The snapshot root must not be inside a public_html folder.');
            }
            if ($segment === '..') {
                throw new InvalidArgumentException('The snapshot root must not contain "..".');
            }
        }
        // The root must be absolute: a leading slash or a drive letter.
        if (preg_match('~^(/|[A-Za-z]:[/\\\\])~', $root) !== 1) {
            throw new InvalidArgumentException('The snapshot root must be an absolute path.');
        }
        // Keep it without a trailing separator, so joins are exact.
        $this->root = rtrim($root, '/\\');
    }

    /**
     * Stores one reply: redact, hash, gzip, write atomically, index.
     *
     * @param SnapshotContext $ctx         Source, address and context.
     * @param int             $httpStatus  The reply status (100 to 599). 304 is refused: reuse the last snapshot instead.
     * @param string|null     $contentType The reply content type, if given.
     * @param string          $body        The reply body, before redaction.
     * @return Snapshot The new index row.
     * @throws InvalidArgumentException When the status is 304 or out of range, the source is unknown or its code unsafe, or a 2xx body is over the cap.
     * @throws SnapshotException When the files cannot be written.
     */
    public function put(SnapshotContext $ctx, int $httpStatus, ?string $contentType, string $body): Snapshot
    {
        // 304 means "unchanged": the design stores nothing.
        if ($httpStatus === 304) {
            throw new InvalidArgumentException('A 304 reply is not stored; reuse the last snapshot.');
        }
        if ($httpStatus < 100 || $httpStatus > 599) {
            throw new InvalidArgumentException('The HTTP status must be from 100 to 599.');
        }
        // Retention comes from the setting; refuse nonsense before any file is written.
        $days = $this->settings->getInt(self::RETENTION_SETTING);
        if ($days < 1 || $days > self::RETENTION_MAX_DAYS) {
            throw new InvalidArgumentException('retention.snapshot_days must be from 1 to 3650.');
        }
        $sourceCode = $this->sourceCode($ctx->sourceId);
        // Non-2xx replies keep only their first 64 KiB (useful to diagnose a block, never worth more).
        if ($httpStatus < 200 || $httpStatus > 299) {
            if (strlen($body) > self::ERROR_BODY_LIMIT) {
                $body = substr($body, 0, self::ERROR_BODY_LIMIT);
            }
        }
        // A good reply over the cap is refused: it would be unreadable later.
        if (strlen($body) > $this->maxBodyBytes) {
            throw new InvalidArgumentException('The reply body is over the size cap.');
        }
        // Redact first, then hash what is actually stored.
        $clean = $this->redactor->text($body);
        $sha = hash('sha256', $clean);
        $now = $this->clock->now();
        $relative = $sourceCode . '/' . gmdate('Y', $now) . '/' . gmdate('m', $now) . '/' . $sha . '.gz';
        // Write (or reuse) the file.
        $created = $this->writeFile($relative, $clean, $sha);
        $full = $this->fullPath($relative);
        $size = filesize($full);
        if ($size === false) {
            throw new SnapshotException('The snapshot file size cannot be read.');
        }
        // Address and context are redacted before storage; the address is cut to the column length afterwards.
        $url = substr($this->redactor->url($ctx->requestUrl, $ctx->redactParams), 0, self::URL_MAX);
        $type = null;
        if ($contentType !== null) {
            $type = substr($this->redactor->text($contentType), 0, self::CONTENT_TYPE_MAX);
        }
        $contextJson = null;
        if ($ctx->context !== []) {
            $contextJson = $this->redactor->text(json_encode($ctx->context, JSON_THROW_ON_ERROR));
        }
        $row = [
            'source_id' => $ctx->sourceId,
            'job_id' => $ctx->jobId,
            'fetched_at' => $now,
            'request_url' => $url,
            'http_status' => $httpStatus,
            'content_type' => $type,
            'sha256' => $sha,
            'bytes_raw' => strlen($clean),
            'bytes_gz' => $size,
            'storage_path' => $relative,
            'parser_version' => null,
            'parsed_at' => null,
            'expires_at' => $now + ($days * self::DAY_SECONDS),
            'context_json' => $contextJson,
        ];
        try {
            $id = $this->db->insert('snapshots', $row);
        } catch (\Throwable $error) {
            // A file this call created and nothing else uses is removed, so a failed insert leaves no orphan.
            if ($created) {
                $this->deleteFileIfUnused($relative);
            }
            throw $error;
        }
        // A purge running at the same moment may have removed a shared file between the write and the insert.
        if (!is_file($full)) {
            $this->writeFile($relative, $clean, $sha);
        }
        return $this->find($id);
    }

    /**
     * Loads the index row for one snapshot.
     *
     * @param int $id Snapshot id.
     * @return Snapshot The row.
     * @throws SnapshotMissing When no row has that id.
     */
    public function find(int $id): Snapshot
    {
        $row = $this->db->fetchOne('SELECT * FROM `snapshots` WHERE `id` = ?', [$id]);
        if ($row === null) {
            throw new SnapshotMissing('No snapshot has that id.');
        }
        $context = [];
        $json = $row['context_json'];
        if (is_string($json) && $json !== '') {
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                foreach ($decoded as $key => $value) {
                    if (is_string($value)) {
                        $context[(string) $key] = $value;
                    }
                }
            }
        }
        $jobId = null;
        if ($row['job_id'] !== null) {
            $jobId = (int) $row['job_id'];
        }
        $contentType = null;
        if ($row['content_type'] !== null) {
            $contentType = (string) $row['content_type'];
        }
        $parserVersion = null;
        if ($row['parser_version'] !== null) {
            $parserVersion = (string) $row['parser_version'];
        }
        $parsedAt = null;
        if ($row['parsed_at'] !== null) {
            $parsedAt = (int) $row['parsed_at'];
        }
        return new Snapshot(
            (int) $row['id'],
            (int) $row['source_id'],
            $jobId,
            (int) $row['fetched_at'],
            (string) $row['request_url'],
            (int) $row['http_status'],
            $contentType,
            (string) $row['sha256'],
            (int) $row['bytes_raw'],
            (int) $row['bytes_gz'],
            (string) $row['storage_path'],
            $parserVersion,
            $parsedAt,
            (int) $row['expires_at'],
            $context,
        );
    }

    /**
     * Reads one body back and proves it is the body that was stored.
     *
     * @param int $id Snapshot id.
     * @return string The stored (redacted) body.
     * @throws SnapshotMissing When the row or the file is gone.
     * @throws SnapshotCorrupt When the path breaks the rule, the file is not valid gzip, it unpacks past the cap, or its size or SHA-256 differ from the row.
     */
    public function read(int $id): string
    {
        $snapshot = $this->find($id);
        // The path rule is checked before anything touches the disk.
        $this->assertPath($snapshot->storagePath);
        // The file name must carry the hash the row claims.
        if ($snapshot->storagePath !== $this->expectedTail($snapshot)) {
            throw new SnapshotCorrupt('The stored path does not match the recorded hash.');
        }
        $full = $this->fullPath($snapshot->storagePath);
        // A link could point outside the root, so links are never followed.
        if (is_link($full) || !is_file($full)) {
            throw new SnapshotMissing('The snapshot file is missing.');
        }
        $zipped = file_get_contents($full);
        if ($zipped === false) {
            throw new SnapshotMissing('The snapshot file cannot be read.');
        }
        $body = $this->unpack($zipped);
        if ($body === null) {
            throw new SnapshotCorrupt('The snapshot file is not valid gzip or is over the size cap.');
        }
        if (strlen($body) !== $snapshot->bytesRaw) {
            throw new SnapshotCorrupt('The snapshot size differs from the index.');
        }
        // hash_equals compares in constant time. Docs: https://www.php.net/manual/en/function.hash-equals.php
        if (!hash_equals($snapshot->sha256, hash('sha256', $body))) {
            throw new SnapshotCorrupt('The snapshot hash differs from the index.');
        }
        return $body;
    }

    /**
     * Records that a snapshot was parsed, with the parser's version.
     *
     * @param int    $id            Snapshot id.
     * @param string $parserVersion Parser version, 1 to 20 characters.
     * @throws InvalidArgumentException When the version is empty or too long.
     * @throws SnapshotMissing When no row has that id.
     */
    public function markParsed(int $id, string $parserVersion): void
    {
        if ($parserVersion === '' || strlen($parserVersion) > self::PARSER_VERSION_MAX) {
            throw new InvalidArgumentException('The parser version must be 1 to 20 characters.');
        }
        $changed = $this->db->update(
            'snapshots',
            ['parser_version' => $parserVersion, 'parsed_at' => $this->clock->now()],
            ['id' => $id],
        );
        if ($changed < 1) {
            throw new SnapshotMissing('No snapshot has that id.');
        }
    }

    /**
     * Deletes expired snapshots, except those of a source under legal hold.
     *
     * A row is deleted first; its file is deleted only when no other row uses the same path.
     *
     * @param int $now   Unix seconds; rows with `expires_at` at or before this are due.
     * @param int $limit Most rows to delete in this call (at least 1).
     * @return int Rows deleted.
     * @throws InvalidArgumentException When the limit is below 1.
     */
    public function purgeExpired(int $now, int $limit): int
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('The purge limit must be at least 1.');
        }
        // A source with no state row has no hold. Docs: https://www.sqlite.org/lang_select.html
        $due = $this->db->fetchAll(
            'SELECT s.`id`, s.`storage_path` FROM `snapshots` s'
            . ' LEFT JOIN `source_state` ss ON ss.`source_id` = s.`source_id`'
            . ' WHERE s.`expires_at` <= ? AND (ss.`legal_hold` IS NULL OR ss.`legal_hold` = ?)'
            . ' ORDER BY s.`expires_at`, s.`id` LIMIT ?',
            [$now, 0, $limit],
        );
        $deleted = 0;
        foreach ($due as $item) {
            $path = (string) $item['storage_path'];
            $this->db->delete('snapshots', ['id' => (int) $item['id']]);
            $deleted++;
            // A row with a bad path is still removed from the index, but no file is touched.
            if (preg_match(self::PATH_PATTERN, $path) === 1) {
                $this->deleteFileIfUnused($path);
            }
        }
        return $deleted;
    }

    /**
     * @param int $sourceId The source id.
     * @return string The source code, safe to use as a folder name.
     * @throws InvalidArgumentException When the source does not exist or its code is not a-z, 0-9 and "-".
     */
    private function sourceCode(int $sourceId): string
    {
        $code = $this->db->fetchValue('SELECT `code` FROM `sources` WHERE `id` = ?', [$sourceId]);
        if (!is_string($code)) {
            throw new InvalidArgumentException('The source does not exist.');
        }
        if (preg_match(self::SOURCE_CODE_PATTERN, $code) !== 1) {
            throw new InvalidArgumentException('The source code cannot be used as a folder name.');
        }
        return $code;
    }

    /**
     * @param string $path Relative path from a row.
     * @throws SnapshotCorrupt When it does not match the strict pattern.
     */
    private function assertPath(string $path): void
    {
        // Docs: https://www.php.net/manual/en/function.preg-match.php
        if (preg_match(self::PATH_PATTERN, $path) !== 1) {
            throw new SnapshotCorrupt('The stored path is not allowed.');
        }
    }

    /**
     * @param Snapshot $snapshot A row.
     * @return string The last path segment the row's hash demands.
     */
    private function expectedTail(Snapshot $snapshot): string
    {
        // Keep the folders of the stored path and swap the file name for the hash the row claims.
        $parts = explode('/', $snapshot->storagePath);
        $parts[count($parts) - 1] = $snapshot->sha256 . '.gz';
        return implode('/', $parts);
    }

    /**
     * @param string $relative A checked relative path using "/".
     * @return string The full path using the platform separator.
     */
    private function fullPath(string $relative): string
    {
        return $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    /**
     * @param string $zipped gzip bytes.
     * @return string|null The unpacked bytes, or null when invalid or larger than the cap.
     */
    private function unpack(string $zipped): ?string
    {
        // gzdecode warns on bad input; turn that into a plain false. Docs: https://www.php.net/manual/en/function.gzdecode.php
        $handler = static function (): bool {
            return true;
        };
        set_error_handler($handler);
        try {
            // One byte more than the cap, so "too big" can be told from "exactly at the cap".
            $body = gzdecode($zipped, $this->maxBodyBytes + 1);
        } finally {
            restore_error_handler();
        }
        if ($body === false) {
            return null;
        }
        if (strlen($body) > $this->maxBodyBytes) {
            return null;
        }
        return $body;
    }

    /**
     * Makes the root and a folder chain, each 0700, and puts a deny-all .htaccess in the root.
     *
     * @param string $directory Full path of the folder the file goes in.
     * @throws SnapshotException When a folder cannot be made or locked down.
     */
    private function ensureDirectory(string $directory): void
    {
        // Walk down from the root so every folder made gets mode 0700 (mkdir obeys umask, chmod does not).
        $missing = [];
        $current = $directory;
        while ($current !== $this->root && !is_dir($current)) {
            $missing[] = $current;
            $current = dirname($current);
        }
        if (!is_dir($this->root)) {
            $missing[] = $this->root;
        }
        foreach (array_reverse($missing) as $folder) {
            if (!is_dir($folder) && !mkdir($folder, 0700) && !is_dir($folder)) {
                throw new SnapshotException('A snapshot folder cannot be created.');
            }
            chmod($folder, 0700);
        }
        // Second layer for Apache hosts, in case the root is ever mapped to the web by mistake (T7).
        $htaccess = $this->root . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($htaccess)) {
            file_put_contents($htaccess, "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
            chmod($htaccess, 0600);
        }
    }

    /**
     * Writes the gzip file for a body unless a good copy is already there.
     *
     * @param string $relative Checked relative path.
     * @param string $clean    Redacted body.
     * @param string $sha      Its SHA-256.
     * @return bool True when this call wrote the file, false when a good copy was reused.
     * @throws SnapshotException When the file cannot be written.
     */
    private function writeFile(string $relative, string $clean, string $sha): bool
    {
        $this->assertPath($relative);
        $full = $this->fullPath($relative);
        // Reuse an existing file only when it still unpacks to the same hash.
        if (is_file($full) && !is_link($full)) {
            $existing = file_get_contents($full);
            if ($existing !== false) {
                $body = $this->unpack($existing);
                if ($body !== null && hash_equals($sha, hash('sha256', $body))) {
                    return false;
                }
            }
        }
        $this->ensureDirectory(dirname($full));
        // Compress first. Docs: https://www.php.net/manual/en/function.gzencode.php
        $zipped = gzencode($clean, self::GZIP_LEVEL);
        if ($zipped === false) {
            throw new SnapshotException('The reply cannot be compressed.');
        }
        // Write into storage/tmp-style folder inside the root, then move into place in one step.
        $tmpDir = $this->root . DIRECTORY_SEPARATOR . 'tmp';
        $this->ensureDirectory($tmpDir);
        $tmp = $tmpDir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(12)) . '.part';
        // "x" refuses an existing file, so a planted link cannot be written through.
        $handle = fopen($tmp, 'xb');
        if ($handle === false) {
            throw new SnapshotException('A temporary snapshot file cannot be created.');
        }
        chmod($tmp, 0600);
        $written = fwrite($handle, $zipped);
        $closed = fclose($handle);
        if ($written !== strlen($zipped) || !$closed) {
            unlink($tmp);
            throw new SnapshotException('The snapshot file cannot be written.');
        }
        // rename() replaces the target atomically on the same filesystem. Docs: https://www.php.net/manual/en/function.rename.php
        if (!rename($tmp, $full)) {
            unlink($tmp);
            throw new SnapshotException('The snapshot file cannot be moved into place.');
        }
        return true;
    }

    /**
     * Deletes a file when no index row still uses its path.
     *
     * @param string $relative Checked relative path.
     */
    private function deleteFileIfUnused(string $relative): void
    {
        $count = $this->db->fetchValue('SELECT COUNT(*) FROM `snapshots` WHERE `storage_path` = ?', [$relative]);
        if ((int) $count > 0) {
            return; // another row still needs it
        }
        $full = $this->fullPath($relative);
        if (is_file($full) || is_link($full)) {
            unlink($full);
        }
    }
}
