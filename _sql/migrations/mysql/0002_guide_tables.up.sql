-- Migration 0002: guide tables (airings, airing_sources, airing_values, resolved_airings). Kept for ever (D-023).
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 2). MySQL and MariaDB.
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `airings` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `channel_id` BIGINT NOT NULL,
    `start_at` BIGINT NOT NULL,
    `end_at` BIGINT NOT NULL,
    `status` VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `title_key` VARCHAR(200) NOT NULL,
    `created_at` BIGINT NOT NULL,
    `updated_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_airings_channel_start` (`channel_id`, `start_at`),
    CHECK (`end_at` > `start_at`),
    CHECK (`status` IN ('active', 'withdrawn')),
    CONSTRAINT `fk_airings_channel_id` FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `airing_sources` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `airing_id` BIGINT NOT NULL,
    `source_id` BIGINT NOT NULL,
    `source_item_ref` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `start_at` BIGINT NOT NULL,
    `end_at` BIGINT NOT NULL,
    `match_confidence` INT NOT NULL,
    `match_method` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `is_withdrawn` TINYINT(1) NOT NULL,
    `first_seen_at` BIGINT NOT NULL,
    `last_seen_at` BIGINT NOT NULL,
    `snapshot_id` BIGINT NULL,
    `created_at` BIGINT NOT NULL,
    `updated_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_airing_sources_airing_source` (`airing_id`, `source_id`),
    KEY `ix_airing_sources_source_item_ref` (`source_id`, `source_item_ref`),
    CHECK (`match_confidence` BETWEEN 0 AND 100),
    CHECK (`match_method` IN ('ref', 'time_title', 'manual', 'import')),
    CHECK (`is_withdrawn` IN (0, 1)),
    CONSTRAINT `fk_airing_sources_airing_id` FOREIGN KEY (`airing_id`) REFERENCES `airings` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_airing_sources_source_id` FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `airing_values` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `airing_id` BIGINT NOT NULL,
    `source_id` BIGINT NOT NULL,
    `field` VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `value_text` MEDIUMTEXT NULL,
    `is_cleared` TINYINT(1) NOT NULL,
    `observed_at` BIGINT NOT NULL,
    `snapshot_id` BIGINT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_airing_values_airing_source_field` (`airing_id`, `source_id`, `field`),
    KEY `ix_airing_values_source_observed` (`source_id`, `observed_at`),
    CHECK (`is_cleared` IN (0, 1)),
    CONSTRAINT `fk_airing_values_airing_id` FOREIGN KEY (`airing_id`) REFERENCES `airings` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_airing_values_source_id` FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `resolved_airings` (
    `airing_id` BIGINT NOT NULL,
    `channel_id` BIGINT NOT NULL,
    `start_at` BIGINT NOT NULL,
    `end_at` BIGINT NOT NULL,
    `title` VARCHAR(500) NULL,
    `is_hidden` TINYINT(1) NOT NULL,
    `data_json` MEDIUMTEXT NOT NULL,
    `sources_json` MEDIUMTEXT NOT NULL,
    `content_hash` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `resolved_at` BIGINT NOT NULL,
    PRIMARY KEY (`airing_id`),
    KEY `ix_resolved_airings_channel_start` (`channel_id`, `start_at`),
    KEY `ix_resolved_airings_resolved_at` (`resolved_at`),
    CHECK (`is_hidden` IN (0, 1)),
    CONSTRAINT `fk_resolved_airings_airing_id` FOREIGN KEY (`airing_id`) REFERENCES `airings` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_resolved_airings_channel_id` FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
