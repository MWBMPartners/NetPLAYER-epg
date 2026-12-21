<?php
/**
 * Looks up CNAME and SRV records (collector design section 0).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Used by the RadioDNS provider. Tests use fixed maps instead of the real DNS.
 */
interface DnsLookup
{
    /**
     * @param string $name A DNS name.
     * @return string|null The CNAME target (lower case, no trailing dot), or null when there is none.
     */
    public function cname(string $name): ?string;

    /**
     * @param string $name A DNS name such as "_radioepg._tcp.example.invalid".
     * @return list<array{host:string,port:int}> SRV targets, best priority first.
     */
    public function srv(string $name): array;
}
