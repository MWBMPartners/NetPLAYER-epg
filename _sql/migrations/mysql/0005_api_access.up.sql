-- Migration 0005: API access (partners, api_keys, api_key_scopes). Keys are stored only as HMAC hashes (D-018, D-022).
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 2). MySQL and MariaDB.
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `partners` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(200) NOT NULL,
    `contact_name` VARCHAR(200) NULL,
    `contact_email` VARCHAR(320) NULL,
    `contact_phone` VARCHAR(40) NULL,
    `agreement_at` BIGINT NULL,
    `status` VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `closed_at` BIGINT NULL,
    `notes` MEDIUMTEXT NULL,
    `created_at` BIGINT NOT NULL,
    `updated_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    CHECK (`status` IN ('active', 'suspended', 'closed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `api_keys` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `partner_id` BIGINT NOT NULL,
    `prefix` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `key_hash` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `kind` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `label` VARCHAR(100) NOT NULL,
    `rate_limit_per_minute` INT NOT NULL,
    `allowed_origins_json` MEDIUMTEXT NULL,
    `expires_at` BIGINT NULL,
    `revoked_at` BIGINT NULL,
    `last_used_at` BIGINT NULL,
    `created_at` BIGINT NOT NULL,
    `updated_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_api_keys_prefix` (`prefix`),
    UNIQUE KEY `uq_api_keys_key_hash` (`key_hash`),
    CHECK (`kind` IN ('standard', 'download_only', 'admin')),
    CONSTRAINT `fk_api_keys_partner_id` FOREIGN KEY (`partner_id`) REFERENCES `partners` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `api_key_scopes` (
    `api_key_id` BIGINT NOT NULL,
    `scope` VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (`api_key_id`, `scope`),
    CONSTRAINT `fk_api_key_scopes_api_key_id` FOREIGN KEY (`api_key_id`) REFERENCES `api_keys` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
