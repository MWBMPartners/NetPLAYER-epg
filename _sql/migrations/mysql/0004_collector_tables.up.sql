-- Migration 0004: collector tables (jobs, dead_letters, locks, snapshots, settings).
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 2). MySQL and MariaDB.
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `jobs` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `kind` VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `source_id` BIGINT NOT NULL,
    `channel_id` BIGINT NULL,
    `target_day` VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `dedupe_key` VARCHAR(200) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `status` VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `priority` INT NOT NULL,
    `attempts` INT NOT NULL,
    `max_attempts` INT NOT NULL,
    `next_try_at` BIGINT NOT NULL,
    `locked_by` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `locked_until` BIGINT NULL,
    `last_error` VARCHAR(1000) NULL,
    `payload_json` MEDIUMTEXT NULL,
    `finished_at` BIGINT NULL,
    `created_at` BIGINT NOT NULL,
    `updated_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_jobs_dedupe_key` (`dedupe_key`),
    KEY `ix_jobs_status_next_try_priority` (`status`, `next_try_at`, `priority`),
    KEY `ix_jobs_finished_at` (`finished_at`),
    CHECK (`status` IN ('queued', 'running', 'done', 'dead')),
    CONSTRAINT `fk_jobs_source_id` FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_jobs_channel_id` FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `dead_letters` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `job_id` BIGINT NULL,
    `kind` VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `source_id` BIGINT NOT NULL,
    `channel_id` BIGINT NULL,
    `target_day` VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `payload_json` MEDIUMTEXT NULL,
    `attempts` INT NOT NULL,
    `last_error` VARCHAR(1000) NOT NULL,
    `failed_at` BIGINT NOT NULL,
    `resolved_at` BIGINT NULL,
    `resolution` VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `resolved_by` VARCHAR(100) NULL,
    PRIMARY KEY (`id`),
    KEY `ix_dead_letters_resolved_failed` (`resolved_at`, `failed_at`),
    CHECK (`resolution` IN ('requeued', 'discarded')),
    CONSTRAINT `fk_dead_letters_source_id` FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_dead_letters_channel_id` FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `locks` (
    `name` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `owner` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `expires_at` BIGINT NOT NULL,
    PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `snapshots` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `source_id` BIGINT NOT NULL,
    `job_id` BIGINT NULL,
    `fetched_at` BIGINT NOT NULL,
    `request_url` VARCHAR(2000) NOT NULL,
    `http_status` INT NOT NULL,
    `content_type` VARCHAR(100) NULL,
    `sha256` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `bytes_raw` BIGINT NOT NULL,
    `bytes_gz` BIGINT NOT NULL,
    `storage_path` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `parser_version` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `parsed_at` BIGINT NULL,
    `expires_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_snapshots_source_fetched` (`source_id`, `fetched_at`),
    KEY `ix_snapshots_sha256` (`sha256`),
    KEY `ix_snapshots_expires_at` (`expires_at`),
    CONSTRAINT `fk_snapshots_source_id` FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `settings` (
    `name` VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `value_json` MEDIUMTEXT NOT NULL,
    `updated_at` BIGINT NOT NULL,
    `updated_by` VARCHAR(100) NULL,
    PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
