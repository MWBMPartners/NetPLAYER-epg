<?php
/**
 * One request a provider wants made for a day or for discovery (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;

/**
 * Plain description of a request. It holds no secret: credential headers carry the NAME of a credential, and the
 * fetcher looks the value up and sends it only to the hosts allowed to receive it.
 */
final readonly class FetchStep
{
    /**
     * @param string               $name              Short key for this step, unique within a plan (used to find its body).
     * @param string               $url               The address to fetch.
     * @param array<string,string> $headers           Plain headers to send.
     * @param array<string,string> $credentialHeaders Header name => credential name (never the value).
     * @param list<string>         $expectedTypes     Content types the reply should have.
     * @param int|null             $maxBytes          Own size cap, never above the register cap, or null for the cap.
     * @throws InvalidArgumentException When the name is empty or the size cap is not positive.
     */
    public function __construct(
        public string $name, // step key
        public string $url, // address
        public array $headers = [], // plain headers
        public array $credentialHeaders = [], // header => credential name
        public array $expectedTypes = [], // content types
        public ?int $maxBytes = null // optional size cap
    ) {
        if ($name === '' || preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $name) !== 1) {
            throw new InvalidArgumentException('A step name must be 1 to 64 letters, digits, dots, dashes or underscores.');
        }
        if ($maxBytes !== null && $maxBytes < 1) {
            throw new InvalidArgumentException('A step size cap must be positive.');
        }
    }
}
