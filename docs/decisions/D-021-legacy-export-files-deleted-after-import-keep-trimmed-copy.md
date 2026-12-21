# D-021: What happens to the full legacy export files after the #28 import?

**Date:** 2026-12-21
**Decided by:** the owner (Lance, MWBM Partners), answering a Claude Question in the M1 policy session.
**Status:** In force
**Supersedes:** none

## Question (plain words)
What happens to the full legacy export files after the #28 import?

## Answer
The owner chose: delete the full export once the import is verified; keep only a trimmed copy.

After #28 is verified, the full exports (which hold old customers' names, emails, licences, orders and viewing logs) are deleted from the developer's machine by the owner. Only a trimmed copy holding the tables D-009 allows is kept. I give the owner the exact list of files before anything is deleted; I never delete them myself.

## What this rules out
Keeping the full exports indefinitely; committing any of them; sending them to any AI tool.

## Where it is implemented
Issues #28 (importer), #23 (docs/DATA-INVENTORY.md section 2). Refines D-009.
