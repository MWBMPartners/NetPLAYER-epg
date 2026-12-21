<?php
/**
 * One outbound request, already checked and tied to one IP address (collector design section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;

/**
 * Immutable description of a GET request. SafeHttpClient builds it after the URL, host and address checks;
 * the transport sends it and never decides policy itself. Pinning docs: https://curl.se/libcurl/c/CURLOPT_RESOLVE.html
 */
final readonly class PinnedRequest
{
    /**
     * @param string $method Always "GET" (only GET exists in M3).
     * @param string $url The full URL, including any query.
     * @param string $host The host name in the URL (lower case).
     * @param int $port The port to connect to.
     * @param string $pinnedIp The one IP address to connect to (IPv4 or IPv6, no brackets).
     * @param array<string,string> $headers Extra request headers, name => value.
     * @param int $connectTimeoutMs Longest wait for the connection, in milliseconds.
     * @param int $totalTimeoutMs Longest time for the whole transfer, in milliseconds.
     * @param int $maxBytes Most body bytes accepted, counted after un-gzipping.
     * @param bool $allowHttp True only for hosts allowed to use plain http.
     * @throws InvalidArgumentException When a value cannot be used at all.
     * @throws RequestRefused When the URL scheme is not allowed.
     */
    public function __construct(
        public string $method, // GET only
        public string $url, // full URL
        public string $host, // host name
        public int $port, // TCP port
        public string $pinnedIp, // address to connect to
        public array $headers, // request headers
        public int $connectTimeoutMs, // connect limit
        public int $totalTimeoutMs, // whole-transfer limit
        public int $maxBytes, // body size cap
        public bool $allowHttp // plain http permitted
    ) {
        // Only GET is supported.
        if ($method !== 'GET') {
            throw new InvalidArgumentException('Only the GET method is supported.');
        }
        // The pinned address must be a real IP address.
        if (filter_var($pinnedIp, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('The pinned address is not an IP address.');
        }
        // The host and URL must not be empty.
        if ($host === '' || $url === '') {
            throw new InvalidArgumentException('The URL and host must not be empty.');
        }
        // The port must be a valid TCP port.
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('The port is out of range.');
        }
        // Timeouts and the size cap must be positive.
        if ($connectTimeoutMs < 1 || $totalTimeoutMs < 1 || $maxBytes < 1) {
            throw new InvalidArgumentException('Timeouts and the size cap must be positive.');
        }
        // Header names and values must not be able to smuggle in extra header lines.
        foreach ($headers as $name => $value) {
            // CR, LF or a colon in a name, or CR/LF in a value, is refused.
            if (preg_match('/[\r\n:]/', (string) $name) === 1 || preg_match('/[\r\n]/', $value) === 1 || (string) $name === '') {
                throw new InvalidArgumentException('A request header contains forbidden characters.');
            }
        }
        // Work out the scheme of the URL.
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        // https is always allowed.
        if ($scheme === 'https') {
            return;
        }
        // http is allowed only when the flag says so.
        if ($scheme === 'http' && $allowHttp) {
            return;
        }
        // Anything else is refused for good.
        throw new RequestRefused('scheme', 'The URL scheme is not allowed for this request.');
    }
}
