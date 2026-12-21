-- Migration 0008: collector state (source_state, host_state, http_cache, fetch_state) and snapshots.context_json.
-- Issue: #30 to #33 (docs/COLLECTOR-DESIGN.md section 6, step 1). SQLite (STRICT tables).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file. Never runs automatically (B13).

-- Per-provider breaker, throttle and budget state (COLLECTOR-DESIGN section 1 and section 2).
CREATE TABLE `source_state` (
    `source_id` INTEGER NOT NULL,
    `breaker_state` TEXT NOT NULL CHECK (length(`breaker_state`) <= 10),
    `consecutive_failures` INTEGER NOT NULL,
    `breaker_pause_seconds` INTEGER NOT NULL,
    `throttle_seconds` INTEGER NOT NULL,
    `budget_milli` INTEGER NOT NULL,
    `budget_refilled_ms` INTEGER NOT NULL,
    `retry_after_until` INTEGER,
    `budget_halved_until` INTEGER,
    `last_success_at` INTEGER,
    `last_failure_at` INTEGER,
    `legal_hold` INTEGER NOT NULL,
    `updated_at` INTEGER NOT NULL,
    PRIMARY KEY (`source_id`),
    CHECK (`breaker_state` IN ('closed', 'open', 'half_open')),
    CHECK (`legal_hold` IN (0, 1)),
    FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) STRICT;

-- Per-host pacing and robots.txt cache (COLLECTOR-DESIGN section 1, RobotsPolicy and Pacer).
CREATE TABLE `host_state` (
    `host` TEXT NOT NULL CHECK (length(`host`) <= 253),
    `next_allowed_ms` INTEGER NOT NULL,
    `robots_status` TEXT CHECK (length(`robots_status`) <= 12),
    `robots_body` TEXT,
    `robots_fetched_at` INTEGER,
    `crawl_delay_ms` INTEGER,
    `updated_at` INTEGER NOT NULL,
    PRIMARY KEY (`host`),
    CHECK (`robots_status` IN ('allow_all', 'parsed', 'disallow_all'))
) STRICT;

-- Conditional-request memory per address (COLLECTOR-DESIGN section 1, step 5 and step 8).
CREATE TABLE `http_cache` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `source_id` INTEGER NOT NULL,
    `url_hash` TEXT NOT NULL CHECK (length(`url_hash`) <= 64),
    `request_url` TEXT NOT NULL CHECK (length(`request_url`) <= 2000),
    `etag` TEXT CHECK (length(`etag`) <= 500),
    `last_modified` TEXT CHECK (length(`last_modified`) <= 100),
    `max_age_until` INTEGER,
    `last_snapshot_id` INTEGER,
    `last_sha256` TEXT CHECK (length(`last_sha256`) <= 64),
    `last_fetched_at` INTEGER NOT NULL,
    UNIQUE (`source_id`, `url_hash`),
    FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) STRICT;

-- What was last fetched for each channel and day (COLLECTOR-DESIGN section 2, RefreshPlanner).
CREATE TABLE `fetch_state` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `source_id` INTEGER NOT NULL,
    `channel_id` INTEGER NOT NULL,
    `target_day` TEXT NOT NULL CHECK (length(`target_day`) <= 10),
    `last_attempt_at` INTEGER,
    `last_success_at` INTEGER,
    `last_outcome` TEXT CHECK (length(`last_outcome`) <= 20),
    `last_snapshot_id` INTEGER,
    UNIQUE (`source_id`, `channel_id`, `target_day`),
    FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT,
    FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE CASCADE
) STRICT;

-- Why a snapshot was taken: kind, channel code, target day and step name, never a secret (COLLECTOR-DESIGN section 3).
-- JSON text, checked by the code with json_valid() before it is written (DATABASE-DESIGN section 2).
ALTER TABLE `snapshots` ADD COLUMN `context_json` TEXT;
