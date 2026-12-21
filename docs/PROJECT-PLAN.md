# Project Plan: NetPLAYER EPG

**Written:** 2026-12-20. **Status:** approved starting plan. Decisions D-001 to D-026 in `docs/decisions/` shape it.
**Tracker (the source of truth for what is and is not done):** GitHub issues, milestones M0 to M12, and Project board https://github.com/orgs/MWBMPartners/projects/17. This file says the order and the thinking; it does not say what is done.

## What we are building (plain English)
A system that collects TV and radio channel details and programme guides (the "EPG", what is on and when) from official sources, stores them in a database, and serves them to NetPLAYER, named partners and IPTV players as an API and as XMLTV or JSON files. It runs by itself on a schedule (cron) or on demand from a button in an admin website. Every stored value remembers which source it came from, so a priority order per channel decides which source wins.

## Architecture (decided: D-003, D-004, D-005, D-006, D-007)
- **PHP everywhere**, designed for shared hosting with cron, ready for a VPS. iptv-org's logic and data files are reused by porting to PHP, never by requiring Node on the host.
- **Collector:** cron starts a short worker (about 50 seconds, one at a time). Jobs live in a database table: provider, channel, date, status, attempts, next try, lock, last error. Each provider has a request budget; HTTP 429 and `Retry-After` are honoured; retries back off with jitter; a circuit breaker pauses a failing provider; failed jobs go to a dead-letter list for a person to see. A nightly gap finder re-queues missing hours. "Run now" only queues jobs.
- **Snapshots:** every provider reply is stored gzipped outside `public_html/` (30 days by default, a setting) so parser fixes can be replayed without fetching again.
- **Database gateway:** one interface, one driver per engine, each using the engine's own PHP extension and prepared statements (MySQLi for MySQL/MariaDB, never PDO). Launch engines: MySQL/MariaDB and SQLite. PostgreSQL and SQL Server in M12. Numbered migrations per engine (B13). Identifiers backticked in MySQL.
- **Data model:** `sources`, `channels`, `channel_source_map`, per-channel priorities (per field group), `airings`, `airing_values` (one row per field per source), `resolved` (what the API reads), plus `jobs`, `snapshots`, `logos`. Times stored in UTC. Manual edits are a top-priority source; legacy imports are the lowest. The legacy `netplayer_epg` design (series, season, episode, schedule) is a reference.
- **Logos:** fetch every variant, prefer SVG, sanitise SVG with an allowlist, store by hash. URLs in normal files; base64 in "with-logos" files and `?embed=logos`.
- **Internal format (D-014):** the owner's draft `NetPLAYER-NACS.schema.txt` is the starting basis for our internal JSON, which must convert to XMLTV and to iptv-org's JSON shapes. It is reviewed and turned into a JSON Schema and spec first (issue #85).
- **Layout of the internal JSON (D-015):** a list of channels, each holding its airings for up to 14 days ahead and 7 days back (past airings carry deep links to official on-demand/catch-up services, issue #86). Sources shown only on request for admin keys. Extra `available` flags (also-on-elsewhere and channel capability) are dropped on export.
- **Timestamps (D-016):** every timestamp in every output is UTC: Unix seconds plus ISO 8601 text, both, in the internal JSON (D-017), XMLTV's UTC form (+0000), UTC in iptv-org JSON. Channels also carry their time zone name for display only. Never local time.
- **Outputs:** pre-built gzipped XMLTV and JSON (full, per country, per lineup) kept in `storage/` OUTSIDE `public_html/` and streamed only by the API front controller after the API key and its scopes are checked, with ETag/Last-Modified. They are never public static files, because that would defeat D-001. XSD, JSON Schema (2020-12) and a written spec in `docs/spec/`, validated in CI. JSON shapes follow iptv-org's API where sensible.
- **Interface quality (D-012):** every PHP-built screen is fully responsive, modern and professional, valid HTML5, accessible, and passes the C6 polish check.
- **Code quality (D-013):** all code in every language (HTML, PHP, JavaScript, SQL, CSS, XML and more) is fully commented (B1), validated and linted automatically in CI (HTML validator, CSS/JS linters, `php -l`, PHPStan, SQL checks, XML against schemas), and modern and to industry standard.
- **Security:** API keys stored hashed and shown once, scopes, per-key rate limits, CORS allowlist, HTTPS only. The app has admin sign-in, so the WHOLE app is built to OWASP ASVS Level 3 (B4), not just the sign-in page: passkeys or TOTP, Argon2id, CSRF, strict CSP. Provider credentials encrypted with libsodium in `config/`.
- **Folder layout (rule A20):** only `public_html/` is public (`index.php`, `api/index.php`, assets). Beside it: `src/`, `bin/`, `config/`, `_sql/`, `storage/`, `schemas/`, `docs/`, `tests/`, `vendor/`.

## Source order (decided: D-002, D-010)
1) Official sources, 2) provider by provider (each with a `docs/sources/` entry and owner sign-off), 3) any URL (URLs in `providers/` are candidates). UK radio first, then UK TV, then international/FAST, then US and streaming linear channels.

## Milestones
| # | Milestone | Goal | Gate |
|---|---|---|---|
| M0 | Governance & foundations | Any AI tool starts cold from the files; CI skeleton green (lints every language, D-013) | none |
| M1 | Security, privacy & sourcing policy | Source register for all 18 providers; threat model; secrets; data inventory | Owner signs off sourcing policy |
| M2 | Data model & database layer | Gateway, migrations, schema, merge engine, legacy import | none |
| M3 | Collector engine | Queue, rate limits, snapshots, gap finder, RadioDNS reference provider, iptv-org port | none |
| M4 | UK radio | BBC radio, Global, Bauer/Rayo, Radioplayer | Radioplayer ClientID (#43) |
| M5 | UK TV | Freely, Sky, BBC TV, ITV, Channel 5 | Source register sign-off; #50 |
| M6 | Logo pipeline | Vector-first, safe SVG, review screen | none |
| M7 | Outputs & API | XMLTV/JSON, schemas, API keys, OpenAPI | none |
| M8 | Admin web UI | Responsive, modern, accessible UI (D-012): sign-in, dashboards, editors, run-now | none |
| M9 | International & FAST | DStv, SABC, Pluto, Xumo, Tubi | Source register sign-off |
| M10 | US & streaming linear | Disney/Hulu/ESPN, NBC, CBS, HBO Max, Discovery+, TNT | Licences/budget (#77) |
| M11 | Enrichment | TMDB, TheTVDB, MeedyaDB | Terms checked |
| M12 | More database engines | PostgreSQL, SQL Server, CI matrix | none |

Order of work: M0, M1 first (nothing collects until the sourcing policy is signed off), then M2 and M3, then M4 with M6/M7 alongside, then M5, M8, M9 onwards. One provider is finished before the next starts.

## Who builds what (rule A5)
Opus plans, analyses and reviews (High effort, one agent at a time). Sonnet or Haiku builds at Medium effort; each issue names its tier. Reviews are done by a different AI tool from the one that built (Claude builds, Codex reviews, and the reverse); at most 3 review rounds.

## Top risks and what we do
1. **Terms-of-use and database-right exposure.** Decisions D-001/D-002, source register, private outputs, licensed routes where possible.
2. **Providers change addresses silently.** Snapshots, offline fixtures, health dashboard, circuit breaker.
3. **Shared hosting limits.** Short runs, extension check at install, VPS path kept open.
4. **Wrong matching across sources; clock changes (BST/GMT).** UTC storage, tolerance plus title similarity with confidence score, manual override, tests.
5. **Huge files.** Pre-built gzipped per-lineup files; embedding only on request.
6. **Malicious SVG.** Allowlist sanitiser, nosniff, CSP, never inline in admin pages.
7. **Several database engines.** Gateway, staged rollout, CI matrix.
8. **Scope creep (18 providers).** Gated milestones, one provider at a time, decision register.

## Plan closing line
_Open: M0 to M3 are built (M2 steps 1 to 11, M3 steps 1 to 13; see `docs/HANDOFF.md` and the issue tracker for what remains). M4 onwards not started._
