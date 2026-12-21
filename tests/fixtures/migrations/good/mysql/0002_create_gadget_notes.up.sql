-- Fixture migration 0002: create the gadget_notes table. Made-up test data only.
-- Issue: #25 (migration runner tests).
-- Copyright © 2026 MWBM Partners. All rights reserved.
-- Rollback note: see the matching down file.

CREATE TABLE `gadget_notes` (
    `id` BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `gadget_id` BIGINT NOT NULL,
    `note` MEDIUMTEXT NULL,
    KEY `ix_gadget_notes_gadget_id` (`gadget_id`),
    CONSTRAINT `fk_gadget_notes_gadget` FOREIGN KEY (`gadget_id`) REFERENCES `gadgets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
