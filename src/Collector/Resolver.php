<?php
/**
 * Looks up the IP addresses of a host name (collector design section 0).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Name to address lookup. Tests use a fixed map instead of the real DNS.
 */
interface Resolver
{
    /**
     * @param string $host A host name.
     * @return list<string> Every A (IPv4) and AAAA (IPv6) address found; empty when none.
     */
    public function addresses(string $host): array;
}
