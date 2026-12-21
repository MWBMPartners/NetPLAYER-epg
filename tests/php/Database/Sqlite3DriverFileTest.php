<?php
/**
 * Runs the gateway contract against Sqlite3Driver on a temporary file, plus lock and retry checks.
 *
 * All data is made up (B5). The temporary file is deleted afterwards.
 * PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Database;

use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Exception\RetryableException;
use NetPlayerEpg\Database\Sqlite3Driver;
use SQLite3;

/**
 * Contract tests on a real file, so a second connection can hold the write lock.
 */
final class Sqlite3DriverFileTest extends Sqlite3DriverTest
{
    /** @var string Path of this test's database file. */
    private string $path = '';

    /** @var list<DatabaseGateway> Extra gateways to close in tearDown. */
    private array $extra = [];

    /**
     * @return DatabaseGateway A gateway on a fresh temporary file.
     */
    protected function createGateway(): DatabaseGateway
    {
        $path = tempnam(sys_get_temp_dir(), 'npe-sqlite-'); // creates an empty file
        self::assertIsString($path);
        $this->path = $path;
        return new Sqlite3Driver($this->path, $this->catalog(), new FixedClock(1700000000));
    }

    /** Close everything, then delete the database file and its WAL side files. */
    protected function tearDown(): void
    {
        parent::tearDown(); // closes the main gateway
        foreach ($this->extra as $gateway) {
            $gateway->close();
        }
        foreach ([$this->path, $this->path . '-wal', $this->path . '-shm'] as $file) {
            if ($file !== '' && is_file($file)) {
                unlink($file); // remove the temp file
            }
        }
    }

    /**
     * @param int           $busyMs  Lock wait in milliseconds.
     * @param callable|null $sleeper Pause hook.
     * @return Sqlite3Driver A second connection to the same file, already holding the test tables.
     */
    private function second(int $busyMs, ?callable $sleeper): Sqlite3Driver
    {
        $driver = new Sqlite3Driver($this->path, $this->catalog(), new FixedClock(1700000000), $busyMs, $sleeper);
        $this->extra[] = $driver; // closed in tearDown
        return $driver;
    }

    /** The file is created with owner-only rights when the driver makes it. */
    public function testNewFileHasOwnerOnlyMode(): void
    {
        $fresh = $this->path . '-fresh'; // a path that does not exist yet
        $driver = new Sqlite3Driver($fresh, $this->catalog(), new FixedClock(1));
        $driver->close();
        self::assertSame('0600', substr(sprintf('%o', fileperms($fresh)), -4));
        unlink($fresh);
        foreach ([$fresh . '-wal', $fresh . '-shm'] as $side) {
            if (is_file($side)) {
                unlink($side);
            }
        }
    }

    /** Data written through one connection is seen by another. */
    public function testTwoConnectionsShareData(): void
    {
        $this->gateway->insert('widgets', ['code' => 'w1', 'name' => 'Shared', 'score' => 1]);
        $other = $this->second(50, null);
        self::assertSame(1, (int) $other->fetchValue('SELECT COUNT(*) FROM `widgets`'));
    }

    /** With the write lock held elsewhere, the outermost call retries three times, then throws RetryableException. */
    public function testLockedDatabaseGivesRetryableAfterThreeRetries(): void
    {
        $holder = new SQLite3($this->path); // plain second connection
        $holder->exec('BEGIN IMMEDIATE'); // takes the write lock
        $pauses = []; // microseconds the driver asked to sleep
        $driver = $this->second(20, function (int $micro) use (&$pauses): void {
            $pauses[] = $micro; // record instead of sleeping
        });
        $runs = 0; // times the closure ran
        try {
            $driver->transaction(function () use (&$runs): void {
                $runs++;
            });
            self::fail('Expected RetryableException.');
        } catch (RetryableException $e) {
            self::assertStringContainsString('BEGIN', $e->getMessage()); // names the statement
        } finally {
            $holder->exec('ROLLBACK');
            $holder->close();
        }
        self::assertSame(0, $runs); // the lock was never won
        self::assertCount(3, $pauses); // three pauses, so three re-runs
        foreach ($pauses as $micro) {
            self::assertGreaterThanOrEqual(50000, $micro); // 50 ms or more
            self::assertLessThanOrEqual(250000, $micro); // 250 ms or less
        }
        self::assertFalse($driver->inTransaction());
    }

    /** When the lock is released during a pause, the re-run closure succeeds. */
    public function testRetriedClosureThenSucceeds(): void
    {
        $holder = new SQLite3($this->path);
        $holder->exec('BEGIN IMMEDIATE'); // takes the write lock
        $driver = $this->second(20, function (int $micro) use ($holder): void {
            $holder->exec('ROLLBACK'); // the other writer gives up during the pause
        });
        $runs = 0;
        $result = $driver->transaction(function (DatabaseGateway $db) use (&$runs): string {
            $runs++;
            $db->insert('widgets', ['code' => 'r1', 'name' => 'Retried', 'score' => 1]);
            return 'ok';
        });
        $holder->close();
        self::assertSame('ok', $result);
        self::assertSame(1, $runs); // closure ran once, after the retry
        self::assertSame(1, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `widgets`'));
    }

    /** A retryable failure inside a nested call is not retried by the nested call. */
    public function testNestedCallsDoNotRetry(): void
    {
        $pauses = 0;
        $driver = $this->second(20, function (int $micro) use (&$pauses): void {
            $pauses++;
        });
        $driver->transaction(function (DatabaseGateway $db): void {
            $db->transaction(function (DatabaseGateway $inner): void {
                $inner->insert('widgets', ['code' => 'x1', 'name' => 'Nested', 'score' => 1]);
            });
        });
        self::assertSame(0, $pauses); // no retry was needed or taken
    }

    /** A path with a segment named public_html is refused, and the message does not hold the path. */
    public function testPathUnderPublicHtmlIsRefused(): void
    {
        $dir = sys_get_temp_dir() . '/npe-ph-' . bin2hex(random_bytes(4)) . '/public_html'; // made-up folder
        mkdir($dir, 0700, true);
        $file = $dir . '/data.sqlite'; // would be web-reachable
        try {
            new Sqlite3Driver($file, $this->catalog(), new FixedClock(1));
            self::fail('Expected ConnectionException.');
        } catch (\NetPlayerEpg\Database\Exception\ConnectionException $e) {
            self::assertStringNotContainsString($dir, $e->getMessage()); // path not echoed
            self::assertStringContainsString('public_html', $e->getMessage()); // reason is named
        } finally {
            rmdir($dir);
            rmdir(dirname($dir));
        }
        self::assertFalse(file_exists($file)); // nothing was created
    }

    /** A folder merely containing the text public_html in a longer name is allowed. */
    public function testSimilarFolderNameIsAllowed(): void
    {
        $dir = sys_get_temp_dir() . '/npe-ph-' . bin2hex(random_bytes(4)) . '/my_public_html_copy'; // not an exact segment
        mkdir($dir, 0700, true);
        $file = $dir . '/data.sqlite';
        $driver = new Sqlite3Driver($file, $this->catalog(), new FixedClock(1)); // no exception
        $driver->close();
        foreach ([$file, $file . '-wal', $file . '-shm'] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        rmdir($dir);
        rmdir(dirname($dir));
        $this->addToAssertionCount(1);
    }

    /** An existing file readable by group or others is refused with advice to chmod 0600. */
    public function testLooseFilePermissionsAreRefused(): void
    {
        foreach ([0640, 0604, 0660, 0644] as $mode) {
            chmod($this->path, $mode); // loosen the made-up file
            try {
                new Sqlite3Driver($this->path, $this->catalog(), new FixedClock(1));
                self::fail('Expected ConnectionException.');
            } catch (\NetPlayerEpg\Database\Exception\ConnectionException $e) {
                self::assertStringContainsString('0600', $e->getMessage()); // tells the owner what to do
                self::assertStringNotContainsString($this->path, $e->getMessage()); // path not echoed
            }
        }
        chmod($this->path, 0600); // restore, so tearDown and later checks are normal
        $driver = new Sqlite3Driver($this->path, $this->catalog(), new FixedClock(1)); // 0600 is accepted
        $driver->close();
        $this->addToAssertionCount(1);
    }
}
