<?php
/**
 * Checks the shape of the source register (collector design, build step 2).
 *
 * Reads config/sources/register.json, or the file named as the first argument, and checks it
 * with SourceRegisterChecker. It also checks that every docs/sources/*.md file has exactly one
 * entry, and that every entry points at a file that exists. It makes no network call.
 * Exit code 0 means well formed; 1 means at least one problem (every problem is printed).
 *
 * Usage: php bin/check-source-register.php [path/to/register.json]
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1); // Reject silent type juggling

use NetPlayerEpg\Collector\SourceRegisterChecker;

// The project root, one folder above bin/.
$root = dirname(__DIR__);
// Composer's autoloader, so the checker class can be found.
require $root . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

// The register file: the first argument when given, otherwise the standard one.
$registerPath = $root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'sources' . DIRECTORY_SEPARATOR . 'register.json';
// Use the path given on the command line instead, when there is one.
if (isset($argv[1]) === true) {
    $registerPath = $argv[1];
}
// Read the file; a missing or unreadable file is a failure.
$json = @file_get_contents($registerPath);
if ($json === false) {
    fwrite(STDERR, 'FAIL: cannot read ' . $registerPath . "\n");
    exit(1);
}
// Decode the JSON; bad JSON is a failure, reported as a message rather than a stack trace.
try {
    $register = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $error) {
    fwrite(STDERR, 'FAIL: the register is not valid JSON: ' . $error->getMessage() . "\n");
    exit(1);
}
// The Markdown files in docs/sources/, without README.md, as file names.
$docFiles = [];
// Each matching path.
foreach (glob($root . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'sources' . DIRECTORY_SEPARATOR . '*.md') ?: [] as $path) {
    // Skip the index file.
    if (basename($path) !== 'README.md') {
        $docFiles[] = basename($path);
    }
}
// Run the checks.
$checker = new SourceRegisterChecker();
$problems = $checker->check($register, $docFiles);
// Print every problem.
if ($problems !== []) {
    foreach ($problems as $problem) {
        echo 'FAIL: ' . $problem . "\n";
    }
    exit(1);
}
// Count the entries for the summary line.
$count = is_array($register) === true && isset($register['sources']) === true ? count($register['sources']) : 0;
echo 'OK: ' . (string) $count . " source(s) checked, all well formed.\n";
exit(0);
