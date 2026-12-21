<?php
/**
 * The real DNS lookup of addresses.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Uses dns_get_record() (https://www.php.net/dns_get_record) and falls back to gethostbynamel()
 * (https://www.php.net/gethostbynamel, IPv4 only) when the first is disabled on the host.
 */
final class SystemResolver implements Resolver
{
    /**
     * @param string $host A host name.
     * @return list<string> Every address found, duplicates removed.
     */
    public function addresses(string $host): array
    {
        // The list to fill.
        $found = [];
        // Preferred path: A and AAAA records.
        if (function_exists('dns_get_record')) {
            // Warnings from a failed lookup are turned into "no records".
            set_error_handler(static function (): bool {
                // Swallow the warning.
                return true;
            });
            try {
                // Ask for IPv4 and IPv6 together.
                $records = dns_get_record($host, DNS_A | DNS_AAAA);
            } finally {
                // Always restore the previous handler.
                restore_error_handler();
            }
            // A failed lookup returns false.
            if (is_array($records)) {
                foreach ($records as $record) {
                    // IPv4 records carry "ip".
                    if (isset($record['ip']) && is_string($record['ip'])) {
                        $found[] = $record['ip'];
                    }
                    // IPv6 records carry "ipv6".
                    if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                        $found[] = $record['ipv6'];
                    }
                }
            }
            // Return what was found, de-duplicated.
            return array_values(array_unique($found));
        }
        // Fallback path: IPv4 only.
        set_error_handler(static function (): bool {
            // Swallow the warning.
            return true;
        });
        try {
            // Ask the system resolver.
            $list = gethostbynamel($host);
        } finally {
            // Always restore the previous handler.
            restore_error_handler();
        }
        // False means no answer.
        if ($list === false) {
            return [];
        }
        // De-duplicate.
        return array_values(array_unique($list));
    }
}
