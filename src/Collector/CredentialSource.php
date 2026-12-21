<?php
/**
 * Hands out stored credentials by name (collector design section 0).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Looks up a secret by its name. The real source arrives with the secrets store (#22, #61);
 * tests use a fixed array. A credential value must never be logged (threat model T5).
 */
interface CredentialSource
{
    /**
     * @param string $name The credential's name, for example "provider_api_key".
     * @return string|null The secret value, or null when there is no such credential.
     */
    public function get(string $name): ?string;
}
