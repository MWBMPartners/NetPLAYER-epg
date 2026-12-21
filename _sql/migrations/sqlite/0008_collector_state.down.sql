-- Migration 0008 (down): remove snapshots.context_json and drop the collector state tables, children first.
-- Issue: #30 to #33 (docs/COLLECTOR-DESIGN.md section 6, step 1). SQLite (STRICT tables; DROP COLUMN needs SQLite 3.35+).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: undoes the matching up file. Never runs automatically (B13).

ALTER TABLE `snapshots` DROP COLUMN `context_json`;

DROP TABLE `fetch_state`;
DROP TABLE `http_cache`;
DROP TABLE `source_state`;
DROP TABLE `host_state`;
