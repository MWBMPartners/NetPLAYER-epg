<?php
/**
 * Command-line legacy importer (docs/DATABASE-DESIGN.md section 4, step 11; issue #28; D-009, D-021).
 *
 * Usage:
 *   php bin/import-legacy.php --file=_sql/_legacy/exports/NAME.sql [--dry-run] [--config=PATH] [--storage=PATH]
 *
 * --file     The HeidiSQL / mysqldump file to read. It must sit inside _sql/_legacy/ (anything else is refused).
 * --dry-run  Do everything inside a transaction that is rolled back and write no files; print what a real run would do.
 * --config   Another database settings file than config/database.php (see bin/migrate.php for its shape).
 * --storage  The folder that holds logos/ (default: storage/ in the repository).
 *
 * Only the allowed tables are read (users, licences, orders and logs never are). The import creates what is missing and
 * never overwrites or deletes, so running it twice changes nothing. The report shows counts only, never row data.
 * Exit code 0 = fine, 1 = the import stopped, 2 = bad usage.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

use NetPlayerEpg\Database\GatewayFactory;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\SettingsRepository;
use NetPlayerEpg\Database\SourceRepository;
use NetPlayerEpg\Database\SystemClock;
use NetPlayerEpg\Epg\AiringRepository;
use NetPlayerEpg\Epg\ChannelPriorityRepository;
use NetPlayerEpg\Epg\ChannelRepository;
use NetPlayerEpg\Epg\ChannelSourceMapRepository;
use NetPlayerEpg\Epg\FieldCatalog;
use NetPlayerEpg\Epg\MergeEngine;
use NetPlayerEpg\Epg\ResolvedAiringRepository;
use NetPlayerEpg\Epg\SourceOrder;
use NetPlayerEpg\Legacy\LegacyImportException;
use NetPlayerEpg\Legacy\LegacyImporter;
use NetPlayerEpg\Legacy\LegacyLogoStore;
use NetPlayerEpg\Legacy\SqlDumpReader;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php'; // Composer autoloader

$root = dirname(__DIR__); // repository root
$file = null; // the dump to read
$dryRun = false; // true = roll back at the end
$configPath = $root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php'; // default config
$storage = $root . DIRECTORY_SEPARATOR . 'storage'; // holds logos/
$arguments = []; // command-line words after the script name
if (isset($_SERVER['argv']) && is_array($_SERVER['argv'])) {
    foreach (array_slice($_SERVER['argv'], 1) as $word) {
        if (is_string($word)) {
            $arguments[] = $word;
        }
    }
}
foreach ($arguments as $argument) {
    if (str_starts_with($argument, '--file=')) {
        $file = substr($argument, 7);
    } elseif ($argument === '--dry-run') {
        $dryRun = true;
    } elseif (str_starts_with($argument, '--config=')) {
        $configPath = substr($argument, 9);
    } elseif (str_starts_with($argument, '--storage=')) {
        $storage = substr($argument, 10);
    } else {
        fwrite(STDERR, "Unexpected argument.\n");
        exit(2);
    }
}
if ($file === null || $file === '') {
    fwrite(STDERR, "Usage: php bin/import-legacy.php --file=_sql/_legacy/exports/NAME.sql [--dry-run] [--config=PATH] [--storage=PATH]\n");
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
unset($config['migrate']); // the importer uses the normal account
$schemaText = file_get_contents($root . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'schema.json');
$schema = [];
if ($schemaText !== false) {
    $decoded = json_decode($schemaText, true);
    if (is_array($decoded)) {
        $schema = $decoded;
    }
}
try {
    // The reader refuses a file outside _sql/_legacy/ before anything else happens.
    $reader = new SqlDumpReader($file, $root . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . '_legacy');
    $clock = new SystemClock();
    $gateway = GatewayFactory::fromConfig($config, null, new SchemaCatalog($schema), $clock);
    $fields = new FieldCatalog();
    $sources = new SourceRepository($gateway);
    $airings = new AiringRepository($gateway, $clock, $fields);
    $order = new SourceOrder($sources, new ChannelPriorityRepository($gateway, $clock, $fields), new ChannelSourceMapRepository($gateway, $clock), $fields);
    $engine = new MergeEngine($gateway, $clock, $airings, new ResolvedAiringRepository($gateway, $clock), $order, $sources, new SettingsRepository($gateway, $clock), $fields);
    $importer = new LegacyImporter(
        $gateway,
        $clock,
        $sources,
        new ChannelRepository($gateway, $clock),
        new ChannelSourceMapRepository($gateway, $clock),
        $airings,
        $engine,
        $fields,
        new LegacyLogoStore($gateway, $clock, $storage),
    );
    $report = $importer->run($reader, $dryRun);
    $gateway->close();
    foreach ($report->lines() as $line) {
        echo $line . "\n";
    }
} catch (LegacyImportException $e) {
    fwrite(STDERR, 'Import stopped: ' . $e->getMessage() . "\n"); // messages never hold row data
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Import stopped: ' . get_class($e) . "\n"); // class only: be safe about what a library might put in a message
    exit(1);
}
