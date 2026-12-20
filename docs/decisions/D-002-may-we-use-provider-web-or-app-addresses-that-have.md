# D-002: May we use provider web or app addresses that have no published API ('scraping')?

**Date:** 2026-12-20
**Decided by:** the owner (Lance, MWBM Partners), in answer to a question in the first planning session.
**Status:** In force
**Supersedes:** none

## Question (plain words)
May we use provider web or app addresses that have no published API ('scraping')?

## Answer
Use a hierarchy: 1) official sources; 2) provider by provider; 3) any URL (URLs already noted in providers/ are candidates). The owner gave this order in their own words.

Applied reading (from the owner's principles, not stated by them): every source in tiers 2 and 3 still gets an entry in docs/sources/ before use, is fetched slowly with an identifiable User-Agent, and has an instant off-switch. Tell me if you want that loosened.

## What this rules out
Using any address freely with no record; official-only (no UK TV at launch).

## Where it is implemented
M1 source register (#19), fetch etiquette (#20). Discussed on issue #19.
