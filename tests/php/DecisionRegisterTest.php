<?php
/**
 * Tests for the decision-register check script.
 *
 * Runs bin/check-decisions.php against the real register (must pass) and against a
 * temporary copy with one record removed (must fail), proving the check can fail.
 * PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Exercises the register check as a user of the repository would run it.
 */
final class DecisionRegisterTest extends TestCase
{
    /**
     * Run the checker from a given repository root and return its exit code and output.
     *
     * @param string $root Directory that holds bin/check-decisions.php.
     * @return array{0:int,1:string} Exit code and combined output.
     */
    private function runChecker(string $root): array
    {
        $output = []; // Lines the script prints
        $code = 0; // Exit code of the script
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'check-decisions.php') . ' 2>&1', $output, $code); // Run it (https://www.php.net/manual/en/function.exec.php)
        return [$code, implode("\n", $output)]; // Hand back both
    }

    /**
     * The real register passes.
     */
    public function testRealRegisterPasses(): void
    {
        [$code, $text] = $this->runChecker(dirname(__DIR__, 2)); // Repository root is two levels up
        $this->assertSame(0, $code, $text); // Exit code 0 means every check passed
    }

    /**
     * A register with a record missing fails (the register is append-only).
     */
    public function testMissingRecordFails(): void
    {
        $root = dirname(__DIR__, 2); // Real repository root
        $temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'epg-reg-' . bin2hex(random_bytes(6)); // Unique scratch folder
        mkdir($temp . DIRECTORY_SEPARATOR . 'bin', 0700, true); // Create bin/
        mkdir($temp . DIRECTORY_SEPARATOR . 'docs', 0700, true); // Create docs/
        copy($root . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'check-decisions.php', $temp . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'check-decisions.php'); // Copy the script
        $source = $root . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'decisions'; // Real register
        $target = $temp . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'decisions'; // Scratch copy
        mkdir($target, 0700, true); // Create the copy folder
        $files = glob($source . DIRECTORY_SEPARATOR . '*.md'); // Every register file
        $this->assertNotFalse($files); // glob failed otherwise
        foreach ($files as $file) { // Copy all except D-005
            if (strpos(basename($file), 'D-005-') === 0) { // Skip one record
                continue;
            }
            copy($file, $target . DIRECTORY_SEPARATOR . basename($file)); // Copy the rest
        }
        [$code] = $this->runChecker($temp); // Run against the damaged copy
        $this->assertSame(1, $code); // Must fail
        array_map('unlink', glob($target . DIRECTORY_SEPARATOR . '*.md') ?: []); // Clean up files
        rmdir($target); // Remove folders
        rmdir($temp . DIRECTORY_SEPARATOR . 'docs');
        unlink($temp . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'check-decisions.php');
        rmdir($temp . DIRECTORY_SEPARATOR . 'bin');
        rmdir($temp);
    }
}
