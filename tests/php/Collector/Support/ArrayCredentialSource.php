<?php
/**
 * A credential source with a fixed array of made-up secrets.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector\Support;

use NetPlayerEpg\Collector\CredentialSource;

/**
 * Test credential source.
 */
final class ArrayCredentialSource implements CredentialSource
{
    /**
     * @param array<string,string> $values Secret values by credential name.
     */
    public function __construct(private readonly array $values) // fixed secrets
    {
    }

    /**
     * @param string $name Credential name.
     * @return string|null The value, or null when unknown.
     */
    public function get(string $name): ?string
    {
        // Unknown names have no value.
        if (!isset($this->values[$name])) {
            return null;
        }
        // The stored value.
        return $this->values[$name];
    }

    /**
     * @return list<string> Every secret value in the array.
     */
    public function knownSecretValues(): array
    {
        return array_values($this->values);
    }
}
