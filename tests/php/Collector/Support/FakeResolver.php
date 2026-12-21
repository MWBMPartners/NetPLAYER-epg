<?php
/**
 * A resolver with a fixed host-to-address map.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector\Support;

use NetPlayerEpg\Collector\Resolver;

/**
 * Test resolver.
 */
final class FakeResolver implements Resolver
{
    /**
     * @param array<string,list<string>> $map Addresses by host name.
     */
    public function __construct(private readonly array $map) // fixed answers
    {
    }

    /**
     * @param string $host A host name.
     * @return list<string> The mapped addresses, or none.
     */
    public function addresses(string $host): array
    {
        // Unknown hosts have no addresses.
        if (!isset($this->map[$host])) {
            return [];
        }
        // The mapped list.
        return $this->map[$host];
    }
}
