<?php
/**
 * Tests for MysqliDriver against a real MySQL or MariaDB server (M2 step 4).
 *
 * Reads NPE_TEST_MYSQL_HOST, _PORT, _USER, _PASSWORD and _DATABASE. Skips when the host is unset, unless
 * NPE_REQUIRE_DB=1, which turns the skip into a failure. Made-up data only (B5).
 * Runs the shared GatewayContractTest plus MySQL-specific checks.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Database;

use NetPlayerEpg\Database\Blob;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Engine;
use NetPlayerEpg\Database\Exception\ConnectionException;
use NetPlayerEpg\Database\Exception\ConstraintViolationException;
use NetPlayerEpg\Database\Exception\DatabaseException;
use NetPlayerEpg\Database\Exception\RetryableException;
use NetPlayerEpg\Database\MysqliDriver;
use NetPlayerEpg\Database\SchemaCatalog;

/**
 * Exercises every gateway method on a live MySQL or MariaDB server.
 */
final class MysqliDriverTest extends GatewayContractTest
{
    /** @var array<string, string> Connection settings read from the environment. */
    private array $settings = [];

    /** @return DatabaseGateway A connection with the two contract tables dropped, or skip/fail without a server. */
    protected function createGateway(): DatabaseGateway
    {
        $host = getenv('NPE_TEST_MYSQL_HOST'); // false when unset
        if ($host === false || $host === '') {
            if (getenv('NPE_REQUIRE_DB') === '1') {
                self::fail('NPE_REQUIRE_DB=1 but NPE_TEST_MYSQL_HOST is not set.'); // CI must not skip silently
            }
            self::markTestSkipped('NPE_TEST_MYSQL_HOST is not set.');
        }
        $this->settings = [
            'host' => $host,
            'user' => $this->env('NPE_TEST_MYSQL_USER'),
            'password' => $this->env('NPE_TEST_MYSQL_PASSWORD'),
            'database' => $this->env('NPE_TEST_MYSQL_DATABASE'),
        ];
        $driver = $this->connect();
        $this->dropTables($driver); // clean slate even after an aborted run
        return $driver;
    }

    /** @param DatabaseGateway $gateway The gateway to create the tables through. */
    protected function createTestTables(DatabaseGateway $gateway): void
    {
        $gateway->execute('CREATE TABLE `widgets` (`id` BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, `code` VARCHAR(100) NOT NULL, `name` VARCHAR(100) NOT NULL, `score` INT NOT NULL, `note` VARCHAR(100) NULL, `flag` TINYINT(1) NOT NULL DEFAULT 0, `payload` MEDIUMBLOB NULL, UNIQUE KEY `uq_code` (`code`), CONSTRAINT `chk_score` CHECK (`score` >= 0)) ENGINE=InnoDB');
        $gateway->execute('CREATE TABLE `parts` (`id` BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, `widget_id` BIGINT NOT NULL, `label` VARCHAR(100) NOT NULL, CONSTRAINT `fk_widget` FOREIGN KEY (`widget_id`) REFERENCES `widgets` (`id`) ON DELETE RESTRICT) ENGINE=InnoDB');
    }

    /** Drop the tables and disconnect (only when a connection was made). */
    protected function tearDown(): void
    {
        if (isset($this->gateway)) {
            $this->dropTables($this->gateway);
        }
        if (isset($this->gateway)) {
            parent::tearDown();
        }
    }

    /** @return string An environment value, empty when unset. */
    private function env(string $name): string
    {
        $value = getenv($name);
        if ($value === false) {
            return '';
        }
        return $value;
    }

    /** @return MysqliDriver A new connection with the test catalog. */
    private function connect(): MysqliDriver
    {
        $config = $this->settings;
        $port = $this->env('NPE_TEST_MYSQL_PORT');
        if ($port !== '') {
            $config['port'] = (int) $port; // optional port
        }
        return new MysqliDriver($config, $this->catalog());
    }

    /** @param DatabaseGateway $gateway Connection to drop the tables through. */
    private function dropTables(DatabaseGateway $gateway): void
    {
        $gateway->execute('DROP TABLE IF EXISTS `parts`');
        $gateway->execute('DROP TABLE IF EXISTS `widgets`');
    }

    /** @return DatabaseGateway The connected gateway. */
    private function gw(): DatabaseGateway
    {
        return $this->gateway;
    }

    /** MySQL family: DDL commits at once, many writers, SKIP LOCKED, 65535 marks. */
    public function testMysqlCapabilities(): void
    {
        $caps = $this->gw()->capabilities();
        self::assertSame(Engine::MySql, $this->gw()->engine());
        self::assertFalse($caps->transactionalDdl);
        self::assertTrue($caps->concurrentWriters);
        self::assertTrue($caps->skipLocked);
        self::assertTrue($caps->savepoints);
        self::assertSame(65535, $caps->maxPlaceholders);
        self::assertSame(63, $caps->maxIdentifierLength);
        self::assertNotSame('', $caps->serverVersion);
    }

    /** @return int A new widget id. @param string $code Unique code. @param string $name Name. */
    private function widget(string $code, string $name = 'W'): int
    {
        return $this->gw()->insert('widgets', ['code' => $code, 'name' => $name, 'score' => 1]);
    }

    /** Binary values, including zero bytes, invalid UTF-8 and an empty blob, survive a round trip. */
    public function testBlobRoundTrip(): void
    {
        $bytes = "\x00\xff\xfe binary \x80\x00end"; // not valid UTF-8
        $id = $this->gw()->insert('widgets', ['code' => 'b1', 'name' => 'B', 'score' => 1, 'payload' => new Blob($bytes)]);
        self::assertSame($bytes, $this->gw()->fetchValue('SELECT `payload` FROM `widgets` WHERE `id` = ?', [$id]));
        $emptyId = $this->gw()->insert('widgets', ['code' => 'b2', 'name' => 'B', 'score' => 1, 'payload' => new Blob('')]);
        self::assertSame('', $this->gw()->fetchValue('SELECT `payload` FROM `widgets` WHERE `id` = ?', [$emptyId]));
        // A blob mixed with other values keeps each value in its own place.
        $mixedId = $this->gw()->insert('widgets', ['code' => 'b3', 'name' => 'B', 'score' => 1, 'payload' => new Blob("a\x00b"), 'note' => 'after']);
        $row = $this->gw()->fetchOne('SELECT `payload`, `note` FROM `widgets` WHERE `id` = ?', [$mixedId]);
        self::assertSame(['payload' => "a\x00b", 'note' => 'after'], $row);
    }

    /** Updating an unchanged row still reports 1 matched row (FOUND_ROWS). */
    public function testUpdateUnchangedRowReturnsOne(): void
    {
        $id = $this->widget('same', 'Same');
        self::assertSame(1, $this->gw()->update('widgets', ['name' => 'Same'], ['id' => $id]));
        self::assertSame(0, $this->gw()->update('widgets', ['name' => 'Other'], ['id' => $id + 1000]));
    }

    /** A duplicate-key error keeps the SQL, code and SQLSTATE but never the value, and chains nothing. */
    public function testDuplicateKeyMessageHasNoValue(): void
    {
        $secret = 'zx9-made-up-person@example.invalid'; // made-up email
        $this->widget($secret);
        try {
            $this->widget($secret);
            self::fail('Expected ConstraintViolationException.');
        } catch (ConstraintViolationException $e) {
            self::assertSame(ConstraintViolationException::KIND_UNIQUE, $e->kind());
            self::assertStringNotContainsString($secret, $e->getMessage());
            self::assertStringContainsString('INSERT INTO `widgets`', $e->getMessage()); // SQL text is there
            self::assertStringContainsString('1062', $e->getMessage()); // engine code
            self::assertStringContainsString('SQLSTATE 23000', $e->getMessage()); // state
            self::assertNull($e->getPrevious()); // driver exception not chained
        }
    }

    /** Over-long text is a check-kind violation. */
    public function testTooLongTextIsCheckKind(): void
    {
        try {
            $this->gw()->insert('widgets', ['code' => 'long', 'name' => str_repeat('x', 300), 'score' => 1]);
            self::fail('Expected ConstraintViolationException.');
        } catch (ConstraintViolationException $e) {
            self::assertSame(ConstraintViolationException::KIND_CHECK, $e->kind());
        }
    }

    /** The session time zone is UTC. */
    public function testSessionTimeZoneIsUtc(): void
    {
        self::assertSame('+00:00', $this->gw()->fetchValue('SELECT @@session.time_zone'));
        self::assertSame('1970-01-01 00:00:00', $this->gw()->fetchValue('SELECT FROM_UNIXTIME(0)'));
    }

    /** The session SQL mode is the strict one from the design. */
    public function testSessionSqlMode(): void
    {
        $mode = (string) $this->gw()->fetchValue('SELECT @@session.sql_mode');
        foreach (['STRICT_ALL_TABLES', 'NO_ZERO_DATE', 'NO_ZERO_IN_DATE', 'ERROR_FOR_DIVISION_BY_ZERO', 'NO_ENGINE_SUBSTITUTION', 'ONLY_FULL_GROUP_BY'] as $part) {
            self::assertStringContainsString($part, $mode);
        }
    }

    /** Text uses utf8mb4: four-byte characters round-trip. */
    public function testUtf8mb4(): void
    {
        $this->gw()->insert('widgets', ['code' => 'u', 'name' => 'U', 'score' => 1, 'note' => "caf\u{e9} \u{1F4FA}"]);
        self::assertSame("caf\u{e9} \u{1F4FA}", $this->gw()->fetchValue('SELECT `note` FROM `widgets`'));
    }

    /** More than 64 different statements still work (the cache evicts the oldest). */
    public function testStatementCacheEviction(): void
    {
        for ($index = 0; $index < 80; $index++) {
            self::assertSame($index, $this->gw()->fetchValue('SELECT ? + ' . $index . ' - ' . $index, [$index]));
        }
        self::assertSame(5, $this->gw()->fetchValue('SELECT ? + 0 - 0', [5])); // an early one prepared again
    }

    /** A lock timeout is a RetryableException. */
    public function testLockTimeoutIsRetryable(): void
    {
        $id = $this->widget('lock');
        $other = $this->connect();
        try {
            $other->execute('SET SESSION innodb_lock_wait_timeout = 1');
            $this->gw()->beginTransaction();
            $this->gw()->update('widgets', ['name' => 'Held'], ['id' => $id]); // takes the row lock
            try {
                $other->update('widgets', ['name' => 'Waiting'], ['id' => $id]);
                self::fail('Expected RetryableException.');
            } catch (RetryableException $e) {
                self::assertStringContainsString('1205', $e->getMessage());
            }
            $this->gw()->rollBack();
        } finally {
            $other->close();
        }
    }

    /** The outermost transaction re-runs its closure after a retryable failure, then succeeds. */
    public function testOutermostTransactionRetries(): void
    {
        $id = $this->widget('retry');
        $holder = $this->connect();
        $worker = $this->connect();
        try {
            $worker->execute('SET SESSION innodb_lock_wait_timeout = 1');
            $holder->beginTransaction();
            $holder->update('widgets', ['name' => 'Held'], ['id' => $id]); // holds the row lock
            $attempts = 0;
            $result = $worker->transaction(function ($db) use ($id, $holder, &$attempts): int {
                $attempts++;
                if ($attempts === 2) {
                    $holder->rollBack(); // let go before the second attempt
                }
                return $db->update('widgets', ['name' => 'Done'], ['id' => $id]);
            });
            self::assertSame(1, $result);
            self::assertSame(2, $attempts);
            self::assertSame('Done', $this->gw()->fetchValue('SELECT `name` FROM `widgets` WHERE `id` = ?', [$id]));
        } finally {
            $holder->close();
            $worker->close();
        }
    }

    /** A non-retryable failure is not retried. */
    public function testNonRetryableFailureRunsOnce(): void
    {
        $attempts = 0;
        try {
            $this->gw()->transaction(function ($db) use (&$attempts): void {
                $attempts++;
                $db->insert('widgets', ['code' => 'neg', 'name' => 'N', 'score' => -5]); // CHECK failure
            });
            self::fail('Expected ConstraintViolationException.');
        } catch (DatabaseException $e) {
            self::assertInstanceOf(ConstraintViolationException::class, $e);
        }
        self::assertSame(1, $attempts);
    }

    /** A wrong login is a ConnectionException that echoes no setting and chains nothing. */
    public function testBadLoginIsConnectionException(): void
    {
        $secret = 'zx9-made-up-wrong-password';
        $config = $this->settings;
        $config['password'] = $secret;
        $port = $this->env('NPE_TEST_MYSQL_PORT');
        if ($port !== '') {
            $config['port'] = (int) $port;
        }
        try {
            new MysqliDriver($config, new SchemaCatalog(['version' => 1, 'tables' => []]));
            self::fail('Expected ConnectionException.');
        } catch (ConnectionException $e) {
            self::assertStringNotContainsString($secret, $e->getMessage());
            self::assertStringNotContainsString($this->settings['user'], $e->getMessage());
            self::assertStringNotContainsString($this->settings['host'], $e->getMessage());
            self::assertNull($e->getPrevious());
        }
    }

    /** Incomplete settings are refused. */
    public function testMissingSettingIsConnectionException(): void
    {
        $this->expectException(ConnectionException::class);
        new MysqliDriver(['host' => 'x'], new SchemaCatalog(['version' => 1, 'tables' => []]));
    }

    /** close() is safe to call twice. */
    public function testCloseTwice(): void
    {
        $extra = $this->connect();
        $extra->close();
        $extra->close();
        self::assertFalse($extra->inTransaction());
    }
}
