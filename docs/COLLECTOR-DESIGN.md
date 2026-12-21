# Collector design (M3: issues #30 to #34, #36)

**Status:** build plan, written 2026-12-21 by the Opus planner. **Binding:** D-001, D-002, D-004, D-010, D-015, D-016, D-019, D-020, D-023, D-024, D-026; `docs/FETCH-ETIQUETTE.md` (every number below is its starting default); `docs/THREAT-MODEL.md` T3, T5, T6; `docs/SECRETS.md` section 5; `docs/DATABASE-DESIGN.md` (gateway rules, tables); standards B1, B2, B4, B7, B8, B11, B14. The tracker (milestone M3) says what is done; this file says how. Issue #37 (iptv-org port) is planned separately.
Terms: *provider* = a company we fetch from (one `sources` row). *Adapter* = the PHP class that knows one provider's addresses and format. *Job* = one queued unit of work (`jobs` row). *Snapshot* = a stored copy of one reply. *SSRF* = tricking our server into fetching an address it should not. *Token bucket* = a counter that refills at a steady rate and is spent one per request. *Circuit breaker* = an automatic pause after repeated failures. *Jitter* = a random part added to a wait. *Time box* = the fixed time one worker run may use. *Dead letter* = a failed job parked for a person. *Fixture* = a stored test file. *Pinning* = connecting to the exact IP address we checked.

Code goes in `src/Collector/` (namespace `NetPlayerEpg\Collector`) and adapters in `src/Providers/`. B1 comments and B7 full-form style apply: no `?:`, `??`, `match` or ternary. No new runtime Composer packages: ext `curl`, `zlib`, `dom`/`xmlreader` and `random` are built in, so Guzzle and robots.txt libraries add supply-chain risk for no gain (B14). The gateway rules apply: every value is bound, including numbers, statuses and `attempts + ?`.

## 0. Injected parts (tests never touch the internet and never really wait)
```php
interface MilliClock extends \NetPlayerEpg\Database\Clock { public function nowMs(): int; } // System: (int) floor(microtime(true) * 1000)
interface Sleeper { public function sleepMs(int $ms): void; }        // System: usleep(); FakeSleeper advances a FakeMilliClock and records calls
interface Resolver { /** @return list<string> */ public function addresses(string $host): array; } // System: dns_get_record(DNS_A | DNS_AAAA)
interface DnsLookup { public function cname(string $name): ?string; /** @return list<array{host:string,port:int}> */ public function srv(string $name): array; }
interface HttpTransport { public function send(PinnedRequest $request): TransportReply; } // CurlTransport; FakeTransport
interface CredentialSource { public function get(string $name): ?string; } // real one arrives with the secrets store (#22/#61); tests use an array
// Randomness: \Random\Randomizer with \Random\Engine\Secure in production, \Random\Engine\Mt19937(seed) in tests.
```
`FakeTransport::script(string $url, FakeReply ...$replies)` queues replies (status, headers, body, primary IP, simulated duration in ms, which advances the fake clock). It records every `PinnedRequest` so tests can assert on headers, the pinned IP and timeouts. Any unscripted URL throws `UnscriptedRequestException`, which proves nothing else was requested. `FakeResolver` and `FakeDnsLookup` hold fixed maps. If `dns_get_record` is disabled on the host, `SystemResolver` falls back to `gethostbynamel()` (IPv4 only).

## 1. Outbound HTTP client (#30)
There are two layers. `SafeHttpClient` has no database. It enforces address rules, caps and redirects (T3). `PoliteFetcher` wraps it with the provider rules: switches, robots.txt, budget, pacing, breaker, conditional requests and reply classification. Only GET is supported in M3.
```php
final class SafeHttpClient {
  public function __construct(HttpTransport $t, Resolver $r, MilliClock $c, UserAgent $ua, Redactor $red, CredentialSource $cred);
  public function get(OutboundRequest $req, HostPolicy $policy, int $deadlineMs): HttpReply; // throws RequestRefused (permanent), TransportFailed (retryable)
}
final readonly class OutboundRequest { /* string $url; array<string,string> $headers; array<string,string> $credentialHeaders (header => credential name); list<string> $expectedTypes; int $maxBytes */ }
final readonly class HostPolicy { /* list<string> $hosts, $httpHosts, $authHosts; int $maxBytes, $connectTimeoutMs, $requestTimeoutMs, $maxRedirects; list<string> $redactParams */ }
final class PoliteFetcher { public function fetch(ProviderRef $p, FetchStep $step, int $deadlineMs): FetchOutcome; }
```
**Checks on every hop** (the first request and each redirect):
1. **URL.** Refused if: the scheme is not `https` (`http` only for hosts in `httpHosts`); it has user info (`@`); a port other than 443/80 is not listed; the host is non-ASCII or an IP literal (this blocks decimal, octal and hex tricks such as `0x7f.1`); there are spaces, control characters, `\` or CR/LF; or the URL is longer than 2000 characters. The fragment is dropped.
2. **Host.** It must equal an entry in `hosts` (exact, lower-case; no wildcards). DNS answers never extend this list.
3. **Resolve.** Resolve every A and AAAA address. Refuse if there are none, or if ANY address is not public. Pick the first IPv4 address, otherwise the first IPv6 one.
4. **Pin.** Connect with `CURLOPT_RESOLVE` `host:port:ip` (IPv6 in brackets). After the transfer, `CURLINFO_PRIMARY_IP` must equal the pinned IP, or the reply is refused. TLS still checks the certificate against the host name.
5. **Redirects.** Followed by hand, never by cURL. Codes 301, 302, 303, 307 and 308 with one `Location` are accepted. `Location` must be absolute `https://…` or path-absolute `/…`; any other form (`//host`, `../`) is refused. At most 3 hops (the setting may lower this, never raise it). Each hop repeats checks 1 to 4. Credential headers are dropped unless the new host is in `authHosts`. A 301 or 308 sets `HttpReply::$permanentRedirectTo`, so the dashboard flags the source file for an update.

**`IpPolicy::isPublic(string $ip): bool`** (bytes from `inet_pton`, CIDR masks in code). Both this table and `filter_var(..., FILTER_FLAG_GLOBAL_RANGE)` must say "public"; either saying "no" means refuse.
- **IPv4 refused:** 0/8, 10/8, 100.64/10, 127/8, 169.254/16, 172.16/12, 192.0.0/24, 192.0.2/24, 192.88.99/24, 192.168/16, 198.18/15, 198.51.100/24, 203.0.113/24, 224/4, 240/4 (this includes 255.255.255.255).
- **IPv6:** must be inside 2000::/3 and outside 2001::/23 (Teredo included), 2001:db8::/32, 2002::/16 (6to4), 3fff::/20 and 5f00::/16. Everything outside 2000::/3 is refused, which covers ::, ::1, IPv4-mapped ::ffff:0:0/96 (refused outright, never unwrapped), IPv4-compatible ::/96, 64:ff9b::/96 and 64:ff9b:1::/48 (NAT64), 100::/64, fc00::/7, fe80::/10, fec0::/10 and ff00::/8.

**`CurlTransport` options:**
- **Protocols and redirects:** `CURLOPT_PROTOCOLS_STR` and `CURLOPT_REDIR_PROTOCOLS_STR` set to `https`, or `http,https` (fallback: the `CURLPROTO_*` bitmask on libcurl older than 7.85); `CURLOPT_FOLLOWLOCATION` false.
- **No proxy:** `CURLOPT_PROXY` `''` and `CURLOPT_NOPROXY` `*`, so proxy environment variables are ignored.
- **TLS:** `CURLOPT_SSL_VERIFYPEER` true, `CURLOPT_SSL_VERIFYHOST` 2, `CURLOPT_SSLVERSION` `CURL_SSLVERSION_TLSv1_2`.
- **Time limits:** `CURLOPT_CONNECTTIMEOUT_MS` 10 000; `CURLOPT_TIMEOUT_MS` = min(30 000, deadline − now − 2000); `CURLOPT_LOW_SPEED_LIMIT` 1024 with `CURLOPT_LOW_SPEED_TIME` 15.
- **Size caps:** `CURLOPT_ACCEPT_ENCODING` `gzip`. cURL unzips before the write callback, so the callback's byte count is also the decompression-bomb cap. `CURLOPT_WRITEFUNCTION` aborts past `maxBytes` (default 20 MiB). `CURLOPT_MAXFILESIZE_LARGE` = `maxBytes`. `CURLOPT_HEADERFUNCTION` aborts past 64 KiB or 100 header lines.
- **Other:** no cookie engine.
- **Gzip inside the body:** if an adapter unzips a body itself, it uses `gzdecode($data, $maxBytes)`.

**`UserAgent` (D-019):** `NetPLAYER-EPG/<Version::CURRENT> (+<contact_url>; <contact_mailbox>)`, from `config/collector.php` (git-ignored; the repo carries `config/collector.example.php`) and `src/Version.php`. The constructor throws, so no request can ever be sent, if either value is missing, the URL is not `https`, the mailbox fails `FILTER_VALIDATE_EMAIL`, or either uses `example.*`, `.invalid`, `.test` or `localhost`. It is never randomised. Credential headers go alongside it, never instead of it.

**`Redactor` (T5):**
- `url($url, $extraParams)` writes `[redacted]` for query values named `key`, `apikey`, `api_key`, `token`, `access_token`, `client_id`, `clientid`, `secret`, `signature` or `sig` (case-insensitive), plus the register's `redact_params`.
- `headers()` redacts `Authorization`, `Proxy-Authorization`, `Cookie`, `Set-Cookie` and every credential header.
- `text($s)` replaces every known credential value (6 characters or more).
- Every log line, `last_error`, `snapshots.request_url` and snapshot body passes through it.
- `CollectorLog` (`JsonLineLog`) writes redacted JSON lines to `storage/logs/collector-YYYY-MM-DD.log` (file 0600, folder 0700). Logs are kept 365 days (D-024) and purged by #92.

**`PoliteFetcher` order, before each send.** Step 1 is repeated before every redirect hop. Results are named `FetchOutcome` cases.
1. **Switches** (`ProviderSwitch::allows(string $code): bool`, re-read every time, never cached; section 5). Off → `Deferred(switched_off)`.
2. **Breaker.** `sources.paused_until` > now → `Deferred(paused)`.
3. **Source-wide wait.** `source_state.retry_after_until` > now → `Deferred(throttled)`.
4. **robots.txt** (all tiers; D-026: a disallow is never overridden; a tier 1 disallow is also reported). Disallowed → `Refused(robots)`.
5. **Fresh copy.** If `http_cache.max_age_until` > now, or the same redacted URL was fetched within `collector.share_window_seconds` (600), return `NotModified(lastSnapshotId)` without a request. This also shares one reply across many jobs.
6. **Budget.** `TokenBucket::tryTake($sourceId, $nowMs)` false → `Deferred(budget, refillAtMs)`.
7. **Pacing.** `Pacer::waitMs($host, $nowMs)`. If the wait plus the request timeout fits before the deadline, sleep through `Sleeper`; otherwise `Deferred(pacing)`.
8. **Send** with `If-None-Match` / `If-Modified-Since` from `http_cache`, then classify the reply:

| Reply | Outcome and side effects |
|---|---|
| 200 | `Ok(body)`. Store the ETag, Last-Modified and `max-age` (`no-store` = no caching). If the sha256 equals the last one: `Ok(unchanged)`, parse skipped. Breaker reset. |
| 304 | `NotModified(lastSnapshotId)`. Breaker reset. |
| 404 for a future day | `NotPublished`. Not a failure. |
| 429, 503 | `Throttled(seconds)`. `Retry-After` is read as seconds or an HTTP date. With none, use `source_state.throttle_seconds` (900, doubling, reset on success). Budget halved until now + 24 h. Counts as a breaker failure. If the wait is over 86 400 s: pause the provider, write an audit row and raise an alert. |
| other 5xx, timeout, connection error | `Transient(error)`. Counts as a breaker failure. |
| 401, 403, or a challenge page | `Blocked`. Set `sources.is_enabled` = 0, write audit `collector.provider_blocked` (actor `system`), raise an alert. A challenge page is a reply whose type is `text/html` and not in `expectedTypes`, or whose body holds a code-listed marker (`captcha`, `cf-chl`, `are you a robot`, `verify you are human`). |
| 451 | `Legal`. `is_enabled` = 0, `source_state.legal_hold` = 1, audit `collector.provider_legal`, alert. |
| refused by T3 checks | `Refused(reason)`. Permanent. |

- **Back-off:** a random wait between half and all of min(21 600, 60 × 2^attempts) seconds.
- **Breaker:** `consecutive_failures` reaches 5 → `paused_until` = now + `breaker_pause_seconds` (1800 first, doubling up to 86 400) and `breaker_state` `open`. When the pause ends, `half_open` allows one trial job: success closes the breaker and resets the pause; failure reopens it with the doubled pause.
- **Token bucket:** capacity = the register's `daily_budget`, refilling at budget ÷ 86 400 per second. Stored as milli-tokens (`budget_milli`, `budget_refilled_ms`). Capacity and rate are halved while `budget_halved_until` > now.
- **Pacer:** `host_state.next_allowed_ms` = send time + gap × (1 + random 0 to 20%). The gap is the largest of the tier default (1: 1000 ms, 2: 5000, 3: 10 000), the register's `min_gap_ms`, and robots.txt `Crawl-delay`. The code floor is 1000 ms.
- **`RobotsPolicy`** (RFC 9309):
  - Reads `https://<host>/robots.txt` through `SafeHttpClient`, so it goes through the same checks, User-Agent, pacing and budget.
  - At most once per `robots.refresh_seconds` (86 400) per host, with a 512 KiB cap.
  - 2xx → parse. 4xx → allow all. 5xx, timeout, refusal or more than 3 redirects → disallow all until the next read.
  - The group for product token `NetPLAYER-EPG` (case-insensitive) is used, else `*`. The longest matching path wins and Allow wins a tie. `*` and `$` are supported, and percent-encoding is normalised. `Crawl-delay` is honoured.
  - The result is cached in `host_state`.

## 2. Job queue and worker (#31; dead letters #34)
```php
final class JobQueue {
  public function enqueue(JobSpec $spec, int $now): EnqueueResult;                       // Added | AlreadyQueued | Refused(cap)
  public function enqueueRunNow(JobSpec $spec, string $actorLabel, int $now): EnqueueResult; // priority 10, own rate limit, audit row
  /** @param list<int> $sourceIds */
  public function claimNext(array $sourceIds, string $workerId, int $now, int $lockSeconds): ?Job;
  public function complete(Job $job, int $now): void;                                     // running -> done
  public function retryLater(Job $job, int $nextTryAt, string $error, int $now): void;    // running -> queued (failure counted)
  public function defer(Job $job, int $nextTryAt, string $reason, int $now): void;        // running -> queued, attempts - 1 (not a failure)
  public function bury(Job $job, string $error, int $now): int;                           // running -> dead + dead_letters row, one transaction
  public function recoverStale(int $now): int;                                            // expired running jobs -> queued, or dead at max
}
final class DeadLetterRepository { /* listOpen(int $limit, int $afterId): list<DeadLetter>; requeue(int $id, string $by, int $now): int (new job id); discard(int $id, string $by, int $now): void */ }
final class WorkerLock { /* tryAcquire(string $name, string $owner, int $now, int $ttl): bool; renew(...same...): bool; release(string $name, string $owner): void */ }
interface JobHandler { public function handle(Job $job, int $deadlineMs): JobResult; } // JobResult: Done | RetryLater | Defer | Bury
```
- **`JobSpec`:**
  - `kind` is `fetch_day`, `discover` or `gap_scan`.
  - `sourceId`, `?channelId`, `?targetDay` (`YYYY-MM-DD`, the provider's schedule day).
  - `priority`: lower runs first. Planner 100, gap finder 50, run now 10.
  - `payload`: JSON, 8 KiB at most, never a secret.
- **`dedupe_key`:** `kind:source_id:channel_id-or-0:target_day-or--`. If the key already exists, `UPDATE … SET priority = ?, next_try_at = ? WHERE dedupe_key = ? AND priority > ?` makes the open job more urgent.
- **Caps (T6):** refuse when a source already has `collector.max_queued_per_source` (5000) queued jobs. "Run now" allows `collector.run_now_per_hour` (30), counted from `audit_log` action `collector.run_now`. It only queues jobs and obeys the same pacing.
- **Lock (`locks` row `collector.worker`, TTL 90 s):**
  - Acquire with `INSERT`. On a unique clash, `UPDATE … SET owner = ?, expires_at = ? WHERE name = ? AND expires_at < ?` must change exactly 1 row.
  - Renew with `WHERE name = ? AND owner = ?`. 0 rows means the lock is lost: stop at once.
  - Release with `DELETE` by name and owner.
- **Claim:**
  - `SELECT id FROM jobs WHERE status = ? AND next_try_at <= ? AND source_id IN (?, …) ORDER BY priority, next_try_at, id LIMIT ?`, then `UPDATE jobs SET status = ?, attempts = attempts + ?, locked_by = ?, locked_until = ?, updated_at = ? WHERE id = ? AND status = ?`. Exactly 1 row must change, which also guards a second worker on a VPS later.
  - The allowed `sourceIds` are worked out in PHP on each loop: enabled, signed off, not in the file switch, `paused_until` passed (or one `half_open` trial), and `retry_after_until` passed.
  - Jobs of switched-off sources simply stay `queued` and are skipped. This is the "paused" state in FETCH-ETIQUETTE section 7. It needs no schema change and never counts as a failure.

| From | Event | To | Changes |
|---|---|---|---|
| queued | claim | running | attempts + 1, `locked_by`, `locked_until` = now + 70 |
| running | `Ok`, `NotModified`, unchanged, `NotPublished`, discovery done | done | `finished_at`; `dedupe_key`, `locked_*`, `last_error` set to NULL; `fetch_state` updated |
| running | `Transient`, `Throttled`, garbled reply, any uncaught throwable, while attempts < `max_attempts` (8) | queued | `next_try_at` = back-off or Retry-After; `last_error` (redacted, 1000 characters at most) |
| running | `Deferred` (switched off, paused, budget, pacing, own deadline), `Blocked`, `Legal` | queued | attempts − 1; `next_try_at` = when allowed |
| running | attempts reach max; `Refused` (robots, T3, host not listed); removal guard; unknown adapter | dead | `dead_letters` row in the same transaction; `finished_at`; `dedupe_key` NULL |
| running, lock expired (crash) | `recoverStale` | queued, or dead at max | the crashed attempt stays counted, so a poison job ends as a dead letter (T6) |
| dead letter | admin requeue / discard | new job (attempts 0) / closed | `resolved_at`, `resolution`, `resolved_by` |

**`Worker::run(int $startedAtMs): RunReport`:**
1. Sleep a random 0 to 10 s. Deadline = start + `collector.run_seconds` (50; code maximum 55), counted from process start.
2. `tryAcquire`. If the lock is busy, exit 0 quietly.
3. `recoverStale`. `RefreshPlanner::planIfDue()` (every 15 minutes). Queue today's `gap_scan` if it is due (02:00 UTC + random 0 to 30 minutes; deduped per day).
4. While at least 15 s remain: renew the lock, work out the allowed sources, `claimNext`. Stop if no job is found. Otherwise dispatch to the `JobHandler` for the job's kind inside `try { } catch (\Throwable)`, so one bad job never stops the run, and apply its `JobResult`.
5. If at least 5 s remain, run `SnapshotStore::purgeExpired($now, 200)`.
6. Release the lock and write one summary log line.

**`bin/collector.php`:**
- `run` calls `set_time_limit(70)` and is built by `CollectorFactory`.
- `enqueue --source=CODE [--channel=CODE] [--day=YYYY-MM-DD]` queues jobs from the command line.
- `replay --snapshot=ID | --source=CODE --since=YYYY-MM-DD` re-processes stored replies.
- `dead-letters list | requeue ID | discard ID --by=LABEL` manages dead letters.
- `status` prints the current state.
- **Cron** (set up in the cPanel Cron Jobs page; no SSH needed, D-020): `* * * * * /usr/local/bin/php /home/ACCOUNT/netplayer-epg/bin/collector.php run --quiet`. The PHP path differs per host, and nothing secret goes on the line. Hosts that only allow every 5 minutes still work, just more slowly.

**`RefreshPlanner`** (FETCH-ETIQUETTE section 3). It reads `fetch_state` for the window in one query. For each enabled `channel_source_map` row of an allowed source, each day is due when `last_success_at` is older than:

| Day | Refetch after |
|---|---|
| today, tomorrow | 6 h |
| days 2 to 7 | 24 h |
| days 8 to min(`served.ahead_days`, adapter `maxDaysAhead`) | 48 h |
| yesterday | one correction fetch |

A first back-fill (no `fetch_state` row, day 2 or later) gets a random `next_try_at` between 01:00 and 06:00 in the adapter's time zone.

## 3. Snapshots (#32)
```php
final class SnapshotStore {
  public function __construct(DatabaseGateway $db, MilliClock $clock, SettingsRepository $settings, Redactor $red, string $root); // root = storage/snapshots
  public function put(SnapshotContext $ctx, int $httpStatus, ?string $contentType, string $body): Snapshot; // redacts, gzips, indexes
  public function read(int $id): string;              // gzdecode with the size cap; sha256 re-checked; throws SnapshotMissing / SnapshotCorrupt
  public function purgeExpired(int $now, int $limit): int;
}
final class Replayer { public function replay(int $snapshotId): IngestReport; } // adapter parse + validator + GuideWriter, no network
```
- **Location:** the root must be outside `public_html/`. A path with a segment named `public_html` is refused (the same rule as the SQLite driver). Directories are 0700 and files 0600, and a deny-all `storage/.htaccess` is a second layer (T7).
- **File name:** `<source code>/<YYYY>/<MM>/<sha256>.gz`. `storage_path` is stored relative to the root and checked against `^[a-z0-9-]+/\d{4}/\d{2}/[0-9a-f]{64}\.gz$` before any read or delete, which blocks path traversal.
- **Writing:** `Redactor::text` runs on the body first, then sha256 is taken of the redacted body. `gzencode` (level 6) writes into `storage/tmp/`, then `rename()` moves the file in place atomically. If the same file already exists, it is reused; a new row is still written.
- **What is stored:** 200 replies, and non-2xx replies with a body up to 64 KiB (useful when diagnosing a block). A 304 stores nothing: the last snapshot is reused.
- **Index row:** `snapshots` as designed. `request_url` is redacted. `parser_version` and `parsed_at` are set when the reply is parsed. `expires_at` = `fetched_at` + `retention.snapshot_days` (30, D-024) × 86 400. The new `context_json` holds kind, channel code, target day and step name, never a secret.
- **Purge:** takes rows with `expires_at` ≤ now and skips sources whose `source_state.legal_hold` = 1 (FETCH-ETIQUETTE section 8.4). It deletes the row, then deletes the file only if no other row uses that path.
- **Personal data:** snapshots can name presenters (data inventory row 3), which is why they are kept 30 days and are readable only by the server and admins.

## 4. Nightly gap finder (#33)
`GapFinder::scan(int $now): GapReport` runs as job kind `gap_scan`, once per UTC day.
- **Window:** from today minus 7 days (code constant; D-015, D-023) to today plus `served.ahead_days` (14).
- **Finding gaps:** for each active channel with an enabled mapping to an allowed source, read the non-hidden `resolved_airings` overlapping the window (paged per channel). Merge them into covered spans. A gap is any uncovered span of `gaps.min_gap_minutes` (30) or more. An hour with no coverage at all is always a gap.
- **Mapping gaps to days:** each gap is matched to the provider days whose `dayBounds()` contain it. A day is 23 h or 25 h on UK clock-change days.
- **Queuing:** a `fetch_day` job (priority 50) for each mapped source that covers that day. Past days only if `capabilities()->pastDays` ≥ the day's age; future days only up to `maxDaysAhead`. The dedupe key joins any open job. The gap finder never writes airings: the merge rules (D-005) decide which source wins.
- **Caps:** `gaps.max_jobs_per_scan` (500) and the per-source queue cap. Anything over a cap is counted in the report. The counts only (channels, gaps, queued, skipped) go to `audit_log` action `collector.gap_scan` and the log.

## 5. Provider interface (#34), RadioDNS reference provider (#36), off switch
```php
interface Provider {
  public function code(): string;                          // = sources.code = register code
  public function parserVersion(): string;                 // e.g. '2026.12.1'; written to snapshots.parser_version
  public function capabilities(): ProviderCapabilities;    // timeZone, maxDaysAhead, pastDays, expectedTypes, hasDiscovery
  public function dayBounds(string $targetDay): DayBounds; // UTC [startAt, endAt) one schedule day covers
  /** @return list<FetchStep> */ public function planDay(ChannelMapping $map, string $targetDay): array; // pure: no I/O
  public function parseDay(ChannelMapping $map, string $targetDay, FetchedBodies $bodies): ParsedDay;  // pure: no I/O
  /** @return list<FetchStep> */ public function planDiscovery(DiscoveryContext $ctx): array;
  public function parseDiscovery(FetchedBodies $bodies): DiscoveryResult;
}
interface GuideWriter { public function ingestDay(int $sourceId, int $channelId, ParsedDay $day, ?int $snapshotId, int $observedAt): IngestReport; }
```
- **`FetchStep`:** name, url, headers, `credentialHeaders` (credential names, not values), `expectedTypes`, and an optional `maxBytes` no higher than the register cap.
- **`ChannelMapping`:** channel id and code, `source_channel_ref`, and the decoded `options_json`.
- **`ParsedDay`:** coverage `[from, to)` and `list<NormalisedAiring>`. Each airing has `startAt`, `endAt`, `?sourceItemRef`, and `fields` keyed by `FieldCatalog` names.
- **`ProviderRegistry`:** a fixed code-to-class list in code. Jobs carry only source ids (T6).
- **`GuideWriter`** is defined here. M2 step 10 (merge engine, #27) implements it directly or through a thin adapter, so the step-10 builder should be told now. M3 tests use `FakeGuideWriter`.

**Shared work done by `DayFetchHandler`, not by adapters:** fetch each step through `PoliteFetcher`, snapshot it, then run `ParsedDayValidator` (T6):
- end after start, and a duration of 24 h at most;
- start within coverage ± 6 h;
- no overlaps;
- field names known to `FieldCatalog::has()`, and values pass `assertValue()` and `maxLengthOf()`;
- valid UTF-8 (`mb_check_encoding`), with control characters stripped.

Any failure means the reply is garbled: `RetryLater`, and it counts as a breaker failure. Then the **removal guard** runs: if the source had N > 0 airings in the span and the new list has fewer than N × (1 − `collector.max_removal_percent` 50 ÷ 100), the job is buried with `held_for_review`, so a person decides. Only then is `GuideWriter::ingestDay` called.

**Off switch** (FETCH-ETIQUETTE section 7). Either switch stops a provider within seconds. Both are checked before every claim and every request, including between the steps and redirect hops of one job:
1. The admin flag `sources.is_enabled`. The dashboard (#62) writes it, with an audit row.
2. `config/disabled-providers.txt`: one code per line, `*` means all, `#` starts a comment. It is re-read after `clearstatcache()`. If it exists but cannot be read, every provider is off. It works even when the database or admin site is down, and is edited in the host's file manager (no SSH).
3. A missing sign-off in the register also counts as off.

Blocks and 451 replies switch a provider off automatically. Switching it back on needs an admin and a reason (M8); after a block or a legal complaint it also needs the owner's sign-off.

**Machine-readable register:** `docs/sources/register.json`, the twin of the Markdown files. It is checked by `schemas/source-register.schema.json` and by `bin/check-source-register.php` in CI: every `docs/sources/*.md` file needs an entry, and the sign-off fields must match the file's "Sign-off" line. Per provider it holds: `code`, `tier`, `hosts`, `http_hosts`, `auth_hosts`, `min_gap_ms`, `daily_budget`, `max_bytes`, `redact_params`, `signed_off_by`, `signed_off_on` (null = off). The owner signs off by approving the pull request that fills these in. Settings may make a provider slower or smaller, never faster or larger.

**RadioDNS adapter** (`src/Providers/RadioDns/`, code `radioplayer-radiodns`, tier 1):
- **Status:** not signed off and no ClientID yet (#43). It is built and tested on fixtures only, with no live request in M3. Its register entry has `signed_off_on` null and an empty `hosts` list until Radioplayer's host is confirmed.
- **Discovery** (one `discover` job per station):
  1. Build the RadioDNS name from `channels.broadcast_ids_json` per ETSI TS 103 270 (FM: frequency, PI code, country code; DAB: SCIdS, SId, EId, ECC).
  2. Find the station's SPI (programme information) host through a `SpiLocator`. `DnsSpiLocator` looks up the CNAME, then the SRV record `_radiospi._tcp`, through `DnsLookup`. `RegisterSpiLocator` uses a fixed host from the register if Radioplayer's authenticated service needs one.
  3. A host not already in `hosts` → `Bury("host not in register: <host>")`.
  4. Fetch `/radiodns/spi/3.1/SI.xml`. Write each service's id and bearer path to `channel_source_map.options_json` for channels whose bearer matches. Unmatched services are listed in the log and never created as channels (admins curate).
- **Day:** `planDay` gives one Programme Information file per day (`…/<YYYYMMDD>_PI.xml`). The builder takes the exact path and the date basis from ETSI TS 102 818 v3.x and cites the clause in a comment; the default time zone is Europe/London. The ClientID goes as the `Authorization` credential header, only to `auth_hosts`.
- **Parse:**
  - XMLReader/DOM with `LIBXML_NONET` (plus `LIBXML_NO_XXE` when defined). Any `<!DOCTYPE` is refused before parsing, and the size cap applies.
  - Each `programme` becomes one airing. `location/time@time` (ISO 8601 with offset) is converted to UTC, and `@duration` gives the end.
  - Titles come from longName, else mediumName, else shortName; then descriptions; `genre@href` (TV-Anytime ContentCS) gives categories; multimedia gives images; `@id` (crid) or `@shortId` gives `sourceItemRef`.
- **Fixtures** (`tests/fixtures/providers/radiodns/`): hand-written, with made-up stations and presenters (B2.9, B5), never copied from ETSI examples (copyright). Files:
  - SI.xml with one FM and one DAB station;
  - a normal day, 2027-03-28 (BST starts) and 2027-10-31 (BST ends);
  - overlapping programmes and an empty schedule;
  - a DOCTYPE/entity attack and an over-size file;
  - an HTML "are you a robot" page.
  Real recordings come only after #43 and sign-off, with personal names replaced before commit.

## 6. Build plan
Every step must:
- pass PHPUnit, PHPStan level 8, PHPCS and `php -l` on PHP 8.4, 8.5 and 8.6, with at least 80% of changed code covered;
- follow B1 (with php.net and RFC links) and B7;
- use made-up test data only;
- make no network call in tests except the localhost transport test in step 4.

**Retry limit: 3 attempts per step** (an attempt is a build plus an acceptance run). After the third failure, stop, write what failed on the issue and hand back to the Opus planner. Each finished issue gets a Codex review, at most 3 rounds. Only step 1 edits `schema.json` or migrations.

| # | Step (issue) | Tier | Needs | Acceptance tests |
|---|---|---|---|---|
| 1 | Migration 0008 `collector_state` (both engines) + 0009 seeds (#30–#33). New tables: `source_state` (`source_id` PK FK; `breaker_state` key(10) CHECK closed\|open\|half_open; `consecutive_failures`, `breaker_pause_seconds`, `throttle_seconds` int; `budget_milli`, `budget_refilled_ms` big; `retry_after_until`, `budget_halved_until`, `last_success_at`, `last_failure_at` unix?; `legal_hold` bool; `updated_at`), `host_state` (`host` key(253) PK; `next_allowed_ms` big; `robots_status` key(12)? CHECK allow_all\|parsed\|disallow_all; `robots_body` text?; `robots_fetched_at` unix?; `crawl_delay_ms` int?; `updated_at`), `http_cache` (`id`; `source_id` FK; `url_hash` key(64); `request_url` str(2000); `etag` str(500)?; `last_modified` str(100)?; `max_age_until` unix?; `last_snapshot_id` ref?; `last_sha256` key(64)?; `last_fetched_at`; UQ(`source_id`, `url_hash`)), `fetch_state` (`id`; `source_id` FK; `channel_id` FK cascade; `target_day` key(10); `last_attempt_at`, `last_success_at` unix?; `last_outcome` key(20)?; `last_snapshot_id` ref?; UQ(`source_id`, `channel_id`, `target_day`)); plus `snapshots.context_json` json?. Seeds: the `collector.*`, `robots.*` and `gaps.*` settings named above. `schema.json` updated. | Haiku | M2 step 8 | up, verify and round trip on SQLite, MySQL 8.4 and MariaDB 11.4; `check-migrations`; sqlfluff; every seeded setting readable |
| 2 | `register.json`, its schema, `bin/check-source-register.php`, CI job | Haiku | – | the 4 current providers present with `signed_off_on` null; a mismatch with a `.md` file fails; a bad tier or unknown key fails |
| 3 | `MilliClock`, `Sleeper` and fakes, `Version`, `UserAgent`, `Redactor`, `IpPolicy`, `UrlPolicy` | Sonnet | – | first and last address of every refused block refused, neighbours allowed; `::ffff:127.0.0.1`, `::ffff:7f00:1`, `64:ff9b::a9fe:a9fe` refused; IP-literal, `0x7f.1`, user info, `\` and CR/LF refused; placeholder contact refused; fake secrets never survive redaction |
| 4 | `CurlTransport`, `FakeTransport`, `SystemResolver`, `FakeResolver`, `SystemDnsLookup`, `FakeDnsLookup` | Sonnet | 3 | localhost `php -S` only: pinned `CURLOPT_RESOLVE` works with a made-up host name; size cap aborts; gzip bomb (10 MiB of zeros) stops at the cap; header cap; timeout; `HTTPS_PROXY` set in the environment is ignored; unscripted fake URL throws |
| 5 | `SafeHttpClient` | Sonnet | 3, 4 | allowlist; a DNS answer containing one private address refused; redirect to a private IP, another host, `http`, a 4th hop, or a `//host` form refused; credential header dropped across hosts; primary-IP mismatch refused; deadline shortens the timeout |
| 6 | `PoliteFetcher`, `ProviderSwitch`, `RobotsPolicy`, `TokenBucket`, `Pacer`, `CircuitBreaker`, conditional cache | Sonnet | 1, 2, 5 | every reply row in the section 1 table; Retry-After as seconds and as a date; over 24 h pauses; budget halved for 24 h; breaker opens at 5, one half-open trial, pause doubling to 24 h; pacing and jitter through `FakeSleeper` (no real waiting); RFC 9309 cases (longest match, Allow tie, `*`, `$`, 4xx allow, 5xx disallow, Crawl-delay); each switch flipped between two steps stops the second request; 304 reuse; `max-age` honoured |
| 7 | `SnapshotStore`, `Replayer` | Sonnet | 1 | round trip; sha256 check; corrupt and missing file; traversal path refused; `public_html` root refused; modes 0600/0700; expiry from the setting; purge skips legal hold and keeps a shared file; fake secret in URL and body redacted |
| 8 | `JobQueue`, `DeadLetterRepository`, `WorkerLock` | Sonnet | 1 | every transition in the section 2 table on both engines; dedupe and priority bump; cap refusal; lock takeover only after expiry; lost lock detected; stale recovery; `bury` rolls back both rows on failure |
| 9 | `Provider`, value objects, `ProviderRegistry`, `ParsedDayValidator`, `GuideWriter`, `FakeGuideWriter` | Sonnet | M2 step 9 (`FieldCatalog`) | each validation rule; removal guard; `dayBounds` gives 23 h and 25 h on the UK clock-change days |
| 10 | `Worker`, `RefreshPlanner`, job handlers, `CollectorFactory`, `bin/collector.php`, `config/collector.example.php`, cron note | Sonnet | 6, 7, 8, 9 | whole run on fakes: stops claiming with 15 s left; a throwing job retries, then is dead after 8; a second run while locked exits 0; switched-off jobs untouched; planner rhythm; Run now limit and audit row |
| 11 | `GapFinder` | Sonnet | 8, 9, M2 `resolved_airings` | gaps found and queued in the 7-back, 14-ahead window; caps; days on 2027-03-28 and 2027-10-31 correct; nothing queued beyond `maxDaysAhead` |
| 12 | RadioDNS adapter and fixtures | Sonnet | 9 | every fixture; UTC across clock changes; DOCTYPE refused; an SPI host not in the register is buried; ClientID never in a snapshot or log |
| 13 | End to end and docs sweep | Haiku | 10–12, M2 step 10 | queued job to `resolved_airings` on SQLite with fixtures and no network; replay gives the same `content_hash`; HANDOFF, FETCH-ETIQUETTE and the `docs/sources/` files point here |

**Running steps in parallel:**
- Start together: 1, 2, 3 and 9 (no files in common).
- After 1: 7 and 8 together.
- 4 after 3; 5 after 4; 6 after 1, 2 and 5.
- 11 and 12 together after 8 and 9.
- 10 after 6, 7, 8 and 9.
- 13 last.

## Open questions for the owner
1. **How should alert emails leave the server?** D-026 says blocks and pauses are reported on the dashboard and by email to the role mailbox, but not how the email is sent.
   - (a) **The hosting account's own mail system** (PHP's built-in `mail()` function). **Recommended.** No new outside company receives anything and there is no new password to protect. Effect: messages may land in spam more often, and if the host's mail breaks we may not notice.
   - (b) **A transactional email service** (a company that sends email for apps). Effect: delivery is more reliable, but it adds a company to `docs/DATA-INVENTORY.md`, a login to `docs/SECRETS.md`, and possibly a monthly cost.

   Either way M3 is not held up: every block and pause is written to `audit_log` and shown on the dashboard (#62), and the email sender is a small later step.

Existing owner actions that stop live fetching (not new questions): the role mailbox and web page for the User-Agent (D-019, #20; the collector refuses to send anything until they are set), the ClientID (#43), and source sign-offs (#19).

## Plan closing line
_Steps 1 to 13 landed (commits `e5561c3` to `c404e3b`, then Codex fixes `8f5a448`, `59cc44d`, `ff824e2`). The open question above was answered by D-027 (alert emails go through an email-sending service); the sender itself is a later step. Follow-ups #100 to #103 are tracked as issues._
