-- Migration 0007: seed data. Reference sources manual (rank 0) and legacy (rank 1000000), and the first settings rows.
-- Issue: #29 (docs/DATABASE-DESIGN.md sections 2 and 3). SQLite (STRICT tables). Data only: no structure changes.
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: the matching down file deletes exactly these rows. Never runs automatically (B13).
-- Timestamps: the constant 1797811200 is 2026-12-21 00:00:00 UTC, the date this migration was written.
-- (The value 1766275200 is 2025-12-21 00:00:00 UTC and is not used.)

-- Reference sources: manual entry is always first, legacy import is always last (D-005, D-009).
INSERT INTO `sources` (`code`, `name`, `kind`, `default_rank`, `is_enabled`, `paused_until`, `credit_text`, `register_path`, `created_at`, `updated_at`)
VALUES
-- manual entry: kind manual, rank 0, enabled
('manual', 'Manual entry', 'manual', 0, 1, NULL, NULL, NULL, 1797811200, 1797811200),
-- legacy import: kind legacy, rank 1000000 (last), enabled
('legacy', 'Legacy NetPLAYER data', 'legacy', 1000000, 1, NULL, NULL, NULL, 1797811200, 1797811200);

-- Settings rows: value_json holds JSON text; updated_by 'migration' marks them as seeds.
INSERT INTO `settings` (`name`, `value_json`, `updated_at`, `updated_by`)
VALUES
-- retention: API request log rows (with IP addresses) kept 365 days (D-024)
('retention.request_log_days', '365', 1797811200, 'migration'),
-- retention: audit log rows kept 365 days (D-024)
('retention.audit_days', '365', 1797811200, 'migration'),
-- retention: provider reply snapshots kept 30 days (D-024)
('retention.snapshot_days', '30', 1797811200, 'migration'),
-- retention: finished collector jobs kept 30 days (D-024)
('retention.finished_job_days', '30', 1797811200, 'migration'),
-- retention: logo files no channel uses kept 90 days (D-024)
('retention.unused_logo_days', '90', 1797811200, 'migration'),
-- retention: partner contact details kept 365 days after their last key ends (D-024)
('retention.partner_after_last_key_days', '365', 1797811200, 'migration'),
-- served window: days of guide served ahead (code maximum 14, D-015)
('served.ahead_days', '14', 1797811200, 'migration'),
-- served window: default days of look-back (code maximum 7, D-015)
('served.lookback_default_days', '1', 1797811200, 'migration'),
-- merge: allowed start-time difference in seconds when matching airings (docs/DATABASE-DESIGN.md section 3)
('merge.time_tolerance_seconds', '300', 1797811200, 'migration'),
-- merge: minimum title similarity (0 to 100) when matching airings (docs/DATABASE-DESIGN.md section 3)
('merge.min_title_similarity', '60', 1797811200, 'migration'),
-- merge: confidence (0 to 100) at which a match is made automatically (docs/DATABASE-DESIGN.md section 3)
('merge.auto_match_confidence', '80', 1797811200, 'migration');
