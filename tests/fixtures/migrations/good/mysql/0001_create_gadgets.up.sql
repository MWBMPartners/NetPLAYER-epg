-- Fixture migration 0001: create the gadgets table. Made-up test data only.
-- Issue: #25 (migration runner tests).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `gadgets` (
    `id` BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `name` VARCHAR(100) NOT NULL,
    `created_at` BIGINT NOT NULL,
    UNIQUE KEY `uq_gadgets_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
