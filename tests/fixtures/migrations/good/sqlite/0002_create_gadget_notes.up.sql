-- Fixture migration 0002: create the gadget_notes table. Made-up test data only.
-- Issue: #25 (migration runner tests).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `gadget_notes` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `gadget_id` INTEGER NOT NULL REFERENCES `gadgets` (`id`) ON DELETE CASCADE,
    `note` TEXT
) STRICT;
CREATE INDEX `ix_gadget_notes_gadget_id` ON `gadget_notes` (`gadget_id`);
