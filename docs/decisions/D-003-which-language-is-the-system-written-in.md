# D-003: Which language is the system written in?

**Date:** 2026-12-20
**Decided by:** the owner (Lance, MWBM Partners), in answer to a question in the first planning session.
**Status:** In force
**Supersedes:** none

## Question (plain words)
Which language is the system written in?

## Answer
Primarily PHP everywhere. Reuse iptv-org's work wherever it can be done without needing a host that runs Node: port logic to PHP, and use their data files (channel mappings, API JSON shapes). Their licences are Unlicense.

## What this rules out
Requiring Node or Go on the host; running iptv-org's TypeScript grabbers directly.

## Where it is implemented
M3 iptv-org port (#37). Discussed on issue #37.
