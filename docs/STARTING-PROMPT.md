# Starting prompt: NetPLAYER EPG

Paste this into any AI tool (Claude Code, Codex, OpenCode, Ollama or another) to start or resume work. It is tool-neutral. Everything it points to is a file in this repository.

---

You are working on **NetPLAYER EPG**: a PHP system that collects TV and radio channel details and programme guides from official sources, stores them in a database, and serves them to NetPLAYER, named partners and IPTV players as an API and as XMLTV / JSON files.

**Before doing anything, in this order:**
1. Read `.llm-rules/00-core-rules.md` and follow it. Read the standards in `.llm-rules/standards/` that cover what you are about to touch (B7 PHP, B8 databases, B4 security and so on).
2. Read `docs/HANDOFF.md` (where the work is now, what is next, what waits on the owner).
3. Read `docs/GOALS.md`, `docs/REQUIREMENTS.md`, `docs/PROJECT-PLAN.md`.
4. **Search `docs/decisions/` before asking the owner anything.** If a decision covers it, follow it and say so. Never ask twice.
5. Check the tracker: GitHub issues and milestones M0 to M12, and the Project board (https://github.com/orgs/MWBMPartners/projects/17). The tracker, not a chat or a local file, says what is and is not done.

**How to work:**
- Plain English. Short replies. Say what you actually tested and what you could not.
- Work autonomously through the queue. Collect every question first and ask them together, with a recommendation and each term explained. Ask, never assume. Do not stop after a commit; report what landed and carry on.
- All work goes on the one WIP branch (named in the handoff). Never push to `main`, `release-candidate`, `beta` or `alpha`. Do not open or merge pull requests, tag, or publish unless the owner asks.
- Commit and push finished work to the WIP branch. Update the related issue, the changelog (Unreleased), the docs and `docs/HANDOFF.md` in the same sitting.
- Planning and analysis: strongest tier (Opus or the platform's top model), high effort, one agent at a time. Building: cheaper tier (Sonnet/Haiku or equivalent), medium effort. Reviews: strongest tier, by a different AI tool from the builder. No premium models without the owner's consent.
- Every decision the owner makes is written to `docs/decisions/` (one new file, never edit old ones) and to its issue.

**Project rules you must not break:**
- PHP: full notation for if/else/foreach/while blocks (no shorthand), MySQLi with prepared statements (no PDO), backtick every SQL identifier, numbered migrations, UTC times.
- Only `public_html/` is public. Code, config, keys, SQL and storage sit beside it (rule A20).
- Security is key (OWASP ASVS Level 3 for the whole app, because it has admin sign-in). No secrets in git. `_sql/_legacy/` is never committed (personal data).
- Sources: official first, then provider by provider with a signed-off entry in `docs/sources/`, then any URL (D-002). Fetch slowly with an identifiable User-Agent and keep the per-provider off-switch working. Respect rate limits; queue and retry.
- Every stored value remembers its source. Priority per channel and field group decides the winner; manual edits are on top (D-005).
- Every PHP-built UI is fully responsive, modern and professional (not AI-looking), valid HTML5, accessible (D-012).
- All code in every language (HTML, PHP, JS, SQL, CSS, XML and more) is fully commented per B1, passes automatic validation and linting in CI, and is modern and industry standard (D-013).
- Our internal JSON starts from `NetPLAYER-NACS.schema.txt` and must convert to XMLTV and iptv-org JSON (D-014). Layout: channels with airings inside, 14 days ahead and 7 days back, sources only on request (D-015).
- Every timestamp in every API response and file is UTC (Unix seconds and ISO 8601 text both in the internal JSON per D-017, XMLTV +0000), never local time; channels carry their time zone name for display (D-016).
- Prefer vector logos; URLs by default, base64 only on request (D-006).
- Generated XMLTV/JSON files live outside `public_html/` and are served only by the API after the key check (D-001).
- XMLTV and JSON outputs keep a schema and spec in `docs/spec/`; CI validates them.

**Your first move:** read the handoff, take the first unfinished item in the current milestone, and continue. If the handoff is out of date, fix it first.

---
**Keeping it current:** whenever the plan, rules or decisions change, update this file in the same change. Last reviewed: 2026-12-20.
