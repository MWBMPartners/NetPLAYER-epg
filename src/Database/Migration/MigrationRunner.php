<?php
/**
 * The migration runner (docs/DATABASE-DESIGN.md section 3).
 *
 * Applies numbered SQL files from `<migrations dir>/<engine>/NNNN_name.up.sql` and undoes them with
 * `NNNN_name.down.sql`, keeping a ledger in the table `schema_migrations`. It talks to the database only
 * through the gateway interface: the ledger uses prepared statements and times come from the injected Clock;
 * the migration files themselves go through DatabaseGateway::executeScript().
 * Standards: B13 (never edit a migration that has run; every up has a tested down; down is never automatic).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database\Migration;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Engine;

/**
 * Plans and applies migrations for one database.
 *
 * @phpstan-type LedgerRow array{version: int, name: string, checksum: string, status: string, applied_at: int|null}
 */
final class MigrationRunner
{
    /** Ledger table name. */
    private const LEDGER = 'schema_migrations';

    /** Ledger status while a migration is running (or stopped half way on MySQL). */
    private const STATUS_APPLYING = 'applying';

    /** Ledger status of a finished migration. */
    private const STATUS_APPLIED = 'applied';

    /** Ledger table for SQLite: the only DDL that is not in a migration file. */
    private const LEDGER_SQL_SQLITE = <<<'SQL'
CREATE TABLE IF NOT EXISTS `schema_migrations` (
    `version` INTEGER NOT NULL PRIMARY KEY,
    `name` TEXT NOT NULL CHECK (length(`name`) <= 100),
    `checksum` TEXT NOT NULL CHECK (length(`checksum`) <= 64),
    `status` TEXT NOT NULL CHECK (`status` IN ('applying', 'applied')),
    `applied_at` INTEGER,
    `duration_ms` INTEGER
) STRICT;
SQL;

    /** Ledger table for MySQL and MariaDB. */
    private const LEDGER_SQL_MYSQL = <<<'SQL'
CREATE TABLE IF NOT EXISTS `schema_migrations` (
    `version` INT NOT NULL PRIMARY KEY,
    `name` VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `checksum` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `status` VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `applied_at` BIGINT NULL,
    `duration_ms` INT NULL,
    CONSTRAINT `chk_schema_migrations_status` CHECK (`status` IN ('applying', 'applied'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL;

    /**
     * @param DatabaseGateway $db            Connection (use the separate `migrate` account on a live host).
     * @param Clock           $clock         Source of "now" for ledger timestamps.
     * @param string          $migrationsDir Folder that holds one sub-folder per engine (`mysql`, `sqlite`).
     * @param string          $lockPath      Lock file, normally `storage/locks/migrate.lock`.
     * @param array<mixed>    $schema        Decoded `_sql/schema/schema.json`, for `verify`.
     */
    public function __construct(
        private readonly DatabaseGateway $db,
        private readonly Clock $clock,
        private readonly string $migrationsDir,
        private readonly string $lockPath,
        private readonly array $schema,
    ) {
    }

    /**
     * Show every migration and where it stands. Read-only: takes no lock and creates nothing.
     *
     * @return list<MigrationStatusRow> One row per file or ledger entry, by number.
     * @throws MigrationException When the files are malformed.
     */
    public function status(): array
    {
        $files = $this->listFiles(); // checks names and pairs
        $ledger = []; // version => row
        if ($this->ledgerExists()) {
            $ledger = $this->readLedger();
        }
        $rows = []; // version => status row
        foreach ($files as $version => $file) {
            if (!array_key_exists($version, $ledger)) {
                $rows[$version] = new MigrationStatusRow($version, $file->name, MigrationStatusRow::STATE_PENDING, null, true);
                continue;
            }
            $entry = $ledger[$version];
            $state = MigrationStatusRow::STATE_APPLIED;
            if ($entry['status'] === self::STATUS_APPLYING) {
                $state = MigrationStatusRow::STATE_APPLYING;
            }
            $rows[$version] = new MigrationStatusRow($version, $file->name, $state, $entry['applied_at'], $entry['checksum'] === $file->checksum);
        }
        foreach ($ledger as $version => $entry) {
            if (!array_key_exists($version, $files)) {
                $rows[$version] = new MigrationStatusRow($version, $entry['name'], MigrationStatusRow::STATE_MISSING_FILE, $entry['applied_at'], false);
            }
        }
        ksort($rows); // by number
        return array_values($rows);
    }

    /**
     * Apply every pending migration in order, then verify the structure.
     *
     * @return UpResult The versions applied and what `verify` found.
     * @throws MigrationException On any failed pre-check or when another runner holds the lock.
     */
    public function up(): UpResult
    {
        $lock = $this->acquireLock(); // 1. one runner at a time
        try {
            $this->ensureLedger(); // the only DDL outside the files
            $files = $this->listFiles(); // 2. names and pairs
            $ledger = $this->readLedger();
            $this->checkLedger($files, $ledger); // 3 and 4
            $highest = 0; // highest applied number
            foreach (array_keys($ledger) as $version) {
                if ($version > $highest) {
                    $highest = $version;
                }
            }
            $pending = []; // files not in the ledger, in order
            foreach ($files as $version => $file) {
                if (array_key_exists($version, $ledger)) {
                    continue; // already applied
                }
                // 5. Something older than the newest applied one would run out of order.
                if ($version < $highest) {
                    throw new MigrationException(MigrationException::REASON_OUT_OF_ORDER, 'Migration ' . $this->pad($version) . ' is pending but ' . $this->pad($highest) . ' is already applied. Renumber it as a new migration.');
                }
                $pending[] = $file;
            }
            $applied = []; // versions done by this run
            foreach ($pending as $file) {
                $this->applyOne($file); // 6. apply in order
                $applied[] = $file->version;
            }
            return new UpResult($applied, $this->verify()); // 7. verify
        } finally {
            $this->releaseLock($lock);
        }
    }

    /**
     * Undo applied migrations, newest first, down to (not including) the given number. Never automatic.
     *
     * @param int $to The number to stay at; 0 undoes everything.
     * @return list<int> The versions undone, in the order they were undone.
     * @throws MigrationException On a failed pre-check, a negative target or a held lock.
     */
    public function down(int $to): array
    {
        if ($to < 0) {
            throw new MigrationException(MigrationException::REASON_BAD_REQUEST, 'The down target must be 0 or more.');
        }
        $lock = $this->acquireLock(); // one runner at a time
        try {
            $this->ensureLedger();
            $files = $this->listFiles();
            $ledger = $this->readLedger();
            $this->checkLedger($files, $ledger); // an applied migration must still match its file
            $versions = array_keys($ledger); // applied numbers, ascending
            rsort($versions); // newest first
            $undone = [];
            foreach ($versions as $version) {
                if ($version <= $to) {
                    break; // reached the target
                }
                $this->revertOne($files[$version]); // checkLedger guarantees the file exists
                $undone[] = $version;
            }
            return $undone;
        } finally {
            $this->releaseLock($lock);
        }
    }

    /**
     * Compare the real structure with schema.json.
     *
     * @return list<string> Differences in plain words; empty when they match.
     */
    public function verify(): array
    {
        return (new StructureVerifier($this->db))->verify($this->schema);
    }

    /**
     * Read and check the migration files for this engine (check 2).
     *
     * @return array<int, MigrationFile> Version => file, ascending.
     * @throws MigrationException When a name is wrong, a pair is incomplete or the folder is missing.
     */
    private function listFiles(): array
    {
        $folder = rtrim($this->migrationsDir, '/\\') . DIRECTORY_SEPARATOR . $this->db->engine()->value;
        if (!is_dir($folder)) {
            throw new MigrationException(MigrationException::REASON_BAD_FILES, 'Migration folder not found: ' . $folder);
        }
        $entries = scandir($folder); // Docs: https://www.php.net/manual/en/function.scandir.php
        if ($entries === false) {
            throw new MigrationException(MigrationException::REASON_BAD_FILES, 'Migration folder cannot be read: ' . $folder);
        }
        $found = []; // version => ['name' => string, 'up' => path|null, 'down' => path|null]
        $errors = []; // problems, reported together
        foreach ($entries as $entry) {
            // Dot files (.gitkeep) and the folder links are not migrations.
            if (str_starts_with($entry, '.')) {
                continue;
            }
            if (preg_match('/^(\d{4})_([a-z][a-z0-9_]{0,98})\.(up|down)\.sql$/', $entry, $parts) !== 1) {
                $errors[] = 'Bad migration file name: ' . $entry;
                continue;
            }
            $version = (int) $parts[1];
            if ($version < 1) {
                $errors[] = 'Migration numbers start at 0001: ' . $entry;
                continue;
            }
            if (!array_key_exists($version, $found)) {
                $found[$version] = ['name' => $parts[2], 'up' => null, 'down' => null];
            }
            if ($found[$version]['name'] !== $parts[2]) {
                $errors[] = 'Two different names for number ' . $this->pad($version);
                continue;
            }
            $found[$version][$parts[3]] = $folder . DIRECTORY_SEPARATOR . $entry; // up or down path
        }
        ksort($found);
        $files = [];
        foreach ($found as $version => $item) {
            if ($item['up'] === null || $item['down'] === null) {
                $errors[] = 'Migration ' . $this->pad($version) . ' needs both an up and a down file.';
                continue;
            }
            $files[$version] = new MigrationFile($version, $item['name'], $item['up'], $item['down'], $this->checksum($item['up']));
        }
        if ($errors !== []) {
            throw new MigrationException(MigrationException::REASON_BAD_FILES, implode(' ', $errors));
        }
        return $files;
    }

    /**
     * SHA-256 of a file with LF line endings, so the checksum is the same on every machine.
     *
     * @param string $path File path.
     * @return string 64 hex characters.
     */
    private function checksum(string $path): string
    {
        return hash('sha256', str_replace(["\r\n", "\r"], "\n", $this->read($path))); // Docs: https://www.php.net/manual/en/function.hash.php
    }

    /**
     * @param string $path File path.
     * @return string File contents.
     * @throws MigrationException When unreadable.
     */
    private function read(string $path): string
    {
        $text = file_get_contents($path);
        if ($text === false) {
            throw new MigrationException(MigrationException::REASON_BAD_FILES, 'Cannot read ' . $path);
        }
        return $text;
    }

    /**
     * Checks 3 and 4: every ledger row has its file and an unchanged checksum, and none is half done.
     *
     * @param array<int, MigrationFile> $files  Files by version.
     * @param array<int, LedgerRow>     $ledger Ledger rows by version.
     * @throws MigrationException On the first problem.
     */
    private function checkLedger(array $files, array $ledger): void
    {
        foreach ($ledger as $version => $row) {
            if (!array_key_exists($version, $files)) {
                throw new MigrationException(MigrationException::REASON_MISSING_FILE, 'Migration ' . $this->pad($version) . ' is in the ledger but its files are missing.');
            }
            if ($files[$version]->checksum !== $row['checksum']) {
                throw new MigrationException(MigrationException::REASON_CHECKSUM, 'Migration ' . $this->pad($version) . ' was edited after it ran. An applied migration is never edited: write a new one.');
            }
        }
        foreach ($ledger as $version => $row) {
            if ($row['status'] === self::STATUS_APPLYING) {
                throw new MigrationException(MigrationException::REASON_APPLYING, 'Migration ' . $this->pad($version) . ' stopped half way. Restore the backup or run its down file by hand, then delete its row from schema_migrations.');
            }
        }
    }

    /**
     * Apply one migration (check 6).
     *
     * @param MigrationFile $file The migration.
     */
    private function applyOne(MigrationFile $file): void
    {
        $sql = $this->read($file->upPath);
        $start = hrtime(true); // monotonic nanoseconds, for the duration only
        // SQLite: DDL is transactional, so the statements and the ledger row stand or fall together.
        if ($this->db->capabilities()->transactionalDdl) {
            $this->db->transaction(function (DatabaseGateway $db) use ($file, $sql, $start): void {
                $db->executeScript($sql); // the migration
                $db->insert(self::LEDGER, [
                    'version' => $file->version,
                    'name' => $file->name,
                    'checksum' => $file->checksum,
                    'status' => self::STATUS_APPLIED,
                    'applied_at' => $this->clock->now(),
                    'duration_ms' => $this->elapsedMs($start),
                ]);
            });
            return;
        }
        // MySQL: each DDL statement commits at once, so a marker row shows a half-done run.
        $this->db->insert(self::LEDGER, [
            'version' => $file->version,
            'name' => $file->name,
            'checksum' => $file->checksum,
            'status' => self::STATUS_APPLYING,
            'applied_at' => null,
            'duration_ms' => null,
        ]);
        $this->db->executeScript($sql); // may stop half way; the applying row then blocks the next run
        $this->db->update(self::LEDGER, [
            'status' => self::STATUS_APPLIED,
            'applied_at' => $this->clock->now(),
            'duration_ms' => $this->elapsedMs($start),
        ], ['version' => $file->version]);
    }

    /**
     * Undo one migration with its down file.
     *
     * @param MigrationFile $file The migration.
     */
    private function revertOne(MigrationFile $file): void
    {
        $sql = $this->read($file->downPath);
        if ($this->db->capabilities()->transactionalDdl) {
            $this->db->transaction(function (DatabaseGateway $db) use ($file, $sql): void {
                $db->executeScript($sql); // the down file
                $db->delete(self::LEDGER, ['version' => $file->version]);
            });
            return;
        }
        // MySQL: mark first, so a failed down leaves a visible half-done row.
        $this->db->update(self::LEDGER, ['status' => self::STATUS_APPLYING], ['version' => $file->version]);
        $this->db->executeScript($sql);
        $this->db->delete(self::LEDGER, ['version' => $file->version]);
    }

    /**
     * @param int $start hrtime(true) value taken at the start.
     * @return int Milliseconds since then.
     */
    private function elapsedMs(int $start): int
    {
        return intdiv(hrtime(true) - $start, 1000000);
    }

    /**
     * Create the ledger table if it is missing: the only DDL that is not in a migration file.
     */
    private function ensureLedger(): void
    {
        if ($this->db->engine() === Engine::Sqlite) {
            $this->db->executeScript(self::LEDGER_SQL_SQLITE);
            return;
        }
        $this->db->executeScript(self::LEDGER_SQL_MYSQL);
    }

    /**
     * @return bool True when the ledger table exists.
     */
    private function ledgerExists(): bool
    {
        if ($this->db->engine() === Engine::Sqlite) {
            return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `sqlite_master` WHERE `type` = ? AND `name` = ?', ['table', self::LEDGER]) > 0;
        }
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?', [self::LEDGER]) > 0;
    }

    /**
     * @return array<int, LedgerRow> Ledger rows by version, ascending.
     */
    private function readLedger(): array
    {
        $rows = [];
        $result = $this->db->fetchAll('SELECT `version`, `name`, `checksum`, `status`, `applied_at` FROM `schema_migrations` ORDER BY `version`');
        foreach ($result as $row) {
            $appliedAt = null;
            if ($row['applied_at'] !== null) {
                $appliedAt = (int) $row['applied_at'];
            }
            $version = (int) $row['version'];
            $rows[$version] = [
                'version' => $version,
                'name' => (string) $row['name'],
                'checksum' => (string) $row['checksum'],
                'status' => (string) $row['status'],
                'applied_at' => $appliedAt,
            ];
        }
        return $rows;
    }

    /**
     * Take the exclusive lock (check 1).
     *
     * @return resource The open lock file.
     * @throws MigrationException When another runner holds it or the file cannot be opened.
     */
    private function acquireLock()
    {
        $folder = dirname($this->lockPath);
        if (!is_dir($folder) && !mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new MigrationException(MigrationException::REASON_BAD_REQUEST, 'Cannot create the lock folder.');
        }
        $handle = fopen($this->lockPath, 'c'); // Docs: https://www.php.net/manual/en/function.fopen.php
        if ($handle === false) {
            throw new MigrationException(MigrationException::REASON_BAD_REQUEST, 'Cannot open the lock file.');
        }
        // Docs: https://www.php.net/manual/en/function.flock.php
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new MigrationException(MigrationException::REASON_LOCKED, 'Another migration run is in progress.');
        }
        return $handle;
    }

    /**
     * @param resource $handle The lock file from acquireLock().
     */
    private function releaseLock($handle): void
    {
        flock($handle, LOCK_UN); // let go
        fclose($handle);
    }

    /**
     * @param int $version A migration number.
     * @return string Four digits, for messages.
     */
    private function pad(int $version): string
    {
        return str_pad((string) $version, 4, '0', STR_PAD_LEFT);
    }
}
