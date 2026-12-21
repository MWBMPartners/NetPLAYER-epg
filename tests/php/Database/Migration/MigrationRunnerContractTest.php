<?php
/**
 * Behaviour the migration runner must show on every engine (docs/DATABASE-DESIGN.md section 4, step 5).
 *
 * A subclass supplies an empty database. The fixture migrations in tests/fixtures/migrations/good/ create made-up
 * tables only (gadgets, gadget_notes). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Database\Migration;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Migration\MigrationException;
use NetPlayerEpg\Database\Migration\MigrationRunner;
use NetPlayerEpg\Database\Migration\MigrationStatusRow;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Tests\Database\FixedClock;
use PHPUnit\Framework\TestCase;

/**
 * Shared runner tests.
 */
abstract class MigrationRunnerContractTest extends TestCase
{
    /** The frozen time every ledger row gets. */
    protected const NOW = 1800000000;

    /** @var DatabaseGateway The database under test. */
    protected DatabaseGateway $gateway;

    /** @var string Temporary copy of the fixture migrations (changed freely by tests). */
    protected string $dir;

    /** @var array<mixed> The fixture schema.json, decoded. */
    protected array $schema;

    /**
     * @param SchemaCatalog $catalog Name allowlist for the ledger table.
     * @param Clock         $clock   Time source.
     * @return DatabaseGateway A connection to an empty database.
     */
    abstract protected function createGateway(SchemaCatalog $catalog, Clock $clock): DatabaseGateway;

    /**
     * Remove every table the tests can leave behind.
     *
     * @param DatabaseGateway $gateway Connection to drop them through.
     */
    abstract protected function dropEverything(DatabaseGateway $gateway): void;

    /**
     * @param string $table A table name.
     * @return bool True when the table exists.
     */
    abstract protected function tableExists(string $table): bool;

    /** Copy the fixtures to a temporary folder and open an empty database. */
    protected function setUp(): void
    {
        $fixtures = dirname(__DIR__, 3) . '/fixtures/migrations';
        $json = file_get_contents($fixtures . '/schema.json');
        self::assertIsString($json);
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);
        $this->schema = $decoded;
        $this->dir = sys_get_temp_dir() . '/npe-migrations-' . bin2hex(random_bytes(6)); // made-up unique folder
        mkdir($this->dir, 0700, true);
        $this->copyTree($fixtures . '/good', $this->dir);
        $this->gateway = $this->createGateway(new SchemaCatalog($this->schema), new FixedClock(self::NOW));
        $this->dropEverything($this->gateway); // clean slate even after an aborted run
    }

    /** Drop the tables, close the connection and remove the temporary folder. */
    protected function tearDown(): void
    {
        if (isset($this->gateway)) {
            $this->dropEverything($this->gateway);
            $this->gateway->close();
        }
        if (isset($this->dir) && is_dir($this->dir)) {
            $this->removeTree($this->dir); // only the folder this test created
        }
    }

    /** @return MigrationRunner A runner over the temporary migrations. */
    protected function runner(): MigrationRunner
    {
        return new MigrationRunner($this->gateway, new FixedClock(self::NOW), $this->dir, $this->dir . '/lock/migrate.lock', $this->schema);
    }

    /** @return string The engine's sub-folder of the temporary migrations. */
    protected function engineDir(): string
    {
        return $this->dir . '/' . $this->gateway->engine()->value;
    }

    /**
     * @param string $source      Folder to copy.
     * @param string $destination Folder to copy into.
     */
    private function copyTree(string $source, string $destination): void
    {
        foreach (scandir($source) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (is_dir($source . '/' . $entry)) {
                mkdir($destination . '/' . $entry, 0700, true);
                $this->copyTree($source . '/' . $entry, $destination . '/' . $entry);
            } else {
                copy($source . '/' . $entry, $destination . '/' . $entry);
            }
        }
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
     * @return list<array<string, int|float|string|null>> The ledger rows by version.
     */
    private function ledger(): array
    {
        return $this->gateway->fetchAll('SELECT `version`, `name`, `checksum`, `status`, `applied_at`, `duration_ms` FROM `schema_migrations` ORDER BY `version`');
    }

    /** Applying the fixtures creates the tables, writes the ledger rows and leaves a structure that verifies. */
    public function testUpAppliesAndWritesLedger(): void
    {
        $result = $this->runner()->up();
        self::assertSame([1, 2, 3], $result->applied);
        self::assertSame([], $result->problems);
        self::assertTrue($this->tableExists('gadgets'));
        self::assertTrue($this->tableExists('gadget_notes'));
        $rows = $this->ledger();
        self::assertCount(3, $rows);
        self::assertSame(['create_gadgets', 'create_gadget_notes', 'gadget_tagline_and_seed'], array_column($rows, 'name'));
        foreach ($rows as $row) {
            self::assertSame('applied', $row['status']);
            self::assertSame(self::NOW, $row['applied_at']); // from the injected clock
            self::assertIsInt($row['duration_ms']);
        }
        $expected = hash('sha256', str_replace("\r\n", "\n", (string) file_get_contents($this->engineDir() . '/0001_create_gadgets.up.sql')));
        self::assertSame($expected, $rows[0]['checksum']);
        // The seed row with a literal containing a semicolon went in whole.
        self::assertSame('Demo; One', $this->gateway->fetchValue('SELECT `name` FROM `gadgets` WHERE `code` = ?', ['demo-one']));
    }

    /** A second run finds nothing to do. */
    public function testSecondUpDoesNothing(): void
    {
        $this->runner()->up();
        $result = $this->runner()->up();
        self::assertSame([], $result->applied);
        self::assertSame([], $result->problems);
        self::assertCount(3, $this->ledger());
    }

    /** Line endings do not change the checksum. */
    public function testChecksumIgnoresLineEndings(): void
    {
        $this->runner()->up();
        $file = $this->engineDir() . '/0001_create_gadgets.up.sql';
        file_put_contents($file, str_replace("\n", "\r\n", (string) file_get_contents($file))); // same text, CRLF
        self::assertSame([], $this->runner()->up()->applied);
    }

    /** status lists pending and applied migrations and flags nothing wrong. */
    public function testStatus(): void
    {
        $before = $this->runner()->status(); // no ledger yet, and none is created
        self::assertCount(3, $before);
        self::assertSame(MigrationStatusRow::STATE_PENDING, $before[0]->state);
        self::assertFalse($this->tableExists('schema_migrations'));
        $this->runner()->up();
        $after = $this->runner()->status();
        self::assertSame(MigrationStatusRow::STATE_APPLIED, $after[2]->state);
        self::assertSame(self::NOW, $after[2]->appliedAt);
        self::assertTrue($after[2]->checksumOk);
        self::assertSame(3, $after[2]->version);
    }

    /** Editing an applied migration stops the run with a checksum error and changes nothing. */
    public function testEditedFileStopsWithChecksumError(): void
    {
        $this->runner()->up();
        $file = $this->engineDir() . '/0002_create_gadget_notes.up.sql';
        file_put_contents($file, "-- edited later\n" . file_get_contents($file));
        try {
            $this->runner()->up();
            self::fail('Expected MigrationException.');
        } catch (MigrationException $e) {
            self::assertSame(MigrationException::REASON_CHECKSUM, $e->reason());
        }
        self::assertSame(MigrationStatusRow::STATE_APPLIED, $this->runner()->status()[1]->state);
        self::assertFalse($this->runner()->status()[1]->checksumOk);
    }

    /** A ledger row whose files are gone stops the run. */
    public function testMissingFileStops(): void
    {
        $this->runner()->up();
        unlink($this->engineDir() . '/0003_gadget_tagline_and_seed.up.sql');
        unlink($this->engineDir() . '/0003_gadget_tagline_and_seed.down.sql');
        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage('files are missing');
        $this->runner()->up();
    }

    /** A pending number lower than the highest applied one stops the run. */
    public function testOutOfOrderStops(): void
    {
        $held = [];
        foreach (['up', 'down'] as $kind) {
            $path = $this->engineDir() . '/0002_create_gadget_notes.' . $kind . '.sql';
            $held[$path] = (string) file_get_contents($path); // set 0002 aside
            unlink($path);
        }
        self::assertSame([1, 3], $this->runner()->up()->applied);
        foreach ($held as $path => $text) {
            file_put_contents($path, $text); // 0002 turns up late
        }
        try {
            $this->runner()->up();
            self::fail('Expected MigrationException.');
        } catch (MigrationException $e) {
            self::assertSame(MigrationException::REASON_OUT_OF_ORDER, $e->reason());
        }
        self::assertFalse($this->tableExists('gadget_notes')); // nothing was applied
    }

    /** An `applying` ledger row stops the run until a person clears it. */
    public function testApplyingRowStops(): void
    {
        $this->runner()->up();
        $this->gateway->update('schema_migrations', ['status' => 'applying'], ['version' => 3]);
        try {
            $this->runner()->up();
            self::fail('Expected MigrationException.');
        } catch (MigrationException $e) {
            self::assertSame(MigrationException::REASON_APPLYING, $e->reason());
        }
        self::assertSame(MigrationStatusRow::STATE_APPLYING, $this->runner()->status()[2]->state);
    }

    /** A second runner is refused while the lock is held, and works once it is released. */
    public function testLockBlocksSecondRunner(): void
    {
        mkdir($this->dir . '/lock', 0700, true);
        $other = fopen($this->dir . '/lock/migrate.lock', 'c'); // another process's handle
        self::assertIsResource($other);
        self::assertTrue(flock($other, LOCK_EX | LOCK_NB));
        try {
            $this->runner()->up();
            self::fail('Expected MigrationException.');
        } catch (MigrationException $e) {
            self::assertSame(MigrationException::REASON_LOCKED, $e->reason());
        }
        self::assertFalse($this->tableExists('gadgets')); // nothing ran
        flock($other, LOCK_UN);
        fclose($other);
        self::assertSame([1, 2, 3], $this->runner()->up()->applied);
    }

    /** Up, down to a number, down to zero and up again all work and keep the ledger right. */
    public function testRoundTrip(): void
    {
        $this->runner()->up();
        self::assertSame([3], $this->runner()->down(2));
        self::assertCount(2, $this->ledger());
        self::assertSame(0, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `gadgets`')); // seed row gone
        self::assertSame([2, 1], $this->runner()->down(0));
        self::assertSame([], $this->ledger());
        self::assertFalse($this->tableExists('gadgets'));
        self::assertFalse($this->tableExists('gadget_notes'));
        $again = $this->runner()->up();
        self::assertSame([1, 2, 3], $again->applied);
        self::assertSame([], $again->problems);
        self::assertSame([], $this->runner()->down(3)); // already at 3: nothing to undo
    }

    /** A negative down target is refused. */
    public function testNegativeDownTargetRefused(): void
    {
        $this->expectException(MigrationException::class);
        $this->runner()->down(-1);
    }

    /** verify reports a missing column and an extra index. */
    public function testVerifyReportsMissingColumnAndExtraIndex(): void
    {
        $this->runner()->up();
        self::assertSame([], $this->runner()->verify());
        $this->gateway->executeScript('ALTER TABLE `gadgets` DROP COLUMN `tagline`;');
        $this->gateway->executeScript('CREATE INDEX `ix_extra_name` ON `gadgets` (`name`);');
        $problems = $this->runner()->verify();
        self::assertContains('missing column gadgets.tagline', $problems);
        self::assertContains('extra index gadgets(name)', $problems);
        self::assertCount(2, $problems);
    }

    /** verify reports a missing table, an extra table and a missing foreign-key target. */
    public function testVerifyReportsTables(): void
    {
        $this->runner()->up();
        $this->gateway->executeScript('CREATE TABLE `stray_things` (`id` INT);');
        $this->gateway->executeScript('DROP TABLE `gadget_notes`;');
        $problems = $this->runner()->verify();
        self::assertContains('missing table gadget_notes', $problems);
        self::assertContains('extra table stray_things', $problems);
        $this->gateway->executeScript('DROP TABLE `stray_things`;');
    }

    /** A malformed folder (a lone up file) stops the run before anything changes. */
    public function testMissingDownFileStops(): void
    {
        unlink($this->engineDir() . '/0002_create_gadget_notes.down.sql');
        try {
            $this->runner()->up();
            self::fail('Expected MigrationException.');
        } catch (MigrationException $e) {
            self::assertSame(MigrationException::REASON_BAD_FILES, $e->reason());
        }
        self::assertFalse($this->tableExists('gadgets'));
    }

    /** A bad file name stops the run. */
    public function testBadFileNameStops(): void
    {
        file_put_contents($this->engineDir() . '/Notes.sql', '-- not a migration');
        $this->expectException(MigrationException::class);
        $this->runner()->status();
    }

    /** A migration that fails half way: SQLite undoes all of it; MySQL leaves an `applying` row to show it. */
    public function testFailingMigrationLeavesTheRightTrace(): void
    {
        $folder = $this->engineDir();
        file_put_contents($folder . '/0004_half_done.up.sql', "-- Copyright test file\nCREATE TABLE `half_done` (`id` INT);\nCREATE TABLE `gadgets` (`id` INT);\n"); // second statement fails: exists
        file_put_contents($folder . '/0004_half_done.down.sql', "-- Copyright test file\nDROP TABLE `half_done`;\n");
        try {
            $this->runner()->up();
            self::fail('Expected a database exception.');
        } catch (\NetPlayerEpg\Database\Exception\DatabaseException) {
            // expected: the third migration's tables are in, the fourth failed
        }
        $rows = $this->ledger();
        if ($this->gateway->capabilities()->transactionalDdl) {
            self::assertCount(3, $rows); // SQLite: the fourth left nothing behind
            self::assertFalse($this->tableExists('half_done'));
        } else {
            self::assertCount(4, $rows); // MySQL: marker row stays, first statement already took effect
            self::assertSame('applying', $rows[3]['status']);
            self::assertTrue($this->tableExists('half_done'));
            try {
                $this->runner()->up();
                self::fail('Expected MigrationException.');
            } catch (MigrationException $e) {
                self::assertSame(MigrationException::REASON_APPLYING, $e->reason());
            }
        }
    }
}
