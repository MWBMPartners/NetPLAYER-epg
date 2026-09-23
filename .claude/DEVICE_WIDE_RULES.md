# Device-wide rules (copy into your personal/global AI config)

These rules are meant to apply to **all projects on your computer**, not just pyEPG.
Because this Claude Code session runs in a temporary cloud container, anything written to the container's home
folder is lost when the session ends. So this file holds the text for you to copy into:

- **Claude Code (all projects):** `~/.claude/CLAUDE.md`
- **Codex (all projects):** `~/.codex/AGENTS.md`
- Any other AI coding tool's global instructions file.

---

## LLM fallback (device-wide standing rule)

If the AI tool being used for a project (for example Claude Code or Codex — but this applies to any AI tool) or
its agents becomes unavailable, or runs out of tokens/usage credits, hand the work over to another suitable AI
tool **if** this can be done without losing context or progress. Switch back to the project's main AI tool as
often as practical. This is fairly safe because work is also cross-checked by a different AI, which catches
differences in approach — but once the main tool is available again, run a **full** review of the work done in the
meantime. To make this possible, always keep the project's handoff document up to the minute.

## Plain English (recommended device-wide too)

When feeding back or explaining things, avoid technical jargon; use easy-to-understand plain English.
