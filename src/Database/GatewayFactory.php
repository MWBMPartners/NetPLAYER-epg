<?php
/**
 * Creates a DatabaseGateway from the settings in config/database.php.
 *
 * Drivers are not built yet (M2 steps 3 and 4): after validation this throws a LogicException.
 * Error messages never contain configuration values (docs/SECRETS.md).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database;

use LogicException;
use NetPlayerEpg\Database\Exception\ConnectionException;

/**
 * Entry point for obtaining a gateway.
 */
final class GatewayFactory
{
    /**
     * @param array<mixed>         $config          Settings; needs an "engine" of mysql or sqlite.
     * @param callable|null        $extensionLoaded Test hook: fn(string $name): bool; defaults to extension_loaded.
     * @return DatabaseGateway
     * @throws ConnectionException When the engine is unknown or its PHP extension is missing.
     * @throws LogicException      Always, for a valid config, until the drivers exist.
     */
    public static function fromConfig(array $config, ?callable $extensionLoaded = null): DatabaseGateway
    {
        // The engine setting must exist and be text.
        if (!isset($config['engine']) || !is_string($config['engine'])) {
            throw new ConnectionException('Database config needs an engine setting.'); // no values echoed
        }
        $engine = Engine::tryFrom($config['engine']); // null when unknown
        if ($engine === null) {
            throw new ConnectionException('Unknown database engine; use mysql or sqlite.'); // value not echoed
        }
        // Each engine needs its PHP extension (no PDO anywhere, B8).
        $extension = 'sqlite3'; // default for SQLite
        if ($engine === Engine::MySql) {
            $extension = 'mysqli'; // MySQL and MariaDB use mysqli
        }
        // Use the real check unless a test supplied one. Docs: https://www.php.net/manual/en/function.extension-loaded.php
        if ($extensionLoaded === null) {
            $loaded = extension_loaded($extension);
        } else {
            $loaded = (bool) $extensionLoaded($extension);
        }
        if (!$loaded) {
            throw new ConnectionException('PHP extension ' . $extension . ' is not loaded.'); // only the extension name
        }
        // Validation passed but no driver exists yet.
        throw new LogicException('driver not built yet');
    }
}
