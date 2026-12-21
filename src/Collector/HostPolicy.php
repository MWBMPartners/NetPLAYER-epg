<?php
/**
 * The rules one provider's source file sets for outbound requests (collector design section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;

/**
 * Immutable per-provider limits: which hosts may be asked, which may use plain http or receive credentials,
 * and the size, time and redirect limits. DNS answers never extend the host list.
 */
final readonly class HostPolicy
{
    /**
     * The most redirect hops ever followed, whatever a setting says (the setting may lower this, never raise it).
     */
    public const MAX_REDIRECTS_CEILING = 3;

    /**
     * @param list<string> $hosts Exact lower-case host names that may be requested (no wildcards).
     * @param list<string> $httpHosts Hosts (a subset of $hosts) that may use plain http.
     * @param list<string> $authHosts Hosts (a subset of $hosts) that may receive credential headers.
     * @param int $maxBytes Most body bytes accepted from one reply.
     * @param int $connectTimeoutMs Longest wait for a connection, in milliseconds.
     * @param int $requestTimeoutMs Longest time for one transfer, in milliseconds.
     * @param int $maxRedirects Redirect hops allowed; values above 3 are lowered to 3.
     * @param list<string> $redactParams Extra query parameter names whose values are hidden in records.
     * @param list<int> $extraPorts Ports other than 443 and 80 that are listed for this provider.
     * @throws InvalidArgumentException When a value cannot be used.
     */
    public function __construct(
        public array $hosts, // allowed hosts
        public array $httpHosts, // hosts allowed plain http
        public array $authHosts, // hosts allowed credentials
        public int $maxBytes, // body cap
        public int $connectTimeoutMs, // connect limit
        public int $requestTimeoutMs, // transfer limit
        public int $maxRedirects, // redirect limit
        public array $redactParams = [], // extra secret parameter names
        public array $extraPorts = [] // listed extra ports
    ) {
        // A policy with no host would refuse everything; that is a set-up mistake, so say so.
        if ($hosts === []) {
            throw new InvalidArgumentException('A host policy needs at least one allowed host.');
        }
        // Every host entry must already be lower case with no spaces.
        foreach ($hosts as $host) {
            // Exact, lower-case, non-empty text only.
            if ($host === '' || $host !== strtolower($host) || preg_match('/[\s\/@:*]/', $host) === 1) {
                throw new InvalidArgumentException('Allowed hosts must be exact lower-case host names.');
            }
        }
        // The plain-http and credential lists can only narrow the main list, never widen it.
        foreach (array_merge($httpHosts, $authHosts) as $host) {
            // Not on the main list: refuse the whole policy.
            if (!in_array($host, $hosts, true)) {
                throw new InvalidArgumentException('Plain-http and credential hosts must also be allowed hosts.');
            }
        }
        // Limits must be positive.
        if ($maxBytes < 1 || $connectTimeoutMs < 1 || $requestTimeoutMs < 1) {
            throw new InvalidArgumentException('The size and time limits must be positive.');
        }
        // A negative redirect count makes no sense.
        if ($maxRedirects < 0) {
            throw new InvalidArgumentException('The redirect limit must not be negative.');
        }
        // Extra ports must be real TCP ports.
        foreach ($extraPorts as $port) {
            // Out of range.
            if ($port < 1 || $port > 65535) {
                throw new InvalidArgumentException('A listed port is out of range.');
            }
        }
    }

    /**
     * @return int The redirect limit actually used: the setting, but never above 3.
     */
    public function effectiveMaxRedirects(): int
    {
        // Lower only.
        return min($this->maxRedirects, self::MAX_REDIRECTS_CEILING);
    }
}
