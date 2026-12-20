# Goals: NetPLAYER EPG

## What it is for
To keep accurate, rich channel and programme-guide information up to date for NetPLAYER (https://github.com/MWBMPartners/NetPLAYERapp), named partner services and IPTV players, with as little manual work as possible.

## What "done" means (for the first release)
- UK radio and UK TV channel details and programme guides are collected automatically from sources that have been signed off, on a schedule and on demand.
- Each channel can have an ordered list of preferred sources; the highest-priority source wins, lower ones fill gaps, manual edits sit on top (D-005).
- Provider fetching survives rate limits and failures, queues incomplete work and fills gaps later.
- NetPLAYER and partners can fetch the data by API (with keys) or as XMLTV / JSON files that pass the published schemas.
- Each channel's guide runs up to 14 days ahead and keeps 7 days back, with deep links to official catch-up services where available (D-015).
- Logos are collected as vectors where possible and delivered by URL, or embedded on request.
- Every PHP-built interface is fully responsive, modern and professional, with valid HTML5 (D-012). All code in every language is commented, linted and to industry standard (D-013).
- Everything is documented, tested, secure (OWASP ASVS Level 3 for the whole app, because it has admin sign-in) and can be continued from any AI tool.

## Later goals
International and streaming channels (M9, M10), enrichment from TMDB / TheTVDB / MeedyaDB (M11), more database engines (M12).

## Not goals
A public open feed (D-001), on-demand streaming catalogues (D-011), importing old user, licence or store data (D-009).
