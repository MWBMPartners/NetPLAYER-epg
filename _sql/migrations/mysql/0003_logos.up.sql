-- Migration 0003: logo tables (logos, channel_logos). Logo files are stored by hash outside the web root (D-006).
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 2). MySQL and MariaDB.
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `logos` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `sha256` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `format` VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `width` INT NULL,
    `height` INT NULL,
    `bytes` INT NOT NULL,
    `storage_path` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `original_url` VARCHAR(2000) NULL,
    `is_sanitised` TINYINT(1) NOT NULL,
    `last_used_at` BIGINT NULL,
    `created_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_logos_sha256` (`sha256`),
    CHECK (`format` IN ('svg', 'png', 'jpeg', 'webp')),
    CHECK (`is_sanitised` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `channel_logos` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `channel_id` BIGINT NOT NULL,
    `logo_id` BIGINT NOT NULL,
    `source_id` BIGINT NOT NULL,
    `tags` VARCHAR(200) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `is_in_use` TINYINT(1) NOT NULL,
    `sort_order` INT NOT NULL,
    `created_at` BIGINT NOT NULL,
    `updated_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_channel_logos_channel_logo` (`channel_id`, `logo_id`),
    CHECK (`is_in_use` IN (0, 1)),
    CONSTRAINT `fk_channel_logos_channel_id` FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_channel_logos_logo_id` FOREIGN KEY (`logo_id`) REFERENCES `logos` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_channel_logos_source_id` FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
