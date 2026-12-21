-- Fixture migration 0002: drop the gadget_notes table. Made-up test data only.
-- Issue: #25 (migration runner tests).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: undoes the matching up file.

DROP TABLE `gadget_notes`;
