<?php
/**
 * Tests for SqlBuilder, SchemaCatalog and GatewayFactory (M2 step 2, no database needed).
 *
 * Uses a small in-test schema and made-up data only (B5).
 * PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Database;

use NetPlayerEpg\Database\Blob;
use NetPlayerEpg\Database\Engine;
use NetPlayerEpg\Database\Exception\ConnectionException;
use NetPlayerEpg\Database\Exception\InvalidQueryException;
use NetPlayerEpg\Database\GatewayFactory;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\SqlBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Checks the builder's output text and its refusals.
 */
final class SqlBuilderTest extends TestCase
{
    /**
     * @return SchemaCatalog A tiny catalog with two tables.
     */
    private function catalog(): SchemaCatalog
    {
        // Decoded-array form, as the constructor accepts.
        return new SchemaCatalog([
            'version' => 1,
            'tables' => [
                'channels' => ['columns' => ['id' => [], 'name' => [], 'slug' => [], 'logo' => [], 'note' => []]],
                'settings' => ['columns' => ['key_name' => [], 'value_text' => []]],
            ],
        ]);
    }

    /**
     * @param Engine $engine   Engine family.
     * @param bool   $mariaDb  MariaDB flavour.
     * @param int    $max      Placeholder limit.
     * @return SqlBuilder
     */
    private function builder(Engine $engine = Engine::Sqlite, bool $mariaDb = false, int $max = 100): SqlBuilder
    {
        // Build with the test catalog.
        return new SqlBuilder($this->catalog(), $engine, $mariaDb, $max);
    }

    /** The catalog answers hasTable, hasColumn and tableNames. */
    public function testCatalogAnswers(): void
    {
        $catalog = $this->catalog(); // the tiny catalog
        self::assertTrue($catalog->hasTable('channels')); // known table
        self::assertFalse($catalog->hasTable('nope')); // unknown table
        self::assertTrue($catalog->hasColumn('channels', 'slug')); // known column
        self::assertFalse($catalog->hasColumn('channels', 'key_name')); // column of another table
        self::assertFalse($catalog->hasColumn('nope', 'id')); // unknown table
        self::assertSame(['channels', 'settings'], $catalog->tableNames()); // file order
    }

    /** A catalog can be loaded from a file path. */
    public function testCatalogFromFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'schema'); // temp file
        self::assertIsString($path); // tempnam worked
        file_put_contents($path, '{"version":1,"tables":{"things":{"columns":{"id":{}}}}}'); // write JSON
        $catalog = SchemaCatalog::fromFile($path); // load
        unlink($path); // clean up
        self::assertTrue($catalog->hasColumn('things', 'id')); // loaded
    }

    /** A malformed document is refused. */
    public function testCatalogRefusesBadShape(): void
    {
        $this->expectException(\InvalidArgumentException::class); // bad shape
        new SchemaCatalog(['version' => 1]); // no tables key
    }

    /** Unknown table, unknown column and bad shape all throw. */
    public function testUnknownNamesAreRefused(): void
    {
        $builder = $this->builder(); // builder under test
        $cases = [
            fn() => $builder->insert('nope', ['id' => 1]), // unknown table
            fn() => $builder->insert('channels', ['nope' => 1]), // unknown column
            fn() => $builder->insert('Channels', ['id' => 1]), // upper case fails the shape rule
            fn() => $builder->insert('channels', ['id`; DROP' => 1]), // injection attempt in a name
            fn() => $builder->quoteIdentifier('nope'), // unknown identifier
        ];
        foreach ($cases as $case) {
            try {
                $case(); // should throw
                self::fail('Expected InvalidQueryException.'); // reached only on failure
            } catch (InvalidQueryException $e) {
                self::assertStringNotContainsString('nope', $e->getMessage()); // names are not echoed
            }
        }
    }

    /** quoteIdentifier accepts known tables and columns. */
    public function testQuoteIdentifier(): void
    {
        self::assertSame('`channels`', $this->builder()->quoteIdentifier('channels')); // table
        self::assertSame('`value_text`', $this->builder()->quoteIdentifier('value_text')); // column
    }

    /** A quote character in caller SQL is refused. */
    public function testQuoteCharacterIsRefused(): void
    {
        $this->expectException(InvalidQueryException::class); // single quote
        SqlBuilder::assertSafe("SELECT * FROM `channels` WHERE `name` = 'x'", []);
    }

    /** A double quote is refused too. */
    public function testDoubleQuoteIsRefused(): void
    {
        $this->expectException(InvalidQueryException::class); // double quote
        SqlBuilder::assertSafe('SELECT "x"', []);
    }

    /**
     * Caller SQL with a numeric literal is refused (values must be bound).
     *
     * @return array<string, array{string}>
     */
    public static function numericLiteralProvider(): array
    {
        return [
            'or one equals one' => ['SELECT * FROM `channels` WHERE `id` = 0 OR 1=1'], // classic tautology
            'limit literal' => ['SELECT * FROM `channels` LIMIT 5'], // limit must be bound
            'decimal' => ['SELECT * FROM `channels` WHERE `id` = 1.5'], // decimal literal
            'leading dot' => ['SELECT * FROM `channels` WHERE `id` = .5'], // leading-dot literal
            'hex' => ['SELECT * FROM `channels` WHERE `id` = 0x1F'], // hex literal
            'exponent' => ['SELECT * FROM `channels` WHERE `id` = 1e5'], // exponent literal
        ];
    }

    /**
     * A numeric literal in caller SQL is refused.
     *
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('numericLiteralProvider')]
    public function testNumericLiteralIsRefused(string $sql): void
    {
        $this->expectException(InvalidQueryException::class); // digits outside identifiers
        SqlBuilder::assertSafe($sql, []);
    }

    /** Digits inside backticked identifiers or bound values are fine. */
    public function testDigitsInsideIdentifiersAreAllowed(): void
    {
        SqlBuilder::assertSafe('SELECT `value_2` FROM `table_9` WHERE `id` = ? LIMIT ?', [1, 5]); // no exception
        $this->addToAssertionCount(1); // reaching here is the assertion
    }

    /**
     * Caller SQL with a comment marker is refused.
     *
     * @return array<string, array{string}>
     */
    public static function commentMarkerProvider(): array
    {
        return [
            'dash dash' => ['SELECT * FROM `channels` -- tail'], // line comment
            'block open' => ['SELECT * FROM `channels` /* x'], // block comment open
            'block close' => ['SELECT * FROM `channels` */'], // block comment close
            'hash' => ['SELECT * FROM `channels` # tail'], // MySQL hash comment
        ];
    }

    /**
     * A comment marker in caller SQL is refused.
     *
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('commentMarkerProvider')]
    public function testCommentMarkerIsRefused(string $sql): void
    {
        $this->expectException(InvalidQueryException::class); // comments can hide SQL
        SqlBuilder::assertSafe($sql, []);
    }

    /** The placeholder count must equal the parameter count. */
    public function testWrongPlaceholderCountIsRefused(): void
    {
        $this->expectException(InvalidQueryException::class); // two marks, one param
        SqlBuilder::assertSafe('SELECT * FROM `channels` WHERE `id` = ? AND `slug` = ?', [1]);
    }

    /** A param of an unsupported type is refused. */
    public function testBadParamTypeIsRefused(): void
    {
        $this->expectException(InvalidQueryException::class); // array is not bindable
        SqlBuilder::assertSafe('SELECT ?', [[1, 2]]);
    }

    /** An object that is not a Blob is refused. */
    public function testBadObjectParamIsRefused(): void
    {
        $this->expectException(InvalidQueryException::class); // stdClass is not bindable
        SqlBuilder::assertSafe('SELECT ?', [new \stdClass()]);
    }

    /** Every allowed type passes. */
    public function testAllowedParamTypesPass(): void
    {
        SqlBuilder::assertSafe('SELECT ?, ?, ?, ?, ?, ?', [1, 1.5, 'a', true, null, new Blob('x')]); // no exception
        $this->addToAssertionCount(1); // reaching here is the assertion
    }

    /** An empty where is refused for update and delete. */
    public function testEmptyWhereIsRefused(): void
    {
        $builder = $this->builder(); // builder under test
        try {
            $builder->update('channels', ['name' => 'A'], []); // empty where
            self::fail('Expected InvalidQueryException.'); // reached only on failure
        } catch (InvalidQueryException $e) {
            self::assertStringContainsString('Where', $e->getMessage()); // right reason
        }
        $this->expectException(InvalidQueryException::class); // delete too
        $builder->delete('channels', []);
    }

    /** Insert builds exact SQL and ordered params. */
    public function testInsert(): void
    {
        $blob = new Blob('abc'); // binary value
        $built = $this->builder()->insert('channels', ['name' => 'Test One', 'logo' => $blob, 'note' => null]);
        self::assertSame('INSERT INTO `channels` (`name`, `logo`, `note`) VALUES (?, ?, ?)', $built['sql']);
        self::assertSame(['Test One', $blob, null], $built['params']);
    }

    /** insertMany splits into chunks by the placeholder limit. */
    public function testInsertManyChunks(): void
    {
        $rows = [['A', 'a'], ['B', 'b'], ['C', 'c']]; // three rows of two values
        $built = $this->builder(Engine::Sqlite, false, 4)->insertMany('channels', ['name', 'slug'], $rows);
        self::assertCount(2, $built); // 4 / 2 = 2 rows per statement
        self::assertSame('INSERT INTO `channels` (`name`, `slug`) VALUES (?, ?), (?, ?)', $built[0]['sql']);
        self::assertSame(['A', 'a', 'B', 'b'], $built[0]['params']);
        self::assertSame('INSERT INTO `channels` (`name`, `slug`) VALUES (?, ?)', $built[1]['sql']);
        self::assertSame(['C', 'c'], $built[1]['params']);
        self::assertSame([], $this->builder()->insertMany('channels', ['name'], [])); // no rows, no statements
    }

    /** A row of the wrong width is refused. */
    public function testInsertManyRefusesWrongWidth(): void
    {
        $this->expectException(InvalidQueryException::class); // second row too short
        $this->builder()->insertMany('channels', ['name', 'slug'], [['A', 'a'], ['B']]);
    }

    /** Update turns null in where into IS NULL and does not bind it. */
    public function testUpdateWithNullWhere(): void
    {
        $built = $this->builder()->update('channels', ['name' => 'New', 'note' => null], ['slug' => 'abc', 'logo' => null]);
        self::assertSame('UPDATE `channels` SET `name` = ?, `note` = ? WHERE `slug` = ? AND `logo` IS NULL', $built['sql']);
        self::assertSame(['New', null, 'abc'], $built['params']); // set values first, null where not bound
    }

    /** Delete builds exact SQL. */
    public function testDelete(): void
    {
        $built = $this->builder()->delete('channels', ['id' => 7, 'note' => null]);
        self::assertSame('DELETE FROM `channels` WHERE `id` = ? AND `note` IS NULL', $built['sql']);
        self::assertSame([7], $built['params']);
    }

    /** SQLite upsert form. */
    public function testUpsertSqlite(): void
    {
        $built = $this->builder(Engine::Sqlite)->upsert('channels', ['slug' => 'a', 'name' => 'A'], ['slug'], ['name']);
        self::assertSame('INSERT INTO `channels` (`slug`, `name`) VALUES (?, ?) ON CONFLICT (`slug`) DO UPDATE SET `name` = excluded.`name`', $built['sql']);
        self::assertSame(['a', 'A'], $built['params']);
    }

    /** MySQL upsert form with the row alias. */
    public function testUpsertMySql(): void
    {
        $built = $this->builder(Engine::MySql, false)->upsert('channels', ['slug' => 'a', 'name' => 'A'], ['slug'], ['name']);
        self::assertSame('INSERT INTO `channels` (`slug`, `name`) VALUES (?, ?) AS `new` ON DUPLICATE KEY UPDATE `name` = `new`.`name`', $built['sql']);
        self::assertSame(['a', 'A'], $built['params']);
    }

    /** MariaDB upsert form with VALUES(). */
    public function testUpsertMariaDb(): void
    {
        $built = $this->builder(Engine::MySql, true)->upsert('channels', ['slug' => 'a', 'name' => 'A'], ['slug'], ['name']);
        self::assertSame('INSERT INTO `channels` (`slug`, `name`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `name` = VALUES(`name`)', $built['sql']);
    }

    /** An upsert column absent from the row is refused. */
    public function testUpsertRefusesColumnMissingFromRow(): void
    {
        $this->expectException(InvalidQueryException::class); // note is not in the row
        $this->builder()->upsert('channels', ['slug' => 'a'], ['slug'], ['note']);
    }

    /** The MariaDB check reads the version text. */
    public function testIsMariaDb(): void
    {
        self::assertTrue(SqlBuilder::isMariaDb('11.4.4-MariaDB')); // MariaDB
        self::assertFalse(SqlBuilder::isMariaDb('8.4.3')); // MySQL
    }

    /** The factory refuses an unknown engine without leaking config values. */
    public function testFactoryRefusesUnknownEngine(): void
    {
        $secret = 'Zx9-made-up-password'; // made-up secret
        try {
            GatewayFactory::fromConfig(['engine' => 'oracle', 'password' => $secret, 'host' => 'db.example.invalid']);
            self::fail('Expected ConnectionException.'); // reached only on failure
        } catch (ConnectionException $e) {
            self::assertStringNotContainsString($secret, $e->getMessage()); // no password
            self::assertStringNotContainsString('oracle', $e->getMessage()); // no engine value
            self::assertStringNotContainsString('db.example.invalid', $e->getMessage()); // no host
        }
    }

    /** A missing engine setting is refused. */
    public function testFactoryRefusesMissingEngine(): void
    {
        $this->expectException(ConnectionException::class); // no engine key
        GatewayFactory::fromConfig(['password' => 'Zx9-made-up-password']);
    }

    /** A missing extension is refused without leaking config values. */
    public function testFactoryRefusesMissingExtension(): void
    {
        $secret = 'Zx9-made-up-password'; // made-up secret
        try {
            GatewayFactory::fromConfig(['engine' => 'mysql', 'password' => $secret], fn(string $name): bool => false);
            self::fail('Expected ConnectionException.'); // reached only on failure
        } catch (ConnectionException $e) {
            self::assertStringContainsString('mysqli', $e->getMessage()); // names the extension
            self::assertStringNotContainsString($secret, $e->getMessage()); // no password
        }
    }

    /** A mysql config missing its connection settings is refused without echoing values (the driver exists since step 4). */
    public function testFactoryRefusesIncompleteMysqlConfig(): void
    {
        $secret = 'Zx9-made-up-password'; // made-up secret
        try {
            GatewayFactory::fromConfig(['engine' => 'mysql', 'password' => $secret], fn(string $name): bool => true);
            self::fail('Expected ConnectionException.'); // reached only on failure
        } catch (ConnectionException $e) {
            self::assertStringNotContainsString($secret, $e->getMessage()); // no password
        }
    }
}
