<?php
/**
 * One request a caller wants SafeHttpClient to make (collector design section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;

/**
 * Immutable GET request description. Credentials are named, never held: the value is fetched from a
 * CredentialSource only at the moment of sending, and only for hosts that may receive it.
 */
final readonly class OutboundRequest
{
    /**
     * @param string $url The first URL to fetch (checked on every hop by SafeHttpClient).
     * @param array<string,string> $headers Extra headers such as Accept or If-None-Match, name => value.
     * @param array<string,string> $credentialHeaders Header name => credential name, filled in at send time.
     * @param list<string> $expectedTypes Content types the caller expects (used by the caller, not by this client).
     * @param int|null $maxBytes A lower body cap than the policy's, or null to use the policy's.
     * @throws InvalidArgumentException When a value cannot be used.
     */
    public function __construct(
        public string $url, // first URL
        public array $headers = [], // plain headers
        public array $credentialHeaders = [], // header => credential name
        public array $expectedTypes = [], // expected content types
        public ?int $maxBytes = null // optional lower body cap
    ) {
        // A URL is needed.
        if ($url === '') {
            throw new InvalidArgumentException('The request URL must not be empty.');
        }
        // A cap, when given, must be positive.
        if ($maxBytes !== null && $maxBytes < 1) {
            throw new InvalidArgumentException('The body cap must be positive.');
        }
        // Credential names must be non-empty text.
        foreach ($credentialHeaders as $credentialName) {
            // Empty names cannot be looked up.
            if ($credentialName === '') {
                throw new InvalidArgumentException('A credential name must not be empty.');
            }
        }
    }
}
