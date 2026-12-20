# D-004: Where will it run?

**Date:** 2026-12-20
**Decided by:** the owner (Lance, MWBM Partners), in answer to a question in the first planning session.
**Status:** In force
**Supersedes:** none

## Question (plain words)
Where will it run?

## Answer
Designed for shared hosting (short time-boxed cron runs, no always-on programs) and kept ready to move to a VPS.

## What this rules out
VPS-only designs; features that need an always-running process.

## Where it is implemented
M3 worker (#31). Discussed on issue #31.
