# Source: BBC Developer Portal / BBC programmes services

**Status:** DRAFT. NOT SIGNED OFF. Facts gathered 2026-12-21. Issue #44. Governed by D-002, D-008, D-010.

Terms: *Nitro* is the BBC's programme-data service (schedules, programmes, broadcasts). A *key* is a code the BBC issues so it can identify and limit each user. *Syndication agreement* is a business contract for commercial reuse.

## Tier
Tier 1 (official), if a key is granted. Otherwise nothing from the BBC is used.

## Addresses and feeds
- Developer Portal: https://developer.bbc.com/ and https://developer.bbc.co.uk/ . Both refused our automated fetch (2026-12-21), so portal contents, API list and terms were NOT read. Every statement about the portal below is therefore NOT CONFIRMED unless it names another source.
- Exact Nitro or schedule endpoint addresses: NOT CONFIRMED.
- Related BBC channel/radio guide data may also be reachable via RadioDNS/Radioplayer (see `radioplayer-radiodns.md`): NOT CONFIRMED for BBC services.

## What is officially offered (secondhand only)
- A 2015 BBC blog post (found through search, read only as a search summary, not opened) said Nitro access was limited to BBC teams, with a plan to open it to non-commercial and hobbyist users, and that commercial use goes through a syndication agreement. Whether the public opening happened: NOT CONFIRMED.
- A third-party catalogue (Jentic, not the BBC) says keys come from the BBC developer programme and quotas are per account. NOT CONFIRMED by the BBC.
- A 2014 mailing-list thread reports developer keys being revoked and little documentation. Anecdote only, old.

## Terms and licence
- BBC general terms: https://www.bbc.co.uk/usingthebbc/terms/ . Our fetch was refused, so NOT read.
- API-specific licence (non-commercial limits, caching, redistribution to partners): NOT CONFIRMED. The portal is reported to need a login.
- Commercial reuse is likely to need a syndication agreement (secondhand). Our use (supplying a guide to named commercial partners, D-001) is therefore probably commercial. NOT CONFIRMED.

## Data given
Not confirmed. Expected: UK BBC TV and radio schedules and programme details (from the secondhand sources).

## Rate limits
Published: NOT CONFIRMED (said to be per-account quotas on the dashboard). Observed: none.

## Risk
High until the licence is read, because the likely terms are non-commercial or agreement-only and our use is commercial. Does not apply if the BBC grants a commercial licence.

## Switch off
Provider flag `bbc` off on the dashboard, or the `config/` disabled-providers file. Remove the key from the secrets store.

## Owner actions
Open an account on the BBC Developer Portal in a browser (issue #44), read the API licence there, and ask the BBC whether commercial supply to partners needs a syndication agreement. Paste the licence URL and the date read into this file.

## Sign-off
NOT SIGNED OFF. Signed by: none. Date: none.
