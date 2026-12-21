<?php
/**
 * Runs the gateway contract against Sqlite3Driver on an in-memory database, plus SQLite-only checks.
 *
 * All data is made up (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Database;

use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Engine;
use NetPlayerEpg\Database\Exception\ConnectionException;
use NetPlayerEpg\Database\GatewayFactory;
use NetPlayerEpg\Database\Sqlite3Driver;

/**
 * Contract tests on ':memory:'.
 */
class Sqlite3DriverTest extends GatewayContractTest
{
    /**
     * @return DatabaseGateway A gateway on a throw-away in-memory database.
     */
    protected function createGateway(): DatabaseGateway
    {
        return new Sqlite3Driver(Sqlite3Driver::MEMORY, $this->catalog(), new FixedClock(1700000000));
    }

    /**
     * @param DatabaseGateway $gateway The gateway to create the tables through.
     */
    protected function createTestTables(DatabaseGateway $gateway): void
    {
        // STRICT tables, as the real schema uses (design section 2).
        $gateway->executeScript(
            'CREATE TABLE `widgets` ('
            . '`id` INTEGER PRIMARY KEY AUTOINCREMENT, '
            . '`code` TEXT NOT NULL UNIQUE, '
            . '`name` TEXT NOT NULL, '
            . '`score` INTEGER NOT NULL CHECK (`score` >= 0), '
            . '`note` TEXT, '
            . '`flag` INTEGER NOT NULL DEFAULT 0, '
            . '`payload` BLOB'
            . ') STRICT'
        );
        $gateway->executeScript(
            'CREATE TABLE `parts` ('
            . '`id` INTEGER PRIMARY KEY AUTOINCREMENT, '
            . '`widget_id` INTEGER NOT NULL REFERENCES `widgets` (`id`) ON DELETE RESTRICT, '
            . '`label` TEXT NOT NULL'
            . ') STRICT'
        );
    }

    /** The engine is SQLite, DDL is transactional and there is one writer. */
    public function testSqliteCapabilities(): void
    {
        $caps = $this->gateway->capabilities();
        self::assertSame(Engine::Sqlite, $this->gateway->engine());
        self::assertTrue($caps->transactionalDdl);
        self::assertFalse($caps->concurrentWriters);
        self::assertFalse($caps->skipLocked);
        self::assertSame(32766, $caps->maxPlaceholders);
    }

    /** The injected clock is exposed unchanged. */
    public function testClockIsInjected(): void
    {
        self::assertInstanceOf(Sqlite3Driver::class, $this->gateway);
        self::assertSame(1700000000, $this->gateway->clock()->now());
    }

    /** Foreign keys are switched on for the connection. */
    public function testForeignKeyPragmaIsOn(): void
    {
        self::assertSame(1, (int) $this->gateway->fetchValue('PRAGMA foreign_keys'));
    }

    /** A STRICT-table type error counts as a check violation. */
    public function testStrictTypeErrorIsCheckKind(): void
    {
        $this->expectException(\NetPlayerEpg\Database\Exception\ConstraintViolationException::class);
        $this->gateway->insert('widgets', ['code' => 's1', 'name' => 'Typed', 'score' => 'not a number']);
    }

    /** DDL rolls back with the transaction on SQLite. */
    public function testDdlIsTransactional(): void
    {
        try {
            $this->gateway->transaction(function (DatabaseGateway $db): void {
                $db->executeScript('CREATE TABLE `extra_things` (`id` INTEGER PRIMARY KEY) STRICT');
                throw new \RuntimeException('undo');
            });
        } catch (\RuntimeException) {
            self::assertSame(0, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM sqlite_master WHERE name = ?', ['extra_things']));
        }
    }

    /** fetchAll, fetchOne and fetchValue refuse statements that write, so a write can never run twice. */
    public function testFetchMethodsRefuseWrites(): void
    {
        $insert = 'INSERT INTO `widgets` (`code`, `name`, `score`) VALUES (?, ?, ?)'; // a plain write
        $returning = $insert . ' RETURNING `id`'; // a write that also returns rows
        $calls = [
            fn() => $this->gateway->fetchAll($insert, ['r1', 'R', 1]),
            fn() => $this->gateway->fetchOne($insert, ['r2', 'R', 1]),
            fn() => $this->gateway->fetchValue($insert, ['r3', 'R', 1]),
            fn() => $this->gateway->fetchAll($returning, ['r4', 'R', 1]),
            fn() => $this->gateway->fetchAll('DELETE FROM `widgets` WHERE `code` = ?', ['r1']),
            fn() => $this->gateway->fetchAll('CREATE TABLE `nope_table` (`id` INTEGER)'),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                self::fail('Expected InvalidQueryException.'); // reached only on failure
            } catch (\NetPlayerEpg\Database\Exception\InvalidQueryException) {
                $this->addToAssertionCount(1); // refused as wanted
            }
        }
        self::assertSame(0, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `widgets`')); // nothing was written
        self::assertSame(1, (int) $this->gateway->fetchValue('SELECT ?', [1])); // reads still work
    }

    /** Using a closed gateway throws ConnectionException. */
    public function testClosedGatewayRefusesWork(): void
    {
        $this->gateway->close();
        $this->gateway->close(); // closing twice is harmless
        $this->expectException(ConnectionException::class);
        $this->gateway->fetchValue('SELECT ?', [1]);
    }

    /** The factory builds this driver for engine sqlite and keeps config values out of errors. */
    public function testFactoryBuildsSqliteDriver(): void
    {
        $gateway = GatewayFactory::fromConfig(['engine' => 'sqlite', 'path' => Sqlite3Driver::MEMORY], null, $this->catalog());
        self::assertInstanceOf(Sqlite3Driver::class, $gateway);
        self::assertSame(1, (int) $gateway->fetchValue('SELECT ?', [1]));
        $gateway->close();
        $secret = '/made/up/missing-dir/secret-name.sqlite'; // made-up path that must not leak
        try {
            GatewayFactory::fromConfig(['engine' => 'sqlite', 'path' => $secret], null, $this->catalog());
            self::fail('Expected ConnectionException.');
        } catch (ConnectionException $e) {
            self::assertStringNotContainsString('secret-name', $e->getMessage());
        }
    }

    /** The factory refuses a sqlite config with no path. */
    public function testFactoryNeedsPath(): void
    {
        $this->expectException(ConnectionException::class);
        GatewayFactory::fromConfig(['engine' => 'sqlite'], null, $this->catalog());
    }
}
