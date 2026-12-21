-- Migration 0004 (down): drop the collector tables, children first.
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 3). MySQL and MariaDB.
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: undoes the matching up file. Never runs automatically (B13).

DROP TABLE `settings`;
DROP TABLE `snapshots`;
DROP TABLE `locks`;
DROP TABLE `dead_letters`;
DROP TABLE `jobs`;
