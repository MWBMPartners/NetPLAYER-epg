-- Migration 0003: logo tables (logos, channel_logos). Logo files are stored by hash outside the web root (D-006).
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 2). SQLite (STRICT tables).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `logos` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `sha256` TEXT NOT NULL CHECK (length(`sha256`) <= 64),
    `format` TEXT NOT NULL CHECK (length(`format`) <= 10),
    `width` INTEGER,
    `height` INTEGER,
    `bytes` INTEGER NOT NULL,
    `storage_path` TEXT NOT NULL CHECK (length(`storage_path`) <= 255),
    `original_url` TEXT CHECK (length(`original_url`) <= 2000),
    `is_sanitised` INTEGER NOT NULL,
    `last_used_at` INTEGER,
    `created_at` INTEGER NOT NULL,
    UNIQUE (`sha256`),
    CHECK (`format` IN ('svg', 'png', 'jpeg', 'webp')),
    CHECK (`is_sanitised` IN (0, 1))
) STRICT;

CREATE TABLE `channel_logos` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `channel_id` INTEGER NOT NULL,
    `logo_id` INTEGER NOT NULL,
    `source_id` INTEGER NOT NULL,
    `tags` TEXT NOT NULL CHECK (length(`tags`) <= 200),
    `is_in_use` INTEGER NOT NULL,
    `sort_order` INTEGER NOT NULL,
    `created_at` INTEGER NOT NULL,
    `updated_at` INTEGER NOT NULL,
    UNIQUE (`channel_id`, `logo_id`),
    CHECK (`is_in_use` IN (0, 1)),
    FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE CASCADE,
    FOREIGN KEY (`logo_id`) REFERENCES `logos` (`id`) ON DELETE RESTRICT,
    FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) STRICT;
