-- Migration 0001: reference tables (sources, organisations, channels, channel_numbers, channel_source_map, channel_priorities).
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 2). SQLite (STRICT tables).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `sources` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `code` TEXT NOT NULL CHECK (length(`code`) <= 40),
    `name` TEXT NOT NULL CHECK (length(`name`) <= 120),
    `kind` TEXT NOT NULL CHECK (length(`kind`) <= 20),
    `default_rank` INTEGER NOT NULL,
    `is_enabled` INTEGER NOT NULL,
    `paused_until` INTEGER,
    `credit_text` TEXT CHECK (length(`credit_text`) <= 500),
    `register_path` TEXT CHECK (length(`register_path`) <= 200),
    `created_at` INTEGER NOT NULL,
    `updated_at` INTEGER NOT NULL,
    UNIQUE (`code`),
    CHECK (`kind` IN ('manual', 'official', 'provider', 'url', 'legacy', 'enrichment')),
    CHECK (`is_enabled` IN (0, 1))
) STRICT;

CREATE TABLE `organisations` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `code` TEXT NOT NULL CHECK (length(`code`) <= 64),
    `name` TEXT NOT NULL CHECK (length(`name`) <= 200),
    `kind` TEXT NOT NULL CHECK (length(`kind`) <= 20),
    `parent_id` INTEGER,
    `country` TEXT CHECK (length(`country`) <= 2),
    `website_url` TEXT CHECK (length(`website_url`) <= 2000),
    `origin_source_id` INTEGER NOT NULL,
    `created_at` INTEGER NOT NULL,
    `updated_at` INTEGER NOT NULL,
    UNIQUE (`code`),
    CHECK (`kind` IN ('broadcaster', 'network')),
    FOREIGN KEY (`parent_id`) REFERENCES `organisations` (`id`) ON DELETE RESTRICT,
    FOREIGN KEY (`origin_source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) STRICT;

CREATE TABLE `channels` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `code` TEXT NOT NULL CHECK (length(`code`) <= 100),
    `name` TEXT NOT NULL CHECK (length(`name`) <= 200),
    `short_name` TEXT CHECK (length(`short_name`) <= 60),
    `kind` TEXT NOT NULL CHECK (length(`kind`) <= 10),
    `status` TEXT NOT NULL CHECK (length(`status`) <= 10),
    `retired_at` INTEGER,
    `country` TEXT CHECK (length(`country`) <= 2),
    `language` TEXT CHECK (length(`language`) <= 35),
    `time_zone` TEXT NOT NULL CHECK (length(`time_zone`) <= 64),
    `broadcaster_id` INTEGER,
    `network_id` INTEGER,
    `tagline` TEXT CHECK (length(`tagline`) <= 300),
    `description` TEXT,
    `branding_json` TEXT,
    `capabilities_json` TEXT,
    `broadcast_ids_json` TEXT,
    `origin_source_id` INTEGER NOT NULL,
    `created_at` INTEGER NOT NULL,
    `updated_at` INTEGER NOT NULL,
    UNIQUE (`code`),
    CHECK (`code` GLOB '[a-z0-9]*' AND `code` NOT GLOB '*[^-a-z0-9.]*'),
    CHECK (`kind` IN ('tv', 'radio')),
    CHECK (`status` IN ('active', 'retired')),
    FOREIGN KEY (`broadcaster_id`) REFERENCES `organisations` (`id`) ON DELETE RESTRICT,
    FOREIGN KEY (`network_id`) REFERENCES `organisations` (`id`) ON DELETE RESTRICT,
    FOREIGN KEY (`origin_source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) STRICT;

CREATE INDEX `ix_channels_status_kind` ON `channels` (`status`, `kind`);

CREATE TABLE `channel_numbers` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `channel_id` INTEGER NOT NULL,
    `platform` TEXT NOT NULL CHECK (length(`platform`) <= 40),
    `region` TEXT NOT NULL CHECK (length(`region`) <= 40),
    `number` INTEGER NOT NULL,
    `category` TEXT CHECK (length(`category`) <= 100),
    `valid_from` INTEGER,
    `valid_to` INTEGER,
    `source_id` INTEGER NOT NULL,
    `created_at` INTEGER NOT NULL,
    `updated_at` INTEGER NOT NULL,
    UNIQUE (`channel_id`, `platform`, `region`, `number`),
    FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE CASCADE,
    FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) STRICT;

CREATE INDEX `ix_channel_numbers_platform_number` ON `channel_numbers` (`platform`, `number`);

CREATE TABLE `channel_source_map` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `channel_id` INTEGER NOT NULL,
    `source_id` INTEGER NOT NULL,
    `source_channel_ref` TEXT NOT NULL CHECK (length(`source_channel_ref`) <= 255),
    `source_channel_name` TEXT CHECK (length(`source_channel_name`) <= 200),
    `rank` INTEGER,
    `is_enabled` INTEGER NOT NULL,
    `options_json` TEXT,
    `last_seen_at` INTEGER,
    `created_at` INTEGER NOT NULL,
    `updated_at` INTEGER NOT NULL,
    UNIQUE (`source_id`, `source_channel_ref`),
    UNIQUE (`channel_id`, `source_id`),
    CHECK (`is_enabled` IN (0, 1)),
    FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE CASCADE,
    FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) STRICT;

CREATE TABLE `channel_priorities` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `channel_id` INTEGER NOT NULL,
    `field_group` TEXT NOT NULL CHECK (length(`field_group`) <= 30),
    `source_id` INTEGER NOT NULL,
    `rank` INTEGER NOT NULL,
    `created_at` INTEGER NOT NULL,
    `updated_at` INTEGER NOT NULL,
    UNIQUE (`channel_id`, `field_group`, `source_id`),
    FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE CASCADE,
    FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) STRICT;
