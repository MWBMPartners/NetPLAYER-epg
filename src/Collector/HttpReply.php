<?php
/**
 * What SafeHttpClient hands back (collector design section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Immutable final reply, after any redirects. Addresses held here are already redacted, so they are safe to
 * log or store (threat model T5).
 */
final readonly class HttpReply
{
    /**
     * @param int $status HTTP status of the final hop.
     * @param array<string,list<string>> $headers Final-hop headers by lower-case name.
     * @param string $body The body, at most the size cap long.
     * @param string $finalUrl The URL of the final hop, secret values hidden.
     * @param string $primaryIp The address the final hop really used.
     * @param int $redirects How many redirect hops were followed.
     * @param string|null $permanentRedirectTo Where a 301 or 308 sent us (secrets hidden), or null when none did.
     * @param int $durationMs Total time of all hops, in milliseconds.
     */
    public function __construct(
        public int $status, // final status
        public array $headers, // final headers
        public string $body, // final body
        public string $finalUrl, // redacted final URL
        public string $primaryIp, // address used
        public int $redirects, // hops followed
        public ?string $permanentRedirectTo, // redacted permanent target
        public int $durationMs // total time
    ) {
    }

    /**
     * @param string $name Header name, any case.
     * @return string|null The first value of that header, or null when absent.
     */
    public function firstHeader(string $name): ?string
    {
        // Headers are stored under lower-case names.
        $key = strtolower($name);
        // Absent header.
        if (!isset($this->headers[$key]) || $this->headers[$key] === []) {
            return null;
        }
        // The first value.
        return $this->headers[$key][0];
    }
}
