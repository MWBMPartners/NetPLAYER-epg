<?php
/**
 * Decides whether an IP address is a public one we may connect to (threat model T3, SSRF).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Refuses private, loopback, link-local, carrier-grade NAT, multicast and reserved addresses, IPv4 and IPv6.
 * Both our own table and PHP's FILTER_FLAG_GLOBAL_RANGE must say "public".
 * Ranges: https://www.iana.org/assignments/iana-ipv4-special-registry/ and
 * https://www.iana.org/assignments/iana-ipv6-special-registry/
 */
final class IpPolicy
{
    /**
     * IPv4 blocks that are refused: [network address, prefix length in bits].
     */
    private const IPV4_REFUSED = [
        ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
        ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24], ['192.168.0.0', 16],
        ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
    ];

    /**
     * IPv6 blocks refused even though they sit inside 2000::/3.
     */
    private const IPV6_REFUSED = [
        ['2001::', 23], ['2001:db8::', 32], ['2002::', 16], ['3fff::', 20], ['5f00::', 16],
    ];

    /**
     * @param string $ip An IPv4 or IPv6 address in text form.
     * @return bool True only when it is a public address.
     */
    public static function isPublic(string $ip): bool
    {
        // Turn the text into raw bytes (4 for IPv4, 16 for IPv6); false means it is not an address.
        // Docs: https://www.php.net/manual/en/function.inet-pton.php
        $bytes = @inet_pton($ip);
        // Anything that is not a plain address is refused.
        if ($bytes === false) {
            return false;
        }
        // Pick the table that matches the address family.
        if (strlen($bytes) === 4) {
            // Refuse when inside any listed IPv4 block.
            if (self::insideAny($bytes, self::IPV4_REFUSED)) {
                return false;
            }
        } else {
            // IPv6 must be inside 2000::/3. This refuses ::, ::1, ::ffff:0:0/96 (never unwrapped), NAT64, fc00::/7, fe80::/10, ff00::/8.
            if (!self::inside($bytes, '2000::', 3)) {
                return false;
            }
            // Refuse the special blocks inside 2000::/3.
            if (self::insideAny($bytes, self::IPV6_REFUSED)) {
                return false;
            }
        }
        // PHP's own list must agree. Docs: https://www.php.net/manual/en/filter.constants.php
        $flags = FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6 | FILTER_FLAG_GLOBAL_RANGE;
        // filter_var returns the address when it is global, false otherwise.
        return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
    }

    /**
     * @param string $bytes Address bytes.
     * @param list<array{0:string,1:int}> $blocks [network, prefix] pairs.
     * @return bool True when the address is inside any block.
     */
    private static function insideAny(string $bytes, array $blocks): bool
    {
        // Check each block in turn.
        foreach ($blocks as $block) {
            // One hit is enough.
            if (self::inside($bytes, $block[0], $block[1])) {
                return true;
            }
        }
        // No block matched.
        return false;
    }

    /**
     * @param string $bytes Address bytes.
     * @param string $network Network address in text form.
     * @param int $prefix Number of leading bits that must match.
     * @return bool True when the first $prefix bits are equal.
     */
    private static function inside(string $bytes, string $network, int $prefix): bool
    {
        // The network as bytes.
        $net = inet_pton($network);
        // A bad table entry or a family mismatch never matches.
        if ($net === false || strlen($net) !== strlen($bytes)) {
            return false;
        }
        // Whole bytes that must be identical.
        $whole = intdiv($prefix, 8);
        // Compare them directly.
        if (substr($bytes, 0, $whole) !== substr($net, 0, $whole)) {
            return false;
        }
        // Leftover bits in the next byte.
        $rest = $prefix % 8;
        // No leftover bits means we are done.
        if ($rest === 0) {
            return true;
        }
        // Mask with the top $rest bits set.
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        // Compare the masked byte.
        return (ord($bytes[$whole]) & $mask) === (ord($net[$whole]) & $mask);
    }
}
