# HANDOFF: NetPLAYER EPG (current state only; overwrite, do not append)

**Updated:** 2026-12-20. **Main LLM:** Claude Code. **Reviewer:** Codex. Any tool may continue (see `docs/STARTING-PROMPT.md`).
**WIP branch:** `claude/great-gauss-xebwvy` (from `alpha`). **Protected:** main, release-candidate, beta, alpha (A7.1 check is issue #16).
**Standards that apply:** B1, B2, B3, B4, B5, B6, B7, B8, B11, B12, B13, B14. Not B9, B10.

## Where the work is
- Project reset: the old Python prototype is not the base (it stays in the repo until PHP replaces it, issue #18). New direction: PHP, per `docs/PROJECT-PLAN.md`.
- Planning session done 2026-12-20. Owner answered the first 11 questions; recorded as D-001 to D-026 in `docs/decisions/` (D-012 UI standard, D-013 code standard, D-014 NACS internal JSON basis, D-015 its layout, D-016 UTC timestamps, D-017 both Unix and ISO times in the internal JSON, D-018 to D-026 the M1 policy answers (app access via a NetPLAYER server, bot contact, no SSH, legacy files, key in URL, airings kept for ever and served 1 day back by default, log retention, lawful bases, safe defaults), added after the first session).
- GitHub: milestones M0 to M12, labels, issues #10 to #84, Project board #17 (https://github.com/orgs/MWBMPartners/projects/17) all created.
- Written: PROJECT-PLAN, GOALS, REQUIREMENTS, STARTING-PROMPT, decision register, `.llm-rules/` copy (v3.6.0), `_sql/_legacy/` gitignored.
- Legacy exports in `_sql/_legacy/exports/` (never commit): `netplayer` (full, 223 MB, 31 tables), `netplayer_epg` and `netplayer_smartchannel` (structure only, no rows).

## What is next (first unfinished in M0)
1. #10 handoff pointers, #12 decisions shape check in CI, #13 tool-neutral AGENTS.md (done in this commit, verify), #14 wiki skeleton, #15 CI skeleton, #16 branch protection, #17 THIRD-PARTY-NOTICES.
2. M1 (#19 to #23): source register and security policy, before any collecting.

## Waiting on the owner
- #43 apply for Radioplayer developer account + RadioDNS ClientID. #44 BBC Developer Portal. #50 Radio Times / Digiguide licences. #77 paid-listings budget (before M10).
- Sign-off of each source in `docs/sources/` before use (#19).
- #16 branches and protection: the repo is now public, so protection is available. Only `main` and `alpha` exist. I was blocked (auto mode) from creating `release-candidate` and `beta` and from setting protection. The owner said yes in a question card; they must either do it in the GitHub UI or tell me in a message to create the two branches from main and enable protection with the CI jobs as required checks.
- M1 drafts (docs/FETCH-ETIQUETTE.md, THREAT-MODEL.md, SECRETS.md, DATA-INVENTORY.md) are answered (D-018 to D-026); the owner still needs to choose the collector's role mailbox and web page (D-019), and the privacy notice text is not written.

## Not yet done / not verified
- Code so far: the decision-register check (`bin/check-decisions.php`), CI workflow (`.github/workflows/ci.yml`: register check, PHP lint 8.4/8.5/8.6, JSON syntax, gitleaks) and grouped Dependabot. No application code or PHPUnit tests yet; PHPUnit, PHPStan, code style, audit and licence jobs now run; schema validation and the web checks arrive with the code that needs them (#15). CI runs on GitHub (the billing block, #87, was cleared when the repo went public): 11 jobs green. The old Python prototype and its 16 tests remain until #18. Codex round 1 (3 findings, fixed in 9d4b238) and round 2 (2 findings: stale handoff wording, fixed here; CI lacks the later B11 jobs, tracked in #15) are done. Wiki not yet created (needs a first page).
