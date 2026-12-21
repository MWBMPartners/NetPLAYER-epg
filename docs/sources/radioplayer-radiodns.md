# Source: Radioplayer / RadioDNS (UK radio)

**Status:** DRAFT. NOT SIGNED OFF. Facts gathered 2026-12-21. Issue #43. Governed by D-002, D-008, D-010.

Terms: *RadioDNS* is a set of open standards that let a radio receiver find a station's data from its broadcast identity. *SPI* (Service and Programme Information) is the XML format for station details, logos and schedules. *ClientID* is an identifier Radioplayer issues to approved users; it is sent in an `Authorization` header. *Radioplayer* is the UK non-profit that runs the UK radio player and its metadata services.

## Tier
Tier 1 (official), once a ClientID is held. Without one: NOT CONFIRMED whether any open feed still works.

## Addresses and feeds
- SPI file per station, path shape `radiodns/spi/3.1/SI.xml` on the station's SPI host (found by a RadioDNS lookup). Source: [Radioplayer support article](https://support.radioplayer.co.uk/support/solutions/articles/48001246324-improvements-to-our-radiodns-service), read 2026-12-21. The exact Radioplayer host name: NOT CONFIRMED (the article as read did not give it).
- Radioplayer developer site (Partner API "WRAPI", SDKs): https://developers.radioplayer.org/ (read 2026-12-21). It says schedules are included. Endpoint addresses, quotas and its terms: NOT CONFIRMED.
- Old prototype notes (`providers/RadioPlayer.py`, comments only, no code that fetches): `mapi-prod.radioplayer.co.uk/api/uk/public/service/<id>`, `core-search.radioplayer.cloud/.../schedule` and `/events`, `cm.radioplayer.cloud/.../init`, `mapi.radioplayer.cloud/mappings/console-api-mappings.json`. These look like the addresses Radioplayer's own web player calls. They are NOT the official route and must not be used without owner sign-off as tier 3.

## How to get access
- Since October 2023 Radioplayer requires RadioDNS clients to authenticate with a ClientID. Access is described as for "entities with valid use cases" with a signed agreement with Radioplayer; request via Radioplayer or a helpdesk ticket. The page does not give a form address or a fee (none listed). Source: same support article.
- The developer site offers no self-service sign-up; it says organisations apply for a trial licence through its contact page, then move to a full licence through an account manager. Source: https://developers.radioplayer.org/ , 2026-12-21.
- Free-account terms: NOT CONFIRMED. Nothing read says the account is free or gives its licence text.

## Specifications
- ETSI TS 102 818 (SPI), current version listed by RadioDNS is v3.5.1: https://www.etsi.org/deliver/etsi_ts/102800_102899/102818/03.05.01_60/ts_102818v030501p.pdf . RadioDNS says its standards are free to download and use, with no licence or patent fees. Source: https://radiodns.org/developers/documentation , 2026-12-21.
- Older RadioEPG (REPG01 v1.1.0) is marked as not for new use.

## Terms and licence
- RadioDNS "Radio Metadata Terms of Use" (https://radiodns.org/terms/metadata , read 2026-12-21): they are written for radio manufacturers and their third-party providers. Use is allowed without a separate agreement where a station's `SI.xml` carries the terms attribute and the user follows the technical standards. No changing or adding to the metadata; adapting for display within limits. Whether an EPG aggregator like this system counts as a "third-party provider working for a manufacturer": NOT CONFIRMED. Ask Radioplayer.
- Radioplayer's own agreement for ClientID holders: NOT CONFIRMED (not public in what was read).
- Whether we may pass this data on to partners (D-001): NOT CONFIRMED.

## Data given
Station names, logos, streams, schedules and now-playing for UK stations (per the Radioplayer pages above). Exact fields per feed: NOT CONFIRMED until a ClientID is held.

## Rate limits
Published: none found. Our default for tier 1 is the API's published limit but never faster than 1 request per second (`docs/FETCH-ETIQUETTE.md` section 3). Observed: none, nothing fetched yet.

## Risk
Medium until the agreement is read. Official route, but access is by agreement and passing data to partners is unconfirmed.

## Switch off
Provider flag `radioplayer-radiodns` off on the health dashboard, or list it in the disabled-providers file in `config/` (`docs/FETCH-ETIQUETTE.md` section 7). Remove the ClientID from the secrets store.

## Owner actions
Apply for a Radioplayer developer account and ClientID (issue #43); ask in the application whether our use (private collection, supplied to named partners) is allowed and what the agreement says about passing data on.

## Sign-off
NOT SIGNED OFF. Signed by: none. Date: none.
