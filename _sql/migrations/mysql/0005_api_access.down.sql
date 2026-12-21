-- Migration 0005 (down): drop the API access tables, children first.
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 3). MySQL and MariaDB.
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: undoes the matching up file. Never runs automatically (B13).

DROP TABLE `api_key_scopes`;
DROP TABLE `api_keys`;
DROP TABLE `partners`;
