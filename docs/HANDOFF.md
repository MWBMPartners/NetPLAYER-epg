# HANDOFF: NetPLAYER EPG (current state only; overwrite, do not append)

**Updated:** 2026-12-21 (late). **Main LLM:** Claude Code. **Reviewer:** Codex. Any tool may continue (see `docs/STARTING-PROMPT.md`).
**WIP branch:** `claude/great-gauss-xebwvy` (from `alpha`). **Protected:** main, release-candidate, beta, alpha (A7.1 check is issue #16).
**Standards that apply:** B1, B2, B3, B4, B5, B6, B7, B8, B11, B12, B13, B14. Not B9, B10.

## Where the work is
- Project reset: the old Python prototype is not the base (it stays in the repo until PHP replaces it, issue #18). New direction: PHP, per `docs/PROJECT-PLAN.md`.
- Planning session done 2026-12-20. Owner answered the first 11 questions; recorded as D-001 to D-026 in `docs/decisions/` (D-012 UI standard, D-013 code standard, D-014 NACS internal JSON basis, D-015 its layout, D-016 UTC timestamps, D-017 both Unix and ISO times in the internal JSON, D-018 to D-026 the M1 policy answers (app access via a NetPLAYER server, bot contact, no SSH, legacy files, key in URL, airings kept for ever and served 1 day back by default, log retention, lawful bases, safe defaults), added after the first session).
- GitHub: milestones M0 to M12, labels, issues #10 to #84, Project board #17 (https://github.com/orgs/MWBMPartners/projects/17) all created.
- Written: PROJECT-PLAN, GOALS, REQUIREMENTS, STARTING-PROMPT, decision register, `.llm-rules/` copy (v3.6.0), `_sql/_legacy/` gitignored.
- Legacy exports in `_sql/_legacy/exports/` (never commit): `netplayer` (full, 223 MB, 31 tables), `netplayer_epg` and `netplayer_smartchannel` (structure only, no rows).

## What is next
1. M2 and M3 build steps are all committed (to 8f5a448): database layer, repositories, merge engine (#27), legacy importer (#28), collector (HTTP client, polite fetcher, snapshots, job queue, worker, gap finder, Provider interface, RadioDNS adapter on fixtures, `bin/collector.php`, `docs/COLLECTOR-CRON.md`).
2. Codex review (A6): round 1 found 3 serious issues in the fetch layer (fixed 8f5a448, fix not yet re-checked) and 3 more in the worker/legacy/CLI (2 being fixed, 1 tracked as #101). Next: re-check the fixes only, then review M2 steps 1-8 remainder if any, then run M2/M3 acceptance end to end (M3 step 13: queued job to `resolved_airings` on SQLite with fixtures, replay gives the same content_hash).
3. Not built: dead-letter list/requeue/discard command (#100). CI has no job yet for `bin/check-source-register.php`. Real run of the legacy importer on the full export (time and memory of ~29k guide rows) is untested.
4. Open M0/M1 leftovers: #14 wiki, #16 branches and protection, #18 retire the Python prototype (after PHP equivalents), #19 source sign-offs.

## Waiting on the owner
- #43 apply for Radioplayer developer account + RadioDNS ClientID. #44 BBC Developer Portal. #50 Radio Times / Digiguide licences. #77 paid-listings budget (before M10).
- Sign-off of each source in `docs/sources/` before use (#19).
- #16 branches and protection: the repo is now public, so protection is available. Only `main` and `alpha` exist. I was blocked (auto mode) from creating `release-candidate` and `beta` and from setting protection. The owner said yes in a question card; they must either do it in the GitHub UI or tell me in a message to create the two branches from main and enable protection with the CI jobs as required checks.
- M1 drafts (docs/FETCH-ETIQUETTE.md, THREAT-MODEL.md, SECRETS.md, DATA-INVENTORY.md) are answered (D-018 to D-026); the owner still needs to choose the collector's role mailbox and web page (D-019), and the privacy notice text is not written.

## Not yet done / not verified
- Built so far: decision-register check, database gateway with SQLite and MySQLi/MariaDB drivers, migration runner, migrations 0001 to 0009, `_sql/schema/schema.json` (27 tables). CI (`.github/workflows/ci.yml`, 18 jobs) is green: register check, PHP lint and PHPUnit on 8.4/8.5/8.6, PHPStan level 8, code style, gitleaks, audit and licences, database tests on real MySQL 8.4 and MariaDB 11.4, migration checks and sqlfluff. Dependabot grouped per target branch.
- Reviews: Codex reviewed the planning docs (rounds 1 and 2) and the database layer (round 1: 4 serious findings fixed in ea94f1c; round 2 re-check clean apart from #94). The migration runner and migrations are with Codex now.
- Not run anywhere: PHP 8.4 and 8.5 locally (CI covers them), MySQL 8.0, TLS to a real server. The M1 policy documents are Opus drafts, answered by the owner, not yet independently reviewed.
- The old Python prototype and its 16 tests remain until #18. Wiki not yet created (needs a first page).
