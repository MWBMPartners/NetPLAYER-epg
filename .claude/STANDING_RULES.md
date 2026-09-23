# Standing Rules & Standing Tasks — pyEPG

Last revised: 2026-09-23 ~21:00 UTC (set by the project owner; R3 updated — Opus instead of Fable). These apply to **every** session and **every** AI tool
(Claude Code, Codex, or any other) working in this repo. Nothing here was removed from earlier versions —
this is the first written copy of the rules.

---

## Rules (how we work)

### R1. Plain English
When feeding back or explaining anything, avoid technical jargon. Explain in easy-to-understand plain English —
even technically skilled readers can be confused by jargon. If a technical term is unavoidable, explain it in a
few words the first time it is used.

### R2. Keep the handoff document updated — as you go
Update `.claude/HANDOFF.md` continuously while working (not just at the end), so we can pick up exactly where we
left off if the session is interrupted for any reason (restart, crash, usage limits, switching AI tool).

### R3. Processing & analysis
- Think hard about the work required ("ultrathink") and use workflows to help plan and do the work.
- **Deep analysis and deep planning:** use **Opus** agents, run **one after another (sequentially), not in
  parallel**. Reason: the latest Opus (Opus 5.5 at time of writing) is cheaper and at least as good as the latest
  Fable.
- **Opus, not Fable:** wherever a helper/agent is set up for deep or complex work, it uses the **latest Opus**, not
  Fable. This includes the helper settings in `.claude/agents/` — e.g. `deep-architect` now runs on Opus 5.5
  (owner confirmed 2026-09-23). If a newer Opus comes out, move to it; if any helper is found set to Fable, switch it
  to Opus.
- **Implementation:** use **Sonnet or Haiku**, whichever fits best. If the implementation is complex, use **Opus**.
- Philosophy: use tokens/usage credits efficiently while still producing top-quality, correct code.
  **GIRFT — Get It Right First Time.**

### R4. Use plugins to help
Use the `dev-team` plugin (dev-team-plugins) for any of this work, including making suggestions for fixes, tweaks,
enhancements and new features. Use it to bring in **other AI systems to check the work**: e.g. plan and build with
Claude Code, then check/review with Codex (and vice versa).

### R5. Code review loop
All code goes through review using **Codex**. Issues it finds are fixed automatically, then Codex reviews again —
repeat **until no issues are found**.

### R6. No PR stacking
Do **not** create multiple pull requests (avoids merge race conditions). Commit everything to the single working
branch (currently `claude/great-gauss-xebwvy`) which will later be merged into **`alpha`** through **one** PR,
created later when asked.

### R7. Autonomy
Work autonomously through all queued tasks. Only stop when an **explicit decision or approval** from the owner is
needed — and then say clearly, in simple words, what is needed and why. **Raise questions up front**, not one at a
time as they come up. After getting an answer, carry on autonomously with **all** queued tasks.

### R8. Progress updates
Give frequent updates showing the task queue as a **table** (task + status).

### R9. Efficient / smart processing
The order of tasks may be adjusted, and tasks may be bundled together, where that is more efficient.

### R10. LLM fallback (also set as a device-wide rule — see `.claude/DEVICE_WIDE_RULES.md`)
If an AI service (Claude Code, Codex, or any other — not limited to these) or its agents becomes unavailable or
runs out of tokens/usage credits, hand the work to another suitable AI tool **if** that can be done without losing
context or progress. Switch back to the main tool for the project as often as practical. This is fairly safe
because we also do cross-AI reviews, which catch differences in approach. When the main tool is available again,
run a **full** review of work done in the meantime. This makes keeping the handoff document up-to-the-minute
essential (see R2). Main tool for this project: **Claude Code**.

---

## Standing tasks (do after every piece of work)

### T1. Steps after each task
1. **Commit and push** to the working branch (the one that will be merged into `alpha`).
2. **Update the related GitHub Issue(s)** — individually, one per task.
3. Update **Claude memory & context** in `.claude/` (`CONTEXT.md`, `MEMORY.md`).
4. Update **OpenAI/Codex memory & context** in `.OpenAI/` (`CONTEXT.md`, `MEMORY.md`).
5. Update the **handoff document** (`.claude/HANDOFF.md`).

### T2. Thorough documentation update (whenever features/behaviour change, and when asked)
- Update **all** `.md` documentation files.
- Update any **in-app help**, guides, etc.
- Update Claude memory/context and all other Claude info in `.claude/`.
- If the project offers an **API**: update the **OpenAPI/Swagger** documentation.
- If the project has **web-based parts** and no Swagger UI: add Swagger UI so the API docs can be browsed, set up
  so it also works on **shared hosting** (no Docker etc.).
- *Current status for pyEPG:* it is a command-line Python tool with no API and no web parts, so the
  OpenAPI/Swagger parts do not apply yet. Re-check this if an API or web interface is added.
