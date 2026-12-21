<?php
/**
 * URL checks for every hop of an outbound request (collector design section 1, threat model T3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Parses a URL and refuses anything that could point us somewhere unsafe.
 * URL syntax: https://www.rfc-editor.org/rfc/rfc3986
 */
final class UrlPolicy
{
    /**
     * Longest URL accepted, in characters.
     */
    public const MAX_LENGTH = 2000;

    /**
     * @param string $url The URL to check.
     * @param list<string> $httpHosts Hosts that may use plain http.
     * @param list<int> $extraPorts Ports other than 443 and 80 that are listed for this provider.
     * @return ParsedUrl The checked URL, fragment dropped.
     * @throws RequestRefused When any rule is broken.
     */
    public static function check(string $url, array $httpHosts = [], array $extraPorts = []): ParsedUrl
    {
        // Length cap.
        if (strlen($url) > self::MAX_LENGTH) {
            throw new RequestRefused('too_long', 'The URL is longer than 2000 characters.');
        }
        // Spaces, control characters, backslashes (this includes CR and LF) and non-ASCII bytes are refused.
        if (preg_match('/[\x00-\x20\x7f-\xff\\\\]/', $url) === 1) {
            throw new RequestRefused('bad_character', 'The URL holds a space, control character, backslash or non-ASCII character.');
        }
        // Drop the fragment: it is never sent to the server.
        $hashAt = strpos($url, '#');
        // Cut it off when present.
        if ($hashAt !== false) {
            $url = substr($url, 0, $hashAt);
        }
        // Split the URL. Docs: https://www.php.net/manual/en/function.parse-url.php
        $parts = parse_url($url);
        // An unparsable URL is refused.
        if ($parts === false) {
            throw new RequestRefused('malformed', 'The URL cannot be parsed.');
        }
        // A scheme is needed, and it is compared in lower case.
        $scheme = '';
        // Read it when present.
        if (isset($parts['scheme'])) {
            $scheme = strtolower($parts['scheme']);
        }
        // Only http and https exist for us.
        if ($scheme !== 'https' && $scheme !== 'http') {
            throw new RequestRefused('scheme', 'Only https (or listed http) URLs are allowed.');
        }
        // User info (name:password@) is refused. The authority "@" check also catches an empty user.
        if (isset($parts['user']) || isset($parts['pass']) || self::authorityHasAt($url)) {
            throw new RequestRefused('user_info', 'The URL must not contain user info.');
        }
        // A host is needed.
        if (!isset($parts['host']) || $parts['host'] === '') {
            throw new RequestRefused('no_host', 'The URL has no host name.');
        }
        // Lower-case the host.
        $host = strtolower($parts['host']);
        // IP addresses written as hosts (including [::1]) are refused.
        if ($host[0] === '[' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            throw new RequestRefused('ip_literal', 'IP addresses are not allowed as hosts.');
        }
        // The host must be well-formed ASCII labels, with no trailing dot.
        if (!self::isHostName($host)) {
            throw new RequestRefused('bad_host', 'The host name is not a plain ASCII domain name.');
        }
        // Plain http only for listed hosts.
        if ($scheme === 'http' && !in_array($host, $httpHosts, true)) {
            throw new RequestRefused('scheme', 'Plain http is not allowed for this host.');
        }
        // The default port for the scheme.
        $port = 443;
        // http uses 80.
        if ($scheme === 'http') {
            $port = 80;
        }
        // An explicit port is checked against 443, 80 and the listed ones.
        if (isset($parts['port'])) {
            // Use the explicit port.
            $port = $parts['port'];
            // Anything else must be listed.
            if ($port !== 443 && $port !== 80 && !in_array($port, $extraPorts, true)) {
                throw new RequestRefused('port', 'The port is not listed for this provider.');
            }
        }
        // Rebuild the path and query; an empty path becomes "/".
        $pathAndQuery = '/';
        // Keep a given path.
        if (isset($parts['path']) && $parts['path'] !== '') {
            $pathAndQuery = $parts['path'];
        }
        // Keep the query.
        if (isset($parts['query'])) {
            $pathAndQuery .= '?' . $parts['query'];
        }
        // Done: a value object the later steps can trust.
        return new ParsedUrl($scheme, $host, $port, $pathAndQuery);
    }

    /**
     * @param string $url A URL with no fragment.
     * @return bool True when an "@" appears in the authority (between "//" and the next "/", "?").
     */
    private static function authorityHasAt(string $url): bool
    {
        // Find the start of the authority.
        $start = strpos($url, '//');
        // No "//" means no authority.
        if ($start === false) {
            return false;
        }
        // Everything after "//".
        $rest = substr($url, $start + 2);
        // The authority ends at the first "/" or "?".
        $end = strcspn($rest, '/?');
        // Look for "@" inside it.
        return strpos(substr($rest, 0, $end), '@') !== false;
    }

    /**
     * Checks a lower-case host is a real-looking domain name. The last label must start with a letter,
     * which refuses 0x7f.1, 2130706433, 0177.1 and every other number trick (all-numeric endings).
     *
     * @param string $host Lower-case host.
     * @return bool True when acceptable.
     */
    private static function isHostName(string $host): bool
    {
        // Overall length limit (RFC 1035).
        if (strlen($host) > 253) {
            return false;
        }
        // Split into labels.
        $labels = explode('.', $host);
        // Check each label.
        foreach ($labels as $label) {
            // 1 to 63 letters, digits or hyphens, not starting or ending with a hyphen.
            if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $label) !== 1) {
                return false;
            }
        }
        // The ending (like "com") must start with a letter.
        return preg_match('/^[a-z]/', end($labels)) === 1;
    }
}
