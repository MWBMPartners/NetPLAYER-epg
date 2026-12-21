<?php
/**
 * Command-line collector (docs/COLLECTOR-DESIGN.md section 2; cron note in docs/COLLECTOR-CRON.md).
 *
 * Usage:
 *   php bin/collector.php run [--quiet] [--no-jitter]     one time-boxed worker run (this is what cron calls)
 *   php bin/collector.php status                          providers, queue and dead letters
 *   php bin/collector.php enqueue --source=CODE [--kind=fetch_day|discover|gap_scan] [--channel=CODE] [--day=YYYY-MM-DD] [--by=LABEL]
 *   php bin/collector.php replay --snapshot=ID            re-process a stored reply (no network)
 *   php bin/collector.php dead-letters list [--limit=N] [--after=ID]   failed jobs waiting for a person
 *   php bin/collector.php dead-letters requeue ID [--by=LABEL]         put a failed job back in the queue
 *   php bin/collector.php dead-letters discard ID [--by=LABEL]         close a failed job, queue nothing
 * Options for every command: --config=PATH (default config/collector.php), --db-config=PATH (default config/database.php).
 *
 * Exit codes: 0 fine (a busy lock is fine), 1 ran but needs attention, 2 bad command line, 3 refused to start
 * (settings missing or still the examples, register unreadable, database unreachable).
 * It never prints a secret, a reply body or an exception message; only counts, short codes and class names.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

use NetPlayerEpg\Collector\CollectorArguments;
use NetPlayerEpg\Collector\CollectorCommand;
use NetPlayerEpg\Collector\CollectorFactory;
use NetPlayerEpg\Database\GatewayFactory;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php'; // Composer autoloader

$startedAtMs = (int) floor(microtime(true) * 1000); // the run's time box counts from here
$root = dirname(__DIR__); // repository root
$words = []; // command-line words after the script name
if (isset($_SERVER['argv']) && is_array($_SERVER['argv'])) {
    foreach (array_slice($_SERVER['argv'], 1) as $word) {
        if (is_string($word)) {
            $words[] = $word;
        }
    }
}
try {
    $arguments = CollectorArguments::parse($words);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\nUsage: php bin/collector.php run|status|enqueue|replay|dead-letters (see the top of this file).\n");
    exit(CollectorCommand::EXIT_USAGE);
}
// A run must end in about a minute even if something hangs (design: 70 seconds).
set_time_limit(70);
$collectorConfig = $root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'collector.php'; // default settings file
$databaseConfig = $root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php'; // default database file
if ($arguments->option('config') !== null) {
    $collectorConfig = (string) $arguments->option('config');
}
if ($arguments->option('db-config') !== null) {
    $databaseConfig = (string) $arguments->option('db-config');
}
$gateway = null; // the database, closed at the end
try {
    if (!is_file($collectorConfig) || !is_file($databaseConfig)) {
        fwrite(STDERR, "Settings file not found. Copy config/collector.example.php to config/collector.php and config/database.example.php to config/database.php, then fill them in.\n");
        exit(CollectorCommand::EXIT_REFUSED);
    }
    $collector = require $collectorConfig; // the collector settings array
    $database = require $databaseConfig; // the database settings array
    if (!is_array($collector) || !is_array($database)) {
        fwrite(STDERR, "Each settings file must return an array.\n");
        exit(CollectorCommand::EXIT_REFUSED);
    }
    unset($database['migrate']); // the migration account is for bin/migrate.php only
    $gateway = GatewayFactory::fromConfig($database);
    $jitter = null; // default start-up wait
    if ($arguments->flag('no-jitter')) {
        $jitter = 0;
    }
    $services = (new CollectorFactory($gateway, $collector, $root, null, null, null, null, null, null, null, null, null, $jitter))->build();
} catch (Throwable $e) {
    // Class name only: a message from a database or settings error could quote values.
    fwrite(STDERR, 'The collector could not start: ' . get_class($e) . "\n");
    if ($gateway !== null) {
        $gateway->close();
    }
    exit(CollectorCommand::EXIT_REFUSED);
}
$exit = (new CollectorCommand($services, STDOUT))->execute($arguments);
$gateway->close();
exit($exit);
