<?php
/**
 * A CNAME and SRV lookup with fixed answers.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector\Support;

use NetPlayerEpg\Collector\DnsLookup;

/**
 * Test DNS lookup.
 */
final class FakeDnsLookup implements DnsLookup
{
    /**
     * @param array<string,string> $cnames CNAME target by name.
     * @param array<string,list<array{host:string,port:int}>> $srvs SRV targets by name.
     */
    public function __construct(
        private readonly array $cnames = [], // fixed CNAME answers
        private readonly array $srvs = [] // fixed SRV answers
    ) {
    }

    /**
     * @param string $name A DNS name.
     * @return string|null The mapped target, or null.
     */
    public function cname(string $name): ?string
    {
        // Unknown name: no CNAME.
        if (!isset($this->cnames[$name])) {
            return null;
        }
        // The mapped target.
        return $this->cnames[$name];
    }

    /**
     * @param string $name A DNS name.
     * @return list<array{host:string,port:int}> The mapped targets, or none.
     */
    public function srv(string $name): array
    {
        // Unknown name: no SRV.
        if (!isset($this->srvs[$name])) {
            return [];
        }
        // The mapped list.
        return $this->srvs[$name];
    }
}
