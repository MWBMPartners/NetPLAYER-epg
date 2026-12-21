-- Migration 0006: audit log and API request log (audit_log, request_logs). Append-only in code (D-020).
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 2). SQLite (STRICT tables).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `audit_log` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `occurred_at` INTEGER NOT NULL,
    `actor_type` TEXT NOT NULL CHECK (length(`actor_type`) <= 10),
    `actor_id` INTEGER,
    `actor_label` TEXT CHECK (length(`actor_label`) <= 100),
    `action` TEXT NOT NULL CHECK (length(`action`) <= 60),
    `target_type` TEXT CHECK (length(`target_type`) <= 40),
    `target_id` TEXT CHECK (length(`target_id`) <= 100),
    `details_json` TEXT,
    CHECK (`actor_type` IN ('admin', 'system', 'cli'))
) STRICT;

CREATE INDEX `ix_audit_log_occurred_at` ON `audit_log` (`occurred_at`);

CREATE INDEX `ix_audit_log_target` ON `audit_log` (`target_type`, `target_id`);

CREATE TABLE `request_logs` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `requested_at` INTEGER NOT NULL,
    `api_key_id` INTEGER,
    `key_prefix` TEXT CHECK (length(`key_prefix`) <= 16),
    `method` TEXT NOT NULL CHECK (length(`method`) <= 7),
    `path` TEXT NOT NULL CHECK (length(`path`) <= 500),
    `status_code` INTEGER NOT NULL,
    `bytes_sent` INTEGER NOT NULL,
    `duration_ms` INTEGER NOT NULL,
    `ip_address` TEXT NOT NULL CHECK (length(`ip_address`) <= 45),
    `user_agent` TEXT CHECK (length(`user_agent`) <= 500)
) STRICT;

CREATE INDEX `ix_request_logs_requested_at` ON `request_logs` (`requested_at`);

CREATE INDEX `ix_request_logs_api_key_requested` ON `request_logs` (`api_key_id`, `requested_at`);
