# D-019: What contact details go in the collector's User-Agent (its name tag sent to providers)?

**Date:** 2026-12-21
**Decided by:** the owner (Lance, MWBM Partners), answering a Claude Question in the M1 policy session.
**Status:** In force
**Supersedes:** none

## Question (plain words)
What contact details go in the collector's User-Agent (its name tag sent to providers)?

## Answer
The owner chose: a role mailbox plus a short public web page about the collector, on a domain the owner controls.

Every request carries `NetPLAYER-EPG/<version> (+<web page>; <role mailbox>)`. No individual's name, personal email or phone. Someone reads the mailbox every working day.

## What this rules out
A personal mailbox or name in the User-Agent; pretending to be a browser; a mailbox nobody reads.

## Where it is implemented
Issues #20 (docs/FETCH-ETIQUETTE.md section 2), #30 (HTTP client), #90 (security.txt). The actual mailbox and page address are not yet chosen: they are owner actions, tracked on #20.
