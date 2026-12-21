-- Migration 0004: collector tables (jobs, dead_letters, locks, snapshots, settings).
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 2). SQLite (STRICT tables).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `jobs` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `kind` TEXT NOT NULL CHECK (length(`kind`) <= 30),
    `source_id` INTEGER NOT NULL,
    `channel_id` INTEGER,
    `target_day` TEXT CHECK (length(`target_day`) <= 10),
    `dedupe_key` TEXT CHECK (length(`dedupe_key`) <= 200),
    `status` TEXT NOT NULL CHECK (length(`status`) <= 10),
    `priority` INTEGER NOT NULL,
    `attempts` INTEGER NOT NULL,
    `max_attempts` INTEGER NOT NULL,
    `next_try_at` INTEGER NOT NULL,
    `locked_by` TEXT CHECK (length(`locked_by`) <= 64),
    `locked_until` INTEGER,
    `last_error` TEXT CHECK (length(`last_error`) <= 1000),
    `payload_json` TEXT,
    `finished_at` INTEGER,
    `created_at` INTEGER NOT NULL,
    `updated_at` INTEGER NOT NULL,
    UNIQUE (`dedupe_key`),
    CHECK (`status` IN ('queued', 'running', 'done', 'dead')),
    FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT,
    FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE RESTRICT
) STRICT;

CREATE INDEX `ix_jobs_status_next_try_priority` ON `jobs` (`status`, `next_try_at`, `priority`);

CREATE INDEX `ix_jobs_finished_at` ON `jobs` (`finished_at`);

CREATE TABLE `dead_letters` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `job_id` INTEGER,
    `kind` TEXT NOT NULL CHECK (length(`kind`) <= 30),
    `source_id` INTEGER NOT NULL,
    `channel_id` INTEGER,
    `target_day` TEXT CHECK (length(`target_day`) <= 10),
    `payload_json` TEXT,
    `attempts` INTEGER NOT NULL,
    `last_error` TEXT NOT NULL CHECK (length(`last_error`) <= 1000),
    `failed_at` INTEGER NOT NULL,
    `resolved_at` INTEGER,
    `resolution` TEXT CHECK (length(`resolution`) <= 10),
    `resolved_by` TEXT CHECK (length(`resolved_by`) <= 100),
    CHECK (`resolution` IN ('requeued', 'discarded')),
    FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT,
    FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE RESTRICT
) STRICT;

CREATE INDEX `ix_dead_letters_resolved_failed` ON `dead_letters` (`resolved_at`, `failed_at`);

CREATE TABLE `locks` (
    `name` TEXT NOT NULL CHECK (length(`name`) <= 64),
    `owner` TEXT NOT NULL CHECK (length(`owner`) <= 64),
    `expires_at` INTEGER NOT NULL,
    PRIMARY KEY (`name`)
) STRICT;

CREATE TABLE `snapshots` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `source_id` INTEGER NOT NULL,
    `job_id` INTEGER,
    `fetched_at` INTEGER NOT NULL,
    `request_url` TEXT NOT NULL CHECK (length(`request_url`) <= 2000),
    `http_status` INTEGER NOT NULL,
    `content_type` TEXT CHECK (length(`content_type`) <= 100),
    `sha256` TEXT NOT NULL CHECK (length(`sha256`) <= 64),
    `bytes_raw` INTEGER NOT NULL,
    `bytes_gz` INTEGER NOT NULL,
    `storage_path` TEXT NOT NULL CHECK (length(`storage_path`) <= 255),
    `parser_version` TEXT CHECK (length(`parser_version`) <= 20),
    `parsed_at` INTEGER,
    `expires_at` INTEGER NOT NULL,
    FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) STRICT;

CREATE INDEX `ix_snapshots_source_fetched` ON `snapshots` (`source_id`, `fetched_at`);

CREATE INDEX `ix_snapshots_sha256` ON `snapshots` (`sha256`);

CREATE INDEX `ix_snapshots_expires_at` ON `snapshots` (`expires_at`);

CREATE TABLE `settings` (
    `name` TEXT NOT NULL CHECK (length(`name`) <= 100),
    `value_json` TEXT NOT NULL,
    `updated_at` INTEGER NOT NULL,
    `updated_by` TEXT CHECK (length(`updated_by`) <= 100),
    PRIMARY KEY (`name`)
) STRICT;
