# D-014: What is the internal JSON format?

**Date:** 2026-12-20
**Decided by:** the owner (Lance, MWBM Partners), in a follow-up message. The owner called it a "possible scheme", so it is a starting basis, not a frozen design.
**Status:** In force (as the starting basis)
**Supersedes:** none

## Question (plain words)
What shape should our own internal JSON file have, the one that NetPLAYER reads and that we convert to XMLTV and IPTV-style JSON?

## Answer
Start from the owner's draft outline in `NetPLAYER-NACS.schema.txt`. The internal JSON must be convertible to XMLTV and to the iptv-org JSON API shapes (https://deepwiki.com/iptv-org/epg/8.2-json-api-examples). The draft is reviewed, corrected and turned into a proper JSON Schema and written spec before use; problems found in it go to the owner as questions.

## What this rules out
Designing the internal format without the draft; an internal format that cannot be converted to XMLTV or iptv-org JSON.

## Where it is implemented
Issue #85 (M7), with the schema issue #57 and exporters #55 and #56.
