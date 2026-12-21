<?php
/**
 * A credential source that holds nothing (until the encrypted secrets store arrives, issues #22 and #61).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * The collector's default CredentialSource. Every lookup answers "no value", so a provider that needs a credential
 * cannot send one: that is the safe failure, and nothing secret is read from the environment or a file by accident.
 * docs/SECRETS.md says provider credentials will live in the encrypted `config/credentials.enc.json`.
 */
final class NoCredentials implements CredentialSource
{
    /**
     * @param string $name Credential name.
     * @return string|null Always null.
     */
    public function get(string $name): ?string
    {
        return null;
    }

    /**
     * @return list<string> Always empty: this source holds nothing.
     */
    public function knownSecretValues(): array
    {
        return [];
    }
}
