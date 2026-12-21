# Database design (M2: issues #24 to #29)

**Status:** build plan, written 2026-12-21 by the Opus planner. **Binding:** D-001, D-005, D-006, D-007, D-009, D-015 to D-018, D-020 to D-025; standards B1, B2, B5, B7, B8, B13. The tracker (milestone M2) says what is done; this file says how.
Terms: *gateway* = the one PHP interface all code uses to reach a database; *driver* = its version for one engine; *migration* = a numbered SQL file that changes the structure; *Unix seconds* = whole seconds since 1 January 1970 UTC; *rank* = priority number, lower wins; *field group* = a set of programme fields that share one source order (D-005).

## 1. Database gateway (#24)
Code in `src/Database/` (namespace `NetPlayerEpg\Database`, Composer PSR-4). `MysqliDriver` uses ext `mysqli` (MySQL 8.0.19+ or MariaDB 10.6+); `Sqlite3Driver` uses ext `sqlite3` (SQLite 3.37+, for STRICT tables). No PDO anywhere (B8). `GatewayFactory::fromConfig(array $config): DatabaseGateway` reads `config/database.php` (`engine` = `mysql` or `sqlite`), checks the extension is loaded and the server version is new enough, then connects.

```php
enum Engine: string { case MySql = 'mysql'; case Sqlite = 'sqlite'; }

final readonly class Capabilities
{
    public function __construct(
        public bool $transactionalDdl,   // SQLite true; MySQL false (each DDL statement commits at once)
        public bool $concurrentWriters,  // MySQL true; SQLite false (one writer at a time)
        public bool $skipLocked,         // MySQL 8.0.1+ / MariaDB 10.6+ true; SQLite false
        public bool $savepoints,         // true on both
        public int $maxPlaceholders,     // MySQL 65535; SQLite 32766 (insertMany chunks by this)
        public int $maxIdentifierLength, // 63 on both (safe for PostgreSQL in M12)
        public string $serverVersion,    // e.g. "8.4.3", "11.4.4-MariaDB", "3.46.1"
    ) {
    }
}

final readonly class Blob { public function __construct(public string $bytes) { } } // marks a binary value

interface DatabaseGateway
{
    public function engine(): Engine;
    public function capabilities(): Capabilities;
    public function quoteIdentifier(string $name): string;                 // allowlist check, then `name`
    public function execute(string $sql, array $params = []): int;         // rows matched
    public function fetchAll(string $sql, array $params = []): array;      // list of associative rows
    public function fetchOne(string $sql, array $params = []): ?array;     // first row or null
    public function fetchValue(string $sql, array $params = []): int|float|string|null;
    public function insert(string $table, array $row): int;                // returns the new id
    public function insertMany(string $table, array $columns, array $rows): int; // rows inserted
    public function upsert(string $table, array $row, array $conflictColumns, array $updateColumns): void;
    public function update(string $table, array $set, array $where): int;  // rows matched
    public function delete(string $table, array $where): int;              // rows deleted
    public function transaction(callable $work): mixed;                    // runs $work($this), returns its result
    public function beginTransaction(): void;
    public function commit(): void;
    public function rollBack(): void;
    public function inTransaction(): bool;
    public function close(): void;
}
```
PHPDoc gives PHPStan level 8 the exact shapes: a param is `int|float|string|bool|null|Blob`; `$params` is a list of params; a row is `array<string, int|float|string|null>`; `$row`, `$set`, `$where` map column names to params; `$where` is equality joined by AND, `null` means `IS NULL`, and it must not be empty.

Rules every driver and caller follows:
1. **Prepared statements only**, positional `?` placeholders. Binding by PHP type: int and bool → integer (bool as 0/1), float → double, string → text, null → NULL, `Blob` → binary (MySQLi `s`, SQLite `SQLITE3_BLOB`). No named placeholders (MySQLi has none).
2. **No literals in runtime SQL.** Repository SQL contains no `'` or `"`; even constants such as a status are bound. The gateway throws if it sees a quote character, a comment marker (`--`, `/*`, `*/`, `#`) or a numeric literal (any number token outside a backticked name, such as `0 OR 1=1` or `LIMIT 5`: bind numbers too), or if the count of `?` differs from the count of params. `executeScript()` (trusted migrations) is exempt. This blocks injection by string joining and lets M12 drivers swap backticks for their own quoting safely. Only migration files and the drivers' fixed set-up statements contain literals.
3. **Identifiers:** every table and column name is backticked (SQLite accepts backticks). Helpers and `quoteIdentifier()` accept only names matching `^[a-z][a-z0-9_]{0,62}$` that appear in `_sql/schema/schema.json` (loaded once by `SchemaCatalog`). Sort direction comes from a code allowlist (`ASC`, `DESC`).
4. **Connection set-up.** MySQLi: `mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT)`; `mysqli_init()`; options `MYSQLI_OPT_INT_AND_FLOAT_NATIVE`, 5-second connect timeout; `real_connect()` with `MYSQLI_CLIENT_FOUND_ROWS` (so "rows matched" means the same as SQLite) plus `MYSQLI_CLIENT_SSL` when `tls` is set; `set_charset('utf8mb4')`; session `time_zone = '+00:00'` and `sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY'`. SQLite3: open with `SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE` (file in `storage/database/`, mode 0600; the driver refuses any path with a segment named exactly `public_html` (A20) and any existing file whose mode gives group or others access, telling the owner to chmod 0600), `enableExceptions(true)`, `busyTimeout(5000)`, `PRAGMA foreign_keys = ON`, `journal_mode = WAL`, `synchronous = NORMAL`. Unit tests use `:memory:`.
5. **Upsert SQL per engine:** SQLite `ON CONFLICT (cols) DO UPDATE SET c = excluded.c`; MySQL `INSERT … AS new ON DUPLICATE KEY UPDATE c = new.c`; MariaDB `ON DUPLICATE KEY UPDATE c = VALUES(c)` (MariaDB lacks the row alias; MySQL deprecates `VALUES()`). The driver picks by `serverVersion`.
6. **Transactions.** MySQL `begin_transaction()`; SQLite `BEGIN IMMEDIATE` (takes the write lock up front). Nested `transaction()` calls use `SAVEPOINT sp_N`, `RELEASE`, `ROLLBACK TO`. Any throwable rolls back and is re-thrown. On MySQL/MariaDB a deadlock (1213) rolls back the WHOLE server transaction, even from a nested call, so the driver marks the transaction aborted: further queries and savepoints, and `commit()`, throw `TransactionException` (commit also cleans up, so the connection is usable); only `rollBack()` or the outermost `transaction()` clears it. A lock-wait timeout (1205) fails only its statement and does not abort. If the outermost call fails with `RetryableException`, the whole closure is re-run up to 3 times after a random 50 to 250 ms pause, so closures must not do non-database work (HTTP, files).
7. **Pitfalls:** never call `fetchArray()` on the result of a SQLite write (PHP runs the statement again), so SQLite `fetchAll`/`fetchOne`/`fetchValue` refuse any statement that is not read-only (`SQLite3Stmt::readOnly()`) with `InvalidQueryException`; `execute()` is the only write path, so `INSERT ... RETURNING` through `fetch*` is refused; never chain the driver's exception (MySQL messages can contain row values); ids are signed `BIGINT` so PHP gets ints; big reads page by key (`WHERE id > ? ORDER BY id LIMIT ?`) because MySQLi `get_result()` holds the whole result in memory; prepared statements are cached per connection (up to 64).
8. **Time:** the database never makes times (no `NOW()`, no `CURRENT_TIMESTAMP` defaults). PHP sets every `*_at` from an injected `Clock` (`now(): int`, `time()` in production) so tests can freeze time.
9. **Accounts (threat T4):** the runtime user has no DROP, ALTER or GRANT rights; `config/database.php` may name a separate `migrate` user for section 3.

**Error model.** Drivers catch `mysqli_sql_exception` (code and SQLSTATE from the exception) and `SQLite3Exception` (code and text from `lastErrorCode()` / `lastErrorMsg()`), and throw only the classes below (namespace `NetPlayerEpg\Database\Exception`). Messages carry the SQL text, engine code and SQLSTATE, never bound values (B5) or connection details (`docs/SECRETS.md`).

| Class (all extend `DatabaseException`, which extends `\RuntimeException`) | When | MySQL / MariaDB | SQLite |
|---|---|---|---|
| `ConnectionException` | extension missing, cannot connect, version too old | 1045, 2002, 2006 and other connect errors | cannot open file |
| `InvalidQueryException` | caller bug: name not allowlisted, quote in SQL, wrong `?` count, bad param type, empty `$where` | n/a | n/a |
| `ConstraintViolationException`, `kind()` = `unique`, `foreign_key`, `check` or `not_null` | constraint broken; type and length errors count as `check` | 1062; 1451, 1452; 3819, 4025, 1406, 1366; 1048 | 19, kind from the message start (`UNIQUE`, `FOREIGN KEY`, `CHECK`, `NOT NULL`, `cannot store`) |
| `RetryableException` | deadlock, lock wait or busy | 1213, 1205 | 5, 6 |
| `QueryException` | any other prepare or execute failure | others | others |
| `TransactionException` | commit or rollback with no open transaction | n/a | n/a |

## 2. Canonical schema (#26)
**Naming:** lower-case `snake_case`, plural tables, `id` primary keys, `<thing>_id` foreign keys. This is the form the plan already uses (`channel_source_map`, `airing_values`), it behaves the same on case-sensitive file systems, and PostgreSQL (M12) folds names to lower case. Legacy `tblCamelCase` names are not copied.

| Logical type | MySQL / MariaDB (InnoDB, utf8mb4, utf8mb4_unicode_ci) | SQLite (`STRICT` tables) |
|---|---|---|
| `id` | `BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY` | `INTEGER PRIMARY KEY AUTOINCREMENT` |
| `ref`, `unix`, `big` | `BIGINT` | `INTEGER` |
| `int` | `INT` | `INTEGER` |
| `bool` | `TINYINT(1)` with `CHECK (c IN (0, 1))` | `INTEGER` with the same check |
| `str(n)` free text | `VARCHAR(n)` | `TEXT CHECK (length(c) <= n)` |
| `key(n)` codes, hashes, refs | `VARCHAR(n) CHARACTER SET ascii COLLATE ascii_bin` | `TEXT CHECK (length(c) <= n)` |
| `text`, `json` | `MEDIUMTEXT` (JSON checked with `json_validate()` before writing) | `TEXT` |

Rules: every column is `NOT NULL` unless marked `?`. Only `key` columns sit in UNIQUE indexes or are compared for equality, so both engines compare byte for byte. Fixed value lists are `CHECK (c IN (...))`; there are no `ENUM`s, because SQLite has none. Every time is `unix` in UTC (D-016, D-017); output code adds the ISO text. Foreign keys are `ON DELETE RESTRICT` unless marked *cascade*. Tables marked † also have `created_at` and `updated_at` (`unix`). UQ = unique, IX = index, FK = foreign key.

### Reference data
- **`sources`** † Where values come from, including `manual` (always first) and `legacy` (always last) (D-005, D-009). `id`; `code` key(40) UQ; `name` str(120); `kind` key(20) CHECK `manual|official|provider|url|legacy|enrichment`; `default_rank` int; `is_enabled` bool (off switch, D-002); `paused_until` unix? (circuit breaker, #34); `credit_text` str(500)? (licence credit, D-015); `register_path` str(200)? (its `docs/sources/` entry).
- **`organisations`** † Broadcasters and networks (D-009). `id`; `code` key(64) UQ; `name` str(200); `kind` key(20) CHECK `broadcaster|network`; `parent_id` ref? FK organisations; `country` key(2)?; `website_url` str(2000)?; `origin_source_id` ref FK sources.
- **`channels`** † One row per published channel; curated by admins or the importer, while each source's own view sits in `channel_source_map`. `id`; `code` key(100) UQ (stable public ID, `^[a-z0-9][a-z0-9.-]*$`, the XMLTV channel id); `name` str(200); `short_name` str(60)?; `kind` key(10) CHECK `tv|radio`; `status` key(10) CHECK `active|retired`; `retired_at` unix?; `country` key(2)?; `language` key(35)? (BCP 47); `time_zone` key(64) (IANA name, display only, D-016); `broadcaster_id`, `network_id` ref? FK organisations; `tagline` str(300)?; `description` text?; `branding_json` json? (NACS colours, fonts); `capabilities_json` json? (channel capability flags, D-015); `broadcast_ids_json` json? (DAB, RDS PI, frequencies, Ofcom/FCC numbers, for RadioDNS); `origin_source_id` ref FK sources. IX(`status`, `kind`).
- **`channel_numbers`** † Logical channel numbers (LCNs). `id`; `channel_id` FK *cascade*; `platform` key(40); `region` key(40) (empty = everywhere); `number` int; `category` str(100)?; `valid_from`, `valid_to` unix?; `source_id` FK. UQ(`channel_id`, `platform`, `region`, `number`); IX(`platform`, `number`).
- **`channel_source_map`** † Which sources carry a channel, under which ID. `id`; `channel_id` FK *cascade*; `source_id` FK; `source_channel_ref` key(255) (provider's ID, e.g. a RadioDNS bearer; non-ASCII percent-encoded); `source_channel_name` str(200)?; `rank` int? (overrides `default_rank` for this channel); `is_enabled` bool; `options_json` json?; `last_seen_at` unix?. UQ(`source_id`, `source_channel_ref`); UQ(`channel_id`, `source_id`).
- **`channel_priorities`** † Per-channel order per field group (D-005). `id`; `channel_id` FK *cascade*; `field_group` key(30) (a catalogue group, or `*` for all); `source_id` FK; `rank` int. UQ(`channel_id`, `field_group`, `source_id`).

**Field catalogue** (`src/Epg/FieldCatalog.php`, code, not a table): each airing field with its group, type and maximum length. Groups: `times` (start, end); `titles` (title, subtitle, series_title); `descriptions`; `episode` (season and episode numbers and totals, episode_ref, first_broadcast_at); `credits`; `categories` (with keywords); `images`; `flags` (live, repeat, premiere, last showing, subtitles, audio description, HD, UHD, HDR, 3D, audio format); `ratings`; `links` (web_url, ondemand_links, #86); `language`. The legacy series, season and episode tables become `episode` fields; a shared programme table waits for M11.
**Source order for one channel and group:** `manual` first, always; then that group's `channel_priorities` rows; else the `*` rows; else `channel_source_map.rank`; else `sources.default_rank`; `legacy` last, always. Ties go to the lower `sources.id`.

### Guide data (kept for ever, D-023: no clean-up job may delete from these four tables)
- **`airings`** † One programme showing, matched across sources (#27). `id`; `channel_id` FK; `start_at`, `end_at` unix (current winning times), CHECK `end_at > start_at`; `status` key(10) CHECK `active|withdrawn`; `title_key` str(200) (normalised title for matching). IX(`channel_id`, `start_at`).
- **`airing_sources`** † One source's listing of an airing. `id`; `airing_id` FK *cascade*; `source_id` FK; `source_item_ref` key(255)?; `start_at`, `end_at` unix; `match_confidence` int CHECK 0 to 100; `match_method` key(20) CHECK `ref|time_title|manual|import`; `is_withdrawn` bool; `first_seen_at`, `last_seen_at` unix; `snapshot_id` ref? (no FK: snapshots expire). UQ(`airing_id`, `source_id`); IX(`source_id`, `source_item_ref`).
- **`airing_values`** One field from one source. `id`; `airing_id` FK *cascade*; `source_id` FK; `field` key(40) (catalogue name); `value_text` text? (lists and objects as JSON); `is_cleared` bool (manual only: hide the field, e.g. a presenter's privacy objection); `observed_at` unix; `snapshot_id` ref?. UQ(`airing_id`, `source_id`, `field`): a newer value from the same source replaces the older, so newest wins within a source. IX(`source_id`, `observed_at`).
- **`resolved_airings`** What the API and exporters read. `airing_id` ref PK, FK *cascade*; `channel_id` FK; `start_at`, `end_at` unix; `title` str(500)?; `is_hidden` bool (lost an overlap to a higher-priority airing); `data_json` json (winning fields by catalogue name; exporters map to NACS, XMLTV, iptv-org); `sources_json` json (winning source per group; admin keys only, D-015); `content_hash` key(64) (SHA-256 of `data_json`); `resolved_at` unix. IX(`channel_id`, `start_at`); IX(`resolved_at`). Served window: `served.ahead_days` ahead (code maximum 14) and `served.lookback_default_days` back (default 1); a request may widen look-back up to the code constant 7, never further (D-015, D-023).

### Logos (D-006)
- **`logos`** Files stored by hash outside the web root. `id`; `sha256` key(64) UQ; `format` key(10) CHECK `svg|png|jpeg|webp`; `width`, `height` int?; `bytes` int; `storage_path` key(255); `original_url` str(2000)?; `is_sanitised` bool (0 = quarantined, never served; the M6 sanitiser sets 1); `last_used_at` unix?; `created_at` unix.
- **`channel_logos`** † `id`; `channel_id` FK *cascade*; `logo_id` FK; `source_id` FK; `tags` key(200) (comma list from a code allowlist: square, wide, icon, dark, light); `is_in_use` bool; `sort_order` int. UQ(`channel_id`, `logo_id`).

### API access (D-001, D-018, D-022)
- **`partners`** † Key-holding organisations; the only personal data is the contact (data inventory row 5). `id`; `name` str(200); `contact_name` str(200)?; `contact_email` str(320)?; `contact_phone` str(40)?; `agreement_at` unix?; `status` key(10) CHECK `active|suspended|closed`; `closed_at` unix?; `notes` text?.
- **`api_keys`** † `id`; `partner_id` FK; `prefix` key(16) UQ (public part); `key_hash` key(64) UQ (HMAC-SHA-256 with the pepper; the key itself is never stored); `kind` key(20) CHECK `standard|download_only|admin` (only `download_only` may travel in a URL, D-022); `label` str(100); `rate_limit_per_minute` int; `allowed_origins_json` json? (CORS); `expires_at`, `revoked_at`, `last_used_at` unix?.
- **`api_key_scopes`** `api_key_id` FK *cascade*; `scope` key(40) (code allowlist, #59). PK(`api_key_id`, `scope`).

### Running the system
- **`jobs`** † Collector queue (#31). `id`; `kind` key(30); `source_id` FK; `channel_id` ref? FK; `target_day` key(10)? (`YYYY-MM-DD`); `dedupe_key` key(200)? UQ (set to NULL when the job finishes, so only one open job per source, channel and day; a portable stand-in for a partial index); `status` key(10) CHECK `queued|running|done|dead`; `priority`, `attempts`, `max_attempts` int; `next_try_at` unix; `locked_by` key(64)?; `locked_until` unix?; `last_error` str(1000)? (redacted); `payload_json` json?; `finished_at` unix?. IX(`status`, `next_try_at`, `priority`); IX(`finished_at`).
- **`dead_letters`** Failed jobs kept until a person resolves them (no FK to `jobs`, which are purged after 30 days). `id`; `job_id` ref?; `kind` key(30); `source_id` FK; `channel_id` ref?; `target_day` key(10)?; `payload_json` json?; `attempts` int; `last_error` str(1000); `failed_at` unix; `resolved_at` unix?; `resolution` key(10)? CHECK `requeued|discarded`; `resolved_by` str(100)?. IX(`resolved_at`, `failed_at`).
- **`locks`** Named locks, e.g. one worker at a time (D-004). `name` key(64) PK; `owner` key(64); `expires_at` unix. Taken by INSERT, or by `UPDATE … WHERE name = ? AND expires_at < ?` and checking that exactly one row changed.
- **`snapshots`** Index of gzipped provider replies in `storage/snapshots/` (#32). `id`; `source_id` FK; `job_id` ref?; `fetched_at` unix; `request_url` str(2000) (keys `[redacted]`); `http_status` int; `content_type` str(100)?; `sha256` key(64); `bytes_raw`, `bytes_gz` big; `storage_path` key(255); `parser_version` key(20)?; `parsed_at` unix?; `expires_at` unix. IX(`source_id`, `fetched_at`); IX(`sha256`); IX(`expires_at`).
- **`settings`** Non-secret settings only (secrets stay in `config/`, `docs/SECRETS.md`). `name` key(100) PK; `value_json` json; `updated_at` unix; `updated_by` str(100)?.
- **`audit_log`** Append-only record of changes (#89, D-020). `id`; `occurred_at` unix; `actor_type` key(10) CHECK `admin|system|cli`; `actor_id` ref? (FK to admins added in M8); `actor_label` str(100)? ("former admin" once pseudonymised); `action` key(60); `target_type` key(40)?; `target_id` key(100)?; `details_json` json? (never a secret value). IX(`occurred_at`); IX(`target_type`, `target_id`).
- **`request_logs`** API requests (data inventory row 6). `id`; `requested_at` unix; `api_key_id` ref? (no FK, so rows outlive a deleted key); `key_prefix` key(16)?; `method` key(7); `path` str(500) (any key in the query string `[redacted]`, D-022); `status_code` int; `bytes_sent` big; `duration_ms` int; `ip_address` key(45); `user_agent` str(500)?. IX(`requested_at`); IX(`api_key_id`, `requested_at`).
- **`schema_migrations`** The migration ledger, see section 3.

Retention settings (D-024, used by #92): `retention.request_log_days` 365, `retention.audit_days` 365, `retention.snapshot_days` 30, `retention.finished_job_days` 30, `retention.unused_logo_days` 90, `retention.partner_after_last_key_days` 365. Admin accounts and sign-in history (kept 365 days) arrive with #61 in M8 as later migrations.

## 3. Migrations (#25)
- **Files:** `_sql/migrations/mysql/` and `_sql/migrations/sqlite/` (M12 adds `pgsql/`, `sqlsrv/`). Each change is a pair, `NNNN_short_name.up.sql` and `NNNN_short_name.down.sql` (4 digits, lower-case name), with the same numbers and names in every engine folder. Each file opens with a B1 header (`--` lines: purpose, issue, `Copyright © 2026 MWBM Partners. All rights reserved.`, rollback note). Each statement ends with `;` at a line end. Banned: triggers, procedures, views with bodies, `DELIMITER`, `USE`, `GRANT`, `DROP DATABASE`.
- **First set:** 0001 reference tables; 0002 guide tables; 0003 logos; 0004 collector tables; 0005 API access; 0006 audit and request logs; 0007 seeds (#29): sources `manual` (rank 0) and `legacy` (rank 1000000), the retention settings above, `served.ahead_days` 14, `served.lookback_default_days` 1, `merge.time_tolerance_seconds` 300, `merge.min_title_similarity` 60, `merge.auto_match_confidence` 80.
- **Ledger `schema_migrations`:** `version` int PK; `name` key(100); `checksum` key(64) (SHA-256 of the up file with LF line endings); `status` key(10) CHECK `applying|applied`; `applied_at` unix?; `duration_ms` int?. The runner creates this one table itself if it is missing (the only DDL outside the files).
- **Runner:** `src/Database/Migration/MigrationRunner.php`, used by `bin/migrate.php status|up|verify|down --to=NNNN`. `up` does the following. (1) Take an exclusive `flock()` on `storage/locks/migrate.lock`. (2) List the files and check names and up/down pairs. (3) Check that every applied row's file exists and its checksum matches; stop if not, because an applied migration is never edited (B13). (4) Stop if any row is `applying`: a MySQL migration failed half way, so restore the backup or run its down file by hand, then delete the row. (5) Stop if a pending number is lower than the highest applied. (6) Apply pending files in order. On SQLite (`transactionalDdl`), the statements and the ledger row go in one transaction. On MySQL, the runner writes the `applying` row, runs the statements, then marks the row `applied`; keep MySQL migrations small for this reason. (7) Run `verify`.
- **Verify:** reads the real structure (MySQL `information_schema` COLUMNS, STATISTICS, TABLE_CONSTRAINTS, KEY_COLUMN_USAGE; SQLite `PRAGMA table_info`, `index_list`, `index_info`, `foreign_key_list`) and compares it, as logical types, with `_sql/schema/schema.json`. That file is also the identifier allowlist (section 1), so code, engines and this document cannot drift. Any migration change updates `schema.json` in the same commit.
- **Rollback policy:** every up has a tested down. Down never runs automatically. On live data it needs a fresh, test-restored backup and the owner's approval, because downs of guide tables destroy history that is kept for ever (D-023, B13.7). The normal live rollback is the previous release plus the backup.
- **CI (new job `database`, extending the existing `phpunit` job):** matrix of PHP 8.4, 8.5 and 8.6 × SQLite, MySQL 8.4 and MariaDB 11.4. Service containers are pinned by digest; setup-php gets `extensions: mysqli, sqlite3`. Steps:
  1. `composer install`.
  2. `php bin/check-migrations.php`: pairs present, names matching across folders, headers present, no banned statements, and no migration file already on the base branch changed.
  3. On an empty database: `bin/migrate.php up`, then `verify`, then down to 0 and up again.
  4. PHPUnit with `NPE_TEST_DB` set to the engine and `NPE_REQUIRE_DB=1`, which turns "database not available" skips into failures.
  A separate `sql-lint` job runs a pinned `sqlfluff lint` with the `mysql` and `sqlite` dialects (D-013).
- **Live host:** there is no SSH (D-020), so how `up` is started on the live host is designed with the deploy pipeline (B13) and the M8 admin "database updates" screen, not in M2.

## 4. Build plan
Every step must pass PHPUnit, PHPStan level 8, PHPCS and `php -l` on PHP 8.4, 8.5 and 8.6, follow B1 comments and B7 full-form style, and use made-up test data only (B5). **Retry limit: 3 attempts per step** (attempt = build plus acceptance run); after the third failure stop, write what failed on the issue and hand back to the Opus planner. Each finished issue gets a Codex review, at most 3 rounds. Steps 3 and 4 may run in parallel; everything else runs in order.

| # | Step (issue) | Tier | Acceptance tests |
|---|---|---|---|
| 1 | `_sql/schema/schema.json` transcribed from section 2, plus `SchemaJsonTest` | Haiku | every table and column above present with the same logical type, nullability and keys; names match the regex; every FK target exists |
| 2 | Gateway core (#24): `Engine`, `Capabilities`, `Blob`, `Clock`, `SchemaCatalog`, exceptions, interface, SQL builder, `GatewayFactory` | Sonnet | no database needed: unknown name, quote character, wrong `?` count, bad param type and empty `$where` each throw `InvalidQueryException`; builder output for insert, all three upsert forms, update with `null` → `IS NULL`; factory refuses an unknown engine or missing extension without printing config values |
| 3 | `Sqlite3Driver` (#24) | Sonnet | abstract `GatewayContractTest` on `:memory:` and a temp file: every method; one insert gives exactly one row (re-run pitfall); nested transactions and savepoint rollback; each constraint kind mapped; a second connection holding the write lock gives `RetryableException` and the retried closure then succeeds; foreign keys enforced |
| 4 | `MysqliDriver` (#24) | Sonnet | same contract test on MySQL 8.4 and MariaDB 11.4; updating an unchanged row returns 1; session time zone is `+00:00`; a duplicate-key error on a made-up email does not contain the email |
| 5 | Migration runner, `bin/migrate.php`, `bin/check-migrations.php` (#25) | Sonnet | fixture migrations: apply plus ledger rows; edited file → checksum stop; out-of-order stop; `applying` row stop; second runner blocked by the lock; up, down, up round trip; `verify` reports a missing column and an extra index |
| 6 | Migrations 0001 to 0006, both engines (#26) | Haiku | `up`, `verify` and the round trip pass on all three engines; `check-migrations` and sqlfluff pass |
| 7 | CI `database` and `sql-lint` jobs | Haiku | all nine matrix jobs pass; a run with the database service missing fails instead of skipping |
| 8 | Seed migration 0007 (#29) and `SettingsRepository` | Haiku | both sources and every setting readable on all engines; `served.lookback_default_days` above 7 or `served.ahead_days` above 14 refused |
| 9 | Repositories for channels, priorities, airings (#26, #27) | Sonnet | contract tests on all engines, including the source-order rule (manual first and legacy last even when ranked otherwise) |
| 10 | Merge engine (#27): matcher, resolver, `resolved_airings` writer | Sonnet | list below |
| 11 | Legacy importer (#28): `bin/import-legacy.php --file=…` streams the HeidiSQL dump | Sonnet | list below |

**Step 10 tests (D-005), all on both engines:**
- BBC first for `times` and Radio Times first for `descriptions`: each wins its own group.
- A higher-ranked source that lacks a field: a lower source fills the gap.
- A newer value from the same source replaces the older one.
- Manual wins even when ranked last, and `is_cleared` hides the field.
- Legacy loses even when ranked first.
- The same `source_item_ref` matches the airing even after a time shift.
- A start within 300 s plus title similarity of at least 60 gives the same airing with a confidence score; otherwise a new airing is made.
- A lower-priority airing that overlaps a higher one is marked `is_hidden`.
- Disabling a source and resolving again removes its values.
- Resolving twice writes nothing the second time (same `content_hash`).
- Schedules across the UK clock changes (28 Mar 2027 and 31 Oct 2027, 01:00 UTC) give no gaps or duplicates and the expected UTC values.

**Step 11 tests (D-009, D-021, B5):**
- The fixture is a made-up dump containing both allowed and banned tables.
- Only `tblStations`, `tblBroadcasters`, `tblNetworks`, `tblLCNs`, `tblLCNCategories`, `tblChannelGraphics` and `tblGuide` are parsed. Every other table's INSERTs are skipped unread, and the run lists what it skipped.
- Contact emails, ad-client IDs, social links, geo points and stream URLs are never written.
- Stations become `channels` plus `channel_source_map` rows (source `legacy`, ref = `stationUID`). Broadcasters and networks become `organisations`. LCNs become `channel_numbers`, with the category taken from the `tblLCNCategories` ranges.
- `tblGuide` rows become airings at legacy priority, with `showHost` as a presenter credit.
- `timestamp` columns are read as UTC (the dump sets `TIME_ZONE='+00:00'`). `datetime` columns (`lcnGoLive`, `lcnKillDate`) are read as Europe/London.
- Logos (`graphicsDataURI` and the station base64 columns) are stored with `is_sanitised` = 0.
- A second run changes nothing.
- The importer refuses a file outside `_sql/_legacy/`.

## 5. Open questions for the owner
None: every choice above is technical or follows a decision record. Three applied readings the owner may correct; a correction becomes a new decision record:
1. Legacy contact emails, ad-client IDs, social links, geo points and stream URLs are not imported. D-009 names the tables, not the columns, so B5 minimum data applies.
2. Request logs keep full rows for 365 days and are then deleted, with no daily-count stage. D-024 replaced the 30-day figure in data inventory row 6.
3. Legacy `datetime` columns, which carry no time zone, are read as UK time.

## Plan closing line
_Steps 1 to 11 landed (commits `59d3c26` to `b58a15f`; Codex round 1 fixes in `ea94f1c`). Nothing remains from this plan except the untested full-size legacy import, tracked on the issue board._
