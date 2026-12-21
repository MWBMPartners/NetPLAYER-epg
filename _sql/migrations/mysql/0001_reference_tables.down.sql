-- Migration 0001 (down): drop the reference tables, children first.
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 3). MySQL and MariaDB.
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: undoes the matching up file. Never runs automatically (B13).

DROP TABLE `channel_priorities`;
DROP TABLE `channel_source_map`;
DROP TABLE `channel_numbers`;
DROP TABLE `channels`;
DROP TABLE `organisations`;
DROP TABLE `sources`;
