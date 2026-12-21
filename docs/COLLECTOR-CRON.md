# Running the collector from cron

**Built in:** `bin/collector.php` (issue #31, step 10 of `docs/COLLECTOR-DESIGN.md`). **Governed by:** D-004 (shared hosting, short runs), D-020 (no SSH needed), `docs/FETCH-ETIQUETTE.md`.

Terms: *cron* is the host's timetable that starts a program at set times. A *worker run* is one start of the collector: it works for about 50 seconds and stops. The *lock* is a marker that stops two runs working at once.

## The cron line
In the host's control panel (cPanel: **Cron Jobs**), add one job that runs every minute:

```
* * * * * /usr/local/bin/php /home/ACCOUNT/netplayer-epg/bin/collector.php run --quiet
```

- The PHP path differs per host. Use the one the host's help page gives for command-line PHP 8.4 or newer, and the real path to your copy of the project.
- Nothing secret goes on the line. The settings live in `config/collector.php` and `config/database.php` (copy the `.example.php` files and fill them in; git ignores the copies).
- `--quiet` prints nothing when all is well, so the host only e-mails you when something needs a person (a lost lock, a job that ended as a dead letter, a failed part of the run).
- A host that only allows every 5 minutes works too, only more slowly.
- Each run waits a random 0 to 10 seconds before it starts, so the provider's servers are never hit exactly on the minute. Add `--no-jitter` to skip that wait when you start it by hand.
- If a run is still going when the next minute starts, the new one sees the lock, exits at once with code 0 and prints nothing.

## Before the first run
1. Set `contact_url` and `contact_mailbox` in `config/collector.php` (the real contact page and a role mailbox, D-019). The collector refuses to start with the example values.
2. Run the database migrations (`php bin/migrate.php up`).
3. A provider only runs when ALL of these are true: its entry in `config/sources/register.json` says `signed_off` (with who and when), `enabled`, lists at least one host and has a `daily_budget`; the admin switch (`sources.is_enabled`) is on; and the provider is not named in `config/disabled-providers.txt`. Until the owner signs a provider off, nothing is ever fetched from it.
4. The folder for stored replies (`storage/snapshots`, or `snapshot_root` in the settings) must be writable by the user cron runs as, and must be OUTSIDE `public_html`.

## Commands (run by hand from the project folder)
| Command | What it does |
|---|---|
| `php bin/collector.php run [--quiet] [--no-jitter]` | One time-boxed worker run (what cron calls). |
| `php bin/collector.php status` | Which providers may run (and why not), job counts, dead letters waiting for a person. |
| `php bin/collector.php enqueue --source=CODE --channel=CODE --day=YYYY-MM-DD [--by=NAME]` | "Run now": queues one urgent job. It still obeys every pacing and politeness rule, and at most `collector.run_now_per_hour` (30) are accepted per hour. Also `--kind=discover --channel=CODE` and `--kind=gap_scan`. |
| `php bin/collector.php replay --snapshot=ID` | Re-processes one stored reply with no network, for testing a parser fix. |
| `php bin/collector.php dead-letters list [--limit=N] [--after=ID]` | Shows the failed jobs waiting for a person, oldest first (up to 50 by default, at most 500): id, kind, provider id, channel id, day, attempts, when it failed and a short error text. The error text is shortened to 120 characters and has secrets and web-address queries hidden. `--after=ID` gives the next page. |
| `php bin/collector.php dead-letters requeue ID [--by=NAME]` | Puts one failed job back in the queue as a new job with fresh attempts (priority just after "run now"), and marks the dead letter *requeued*. If the same work is already queued it joins that job instead. Refused (and nothing changes) when the provider already has the most queued jobs allowed, or the dead letter is missing or already dealt with. |
| `php bin/collector.php dead-letters discard ID [--by=NAME]` | Closes one failed job without queueing anything (use it when the work is no longer wanted). The row is kept, marked *discarded* with who and when. |

A *dead letter* is a job that failed for good (it ran out of attempts, or can never work as it is). Nothing deletes one: requeue and discard only mark how a person dealt with it. `--by` is the name recorded as who did it (default `collector-cli`, at most 100 characters).

Exit codes: `0` fine (a busy lock counts as fine), `1` the command ran but needs attention, `2` bad command line, `3` the collector refused to start (settings missing or still the examples, register unreadable, database unreachable).

The tool prints counts and short codes only. It never prints a secret, a reply body or an exception message; a failure shows only the kind of error, and the detail goes to the PHP error log (secrets and the query part of web addresses are hidden first). The one place stored error text is shown is `dead-letters list`, shortened and redacted as described above.

Stored error text (`jobs.last_error` and dead letters) is also redacted when it is written: every web address in it loses its user info, query and fragment, and any known credential value is masked. Until the encrypted secrets store exists (issues #22 and #61) the collector knows no credential values, so only the web-address rule is in force; once the store exists, its values are masked wherever they appear.

## The off switches
- **Admin switch:** `sources.is_enabled`, flipped from the dashboard (#62).
- **File switch:** `config/disabled-providers.txt`, one provider code per line, `*` for all, `#` starts a comment. It works even when the database is down, and is edited in the host's file manager. If the file exists but cannot be read, every provider counts as off.
- Either one stops a provider within seconds: jobs of a switched-off provider stay queued and nothing is sent.
