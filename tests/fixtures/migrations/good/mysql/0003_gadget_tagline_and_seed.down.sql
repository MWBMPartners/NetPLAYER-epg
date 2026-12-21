-- Fixture migration 0003: remove the seed row and the tagline column. Made-up test data only.
-- Issue: #25 (migration runner tests).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: undoes the matching up file.

DELETE FROM `gadgets` WHERE `code` = 'demo-one';
ALTER TABLE `gadgets` DROP COLUMN `tagline`;
