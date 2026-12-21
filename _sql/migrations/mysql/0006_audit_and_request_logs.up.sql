-- Migration 0006: audit log and API request log (audit_log, request_logs). Append-only in code (D-020).
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 2). MySQL and MariaDB.
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `audit_log` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `occurred_at` BIGINT NOT NULL,
    `actor_type` VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `actor_id` BIGINT NULL,
    `actor_label` VARCHAR(100) NULL,
    `action` VARCHAR(60) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `target_type` VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `target_id` VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `details_json` MEDIUMTEXT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_audit_log_occurred_at` (`occurred_at`),
    KEY `ix_audit_log_target` (`target_type`, `target_id`),
    CHECK (`actor_type` IN ('admin', 'system', 'cli'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `request_logs` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `requested_at` BIGINT NOT NULL,
    `api_key_id` BIGINT NULL,
    `key_prefix` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `method` VARCHAR(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `path` VARCHAR(500) NOT NULL,
    `status_code` INT NOT NULL,
    `bytes_sent` BIGINT NOT NULL,
    `duration_ms` INT NOT NULL,
    `ip_address` VARCHAR(45) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `user_agent` VARCHAR(500) NULL,
    PRIMARY KEY (`id`),
    KEY `ix_request_logs_requested_at` (`requested_at`),
    KEY `ix_request_logs_api_key_requested` (`api_key_id`, `requested_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
