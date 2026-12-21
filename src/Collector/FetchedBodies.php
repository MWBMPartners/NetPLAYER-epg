<?php
/**
 * The reply bodies of one plan, by step name (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;

/**
 * Immutable map from `FetchStep::name` to the reply body of that step. Adapters read bodies only through it.
 */
final readonly class FetchedBodies
{
    /**
     * @param array<string,string> $bodies Step name => body.
     */
    public function __construct(
        private array $bodies // bodies by step name
    ) {
    }

    /**
     * @param string $name A step name.
     * @return bool True when that step has a body.
     */
    public function has(string $name): bool
    {
        return array_key_exists($name, $this->bodies);
    }

    /**
     * @param string $name A step name.
     * @return string The body of that step.
     * @throws InvalidArgumentException When the step has no body.
     */
    public function get(string $name): string
    {
        if (!array_key_exists($name, $this->bodies)) {
            throw new InvalidArgumentException('No body was fetched for that step.');
        }
        return $this->bodies[$name];
    }

    /**
     * @return list<string> The step names that have a body, in the order given.
     */
    public function names(): array
    {
        return array_map('strval', array_keys($this->bodies));
    }
}
