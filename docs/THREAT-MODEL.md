# Threat model: NetPLAYER EPG

**Issue:** #21 (M1). **Standard:** B4. The app has an admin sign-in, so the whole app meets OWASP ASVS 5.0 Level 3, not only the sign-in page (correction recorded on #21). It must also be free of the OWASP Top 10:2025 risks.
**Related:** `docs/FETCH-ETIQUETTE.md` (#20), `docs/SECRETS.md` (#22), `docs/DATA-INVENTORY.md` (#23); D-001, D-002, D-004, D-006, D-009, D-015.
**How to read it:** each threat says what could go wrong, what stops it, which ASVS 5.0 chapter holds the detailed checks, and which issue builds the fix. Chapter names are from ASVS 5.0.0. Whoever builds a fix checks the exact requirement numbers in the published text at the time (A1.4). Re-read this file whenever a provider, endpoint or upload is added.

## What we protect (assets)
| Asset | Why it matters |
|---|---|
| Guide database (channels, airings, values from each source, priorities) | It is the product. Corrupting it misleads every partner. |
| Private exports (pre-built XMLTV/JSON in `storage/`) | Only named partners may get them (D-001). A public copy could break provider terms. |
| Partner API keys | Each one unlocks the exports. |
| Admin accounts and sessions | Full control of data, sources and keys. |
| Provider credentials (#43, #44; later #77, #79, #80) | Misuse could lose us the account or a licence. |
| Master encryption key and database password in `config/` | They unlock everything above. |
| Raw snapshots and logos | They can carry hostile content from outside. |
| Our standing with providers | A block or complaint removes channels from the guide. |
| Legacy exports in `_sql/_legacy/` (D-009) | They hold old customers' personal data, on the developer's machine. |

## Who might cause harm (actors)
- Anyone on the internet without a key.
- A partner with a valid key who goes beyond its scopes or re-publishes the feed (breaking D-001), or a former partner whose key was revoked.
- A provider whose replies are hostile or broken: bad data, hostile SVG, huge or endless replies, links to internal addresses.
- An admin who makes a mistake, or whose account is phished.
- Other customers on the same shared server (D-004), and the hosting company's staff.
- The supply chain: Composer packages, iptv-org data files (#37), GitHub Actions.
- AI coding tools that might read or paste secrets or personal data.

## Trust boundaries (where checks must happen)
1. Internet to the `public_html/` front controllers (`api/index.php`, admin `index.php`). Everything else sits outside the web root (rule A20).
2. Front controllers to `src/`, `config/`, `storage/`, reached by file path only, never by URL.
3. App to database, through the gateway with prepared statements only (#24).
4. Worker to provider hosts. Every reply is untrusted input.
5. Admin's browser to the admin site.
6. GitHub to the server. Deploys go only through GitHub Actions from `main` (B13).
7. Developer machine (holding the legacy exports) to git and AI tools.

## Top threats and what stops them
**T1. API key theft or misuse.** How it happens: a key leaks from a partner's app, config, logs, screenshots or a web address; a key is guessed; or keys are stolen from our database.
- Each key is 32 random bytes with a short public prefix for identifying it.
- Keys are stored only as an HMAC-SHA-256 hash (a hash made with a secret "pepper" kept in `config/`) and shown once (#59).
- Keys are sent in the `Authorization` header, never in web addresses (the one possible exception is open question 2).
- Each key has scopes. `?include=sources` is allowed for admin keys only (D-015).
- Per-key rate limits and daily volume alerts; instant revocation; rotation (`docs/SECRETS.md`); a log of key use; CORS allowlist; HTTPS only, with HSTS.
- ASVS: V4 API and Web Service, V8 Authorization, V11 Cryptography, V12 Secure Communication, V16 Security Logging and Error Handling. **Built in:** #59, #58 (M7).

**T2. Hostile SVG logos (stored XSS).** How it happens: a provider's logo, or one an admin uploads, contains script, event handlers, external links, `<foreignObject>`, or entity tricks. *XXE* makes the parser read local files; *billion laughs* expands to gigabytes.
- An allowlist sanitiser keeps only known-safe elements and attributes, and drops scripts, event handlers, external references and `data:` addresses.
- Parsing runs with DTDs, external entities and network access off (`LIBXML_NONET`), plus a size cap.
- Logos are stored by hash outside the web root (#51).
- They are served only by the front controller with `Content-Type: image/svg+xml`, `X-Content-Type-Options: nosniff` and `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox`.
- Admin pages show logos only through `<img>`, never inline (#52, #54). The base64 copies in "with-logos" files (D-006) are the cleaned versions.
- Done when a set of malicious test SVGs is blocked (#52).
- ASVS: V5 File Handling, V1 Encoding and Sanitization, V3 Web Frontend Security. **Built in:** #51, #52, #53, #54 (M6).

**T3. SSRF** (server-side request forgery: tricking our server into fetching an address it should not). How it happens: a reply, redirect, logo address, iptv-org site config (#37) or mistyped setting points our server at `127.0.0.1`, the host's control panel, a cloud metadata address (169.254.169.254) or `file://`.
- Every outbound request goes through the one HTTP client (#30), using `https` only (`http` only where the source file allows it).
- The host must be on the provider's allowlist from its source file. Logo hosts have their own list.
- The client looks up the address first and refuses private, loopback, link-local, carrier-grade NAT, multicast and reserved ranges, IPv4 and IPv6, including IPv4-mapped forms.
- It then connects to the exact address it checked (cURL `CURLOPT_RESOLVE`), so the name cannot be switched mid-request ("DNS rebinding").
- Redirects are followed by hand, at most 3, each re-checked. cURL protocols are limited to HTTP(S). Size and time caps apply.
- ASVS: V1 Encoding and Sanitization (SSRF), V13 Configuration, V15 Secure Coding and Architecture. **Built in:** #30 (M3); applies to #37, #51.

**T4. SQL injection.** How it happens: provider text, API parameters or admin form fields reach an SQL string. This includes "second-order" injection: stored first, then used in SQL later.
- The gateway (#24) offers only prepared statements with bound values: MySQLi (never PDO) and SQLite's own, later `pg_query_params` and `sqlsrv` parameters (#82, #83).
- Identifiers are backticked and come only from fixed lists in the code, never from input (sort columns go through an allowlist).
- CI fails on SQL built by joining strings (#15).
- The runtime database user has no DROP or GRANT rights. Migrations use a separate user where the host allows it (#25).
- ASVS: V1 Encoding and Sanitization, V15. **Built in:** #24, #25 (M2), #82, #83 (M12), #15 (M0).

**T5. Credential leakage.** How it happens: secrets end up in git, logs, error pages, snapshots (request addresses that carry a key), backups, CI logs or AI-tool transcripts, or another user on the shared server reads them.
- Everything in `docs/SECRETS.md` applies: libsodium encryption in `config/`, strict file permissions, `[redacted]` in logs and snapshots, `display_errors` off, PHP's error log moved out of the web root.
- Secret scanning runs in CI (#15; GitHub Actions is currently blocked by #87).
- ASVS: V13 Configuration, V11 Cryptography, V14 Data Protection, V16. **Built in:** #22 (M1), #30, #32 (M3), #15.

**T6. Queue poisoning and data poisoning.** How it happens:
- someone floods the queue (for example through "Run now") so we hammer a provider and get blocked
- jobs carry crafted provider or channel values
- a reply spawns endless follow-up jobs
- a "poison" job crashes the worker on every run
- a reply wipes or rewrites good data

What stops it:
- Jobs are created only by code, from known provider and channel IDs.
- "Run now" needs a signed-in admin and a CSRF token, has its own rate limit, and is de-duplicated to one job per provider, channel and date (#64).
- Each provider has a cap on queued jobs and a request budget (#30). After the maximum attempts, a job goes to the dead-letter list (#34).
- Each job runs inside error handling, so one bad job cannot stop the worker (#31).
- Parsers check replies (times in range, no overlaps, field lengths, valid UTF-8) before writing anything.
- Every source's values are kept separately, so a bad source can be switched off and the results rebuilt (#27, D-005).
- A reply that would remove more than a set share of a day's airings is held for review instead of applied.
- ASVS: V2 Validation and Business Logic, V8 Authorization, V16. **Built in:** #27 (M2), #30, #31, #33, #34 (M3), #64 (M8).

**T7. Private exports exposed.** How it happens: the domain's web root is set to the folder above `public_html/` (A20.4), exposing `storage/` and `config/`; file addresses are guessable; a cache or CDN keeps a response meant for one key; directory listing is on; or a partner re-publishes the files.
- Exports exist only in `storage/` and are streamed by the API after the key and scope check (D-001, #55, #56, #58).
- An install and health check tries to fetch `storage/` and `config/` over HTTP and refuses to run if it succeeds (A20.5).
- A deny-all `.htaccess` in each private folder acts as a second layer.
- Every keyed response sends `Cache-Control: private`. No directory listings.
- Per-key download logs and volume alerts help spot re-publishing.
- ASVS: V8 Authorization, V4 API and Web Service, V13, V14. **Built in:** #55, #56, #58, #59 (M7). The install check has no issue yet.

## Other threats
| Threat | What stops it | ASVS | Issue |
|---|---|---|---|
| Admin account takeover | Passkeys or TOTP, Argon2id, sign-in rate limits, new session ID at sign-in, re-sign-in before key or secret changes | V6, V7 | #61 |
| XSS in admin from provider text (titles, descriptions) | Provider text is untrusted: escape every output for where it appears; strict CSP with no `unsafe-inline` | V1, V3 | #61, #62, #63 |
| CSRF on admin forms | Per-session token; `SameSite` cookies | V3, V7 | #61 |
| XML attacks in XMLTV, incoming or outgoing | Parser with entities and network off; DOM writer escapes all text | V1, V5 | #55, #57 |
| Decompression bombs (gzip replies) | Size cap applied after unzipping | V5 | #30, #32 |
| API overload | Per-key limits; pre-built files; ETag / 304 replies | V4 | #58, #59 |
| Supply chain | `composer audit`; licence check; iptv-org data pinned to a commit | V15 | #15, #17, #37 |
| Shared-server neighbours | File modes 0600/0700; sessions and temp files in `storage/`, not shared `/tmp` | V13 | #22, #61 |
| Legacy personal data leaks | Never committed or given to AI tools (B5); importer reads only allowed tables | V14 | #28 |

## Gaps: protections with no issue yet
These need new issues. That is tracker work, not an owner decision:
- An install and health check that the web root is `public_html/` and private folders cannot be fetched (A20.5).
- An admin audit log covering every change, including the off switches.
- `/.well-known/security.txt` (B4).
- Automatic backups with a tested restore (B13.5).
- A retention clean-up job (`docs/DATA-INVENTORY.md`).
- A security-headers check aiming for A+ on the MDN HTTP Observatory (B4).

## Open questions for the owner
1. **How will the NetPLAYER app reach this API?**
   - (a) Through a NetPLAYER server that holds the key. **Recommended.**
   - (b) Directly from each viewer's device, with a key built into the app.
   With (b), anyone can pull the key out of the app and publish the feed openly. That undoes D-001 and may break provider terms. It also puts every viewer's IP address in our logs, which turns a small privacy footprint into a large one (`docs/DATA-INVENTORY.md`, row 6). With (a), viewers' devices never talk to this system.
2. **May IPTV players carry the key inside the guide's web address?** Many IPTV player apps accept only a web address and cannot send a key in a header.
   - (a) Yes, but only for a separate download-only key type that can fetch files and nothing else, with the key removed from every log. **Recommended.**
   - (b) No.
   With (a), a partner's users paste one address into their player, but anyone who sees that address (a screenshot or forum post) can download the guide until the key is revoked. With (b), those users cannot use the guide at all.

## Answers (2026-12-21)
The questions above were answered by the owner or settled from their principles. Records: docs/decisions/D-018 to D-026.
1. The NetPLAYER app reaches the API through a NetPLAYER server, never directly from viewers' devices (D-018).
2. A separate download-only key type may travel in the guide's web address (D-022).
