<?php
/**
 * Tests for MigrationChecker (the logic behind bin/check-migrations.php). No database needed.
 *
 * Uses throw-away folders in the system temp folder and, for the --base check, a throw-away git repository.
 * PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Database\Migration;

use NetPlayerEpg\Database\Migration\MigrationChecker;
use PHPUnit\Framework\TestCase;

/**
 * Pairs, names, headers, banned statements and unchanged history.
 */
final class MigrationCheckerTest extends TestCase
{
    /** @var string Folder this test created. */
    private string $root;

    /** Make an empty folder with an sqlite and a mysql sub-folder. */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/npe-checker-' . bin2hex(random_bytes(6)); // made-up unique name
        mkdir($this->root . '/migrations/sqlite', 0700, true);
        mkdir($this->root . '/migrations/mysql', 0700, true);
    }

    /** Remove the folder this test made. */
    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    /** @param string $folder Folder to delete with everything in it. */
    private function removeTree(string $folder): void
    {
        foreach (scandir($folder) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $folder . '/' . $entry;
            if (is_dir($path)) {
                $this->removeTree($path);
            } else {
                unlink($path);
            }
        }
        rmdir($folder);
    }

    /**
     * @param string $engine Engine folder.
     * @param string $name   File name.
     * @param string $body   SQL after the header.
     * @param bool   $header Whether to write the B1 header.
     */
    private function write(string $engine, string $name, string $body, bool $header = true): void
    {
        $text = $body . "\n";
        if ($header) {
            $text = "-- Purpose: test file.\n-- " . MigrationChecker::COPYRIGHT . "\n\n" . $text;
        }
        file_put_contents($this->root . '/migrations/' . $engine . '/' . $name, $text);
    }

    /** Write a full valid pair in both engine folders. */
    private function writeGoodPair(): void
    {
        foreach (['sqlite', 'mysql'] as $engine) {
            $this->write($engine, '0001_make_things.up.sql', 'CREATE TABLE `things` (`id` INT);');
            $this->write($engine, '0001_make_things.down.sql', 'DROP TABLE `things`;');
        }
    }

    /** @return list<string> Problems from checking the folder. */
    private function problems(): array
    {
        return (new MigrationChecker())->check($this->root . '/migrations');
    }

    /** A clean set has no problems. */
    public function testCleanSet(): void
    {
        $this->writeGoodPair();
        self::assertSame([], $this->problems());
    }

    /** A lone up file and a name missing from the other engine are both reported. */
    public function testPairsAndCrossEngineNames(): void
    {
        $this->writeGoodPair();
        unlink($this->root . '/migrations/mysql/0001_make_things.down.sql');
        $text = implode("\n", $this->problems());
        self::assertStringContainsString('mysql/0001_make_things.up.sql: missing partner', $text);
        self::assertStringContainsString('mysql: missing 0001_make_things.down.sql', $text);
    }

    /** A bad file name and a missing header are reported. */
    public function testNamesAndHeaders(): void
    {
        $this->writeGoodPair();
        $this->write('sqlite', 'Bad Name.sql', 'SELECT 1;');
        $this->write('sqlite', '0002_no_header.up.sql', 'SELECT 1;', false);
        $text = implode("\n", $this->problems());
        self::assertStringContainsString('Bad Name.sql: bad file name', $text);
        self::assertStringContainsString('0002_no_header.up.sql: needs a B1 header', $text);
    }

    /** Each banned statement is caught, but a comment may mention it. */
    public function testBannedStatements(): void
    {
        $banned = [
            'trigger' => 'CREATE TRIGGER t BEFORE INSERT ON x FOR EACH ROW SET NEW.a = 1;',
            'procedure or function' => 'create procedure p() begin end;',
            'view' => 'CREATE VIEW v AS SELECT 1;',
            'DELIMITER' => 'DELIMITER //',
            'USE' => 'USE other_db;',
            'GRANT' => 'GRANT ALL ON x TO y;',
            'DROP DATABASE' => 'DROP DATABASE x;',
        ];
        $this->writeGoodPair();
        $this->write('sqlite', '0001_make_things.up.sql', "-- A comment about CREATE TRIGGER is fine.\n/* GRANT in a block comment is fine */\nSELECT 1;");
        self::assertSame([], $this->problems());
        foreach ($banned as $label => $statement) {
            $this->write('sqlite', '0001_make_things.up.sql', $statement);
            self::assertStringContainsString('banned statement (' . $label . ')', implode("\n", $this->problems()), $label);
        }
    }

    /** With a base ref, a changed or removed file that exists there is reported; a new file is not. */
    public function testBaseRefDetectsChangedAndRemovedFiles(): void
    {
        $this->writeGoodPair();
        $git = 'git -C ' . escapeshellarg($this->root) . ' ';
        exec($git . 'init -q 2>&1', $out, $status);
        if ($status !== 0) {
            self::markTestSkipped('git is not available.');
        }
        exec($git . 'add -A 2>&1 && ' . $git . '-c user.name=test -c user.email=test@example.invalid commit -q -m base 2>&1', $out, $status);
        self::assertSame(0, $status);
        exec($git . 'rev-parse HEAD', $head);
        $checker = new MigrationChecker();
        $this->write('sqlite', '0002_new_one.up.sql', 'SELECT 1;'); // new files are allowed
        self::assertSame([], $checker->checkAgainstBase($this->root . '/migrations', $head[0]));
        $this->write('sqlite', '0001_make_things.up.sql', 'CREATE TABLE `things` (`id` BIGINT);'); // edited
        unlink($this->root . '/migrations/mysql/0001_make_things.down.sql'); // removed
        $text = implode("\n", $checker->checkAgainstBase($this->root . '/migrations', $head[0]));
        self::assertStringContainsString('sqlite/0001_make_things.up.sql: exists on', $text);
        self::assertStringContainsString('has been changed', $text);
        self::assertStringContainsString('mysql/0001_make_things.down.sql: exists on', $text);
        self::assertStringContainsString('has been removed', $text);
        self::assertNotSame([], $checker->checkAgainstBase($this->root . '/migrations', 'no-such-ref'));
    }
}
