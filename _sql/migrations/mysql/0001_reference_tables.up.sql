-- Migration 0001: reference tables (sources, organisations, channels, channel_numbers, channel_source_map, channel_priorities).
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 2). MySQL and MariaDB.
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `sources` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `name` VARCHAR(120) NOT NULL,
    `kind` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `default_rank` INT NOT NULL,
    `is_enabled` TINYINT(1) NOT NULL,
    `paused_until` BIGINT NULL,
    `credit_text` VARCHAR(500) NULL,
    `register_path` VARCHAR(200) NULL,
    `created_at` BIGINT NOT NULL,
    `updated_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sources_code` (`code`),
    CHECK (`kind` IN ('manual', 'official', 'provider', 'url', 'legacy', 'enrichment')),
    CHECK (`is_enabled` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `organisations` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `name` VARCHAR(200) NOT NULL,
    `kind` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `parent_id` BIGINT NULL,
    `country` VARCHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `website_url` VARCHAR(2000) NULL,
    `origin_source_id` BIGINT NOT NULL,
    `created_at` BIGINT NOT NULL,
    `updated_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_organisations_code` (`code`),
    CHECK (`kind` IN ('broadcaster', 'network')),
    CONSTRAINT `fk_organisations_parent_id` FOREIGN KEY (`parent_id`) REFERENCES `organisations` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_organisations_origin_source_id` FOREIGN KEY (`origin_source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `channels` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `code` VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `name` VARCHAR(200) NOT NULL,
    `short_name` VARCHAR(60) NULL,
    `kind` VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `status` VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `retired_at` BIGINT NULL,
    `country` VARCHAR(2) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `language` VARCHAR(35) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `time_zone` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `broadcaster_id` BIGINT NULL,
    `network_id` BIGINT NULL,
    `tagline` VARCHAR(300) NULL,
    `description` MEDIUMTEXT NULL,
    `branding_json` MEDIUMTEXT NULL,
    `capabilities_json` MEDIUMTEXT NULL,
    `broadcast_ids_json` MEDIUMTEXT NULL,
    `origin_source_id` BIGINT NOT NULL,
    `created_at` BIGINT NOT NULL,
    `updated_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_channels_code` (`code`),
    KEY `ix_channels_status_kind` (`status`, `kind`),
    CHECK (`code` REGEXP '^[a-z0-9][a-z0-9.-]*$'),
    CHECK (`kind` IN ('tv', 'radio')),
    CHECK (`status` IN ('active', 'retired')),
    CONSTRAINT `fk_channels_broadcaster_id` FOREIGN KEY (`broadcaster_id`) REFERENCES `organisations` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_channels_network_id` FOREIGN KEY (`network_id`) REFERENCES `organisations` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_channels_origin_source_id` FOREIGN KEY (`origin_source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `channel_numbers` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `channel_id` BIGINT NOT NULL,
    `platform` VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `region` VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `number` INT NOT NULL,
    `category` VARCHAR(100) NULL,
    `valid_from` BIGINT NULL,
    `valid_to` BIGINT NULL,
    `source_id` BIGINT NOT NULL,
    `created_at` BIGINT NOT NULL,
    `updated_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_channel_numbers_slot` (`channel_id`, `platform`, `region`, `number`),
    KEY `ix_channel_numbers_platform_number` (`platform`, `number`),
    CONSTRAINT `fk_channel_numbers_channel_id` FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_channel_numbers_source_id` FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `channel_source_map` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `channel_id` BIGINT NOT NULL,
    `source_id` BIGINT NOT NULL,
    `source_channel_ref` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `source_channel_name` VARCHAR(200) NULL,
    `rank` INT NULL,
    `is_enabled` TINYINT(1) NOT NULL,
    `options_json` MEDIUMTEXT NULL,
    `last_seen_at` BIGINT NULL,
    `created_at` BIGINT NOT NULL,
    `updated_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_channel_source_map_source_ref` (`source_id`, `source_channel_ref`),
    UNIQUE KEY `uq_channel_source_map_channel_source` (`channel_id`, `source_id`),
    CHECK (`is_enabled` IN (0, 1)),
    CONSTRAINT `fk_channel_source_map_channel_id` FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_channel_source_map_source_id` FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `channel_priorities` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `channel_id` BIGINT NOT NULL,
    `field_group` VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `source_id` BIGINT NOT NULL,
    `rank` INT NOT NULL,
    `created_at` BIGINT NOT NULL,
    `updated_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_channel_priorities_slot` (`channel_id`, `field_group`, `source_id`),
    CONSTRAINT `fk_channel_priorities_channel_id` FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_channel_priorities_source_id` FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
