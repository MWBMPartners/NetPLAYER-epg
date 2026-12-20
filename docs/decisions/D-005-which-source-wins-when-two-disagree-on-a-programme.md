# D-005: Which source wins when two disagree on a programme field?

**Date:** 2026-12-20
**Decided by:** the owner (Lance, MWBM Partners), in answer to a question in the first planning session.
**Status:** In force
**Supersedes:** none

## Question (plain words)
Which source wins when two disagree on a programme field?

## Answer
Per-field-group priority: the highest-priority source wins each field it supplies, lower sources only fill gaps, newest wins within the same source. A separate order can be set per field group (for example BBC for times, Radio Times for descriptions). Manual edits always sit on top.

## What this rules out
'Newest value wins regardless of source'; one single order per channel.

## Where it is implemented
M2 merge engine (#27). Discussed on issue #27.
