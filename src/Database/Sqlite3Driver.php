<?php
/**
 * The SQLite version of the database gateway, built on ext sqlite3 only (no PDO).
 *
 * Follows docs/DATABASE-DESIGN.md section 1: prepared statements with positional ? marks, allowlisted
 * identifiers, connection set-up (rule 4), transactions with savepoints and retry (rule 6), pitfalls
 * (rule 7) and the SQLite column of the error-model table.
 * PHP docs: https://www.php.net/manual/en/book.sqlite3.php
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database;

use Closure;
use NetPlayerEpg\Database\Exception\ConnectionException;
use NetPlayerEpg\Database\Exception\ConstraintViolationException;
use NetPlayerEpg\Database\Exception\DatabaseException;
use NetPlayerEpg\Database\Exception\InvalidQueryException;
use NetPlayerEpg\Database\Exception\QueryException;
use NetPlayerEpg\Database\Exception\RetryableException;
use NetPlayerEpg\Database\Exception\TransactionException;
use SQLite3;
use Throwable;

/**
 * Gateway to one SQLite database file (or an in-memory database for tests).
 */
final class Sqlite3Driver implements DatabaseGateway
{
    /** Name that asks SQLite for a throw-away in-memory database. */
    public const MEMORY = ':memory:';

    /** Oldest SQLite that supports STRICT tables. */
    private const MINIMUM_VERSION = '3.37.0';

    /** Most placeholders in one statement (SQLite default since 3.32). */
    private const MAX_PLACEHOLDERS = 32766;

    /** How many times the outermost transaction is re-run after a retryable failure. */
    private const MAX_RETRIES = 3;

    /** Shortest pause before a re-run, in microseconds (50 ms). */
    private const PAUSE_MIN_MICROSECONDS = 50000;

    /** Longest pause before a re-run, in microseconds (250 ms). */
    private const PAUSE_MAX_MICROSECONDS = 250000;

    /** SQLite result code: a constraint was broken. https://www.sqlite.org/rescode.html */
    private const CODE_CONSTRAINT = 19;

    /** SQLite result code: the database file is busy. */
    private const CODE_BUSY = 5;

    /** SQLite result code: a table in the database is locked. */
    private const CODE_LOCKED = 6;

    /** Longest SQL text copied into an error message, in bytes. */
    private const MAX_SQL_IN_MESSAGE = 500;

    /** @var SQLite3|null The open connection, or null once closed. */
    private ?SQLite3 $db = null;

    /** @var int How many transaction levels are open (0 = none, 1 = BEGIN, 2+ = savepoints). */
    private int $depth = 0;

    /** @var SqlBuilder Builds the helper-method SQL. */
    private SqlBuilder $builder;

    /** @var Closure(int): void Pauses for that many microseconds. */
    private Closure $sleeper;

    /** @var string Version text such as "3.46.1". */
    private string $serverVersion;

    /**
     * @param string        $path          File path, or ':memory:' for tests.
     * @param SchemaCatalog $catalog       Names the helper methods may use.
     * @param Clock         $clock         Source of "now" for callers (the database never makes times).
     * @param int           $busyTimeoutMs How long to wait for a lock before giving up, in milliseconds.
     * @param callable|null $sleeper       Test hook: fn(int $microseconds): void; defaults to usleep.
     * @throws ConnectionException When SQLite is too old or the file cannot be opened.
     */
    public function __construct(
        string $path,
        SchemaCatalog $catalog,
        private readonly Clock $clock,
        int $busyTimeoutMs = 5000,
        ?callable $sleeper = null,
    ) {
        // Check the library version first. Docs: https://www.php.net/manual/en/sqlite3.version.php
        $versionInfo = SQLite3::version();
        $this->serverVersion = $versionInfo['versionString'];
        if (version_compare($this->serverVersion, self::MINIMUM_VERSION, '<')) {
            throw new ConnectionException('SQLite ' . self::MINIMUM_VERSION . ' or newer is required.');
        }
        // Choose the pause function: the test's, or the real one.
        if ($sleeper === null) {
            $this->sleeper = static function (int $microseconds): void {
                usleep($microseconds); // real pause
            };
        } else {
            $this->sleeper = Closure::fromCallable($sleeper); // test-supplied pause
        }
        $this->builder = new SqlBuilder($catalog, Engine::Sqlite, false, self::MAX_PLACEHOLDERS);
        $this->db = $this->open($path, $busyTimeoutMs); // connect and set up (rule 4)
    }

    /** Close the connection if the object is thrown away. */
    public function __destruct()
    {
        $this->close(); // release the file
    }

    /** @return Clock The injected clock, for callers that stamp rows (rule 8). */
    public function clock(): Clock
    {
        return $this->clock; // hand back the injected clock
    }

    /** @return Engine Always SQLite. */
    public function engine(): Engine
    {
        return Engine::Sqlite; // this driver only speaks SQLite
    }

    /** @return Capabilities Facts about this SQLite. */
    public function capabilities(): Capabilities
    {
        // SQLite: DDL is transactional, one writer at a time, no SKIP LOCKED, savepoints yes.
        return new Capabilities(true, false, false, true, self::MAX_PLACEHOLDERS, 63, $this->serverVersion);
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
        SqlBuilder::assertSafe($sql, $params); // caller SQL must follow rules 1 and 2
        return $this->write($sql, $params); // run it as a write
    }

    /**
     * @param string                                $sql    SQL with ? placeholders.
     * @param list<int|float|string|bool|Blob|null> $params Values in placeholder order.
     * @return list<array<string, int|float|string|null>> Rows as associative arrays.
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        SqlBuilder::assertSafe($sql, $params); // caller SQL must follow rules 1 and 2
        return $this->read($sql, $params, 0); // 0 = no row limit
    }

    /**
     * @param string                                $sql    SQL with ? placeholders.
     * @param list<int|float|string|bool|Blob|null> $params Values in placeholder order.
     * @return array<string, int|float|string|null>|null First row or null.
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        SqlBuilder::assertSafe($sql, $params); // caller SQL must follow rules 1 and 2
        $rows = $this->read($sql, $params, 1); // stop after the first row
        if ($rows === []) {
            return null; // no rows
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
        $row = $this->fetchOne($sql, $params); // validates the SQL too
        if ($row === null) {
            return null; // no rows
        }
        foreach ($row as $value) {
            return $value; // the first column
        }
        return null; // a row with no columns
    }

    /**
     * @param string                                         $table Table name.
     * @param array<string, int|float|string|bool|Blob|null> $row   Column => value.
     * @return int The new id.
     */
    public function insert(string $table, array $row): int
    {
        $statement = $this->builder->insert($table, $row); // validated SQL
        $this->write($statement['sql'], $statement['params']); // one statement, one row (rule 7)
        return $this->connection()->lastInsertRowID(); // id SQLite just made
    }

    /**
     * @param string                                      $table   Table name.
     * @param list<string>                                $columns Column names.
     * @param list<list<int|float|string|bool|Blob|null>> $rows    Values per row, in column order.
     * @return int Rows inserted.
     */
    public function insertMany(string $table, array $columns, array $rows): int
    {
        $statements = $this->builder->insertMany($table, $columns, $rows); // chunked and validated
        // All chunks go in one transaction, so a failure leaves nothing half written.
        $total = $this->transaction(function () use ($statements): int {
            $count = 0; // rows inserted so far
            foreach ($statements as $statement) {
                $count += $this->write($statement['sql'], $statement['params']); // add this chunk
            }
            return $count;
        });
        return (int) $total; // the closure returns an int
    }

    /**
     * @param string                                         $table           Table name.
     * @param array<string, int|float|string|bool|Blob|null> $row             Column => value.
     * @param list<string>                                   $conflictColumns Columns that identify an existing row.
     * @param list<string>                                   $updateColumns   Columns to overwrite when it exists.
     */
    public function upsert(string $table, array $row, array $conflictColumns, array $updateColumns): void
    {
        $statement = $this->builder->upsert($table, $row, $conflictColumns, $updateColumns); // validated SQL
        $this->write($statement['sql'], $statement['params']); // run it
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
        return $this->write($statement['sql'], $statement['params']); // rows matched
    }

    /**
     * @param string                                         $table Table name.
     * @param array<string, int|float|string|bool|Blob|null> $where Column => required value (null = IS NULL).
     * @return int Rows deleted.
     */
    public function delete(string $table, array $where): int
    {
        $statement = $this->builder->delete($table, $where); // validated SQL
        return $this->write($statement['sql'], $statement['params']); // rows deleted
    }

    /**
     * Run a trusted SQL script one statement at a time. ONLY for the migration runner and fixed set-up: the
     * script may contain literals and nothing is checked or bound (design section 3).
     *
     * @param string $sql The script text.
     */
    public function executeScript(string $sql): void
    {
        $db = $this->connection(); // the open connection
        foreach (SqlScript::split($sql) as $statement) {
            try {
                $db->exec($statement); // run it; exceptions are on. Docs: https://www.php.net/manual/en/sqlite3.exec.php
            } catch (Throwable) {
                throw $this->mapError($statement); // map the engine's error; the original is not chained
            }
        }
    }

    /**
     * Run $work($this) in a transaction. Inside another transaction it becomes a savepoint. If the outermost
     * call fails with RetryableException, the whole closure is re-run up to three times after a random pause.
     *
     * @param callable(DatabaseGateway): mixed $work The database work.
     * @return mixed Whatever $work returns.
     */
    public function transaction(callable $work): mixed
    {
        // Nested calls never retry: only the outermost call owns the write lock.
        if ($this->depth > 0) {
            return $this->runLevel($work); // savepoint
        }
        $retries = 0; // re-runs used so far
        while (true) {
            try {
                return $this->runLevel($work); // BEGIN IMMEDIATE ... COMMIT
            } catch (RetryableException $e) {
                // Give up once the limit is used.
                if ($retries >= self::MAX_RETRIES) {
                    throw $e; // out of retries
                }
                $retries++; // count this re-run
                ($this->sleeper)(random_int(self::PAUSE_MIN_MICROSECONDS, self::PAUSE_MAX_MICROSECONDS)); // pause
            }
        }
    }

    /** Start a transaction (BEGIN IMMEDIATE), or a savepoint when one is already open. */
    public function beginTransaction(): void
    {
        $this->beginLevel(); // see beginLevel
    }

    /** Commit the open transaction (or release the innermost savepoint). */
    public function commit(): void
    {
        $this->commitLevel(); // see commitLevel
    }

    /** Roll back the open transaction (or the innermost savepoint). */
    public function rollBack(): void
    {
        $this->rollBackLevel(); // see rollBackLevel
    }

    /** @return bool True while a transaction is open. */
    public function inTransaction(): bool
    {
        return $this->depth > 0; // any open level counts
    }

    /** Close the connection. */
    public function close(): void
    {
        // Already closed: nothing to do.
        if ($this->db === null) {
            return;
        }
        $this->db->close(); // closing also discards an uncommitted transaction
        $this->db = null; // later calls throw ConnectionException
        $this->depth = 0; // no levels remain
    }

    /**
     * Open the file and apply the set-up of design rule 4.
     *
     * @param string $path          File path or ':memory:'.
     * @param int    $busyTimeoutMs Lock wait in milliseconds.
     * @return SQLite3 The ready connection.
     * @throws ConnectionException When it cannot be opened.
     */
    private function open(string $path, int $busyTimeoutMs): SQLite3
    {
        // Rule A20: a database file must never sit under a folder named public_html (web-reachable).
        if ($path !== self::MEMORY) {
            $segments = preg_split('#[/\\\\]+#', $path); // split on / and \ . Docs: https://www.php.net/manual/en/function.preg-split.php
            if ($segments === false) {
                throw new ConnectionException('Cannot check the SQLite database path.'); // path not echoed
            }
            foreach ($segments as $segment) {
                if ($segment === 'public_html') {
                    throw new ConnectionException('The SQLite database must not be inside a public_html folder.'); // path not echoed
                }
            }
        }
        // An existing file must be private to its owner: no access bits for group or others.
        if ($path !== self::MEMORY && file_exists($path)) {
            $mode = fileperms($path); // permission bits. Docs: https://www.php.net/manual/en/function.fileperms.php
            if ($mode === false || ($mode & 0077) !== 0) {
                throw new ConnectionException('The SQLite database file is accessible to group or others; run chmod 0600 on it.'); // path not echoed
            }
        }
        // A real file is created first with owner-only rights (mode 0600).
        if ($path !== self::MEMORY && !file_exists($path)) {
            if (!is_dir(dirname($path)) || !touch($path) || !chmod($path, 0600)) {
                throw new ConnectionException('Cannot create the SQLite database file.'); // path not echoed
            }
        }
        try {
            // Docs: https://www.php.net/manual/en/sqlite3.construct.php
            $db = new SQLite3($path, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
            $db->enableExceptions(true); // errors become exceptions
            $db->busyTimeout($busyTimeoutMs); // wait this long for a lock
            $db->exec('PRAGMA foreign_keys = ON'); // enforce foreign keys
            $db->exec('PRAGMA journal_mode = WAL'); // readers do not block the writer
            $db->exec('PRAGMA synchronous = NORMAL'); // safe with WAL, faster
        } catch (Throwable) {
            throw new ConnectionException('Cannot open the SQLite database.'); // path and cause not echoed
        }
        return $db;
    }

    /**
     * @return SQLite3 The open connection.
     * @throws ConnectionException When close() was called.
     */
    private function connection(): SQLite3
    {
        // A closed gateway cannot be used.
        if ($this->db === null) {
            throw new ConnectionException('The database connection is closed.');
        }
        return $this->db;
    }

    /**
     * Run one write statement and say how many rows it matched.
     *
     * @param string                                $sql    SQL text.
     * @param list<int|float|string|bool|Blob|null> $params Values.
     * @return int Rows matched.
     */
    private function write(string $sql, array $params): int
    {
        $db = $this->connection(); // the open connection
        try {
            // total_changes tells whether this statement changed anything; changes() alone goes stale after DDL.
            $before = $db->querySingle('SELECT total_changes()');
            $statement = $db->prepare($sql); // compile
            if ($statement === false) {
                throw $this->mapError($sql); // compile failed
            }
            $this->bindAll($statement, $params); // attach values
            $result = $statement->execute(); // run it once; never fetchArray() on a write (rule 7)
            if ($result === false) {
                throw $this->mapError($sql); // run failed
            }
            $result->finalize(); // release the statement's lock
            $statement->close(); // free it
            $after = $db->querySingle('SELECT total_changes()');
        } catch (DatabaseException $e) {
            throw $e; // already mapped
        } catch (Throwable) {
            throw $this->mapError($sql); // map the engine's error; the original is not chained (rule 7)
        }
        if ($after === $before) {
            return 0; // nothing changed (or DDL)
        }
        return $db->changes(); // rows this statement matched
    }

    /**
     * Run one read statement and collect rows.
     *
     * @param string                                $sql    SQL text.
     * @param list<int|float|string|bool|Blob|null> $params Values.
     * @param int                                   $limit  Stop after this many rows; 0 = all.
     * @return list<array<string, int|float|string|null>> Rows.
     */
    private function read(string $sql, array $params, int $limit): array
    {
        $db = $this->connection(); // the open connection
        $rows = []; // collected rows
        try {
            $statement = $db->prepare($sql); // compile
            if ($statement === false) {
                throw $this->mapError($sql); // compile failed
            }
            // A write here could run twice through fetchArray (rule 7), so only read-only statements pass.
            if (!$statement->readOnly()) {
                $statement->close(); // free it before refusing
                throw new InvalidQueryException('fetch methods accept read-only statements only; use execute() for writes.');
            }
            $this->bindAll($statement, $params); // attach values
            $result = $statement->execute(); // start it
            if ($result === false) {
                throw $this->mapError($sql); // run failed
            }
            // Fetch rows until none are left or the limit is reached. Docs: https://www.php.net/manual/en/sqlite3result.fetcharray.php
            while (($line = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                $row = []; // one row
                foreach ($line as $name => $value) {
                    if ($value === null || is_int($value) || is_float($value) || is_string($value)) {
                        $row[(string) $name] = $value; // native types pass through
                    } else {
                        $row[(string) $name] = (string) $value; // anything else becomes text
                    }
                }
                $rows[] = $row; // keep it
                if ($limit > 0 && count($rows) >= $limit) {
                    break; // enough rows
                }
            }
            $result->finalize(); // release the statement's lock
            $statement->close(); // free it
        } catch (DatabaseException $e) {
            throw $e; // already mapped
        } catch (Throwable) {
            throw $this->mapError($sql); // map the engine's error; the original is not chained (rule 7)
        }
        return $rows;
    }

    /**
     * Bind values by PHP type (design rule 1).
     *
     * @param \SQLite3Stmt                          $statement Prepared statement.
     * @param list<int|float|string|bool|Blob|null> $params    Values in order.
     */
    private function bindAll(\SQLite3Stmt $statement, array $params): void
    {
        $position = 1; // SQLite counts placeholders from 1
        foreach ($params as $value) {
            if ($value === null) {
                $statement->bindValue($position, null, SQLITE3_NULL); // NULL
            } elseif (is_bool($value)) {
                $statement->bindValue($position, (int) $value, SQLITE3_INTEGER); // bool as 0 or 1
            } elseif (is_int($value)) {
                $statement->bindValue($position, $value, SQLITE3_INTEGER); // integer
            } elseif (is_float($value)) {
                $statement->bindValue($position, $value, SQLITE3_FLOAT); // double
            } elseif ($value instanceof Blob) {
                $statement->bindValue($position, $value->bytes, SQLITE3_BLOB); // binary
            } else {
                $statement->bindValue($position, $value, SQLITE3_TEXT); // text
            }
            $position++; // next placeholder
        }
    }

    /**
     * Turn the connection's last error into one of the gateway's exceptions (error-model table, SQLite column).
     * The message holds the SQL text and engine code, never bound values.
     *
     * @param string $sql The statement that failed.
     * @return DatabaseException The exception to throw.
     */
    private function mapError(string $sql): DatabaseException
    {
        $db = $this->connection(); // the connection that failed
        $code = $db->lastErrorCode(); // engine result code
        $text = $db->lastErrorMsg(); // engine message (names tables and columns, not values)
        // Long statements (bulk inserts) are cut so messages stay readable; they hold no bound values anyway.
        $shownSql = $sql;
        if (strlen($shownSql) > self::MAX_SQL_IN_MESSAGE) {
            $shownSql = substr($shownSql, 0, self::MAX_SQL_IN_MESSAGE) . '...';
        }
        $message = 'SQLite error ' . $code . ': ' . $text . '. SQL: ' . $shownSql; // no bound values
        // Busy or locked: the whole transaction may be run again.
        if ($code === self::CODE_BUSY || $code === self::CODE_LOCKED) {
            return new RetryableException($message, $code);
        }
        // Constraint: the kind comes from the start of the message.
        if ($code === self::CODE_CONSTRAINT) {
            return new ConstraintViolationException($message, $this->constraintKind($text), $code);
        }
        return new QueryException($message, $code); // anything else
    }

    /**
     * @param string $text SQLite's error message.
     * @return string One of the ConstraintViolationException::KIND_* values.
     */
    private function constraintKind(string $text): string
    {
        if (str_starts_with($text, 'UNIQUE')) {
            return ConstraintViolationException::KIND_UNIQUE; // also primary-key clashes
        }
        if (str_starts_with($text, 'FOREIGN KEY')) {
            return ConstraintViolationException::KIND_FOREIGN_KEY;
        }
        if (str_starts_with($text, 'NOT NULL')) {
            return ConstraintViolationException::KIND_NOT_NULL;
        }
        // CHECK, "cannot store" (STRICT type errors) and any other constraint all count as check.
        return ConstraintViolationException::KIND_CHECK;
    }

    /**
     * Open one level, run the work, close the level. Any throwable rolls the level back and is re-thrown.
     *
     * @param callable(DatabaseGateway): mixed $work The database work.
     * @return mixed What $work returned.
     */
    private function runLevel(callable $work): mixed
    {
        $this->beginLevel(); // may throw RetryableException; no level is open then
        try {
            $result = $work($this); // the caller's work
        } catch (Throwable $e) {
            $this->rollBackQuietly(); // undo this level
            throw $e; // re-throw unchanged
        }
        try {
            $this->commitLevel(); // keep the changes
        } catch (Throwable $e) {
            $this->rollBackQuietly(); // commit failed: undo
            throw $e; // re-throw
        }
        return $result;
    }

    /** Open a transaction or a savepoint. */
    private function beginLevel(): void
    {
        $db = $this->connection(); // the open connection
        try {
            if ($this->depth === 0) {
                $db->exec('BEGIN IMMEDIATE'); // takes the write lock now
            } else {
                $db->exec('SAVEPOINT sp_' . $this->depth); // nested level
            }
        } catch (Throwable) {
            throw $this->mapError('BEGIN/SAVEPOINT'); // map busy to RetryableException
        }
        $this->depth++; // the level is open
    }

    /**
     * Commit the outer transaction or release the innermost savepoint.
     *
     * @throws TransactionException When nothing is open.
     */
    private function commitLevel(): void
    {
        // Nothing to commit.
        if ($this->depth === 0) {
            throw new TransactionException('Commit called with no open transaction.');
        }
        $db = $this->connection(); // the open connection
        $level = $this->depth - 1; // index of the level being closed
        try {
            if ($level === 0) {
                $db->exec('COMMIT'); // outermost
            } else {
                $db->exec('RELEASE sp_' . $level); // savepoint
            }
        } catch (Throwable) {
            throw $this->mapError('COMMIT/RELEASE'); // the level stays open so the caller can roll back
        }
        $this->depth--; // the level is closed
    }

    /**
     * Roll back the outer transaction or the innermost savepoint.
     *
     * @throws TransactionException When nothing is open.
     */
    private function rollBackLevel(): void
    {
        // Nothing to roll back.
        if ($this->depth === 0) {
            throw new TransactionException('Rollback called with no open transaction.');
        }
        $db = $this->connection(); // the open connection
        $level = $this->depth - 1; // index of the level being closed
        $this->depth--; // the level counts as closed even if the engine already undid it
        try {
            if ($level === 0) {
                $db->exec('ROLLBACK'); // outermost
            } else {
                $db->exec('ROLLBACK TO sp_' . $level); // undo back to the savepoint
                $db->exec('RELEASE sp_' . $level); // and remove it
            }
        } catch (Throwable) {
            throw $this->mapError('ROLLBACK'); // report the failure
        }
    }

    /** Roll back one level, ignoring a failure so the original error is the one the caller sees. */
    private function rollBackQuietly(): void
    {
        // Nothing open: nothing to undo.
        if ($this->depth === 0 || $this->db === null) {
            return;
        }
        try {
            $this->rollBackLevel(); // undo
        } catch (DatabaseException) {
            // The engine may already have rolled back by itself; the state is reset either way.
        }
    }
}
