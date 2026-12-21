<?php
/**
 * Creates a DatabaseGateway from the settings in config/database.php.
 *
 * The sqlite engine builds Sqlite3Driver; the mysql engine builds MysqliDriver (MySQL and MariaDB).
 * Config keys for sqlite: path (file or ':memory:'), busy_timeout_ms (optional), schema_path (optional).
 * Error messages never contain configuration values (docs/SECRETS.md).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database;

use InvalidArgumentException;
use NetPlayerEpg\Database\Exception\ConnectionException;

/**
 * Entry point for obtaining a gateway.
 */
final class GatewayFactory
{
    /**
     * @param array<mixed>         $config          Settings; needs an "engine" of mysql or sqlite.
     * @param callable|null        $extensionLoaded Test hook: fn(string $name): bool; defaults to extension_loaded.
     * @param SchemaCatalog|null   $catalog         Name allowlist; defaults to _sql/schema/schema.json.
     * @param Clock|null           $clock           Time source; defaults to SystemClock.
     * @return DatabaseGateway
     * @throws ConnectionException When the engine is unknown, its PHP extension is missing or it cannot connect.
     */
    public static function fromConfig(
        array $config,
        ?callable $extensionLoaded = null,
        ?SchemaCatalog $catalog = null,
        ?Clock $clock = null,
    ): DatabaseGateway {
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
        // MySQL and MariaDB: build the mysqli driver (M2 step 4).
        if ($engine === Engine::MySql) {
            if ($catalog !== null) {
                return new MysqliDriver($config, $catalog); // caller-supplied allowlist
            }
            return MysqliDriver::fromConfig($config); // default schema.json
        }
        // SQLite: the file path is required and must be text.
        if (!isset($config['path']) || !is_string($config['path']) || $config['path'] === '') {
            throw new ConnectionException('SQLite config needs a path setting.'); // value not echoed
        }
        $busy = 5000; // default lock wait in milliseconds
        if (isset($config['busy_timeout_ms']) && is_int($config['busy_timeout_ms'])) {
            $busy = $config['busy_timeout_ms']; // override
        }
        // Load the allowlist unless one was supplied.
        if ($catalog === null) {
            $schemaPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'schema.json';
            if (isset($config['schema_path']) && is_string($config['schema_path'])) {
                $schemaPath = $config['schema_path']; // override
            }
            try {
                $catalog = SchemaCatalog::fromFile($schemaPath); // read and decode
            } catch (InvalidArgumentException) {
                throw new ConnectionException('The schema file cannot be loaded.'); // path not echoed
            }
        }
        if ($clock === null) {
            $clock = new SystemClock(); // real time
        }
        return new Sqlite3Driver($config['path'], $catalog, $clock, $busy);
    }
}
