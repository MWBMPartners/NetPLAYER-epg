-- Migration 0009: seed the collector settings (docs/COLLECTOR-DESIGN.md sections 1 to 4, the starting defaults).
-- Issue: #30 to #33 (docs/COLLECTOR-DESIGN.md section 6, step 1). SQLite (STRICT tables). Data only: no structure changes.
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: the matching down file deletes exactly these rows. Never runs automatically (B13).
-- Timestamps: the constant 1797811200 is 2026-12-21 00:00:00 UTC, the date this migration was written.

-- Settings rows: value_json holds JSON text; updated_by 'migration' marks them as seeds.
INSERT INTO `settings` (`name`, `value_json`, `updated_at`, `updated_by`)
VALUES
-- collector: seconds one worker run may work before it stops claiming jobs (code maximum 55, section 2)
('collector.run_seconds', '50', 1797811200, 'migration'),
-- collector: queued jobs allowed per provider before new ones are refused (T6, section 2)
('collector.max_queued_per_source', '5000', 1797811200, 'migration'),
-- collector: "run now" requests allowed per hour (T6, section 2)
('collector.run_now_per_hour', '30', 1797811200, 'migration'),
-- collector: seconds within which the same address is fetched once and shared (section 1, step 5)
('collector.share_window_seconds', '600', 1797811200, 'migration'),
-- collector: largest share of a provider's airings that one import may remove before a person must review it (section 5)
('collector.max_removal_percent', '50', 1797811200, 'migration'),
-- collector: attempts before a failing job is parked as a dead letter (section 2)
('collector.max_attempts', '8', 1797811200, 'migration'),
-- robots: seconds before a host's robots.txt is read again (section 1, RobotsPolicy)
('robots.refresh_seconds', '86400', 1797811200, 'migration'),
-- gaps: shortest uncovered span, in minutes, that the gap finder treats as a gap (section 4)
('gaps.min_gap_minutes', '30', 1797811200, 'migration'),
-- gaps: most fetch jobs one nightly gap scan may queue (section 4)
('gaps.max_jobs_per_scan', '500', 1797811200, 'migration');
