-- Migration 0003 (down): drop the logo tables, children first.
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 3). MySQL and MariaDB.
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: undoes the matching up file. Never runs automatically (B13).

DROP TABLE `channel_logos`;
DROP TABLE `logos`;
