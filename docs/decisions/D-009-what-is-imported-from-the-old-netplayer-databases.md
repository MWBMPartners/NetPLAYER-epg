# D-009: What is imported from the old NetPLAYER databases?

**Date:** 2026-12-20
**Decided by:** the owner (Lance, MWBM Partners), in answer to a question in the first planning session.
**Status:** In force
**Supersedes:** none

## Question (plain words)
What is imported from the old NetPLAYER databases?

## Answer
Channel and station data (stations, channels, LCNs, graphics, broadcasters, networks) and the old guide history, as a low-priority 'Legacy' source. The old user, licence, store, blog, page and log tables are NOT imported because they hold personal data and are not EPG data. The exports stay in _sql/_legacy/, which is gitignored.

## What this rules out
Importing personal data; importing nothing.

## Where it is implemented
M2 legacy importer (#28). Discussed on issue #28.
