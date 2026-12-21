<?php
/**
 * Contract tests every database driver must pass (docs/DATABASE-DESIGN.md section 4, steps 3 and 4).
 *
 * A driver's test class extends this one and supplies a fresh, empty gateway plus the engine's own
 * CREATE TABLE statements for two made-up tables. All data below is made up (B5).
 * PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Database;

use NetPlayerEpg\Database\Blob;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Exception\ConstraintViolationException;
use NetPlayerEpg\Database\Exception\InvalidQueryException;
use NetPlayerEpg\Database\Exception\QueryException;
use NetPlayerEpg\Database\Exception\TransactionException;
use NetPlayerEpg\Database\SchemaCatalog;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Behaviour that must be identical on every engine.
 */
abstract class GatewayContractTest extends TestCase
{
    /** @var DatabaseGateway The gateway under test, fresh for every test. */
    protected DatabaseGateway $gateway;

    /**
     * @return DatabaseGateway A connected gateway on an empty database, built with self::catalog().
     */
    abstract protected function createGateway(): DatabaseGateway;

    /**
     * Create the made-up tables `widgets` and `parts` on this engine, using the gateway's own execute().
     * widgets: id, code (unique), name (not null), score (check >= 0), note (nullable), flag, payload (blob, nullable).
     * parts: id, widget_id (foreign key to widgets, restrict), label.
     *
     * @param DatabaseGateway $gateway The gateway to create them through.
     */
    abstract protected function createTestTables(DatabaseGateway $gateway): void;

    /**
     * @return SchemaCatalog The allowlist covering the two test tables.
     */
    protected function catalog(): SchemaCatalog
    {
        // Same shape as _sql/schema/schema.json.
        return new SchemaCatalog([
            'version' => 1,
            'tables' => [
                'widgets' => ['columns' => [
                    'id' => [], 'code' => [], 'name' => [], 'score' => [], 'note' => [], 'flag' => [], 'payload' => [],
                ]],
                'parts' => ['columns' => ['id' => [], 'widget_id' => [], 'label' => []]],
            ],
        ]);
    }

    /** Build a fresh gateway and tables for every test. */
    protected function setUp(): void
    {
        $this->gateway = $this->createGateway(); // fresh gateway
        $this->createTestTables($this->gateway); // made-up schema
    }

    /** Close the connection after every test. */
    protected function tearDown(): void
    {
        $this->gateway->close(); // release the database
    }

    /**
     * @param string $code Unique code.
     * @return int The new widget id.
     */
    private function addWidget(string $code): int
    {
        // A valid made-up widget.
        return $this->gateway->insert('widgets', ['code' => $code, 'name' => 'Widget ' . $code, 'score' => 1, 'flag' => 0]);
    }

    /** @return int Number of widget rows. */
    private function widgetCount(): int
    {
        return (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `widgets`'); // count them
    }

    /** The gateway describes itself. */
    public function testEngineAndCapabilities(): void
    {
        self::assertNotSame('', $this->gateway->engine()->value); // has an engine
        $caps = $this->gateway->capabilities(); // facts
        self::assertTrue($caps->savepoints); // both engines have savepoints
        self::assertGreaterThan(0, $caps->maxPlaceholders); // a positive limit
        self::assertSame(63, $caps->maxIdentifierLength); // safe for PostgreSQL later
        self::assertNotSame('', $caps->serverVersion); // version text present
    }

    /** quoteIdentifier backticks known names and refuses unknown or malformed ones. */
    public function testQuoteIdentifier(): void
    {
        self::assertSame('`widgets`', $this->gateway->quoteIdentifier('widgets')); // table
        self::assertSame('`label`', $this->gateway->quoteIdentifier('label')); // column
        $this->expectException(InvalidQueryException::class);
        $this->gateway->quoteIdentifier('nonexistent'); // not allowlisted
    }

    /** insert returns the new id, and one insert gives exactly one row (SQLite re-run pitfall). */
    public function testInsertGivesExactlyOneRow(): void
    {
        $id = $this->addWidget('a1'); // first insert
        self::assertSame(1, $id); // first id
        self::assertSame(1, $this->widgetCount()); // exactly one row
        $second = $this->addWidget('a2'); // second insert
        self::assertSame(2, $second); // ids count up
        self::assertSame(2, $this->widgetCount()); // exactly two rows
    }

    /** execute returns rows matched; fetchAll, fetchOne and fetchValue return the right shapes. */
    public function testFetchMethods(): void
    {
        $this->addWidget('b1'); // made-up rows
        $this->addWidget('b2');
        self::assertSame(1, $this->gateway->execute('UPDATE `widgets` SET `note` = ? WHERE `code` = ?', ['hi', 'b1'])); // one matched
        $all = $this->gateway->fetchAll('SELECT `code`, `note`, `score` FROM `widgets` ORDER BY `id` ASC'); // both
        self::assertCount(2, $all);
        self::assertSame('b1', $all[0]['code']); // text
        self::assertSame('hi', $all[0]['note']);
        self::assertNull($all[1]['note']); // NULL stays null
        self::assertSame(1, $all[0]['score']); // integers stay ints
        $one = $this->gateway->fetchOne('SELECT `code` FROM `widgets` WHERE `code` = ?', ['b2']); // found
        self::assertSame(['code' => 'b2'], $one);
        self::assertNull($this->gateway->fetchOne('SELECT `code` FROM `widgets` WHERE `code` = ?', ['zz'])); // none
        self::assertSame(2, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `widgets`')); // scalar
        self::assertNull($this->gateway->fetchValue('SELECT `note` FROM `widgets` WHERE `code` = ?', ['zz'])); // no row
        self::assertNull($this->gateway->fetchValue('SELECT `note` FROM `widgets` WHERE `code` = ?', ['b2'])); // NULL value
    }

    /** Values are bound by type: bool as 0/1, float, text and Blob bytes survive unchanged. */
    public function testBindingTypes(): void
    {
        $bytes = "\x00\x01\xff\xfe binary"; // made-up bytes including NUL and high bytes
        $id = $this->gateway->insert('widgets', [
            'code' => 'c1', 'name' => 'Types', 'score' => 3, 'flag' => true, 'payload' => new Blob($bytes),
        ]);
        $row = $this->gateway->fetchOne('SELECT `flag`, `payload` FROM `widgets` WHERE `id` = ?', [$id]);
        self::assertNotNull($row);
        self::assertSame(1, $row['flag']); // true became 1
        self::assertSame($bytes, $row['payload']); // blob unchanged
        $float = $this->gateway->fetchValue('SELECT ? + ?', [1.0, 0.5]); // float binds as double
        self::assertEqualsWithDelta(1.5, (float) $float, 0.0001);
    }

    /** Caller SQL with quotes or the wrong placeholder count is refused. */
    public function testCallerSqlIsChecked(): void
    {
        try {
            $this->gateway->fetchAll('SELECT `code` FROM `widgets` WHERE `code` = \'x\''); // literal quote
            self::fail('Expected InvalidQueryException.');
        } catch (InvalidQueryException) {
            $this->addToAssertionCount(1); // refused as expected
        }
        $this->expectException(InvalidQueryException::class);
        $this->gateway->execute('DELETE FROM `widgets` WHERE `code` = ?', []); // too few params
    }

    /** A syntax error is a QueryException that carries the SQL text. */
    public function testSyntaxErrorIsQueryException(): void
    {
        try {
            $this->gateway->fetchAll('SELEKT `code` FROM `widgets`');
            self::fail('Expected QueryException.');
        } catch (QueryException $e) {
            self::assertStringContainsString('SELEKT', $e->getMessage()); // SQL text included
        }
    }

    /** insertMany inserts all rows and splits statements that would exceed the placeholder limit. */
    public function testInsertManyChunks(): void
    {
        $limit = $this->gateway->capabilities()->maxPlaceholders; // engine limit
        $total = intdiv($limit, 3) + 25; // three columns per row, so this needs two statements
        $rows = []; // made-up rows
        for ($i = 0; $i < $total; $i++) {
            $rows[] = ['m' . $i, 'Bulk ' . $i, $i];
        }
        self::assertSame($total, $this->gateway->insertMany('widgets', ['code', 'name', 'score'], $rows)); // all inserted
        self::assertSame($total, $this->widgetCount()); // all stored
        self::assertSame(0, $this->gateway->insertMany('widgets', ['code', 'name', 'score'], [])); // empty is fine
    }

    /** insertMany is all-or-nothing: a duplicate in a later row leaves nothing behind. */
    public function testInsertManyIsAtomic(): void
    {
        try {
            $this->gateway->insertMany('widgets', ['code', 'name', 'score'], [['d1', 'One', 1], ['d2', 'Two', 1], ['d1', 'Dup', 1]]);
            self::fail('Expected ConstraintViolationException.');
        } catch (ConstraintViolationException $e) {
            self::assertSame(ConstraintViolationException::KIND_UNIQUE, $e->kind());
        }
        self::assertSame(0, $this->widgetCount()); // nothing half written
    }

    /** upsert inserts, then updates only the named columns of the existing row. */
    public function testUpsert(): void
    {
        $this->gateway->upsert('widgets', ['code' => 'u1', 'name' => 'First', 'score' => 1], ['code'], ['name']); // insert
        $this->gateway->upsert('widgets', ['code' => 'u1', 'name' => 'Second', 'score' => 99], ['code'], ['name']); // update
        self::assertSame(1, $this->widgetCount()); // still one row
        $row = $this->gateway->fetchOne('SELECT `name`, `score` FROM `widgets` WHERE `code` = ?', ['u1']);
        self::assertSame(['name' => 'Second', 'score' => 1], $row); // name updated, score untouched
    }

    /** update and delete return rows matched; null in where means IS NULL; an unchanged row still counts. */
    public function testUpdateAndDelete(): void
    {
        $this->addWidget('e1');
        $this->addWidget('e2');
        $first = $this->gateway->update('widgets', ['name' => 'Same'], ['code' => 'e1']); // changes the name
        $again = $this->gateway->update('widgets', ['name' => 'Same'], ['code' => 'e1']); // changes nothing
        self::assertSame(1, $first); // matched
        self::assertSame(1, $again); // unchanged row still counts as matched
        self::assertSame(2, $this->gateway->update('widgets', ['flag' => 1], ['note' => null])); // IS NULL
        self::assertSame(0, $this->gateway->update('widgets', ['flag' => 1], ['code' => 'nope'])); // no match
        self::assertSame(1, $this->gateway->delete('widgets', ['code' => 'e2']));
        self::assertSame(0, $this->gateway->delete('widgets', ['code' => 'e2'])); // already gone
        self::assertSame(1, $this->widgetCount());
    }

    /** An empty where is refused for update and delete. */
    public function testEmptyWhereRefused(): void
    {
        $this->expectException(InvalidQueryException::class);
        $this->gateway->delete('widgets', []);
    }

    /** transaction commits and returns the closure's result; the closure receives the gateway. */
    public function testTransactionCommits(): void
    {
        $result = $this->gateway->transaction(function (DatabaseGateway $db): string {
            self::assertTrue($db->inTransaction()); // inside
            $db->insert('widgets', ['code' => 't1', 'name' => 'Tx', 'score' => 1]);
            return 'done';
        });
        self::assertSame('done', $result);
        self::assertFalse($this->gateway->inTransaction()); // closed again
        self::assertSame(1, $this->widgetCount()); // kept
    }

    /** A throwing closure rolls back and the same exception comes out. */
    public function testTransactionRollsBackOnThrow(): void
    {
        $boom = new RuntimeException('boom'); // made-up failure
        try {
            $this->gateway->transaction(function (DatabaseGateway $db) use ($boom): void {
                $db->insert('widgets', ['code' => 't2', 'name' => 'Tx', 'score' => 1]);
                throw $boom;
            });
            self::fail('Expected the closure exception.');
        } catch (RuntimeException $e) {
            self::assertSame($boom, $e); // unchanged
        }
        self::assertFalse($this->gateway->inTransaction());
        self::assertSame(0, $this->widgetCount()); // undone
    }

    /** A failing inner transaction rolls back to its savepoint only; the outer one can still commit. */
    public function testNestedTransactionSavepoint(): void
    {
        $this->gateway->transaction(function (DatabaseGateway $outer): void {
            $outer->insert('widgets', ['code' => 'n1', 'name' => 'Outer', 'score' => 1]);
            try {
                $outer->transaction(function (DatabaseGateway $inner): void {
                    $inner->insert('widgets', ['code' => 'n2', 'name' => 'Inner', 'score' => 1]);
                    throw new RuntimeException('inner fails');
                });
            } catch (RuntimeException) {
                // the inner level is undone, the outer continues
            }
            $outer->transaction(function (DatabaseGateway $inner): void {
                $inner->insert('widgets', ['code' => 'n3', 'name' => 'Inner ok', 'score' => 1]); // released savepoint
            });
        });
        $codes = $this->gateway->fetchAll('SELECT `code` FROM `widgets` ORDER BY `id` ASC');
        self::assertSame([['code' => 'n1'], ['code' => 'n3']], $codes); // n2 was rolled back
    }

    /** An outer failure undoes even inner work that had been released. */
    public function testOuterRollbackUndoesReleasedInnerWork(): void
    {
        try {
            $this->gateway->transaction(function (DatabaseGateway $outer): void {
                $outer->transaction(function (DatabaseGateway $inner): void {
                    $inner->insert('widgets', ['code' => 'o1', 'name' => 'Inner', 'score' => 1]);
                });
                throw new RuntimeException('outer fails');
            });
            self::fail('Expected RuntimeException.');
        } catch (RuntimeException) {
            self::assertSame(0, $this->widgetCount()); // all undone
        }
    }

    /** Manual begin, commit and rollBack work, and commit or rollBack with nothing open is refused. */
    public function testManualTransactionControl(): void
    {
        $this->gateway->beginTransaction();
        self::assertTrue($this->gateway->inTransaction());
        $this->addWidget('p1');
        $this->gateway->rollBack();
        self::assertFalse($this->gateway->inTransaction());
        self::assertSame(0, $this->widgetCount());
        $this->gateway->beginTransaction();
        $this->addWidget('p2');
        $this->gateway->commit();
        self::assertSame(1, $this->widgetCount());
        try {
            $this->gateway->commit(); // nothing open
            self::fail('Expected TransactionException.');
        } catch (TransactionException) {
            $this->addToAssertionCount(1); // refused as expected
        }
        $this->expectException(TransactionException::class);
        $this->gateway->rollBack(); // nothing open
    }

    /** A unique clash maps to kind unique. */
    public function testUniqueViolation(): void
    {
        $this->addWidget('q1');
        $this->assertKind(ConstraintViolationException::KIND_UNIQUE, function (): void {
            $this->addWidget('q1');
        });
    }

    /** A missing parent maps to kind foreign_key, and deleting a referenced parent is refused too. */
    public function testForeignKeysEnforced(): void
    {
        $this->assertKind(ConstraintViolationException::KIND_FOREIGN_KEY, function (): void {
            $this->gateway->insert('parts', ['widget_id' => 9999, 'label' => 'Orphan']); // no such widget
        });
        $id = $this->addWidget('f1');
        $this->gateway->insert('parts', ['widget_id' => $id, 'label' => 'Child']);
        $this->assertKind(ConstraintViolationException::KIND_FOREIGN_KEY, function () use ($id): void {
            $this->gateway->delete('widgets', ['id' => $id]); // still referenced
        });
    }

    /** A CHECK rule maps to kind check. */
    public function testCheckViolation(): void
    {
        $this->assertKind(ConstraintViolationException::KIND_CHECK, function (): void {
            $this->gateway->insert('widgets', ['code' => 'k1', 'name' => 'Neg', 'score' => -5]);
        });
    }

    /** NULL in a required column maps to kind not_null. */
    public function testNotNullViolation(): void
    {
        $this->assertKind(ConstraintViolationException::KIND_NOT_NULL, function (): void {
            $this->gateway->insert('widgets', ['code' => 'z1', 'name' => null, 'score' => 1]);
        });
    }

    /** A constraint message carries the SQL text but never a bound value. */
    public function testMessagesNeverContainBoundValues(): void
    {
        $secret = 'secret.person@example.invalid'; // made-up value that must not leak
        $this->gateway->insert('widgets', ['code' => $secret, 'name' => 'First', 'score' => 1]);
        try {
            $this->gateway->insert('widgets', ['code' => $secret, 'name' => 'Second', 'score' => 1]);
            self::fail('Expected ConstraintViolationException.');
        } catch (ConstraintViolationException $e) {
            self::assertStringNotContainsString($secret, $e->getMessage()); // no bound value
            self::assertStringNotContainsString('Second', $e->getMessage()); // no other bound value
            self::assertStringContainsString('INSERT INTO', $e->getMessage()); // SQL text is there
        }
    }

    /**
     * Run $work, expect a ConstraintViolationException of the given kind, and check the connection still works.
     *
     * @param string   $kind Expected kind.
     * @param callable $work Code that must break the constraint.
     */
    private function assertKind(string $kind, callable $work): void
    {
        try {
            $work();
            self::fail('Expected ConstraintViolationException of kind ' . $kind . '.');
        } catch (ConstraintViolationException $e) {
            self::assertSame($kind, $e->kind()); // mapped kind
        }
        self::assertSame(1, (int) $this->gateway->fetchValue('SELECT ?', [1])); // still usable
    }

    /** A trusted script runs every statement, skips `--` lines, and keeps a semicolon that is not at a line end. */
    public function testExecuteScriptRunsStatementsWithLiterals(): void
    {
        $script = "-- header comment; with a semicolon\n"
            . "INSERT INTO widgets (code, name, score, note) VALUES ('s1', 'Script One', 1, 'a;b');\n"
            . "\n"
            . "-- another comment\n"
            . "INSERT INTO widgets (code, name, score) VALUES ('s2', 'Script Two', 2)"; // no closing semicolon
        $this->gateway->executeScript($script);
        self::assertSame(2, $this->widgetCount());
        self::assertSame('a;b', $this->gateway->fetchValue('SELECT `note` FROM `widgets` WHERE `code` = ?', ['s1']));
    }

    /** An empty or comment-only script does nothing. */
    public function testExecuteScriptWithNothingToRun(): void
    {
        $this->gateway->executeScript('');
        $this->gateway->executeScript("-- only a comment;\n\n");
        self::assertSame(0, $this->widgetCount());
    }

    /** A script error maps through the normal exception mapping and keeps the statement text. */
    public function testExecuteScriptMapsErrors(): void
    {
        $this->gateway->executeScript("INSERT INTO widgets (code, name, score) VALUES ('dup', 'D', 1);");
        try {
            $this->gateway->executeScript("INSERT INTO widgets (code, name, score) VALUES ('dup', 'D', 1);");
            self::fail('Expected ConstraintViolationException.');
        } catch (ConstraintViolationException $e) {
            self::assertSame(ConstraintViolationException::KIND_UNIQUE, $e->kind());
            self::assertStringContainsString('INSERT INTO widgets', $e->getMessage());
        }
        try {
            $this->gateway->executeScript('SELEKT nonsense;');
            self::fail('Expected QueryException.');
        } catch (QueryException $e) {
            self::assertStringContainsString('SELEKT nonsense', $e->getMessage());
        }
    }

    /** The script stops at the first failing statement; later statements do not run. */
    public function testExecuteScriptStopsAtFirstError(): void
    {
        $script = "INSERT INTO widgets (code, name, score) VALUES ('first', 'F', 1);\n"
            . "INSERT INTO widgets (code, name, score) VALUES ('bad', 'B', -1);\n"
            . "INSERT INTO widgets (code, name, score) VALUES ('third', 'T', 1);\n";
        try {
            $this->gateway->executeScript($script);
            self::fail('Expected ConstraintViolationException.');
        } catch (ConstraintViolationException $e) {
            self::assertSame(ConstraintViolationException::KIND_CHECK, $e->kind());
        }
        self::assertSame(1, $this->widgetCount()); // only the first row went in
    }
}
