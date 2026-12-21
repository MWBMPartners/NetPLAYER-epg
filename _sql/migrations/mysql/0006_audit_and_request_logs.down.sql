-- Migration 0006 (down): drop the audit log and API request log.
-- Issue: #26 (canonical schema, docs/DATABASE-DESIGN.md section 3). MySQL and MariaDB.
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: undoes the matching up file. Never runs automatically (B13).

DROP TABLE `request_logs`;
DROP TABLE `audit_log`;
