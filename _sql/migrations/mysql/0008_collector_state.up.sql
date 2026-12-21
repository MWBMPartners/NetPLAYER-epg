-- Migration 0008: collector state (source_state, host_state, http_cache, fetch_state) and snapshots.context_json.
-- Issue: #30 to #33 (docs/COLLECTOR-DESIGN.md section 6, step 1). MySQL and MariaDB.
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file. Never runs automatically (B13).

-- Per-provider breaker, throttle and budget state (COLLECTOR-DESIGN section 1 and section 2).
CREATE TABLE `source_state` (
    `source_id` BIGINT NOT NULL,
    `breaker_state` VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `consecutive_failures` INT NOT NULL,
    `breaker_pause_seconds` INT NOT NULL,
    `throttle_seconds` INT NOT NULL,
    `budget_milli` BIGINT NOT NULL,
    `budget_refilled_ms` BIGINT NOT NULL,
    `retry_after_until` BIGINT NULL,
    `budget_halved_until` BIGINT NULL,
    `last_success_at` BIGINT NULL,
    `last_failure_at` BIGINT NULL,
    `legal_hold` TINYINT(1) NOT NULL,
    `updated_at` BIGINT NOT NULL,
    PRIMARY KEY (`source_id`),
    CHECK (`breaker_state` IN ('closed', 'open', 'half_open')),
    CHECK (`legal_hold` IN (0, 1)),
    CONSTRAINT `fk_source_state_source_id` FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-host pacing and robots.txt cache (COLLECTOR-DESIGN section 1, RobotsPolicy and Pacer).
CREATE TABLE `host_state` (
    `host` VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `next_allowed_ms` BIGINT NOT NULL,
    `robots_status` VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `robots_body` MEDIUMTEXT NULL,
    `robots_fetched_at` BIGINT NULL,
    `crawl_delay_ms` INT NULL,
    `updated_at` BIGINT NOT NULL,
    PRIMARY KEY (`host`),
    CHECK (`robots_status` IN ('allow_all', 'parsed', 'disallow_all'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Conditional-request memory per address (COLLECTOR-DESIGN section 1, step 5 and step 8).
CREATE TABLE `http_cache` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `source_id` BIGINT NOT NULL,
    `url_hash` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `request_url` VARCHAR(2000) NOT NULL,
    `etag` VARCHAR(500) NULL,
    `last_modified` VARCHAR(100) NULL,
    `max_age_until` BIGINT NULL,
    `last_snapshot_id` BIGINT NULL,
    `last_sha256` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `last_fetched_at` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_http_cache_source_url` (`source_id`, `url_hash`),
    CONSTRAINT `fk_http_cache_source_id` FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What was last fetched for each channel and day (COLLECTOR-DESIGN section 2, RefreshPlanner).
CREATE TABLE `fetch_state` (
    `id` BIGINT NOT NULL AUTO_INCREMENT,
    `source_id` BIGINT NOT NULL,
    `channel_id` BIGINT NOT NULL,
    `target_day` VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `last_attempt_at` BIGINT NULL,
    `last_success_at` BIGINT NULL,
    `last_outcome` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `last_snapshot_id` BIGINT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_fetch_state_source_channel_day` (`source_id`, `channel_id`, `target_day`),
    CONSTRAINT `fk_fetch_state_source_id` FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_fetch_state_channel_id` FOREIGN KEY (`channel_id`) REFERENCES `channels` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Why a snapshot was taken: kind, channel code, target day and step name, never a secret (COLLECTOR-DESIGN section 3).
-- JSON text, checked by the code with json_validate() before it is written (DATABASE-DESIGN section 2).
ALTER TABLE `snapshots` ADD COLUMN `context_json` MEDIUMTEXT NULL;
