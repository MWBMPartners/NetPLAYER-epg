<?php
/**
 * The real DNS lookup of CNAME and SRV records.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Uses dns_get_record() (https://www.php.net/dns_get_record).
 */
final class SystemDnsLookup implements DnsLookup
{
    /**
     * @param string $name A DNS name.
     * @return string|null The CNAME target in lower case without a trailing dot, or null.
     */
    public function cname(string $name): ?string
    {
        // Fetch CNAME records.
        foreach ($this->records($name, DNS_CNAME) as $record) {
            // The target is in "target".
            if (isset($record['target']) && is_string($record['target']) && $record['target'] !== '') {
                // Normalise: lower case, no trailing dot.
                return rtrim(strtolower($record['target']), '.');
            }
        }
        // None found.
        return null;
    }

    /**
     * @param string $name A DNS name.
     * @return list<array{host:string,port:int}> SRV targets, lowest priority number first, then highest weight.
     */
    public function srv(string $name): array
    {
        // Collect sortable rows.
        $rows = [];
        // Fetch SRV records.
        foreach ($this->records($name, DNS_SRV) as $record) {
            // A usable record has a target and a port.
            if (!isset($record['target'], $record['port']) || !is_string($record['target']) || !is_int($record['port'])) {
                continue;
            }
            // Priority and weight default to 0 when missing.
            $pri = 0;
            if (isset($record['pri']) && is_int($record['pri'])) {
                $pri = $record['pri'];
            }
            $weight = 0;
            if (isset($record['weight']) && is_int($record['weight'])) {
                $weight = $record['weight'];
            }
            // Keep the row.
            $rows[] = ['pri' => $pri, 'weight' => $weight, 'host' => rtrim(strtolower($record['target']), '.'), 'port' => $record['port']];
        }
        // Lowest priority first, then highest weight.
        usort($rows, static function (array $a, array $b): int {
            // Compare priority, then weight (reversed).
            if ($a['pri'] !== $b['pri']) {
                return $a['pri'] <=> $b['pri'];
            }
            return $b['weight'] <=> $a['weight'];
        });
        // Strip the sort keys.
        $result = [];
        foreach ($rows as $row) {
            $result[] = ['host' => $row['host'], 'port' => $row['port']];
        }
        // Done.
        return $result;
    }

    /**
     * @param string $name The DNS name.
     * @param int $type A DNS_* constant.
     * @return list<array<string,mixed>> The records, or none when the lookup fails or is disabled.
     */
    private function records(string $name, int $type): array
    {
        // A host may disable the function.
        if (!function_exists('dns_get_record')) {
            return [];
        }
        // Turn warnings into "no records".
        set_error_handler(static function (): bool {
            // Swallow the warning.
            return true;
        });
        try {
            // Ask the resolver.
            $records = dns_get_record($name, $type);
        } finally {
            // Always restore the previous handler.
            restore_error_handler();
        }
        // False means failure.
        if (!is_array($records)) {
            return [];
        }
        // Keep only array rows.
        $clean = [];
        foreach ($records as $record) {
            // Each record is an array already; re-index to a list.
            $clean[] = $record;
        }
        // Done.
        return $clean;
    }
}
