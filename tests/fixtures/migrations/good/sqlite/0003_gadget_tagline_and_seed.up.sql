-- Fixture migration 0003: add a tagline column and one made-up row (literals on purpose). Made-up test data only.
-- Issue: #25 (migration runner tests).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

ALTER TABLE `gadgets` ADD COLUMN `tagline` TEXT CHECK (length(`tagline`) <= 100);
INSERT INTO `gadgets` (`code`, `name`, `tagline`, `created_at`) VALUES ('demo-one', 'Demo; One', 'Made up', 1700000000);
