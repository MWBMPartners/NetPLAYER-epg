-- Migration 0002 (down): drop the guide tables, children first. Destroys kept guide history (D-023).
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 3). MySQL and MariaDB.
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: undoes the matching up file. Never runs automatically; live data needs a tested backup and owner approval (B13).

DROP TABLE `resolved_airings`;
DROP TABLE `airing_values`;
DROP TABLE `airing_sources`;
DROP TABLE `airings`;
