# HANDOFF: NetPLAYER EPG (current state only; overwrite, do not append)

**Updated:** 2026-12-21. **Main LLM:** Claude Code. **Reviewer:** Codex. Any tool may continue (see `docs/STARTING-PROMPT.md`).
**WIP branch:** `claude/great-gauss-xebwvy` (from `alpha`), HEAD `4943f62`, pushed. **Protected:** main, release-candidate, beta, alpha (A7.1 check is issue #16).
**Standards that apply:** B1, B2, B3, B4, B5, B6, B7, B8, B11, B12, B13, B14. Not B9, B10.

## Where the work is
- Direction: PHP system per `docs/PROJECT-PLAN.md`. The old Python prototype stays until PHP replaces it (#18). Decisions D-001 to D-027 are in `docs/decisions/` (D-027: alert emails go through an email-sending service).
- M2 (data layer) built: database gateway (SQLite, MySQLi/MariaDB), migrations 0001 to 0009, `_sql/schema/schema.json`, repositories, merge engine (#27), legacy importer (#28, `bin/import-legacy.php`).
- M3 (collector) built: safe HTTP client, polite fetcher, snapshots and replay, job queue and dead letters, worker, gap finder, Provider interface, RadioDNS adapter on fixtures only, `bin/collector.php` (`run`, `status`, `enqueue`, `replay`), `docs/COLLECTOR-CRON.md`. Step 13 landed in `c404e3b`: end-to-end test from a queued day to `resolved_airings`, plus the CI job for `bin/check-source-register.php`.
- Codex review: round 1 and 1b fixes (`8f5a448`, `59cc44d`) and round 2 (`ff824e2`, robots.txt reads go hop by hop) are committed. The re-check of those fixes has not been run.
- #100 dead-letters CLI, #101 atomic queue cap and #102 redacted stored errors are built, Codex-reviewed (round 4) and closed (`c6efccb`, `4943f62`). #103 is half built (redactor hook, `c6efccb`) and stays open until the secrets store (#22/#61) exists. Short-secret nit filed as a new issue.
- CI (`.github/workflows/ci.yml`): 10 jobs, 19 runs once the PHP and database matrices are counted: decision register, source register, PHP lint, JSON syntax, gitleaks, PHPUnit 8.4/8.5/8.6, PHPStan level 8 plus code style, audit and licences, database on MySQL 8.4 and MariaDB 11.4, migrations and sqlfluff. Dependabot grouped per target branch.
- GitHub: milestones M0 to M12, labels, issues, Project board #17.

## What is next
1. Re-check Codex's earlier fixes only (A6), then the remaining M2/M3 review and M3 close-out (#30-#34, #36, after source sign-offs); then M4.
2. Untested: a real run of the legacy importer on the full export (~29k guide rows: time and memory). Not run locally: PHP 8.4 and 8.5, MySQL 8.0, TLS to a real server (CI covers 8.4 to 8.6 and MySQL 8.4/MariaDB 11.4).
3. Then M4 (UK radio), gated by the owner items below. Open M0/M1 leftovers: #14 wiki (needs a first page), #16 branches and protection, #18 retire the Python prototype.

## Waiting on the owner
- Disk cleanup proposal (A12): approve or refuse the candidate list when it is shown.
- #16: create `release-candidate` and `beta` from main and turn on protection (auto mode blocked me). Either do it in the GitHub UI or tell me to.
- #14 wiki; D-019 (collector's role mailbox and contact web page; the collector sends nothing until set); privacy notice text (not written).
- Source sign-offs in `docs/sources/` (#19); #43 Radioplayer account and RadioDNS ClientID; #44 BBC Developer Portal; #50 Radio Times / Digiguide licences; #77 paid-listings budget (before M10); #99 (see the issue).
