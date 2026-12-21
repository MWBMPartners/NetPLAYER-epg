-- Fixture migration 0001: create the gadgets table. Made-up test data only.
-- Issue: #25 (migration runner tests).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `gadgets` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `code` TEXT NOT NULL CHECK (length(`code`) <= 40),
    `name` TEXT NOT NULL CHECK (length(`name`) <= 100),
    `created_at` INTEGER NOT NULL,
    UNIQUE (`code`)
) STRICT;
