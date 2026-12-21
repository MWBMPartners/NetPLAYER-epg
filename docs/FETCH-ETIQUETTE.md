# Fetch etiquette: how the collector behaves towards providers

**Issue:** #20 (M1). **Governed by:** D-002 (source order and its applied reading: signed-off entry, slow fetching, identifiable User-Agent, instant off switch), D-001 (outputs are private), D-004 (shared hosting, short cron runs).
**Built in:** #30 (HTTP client), #31 (worker), #32 (snapshots), #33 (gap finder), #34 (provider interface, dead-letter list), #29 (seeded settings), #62 (health dashboard), #64 (run now).
**Status:** draft for owner review. Every number below is a starting setting. A provider's file in `docs/sources/` can set its own, and the code reads them as settings, never as fixed constants.

Terms: a *provider* is a company whose guide data we fetch. A *request* is one call to one web address. The *User-Agent* is the name tag a program sends with every request. *robots.txt* is a file a website publishes to say which addresses automated programs may fetch. A *dead-letter list* is where failed jobs wait for a person.

## 1. Before the first request
- No request goes to a provider unless its file exists in `docs/sources/` and the owner has signed it off (D-002, #19). The code enforces this: a provider with no sign-off date cannot be switched on.
- The source file records the tier, exact hosts and addresses, terms (link, date read, summary), rate limits, risk and how to switch it off (`docs/sources/README.md`).
- Terms are re-read every 6 months and whenever the provider announces a change. If a change may forbid our use, that provider is paused until the owner signs it off again.

## 2. Who we say we are (User-Agent)
Every request carries the same User-Agent:
`NetPLAYER-EPG/<version> (+<contact web page>; <contact mailbox>)`
Shape only, with placeholders until the owner answers open question 1: `NetPLAYER-EPG/1.2.0 (+https://example.org/epg-bot; epg-bot@example.org)`.
- `<version>` is the released app version (B12).
- No personal details: no person's name, personal email or phone number (#20).
- We never pretend to be a web browser or a provider's own app, and never rotate or randomise the User-Agent. If an official API needs its own header (such as a ClientID), we send it alongside the User-Agent, not instead of it.
- A provider that refuses our User-Agent has blocked us (section 7). We do not work around it.

## 3. Pacing (how fast we ask)
- One request at a time per provider host. Never in parallel.
- Minimum gap between requests to the same host. A random 0 to 20% is added so requests do not fall into a fixed rhythm:

| Tier (D-002) | Default gap |
|---|---|
| 1 official | The API's published limit, but never faster than 1 per second |
| 2 provider by provider | 5 seconds |
| 3 any URL | 10 seconds |

- If robots.txt sets a `Crawl-delay`, we use whichever is longer: that or our gap.
- Each provider has a daily request budget in its source file. The client (#30) counts it with a *token bucket* (a counter that refills at a steady rate). When the budget runs out, jobs wait for it to refill. Waiting is not a failure.
- The cron worker (about 50 seconds per run, #31) starts after a random 0 to 10 second delay, so we never hit providers exactly on the minute.
- First-time back-fills (14 days ahead for many channels) are spread over several hours. Where possible they run between 01:00 and 06:00 in the provider's own time zone.
- Default refresh rhythm:
  - today and tomorrow: every 6 hours
  - days 2 to 7: once a day
  - days 8 to 14: every second day
  - past days: only when the nightly gap finder (#33) finds missing hours, plus one correction fetch of yesterday
- "Run now" (#64) only adds jobs to the queue and obeys the same pacing.
- Timeouts: 10 seconds to connect, 30 seconds per request. A reply bigger than that provider's size cap is cut off and logged.

## 4. robots.txt and terms (D-002)
- For tier 2 and 3 addresses on a website, the client reads that host's `/robots.txt` at most once a day. It keeps a copy and obeys the rules for `NetPLAYER-EPG` and `*` (the robots.txt standard, RFC 9309).
- If robots.txt is missing (any 4xx reply), fetching is allowed. If it cannot be reached (5xx or no answer), that host counts as "disallow everything" until it can be read.
- A disallowed address is never fetched. The job goes to the dead-letter list (#34) with the reason, and the source file is updated. Whether the owner may ever override a disallow is open question 2.
- Tier 1 official APIs follow their published terms and documentation. robots.txt is still read, and any disallow is reported to the owner.
- The owner applies the terms when signing off a source. The code's job is to stop whenever a provider is not signed off or is switched off.

## 5. Replies, rate limits and Retry-After
| Reply | What the collector does |
|---|---|
| 200 OK | Store the snapshot (#32), parse it, count it against the budget. |
| 304 Not Modified | Nothing changed: reuse the last snapshot. |
| 301 / 308 moved permanently | Follow it only if the new host is listed in the source file and passes the address checks in `docs/THREAT-MODEL.md` (T3). Flag it on the dashboard so the source file gets updated. |
| 404 for a future date | Normal "not published yet". Try again at the next scheduled refresh; not a failure. |
| 429 Too Many Requests, 503 Unavailable | Wait exactly as long as `Retry-After` says (a number of seconds or a date). With no `Retry-After`, wait 15 minutes, doubling each time. Halve that provider's budget for 24 hours. |
| Other 5xx, timeouts, connection errors | Retry with back-off (below). |
| 401 / 403, or a challenge page (CAPTCHA, "are you a robot") | Possible block: stop that provider at once (section 7). |
| 451 Unavailable For Legal Reasons | Treat it as a legal notice: switch the provider off and tell the owner (section 8). |

- Never retry sooner than `Retry-After` allows. If it asks for more than 24 hours, pause the provider and tell a person.
- Back-off: wait a random time between half and all of `min(6 hours, 1 minute x 2^attempt)`. This is "jitter": it spreads retries out. After 8 failed attempts, the job goes to the dead-letter list (#34).
- Circuit breaker (an automatic pause after repeated failures): 5 failures in a row pause the provider for 30 minutes, then one trial request is sent. If it works, normal fetching resumes. If it fails, the pause doubles, up to 24 hours.
- The tests for #30 simulate every reply in the table.

## 6. Caching and conditional requests (asking only for what changed)
- Store each address's `ETag` and `Last-Modified` values and send them back as `If-None-Match` / `If-Modified-Since`.
- Send `Accept-Encoding: gzip`. Obey the provider's `Cache-Control: max-age`: do not ask again before it expires.
- If a reply's hash matches the last snapshot, skip parsing.
- Parser fixes are tested by replaying stored snapshots (#32, kept 30 days by default), never by fetching again.
- If one address returns many channels or days, fetch it once and share the result across jobs.
- Logos are fetched once, then re-checked at most weekly with a conditional request (#51).

## 7. The per-provider off switch, and what to do on a block
There are two independent switches. Either one stops a provider:
1. **Admin switch:** the provider's on/off flag in the database, shown on the health dashboard (#62). Each change is written to the admin audit log with who, when and why.
2. **File switch:** a file in `config/` listing disabled providers, with a "disable all" entry. It works even when the database or admin site is down.
- Both are checked before every request, so a switch works within seconds, even mid-run.
- Switching a provider off holds its queued jobs (status "paused"). It does not delete them or count them as failures. Data already collected is still served unless the owner decides otherwise (open question 3).
- Switching back on needs an admin and a written reason. After a block or a legal complaint, it also needs the owner's sign-off.
- An automated test proves each switch stops requests.

**On a block** (lasting 401/403 replies, challenge pages, a flood of 429s, or replies that suddenly turn empty or garbled):
1. The client pauses the provider automatically, the dashboard shows it in red, and a person is told (open question 4).
2. Within one working day, a person checks whether the cause is ours (credentials, a bug, going too fast) or a deliberate block.
3. They record what happened in the provider's source file.
4. Never evade a block: no new IP address, no proxies, no new or browser-like User-Agent, no CAPTCHA solving, no headless browsers, no reusing browser cookies.
5. Fetching resumes only with the owner's sign-off, at a slower pace or through the provider's official route.

## 8. On a legal complaint (cease-and-desist letter, takedown request, licence complaint)
1. Whoever receives it forwards it to the owner the same day. AI tools never reply to it.
2. Switch that provider off the same day, with both switches if possible.
3. Record the date in the provider's source file. The letter itself stays in the owner's private records, never in git, because it may name people.
4. Do not delete that provider's snapshots or data until the owner decides. The 30-day snapshot clean-up is paused for that provider.
5. The owner decides what happens next. That decision becomes a new D-number record.

## Open questions for the owner
1. **What contact details go in the User-Agent?** Providers use it to reach us instead of blocking us.
   - (a) A role mailbox plus a short public web page about the collector, on a domain you own. **Recommended.**
   - (b) A mailbox only.
   - (c) A web page only.
   With (a), a provider's engineer can see who we are and email someone who will answer, and no individual's name is published. Someone must read that mailbox every working day.
2. **If a site's robots.txt forbids an address, may it ever be overridden?**
   - (a) Never. **Recommended.**
   - (b) The owner may override it for one provider at sign-off, recorded in its source file.
   With (a), some channels may have gaps, so NetPLAYER viewers and partners' users see "no information" for them. With (b), more channels are filled, but MWBM is more likely to be blocked or get a legal complaint, which could later remove those channels completely.
3. **After a legal complaint, do we stop serving that provider's data as well as collecting it?**
   - (a) Stop collecting only. Data already collected ages out within 14 days.
   - (b) Stop both at once. The merge engine (D-005) falls back to the next source. **Recommended.**
   With (b), partners' guides may lose detail (descriptions, images) for those channels that same day. With (a), the complaining provider sees its data still in use, which can make the dispute worse.
4. **How is a person told about a block or pause?**
   - (a) Admin dashboard only (#62).
   - (b) Dashboard plus email to a role mailbox. **Recommended.**
   With (a), a block can go unnoticed for days while viewers see out-of-date guides. (b) needs an outgoing email service, which adds one outside service to `docs/DATA-INVENTORY.md` and one login to `docs/SECRETS.md`.

## Answers (2026-12-21)
The questions above were answered by the owner or settled from their principles. Records: docs/decisions/D-018 to D-026.
1. User-Agent contact: role mailbox plus web page (D-019). The mailbox and page address are still to be chosen by the owner.
2. robots.txt disallow is never overridden (D-026, applied reading).
3. After a legal complaint we stop serving as well as collecting (D-026, applied reading).
4. Blocks are reported on the dashboard and by email to the role mailbox (D-026, applied reading).
