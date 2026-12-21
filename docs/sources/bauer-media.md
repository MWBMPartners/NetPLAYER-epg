# Source: Bauer Media (UK radio)

**Status:** DRAFT. NOT SIGNED OFF. Facts gathered 2026-12-21. Governed by D-002, D-010.

## Tier
Tier 3 (an address with no published API found in the old prototype). No official feed confirmed.

## What the old prototype did
`providers/BauerRadio.py` builds addresses (it imports an HTTP library; the file as read contains no fetch call) on `https://listenapi.planetradio.co.uk/api9.2`: `/initweb/hit`, `/stations/GB`, `/stations_nowplaying/GB` (optionally `StationCode[]=<code>`), `/events/<station>/<date time>/<count>` (recently played), `/shows?BrandCode=<code>`, `/podcastchannelsregion/GB`. It also passes `premium` and `premium_user` flags. This looks like the back end of Bauer's Planet Radio app and website, not a published API.

## Does an official feed exist?
- A search for Bauer or Planet Radio developer API terms found none (2026-12-21). NOT CONFIRMED either way.
- Bauer's UK terms page (https://www.bauermedia.co.uk/terms-and-conditions , read 2026-12-21) says nothing on automated access, scraping or data reuse; it links to advertising and booking terms and a privacy policy, which were not read.
- Bauer's stations are likely covered by Radioplayer/RadioDNS (see `radioplayer-radiodns.md`): NOT CONFIRMED.

## Terms and licence
No terms covering this address found. robots.txt for `listenapi.planetradio.co.uk`: NOT READ. Treat as no permission.

## Data given
Now-playing, recently played tracks, shows, station list, podcasts (from the prototype's address names, not tested). Programme schedules: NOT CONFIRMED.

## Rate limits
Published: none found. Observed: none (nothing fetched). If ever signed off: tier 3 default gap 10 seconds (`docs/FETCH-ETIQUETTE.md`).

## Risk
High. Unpublished app address, no terms found, "premium" flags suggest some data is for paying users, and our use is commercial.

## Switch off
Provider flag `bauer-media` off, or the `config/` disabled-providers file. Default state: off.

## Preferred route
Get Bauer stations through the official Radioplayer feed; ask Bauer whether they offer a data feed.

## Sign-off
NOT SIGNED OFF. Signed by: none. Date: none.
