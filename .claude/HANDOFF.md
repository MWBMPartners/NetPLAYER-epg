# HANDOFF — pyEPG (read this first in any new session)

**Last updated:** 2026-09-23 ~22:45 UTC
**Working branch:** `claude/great-gauss-xebwvy` — restarted from `alpha` after PR #8 merged. New work goes here; the next single PR into `alpha` is created when asked (rule R6).
**Main AI tool for this project:** Claude Code. Reviewer: Codex (via the `dev-team` plugin).

## 1. How to resume (fresh session, clean chat history)
1. `git fetch origin claude/great-gauss-xebwvy && git checkout claude/great-gauss-xebwvy && git pull`
2. Read, in order: this file → `.claude/STANDING_RULES.md` → `.claude/CONTEXT.md` → `.claude/MEMORY.md`.
   (`.claude/CLAUDE.md` loads these automatically in Claude Code; Codex reads `AGENTS.md`.)
3. Check section 4 (queue) below and continue from the first item not marked Done.
   Quick health check: `pip install -r requirements.txt && python -m unittest discover tests` (should be all OK).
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
- GitHub state (2026-09-23 ~22:15): **PR #8 merged into `alpha`** (merge commit `ecba14c`). Issues #1–#6 **closed**. #7 open (items 1–2 left). No open PRs. Remote branches: `main`, `alpha`
  (created from `main` 2026-09-23), `claude/great-gauss-xebwvy`. The repo has **no automated checks (CI)** set up.

- **Latest (~22:45, commit `2318bf2`):** Issue #7 items 1–2 done and full documentation update done (README rewrite, CHANGELOG,
  better `--help`, 16 automated tests). Independent Opus review (Codex fallback) found 5 issues over 3 rounds → all fixed →
  final round clean. These changes are on the working branch, **not yet in `alpha`** (next PR when the owner asks).
- **Needs owner action:** allow `www.freely.co.uk` in this cloud environment's network settings (or run
  `curl "https://www.freely.co.uk/api/get-network-id?postcode=CB6%203LW"` on your own computer and paste the
  result), so the Freely postcode lookup can be checked against the real reply. Until then #7 stays open.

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
| `funcGlobal.py`, `providers/UK_Freely.py` | #7: stricter number check; Freely postcode lookup (not yet live-checked) |
| `main.py` | Fuller `--help` (providers list + example) |
| `tests/` | New: 16 automated tests (`python -m unittest discover tests -v`) |
| `README.md`, `CHANGELOG.md` | README rewritten; changelog added |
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
| 7 | Thorough documentation update (T2) | Done — README, CHANGELOG, `--help`, `.claude/`, `.OpenAI/`. No API/web parts, so Swagger not needed |
| 8 | Open a GitHub issue for each known bug | Done — #1 to #6 (owner asked) |
| 9 | Fix bugs #1–#6 | Done — commit `a11b727`, tested, independent Opus review clean, issues updated |
| 10 | Codex review of the bug fixes (rule R5) | **Waiting** — Codex not available in cloud container; do at the 00:08 review (review `alpha` / PR #8). Anything found → new commits on this branch + next PR |
| 11 | Issue #7 item 3: Bauer premium setting was the wrong way round (owner: "a mistake") | Done — fixed |
| 12 | Issue #7 items 1–2 (Freely postcode lookup, stricter number check) | Done on working branch; postcode lookup awaiting live check (needs freely.co.uk allowed) |
| 13 | Create `alpha` from `main`; PR #8 → `alpha`; merge when green | Done — no checks configured, no review comments; merged as `ecba14c` |
| 14 | Close issues #1–#6 | Done |
| 15 | Independent review of #7 + docs (Codex fallback: Opus reviewer), fix, re-review until clean | Done |
| 16 | Next PR (working branch → `alpha`) with #7 + docs; close #7 after live check | Waiting — when owner asks |

## 5. Open questions for the owner
- Allow `www.freely.co.uk` in the cloud environment's network settings (Network access → allowed domains), or paste
  a sample reply from it, so the postcode lookup can be confirmed.
- Want a simple automatic check on GitHub (runs the tests on every PR)? The repo has none today.
- Is the `dev-team` plugin / Codex available in your cloud environment? It is listed as enabled in
  `.claude/settings.json`, but was not installed in this cloud container, and the `codex` command was not found.

## 6. Notes for whoever picks this up
- Keep this file up to the minute (rule R2 and R10 — another AI tool may need to take over at any time).
- Update the "Last updated" line and the queue every time something changes.
