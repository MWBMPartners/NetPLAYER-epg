<?php
/**
 * What an HttpTransport got back (collector design section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Immutable reply. A reply that was cut short by the size cap is still returned, with sizeCapAborted true
 * and a body holding only what was accepted.
 */
final readonly class TransportReply
{
    /**
     * @param int $status HTTP status code.
     * @param array<string,list<string>> $headers Header values by lower-case name, in arrival order.
     * @param string $body The body (already un-gzipped), at most maxBytes long.
     * @param string $primaryIp The IP address the transfer really used.
     * @param int $durationMs How long the transfer took, in milliseconds.
     * @param int $bytesReceived Body bytes accepted (after un-gzipping).
     * @param bool $sizeCapAborted True when the transfer was stopped for being too big.
     */
    public function __construct(
        public int $status, // HTTP status
        public array $headers, // lower-case header map
        public string $body, // accepted body bytes
        public string $primaryIp, // address used
        public int $durationMs, // transfer time
        public int $bytesReceived, // body size
        public bool $sizeCapAborted // size cap hit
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
