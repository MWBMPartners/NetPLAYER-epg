# HANDOFF — pyEPG (read this first in any new session)

**Last updated:** 2026-09-23 ~21:45 UTC
**Working branch:** `claude/great-gauss-xebwvy` (everything goes here; one PR into `alpha` later — see rules)
**Main AI tool for this project:** Claude Code. Reviewer: Codex (via the `dev-team` plugin).

## 1. How to resume (fresh session, clean chat history)
1. `git fetch origin claude/great-gauss-xebwvy && git checkout claude/great-gauss-xebwvy && git pull`
2. Read, in order: this file → `.claude/STANDING_RULES.md` → `.claude/CONTEXT.md` → `.claude/MEMORY.md`.
   (`.claude/CLAUDE.md` loads these automatically in Claude Code; Codex reads `AGENTS.md`.)
3. Check section 4 (queue) below and continue from the first item not marked Done.
4. Follow the standing rules — especially: plain English, update this file as you go, commit + push after each
   task, Codex review loop, no extra PRs.

## 2. Where we are right now
- **Session 1 (2026-09-23):** Set up the project's written standing rules, standing tasks, handoff, and
  Claude + Codex memory/context files. Then **fixed bugs #1–#6** (commit `a11b727`): the program now starts
  and runs end to end (`python main.py --provider BauerRadio --providerchannelid ki1`). Timestamps tested correct
  in summer and winter time, with both the built-in timezone module and `pytz`.
  - Review: Codex isn't available in the cloud container, so (per the fallback rule R10) an independent Opus
    reviewer checked the fixes → **no issues found**. **A Codex review is still owed** (the 00:08 review can do it).
  - Issues #1–#6 have "Fixed in a11b727" comments but are **left open** until the fix reaches `alpha`.
- The owner may restart the session (to update Claude Code) **before the 00:08 Codex review**.
  - Note: that 00:08 review is **not** visible as a scheduled job from this cloud session (no scheduled
    Routines found on the account). It is presumably set up on the owner's side (Codex / local machine).
    Nothing in this repo needs to change for it to run.
- GitHub state (2026-09-23): **issues #1–#6 open but fixed on this branch; #7 open (follow-ups); 0 pull requests.** Remote branches: `main`,
  `claude/great-gauss-xebwvy`. **There is no `alpha` branch on GitHub yet** — it will need creating (from
  `main`) before the final PR is opened.

## 3. Things changed this session
| File | What |
|---|---|
| `.claude/STANDING_RULES.md` | New: all standing rules (R1–R10) and standing tasks (T1–T2) |
| `.claude/CLAUDE.md` | New: auto-loaded by Claude Code; points to rules + handoff |
| `.claude/HANDOFF.md` | New: this file |
| `.claude/CONTEXT.md`, `.claude/MEMORY.md` | New: project facts / decisions log for Claude |
| `.claude/DEVICE_WIDE_RULES.md` | New: text to copy into your global Claude/Codex config (LLM fallback rule) |
| `.OpenAI/CONTEXT.md`, `.OpenAI/MEMORY.md` | New: same context/memory for Codex |
| `AGENTS.md` (repo root) | New: entry point Codex reads automatically; points to the above |
| `.claude/agents/deep-architect.md` | Model changed Fable → **Opus 5.5** to match rule R3 (deep work on Opus) — **owner confirmed** |
| `funcGlobal.py`, `main.py`, `providers/UK_Freely.py`, `providers/BauerRadio.py`, `providers/__init__.py` | Bug fixes for #1–#6 (commit `a11b727`) |
| `requirements.txt` | New: `requests`, plus `pytz` for Python < 3.9 |
| `.gitignore` | Added Python cache files (kept the original `.DS_Store` line) |
| `.claude/STANDING_RULES.md` (R3) | Added "Opus, not Fable" rule — helpers for deep/complex work use the latest Opus |

## 4. Task queue
| # | Task | Status |
|---|---|---|
| 1 | Write standing rules & standing tasks | Done |
| 2 | Create handoff + Claude/Codex memory & context | Done |
| 3 | LLM-fallback rule at project level | Done |
| 4 | LLM-fallback rule device-wide | **Partly** — written to this container's `~/.claude/CLAUDE.md` and `~/.codex/AGENTS.md` (lost when the cloud session ends). Owner to copy `.claude/DEVICE_WIDE_RULES.md` into their own computer's global config. |
| 5 | Commit + push | Done (see git log) |
| 5a | Owner confirmed Opus switch; R3 updated to say "Opus, not Fable" | Done |
| 6 | Codex review of this session's changes | Waiting — Codex isn't installed in the cloud container; the owner's 00:08 Codex review can cover it |
| 7 | Thorough documentation update (T2) | Not started — next up when asked. No API/web parts, so Swagger not needed |
| 8 | Open a GitHub issue for each known bug | Done — #1 to #6 (owner asked) |
| 9 | Fix bugs #1–#6 | Done — commit `a11b727`, tested, independent Opus review clean, issues updated |
| 10 | Codex review of the bug fixes (rule R5) | **Waiting** — Codex not available in cloud container; do at the 00:08 review. Fix anything it finds, re-review until clean |
| 11 | Issue #7 follow-ups (Freely postcode lookup, number check, Bauer premium setting) | Not started — item 3 needs an owner decision |

## 5. Open questions for the owner
- Issue #7 item 3: in `BauerRadio.getInfoShowsURL`, is it intended that `userPremium=False` sends `premium=1`?
- Close issues #1–#6 now, or leave them open until the fixes reach `alpha`? (Currently left open.)
- Should an `alpha` branch be created now (copied from `main`), or will you create it?
- Is the `dev-team` plugin / Codex available in your cloud environment? It is listed as enabled in
  `.claude/settings.json`, but was not installed in this cloud container, and the `codex` command was not found.

## 6. Notes for whoever picks this up
- Keep this file up to the minute (rule R2 and R10 — another AI tool may need to take over at any time).
- Update the "Last updated" line and the queue every time something changes.
