# Changelog

What has changed in NetPLAYER EPG (formerly pyEPG), newest first. Dates are UTC.

## Unreleased (working branch → `alpha`)

### Added
- `bin/collector.php dead-letters list|requeue|discard` ([#100](https://github.com/MWBMPartners/NetPLAYER-epg/issues/100)); the per-provider queue cap is now atomic on MySQL/MariaDB ([#101](https://github.com/MWBMPartners/NetPLAYER-epg/issues/101)); error text is redacted before it is stored ([#102](https://github.com/MWBMPartners/NetPLAYER-epg/issues/102)); the redactor takes known secret values from the credential source ([#103](https://github.com/MWBMPartners/NetPLAYER-epg/issues/103), `c6efccb`, `4943f62`).
- End-to-end test from a queued day to resolved airings on SQLite with fixtures and no network, and a CI job that checks the source register (M3 step 13, `c404e3b`).
- Collector building blocks (M3 steps 1 to 12, [#30](https://github.com/MWBMPartners/NetPLAYER-epg/issues/30) to [#36](https://github.com/MWBMPartners/NetPLAYER-epg/issues/36)): migrations 0008 and 0009 (collector state and settings), source register with `bin/check-source-register.php`, safe HTTP client (allowlist, pinned DNS, safe redirects), polite fetcher (switches, robots.txt, pacing, circuit breaker, conditional cache), snapshot store and replay, job queue with dead letters, Provider interface and day validator, nightly gap finder, RadioDNS adapter on fixtures only.
- Merge engine (M2 step 10, [#27](https://github.com/MWBMPartners/NetPLAYER-epg/issues/27)) and legacy importer (M2 step 11, [#28](https://github.com/MWBMPartners/NetPLAYER-epg/issues/28), `bin/import-legacy.php`).
- Channel, source-map, priority and airing repositories; migration 0007 (seed sources and settings) and migrations 0001 to 0006; migration runner (`bin/migrate.php`, `bin/check-migrations.php`) and CI jobs for the database (MySQL 8.4, MariaDB 11.4) and migration/SQL lint.
- Design documents `docs/DATABASE-DESIGN.md` and `docs/COLLECTOR-DESIGN.md`; decisions D-018 to D-027 recorded.
- Collector worker (M3 step 10, [#31](https://github.com/MWBMPartners/NetPLAYER-epg/issues/31)): time-boxed `Worker`, `RefreshPlanner`, job handlers (`fetch_day`, `discover`, `gap_scan`), `CollectorFactory`, `bin/collector.php` (`run`, `status`, `enqueue`, `replay`), the real replay ingester, and `docs/COLLECTOR-CRON.md`. A provider runs only when signed off, enabled, listing hosts and with a daily budget.
- Project reset to a PHP-based system: project plan, goals, requirements, starting prompt, decision register, source register skeleton, LLM Standing Rules copy, `_sql/_legacy/` ignored. See `docs/PROJECT-PLAN.md`.
- Database layer: gateway with SQLite and MySQLi/MariaDB drivers, migration runner, migrations 0001 to 0007 (schema plus seed sources and settings), settings and source repositories ([#24](https://github.com/MWBMPartners/NetPLAYER-epg/issues/24), [#25](https://github.com/MWBMPartners/NetPLAYER-epg/issues/25), [#26](https://github.com/MWBMPartners/NetPLAYER-epg/issues/26), [#29](https://github.com/MWBMPartners/NetPLAYER-epg/issues/29)).
- Automated checks (GitHub Actions): decision-register check (`bin/check-decisions.php`), PHP lint on 8.4/8.5/8.6, JSON syntax, gitleaks, PHPUnit on 8.4/8.5/8.6, PHPStan level 8, PHP_CodeSniffer, `composer audit` and a licence allowlist (`bin/check-licences.php`); Dependabot grouped into one pull request per ecosystem and target branch ([#12](https://github.com/MWBMPartners/NetPLAYER-epg/issues/12), [#15](https://github.com/MWBMPartners/NetPLAYER-epg/issues/15)).
- Freely: look up the Freely network ID from a UK postcode (`getNetworkID`). Handles failures safely: it returns
  nothing rather than crashing or guessing. Not yet checked against the live site ([#7](https://github.com/MWBMPartners/pyEPG/issues/7)).
- Automated tests in `tests/` (run with `python -m unittest discover tests`).
- Fuller built-in help (`python main.py --help`), listing providers and an example.
- Proper README and this changelog.

### Changed
- Robots.txt reads now go hop by hop with the same politeness checks as other requests (Codex round 2, `ff824e2`).
- The CI SQL lint skips layout rules LT02 and LT14 because applied seed migrations must never be edited (`9ed8ca4`).
- The HTTP cache is keyed on the full URL and every redirect hop gets the politeness checks, including robots.txt (Codex round 1, `8f5a448`).

### Fixed
- The legacy importer and merge engine never withdraw earlier listings, and secrets are scrubbed from the collector's error log (Codex round 1b, `59cc44d`).

### Changed (old Python prototype)
- Only whole numbers are accepted as IDs. `True`/`False` and decimals are no longer treated as numbers, and spaces
  around a number are ignored ([#7](https://github.com/MWBMPartners/pyEPG/issues/7)).

## 2026-09-23 — merged into `alpha` (PR [#8](https://github.com/MWBMPartners/pyEPG/pull/8))

### Fixed
- The program couldn't start: `providers/UK_Freely.py` had several errors that stopped Python reading it ([#1](https://github.com/MWBMPartners/pyEPG/issues/1)).
- `providers/__init__.py` import lines ([#2](https://github.com/MWBMPartners/pyEPG/issues/2)).
- Timestamps: wrong helper name ([#3](https://github.com/MWBMPartners/pyEPG/issues/3)), and timezone attached as text so
  summer/winter time was not handled ([#4](https://github.com/MWBMPartners/pyEPG/issues/4)).
- `main.py` couldn't reach the Bauer Radio provider ([#5](https://github.com/MWBMPartners/pyEPG/issues/5)).
- Unused MySQL import made the program fail if MySQL wasn't installed ([#6](https://github.com/MWBMPartners/pyEPG/issues/6)).
- Bauer Radio: the premium setting was the wrong way round, and the podcast web address used an undefined name.

### Added
- `requirements.txt`, `.gitignore` entries for Python cache files.
- AI working rules, handoff and context notes (`.claude/`, `.OpenAI/`, `AGENTS.md`).
