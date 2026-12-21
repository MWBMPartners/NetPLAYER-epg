<?php
/**
 * Static check of the migration files (docs/DATABASE-DESIGN.md section 3; CI step 2).
 *
 * Usage: php bin/check-migrations.php [--dir=_sql/migrations] [--base=<git ref>]
 * Checks: up/down pairs present; the same names in every engine folder; a B1 header with the copyright line;
 * no triggers, procedures, functions, views, DELIMITER, USE, GRANT or DROP DATABASE. With --base=REF it also
 * fails when a migration file that exists on REF has been changed or removed (B13).
 * Exit code 0 = clean, 1 = problems, 2 = bad usage.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

use NetPlayerEpg\Database\Migration\MigrationChecker;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php'; // Composer autoloader

$directory = dirname(__DIR__) . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'migrations'; // default folder
$base = null; // git ref to compare with
$arguments = []; // command-line words after the script name
if (isset($_SERVER['argv']) && is_array($_SERVER['argv'])) {
    foreach (array_slice($_SERVER['argv'], 1) as $word) {
        if (is_string($word)) {
            $arguments[] = $word;
        }
    }
}
foreach ($arguments as $argument) {
    if (str_starts_with($argument, '--dir=')) {
        $directory = substr($argument, 6);
    } elseif (str_starts_with($argument, '--base=')) {
        $base = substr($argument, 7);
    } else {
        fwrite(STDERR, "Usage: php bin/check-migrations.php [--dir=PATH] [--base=GIT_REF]\n");
        exit(2);
    }
}
if (!is_dir($directory)) {
    fwrite(STDERR, "Migration folder not found.\n");
    exit(2);
}
$checker = new MigrationChecker();
$problems = $checker->check($directory); // files on disk
if ($base !== null) {
    $problems = array_merge($problems, $checker->checkAgainstBase($directory, $base)); // history
}
foreach ($problems as $problem) {
    echo 'FAIL: ' . $problem . "\n";
}
if ($problems !== []) {
    exit(1);
}
echo "Migration files are fine.\n";
