-- Migration 0005: API access (partners, api_keys, api_key_scopes). Keys are stored only as HMAC hashes (D-018, D-022).
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 2). SQLite (STRICT tables).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `partners` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `name` TEXT NOT NULL CHECK (length(`name`) <= 200),
    `contact_name` TEXT CHECK (length(`contact_name`) <= 200),
    `contact_email` TEXT CHECK (length(`contact_email`) <= 320),
    `contact_phone` TEXT CHECK (length(`contact_phone`) <= 40),
    `agreement_at` INTEGER,
    `status` TEXT NOT NULL CHECK (length(`status`) <= 10),
    `closed_at` INTEGER,
    `notes` TEXT,
    `created_at` INTEGER NOT NULL,
    `updated_at` INTEGER NOT NULL,
    CHECK (`status` IN ('active', 'suspended', 'closed'))
) STRICT;

CREATE TABLE `api_keys` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `partner_id` INTEGER NOT NULL,
    `prefix` TEXT NOT NULL CHECK (length(`prefix`) <= 16),
    `key_hash` TEXT NOT NULL CHECK (length(`key_hash`) <= 64),
    `kind` TEXT NOT NULL CHECK (length(`kind`) <= 20),
    `label` TEXT NOT NULL CHECK (length(`label`) <= 100),
    `rate_limit_per_minute` INTEGER NOT NULL,
    `allowed_origins_json` TEXT,
    `expires_at` INTEGER,
    `revoked_at` INTEGER,
    `last_used_at` INTEGER,
    `created_at` INTEGER NOT NULL,
    `updated_at` INTEGER NOT NULL,
    UNIQUE (`prefix`),
    UNIQUE (`key_hash`),
    CHECK (`kind` IN ('standard', 'download_only', 'admin')),
    FOREIGN KEY (`partner_id`) REFERENCES `partners` (`id`) ON DELETE RESTRICT
) STRICT;

CREATE TABLE `api_key_scopes` (
    `api_key_id` INTEGER NOT NULL,
    `scope` TEXT NOT NULL CHECK (length(`scope`) <= 40),
    PRIMARY KEY (`api_key_id`, `scope`),
    FOREIGN KEY (`api_key_id`) REFERENCES `api_keys` (`id`) ON DELETE CASCADE
) STRICT;
