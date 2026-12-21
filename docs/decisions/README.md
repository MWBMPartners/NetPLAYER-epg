# Decisions: one file each

Why this folder exists and how it is kept: issue #12.

Every decision is reachable both ways: each record names the issue it governs, and the issue carries a comment naming the decision. This folder is the record that travels with the code; the issues are where it is discussed. It sits outside any AI tool's folder so every tool (Claude, Codex, OpenCode, Ollama and others) can read it. Tool folders hold pointers only.

**This register is append-only, and it is searched before any question is put to the owner.**

## How to use it
- Before asking the owner anything, search this folder. If a decision covers the question, follow it and say so.
- A re-ask is legitimate only when a measured fact makes the recorded answer unworkable. Quote the decision, state the fact, ask whether it still stands.
- Never edit a record. A decision taken again is a new file naming the one it supersedes.
- Every record carries: date, question in plain words, answer, what it rules out, where it is implemented, what it supersedes.

## Maintenance
At every documentation sweep, read the register against the code and the instruction files and realign what has drifted:
- [ ] a decision whose record no longer matches the code
- [ ] a superseded decision still being followed somewhere
- [ ] an instruction file restating a decision instead of pointing at it

## The register
| No. | Date | Decision | Status |
|---|---|---|---|
| [D-001](D-001-who-receives-the-guide-data-this-system-produces.md) | 2026-12-20 | Who receives the guide data this system produces? | In force |
| [D-002](D-002-may-we-use-provider-web-or-app-addresses-that-have.md) | 2026-12-20 | May we use provider web or app addresses that have no published API ('scraping')? | In force |
| [D-003](D-003-which-language-is-the-system-written-in.md) | 2026-12-20 | Which language is the system written in? | In force |
| [D-004](D-004-where-will-it-run.md) | 2026-12-20 | Where will it run? | In force |
| [D-005](D-005-which-source-wins-when-two-disagree-on-a-programme.md) | 2026-12-20 | Which source wins when two disagree on a programme field? | In force |
| [D-006](D-006-how-are-logos-embedded.md) | 2026-12-20 | How are logos embedded? | In force |
| [D-007](D-007-which-database-engines-work-at-launch.md) | 2026-12-20 | Which database engines work at launch? | In force |
| [D-008](D-008-how-are-licences-and-accounts-handled.md) | 2026-12-20 | How are licences and accounts handled? | In force |
| [D-009](D-009-what-is-imported-from-the-old-netplayer-databases.md) | 2026-12-20 | What is imported from the old NetPLAYER databases? | In force |
| [D-010](D-010-which-channels-come-first.md) | 2026-12-20 | Which channels come first? | In force |
| [D-011](D-011-what-do-tnt-sports-and-the-streaming-services-mean.md) | 2026-12-20 | What do 'TNT Sports' and the streaming services mean? | In force |
| [D-012](D-012-ui-must-be-responsive-modern-and-not-ai-looking.md) | 2026-12-20 | What standard must the PHP user interface meet? | In force (part) |
| [D-013](D-013-all-code-commented-validated-and-modern.md) | 2026-12-20 | What standard must all code in every language meet? | In force |
| [D-014](D-014-nacs-draft-is-the-basis-of-the-internal-json-format.md) | 2026-12-20 | What is the internal JSON format? | In force |
| [D-015](D-015-internal-json-window-structure-sources-and-flags.md) | 2026-12-20 | How is the internal JSON file laid out? | In force (part) |
| [D-016](D-016-all-api-timestamps-are-utc.md) | 2026-12-20 | What time format do API responses and files use? | In force (part) |
| [D-017](D-017-internal-json-carries-both-unix-and-iso-times.md) | 2026-12-20 | Does the internal JSON write times as numbers, as text, or both? | In force |
| [D-018](D-018-how-the-netplayer-app-reaches-the-api.md) | 2026-12-21 | How does the NetPLAYER app get guide data from this system? | In force |
| [D-019](D-019-what-contact-goes-in-the-collector-user-agent.md) | 2026-12-21 | What contact details go in the collector's User-Agent (its name tag sent to providers)? | In force |
| [D-020](D-020-hosting-has-no-ssh-so-secrets-use-a-write-only-admin-form.md) | 2026-12-21 | Does the hosting account give SSH access? | In force |
| [D-021](D-021-legacy-export-files-deleted-after-import-keep-trimmed-copy.md) | 2026-12-21 | What happens to the full legacy export files after the #28 import? | In force |
| [D-022](D-022-download-only-key-may-go-in-the-guide-web-address.md) | 2026-12-21 | May an API key be carried inside the guide's web address for IPTV players? | In force |
| [D-023](D-023-past-airings-kept-for-ever-served-one-day-back-by-default.md) | 2026-12-21 | How long are past airings kept, and how far back are they served? | In force |
| [D-024](D-024-activity-logs-kept-much-longer-other-periods-as-drafted.md) | 2026-12-21 | How long are logs and personal-data records kept? | In force |
| [D-025](D-025-lawful-bases-confirmed-as-drafted.md) | 2026-12-21 | Are the proposed lawful bases for holding personal data confirmed? | In force |
| [D-026](D-026-safe-defaults-applied-from-principles-for-m1-policy-questions.md) | 2026-12-21 | Which M1 policy questions were settled from the owner's principles rather than asked? | In force |
| [D-027](D-027-alert-emails-go-through-an-email-sending-service.md) | 2026-12-21 | How are the collector's alert emails sent? | In force |
