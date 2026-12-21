# D-020: Does the hosting account give SSH access?

**Date:** 2026-12-21
**Decided by:** the owner (Lance, MWBM Partners), answering a Claude Question in the M1 policy session.
**Status:** In force
**Supersedes:** none

## Question (plain words)
Does the hosting account give SSH access?

## Answer
The owner answered: no SSH.

Secrets (provider credentials, keys) are set through a write-only admin form: it needs a fresh second-factor sign-in, never shows a stored value, and writes only 'secret X changed by Y' to the audit log. The command-line route stays in the code for a later VPS (D-004).

## What this rules out
Any design that needs a command-line login on the current host; showing a stored secret in the admin site.

## Where it is implemented
Issues #22 (docs/SECRETS.md section 3), #61 (admin sign-in), #89 (audit log).
