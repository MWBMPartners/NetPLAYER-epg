<?php
/**
 * The one interface all code uses to reach a database (docs/DATABASE-DESIGN.md section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database;

/**
 * Gateway to one database. A parameter is int|float|string|bool|null|Blob. A where map is equality
 * joined by AND, null meaning IS NULL, and must not be empty.
 */
interface DatabaseGateway
{
    /** @return Engine The engine family in use. */
    public function engine(): Engine;

    /** @return Capabilities Facts about the connected server. */
    public function capabilities(): Capabilities;

    /**
     * Allowlist check, then backtick.
     *
     * @param string $name Table or column name.
     * @return string The backticked name.
     */
    public function quoteIdentifier(string $name): string;

    /**
     * @param string                                $sql    SQL with ? placeholders.
     * @param list<int|float|string|bool|Blob|null> $params Values in placeholder order.
     * @return int Rows matched.
     */
    public function execute(string $sql, array $params = []): int;

    /**
     * @param string                                $sql    SQL with ? placeholders.
     * @param list<int|float|string|bool|Blob|null> $params Values in placeholder order.
     * @return list<array<string, int|float|string|null>> Rows as associative arrays.
     */
    public function fetchAll(string $sql, array $params = []): array;

    /**
     * @param string                                $sql    SQL with ? placeholders.
     * @param list<int|float|string|bool|Blob|null> $params Values in placeholder order.
     * @return array<string, int|float|string|null>|null First row or null.
     */
    public function fetchOne(string $sql, array $params = []): ?array;

    /**
     * @param string                                $sql    SQL with ? placeholders.
     * @param list<int|float|string|bool|Blob|null> $params Values in placeholder order.
     * @return int|float|string|null First column of the first row.
     */
    public function fetchValue(string $sql, array $params = []): int|float|string|null;

    /**
     * @param string                                         $table Table name.
     * @param array<string, int|float|string|bool|Blob|null> $row   Column => value.
     * @return int The new id.
     */
    public function insert(string $table, array $row): int;

    /**
     * @param string                                        $table   Table name.
     * @param list<string>                                  $columns Column names.
     * @param list<list<int|float|string|bool|Blob|null>>   $rows    Values per row, in column order.
     * @return int Rows inserted.
     */
    public function insertMany(string $table, array $columns, array $rows): int;

    /**
     * @param string                                         $table           Table name.
     * @param array<string, int|float|string|bool|Blob|null> $row             Column => value.
     * @param list<string>                                   $conflictColumns Columns that identify an existing row.
     * @param list<string>                                   $updateColumns   Columns to overwrite when it exists.
     */
    public function upsert(string $table, array $row, array $conflictColumns, array $updateColumns): void;

    /**
     * @param string                                         $table Table name.
     * @param array<string, int|float|string|bool|Blob|null> $set   Column => new value.
     * @param array<string, int|float|string|bool|Blob|null> $where Column => required value (null = IS NULL).
     * @return int Rows matched.
     */
    public function update(string $table, array $set, array $where): int;

    /**
     * @param string                                         $table Table name.
     * @param array<string, int|float|string|bool|Blob|null> $where Column => required value (null = IS NULL).
     * @return int Rows deleted.
     */
    public function delete(string $table, array $where): int;

    /**
     * Runs $work($this) in a transaction and returns its result.
     *
     * @param callable(DatabaseGateway): mixed $work The database work.
     * @return mixed Whatever $work returns.
     */
    public function transaction(callable $work): mixed;

    /**
     * Runs a trusted SQL script one statement at a time (statements end with a semicolon at a line end; lines
     * starting with `--` are skipped; there is no quote-character check, so literals are allowed).
     *
     * ONLY for the migration runner and fixed driver set-up. Never pass it text that contains caller or user
     * values: it has no placeholders and no checks. Errors are mapped like any other (the message holds the
     * statement's SQL text, never bound values, because there are none).
     *
     * @param string $sql The script text.
     */
    public function executeScript(string $sql): void;

    /** Start a transaction. */
    public function beginTransaction(): void;

    /** Commit the open transaction. */
    public function commit(): void;

    /** Roll back the open transaction. */
    public function rollBack(): void;

    /** @return bool True while a transaction is open. */
    public function inTransaction(): bool;

    /** Close the connection. */
    public function close(): void;
}
