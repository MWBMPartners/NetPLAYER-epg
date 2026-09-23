# Memory / decisions log — pyEPG (for Claude)

Newest first. Record decisions, owner preferences and anything a future session must not forget.

## 2026-09-23 ~22:45 UTC — #7 items 1–2 + full documentation update
- getDataType: plain 0–9 whole numbers only (bool/decimal → Unknown; odd Unicode digits → String).
- Freely postcode lookup built defensively (returns None on anything unexpected). freely.co.uk is blocked by the cloud network policy, so it's unverified against the real site — owner asked to allow the domain or paste a reply.
- Added tests/ (16 tests, mocked network), README rewrite, CHANGELOG.md, fuller --help.
- Opus review (Codex fallback) found 4 issues (Unicode digits, non-text postcode, blank postcode lookup, README Python version) → fixed → re-reviewed.
- Lesson: when writing tests, check the expected value against the intended behaviour, not just the fix.

## 2026-09-23 ~22:15 UTC — PR #8 merged
- PR #8 (this branch → `alpha`) merged as ecba14c; no CI configured, no review comments. Issues #1–#6 closed.
- Issues auto-close only on merges into `main` (the default branch), so close issues by hand after merging into `alpha`.
- Working branch restarted from `alpha` for the next round of work.

## 2026-09-23 ~22:00 UTC — Owner decisions
- Bauer premium flag being reversed was a mistake → fixed (`userPremium=True` now sends premium=1).
- Owner asked for the single PR into `alpha` (created from `main` as it didn't exist), to be merged once checks are green, then close #1–#6.

## 2026-09-23 ~21:45 UTC — Bugs #1–#6 fixed
- Owner said fix the bugs now. Fixed in commit a11b727; program runs end to end. Tested timestamps (BST/GMT, both timezone modules).
- Codex unavailable in cloud → independent Opus review used instead (no issues). Codex review still owed.
- Opened #7 for follow-ups (postcode lookup, number check, Bauer premium flag — owner decision needed).
- Issues #1–#6 commented as fixed, left open until the fix reaches `alpha`.
- Lesson: source files use CRLF line endings; edit without converting them. Look at a file before overwriting it (.gitignore was briefly overwritten, then restored).

## 2026-09-23 ~21:15 UTC — Bug issues opened
- Owner asked for one GitHub issue per known bug: opened #1–#6 (all confirmed in the code first).
- #1 (UK_Freely.py can't load) stops the program starting — fix first.

## 2026-09-23 ~21:00 UTC — Opus switch confirmed
- Owner confirmed switching the `deep-architect` helper from Fable to Opus 5.5.
- Standing rule R3 updated: helpers for deep/complex work use the latest Opus, not Fable.

## 2026-09-23 — Session 1
- Owner set the standing rules and tasks (see `.claude/STANDING_RULES.md`). Key points: plain English; keep
  handoff updated as you go; Opus for deep analysis/planning (sequential), Sonnet/Haiku for building (Opus if
  complex); Codex review loop until clean; one working branch → one PR into `alpha`; autonomy with questions
  raised up front; progress tables; LLM fallback between AI tools.
- `deep-architect` agent switched from Fable to Opus 5.5 to match the "deep work on Opus" rule.
- Device-wide rules can't be saved permanently from the cloud container; owner must copy
  `.claude/DEVICE_WIDE_RULES.md` into their own global config.
- Owner plans a Codex review at 00:08 and may restart the session before it to update Claude Code.
