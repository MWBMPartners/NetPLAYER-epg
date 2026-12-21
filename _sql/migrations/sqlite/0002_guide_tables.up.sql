-- Migration 0002: guide tables (airings, airing_sources, airing_values, resolved_airings). Kept for ever (D-023).
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 2). SQLite (STRICT tables).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `airings` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `channel_id` INTEGER NOT NULL,
    `start_at` INTEGER NOT NULL,
    `end_at` INTEGER NOT NULL,
    `status` TEXT NOT NULL CHECK (length(`status`) <= 10),
    `title_key` TEXT NOT NULL CHECK (length(`title_key`) <= 200),
    `created_at` INTEGER NOT NULL,
    `updated_at` INTEGER NOT NULL,
    CHECK (`end_at` > `start_at`),
    CHECK (`status` IN ('active', 'withdrawn')),
    FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE RESTRICT
) STRICT;

CREATE INDEX `ix_airings_channel_start` ON `airings` (`channel_id`, `start_at`);

CREATE TABLE `airing_sources` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `airing_id` INTEGER NOT NULL,
    `source_id` INTEGER NOT NULL,
    `source_item_ref` TEXT CHECK (length(`source_item_ref`) <= 255),
    `start_at` INTEGER NOT NULL,
    `end_at` INTEGER NOT NULL,
    `match_confidence` INTEGER NOT NULL,
    `match_method` TEXT NOT NULL CHECK (length(`match_method`) <= 20),
    `is_withdrawn` INTEGER NOT NULL,
    `first_seen_at` INTEGER NOT NULL,
    `last_seen_at` INTEGER NOT NULL,
    `snapshot_id` INTEGER,
    `created_at` INTEGER NOT NULL,
    `updated_at` INTEGER NOT NULL,
    UNIQUE (`airing_id`, `source_id`),
    CHECK (`match_confidence` BETWEEN 0 AND 100),
    CHECK (`match_method` IN ('ref', 'time_title', 'manual', 'import')),
    CHECK (`is_withdrawn` IN (0, 1)),
    FOREIGN KEY (`airing_id`) REFERENCES `airings` (`id`) ON DELETE CASCADE,
    FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) STRICT;

CREATE INDEX `ix_airing_sources_source_item_ref` ON `airing_sources` (`source_id`, `source_item_ref`);

CREATE TABLE `airing_values` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `airing_id` INTEGER NOT NULL,
    `source_id` INTEGER NOT NULL,
    `field` TEXT NOT NULL CHECK (length(`field`) <= 40),
    `value_text` TEXT,
    `is_cleared` INTEGER NOT NULL,
    `observed_at` INTEGER NOT NULL,
    `snapshot_id` INTEGER,
    UNIQUE (`airing_id`, `source_id`, `field`),
    CHECK (`is_cleared` IN (0, 1)),
    FOREIGN KEY (`airing_id`) REFERENCES `airings` (`id`) ON DELETE CASCADE,
    FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) STRICT;

CREATE INDEX `ix_airing_values_source_observed` ON `airing_values` (`source_id`, `observed_at`);

CREATE TABLE `resolved_airings` (
    `airing_id` INTEGER NOT NULL,
    `channel_id` INTEGER NOT NULL,
    `start_at` INTEGER NOT NULL,
    `end_at` INTEGER NOT NULL,
    `title` TEXT CHECK (length(`title`) <= 500),
    `is_hidden` INTEGER NOT NULL,
    `data_json` TEXT NOT NULL,
    `sources_json` TEXT NOT NULL,
    `content_hash` TEXT NOT NULL CHECK (length(`content_hash`) <= 64),
    `resolved_at` INTEGER NOT NULL,
    PRIMARY KEY (`airing_id`),
    CHECK (`is_hidden` IN (0, 1)),
    FOREIGN KEY (`airing_id`) REFERENCES `airings` (`id`) ON DELETE CASCADE,
    FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE RESTRICT
) STRICT;

CREATE INDEX `ix_resolved_airings_channel_start` ON `resolved_airings` (`channel_id`, `start_at`);

CREATE INDEX `ix_resolved_airings_resolved_at` ON `resolved_airings` (`resolved_at`);
