# D-027: How are the collector's alert emails sent?

**Date:** 2026-12-21
**Decided by:** the owner (Lance, MWBM Partners), answering a Claude Question in the M3 design session.
**Status:** In force
**Supersedes:** none (completes D-026, item 3, which said blocks are reported by email but not by what route)

## Question (plain words)
When a provider blocks the collector or it pauses itself, an email goes to the role mailbox (D-026). Is that email sent through the hosting account's own mail, or through an email-sending service (a company that sends email for apps)?

## Answer
Through an email-sending service. The recommended alternative (the host's own mail) was not chosen.

The service is not yet named. Choosing it, and the account, is an owner action. Until it is set up, every block and pause is still written to the audit log and shown on the admin dashboard, and no email is sent.

## What this rules out
Sending alert emails with PHP's built-in `mail()` through the host; putting the email service's login anywhere except the encrypted secrets store (`docs/SECRETS.md`).

## Where it is implemented
Issues #22 (the email service login is a new secret in `docs/SECRETS.md` section 1), #23 (the service becomes a processor of personal data, the role mailbox address and alert text, to list in `docs/DATA-INVENTORY.md` section 4 and in the privacy notice), #62 (admin health dashboard), and a new issue for the alert sender.
