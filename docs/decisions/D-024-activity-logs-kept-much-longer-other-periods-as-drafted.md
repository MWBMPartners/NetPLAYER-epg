# D-024: How long are logs and personal-data records kept?

**Date:** 2026-12-21
**Decided by:** the owner (Lance, MWBM Partners), answering a Claude Question in the M1 policy session.
**Status:** In force
**Supersedes:** none

## Question (plain words)
How long are logs and personal-data records kept?

## Answer
The owner approved the other retention periods in docs/DATA-INVENTORY.md as drafted, but wants activity logs kept significantly longer for debugging, support and enhancement, like their other web apps (WebMS-Intra, iHymns).

Request logs, admin sign-in history and the admin audit log are kept for 365 days by default, as a setting (WebMS-Intra's equivalent default is `audit.retentionDays` = 365). All other periods stand as drafted: snapshots 30 days, backups 30 days, partner contact 12 months after the last key ends, logos while in use plus 90 days.

## What this rules out
A fixed unchangeable period; keeping logs with full IP addresses for ever without a stated period.

## Where it is implemented
Issues #23 (docs/DATA-INVENTORY.md section 1), #92 (retention clean-up job). Applied reading: the figure 365 days is mine, taken from WebMS-Intra; the owner has not named a number and may change it.
