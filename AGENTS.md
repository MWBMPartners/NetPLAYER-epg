# Instructions for AI coding tools (Claude Code, Codex, OpenCode, Ollama and others)

At the start of every session, read and follow `.llm-rules/00-core-rules.md`.

Then read, in order:
1. `docs/HANDOFF.md`: where the work is now.
2. `docs/STARTING-PROMPT.md`: the project's working rules in one page.
3. `docs/GOALS.md`, `docs/REQUIREMENTS.md`, `docs/PROJECT-PLAN.md`.
4. `docs/decisions/`: search it before asking the owner anything.
5. The GitHub issues, milestones and Project board named in the plan (the tracker says what is done).

This is the single entry point. Tool folders (`.claude/`, `.OpenAI/`, and any other tool's folder) hold pointers to these files, never copies. Keep `docs/HANDOFF.md` current as you work.

The old Python prototype (`main.py`, `funcGlobal.py`, `providers/`, `tests/`) is being retired (issue #18). Its URL notes are useful input for `docs/sources/`. Do not extend it. If you must touch it, its source files use CRLF line endings: keep them.
