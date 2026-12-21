<?php
/**
 * Command-line migration tool (docs/DATABASE-DESIGN.md section 3).
 *
 * Usage:
 *   php bin/migrate.php status                 list every migration and where it stands
 *   php bin/migrate.php up                     apply pending migrations, then verify the structure
 *   php bin/migrate.php verify                 compare the real structure with _sql/schema/schema.json
 *   php bin/migrate.php down --to=NNNN         undo migrations newer than NNNN (never automatic; see B13)
 * Option: --config=PATH   use another config file than config/database.php.
 *
 * Config file (config/database.php, never committed; copy config/database.example.php): a PHP file that
 * returns an array.
 *   'engine'   => 'mysql' or 'sqlite'
 *   SQLite:    'path' (file under storage/database/), optional 'busy_timeout_ms'
 *   MySQL:     'host', 'user', 'password', 'database', optional 'port' (default 3306), 'tls' (bool), 'tls_ca' (file)
 *   'migrate'  => optional array of settings that replace the ones above for this tool only, so a separate account
 *                 with ALTER and DROP rights can run migrations while the web app's account cannot (threat T4).
 * Values are never printed. Exit code 0 = fine, 1 = a stop or a difference, 2 = bad usage.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

use NetPlayerEpg\Database\Exception\DatabaseException;
use NetPlayerEpg\Database\GatewayFactory;
use NetPlayerEpg\Database\Migration\MigrationException;
use NetPlayerEpg\Database\Migration\MigrationRunner;
use NetPlayerEpg\Database\SystemClock;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php'; // Composer autoloader

$root = dirname(__DIR__); // repository root
$command = ''; // status, up, verify or down
$to = null; // down target
$configPath = $root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php'; // default config
$arguments = []; // command-line words after the script name
if (isset($_SERVER['argv']) && is_array($_SERVER['argv'])) {
    foreach (array_slice($_SERVER['argv'], 1) as $word) {
        if (is_string($word)) {
            $arguments[] = $word;
        }
    }
}
foreach ($arguments as $argument) {
    if (str_starts_with($argument, '--to=')) {
        $to = substr($argument, 5); // target number as text
    } elseif (str_starts_with($argument, '--config=')) {
        $configPath = substr($argument, 9); // other config file
    } elseif ($command === '') {
        $command = $argument; // first plain word is the command
    } else {
        fwrite(STDERR, "Unexpected argument.\n");
        exit(2);
    }
}
if (!in_array($command, ['status', 'up', 'verify', 'down'], true)) {
    fwrite(STDERR, "Usage: php bin/migrate.php status|up|verify|down --to=NNNN\n");
    exit(2);
}
if ($command === 'down' && ($to === null || preg_match('/^\d{1,4}$/', $to) !== 1)) {
    fwrite(STDERR, "down needs --to=NNNN (0 undoes everything).\n");
    exit(2);
}
if (!is_file($configPath)) {
    fwrite(STDERR, "Config file not found. Copy config/database.example.php to config/database.php and fill it in.\n");
    exit(2);
}
$config = require $configPath; // the settings array
if (!is_array($config)) {
    fwrite(STDERR, "The config file must return an array.\n");
    exit(2);
}
if (isset($config['migrate']) && is_array($config['migrate'])) {
    $config = array_replace($config, $config['migrate']); // the migration account's settings win
}
unset($config['migrate']); // not a driver setting
$schemaText = file_get_contents($root . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'schema.json'); // the structure the files must produce
$schema = [];
if ($schemaText !== false) {
    $decoded = json_decode($schemaText, true);
    if (is_array($decoded)) {
        $schema = $decoded;
    }
}
try {
    $clock = new SystemClock();
    $gateway = GatewayFactory::fromConfig($config, null, null, $clock); // connects
    $runner = new MigrationRunner($gateway, $clock, $root . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'migrations', $root . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR . 'migrate.lock', $schema);
    $problems = []; // structure differences to report
    if ($command === 'status') {
        foreach ($runner->status() as $row) {
            $note = '';
            if (!$row->checksumOk) {
                $note = '  CHECKSUM MISMATCH';
            }
            echo str_pad((string) $row->version, 4, '0', STR_PAD_LEFT) . '  ' . str_pad($row->state, 12) . '  ' . $row->name . $note . "\n";
        }
    } elseif ($command === 'up') {
        $result = $runner->up();
        echo count($result->applied) . " migration(s) applied.\n";
        $problems = $result->problems;
    } elseif ($command === 'verify') {
        $problems = $runner->verify();
    } else {
        $undone = $runner->down((int) $to);
        echo count($undone) . " migration(s) undone.\n";
    }
    $gateway->close();
    if ($problems !== []) {
        foreach ($problems as $problem) {
            echo 'DIFFERENCE: ' . $problem . "\n";
        }
        exit(1);
    }
    if ($command === 'up' || $command === 'verify') {
        echo "Structure matches schema.json.\n";
    }
} catch (MigrationException $e) {
    fwrite(STDERR, 'STOPPED (' . $e->reason() . '): ' . $e->getMessage() . "\n");
    exit(1);
} catch (DatabaseException $e) {
    fwrite(STDERR, 'DATABASE ERROR: ' . $e->getMessage() . "\n"); // holds SQL text, never values
    exit(1);
}
