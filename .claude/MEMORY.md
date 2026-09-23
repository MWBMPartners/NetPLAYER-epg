# Memory / decisions log — pyEPG (for Claude)

Newest first. Record decisions, owner preferences and anything a future session must not forget.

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
