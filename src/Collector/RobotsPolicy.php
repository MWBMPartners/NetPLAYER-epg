<?php
/**
 * Each host's robots.txt, kept in the database and obeyed (collector design section 1, FETCH-ETIQUETTE section 4).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\SettingsRepository;

/**
 * Stores what each host's robots.txt said (`host_state`) and answers "may I fetch this path?". RFC 9309 rules:
 * a 2xx reply is parsed; a 4xx reply means no file, so everything is allowed; a 5xx, a timeout, a refusal or too
 * many redirects means everything is disallowed until the file can be read. A file that has never been read counts
 * as disallow-all, so nothing is fetched before the first read. Docs: https://www.rfc-editor.org/rfc/rfc9309#section-2.3
 */
final class RobotsPolicy
{
    /**
     * Our product token in robots.txt files.
     */
    public const PRODUCT_TOKEN = 'NetPLAYER-EPG';

    /**
     * The file was read and parsed.
     */
    public const PARSED = 'parsed';

    /**
     * The file does not exist (4xx): everything is allowed.
     */
    public const ALLOW_ALL = 'allow_all';

    /**
     * The file could not be read: everything is disallowed until it can be.
     */
    public const DISALLOW_ALL = 'disallow_all';

    /**
     * Largest robots.txt accepted, in bytes (512 KiB, the size RFC 9309 asks parsers to handle).
     */
    public const MAX_BYTES = 524288;

    /**
     * When the file could not be read, how soon to try again, in seconds.
     */
    public const FAILURE_RETRY_SECONDS = 600;

    /**
     * The shortest allowed refresh time, in seconds: the setting may slow reading down, never speed it up past this.
     */
    public const MIN_REFRESH_SECONDS = 3600;

    /**
     * @param DatabaseGateway $gateway The database.
     * @param SettingsRepository $settings Settings (`robots.refresh_seconds`).
     * @param Clock $clock Source of `updated_at` times.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway, // database
        private readonly SettingsRepository $settings, // settings
        private readonly Clock $clock // time
    ) {
    }

    /**
     * @param string $host The (lower-case) host name.
     * @param int $nowSec Current Unix seconds.
     * @return bool True when the file has not been read, or is due to be read again.
     */
    public function needsRefresh(string $host, int $nowSec): bool
    {
        // Never read.
        $row = $this->gateway->fetchOne('SELECT `robots_status`, `robots_fetched_at` FROM `host_state` WHERE `host` = ?', [$host]);
        if ($row === null || $row['robots_status'] === null || $row['robots_fetched_at'] === null) {
            return true;
        }
        // How long since the last read.
        $age = $nowSec - (int) $row['robots_fetched_at'];
        // A failed read is retried soon.
        if ($row['robots_status'] === self::DISALLOW_ALL) {
            return $age >= self::FAILURE_RETRY_SECONDS;
        }
        // Otherwise by the setting, never faster than the floor.
        $refresh = max(self::MIN_REFRESH_SECONDS, $this->settings->getInt('robots.refresh_seconds'));
        return $age >= $refresh;
    }

    /**
     * Stores the result of a robots.txt read that got a reply.
     *
     * @param string $host The (lower-case) host name.
     * @param int $status The HTTP status of the final reply.
     * @param string $body The reply body (only used for 2xx).
     * @param int $nowSec Current Unix seconds.
     * @return string The stored status: parsed, allow_all or disallow_all.
     */
    public function recordReply(string $host, int $status, string $body, int $nowSec): string
    {
        // 2xx: parse it.
        if ($status >= 200 && $status < 300) {
            // The database wants valid UTF-8; invalid bytes become "?".
            $clean = $body;
            if (!mb_check_encoding($clean, 'UTF-8')) {
                $clean = mb_convert_encoding($clean, 'UTF-8', 'UTF-8');
            }
            // The crawl delay in force for us.
            $delay = RobotsRules::parse($clean, self::PRODUCT_TOKEN)->crawlDelayMs();
            $this->store($host, self::PARSED, $clean, $delay, $nowSec);
            return self::PARSED;
        }
        // 4xx (except 429, which means "slow down", not "no file"): no file, everything allowed.
        if ($status >= 400 && $status < 500 && $status !== 429) {
            $this->store($host, self::ALLOW_ALL, null, null, $nowSec);
            return self::ALLOW_ALL;
        }
        // Everything else (5xx, 429, a leftover 3xx): treat as unreadable.
        $this->recordFailure($host, $nowSec);
        return self::DISALLOW_ALL;
    }

    /**
     * Stores that the file could not be read at all (timeout, refusal, too many redirects).
     *
     * @param string $host The (lower-case) host name.
     * @param int $nowSec Current Unix seconds.
     */
    public function recordFailure(string $host, int $nowSec): void
    {
        // Disallow everything until the next successful read.
        $this->store($host, self::DISALLOW_ALL, null, null, $nowSec);
    }

    /**
     * @param string $host The (lower-case) host name.
     * @return string|null The stored status, or null when the file was never read.
     */
    public function status(string $host): ?string
    {
        // The stored status.
        $value = $this->gateway->fetchValue('SELECT `robots_status` FROM `host_state` WHERE `host` = ?', [$host]);
        if ($value === null) {
            return null;
        }
        return (string) $value;
    }

    /**
     * @param string $host The (lower-case) host name.
     * @param string $pathAndQuery The path and query of the address.
     * @return bool True when fetching it is allowed. A file never read, or unreadable, allows nothing.
     */
    public function isAllowed(string $host, string $pathAndQuery): bool
    {
        // The stored file.
        $row = $this->gateway->fetchOne('SELECT `robots_status`, `robots_body` FROM `host_state` WHERE `host` = ?', [$host]);
        if ($row === null || $row['robots_status'] === null) {
            return false;
        }
        // No file: everything is allowed.
        if ($row['robots_status'] === self::ALLOW_ALL) {
            return true;
        }
        // Not parsed: nothing is allowed.
        if ($row['robots_status'] !== self::PARSED) {
            return false;
        }
        // Apply the rules.
        return RobotsRules::parse((string) $row['robots_body'], self::PRODUCT_TOKEN)->isAllowed($pathAndQuery);
    }

    /**
     * @param string $host The (lower-case) host name.
     * @return int The stored Crawl-delay in milliseconds (0 when none).
     */
    public function crawlDelayMs(string $host): int
    {
        // The stored delay.
        $value = $this->gateway->fetchValue('SELECT `crawl_delay_ms` FROM `host_state` WHERE `host` = ?', [$host]);
        if ($value === null) {
            return 0;
        }
        return (int) $value;
    }

    /**
     * @param string $host The (lower-case) host name.
     * @param string $status Status to store.
     * @param string|null $body Body to store.
     * @param int|null $delayMs Crawl delay to store.
     * @param int $nowSec Current Unix seconds.
     */
    private function store(string $host, string $status, ?string $body, ?int $delayMs, int $nowSec): void
    {
        // Insert the host row or update its robots columns, leaving the pacing time alone.
        $this->gateway->upsert(
            'host_state',
            [
                'host' => $host,
                'next_allowed_ms' => 0,
                'robots_status' => $status,
                'robots_body' => $body,
                'robots_fetched_at' => $nowSec,
                'crawl_delay_ms' => $delayMs,
                'updated_at' => $this->clock->now(),
            ],
            ['host'],
            ['robots_status', 'robots_body', 'robots_fetched_at', 'crawl_delay_ms', 'updated_at']
        );
    }
}
