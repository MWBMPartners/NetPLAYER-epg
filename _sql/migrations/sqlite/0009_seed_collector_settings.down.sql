-- Migration 0009 (down): delete exactly the seed rows written by the matching up file.
-- Issue: #30 to #33 (docs/COLLECTOR-DESIGN.md section 6, step 1). SQLite (STRICT tables).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: undoes the matching up file. Never runs automatically (B13).

-- Settings seeded by 0009 (and nothing else): delete only these names.
DELETE FROM `settings` WHERE `name` IN ('collector.run_seconds', 'collector.max_queued_per_source', 'collector.run_now_per_hour', 'collector.share_window_seconds', 'collector.max_removal_percent', 'collector.max_attempts', 'robots.refresh_seconds', 'gaps.min_gap_minutes', 'gaps.max_jobs_per_scan');
