# Project context — pyEPG (for OpenAI Codex)

This mirrors `.claude/CONTEXT.md`. The single source of truth for **where we are** is `.claude/HANDOFF.md`, and for
**how we work** is `.claude/STANDING_RULES.md` — both apply to Codex exactly as to Claude.

Your usual role here: **reviewer**. Review changes on branch `claude/great-gauss-xebwvy`, report issues clearly
(plain English), and — if asked to fix — fix and re-review until no issues remain (rule R5). If Claude Code is
unavailable you may take over as main tool (rule R10); keep `.claude/HANDOFF.md` up to the minute if you do.

**Next review needed:** (1) PR #8, merged into `alpha` (fixes #1–#6 + Bauer premium); (2) working-branch commits after it (issue #7 items 1–2, tests, README/CHANGELOG). Run the tests with `python -m unittest discover tests -v`. — see `.claude/HANDOFF.md` task 10.

See `.claude/CONTEXT.md` for: what the project is, file layout, dependencies, and the list of known code problems.
