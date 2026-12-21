<?php
/**
 * Proves PoliteFetcher on every engine: every reply row of the design's section 1 table, switches, robots.txt, budget,
 * pacing, the breaker and the conditional-request cache (docs/COLLECTOR-DESIGN.md section 1, step 6).
 *
 * Fakes only: FakeTransport, FakeResolver, FakeMilliClock and FakeSleeper, so there is no network and no real waiting.
 * A subclass supplies an empty database for one engine. Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Collector\CacheEntry;
use NetPlayerEpg\Collector\CircuitBreaker;
use NetPlayerEpg\Collector\FetchOutcome;
use NetPlayerEpg\Collector\FetchStep;
use NetPlayerEpg\Collector\HostPolicy;
use NetPlayerEpg\Collector\HttpCache;
use NetPlayerEpg\Collector\OutcomeKind;
use NetPlayerEpg\Collector\Pacer;
use NetPlayerEpg\Collector\PoliteFetcher;
use NetPlayerEpg\Collector\ProviderIncidents;
use NetPlayerEpg\Collector\ProviderRef;
use NetPlayerEpg\Collector\ProviderSwitch;
use NetPlayerEpg\Collector\Redactor;
use NetPlayerEpg\Collector\RobotsPolicy;
use NetPlayerEpg\Collector\SafeHttpClient;
use NetPlayerEpg\Collector\Sleeper;
use NetPlayerEpg\Collector\SourceStateStore;
use NetPlayerEpg\Collector\SourceThrottle;
use NetPlayerEpg\Collector\TokenBucket;
use NetPlayerEpg\Collector\TransportFailed;
use NetPlayerEpg\Collector\UserAgent;
use NetPlayerEpg\Tests\Collector\Support\ArrayCredentialSource;
use NetPlayerEpg\Tests\Collector\Support\CollectorDbTestCase;
use NetPlayerEpg\Tests\Collector\Support\FakeReply;
use NetPlayerEpg\Tests\Collector\Support\FakeResolver;
use NetPlayerEpg\Tests\Collector\Support\FakeSleeper;
use NetPlayerEpg\Tests\Collector\Support\FakeTransport;
use NetPlayerEpg\Tests\Collector\Support\RecordingAlertSink;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Shared tests. Abstract, so PHPUnit does not run it directly.
 */
abstract class PoliteFetcherContractTest extends CollectorDbTestCase
{
    /**
     * The made-up provider host.
     */
    private const HOST = 'feed.test.invalid';

    /**
     * A made-up public address for the host.
     */
    private const IP = '93.184.216.34';

    /**
     * The address the tests fetch.
     */
    private const DATA = 'https://feed.test.invalid/guide/day1';

    /**
     * The robots.txt address of the host.
     */
    private const ROBOTS = 'https://feed.test.invalid/robots.txt';

    /**
     * @var int The test provider's `sources.id`.
     */
    private int $sourceId = 0;

    /**
     * @var FakeTransport The fake network.
     */
    private FakeTransport $transport;

    /**
     * @var FakeSleeper The fake sleeper.
     */
    private FakeSleeper $sleeper;

    /**
     * @var RecordingAlertSink Alerts raised.
     */
    private RecordingAlertSink $alerts;

    /**
     * @var PoliteFetcher The fetcher under test.
     */
    private PoliteFetcher $fetcher;

    /**
     * @var ProviderRef The test provider.
     */
    private ProviderRef $provider;

    /**
     * @var CircuitBreaker The breaker (for assertions).
     */
    private CircuitBreaker $breaker;

    /**
     * @var HttpCache The cache (for assertions).
     */
    private HttpCache $cache;

    /**
     * @var RobotsPolicy The robots store (for set-up and assertions).
     */
    private RobotsPolicy $robots;

    /**
     * @var SourceStateStore State rows.
     */
    private SourceStateStore $state;

    /**
     * Builds the provider and the fetcher, and stores an "allow all" robots.txt so most tests need no robots request.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->sourceId = $this->makeSource('prov-a');
        $this->build();
        $this->robots->recordReply(self::HOST, 404, '', self::NOW);
    }

    /**
     * Builds every part afresh.
     *
     * @param int $tier The provider's tier.
     * @param int $minGapMs The provider's own minimum gap.
     * @param int $budget The provider's daily budget.
     * @param list<string> $signedOff Codes the register shows as signed off.
     * @param array<string,list<string>> $dns The fake DNS answers.
     * @param Sleeper|null $sleeper A different sleeper, or null for the plain fake.
     * @param int $requestTimeoutMs The policy's transfer limit.
     */
    private function build(int $tier = 2, int $minGapMs = 0, int $budget = 1000, array $signedOff = ['prov-a'], array $dns = [], ?Sleeper $sleeper = null, int $requestTimeoutMs = 30000): void
    {
        // The fakes.
        $this->transport = new FakeTransport($this->clock);
        $this->sleeper = new FakeSleeper($this->clock);
        $this->alerts = new RecordingAlertSink();
        // Default DNS: the one host on a public address.
        if ($dns === []) {
            $dns = [self::HOST => [self::IP]];
        }
        // The real parts over the fakes.
        $redactor = new Redactor();
        $client = new SafeHttpClient(
            $this->transport,
            new FakeResolver($dns),
            $this->clock,
            new UserAgent('https://guide-team.org/bot', 'epg@guide-team.org', '9.9.9'),
            $redactor,
            new ArrayCredentialSource([])
        );
        $this->state = new SourceStateStore($this->gateway, $this->clock);
        $bucket = new TokenBucket($this->gateway, $this->state);
        $this->breaker = new CircuitBreaker($this->gateway, $this->state, $this->clock);
        $this->cache = new HttpCache($this->gateway);
        $this->robots = new RobotsPolicy($this->gateway, $this->settings, $this->clock);
        $this->provider = new ProviderRef(
            $this->sourceId,
            'prov-a',
            $tier,
            new HostPolicy([self::HOST], [], [], 1048576, 5000, $requestTimeoutMs, 3, ['apikey']),
            $minGapMs,
            $budget
        );
        $used = $this->sleeper;
        if ($sleeper !== null) {
            $used = $sleeper;
        }
        $this->fetcher = new PoliteFetcher(
            $client,
            $this->clock,
            $used,
            $redactor,
            $this->settings,
            new ProviderSwitch($this->gateway, $this->folder . DIRECTORY_SEPARATOR . 'disabled-providers.txt', $signedOff),
            $this->breaker,
            new SourceThrottle($this->state, $bucket),
            $bucket,
            new Pacer($this->gateway, $this->clock, new Randomizer(new Mt19937(5))),
            $this->robots,
            $this->cache,
            new ProviderIncidents($this->gateway, $this->clock, $this->alerts)
        );
    }

    /**
     * @param int $status HTTP status.
     * @param array<string,list<string>> $headers Lower-case headers.
     * @param string $body Body text.
     * @param int $durationMs Pretend transfer time.
     * @return FakeReply A scripted reply that used the checked address.
     */
    private function reply(int $status = 200, array $headers = [], string $body = '<guide/>', int $durationMs = 0): FakeReply
    {
        // Every reply says it used the pinned address, as a real transfer would.
        return new FakeReply($status, $headers, $body, self::IP, $durationMs);
    }

    /**
     * @param string $body Body text.
     * @param array<string,list<string>> $headers Extra headers.
     * @return FakeReply A 200 XML reply.
     */
    private function ok(string $body = '<guide/>', array $headers = []): FakeReply
    {
        // XML unless the test says otherwise.
        return $this->reply(200, array_merge(['content-type' => ['application/xml']], $headers), $body);
    }

    /**
     * @return int A deadline ten minutes away.
     */
    private function deadline(): int
    {
        return $this->clock->nowMs() + 600000;
    }

    /**
     * @param bool $futureDay Whether a 404 is normal.
     * @param string $url The address.
     * @return FetchOutcome The outcome of one fetch.
     * @phpstan-impure Each call really fetches (the clock, the database and the fake network all change).
     */
    private function fetch(bool $futureDay = false, string $url = self::DATA): FetchOutcome
    {
        return $this->fetcher->fetch($this->provider, new FetchStep('day', $url, [], [], ['application/xml']), $this->deadline(), $futureDay);
    }

    /**
     * @param string $url The address (secrets hidden).
     * @return CacheEntry|null The cache record.
     * @phpstan-impure The database changes between calls.
     */
    private function entry(string $url): ?CacheEntry
    {
        return $this->cache->find($this->sourceId, $url);
    }

    /**
     * @return list<int> The waits the fake sleeper was asked for so far.
     * @phpstan-impure The list grows between calls.
     */
    private function slept(): array
    {
        return $this->sleeper->calls;
    }

    /**
     * @param int $sec Unix seconds to move the fake clock forward to (never backwards).
     */
    private function advanceToSec(int $sec): void
    {
        // Move on by the gap, if any.
        $this->clock->advanceMs(max(0, $sec * 1000 - $this->clock->nowMs()));
    }

    /**
     * @return int Number of requests sent so far.
     */
    private function sent(): int
    {
        return count($this->transport->requests);
    }

    /**
     * @param string $column A `source_state` column.
     * @return int|float|string|null Its value.
     */
    private function stateValue(string $column): int|float|string|null
    {
        // The column name comes from the test, the id is bound.
        return $this->gateway->fetchValue('SELECT `' . $column . '` FROM `source_state` WHERE `source_id` = ?', [$this->sourceId]);
    }

    /**
     * @param string $column A `sources` column.
     * @return int|float|string|null Its value.
     */
    private function sourceValue(string $column): int|float|string|null
    {
        // The column name comes from the test, the id is bound.
        return $this->gateway->fetchValue('SELECT `' . $column . '` FROM `sources` WHERE `id` = ?', [$this->sourceId]);
    }

    /**
     * @return list<string> The audit action names, oldest first.
     */
    private function auditActions(): array
    {
        $actions = [];
        foreach ($this->gateway->fetchAll('SELECT `action` FROM `audit_log` ORDER BY `id`') as $row) {
            $actions[] = (string) $row['action'];
        }
        return $actions;
    }

    /**
     * @param string $url The address (secrets hidden) the snapshot belongs to.
     * @return int The new snapshot id, recorded in the cache as the saved copy.
     */
    private function saveSnapshot(string $url = self::DATA): int
    {
        // A snapshot row, as SnapshotStore would write one.
        $id = $this->gateway->insert('snapshots', [
            'source_id' => $this->sourceId,
            'request_url' => $url,
            'http_status' => 200,
            'content_type' => 'application/xml',
            'sha256' => hash('sha256', 'x' . $this->clock->nowMs()),
            'bytes_raw' => 4,
            'bytes_gz' => 24,
            'storage_path' => 'prov-a/2026/12/' . hash('sha256', 'x' . $this->clock->nowMs()) . '.gz',
            'fetched_at' => $this->clock->now(),
            'expires_at' => $this->clock->now() + 86400,
        ]);
        // Whoever saves the snapshot records it in the cache.
        $this->cache->recordSnapshot($this->sourceId, $url, $id);
        return $id;
    }

    // ---- 200 ----------------------------------------------------------------------------------------------------

    /** A 200 gives the body, stores the validators, closes the breaker and sends our User-Agent. */
    public function testOk(): void
    {
        $this->transport->script(self::DATA, $this->ok('<guide>1</guide>', ['etag' => ['"v1"']]));
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Ok, $outcome->kind);
        self::assertSame('<guide>1</guide>', $outcome->body);
        self::assertFalse($outcome->unchanged);
        self::assertNull($outcome->snapshotId);
        self::assertSame(200, $outcome->status);
        self::assertSame('application/xml', $outcome->contentType);
        self::assertSame(1, $this->sent());
        self::assertStringStartsWith('NetPLAYER-EPG/9.9.9 (', $this->transport->requests[0]->headers['User-Agent']);
        self::assertArrayNotHasKey('If-None-Match', $this->transport->requests[0]->headers);
        $entry = $this->cache->find($this->sourceId, self::DATA);
        self::assertNotNull($entry);
        self::assertSame('"v1"', $entry->etag);
        self::assertSame(hash('sha256', '<guide>1</guide>'), $entry->lastSha256);
        self::assertSame('closed', $this->breaker->peek($this->sourceId, self::NOW)->state);
        self::assertSame(self::NOW, (int) $this->stateValue('last_success_at'));
    }

    /** A 301 followed inside the client is reported so the source file can be updated. */
    public function testPermanentRedirectIsReported(): void
    {
        $this->transport->script(self::DATA, $this->reply(301, ['location' => ['https://feed.test.invalid/guide/new']]));
        $this->transport->script('https://feed.test.invalid/guide/new', $this->ok());
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Ok, $outcome->kind);
        self::assertSame('https://feed.test.invalid/guide/new', $outcome->permanentRedirectTo);
        self::assertSame(2, $this->sent());
    }

    /** Secrets are hidden in everything stored or returned, though the request itself carries them. */
    public function testSecretsNeverStored(): void
    {
        $url = 'https://feed.test.invalid/guide/day1?apikey=SUPERSECRET123&d=1';
        $this->transport->script($url, $this->ok());
        $outcome = $this->fetch(false, $url);
        self::assertSame(OutcomeKind::Ok, $outcome->kind);
        self::assertSame($url, $this->transport->requests[0]->url);
        self::assertNotNull($outcome->finalUrl);
        self::assertStringNotContainsString('SUPERSECRET123', $outcome->finalUrl);
        $stored = (string) $this->gateway->fetchValue('SELECT `request_url` FROM `http_cache`');
        self::assertStringContainsString('[redacted]', $stored);
        self::assertStringNotContainsString('SUPERSECRET123', $stored);
    }

    // ---- 304, caching and conditional requests --------------------------------------------------------------------

    /** With a saved copy the next request asks "has it changed?", and a 304 reuses the copy. */
    public function testConditionalRequestAnd304(): void
    {
        $this->transport->script(self::DATA, $this->ok('<guide>1</guide>', ['etag' => ['"v1"'], 'last-modified' => ['Mon, 21 Dec 2026 00:00:00 GMT']]));
        $this->fetch();
        $snapshot = $this->saveSnapshot();
        // Past the share window (600 s), so a request is needed.
        $this->clock->advanceMs(700000);
        $this->transport->script(self::DATA, $this->reply(304, ['etag' => ['"v2"']]));
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::NotModified, $outcome->kind);
        self::assertSame($snapshot, $outcome->snapshotId);
        self::assertSame(304, $outcome->status);
        self::assertSame(2, $this->sent());
        $headers = $this->transport->requests[1]->headers;
        self::assertSame('"v1"', $headers['If-None-Match']);
        self::assertSame('Mon, 21 Dec 2026 00:00:00 GMT', $headers['If-Modified-Since']);
        // The cache moved on: a new ETag was taken, the check time is new, the snapshot is kept.
        $entry = $this->cache->find($this->sourceId, self::DATA);
        self::assertNotNull($entry);
        self::assertSame('"v2"', $entry->etag);
        self::assertSame($snapshot, $entry->lastSnapshotId);
        self::assertSame($this->clock->now(), $entry->lastFetchedAt);
        self::assertSame(0, (int) $this->stateValue('consecutive_failures'));
    }

    /** A 304 we did not ask for (nothing saved to reuse) is a fault, not a "not modified". */
    public function testUnexpected304(): void
    {
        $this->transport->script(self::DATA, $this->reply(304));
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Transient, $outcome->kind);
        self::assertSame('unexpected_304', $outcome->reason);
        self::assertSame(1, (int) $this->stateValue('consecutive_failures'));
    }

    /** A 200 with the same body as the saved one is "unchanged", so parsing can be skipped. */
    public function testUnchangedBody(): void
    {
        $this->transport->script(self::DATA, $this->ok('<guide>same</guide>', ['etag' => ['"v1"']]));
        $this->fetch();
        $snapshot = $this->saveSnapshot();
        $this->clock->advanceMs(700000);
        $this->transport->script(self::DATA, $this->ok('<guide>same</guide>', ['etag' => ['"v1"']]));
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Ok, $outcome->kind);
        self::assertTrue($outcome->unchanged);
        self::assertSame($snapshot, $outcome->snapshotId);
        self::assertSame('<guide>same</guide>', $outcome->body);
    }

    /** A changed body has no saved copy until one is recorded, so nothing is "reused" in between. */
    public function testChangedBodyHasNoSnapshotYet(): void
    {
        $this->transport->script(self::DATA, $this->ok('<guide>1</guide>', ['etag' => ['"v1"']]));
        $this->fetch();
        $this->saveSnapshot();
        $this->clock->advanceMs(700000);
        $this->transport->script(self::DATA, $this->ok('<guide>2</guide>', ['etag' => ['"v2"']]));
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Ok, $outcome->kind);
        self::assertFalse($outcome->unchanged);
        self::assertNull($outcome->snapshotId);
        // The new body was never saved, so the next request is a plain one, not conditional, and is never "fresh".
        $this->clock->advanceMs(700000);
        $this->transport->script(self::DATA, $this->ok('<guide>2</guide>', ['etag' => ['"v2"']]));
        $next = $this->fetch();
        self::assertSame(OutcomeKind::Ok, $next->kind);
        self::assertArrayNotHasKey('If-None-Match', $this->transport->requests[2]->headers);
        self::assertFalse($next->unchanged);
    }

    /** The same address fetched a moment ago is shared: no new request. */
    public function testShareWindowReusesSavedCopy(): void
    {
        $this->transport->script(self::DATA, $this->ok());
        $this->fetch();
        $snapshot = $this->saveSnapshot();
        $this->clock->advanceMs(599000);
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::NotModified, $outcome->kind);
        self::assertSame('fresh', $outcome->reason);
        self::assertSame($snapshot, $outcome->snapshotId);
        self::assertSame(1, $this->sent());
        // Just past the window a request is made again.
        $this->clock->advanceMs(2000);
        $this->transport->script(self::DATA, $this->reply(304));
        self::assertSame(OutcomeKind::NotModified, $this->fetch()->kind);
        self::assertSame(2, $this->sent());
    }

    /** Without a saved copy there is nothing to share, so every fetch is a real request. */
    public function testNoSavedCopyMeansNoSharing(): void
    {
        $this->transport->script(self::DATA, $this->ok(), $this->ok());
        $this->fetch();
        $this->fetch();
        self::assertSame(2, $this->sent());
    }

    /** max-age is honoured past the share window, and a request is made once it ends. */
    public function testMaxAgeHonoured(): void
    {
        $this->transport->script(self::DATA, $this->ok('<guide/>', ['cache-control' => ['public, max-age=3600'], 'etag' => ['"v1"']]));
        $this->fetch();
        $start = $this->clock->now();
        $this->saveSnapshot();
        // 700 s later (past the 600 s share window) it is still fresh by max-age.
        $this->advanceToSec($start + 700);
        self::assertSame('fresh', $this->fetch()->reason);
        $this->advanceToSec($start + 3599);
        self::assertSame('fresh', $this->fetch()->reason);
        self::assertSame(1, $this->sent());
        // Once it ends, a conditional request goes out.
        $this->advanceToSec($start + 3600);
        $this->transport->script(self::DATA, $this->reply(304));
        self::assertSame('not_modified', $this->fetch()->reason);
        self::assertSame(2, $this->sent());
    }

    /** no-store keeps nothing; no-cache keeps the validators but is never "fresh". */
    public function testNoStoreAndNoCache(): void
    {
        $this->transport->script(self::DATA, $this->ok('<guide/>', ['cache-control' => ['no-store']]));
        $this->fetch();
        self::assertNull($this->cache->find($this->sourceId, self::DATA));
        $this->transport->script(self::DATA, $this->ok('<guide/>', ['cache-control' => ['no-cache, max-age=3600'], 'etag' => ['"v1"']]));
        $this->fetch();
        $entry = $this->entry(self::DATA);
        self::assertNotNull($entry);
        self::assertNull($entry->maxAgeUntil);
        self::assertSame('"v1"', $entry->etag);
    }

    /** The caller cannot set If-* headers: they come from the cache only. */
    public function testCallerConditionalHeadersDropped(): void
    {
        $this->transport->script(self::DATA, $this->ok());
        $step = new FetchStep('day', self::DATA, ['Accept' => 'application/xml', 'if-none-match' => 'bogus', 'If-Modified-Since' => 'bogus']);
        $this->fetcher->fetch($this->provider, $step, $this->deadline());
        $names = array_map('strtolower', array_keys($this->transport->requests[0]->headers));
        self::assertContains('accept', $names);
        self::assertNotContains('if-none-match', $names);
        self::assertNotContains('if-modified-since', $names);
    }

    // ---- 404, other 4xx and 5xx ------------------------------------------------------------------------------------

    /** 404 for a day not yet published is normal; for anything else it is a permanent "not there". */
    public function test404(): void
    {
        $this->transport->script(self::DATA, $this->reply(404), $this->reply(404));
        $future = $this->fetch(true);
        self::assertSame(OutcomeKind::NotPublished, $future->kind);
        self::assertSame(0, (int) $this->stateValue('consecutive_failures'));
        $past = $this->fetch(false);
        self::assertSame(OutcomeKind::Refused, $past->kind);
        self::assertSame('http_404', $past->reason);
        self::assertSame(0, (int) $this->stateValue('consecutive_failures'));
    }

    /** A 404 for a future day counts as a healthy answer: it closes the breaker. */
    public function test404ClosesBreaker(): void
    {
        $this->transport->script(self::DATA, $this->reply(500), $this->reply(404));
        $this->fetch();
        self::assertSame(1, (int) $this->stateValue('consecutive_failures'));
        $this->fetch(true);
        self::assertSame(0, (int) $this->stateValue('consecutive_failures'));
    }

    /** A 5xx, a timeout and an odd status are retried and count against the provider; 410 and a size cap are final. */
    public function testFailureKinds(): void
    {
        $this->transport->script(
            self::DATA,
            $this->reply(500),
            new FakeReply(200, [], '', self::IP, 0, false, new TransportFailed(TransportFailed::TIMEOUT, true, 'slow')),
            $this->reply(204),
            $this->reply(408)
        );
        $first = $this->fetch();
        self::assertSame(OutcomeKind::Transient, $first->kind);
        self::assertSame('http_500', $first->reason);
        $second = $this->fetch();
        self::assertSame(OutcomeKind::Transient, $second->kind);
        self::assertSame('timeout', $second->reason);
        self::assertSame('unexpected_status_204', $this->fetch()->reason);
        self::assertSame('http_408', $this->fetch()->reason);
        self::assertSame(4, (int) $this->stateValue('consecutive_failures'));
        // Permanent outcomes do not touch the breaker.
        $this->transport->script(
            self::DATA,
            $this->reply(410),
            new FakeReply(200, [], '', self::IP, 0, false, new TransportFailed(TransportFailed::SIZE_CAP, false, 'big'))
        );
        $gone = $this->fetch();
        self::assertSame(OutcomeKind::Refused, $gone->kind);
        self::assertSame('http_410', $gone->reason);
        $big = $this->fetch();
        self::assertSame(OutcomeKind::Refused, $big->kind);
        self::assertSame('size_cap', $big->reason);
        self::assertSame(4, (int) $this->stateValue('consecutive_failures'));
    }

    // ---- 429 and 503 -------------------------------------------------------------------------------------------------

    /** Retry-After in seconds: wait exactly that, hold the whole provider, halve the budget, count a failure. */
    public function testThrottleWithRetryAfterSeconds(): void
    {
        $this->transport->script(self::DATA, $this->reply(429, ['retry-after' => ['120']]));
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Throttled, $outcome->kind);
        self::assertSame((self::NOW + 120) * 1000, $outcome->retryAtMs);
        self::assertSame(429, $outcome->status);
        self::assertSame(self::NOW + 86400, (int) $this->stateValue('budget_halved_until'));
        self::assertSame(1, (int) $this->stateValue('consecutive_failures'));
        // The provider is held: nothing is sent until the wait ends.
        $again = $this->fetch();
        self::assertSame(OutcomeKind::Deferred, $again->kind);
        self::assertSame('throttled', $again->reason);
        self::assertSame((self::NOW + 120) * 1000, $again->retryAtMs);
        self::assertSame(1, $this->sent());
        // One second early is still held; at the end it goes.
        $this->advanceToSec(self::NOW + 119);
        self::assertSame('throttled', $this->fetch()->reason);
        $this->advanceToSec(self::NOW + 120);
        $this->transport->script(self::DATA, $this->ok());
        self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
    }

    /** Retry-After as an HTTP date. */
    public function testThrottleWithRetryAfterDate(): void
    {
        $date = gmdate('D, d M Y H:i:s', self::NOW + 300) . ' GMT';
        $this->transport->script(self::DATA, $this->reply(503, ['retry-after' => [$date]]));
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Throttled, $outcome->kind);
        self::assertSame('http_503', $outcome->reason);
        self::assertSame((self::NOW + 300) * 1000, $outcome->retryAtMs);
    }

    /** A date in the past, or junk, means no header: the escalating default is used. */
    public function testThrottleWithUnusableRetryAfter(): void
    {
        $this->transport->script(self::DATA, $this->reply(429, ['retry-after' => ['soon']]));
        $outcome = $this->fetch();
        self::assertSame((self::NOW + 900) * 1000, $outcome->retryAtMs);
    }

    /** Without Retry-After the wait is 15 minutes and doubles each time; a good reply resets it. */
    public function testThrottleDefaultDoublesAndResets(): void
    {
        $waits = [900, 1800, 3600];
        foreach ($waits as $wait) {
            $this->transport->script(self::DATA, $this->reply(429));
            $outcome = $this->fetch();
            self::assertSame(OutcomeKind::Throttled, $outcome->kind);
            self::assertSame(($this->clock->now() + $wait) * 1000, $outcome->retryAtMs);
            $this->advanceToSec($this->clock->now() + $wait + 1);
        }
        $this->transport->script(self::DATA, $this->ok());
        self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
        $this->transport->script(self::DATA, $this->reply(429));
        $reset = $this->fetch();
        self::assertSame(($this->clock->now() + 900) * 1000, $reset->retryAtMs);
    }

    /** A wait of more than 24 hours pauses the provider, writes an audit row and raises an alert. */
    public function testThrottleOverTwentyFourHours(): void
    {
        $this->transport->script(self::DATA, $this->reply(429, ['retry-after' => ['100000']]));
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Throttled, $outcome->kind);
        self::assertSame((self::NOW + 100000) * 1000, $outcome->retryAtMs);
        self::assertSame(self::NOW + 100000, (int) $this->sourceValue('paused_until'));
        self::assertSame(['collector.provider_paused'], $this->auditActions());
        self::assertSame('provider_paused', $this->alerts->alerts[0]['kind']);
        // The pause is checked before the wait, so the answer is "paused".
        $next = $this->fetch();
        self::assertSame('paused', $next->reason);
        self::assertSame((self::NOW + 100000) * 1000, $next->retryAtMs);
        self::assertSame(1, $this->sent());
    }

    /** Exactly 24 hours is allowed without a pause. */
    public function testThrottleExactlyOneDayIsNotAPause(): void
    {
        $this->transport->script(self::DATA, $this->reply(429, ['retry-after' => ['86400']]));
        $this->fetch();
        self::assertNull($this->sourceValue('paused_until'));
        self::assertSame([], $this->auditActions());
    }

    // ---- 401, 403, challenge pages and 451 -----------------------------------------------------------------------

    /** 401 and 403 switch the provider off at once, with an audit row and an alert, and nothing more is sent. */
    public function testBlocked(): void
    {
        foreach ([401, 403] as $status) {
            $this->gateway->update('sources', ['is_enabled' => true], ['id' => $this->sourceId]);
            $this->transport->script(self::DATA, $this->reply($status));
            $outcome = $this->fetch();
            self::assertSame(OutcomeKind::Blocked, $outcome->kind);
            self::assertSame('http_' . $status, $outcome->reason);
            self::assertSame(0, (int) $this->sourceValue('is_enabled'));
            $sent = $this->sent();
            $held = $this->fetch();
            self::assertSame('switched_off', $held->reason);
            self::assertSame($sent, $this->sent());
        }
        self::assertSame(['collector.provider_blocked', 'collector.provider_blocked'], $this->auditActions());
        self::assertSame('provider_blocked', $this->alerts->alerts[0]['kind']);
        // A block is not a breaker failure.
        self::assertSame(0, (int) $this->stateValue('consecutive_failures'));
    }

    /** A 200 HTML page where data was expected, or one with a marker phrase, is a block. */
    public function testChallengePage(): void
    {
        $this->transport->script(self::DATA, $this->reply(200, ['content-type' => ['text/html']], '<html>Welcome</html>'));
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Blocked, $outcome->kind);
        self::assertSame('challenge_page', $outcome->reason);
        self::assertSame(0, (int) $this->sourceValue('is_enabled'));
        self::assertNull($this->cache->find($this->sourceId, self::DATA));
        $this->gateway->update('sources', ['is_enabled' => true], ['id' => $this->sourceId]);
        $this->transport->script(self::DATA, $this->reply(200, ['content-type' => ['application/octet-stream']], 'Please verify you are human'));
        self::assertSame('challenge_page', $this->fetch()->reason);
    }

    /** Data that merely contains such words, in its expected type, is data. */
    public function testMarkerWordsInRealDataAreFine(): void
    {
        $this->transport->script(self::DATA, $this->ok('<d>A film: are you a robot? captcha</d>'));
        self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
        self::assertSame(1, (int) $this->sourceValue('is_enabled'));
    }

    /** 451 switches the provider off, sets the legal hold, writes an audit row and raises an alert. */
    public function testLegal(): void
    {
        $this->transport->script(self::DATA, $this->reply(451));
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Legal, $outcome->kind);
        self::assertSame(0, (int) $this->sourceValue('is_enabled'));
        self::assertSame(1, (int) $this->stateValue('legal_hold'));
        self::assertSame(['collector.provider_legal'], $this->auditActions());
        self::assertSame('provider_legal', $this->alerts->alerts[0]['kind']);
        // Turning the admin flag back on is not enough.
        $this->gateway->update('sources', ['is_enabled' => true], ['id' => $this->sourceId]);
        self::assertSame('switched_off', $this->fetch()->reason);
        self::assertSame(1, $this->sent());
    }

    // ---- circuit breaker ----------------------------------------------------------------------------------------

    /** Five failures open the breaker, nothing is sent while it is open, one trial goes after 30 minutes. */
    public function testBreakerThroughTheFetcher(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->transport->script(self::DATA, $this->reply(500));
            self::assertSame(OutcomeKind::Transient, $this->fetch()->kind);
        }
        self::assertSame('open', $this->breaker->peek($this->sourceId, $this->clock->now())->state);
        $until = (int) $this->sourceValue('paused_until');
        self::assertSame($this->clock->now() + 1800, $until);
        // Open: deferred with the end of the pause, and no request.
        $sent = $this->sent();
        $held = $this->fetch();
        self::assertSame('paused', $held->reason);
        self::assertSame($until * 1000, $held->retryAtMs);
        self::assertSame($sent, $this->sent());
        // The pause ends: one trial goes. It fails, so the pause doubles.
        $this->advanceToSec($until);
        $this->transport->script(self::DATA, $this->reply(500));
        self::assertSame(OutcomeKind::Transient, $this->fetch()->kind);
        self::assertSame($sent + 1, $this->sent());
        self::assertSame(3600, (int) $this->stateValue('breaker_pause_seconds'));
        self::assertSame($this->clock->now() + 3600, (int) $this->sourceValue('paused_until'));
        self::assertSame('paused', $this->fetch()->reason);
        // The next trial works: the breaker closes and everything is back to normal.
        $this->advanceToSec((int) $this->sourceValue('paused_until'));
        $this->transport->script(self::DATA, $this->ok());
        self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
        self::assertSame('closed', $this->breaker->peek($this->sourceId, $this->clock->now())->state);
        self::assertSame(1800, (int) $this->stateValue('breaker_pause_seconds'));
        self::assertNull($this->sourceValue('paused_until'));
    }

    // ---- refusals by our own rules --------------------------------------------------------------------------------

    /** A host not on the list, or a bad address, is refused before anything is sent and never touches the breaker. */
    public function testRefusedByOwnRules(): void
    {
        $other = $this->fetch(false, 'https://elsewhere.test.invalid/x');
        self::assertSame(OutcomeKind::Refused, $other->kind);
        self::assertSame('host_not_allowed', $other->reason);
        $scheme = $this->fetch(false, 'ftp://feed.test.invalid/x');
        self::assertSame('scheme', $scheme->reason);
        self::assertSame(0, $this->sent());
        self::assertSame(0, (int) $this->stateValue('consecutive_failures'));
    }

    /** A host name that resolves to a private address is refused (T3) and does not count against the provider. */
    public function testPrivateAddressRefused(): void
    {
        $this->build(2, 0, 1000, ['prov-a'], [self::HOST => ['10.0.0.1']]);
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Refused, $outcome->kind);
        self::assertSame('private_address', $outcome->reason);
        self::assertSame(0, $this->sent());
        self::assertSame(0, (int) $this->stateValue('consecutive_failures'));
    }

    // ---- pacing ---------------------------------------------------------------------------------------------------

    /** Back-to-back requests to one host wait the tier gap plus 0 to 20 percent, through the fake sleeper. */
    public function testPacingUsesTierGap(): void
    {
        $this->transport->script(self::DATA, $this->ok(), $this->ok());
        $this->fetch();
        self::assertSame([], $this->slept());
        $this->fetch();
        $slept = $this->slept();
        self::assertCount(1, $slept);
        self::assertGreaterThanOrEqual(5000, $slept[0]);
        self::assertLessThanOrEqual(6000, $slept[0]);
    }

    /** The provider's own gap and robots.txt Crawl-delay raise the gap; the larger one wins. */
    public function testPacingUsesRegisterAndCrawlDelay(): void
    {
        $this->build(2, 20000);
        $this->transport->script(self::DATA, $this->ok(), $this->ok());
        $this->fetch();
        $this->fetch();
        self::assertGreaterThanOrEqual(20000, $this->sleeper->calls[0]);
        self::assertLessThanOrEqual(24000, $this->sleeper->calls[0]);
        // Crawl-delay 30 s is longer still. The next wait is still the old 20 s gap; the one after it uses the new delay.
        $this->robots->recordReply(self::HOST, 200, "User-agent: *\nCrawl-delay: 30\n", $this->clock->now());
        $this->transport->script(self::DATA, $this->ok(), $this->ok());
        $this->fetch();
        $this->fetch();
        self::assertGreaterThanOrEqual(30000, $this->sleeper->calls[2]);
        self::assertLessThanOrEqual(36000, $this->sleeper->calls[2]);
    }

    /** Time already spent in a slow reply counts towards the gap. */
    public function testPacingCountsFromTheEndOfTheReply(): void
    {
        $this->transport->script(self::DATA, $this->reply(200, ['content-type' => ['application/xml']], '<g/>', 3000), $this->ok());
        $this->fetch();
        $this->fetch();
        // The gap starts when the reply ends, so the whole gap is still waited.
        self::assertGreaterThanOrEqual(5000, $this->sleeper->calls[0]);
        self::assertLessThanOrEqual(6000, $this->sleeper->calls[0]);
    }

    /** If the gap plus the transfer limit would pass the deadline, nothing is sent and the budget is given back. */
    public function testPacingDeferredNearDeadline(): void
    {
        $this->build(2, 0, 5);
        $this->transport->script(self::DATA, $this->ok());
        $this->fetch();
        $level = (int) $this->stateValue('budget_milli');
        self::assertSame(4000, $level);
        $outcome = $this->fetcher->fetch($this->provider, new FetchStep('day', self::DATA), $this->clock->nowMs() + 5000);
        self::assertSame(OutcomeKind::Deferred, $outcome->kind);
        self::assertSame('pacing', $outcome->reason);
        self::assertNotNull($outcome->retryAtMs);
        self::assertGreaterThanOrEqual($this->clock->nowMs() + 5000, $outcome->retryAtMs);
        self::assertSame([], $this->sleeper->calls);
        self::assertSame(1, $this->sent());
        self::assertSame($level, (int) $this->stateValue('budget_milli'));
    }

    /** With no room for even a short transfer after the reserve, nothing is sent and the budget is given back. */
    public function testDeferredWhenDeadlineTooClose(): void
    {
        $this->build(2, 0, 5, ['prov-a'], [], null, 1000);
        $outcome = $this->fetcher->fetch($this->provider, new FetchStep('day', self::DATA), $this->clock->nowMs() + 1500);
        self::assertSame(OutcomeKind::Deferred, $outcome->kind);
        self::assertSame('deadline', $outcome->reason);
        self::assertSame(0, $this->sent());
        self::assertSame(5000, (int) $this->stateValue('budget_milli'));
    }

    // ---- budget ---------------------------------------------------------------------------------------------------

    /** When the budget is spent the fetch is deferred with the time it refills; waiting is not a failure. */
    public function testBudgetExhausted(): void
    {
        $this->build(2, 0, 3);
        $this->transport->script(self::DATA, $this->ok(), $this->ok(), $this->ok());
        for ($i = 0; $i < 3; $i++) {
            self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
        }
        $nowMs = $this->clock->nowMs();
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Deferred, $outcome->kind);
        self::assertSame('budget', $outcome->reason);
        self::assertNotNull($outcome->retryAtMs);
        // 3 a day is one request per 28 800 seconds, less the few seconds already earned.
        self::assertGreaterThan($nowMs + 28_700_000, $outcome->retryAtMs);
        self::assertLessThanOrEqual($nowMs + 28_800_000, $outcome->retryAtMs);
        self::assertSame(3, $this->sent());
        self::assertSame(0, (int) $this->stateValue('consecutive_failures'));
    }

    /** A throttle halves the budget for 24 hours, so fewer requests fit. */
    public function testBudgetHalvedAfterThrottle(): void
    {
        $this->build(2, 0, 4);
        $this->transport->script(self::DATA, $this->reply(429, ['retry-after' => ['1']]));
        $this->fetch();
        $this->advanceToSec($this->clock->now() + 10);
        // Capacity is now 2 (not 4), so two more requests fit and the third is deferred. Without the halving it would be three.
        $this->transport->script(self::DATA, $this->ok(), $this->ok());
        self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
        self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
        self::assertSame('budget', $this->fetch()->reason);
    }

    // ---- robots.txt -------------------------------------------------------------------------------------------------

    /**
     * Forgets what was stored about the host's robots.txt, so the fetcher has to read it.
     */
    private function forgetRobots(): void
    {
        $this->gateway->delete('host_state', ['host' => self::HOST]);
    }

    /** The first fetch reads robots.txt first, through the same budget and pacing, then the data. */
    public function testRobotsReadFirstThroughBudgetAndPacing(): void
    {
        $this->forgetRobots();
        $this->build(2, 0, 3);
        $this->transport->script(self::ROBOTS, $this->reply(404));
        $this->transport->script(self::DATA, $this->ok(), $this->ok());
        self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
        self::assertSame([self::ROBOTS, self::DATA], [$this->transport->requests[0]->url, $this->transport->requests[1]->url]);
        self::assertStringStartsWith('NetPLAYER-EPG/', $this->transport->requests[0]->headers['User-Agent']);
        // The data request waited its gap after the robots request.
        self::assertCount(1, $this->sleeper->calls);
        self::assertGreaterThanOrEqual(5000, $this->sleeper->calls[0]);
        // Two tokens used (robots and data): one is left.
        self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
        self::assertSame('budget', $this->fetch()->reason);
    }

    /** A robots.txt that forbids the address means it is never fetched, and the file is not re-read each time. */
    public function testRobotsDisallow(): void
    {
        $this->forgetRobots();
        $this->transport->script(self::ROBOTS, $this->reply(200, [], "User-agent: *\nDisallow: /guide\n"));
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Refused, $outcome->kind);
        self::assertSame('robots', $outcome->reason);
        self::assertSame(1, $this->sent());
        // Asked again: same answer from the stored copy, nothing sent.
        self::assertSame('robots', $this->fetch()->reason);
        self::assertSame(1, $this->sent());
        // Tier 2 raises no alert; the refusal is for the dead-letter list.
        self::assertSame([], $this->alerts->alerts);
    }

    /** A tier 1 official API's disallow is also reported to the owner. */
    public function testRobotsDisallowTierOneIsReported(): void
    {
        $this->build(1);
        $this->forgetRobots();
        $this->transport->script(self::ROBOTS, $this->reply(200, [], "User-agent: NetPLAYER-EPG\nDisallow: /\n"));
        self::assertSame('robots', $this->fetch()->reason);
        self::assertSame(['collector.robots_disallowed'], $this->auditActions());
        self::assertSame('robots_disallowed', $this->alerts->alerts[0]['kind']);
    }

    /** A more specific Allow still lets an address through, and the query counts as part of the path. */
    public function testRobotsAllowOverrideAndQuery(): void
    {
        $this->forgetRobots();
        $this->transport->script(self::ROBOTS, $this->reply(200, [], "User-agent: *\nDisallow: /guide\nAllow: /guide/day1\n"));
        $this->transport->script(self::DATA, $this->ok());
        self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
        $this->transport->script('https://feed.test.invalid/guide/day2', $this->ok());
        self::assertSame('robots', $this->fetch(false, 'https://feed.test.invalid/guide/day2')->reason);
        $this->robots->recordReply(self::HOST, 200, "User-agent: *\nDisallow: /*?token=\n", $this->clock->now());
        $this->transport->script('https://feed.test.invalid/g?x=1', $this->ok());
        self::assertSame(OutcomeKind::Ok, $this->fetch(false, 'https://feed.test.invalid/g?x=1')->kind);
        self::assertSame('robots', $this->fetch(false, 'https://feed.test.invalid/g?token=1')->reason);
    }

    /** A robots.txt that cannot be read means "disallow all for now": deferred, retried after ten minutes. */
    public function testRobotsUnavailableThenRecovers(): void
    {
        $this->forgetRobots();
        $this->transport->script(self::ROBOTS, $this->reply(503));
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Deferred, $outcome->kind);
        self::assertSame('robots_unavailable', $outcome->reason);
        self::assertSame($this->clock->nowMs() + 600000, $outcome->retryAtMs);
        self::assertSame('disallow_all', $this->robots->status(self::HOST));
        self::assertSame(1, $this->sent());
        // Before ten minutes: nothing is sent.
        $this->clock->advanceMs(599000);
        self::assertSame('robots_unavailable', $this->fetch()->reason);
        self::assertSame(1, $this->sent());
        // After: it is read again, and now there is none, so the data goes.
        $this->clock->advanceMs(2000);
        $this->transport->script(self::ROBOTS, $this->reply(404));
        $this->transport->script(self::DATA, $this->ok());
        self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
    }

    /** A timeout reading robots.txt is the same as a 5xx. */
    public function testRobotsTimeout(): void
    {
        $this->forgetRobots();
        $this->transport->script(self::ROBOTS, new FakeReply(200, [], '', self::IP, 0, false, new TransportFailed(TransportFailed::TIMEOUT, true, 'slow')));
        self::assertSame('robots_unavailable', $this->fetch()->reason);
        self::assertSame('disallow_all', $this->robots->status(self::HOST));
        // A failure reading robots.txt is not a failure of the provider's data.
        self::assertSame(0, (int) $this->stateValue('consecutive_failures'));
    }

    /** robots.txt is read at most once a day. */
    public function testRobotsRefreshOncePerDay(): void
    {
        $this->forgetRobots();
        $this->transport->script(self::ROBOTS, $this->reply(404), $this->reply(404));
        $this->transport->script(self::DATA, $this->ok(), $this->ok(), $this->ok());
        $this->fetch();
        $start = $this->clock->now();
        $this->advanceToSec($start + 86399 - 10);
        $this->fetch();
        self::assertSame(1, $this->countRobotsRequests());
        $this->advanceToSec($start + 86400);
        $this->fetch();
        self::assertSame(2, $this->countRobotsRequests());
    }

    /**
     * @return int How many requests so far were for robots.txt.
     */
    private function countRobotsRequests(): int
    {
        $count = 0;
        foreach ($this->transport->requests as $request) {
            if ($request->url === self::ROBOTS) {
                $count++;
            }
        }
        return $count;
    }

    // ---- switches ---------------------------------------------------------------------------------------------------

    /** The admin switch, flipped between two fetches, stops the second request. */
    public function testAdminSwitchBetweenFetches(): void
    {
        $this->transport->script(self::DATA, $this->ok(), $this->ok());
        self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
        $this->gateway->update('sources', ['is_enabled' => false], ['id' => $this->sourceId]);
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Deferred, $outcome->kind);
        self::assertSame('switched_off', $outcome->reason);
        self::assertSame(1, $this->sent());
    }

    /** The file switch, flipped between two fetches, stops the second request, and "*" stops all. */
    public function testFileSwitchBetweenFetches(): void
    {
        $path = $this->folder . DIRECTORY_SEPARATOR . 'disabled-providers.txt';
        $this->transport->script(self::DATA, $this->ok(), $this->ok(), $this->ok());
        self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
        file_put_contents($path, "prov-a\n");
        self::assertSame('switched_off', $this->fetch()->reason);
        file_put_contents($path, "# off for now\n");
        self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
        file_put_contents($path, "*\n");
        self::assertSame('switched_off', $this->fetch()->reason);
        self::assertSame(2, $this->sent());
    }

    /** A provider that is not signed off is never asked. */
    public function testNotSignedOff(): void
    {
        $this->build(2, 0, 1000, []);
        $outcome = $this->fetch();
        self::assertSame('switched_off', $outcome->reason);
        self::assertSame(0, $this->sent());
    }

    /** A legal hold stops requests even if the admin flag is on. */
    public function testLegalHoldStops(): void
    {
        $this->state->update($this->sourceId, ['legal_hold' => true]);
        self::assertSame('switched_off', $this->fetch()->reason);
        self::assertSame(0, $this->sent());
    }

    /** A switch flipped while the fetcher is waiting out the gap stops the request, and the budget is given back. */
    public function testSwitchFlippedWhileWaiting(): void
    {
        $gateway = $this->gateway;
        $sourceId = $this->sourceId;
        $clock = $this->clock;
        $flipper = new class ($clock, $gateway, $sourceId) implements Sleeper {
            /**
             * @param \NetPlayerEpg\Tests\Collector\Support\FakeMilliClock $clock The fake clock.
             * @param \NetPlayerEpg\Database\DatabaseGateway $gateway The database.
             * @param int $sourceId The provider.
             */
            public function __construct(
                private readonly \NetPlayerEpg\Tests\Collector\Support\FakeMilliClock $clock,
                private readonly \NetPlayerEpg\Database\DatabaseGateway $gateway,
                private readonly int $sourceId
            ) {
            }

            /**
             * @param int $ms Milliseconds to "wait".
             */
            public function sleepMs(int $ms): void
            {
                // Time passes, and an admin switches the provider off meanwhile.
                $this->clock->advanceMs($ms);
                $this->gateway->update('sources', ['is_enabled' => false], ['id' => $this->sourceId]);
            }
        };
        $this->build(2, 0, 5, ['prov-a'], [], $flipper);
        $this->transport->script(self::DATA, $this->ok(), $this->ok());
        self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
        $level = (int) $this->stateValue('budget_milli');
        $outcome = $this->fetch();
        self::assertSame('switched_off', $outcome->reason);
        self::assertSame(1, $this->sent());
        self::assertSame($level, (int) $this->stateValue('budget_milli'));
    }

    // ---- cache key, redirect hops (Codex review findings 1 to 3) ----------------------------------------------------

    /** Two addresses that differ only in a hidden secret value are two cache records: one never reuses the other's copy. */
    public function testCacheKeySeparatesAddressesThatDifferOnlyInASecret(): void
    {
        $urlA = 'https://feed.test.invalid/guide/day1?apikey=station-a&d=1';
        $urlB = 'https://feed.test.invalid/guide/day1?apikey=station-b&d=1';
        $this->transport->script($urlA, $this->ok('<guide>A</guide>'));
        $this->transport->script($urlB, $this->ok('<guide>B</guide>'));
        $first = $this->fetch(false, $urlA);
        self::assertSame('<guide>A</guide>', $first->body);
        // A saved copy exists for station A, and it is still inside the sharing window.
        $snapshotA = $this->saveSnapshot($urlA);
        $second = $this->fetch(false, $urlB);
        self::assertSame(OutcomeKind::Ok, $second->kind);
        self::assertSame('<guide>B</guide>', $second->body);
        self::assertSame(2, $this->sent());
        self::assertSame(2, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `http_cache`'));
        // The same address again still finds its own record.
        $again = $this->cache->find($this->sourceId, $urlA);
        self::assertNotNull($again);
        self::assertSame($snapshotA, $again->lastSnapshotId);
        // No secret value reaches the cache or the audit trail.
        $dump = json_encode([
            $this->gateway->fetchAll('SELECT * FROM `http_cache`'),
            $this->gateway->fetchAll('SELECT * FROM `audit_log`'),
        ]);
        self::assertIsString($dump);
        self::assertStringNotContainsString('station-a', $dump);
        self::assertStringNotContainsString('station-b', $dump);
        self::assertStringContainsString('[redacted]', $dump);
    }

    /** A redirect from an allowed path to a path robots.txt forbids is refused, and the forbidden path is never requested. */
    public function testRedirectToRobotsDisallowedPathIsRefused(): void
    {
        $this->robots->recordReply(self::HOST, 200, "User-agent: *\nDisallow: /private\n", $this->clock->now());
        $this->transport->script(self::DATA, $this->reply(302, ['location' => ['https://feed.test.invalid/private/guide']]));
        $this->transport->script('https://feed.test.invalid/private/guide', $this->ok());
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Refused, $outcome->kind);
        self::assertSame('robots', $outcome->reason);
        self::assertSame(1, $this->sent());
        self::assertSame(self::DATA, $this->transport->requests[0]->url);
    }

    /** A redirect to an allowed path is still followed. */
    public function testRedirectToAllowedPathIsFollowed(): void
    {
        $this->robots->recordReply(self::HOST, 200, "User-agent: *\nDisallow: /private\n", $this->clock->now());
        $this->transport->script(self::DATA, $this->reply(302, ['location' => ['/guide/day1-moved']]));
        $this->transport->script('https://feed.test.invalid/guide/day1-moved', $this->ok('<guide>moved</guide>'));
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Ok, $outcome->kind);
        self::assertSame('<guide>moved</guide>', $outcome->body);
        self::assertSame(2, $this->sent());
    }

    /** A redirect to a host that is not on the provider's list is refused with nothing sent to it. */
    public function testRedirectToUnlistedHostIsRefused(): void
    {
        $this->transport->script(self::DATA, $this->reply(302, ['location' => ['https://other.test.invalid/guide']]));
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Refused, $outcome->kind);
        self::assertSame('host_not_allowed', $outcome->reason);
        self::assertSame(1, $this->sent());
    }

    /** More redirects than the limit of three are refused, as before. */
    public function testTooManyRedirectsStillRefused(): void
    {
        $this->transport->script(self::DATA, $this->reply(302, ['location' => ['/r1']]));
        $this->transport->script('https://feed.test.invalid/r1', $this->reply(302, ['location' => ['/r2']]));
        $this->transport->script('https://feed.test.invalid/r2', $this->reply(302, ['location' => ['/r3']]));
        $this->transport->script('https://feed.test.invalid/r3', $this->reply(302, ['location' => ['/r4']]));
        $this->transport->script('https://feed.test.invalid/r4', $this->ok());
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Refused, $outcome->kind);
        self::assertSame('too_many_redirects', $outcome->reason);
        self::assertSame(4, $this->sent());
    }

    /** A provider switched off while the first hop is in flight gets no further request. */
    public function testSwitchedOffBetweenRedirectHopsStopsTheChain(): void
    {
        $path = $this->folder . DIRECTORY_SEPARATOR . 'disabled-providers.txt';
        $this->transport->script(self::DATA, $this->reply(302, ['location' => ['/guide/next']]));
        $this->transport->script('https://feed.test.invalid/guide/next', $this->ok());
        $this->transport->onSend = static function () use ($path): void {
            file_put_contents($path, "prov-a\n");
        };
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Deferred, $outcome->kind);
        self::assertSame('switched_off', $outcome->reason);
        self::assertSame(1, $this->sent());
    }

    /** Every redirect hop takes a budget token and waits the provider's gap like any other request. */
    public function testRedirectHopsAreBudgetedAndPaced(): void
    {
        $this->build(2, 2000, 2);
        $this->transport->script(self::DATA, $this->reply(302, ['location' => ['/guide/next']]));
        $this->transport->script('https://feed.test.invalid/guide/next', $this->ok());
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Ok, $outcome->kind);
        // The second hop waited out the gap after the first.
        self::assertCount(1, $this->sleeper->calls);
        self::assertGreaterThanOrEqual(2000, $this->sleeper->calls[0]);
        // Both tokens are used, so another request has none.
        self::assertSame('budget', $this->fetch()->reason);
    }

    /** With the budget gone after the first hop, the redirect is not followed. */
    public function testBudgetStopsRedirectChain(): void
    {
        $this->build(2, 0, 1);
        $this->transport->script(self::DATA, $this->reply(302, ['location' => ['/guide/next']]));
        $this->transport->script('https://feed.test.invalid/guide/next', $this->ok());
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Deferred, $outcome->kind);
        self::assertSame('budget', $outcome->reason);
        self::assertSame(1, $this->sent());
    }

    /** A provider switched off while the first robots.txt request is in flight gets no redirect request. */
    public function testSwitchedOffWhileRobotsRedirectIsInFlight(): void
    {
        $this->forgetRobots();
        $path = $this->folder . DIRECTORY_SEPARATOR . 'disabled-providers.txt';
        $this->transport->script(self::ROBOTS, $this->reply(302, ['location' => ['/robots2.txt']]));
        $this->transport->script('https://feed.test.invalid/robots2.txt', $this->reply(404));
        $this->transport->onSend = static function () use ($path): void {
            file_put_contents($path, "prov-a\n");
        };
        $outcome = $this->fetch();
        self::assertSame(OutcomeKind::Deferred, $outcome->kind);
        self::assertSame('switched_off', $outcome->reason);
        self::assertSame(1, $this->sent());
    }

    /** Every robots.txt redirect hop takes a budget token and waits the provider's gap. */
    public function testRobotsRedirectHopsAreBudgetedAndPaced(): void
    {
        $this->forgetRobots();
        $this->build(2, 2000, 3);
        $this->transport->script(self::ROBOTS, $this->reply(302, ['location' => ['/robots2.txt']]));
        $this->transport->script('https://feed.test.invalid/robots2.txt', $this->reply(404));
        $this->transport->script(self::DATA, $this->ok());
        self::assertSame(OutcomeKind::Ok, $this->fetch()->kind);
        // The redirect hop and the data request each waited out the gap.
        self::assertCount(2, $this->sleeper->calls);
        self::assertGreaterThanOrEqual(2000, $this->sleeper->calls[0]);
        // Three tokens used (robots, its redirect, data): none left.
        self::assertSame('budget', $this->fetch()->reason);
    }

    /** With the budget gone after the first robots.txt request, the redirect is not followed and nothing is stored. */
    public function testBudgetStopsRobotsRedirect(): void
    {
        $this->forgetRobots();
        $this->build(2, 0, 1);
        $this->transport->script(self::ROBOTS, $this->reply(302, ['location' => ['/robots2.txt']]));
        $this->transport->script('https://feed.test.invalid/robots2.txt', $this->reply(404));
        $outcome = $this->fetch();
        self::assertSame('budget', $outcome->reason);
        self::assertSame(1, $this->sent());
    }

    /** A robots.txt redirect that leaves the host list is a failed read: disallow-all, nothing sent there. */
    public function testRobotsRedirectToUnlistedHostIsDisallowAll(): void
    {
        $this->forgetRobots();
        $this->transport->script(self::ROBOTS, $this->reply(302, ['location' => ['https://elsewhere.test.invalid/robots.txt']]));
        $outcome = $this->fetch();
        self::assertSame('robots_unavailable', $outcome->reason);
        self::assertSame('disallow_all', $this->robots->status(self::HOST));
        self::assertSame(1, $this->sent());
    }

    /** More than three robots.txt redirects is a failed read. */
    public function testRobotsTooManyRedirectsIsDisallowAll(): void
    {
        $this->forgetRobots();
        $this->build(2, 0, 20);
        $this->transport->script(self::ROBOTS, $this->reply(302, ['location' => ['/r1']]));
        $this->transport->script('https://feed.test.invalid/r1', $this->reply(302, ['location' => ['/r2']]));
        $this->transport->script('https://feed.test.invalid/r2', $this->reply(302, ['location' => ['/r3']]));
        $this->transport->script('https://feed.test.invalid/r3', $this->reply(302, ['location' => ['/r4']]));
        $this->transport->script('https://feed.test.invalid/r4', $this->reply(404));
        self::assertSame('robots_unavailable', $this->fetch()->reason);
        self::assertSame('disallow_all', $this->robots->status(self::HOST));
        self::assertSame(4, $this->sent());
    }
}
