# Source: Global (Global Player, UK radio)

**Status:** DRAFT. NOT SIGNED OFF. Facts gathered 2026-12-21. Governed by D-002, D-010.

## Tier
Tier 3 (address from the old prototype, no published API found).

## What the old prototype did
`providers/UK_GlobalRadio.py` holds one comment line and no code: a Global Player website data address of the form `https://www.globalplayer.com/_next/data/<build id>/live/heart/uk.json`. The `<build id>` changes whenever the site is rebuilt, so this address is a website internal and breaks without notice. Nothing was fetched.

## Does an official feed exist?
None found (search 2026-12-21). NOT CONFIRMED either way. Global's stations are likely covered by Radioplayer/RadioDNS (see `radioplayer-radiodns.md`): NOT CONFIRMED.

## Terms and licence
- https://www.globalplayer.com/terms/ returned 404 (2026-12-21).
- https://www.global.com/terms-and-conditions/ (read 2026-12-21, page dated 2021-05-07) only covers cookies and links to a privacy statement; nothing on automated access.
- Real Global Player terms and robots.txt: NOT READ. Treat as no permission.

## Data given
Not tested. Expected: live station and show information.

## Rate limits
None found, nothing fetched.

## Risk
High. Website internal address that changes, no terms read, commercial use.

## Switch off
Provider flag `global-radio` off, or the `config/` disabled-providers file. Default state: off.

## Preferred route
Official Radioplayer feed; ask Global whether a data feed is offered.

## Sign-off
NOT SIGNED OFF. Signed by: none. Date: none.
