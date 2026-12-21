<?php
/**
 * The fixed list of provider adapters (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;

/**
 * Code => adapter, built once in code (the collector factory). Jobs carry only source ids (threat model T6), so
 * nothing from a job or the database ever chooses a class by name.
 */
final class ProviderRegistry
{
    /** @var array<string,Provider> */
    private array $providers = [];

    /**
     * @param list<Provider> $providers Every adapter, each with a distinct code.
     * @throws InvalidArgumentException When a code is badly formed or used twice.
     */
    public function __construct(array $providers)
    {
        foreach ($providers as $provider) {
            $code = $provider->code(); // the adapter's own code
            // Same shape as register codes: lower-case, digits and hyphens.
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,99}$/D', $code) !== 1) {
                throw new InvalidArgumentException('A provider code must be lower-case letters, digits and hyphens.');
            }
            if (array_key_exists($code, $this->providers)) {
                throw new InvalidArgumentException('Two providers share one code: ' . $code);
            }
            $this->providers[$code] = $provider;
        }
    }

    /**
     * @param string $code A provider code.
     * @return bool True when it is registered.
     */
    public function has(string $code): bool
    {
        return array_key_exists($code, $this->providers);
    }

    /**
     * @param string $code A provider code.
     * @return Provider The adapter.
     * @throws UnknownProvider When the code is not registered.
     */
    public function get(string $code): Provider
    {
        if (!array_key_exists($code, $this->providers)) {
            throw new UnknownProvider('No provider is registered for that code.');
        }
        return $this->providers[$code];
    }

    /**
     * @return list<string> Every registered code, sorted.
     */
    public function codes(): array
    {
        $codes = array_map('strval', array_keys($this->providers)); // PHP turns numeric keys into ints
        sort($codes);
        return $codes;
    }
}
