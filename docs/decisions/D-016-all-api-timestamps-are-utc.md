# D-016: What time format do API responses and files use?

**Date:** 2026-12-20
**Decided by:** the owner (Lance, MWBM Partners). Their words: API responses, whether our internal JSON, XMLTV or IPTV JSON, "must have timestamps that are UTC based/unix timestamp based consistently to allow for better dynamic time adjusting".
**Status:** In force
**Supersedes:** the single line in D-015 that said times are "ISO 8601 in UTC" (D-015 is never edited; this replaces that detail only)

## Question (plain words)
How should times be written in everything we send out, so that apps can reliably adjust them to the viewer's own time zone?

## Answer
Every timestamp in every output is in UTC (Coordinated Universal Time, the same everywhere with no summer-time shifts), never in local time.
- **Internal JSON:** whole Unix timestamps (seconds since 1 January 1970 UTC) as numbers. They are the canonical form.
- **XMLTV:** its required text form in UTC, with a +0000 offset (for example 20261220130000 +0000).
- **IPTV (iptv-org) JSON:** UTC, in whatever form iptv-org's own files use (to be checked from their source when the converter is written), never local time.
- Each channel also carries its time zone name (for example Europe/London) as a separate field. It is for display only; clients use it to convert the UTC times.

Applied reading (from the owner's principles, not stated by them): Unix timestamps for the internal JSON because the draft's fields are called "Timestamp" and numbers cannot be misread across time zones. Say if you would rather have ISO 8601 text there, or both.

## What this rules out
Local-time or offset-carrying times (such as +01:00) in any output; times without a time zone.

## Where it is implemented
Issues #85 (schema), #55 (XMLTV), #56 (JSON), #57 (spec and validation), #26 (database stores UTC). Tests must cover the UK clock changes (BST and GMT).
