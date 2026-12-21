# Changelog

What has changed in pyEPG, newest first. Dates are UTC.

## Unreleased (working branch → `alpha`)

### Added
- Collector worker (M3 step 10, [#31](https://github.com/MWBMPartners/NetPLAYER-epg/issues/31)): time-boxed `Worker`, `RefreshPlanner`, job handlers (`fetch_day`, `discover`, `gap_scan`), `CollectorFactory`, `bin/collector.php` (`run`, `status`, `enqueue`, `replay`), the real replay ingester, and `docs/COLLECTOR-CRON.md`. A provider runs only when signed off, enabled, listing hosts and with a daily budget.
- Project reset to a PHP-based system: project plan, goals, requirements, starting prompt, decision register (D-001 to D-017), source register skeleton, LLM Standing Rules copy, `_sql/_legacy/` ignored. See `docs/PROJECT-PLAN.md`.
- Database layer: gateway with SQLite and MySQLi/MariaDB drivers, migration runner, migrations 0001 to 0007 (schema plus seed sources and settings), settings and source repositories ([#24](https://github.com/MWBMPartners/NetPLAYER-epg/issues/24), [#25](https://github.com/MWBMPartners/NetPLAYER-epg/issues/25), [#26](https://github.com/MWBMPartners/NetPLAYER-epg/issues/26), [#29](https://github.com/MWBMPartners/NetPLAYER-epg/issues/29)).
- Automated checks (GitHub Actions): decision-register check (`bin/check-decisions.php`), PHP lint on 8.4/8.5/8.6, JSON syntax, gitleaks, PHPUnit on 8.4/8.5/8.6, PHPStan level 8, PHP_CodeSniffer, `composer audit` and a licence allowlist (`bin/check-licences.php`); Dependabot grouped into one pull request per ecosystem and target branch ([#12](https://github.com/MWBMPartners/NetPLAYER-epg/issues/12), [#15](https://github.com/MWBMPartners/NetPLAYER-epg/issues/15)).
- Freely: look up the Freely network ID from a UK postcode (`getNetworkID`). Handles failures safely: it returns
  nothing rather than crashing or guessing. Not yet checked against the live site ([#7](https://github.com/MWBMPartners/pyEPG/issues/7)).
- Automated tests in `tests/` (run with `python -m unittest discover tests`).
- Fuller built-in help (`python main.py --help`), listing providers and an example.
- Proper README and this changelog.

### Changed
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
