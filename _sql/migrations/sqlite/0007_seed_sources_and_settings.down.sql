-- Migration 0007 (down): delete exactly the seed rows written by the matching up file.
-- Issue: #29 (docs/DATABASE-DESIGN.md section 3). SQLite (STRICT tables).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: undoes the matching up file. Never runs automatically (B13).

-- Settings seeded by 0007 (and nothing else): delete only these names.
DELETE FROM `settings` WHERE `name` IN ('retention.request_log_days', 'retention.audit_days', 'retention.snapshot_days', 'retention.finished_job_days', 'retention.unused_logo_days', 'retention.partner_after_last_key_days', 'served.ahead_days', 'served.lookback_default_days', 'merge.time_tolerance_seconds', 'merge.min_title_similarity', 'merge.auto_match_confidence');

-- Sources seeded by 0007: manual and legacy.
DELETE FROM `sources` WHERE `code` IN ('manual', 'legacy');
