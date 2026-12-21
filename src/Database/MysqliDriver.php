<?php
/**
 * The MySQL and MariaDB driver for the database gateway (docs/DATABASE-DESIGN.md section 1).
 *
 * Uses only PHP's mysqli extension (no PDO, B8). Every value is bound through a prepared statement.
 * Error messages carry the SQL text, the engine code and the SQLSTATE, never bound values and never
 * the driver's own exception (its text can contain row values, B5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database;

use mysqli;
use mysqli_sql_exception;
use mysqli_stmt;
use NetPlayerEpg\Database\Exception\ConnectionException;
use NetPlayerEpg\Database\Exception\ConstraintViolationException;
use NetPlayerEpg\Database\Exception\DatabaseException;
use NetPlayerEpg\Database\Exception\InvalidQueryException;
use NetPlayerEpg\Database\Exception\QueryException;
use NetPlayerEpg\Database\Exception\RetryableException;
use NetPlayerEpg\Database\Exception\TransactionException;
use Throwable;

/**
 * Gateway for MySQL 8.0.19+ and MariaDB 10.6+.
 *
 * mysqli docs: https://www.php.net/manual/en/book.mysqli.php
 */
final class MysqliDriver implements DatabaseGateway
{
    /** Most prepared statements kept per connection (design rule 7). */
    private const STATEMENT_CACHE_LIMIT = 64;

    /** Times the outermost transaction closure is re-run after a deadlock or lock timeout. */
    private const MAX_RETRIES = 3;

    /** Session SQL mode set on every connection (design rule 4). */
    private const SQL_MODE = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY';

    /** @var mysqli The open connection. */
    private mysqli $mysqli;

    /** @var SqlBuilder Builds the SQL of the helper methods. */
    private SqlBuilder $builder;

    /** @var Capabilities Facts about the connected server. */
    private Capabilities $capabilities;

    /** @var array<string, mysqli_stmt> Prepared statements by SQL text, oldest first. */
    private array $statements = [];

    /** @var int Transaction nesting depth: 0 none, 1 outermost, 2 and up savepoints. */
    private int $depth = 0;

    /**
     * @var bool True after a deadlock (1213) inside an open transaction. MySQL has then rolled back the WHOLE
     *           transaction, so savepoints and earlier work are gone: queries and commit() must be refused.
     */
    private bool $aborted = false;

    /** @var bool True once close() has run. */
    private bool $closed = false;

    /**
     * Connect and prepare the session.
     *
     * @param array<mixed>  $config  Needs host, user, password, database (strings); optional port (int, default 3306),
     *                               tls (bool) and tls_ca (path to a CA file).
     * @param SchemaCatalog $catalog Allowed table and column names.
     * @throws ConnectionException When the config is incomplete, the server is unreachable or too old.
     */
    public function __construct(array $config, SchemaCatalog $catalog)
    {
        // Read the settings; the error text never contains their values (docs/SECRETS.md).
        $host = $this->stringSetting($config, 'host');
        $user = $this->stringSetting($config, 'user');
        $password = $this->stringSetting($config, 'password');
        $database = $this->stringSetting($config, 'database');
        $port = 3306; // default MySQL port
        if (isset($config['port']) && is_int($config['port'])) {
            $port = $config['port']; // caller's port
        }
        $tls = isset($config['tls']) && $config['tls'] === true; // TLS only when explicitly on
        $tlsCa = null; // optional CA file
        if (isset($config['tls_ca']) && is_string($config['tls_ca']) && $config['tls_ca'] !== '') {
            $tlsCa = $config['tls_ca'];
        }
        // Strict error reporting: failures become mysqli_sql_exception. Docs: https://www.php.net/manual/en/function.mysqli-report.php
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $mysqli = mysqli_init(); // unconnected handle
        if ($mysqli === false) {
            throw new ConnectionException('Cannot create a MySQLi handle.');
        }
        $flags = MYSQLI_CLIENT_FOUND_ROWS; // "rows matched" like SQLite, so an unchanged row still counts
        try {
            $mysqli->options(MYSQLI_OPT_INT_AND_FLOAT_NATIVE, 1); // numbers come back as PHP int and float
            $mysqli->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5); // give up connecting after 5 seconds
            if ($tls) {
                $flags = $flags | MYSQLI_CLIENT_SSL; // encrypt the connection
                if ($tlsCa !== null) {
                    $mysqli->ssl_set('', '', $tlsCa, '', ''); // verify the server against this CA file
                }
            }
            $mysqli->real_connect($host, $user, $password, $database, $port, null, $flags); // open the connection
            $mysqli->set_charset('utf8mb4'); // full Unicode
        } catch (mysqli_sql_exception $e) {
            // Only the code and SQLSTATE are reported: the driver's text can name the host and user.
            throw new ConnectionException('Cannot connect to the database (error ' . (int) $e->getCode() . ', SQLSTATE ' . $e->getSqlState() . ').');
        }
        $this->mysqli = $mysqli; // keep the handle
        $serverVersion = (string) $mysqli->server_info; // for example "8.4.3" or "11.4.4-MariaDB-ubu2404"
        $mariaDb = SqlBuilder::isMariaDb($serverVersion); // flavour decides the upsert form
        $this->assertVersion($serverVersion, $mariaDb); // refuse servers that are too old
        // Fixed set-up statement: the only SQL here with literals (design rule 2). No time function is used.
        try {
            $mysqli->query("SET time_zone = '+00:00', sql_mode = '" . self::SQL_MODE . "'");
        } catch (mysqli_sql_exception $e) {
            throw new ConnectionException('Cannot set up the database session (error ' . (int) $e->getCode() . ').');
        }
        $this->capabilities = new Capabilities(false, true, true, true, 65535, 63, $serverVersion); // design section 1
        $this->builder = new SqlBuilder($catalog, Engine::MySql, $mariaDb, 65535); // upsert flavour and chunk size
    }

    /**
     * Build a driver using the repository's schema.json as the name allowlist.
     *
     * @param array<mixed> $config Same settings as the constructor.
     * @return self
     */
    public static function fromConfig(array $config): self
    {
        // _sql/schema/schema.json sits two folders above src/Database. Docs: https://www.php.net/manual/en/language.constants.magic.php
        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'schema.json';
        return new self($config, SchemaCatalog::fromFile($path));
    }

    /** @return Engine The engine family in use. */
    public function engine(): Engine
    {
        return Engine::MySql; // MariaDB counts as the MySQL family
    }

    /** @return Capabilities Facts about the connected server. */
    public function capabilities(): Capabilities
    {
        return $this->capabilities;
    }

    /**
     * @param string $name Table or column name.
     * @return string The backticked name.
     */
    public function quoteIdentifier(string $name): string
    {
        return $this->builder->quoteIdentifier($name); // allowlist check, then backtick
    }

    /**
     * @param string                                $sql    SQL with ? placeholders.
     * @param list<int|float|string|bool|Blob|null> $params Values in placeholder order.
     * @return int Rows matched.
     */
    public function execute(string $sql, array $params = []): int
    {
        SqlBuilder::assertSafe($sql, $params); // caller SQL gets the same checks as built SQL
        $outcome = $this->run($sql, $params); // run it
        // A statement that returned rows reports the row count instead of "affected".
        if ($outcome['hasResult']) {
            return count($outcome['rows']);
        }
        return $outcome['affected'];
    }

    /**
     * @param string                                $sql    SQL with ? placeholders.
     * @param list<int|float|string|bool|Blob|null> $params Values in placeholder order.
     * @return list<array<string, int|float|string|null>> Rows as associative arrays.
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        SqlBuilder::assertSafe($sql, $params); // same checks as built SQL
        return $this->run($sql, $params)['rows'];
    }

    /**
     * @param string                                $sql    SQL with ? placeholders.
     * @param list<int|float|string|bool|Blob|null> $params Values in placeholder order.
     * @return array<string, int|float|string|null>|null First row or null.
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $rows = $this->fetchAll($sql, $params); // all rows (callers page big reads, design rule 7)
        if ($rows === []) {
            return null; // nothing matched
        }
        return $rows[0]; // the first row
    }

    /**
     * @param string                                $sql    SQL with ? placeholders.
     * @param list<int|float|string|bool|Blob|null> $params Values in placeholder order.
     * @return int|float|string|null First column of the first row.
     */
    public function fetchValue(string $sql, array $params = []): int|float|string|null
    {
        $row = $this->fetchOne($sql, $params); // first row
        if ($row === null) {
            return null; // no row
        }
        foreach ($row as $value) {
            return $value; // the first column
        }
        return null; // a row with no columns cannot happen, but stay total
    }

    /**
     * @param string                                         $table Table name.
     * @param array<string, int|float|string|bool|Blob|null> $row   Column => value.
     * @return int The new id.
     */
    public function insert(string $table, array $row): int
    {
        $statement = $this->builder->insert($table, $row); // validated SQL
        return $this->run($statement['sql'], $statement['params'])['insertId']; // AUTO_INCREMENT value
    }

    /**
     * @param string                                      $table   Table name.
     * @param list<string>                                $columns Column names.
     * @param list<list<int|float|string|bool|Blob|null>> $rows    Values per row, in column order.
     * @return int Rows inserted.
     */
    public function insertMany(string $table, array $columns, array $rows): int
    {
        $statements = $this->builder->insertMany($table, $columns, $rows); // one statement per chunk
        // Several chunks must succeed or fail together.
        if (count($statements) > 1 && !$this->inTransaction()) {
            $result = $this->transaction(function () use ($statements): int {
                return $this->runChunks($statements); // all chunks in one transaction
            });
            return (int) $result;
        }
        return $this->runChunks($statements);
    }

    /**
     * @param string                                         $table           Table name.
     * @param array<string, int|float|string|bool|Blob|null> $row             Column => value.
     * @param list<string>                                   $conflictColumns Columns that identify an existing row.
     * @param list<string>                                   $updateColumns   Columns to overwrite when it exists.
     */
    public function upsert(string $table, array $row, array $conflictColumns, array $updateColumns): void
    {
        $statement = $this->builder->upsert($table, $row, $conflictColumns, $updateColumns); // MySQL or MariaDB form
        $this->run($statement['sql'], $statement['params']); // run it
    }

    /**
     * @param string                                         $table Table name.
     * @param array<string, int|float|string|bool|Blob|null> $set   Column => new value.
     * @param array<string, int|float|string|bool|Blob|null> $where Column => required value (null = IS NULL).
     * @return int Rows matched.
     */
    public function update(string $table, array $set, array $where): int
    {
        $statement = $this->builder->update($table, $set, $where); // validated SQL
        return $this->run($statement['sql'], $statement['params'])['affected']; // matched, thanks to FOUND_ROWS
    }

    /**
     * @param string                                         $table Table name.
     * @param array<string, int|float|string|bool|Blob|null> $where Column => required value (null = IS NULL).
     * @return int Rows deleted.
     */
    public function delete(string $table, array $where): int
    {
        $statement = $this->builder->delete($table, $where); // validated SQL
        return $this->run($statement['sql'], $statement['params'])['affected'];
    }

    /**
     * Run a trusted SQL script one statement at a time. ONLY for the migration runner and fixed set-up: the
     * script may contain literals and nothing is checked or bound (design section 3).
     *
     * @param string $sql The script text.
     */
    public function executeScript(string $sql): void
    {
        try {
            foreach (SqlScript::split($sql) as $statement) {
                $this->exec($statement); // plain query; errors are mapped by exec()
            }
        } finally {
            // DDL may have changed tables that cached statements refer to: start with a clean cache.
            foreach (array_keys($this->statements) as $cached) {
                $this->forget((string) $cached); // close and drop it
            }
        }
    }

    /**
     * Runs $work($this) in a transaction and returns its result.
     *
     * Nested calls use savepoints. The outermost call re-runs the closure (up to 3 more times, after a random
     * 50 to 250 ms pause) when it fails with RetryableException, so the closure must not do non-database work.
     *
     * @param callable(DatabaseGateway): mixed $work The database work.
     * @return mixed Whatever $work returns.
     */
    public function transaction(callable $work): mixed
    {
        // Nested: a savepoint, no retry (only the outermost call can safely re-run everything).
        if ($this->depth > 0) {
            return $this->nested($work);
        }
        $retries = 0; // retries used so far
        while (true) {
            $this->beginTransaction(); // BEGIN
            try {
                $result = $work($this); // the caller's work
                $this->commit(); // COMMIT (a deadlock can surface here too)
                return $result;
            } catch (Throwable $error) {
                $this->abandon(); // roll back whatever is open, never masking $error
                // Only a deadlock or lock timeout is worth another go, and only a few times.
                if ($error instanceof RetryableException && $retries < self::MAX_RETRIES) {
                    $retries++; // count this retry
                    usleep(random_int(50000, 250000)); // random pause of 50 to 250 ms
                    continue;
                }
                throw $error; // unchanged
            }
        }
    }

    /** Start a transaction. */
    public function beginTransaction(): void
    {
        // Manual begin is for the outermost level only; nesting goes through transaction().
        if ($this->depth > 0) {
            throw new TransactionException('A transaction is already open.');
        }
        $this->exec('START TRANSACTION'); // fixed statement; mysqli::begin_transaction would do the same
        $this->depth = 1; // outermost level open
    }

    /** Commit the open transaction. */
    public function commit(): void
    {
        // Only the outermost level can be committed by hand.
        if ($this->depth !== 1) {
            throw new TransactionException('No open transaction to commit.');
        }
        // A deadlock already rolled the whole transaction back: clean up and say so, never pretend to commit.
        if ($this->aborted) {
            $this->abandon(); // closes the level, clears the flag and sends a harmless ROLLBACK
            throw new TransactionException('The transaction was rolled back by a deadlock and cannot be committed.');
        }
        try {
            $this->exec('COMMIT'); // make the work permanent
        } finally {
            $this->depth = 0; // after a failed commit the server has rolled back
        }
    }

    /** Roll back the open transaction. */
    public function rollBack(): void
    {
        // Only the outermost level can be rolled back by hand.
        if ($this->depth !== 1) {
            throw new TransactionException('No open transaction to roll back.');
        }
        try {
            $this->exec('ROLLBACK'); // throw the work away (allowed even after a deadlock)
        } finally {
            $this->depth = 0; // closed either way
            $this->aborted = false; // a new transaction starts clean
        }
    }

    /** @return bool True while a transaction is open. */
    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    /** Close the connection. */
    public function close(): void
    {
        // Closing twice is harmless.
        if ($this->closed) {
            return;
        }
        $this->closed = true; // mark first
        $this->depth = 0; // the server drops an open transaction with the connection
        $this->aborted = false; // nothing is open any more
        foreach ($this->statements as $statement) {
            try {
                $statement->close(); // free the server-side statement
            } catch (Throwable $ignored) {
                // The connection is going away anyway.
            }
        }
        $this->statements = []; // empty the cache
        $this->mysqli->close(); // close the connection
    }

    /**
     * Run several built statements and add up the rows.
     *
     * @param list<array{sql: string, params: list<int|float|string|bool|Blob|null>}> $statements Built statements.
     * @return int Rows inserted.
     */
    private function runChunks(array $statements): int
    {
        $total = 0; // rows inserted so far
        foreach ($statements as $statement) {
            $total += $this->run($statement['sql'], $statement['params'])['affected']; // add this chunk
        }
        return $total;
    }

    /**
     * Run $work inside a savepoint.
     *
     * @param callable(DatabaseGateway): mixed $work The database work.
     * @return mixed Whatever $work returns.
     */
    private function nested(callable $work): mixed
    {
        $this->depth++; // one level deeper
        $name = 'sp_' . $this->depth; // savepoint name, fixed shape
        try {
            $this->exec('SAVEPOINT ' . $name); // mark the point
            $result = $work($this); // the caller's work
            $this->exec('RELEASE SAVEPOINT ' . $name); // keep the work, forget the mark
            $this->depth--; // back up a level
            return $result;
        } catch (Throwable $error) {
            // Undo back to the mark. After a deadlock the server has already rolled everything back, so ignore failures.
            try {
                $this->exec('ROLLBACK TO SAVEPOINT ' . $name);
                $this->exec('RELEASE SAVEPOINT ' . $name);
            } catch (Throwable $ignored) {
                // The original error is the one that matters.
            }
            $this->depth--; // back up a level
            throw $error; // unchanged
        }
    }

    /** Roll back the open transaction after a failure, never throwing. */
    private function abandon(): void
    {
        $this->depth = 0; // whatever happens, we consider it closed
        $this->aborted = false; // a new transaction starts clean
        try {
            $this->mysqli->query('ROLLBACK'); // fixed statement
        } catch (Throwable $ignored) {
            // The connection may be gone; the caller sees the original error.
        }
    }

    /**
     * Refuse work inside a transaction that a deadlock has already rolled back on the server.
     *
     * @param string $sql The statement about to run; a plain ROLLBACK is always allowed.
     * @throws TransactionException When the current transaction is aborted.
     */
    private function assertNotAborted(string $sql): void
    {
        // Only a deadlock can set the flag, and only ROLLBACK may run while it is set.
        if ($this->aborted && $sql !== 'ROLLBACK') {
            throw new TransactionException('The transaction was rolled back by a deadlock; roll back and start again.');
        }
    }

    /**
     * Run a fixed statement that has no values (transaction control, savepoints).
     *
     * @param string $sql Fixed SQL text.
     */
    private function exec(string $sql): void
    {
        $this->assertNotAborted($sql); // a dead transaction accepts nothing but ROLLBACK
        try {
            $this->mysqli->query($sql); // Docs: https://www.php.net/manual/en/mysqli.query.php
        } catch (mysqli_sql_exception $e) {
            throw $this->mapException($e, $sql);
        }
    }

    /**
     * Prepare, bind, execute and read one statement.
     *
     * @param string                                $sql    SQL with ? placeholders (already checked).
     * @param list<int|float|string|bool|Blob|null> $params Values in placeholder order.
     * @return array{affected: int, insertId: int, hasResult: bool, rows: list<array<string, int|float|string|null>>}
     */
    private function run(string $sql, array $params): array
    {
        $this->assertNotAborted($sql); // a dead transaction accepts no queries
        try {
            $statement = $this->statement($sql); // cached or newly prepared
            $this->bind($statement, $params); // attach the values
            $statement->execute(); // run it
            $rows = []; // result rows, if any
            $hasResult = false; // true for SELECT-like statements
            if ($statement->field_count > 0) {
                $hasResult = true; // there is a result set
                $result = $statement->get_result(); // Docs: https://www.php.net/manual/en/mysqli-stmt.get-result.php
                if ($result !== false) {
                    foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
                        $rows[] = $this->cleanRow($row); // keep only int, float, string and null
                    }
                    $result->free(); // release the buffered result
                }
            }
            $affected = (int) $statement->affected_rows; // rows matched (FOUND_ROWS), or -1 for a SELECT
            $insertId = (int) $statement->insert_id; // AUTO_INCREMENT value of an insert
            return ['affected' => $affected, 'insertId' => $insertId, 'hasResult' => $hasResult, 'rows' => $rows];
        } catch (mysqli_sql_exception $e) {
            $this->forget($sql); // a statement that failed is not reused
            throw $this->mapException($e, $sql);
        }
    }

    /**
     * Get a prepared statement from the cache or prepare it.
     *
     * @param string $sql SQL text.
     * @return mysqli_stmt
     */
    private function statement(string $sql): mysqli_stmt
    {
        if (isset($this->statements[$sql])) {
            return $this->statements[$sql]; // reuse
        }
        // Keep at most 64: drop the oldest first.
        if (count($this->statements) >= self::STATEMENT_CACHE_LIMIT) {
            $this->forget((string) array_key_first($this->statements)); // count >= 64, so a key exists
        }
        $statement = $this->mysqli->prepare($sql); // Docs: https://www.php.net/manual/en/mysqli.prepare.php
        // With strict reporting a failure throws, so false cannot happen; stay total anyway.
        if ($statement === false) {
            throw new QueryException('Database could not prepare a statement: ' . $sql);
        }
        $this->statements[$sql] = $statement; // remember it
        return $statement;
    }

    /**
     * Drop one statement from the cache and close it.
     *
     * @param string $sql SQL text.
     */
    private function forget(string $sql): void
    {
        if (!isset($this->statements[$sql])) {
            return; // not cached
        }
        $statement = $this->statements[$sql];
        unset($this->statements[$sql]); // remove first so a failing close cannot leave it behind
        try {
            $statement->close(); // free it on the server
        } catch (Throwable $ignored) {
            // Nothing more to do.
        }
    }

    /**
     * Bind values by PHP type (design rule 1).
     *
     * @param mysqli_stmt                           $statement Prepared statement.
     * @param list<int|float|string|bool|Blob|null> $params    Values in placeholder order.
     */
    private function bind(mysqli_stmt $statement, array $params): void
    {
        if ($params === []) {
            return; // nothing to bind
        }
        $types = ''; // one letter per value
        $values = []; // values to bind (Blobs become null here)
        $longData = []; // position => bytes, sent separately
        foreach ($params as $index => $param) {
            if ($param instanceof Blob) {
                if ($param->bytes === '') {
                    $types .= 's'; // an empty blob is just an empty string
                    $values[] = '';
                } else {
                    $types .= 'b'; // binary: sent with send_long_data
                    $values[] = null;
                    $longData[$index] = $param->bytes;
                }
            } elseif (is_bool($param)) {
                $types .= 'i'; // bool as 0 or 1
                $values[] = (int) $param;
            } elseif (is_int($param)) {
                $types .= 'i';
                $values[] = $param;
            } elseif (is_float($param)) {
                $types .= 'd';
                $values[] = $param;
            } else {
                $types .= 's'; // text, and null (bound as SQL NULL)
                $values[] = $param;
            }
        }
        $statement->bind_param($types, ...$values); // Docs: https://www.php.net/manual/en/mysqli-stmt.bind-param.php
        foreach ($longData as $position => $bytes) {
            $statement->send_long_data($position, $bytes); // Docs: https://www.php.net/manual/en/mysqli-stmt.send-long-data.php
        }
    }

    /**
     * Keep only the value types the interface promises.
     *
     * @param array<mixed> $row One fetched row.
     * @return array<string, int|float|string|null>
     */
    private function cleanRow(array $row): array
    {
        $clean = []; // result
        foreach ($row as $name => $value) {
            if ($value === null || is_int($value) || is_float($value) || is_string($value)) {
                $clean[(string) $name] = $value; // already fine
            } else {
                $clean[(string) $name] = (string) json_encode($value); // never expected; stay total
            }
        }
        return $clean;
    }

    /**
     * Turn a mysqli exception into one of the gateway's exceptions (design error model).
     *
     * The message holds the SQL text, the engine code and the SQLSTATE. It never holds bound values and the
     * driver's exception is NOT chained, because its text can contain row values (B5).
     *
     * @param mysqli_sql_exception $e   The driver's exception.
     * @param string               $sql The SQL text that failed.
     * @return DatabaseException
     */
    private function mapException(mysqli_sql_exception $e, string $sql): DatabaseException
    {
        $code = (int) $e->getCode(); // MySQL or MariaDB error number
        $text = 'Database error ' . $code . ' (SQLSTATE ' . $e->getSqlState() . ') while running: ' . $sql;
        if ($code === 1062) {
            return new ConstraintViolationException($text, ConstraintViolationException::KIND_UNIQUE, $code);
        }
        if ($code === 1451 || $code === 1452) {
            return new ConstraintViolationException($text, ConstraintViolationException::KIND_FOREIGN_KEY, $code);
        }
        if (in_array($code, [3819, 4025, 1406, 1366], true)) {
            return new ConstraintViolationException($text, ConstraintViolationException::KIND_CHECK, $code);
        }
        if ($code === 1048) {
            return new ConstraintViolationException($text, ConstraintViolationException::KIND_NOT_NULL, $code);
        }
        if ($code === 1213 || $code === 1205) {
            // 1213 (deadlock): the server rolled back the WHOLE transaction, not just this statement.
            // 1205 (lock wait timeout): only this statement failed; the transaction goes on.
            if ($code === 1213 && $this->depth > 0) {
                $this->aborted = true; // later work in this transaction must be refused
            }
            return new RetryableException($text, $code); // deadlock or lock wait timeout
        }
        // Lost or unreachable connection (client errors 2002, 2003, 2006, 2013, 2055).
        if (in_array($code, [2002, 2003, 2006, 2013, 2055], true)) {
            return new ConnectionException($text, $code);
        }
        return new QueryException($text, $code); // anything else
    }

    /**
     * Read a required text setting.
     *
     * @param array<mixed> $config Settings.
     * @param string       $key    Setting name.
     * @return string
     * @throws ConnectionException When missing; the message names the key only, never a value.
     */
    private function stringSetting(array $config, string $key): string
    {
        if (!isset($config[$key]) || !is_string($config[$key])) {
            throw new ConnectionException('Database config needs a text setting named ' . $key . '.');
        }
        return $config[$key];
    }

    /**
     * Refuse servers older than MySQL 8.0.19 or MariaDB 10.6.
     *
     * @param string $serverVersion Version text from the server.
     * @param bool   $mariaDb       True for MariaDB.
     * @throws ConnectionException When too old or unreadable.
     */
    private function assertVersion(string $serverVersion, bool $mariaDb): void
    {
        $text = $serverVersion; // text to read the numbers from
        // Older MariaDB clients prefix "5.5.5-" for protocol reasons; the real version follows.
        if (str_starts_with($text, '5.5.5-')) {
            $text = substr($text, 6);
        }
        if (preg_match('/^(\d+)\.(\d+)\.(\d+)/', $text, $found) !== 1) {
            throw new ConnectionException('Cannot read the database server version.');
        }
        $number = ((int) $found[1] * 1000000) + ((int) $found[2] * 1000) + (int) $found[3]; // 8.0.19 -> 8000019
        $minimum = 8000019; // MySQL 8.0.19
        if ($mariaDb) {
            $minimum = 10006000; // MariaDB 10.6.0
        }
        if ($number < $minimum) {
            $this->mysqli->close(); // do not keep a connection we refuse
            throw new ConnectionException('The database server version is too old (needs MySQL 8.0.19 or MariaDB 10.6).');
        }
    }
}
