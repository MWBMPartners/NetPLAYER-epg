<?php
/**
 * Proves the collector's database-backed parts on every engine: TokenBucket, Pacer, CircuitBreaker, SourceThrottle,
 * RobotsPolicy, HttpCache, ProviderSwitch and ProviderIncidents (docs/COLLECTOR-DESIGN.md section 1, step 6).
 *
 * A subclass supplies an empty database for one engine (SqliteEngineTrait or MysqliEngineTrait). Made-up data only (B5).
 * PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Collector\CircuitBreaker;
use NetPlayerEpg\Collector\HostPolicy;
use NetPlayerEpg\Collector\HttpCache;
use NetPlayerEpg\Collector\Pacer;
use NetPlayerEpg\Collector\ProviderIncidents;
use NetPlayerEpg\Collector\ProviderRef;
use NetPlayerEpg\Collector\ProviderSwitch;
use NetPlayerEpg\Collector\RobotsPolicy;
use NetPlayerEpg\Collector\SourceStateStore;
use NetPlayerEpg\Collector\SourceThrottle;
use NetPlayerEpg\Collector\TokenBucket;
use NetPlayerEpg\Tests\Collector\Support\CollectorDbTestCase;
use NetPlayerEpg\Tests\Collector\Support\RecordingAlertSink;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Shared tests. Abstract, so PHPUnit does not run it directly.
 */
abstract class CollectorStateContractTest extends CollectorDbTestCase
{
    /**
     * @var int The `sources.id` of the test provider.
     */
    private int $sourceId = 0;

    /**
     * @var SourceStateStore State rows.
     */
    private SourceStateStore $state;

    /**
     * @var TokenBucket The bucket under test.
     */
    private TokenBucket $bucket;

    /**
     * Adds a provider and builds the shared parts.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->sourceId = $this->makeSource('prov-a');
        $this->state = new SourceStateStore($this->gateway, $this->clock);
        $this->bucket = new TokenBucket($this->gateway, $this->state);
    }

    /**
     * @return CircuitBreaker A breaker over the shared parts.
     */
    private function breaker(): CircuitBreaker
    {
        return new CircuitBreaker($this->gateway, $this->state, $this->clock);
    }

    /**
     * @return RobotsPolicy A robots policy over the shared parts.
     */
    private function robots(): RobotsPolicy
    {
        return new RobotsPolicy($this->gateway, $this->settings, $this->clock);
    }

    /**
     * @param string $column A `source_state` column.
     * @return int|float|string|null Its value for the test provider.
     */
    private function stateValue(string $column): int|float|string|null
    {
        // The column name comes from the test itself, never from outside; the id is bound.
        return $this->gateway->fetchValue('SELECT `' . $column . '` FROM `source_state` WHERE `source_id` = ?', [$this->sourceId]);
    }

    /**
     * @param string $column A `sources` column.
     * @return int|float|string|null Its value for the test provider.
     */
    private function sourceValue(string $column): int|float|string|null
    {
        // The column name comes from the test itself, never from outside; the id is bound.
        return $this->gateway->fetchValue('SELECT `' . $column . '` FROM `sources` WHERE `id` = ?', [$this->sourceId]);
    }

    /**
     * @param string $sql A query with no values in it that returns one value.
     * @return int|float|string|null The value.
     */
    private function value(string $sql): int|float|string|null
    {
        return $this->gateway->fetchValue($sql);
    }

    // ---- TokenBucket --------------------------------------------------------------------------------------------

    /** A new bucket starts full, spends one per request, and says when the next one is available. */
    public function testBucketStartsFullAndRunsOut(): void
    {
        $now = $this->clock->nowMs();
        for ($i = 0; $i < 3; $i++) {
            self::assertTrue($this->bucket->tryTake($this->sourceId, 3, $now)->taken);
        }
        $refused = $this->bucket->tryTake($this->sourceId, 3, $now);
        self::assertFalse($refused->taken);
        // 3 a day: one request every 28 800 seconds.
        self::assertSame($now + 28_800_000, $refused->refillAtMs);
        // A refused take changes nothing: asking again gives the same answer.
        self::assertSame($now + 28_800_000, $this->bucket->tryTake($this->sourceId, 3, $now)->refillAtMs);
    }

    /** The bucket refills at budget / 86 400 per second and never above its capacity. */
    public function testBucketRefills(): void
    {
        $now = $this->clock->nowMs();
        for ($i = 0; $i < 3; $i++) {
            $this->bucket->tryTake($this->sourceId, 3, $now);
        }
        self::assertFalse($this->bucket->tryTake($this->sourceId, 3, $now + 28_799_999)->taken);
        self::assertTrue($this->bucket->tryTake($this->sourceId, 3, $now + 28_800_000)->taken);
        // A very long idle time fills it to capacity only: three takes work, a fourth does not.
        $later = $now + 10 * 86_400_000;
        for ($i = 0; $i < 3; $i++) {
            self::assertTrue($this->bucket->tryTake($this->sourceId, 3, $later)->taken);
        }
        self::assertFalse($this->bucket->tryTake($this->sourceId, 3, $later)->taken);
    }

    /** Many small calls still earn the fractions between them. */
    public function testBucketKeepsFractions(): void
    {
        $now = $this->clock->nowMs();
        // Budget 10 a day: drain it, then call every 100 ms for 10 seconds.
        for ($i = 0; $i < 10; $i++) {
            $this->bucket->tryTake($this->sourceId, 10, $now);
        }
        for ($i = 1; $i <= 100; $i++) {
            $this->bucket->tryTake($this->sourceId, 10, $now + $i * 100);
        }
        // 10 000 ms x 10 / 86 400 = 1.157 milli-tokens, so one whole milli-token must have been earned.
        self::assertSame(1, (int) $this->stateValue('budget_milli'));
    }

    /** Halving cuts capacity and rate for 24 hours, then ends. */
    public function testBucketHalving(): void
    {
        $now = $this->clock->nowMs();
        $nowSec = intdiv($now, 1000);
        self::assertSame(10, $this->bucket->effectiveBudget($this->sourceId, 10, $now));
        $this->bucket->halveUntil($this->sourceId, $nowSec + 86400);
        self::assertSame(5, $this->bucket->effectiveBudget($this->sourceId, 10, $now));
        // A full bucket is clamped to the halved capacity: five takes, not ten.
        for ($i = 0; $i < 5; $i++) {
            self::assertTrue($this->bucket->tryTake($this->sourceId, 10, $now)->taken);
        }
        self::assertFalse($this->bucket->tryTake($this->sourceId, 10, $now)->taken);
        // A shorter halving never shortens the existing one.
        $this->bucket->halveUntil($this->sourceId, $nowSec + 10);
        self::assertSame($nowSec + 86400, (int) $this->stateValue('budget_halved_until'));
        // After 24 hours the full budget is back.
        self::assertSame(10, $this->bucket->effectiveBudget($this->sourceId, 10, $now + 86_400_000));
        // A budget of 1 halves to 1, not 0.
        $this->bucket->halveUntil($this->sourceId, $nowSec + 90000);
        self::assertSame(1, $this->bucket->effectiveBudget($this->sourceId, 1, $now));
    }

    /** A refund gives one back, but never above the capacity. */
    public function testBucketRefund(): void
    {
        $now = $this->clock->nowMs();
        $this->bucket->tryTake($this->sourceId, 2, $now);
        $this->bucket->tryTake($this->sourceId, 2, $now);
        self::assertFalse($this->bucket->tryTake($this->sourceId, 2, $now)->taken);
        $this->bucket->refund($this->sourceId, 2, $now);
        self::assertTrue($this->bucket->tryTake($this->sourceId, 2, $now)->taken);
        self::assertFalse($this->bucket->tryTake($this->sourceId, 2, $now)->taken);
        // Refund twice on an empty bucket and once more than capacity: still capped at two.
        $this->bucket->refund($this->sourceId, 2, $now);
        $this->bucket->refund($this->sourceId, 2, $now);
        $this->bucket->refund($this->sourceId, 2, $now);
        self::assertTrue($this->bucket->tryTake($this->sourceId, 2, $now)->taken);
        self::assertTrue($this->bucket->tryTake($this->sourceId, 2, $now)->taken);
        self::assertFalse($this->bucket->tryTake($this->sourceId, 2, $now)->taken);
    }

    // ---- Pacer --------------------------------------------------------------------------------------------------

    /** The gap is the largest of tier, register, Crawl-delay and the 1 second floor. */
    public function testPacerGap(): void
    {
        self::assertSame(1000, Pacer::gapMs(1, 0, 0));
        self::assertSame(1000, Pacer::gapMs(1, 200, 0));
        self::assertSame(5000, Pacer::gapMs(2, 0, 0));
        self::assertSame(10000, Pacer::gapMs(3, 0, 0));
        self::assertSame(20000, Pacer::gapMs(2, 20000, 0));
        self::assertSame(30000, Pacer::gapMs(3, 20000, 30000));
        // An unknown tier gets the slowest default.
        self::assertSame(10000, Pacer::gapMs(9, 0, 0));
    }

    /** A host never seen has no wait; after a request the wait is the gap plus 0 to 20 percent. */
    public function testPacerWaitsAndJitters(): void
    {
        $pacer = new Pacer($this->gateway, $this->clock, new Randomizer(new Mt19937(11)));
        $now = $this->clock->nowMs();
        self::assertSame(0, $pacer->waitMs('feed.test.invalid', $now));
        $seen = [];
        for ($i = 0; $i < 40; $i++) {
            $pacer->mark('feed.test.invalid', 5000, $now);
            $wait = $pacer->waitMs('feed.test.invalid', $now);
            self::assertGreaterThanOrEqual(5000, $wait);
            self::assertLessThanOrEqual(6000, $wait);
            $seen[$wait] = true;
        }
        // The jitter really varies.
        self::assertGreaterThan(3, count($seen));
        // Time passing shortens the wait, and it ends.
        self::assertSame(0, $pacer->waitMs('feed.test.invalid', $now + 7000));
        // A different host is not held back.
        self::assertSame(0, $pacer->waitMs('other.test.invalid', $now));
    }

    /** Marking a host leaves what was stored about its robots.txt alone. */
    public function testPacerKeepsRobotsColumns(): void
    {
        $this->robots()->recordReply('feed.test.invalid', 200, "User-agent: *\nCrawl-delay: 3\n", self::NOW);
        $pacer = new Pacer($this->gateway, $this->clock, new Randomizer(new Mt19937(1)));
        $pacer->mark('feed.test.invalid', 1000, $this->clock->nowMs());
        self::assertSame('parsed', $this->robots()->status('feed.test.invalid'));
        self::assertSame(3000, $this->robots()->crawlDelayMs('feed.test.invalid'));
    }

    // ---- CircuitBreaker -----------------------------------------------------------------------------------------

    /** Four failures leave it closed; the fifth opens it for 30 minutes. */
    public function testBreakerOpensAtFive(): void
    {
        $breaker = $this->breaker();
        self::assertTrue($breaker->peek($this->sourceId, self::NOW)->allowed);
        self::assertSame('closed', $breaker->peek($this->sourceId, self::NOW)->state);
        for ($i = 0; $i < 4; $i++) {
            $status = $breaker->recordFailure($this->sourceId, self::NOW);
            self::assertSame('closed', $status->state);
            self::assertTrue($status->allowed);
        }
        $status = $breaker->recordFailure($this->sourceId, self::NOW);
        self::assertSame('open', $status->state);
        self::assertFalse($status->allowed);
        self::assertSame(self::NOW + 1800, $status->pausedUntil);
        self::assertSame(self::NOW + 1800, (int) $this->sourceValue('paused_until'));
        self::assertSame(5, (int) $this->stateValue('consecutive_failures'));
    }

    /** A success in between resets the count. */
    public function testBreakerSuccessResetsCount(): void
    {
        $breaker = $this->breaker();
        for ($i = 0; $i < 4; $i++) {
            $breaker->recordFailure($this->sourceId, self::NOW);
        }
        $breaker->recordSuccess($this->sourceId, self::NOW);
        for ($i = 0; $i < 4; $i++) {
            self::assertSame('closed', $breaker->recordFailure($this->sourceId, self::NOW)->state);
        }
        self::assertSame(self::NOW, (int) $this->stateValue('last_success_at'));
    }

    /** After the pause one trial goes; success closes the breaker and resets the pause. */
    public function testBreakerTrialSuccess(): void
    {
        $breaker = $this->breaker();
        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure($this->sourceId, self::NOW);
        }
        // Still paused one second before the end.
        self::assertFalse($breaker->peek($this->sourceId, self::NOW + 1799)->allowed);
        // The pause has ended: allowed, still "open" until the trial starts.
        $ended = self::NOW + 1800;
        self::assertTrue($breaker->peek($this->sourceId, $ended)->allowed);
        self::assertSame('open', $breaker->peek($this->sourceId, $ended)->state);
        $breaker->startTrial($this->sourceId, $ended);
        $held = $breaker->peek($this->sourceId, $ended);
        self::assertSame('half_open', $held->state);
        // A second trial cannot start while the first is in flight.
        self::assertFalse($held->allowed);
        self::assertSame($ended + CircuitBreaker::TRIAL_SECONDS, $held->pausedUntil);
        // Success closes it and lifts the hold.
        $breaker->recordSuccess($this->sourceId, $ended + 5);
        $after = $breaker->peek($this->sourceId, $ended + 5);
        self::assertSame('closed', $after->state);
        self::assertTrue($after->allowed);
        self::assertNull($after->pausedUntil);
        self::assertSame(1800, (int) $this->stateValue('breaker_pause_seconds'));
    }

    /** A failed trial reopens the breaker with the pause doubled, up to 24 hours. */
    public function testBreakerPauseDoublesToTwentyFourHours(): void
    {
        $breaker = $this->breaker();
        $time = self::NOW;
        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure($this->sourceId, $time);
        }
        $expected = [3600, 7200, 14400, 28800, 57600, 86400, 86400];
        foreach ($expected as $pause) {
            // Wait out the current pause, start the trial, fail it.
            $time = (int) $this->sourceValue('paused_until');
            $breaker->startTrial($this->sourceId, $time);
            $status = $breaker->recordFailure($this->sourceId, $time + 1);
            self::assertSame('open', $status->state);
            self::assertSame($time + 1 + $pause, $status->pausedUntil);
            self::assertSame($pause, (int) $this->stateValue('breaker_pause_seconds'));
        }
    }

    /** A trial that never reports back is replaced by another after the hold runs out. */
    public function testBreakerStaleTrialIsReplaced(): void
    {
        $breaker = $this->breaker();
        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure($this->sourceId, self::NOW);
        }
        $ended = self::NOW + 1800;
        $breaker->startTrial($this->sourceId, $ended);
        self::assertFalse($breaker->peek($this->sourceId, $ended + CircuitBreaker::TRIAL_SECONDS - 1)->allowed);
        self::assertTrue($breaker->peek($this->sourceId, $ended + CircuitBreaker::TRIAL_SECONDS)->allowed);
        $breaker->startTrial($this->sourceId, $ended + CircuitBreaker::TRIAL_SECONDS);
        self::assertSame($ended + 2 * CircuitBreaker::TRIAL_SECONDS, $breaker->peek($this->sourceId, $ended)->pausedUntil);
    }

    /** Starting a trial on a closed breaker, or while paused, does nothing. */
    public function testBreakerStartTrialNoOps(): void
    {
        $breaker = $this->breaker();
        $breaker->startTrial($this->sourceId, self::NOW);
        self::assertSame('closed', $breaker->peek($this->sourceId, self::NOW)->state);
        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure($this->sourceId, self::NOW);
        }
        $breaker->startTrial($this->sourceId, self::NOW + 10);
        self::assertSame('open', $breaker->peek($this->sourceId, self::NOW + 10)->state);
    }

    /** A long pause set from outside is never shortened. */
    public function testBreakerPauseUntilNeverShortens(): void
    {
        $breaker = $this->breaker();
        $breaker->pauseUntil($this->sourceId, self::NOW + 100000);
        $breaker->pauseUntil($this->sourceId, self::NOW + 50);
        self::assertSame(self::NOW + 100000, $breaker->peek($this->sourceId, self::NOW)->pausedUntil);
        self::assertFalse($breaker->peek($this->sourceId, self::NOW + 99999)->allowed);
        self::assertTrue($breaker->peek($this->sourceId, self::NOW + 100000)->allowed);
        // Still closed: a long Retry-After pause is not a breaker trip.
        self::assertSame('closed', $breaker->peek($this->sourceId, self::NOW)->state);
    }

    // ---- SourceThrottle -----------------------------------------------------------------------------------------

    /** Without Retry-After the wait is 15 minutes, doubling each time up to 24 hours. */
    public function testThrottleEscalates(): void
    {
        $throttle = new SourceThrottle($this->state, $this->bucket);
        self::assertNull($throttle->retryAfterUntil($this->sourceId));
        foreach ([900, 1800, 3600, 7200, 14400, 28800, 57600, 86400, 86400] as $wait) {
            $decision = $throttle->record($this->sourceId, null, self::NOW);
            self::assertSame($wait, $decision->waitSeconds);
            self::assertSame(self::NOW + $wait, $decision->retryAtSec);
            self::assertFalse($decision->overLimit);
        }
        self::assertSame(self::NOW + 86400, $throttle->retryAfterUntil($this->sourceId));
        // A success resets the escalation.
        $this->breaker()->recordSuccess($this->sourceId, self::NOW);
        self::assertSame(900, $throttle->record($this->sourceId, null, self::NOW)->waitSeconds);
    }

    /** With Retry-After the wait is exactly that and the escalation step is untouched. */
    public function testThrottleExactRetryAfter(): void
    {
        $throttle = new SourceThrottle($this->state, $this->bucket);
        $decision = $throttle->record($this->sourceId, 120, self::NOW);
        self::assertSame(120, $decision->waitSeconds);
        self::assertSame(self::NOW + 120, $throttle->retryAfterUntil($this->sourceId));
        self::assertSame(900, $throttle->record($this->sourceId, null, self::NOW)->waitSeconds);
        // Zero means no wait.
        self::assertSame(self::NOW, $throttle->record($this->sourceId, 0, self::NOW)->retryAtSec);
    }

    /** More than a day is flagged, and the budget is halved for 24 hours. */
    public function testThrottleOverLimitAndHalvesBudget(): void
    {
        $throttle = new SourceThrottle($this->state, $this->bucket);
        self::assertFalse($throttle->record($this->sourceId, 86400, self::NOW)->overLimit);
        $decision = $throttle->record($this->sourceId, 86401, self::NOW);
        self::assertTrue($decision->overLimit);
        self::assertSame(self::NOW + 86400, (int) $this->stateValue('budget_halved_until'));
        self::assertSame(5, $this->bucket->effectiveBudget($this->sourceId, 10, self::NOW * 1000));
    }

    // ---- RobotsPolicy -------------------------------------------------------------------------------------------

    /** A file never read allows nothing and is due for reading. */
    public function testRobotsUnreadAllowsNothing(): void
    {
        $robots = $this->robots();
        self::assertTrue($robots->needsRefresh('feed.test.invalid', self::NOW));
        self::assertNull($robots->status('feed.test.invalid'));
        self::assertFalse($robots->isAllowed('feed.test.invalid', '/guide'));
        self::assertSame(0, $robots->crawlDelayMs('feed.test.invalid'));
    }

    /** A 2xx reply is parsed, and the rules and Crawl-delay are used. */
    public function testRobotsParsedReply(): void
    {
        $robots = $this->robots();
        $body = "User-agent: NetPLAYER-EPG\nDisallow: /private\nAllow: /private/open\nCrawl-delay: 7\n";
        self::assertSame('parsed', $robots->recordReply('feed.test.invalid', 200, $body, self::NOW));
        self::assertTrue($robots->isAllowed('feed.test.invalid', '/guide?day=1'));
        self::assertFalse($robots->isAllowed('feed.test.invalid', '/private/x'));
        self::assertTrue($robots->isAllowed('feed.test.invalid', '/private/open'));
        self::assertSame(7000, $robots->crawlDelayMs('feed.test.invalid'));
        // Another host is separate.
        self::assertFalse($robots->isAllowed('other.test.invalid', '/guide'));
    }

    /** Any 4xx (except 429) means "no file": allow all. */
    public function testRobotsFourXxAllowsAll(): void
    {
        $robots = $this->robots();
        foreach ([400, 401, 403, 404, 410, 451] as $status) {
            self::assertSame('allow_all', $robots->recordReply('feed.test.invalid', $status, 'ignored', self::NOW), 'status ' . $status);
            self::assertTrue($robots->isAllowed('feed.test.invalid', '/anything'));
        }
    }

    /** 5xx, 429 and a leftover redirect mean "unreadable": disallow all. */
    public function testRobotsFiveXxDisallowsAll(): void
    {
        $robots = $this->robots();
        foreach ([500, 502, 503, 429, 301, 302] as $status) {
            $robots->recordReply('feed.test.invalid', 200, "User-agent: *\nDisallow:\n", self::NOW);
            self::assertTrue($robots->isAllowed('feed.test.invalid', '/x'));
            self::assertSame('disallow_all', $robots->recordReply('feed.test.invalid', $status, 'ignored', self::NOW), 'status ' . $status);
            self::assertFalse($robots->isAllowed('feed.test.invalid', '/x'));
        }
        // A failed read (timeout, refusal) is the same.
        $robots->recordReply('feed.test.invalid', 404, '', self::NOW);
        $robots->recordFailure('feed.test.invalid', self::NOW);
        self::assertFalse($robots->isAllowed('feed.test.invalid', '/x'));
    }

    /** A good file is re-read after a day, a failed one after ten minutes, and the setting cannot go below an hour. */
    public function testRobotsRefreshTiming(): void
    {
        $robots = $this->robots();
        $robots->recordReply('feed.test.invalid', 200, "User-agent: *\nDisallow:\n", self::NOW);
        self::assertFalse($robots->needsRefresh('feed.test.invalid', self::NOW + 86399));
        self::assertTrue($robots->needsRefresh('feed.test.invalid', self::NOW + 86400));
        $robots->recordFailure('feed.test.invalid', self::NOW);
        self::assertFalse($robots->needsRefresh('feed.test.invalid', self::NOW + 599));
        self::assertTrue($robots->needsRefresh('feed.test.invalid', self::NOW + 600));
        // The setting may slow it down...
        $this->settings->set('robots.refresh_seconds', 172800, 'test');
        $robots->recordReply('feed.test.invalid', 404, '', self::NOW);
        self::assertFalse($robots->needsRefresh('feed.test.invalid', self::NOW + 172799));
        self::assertTrue($robots->needsRefresh('feed.test.invalid', self::NOW + 172800));
        // ...but never below an hour.
        $this->settings->set('robots.refresh_seconds', 60, 'test');
        self::assertFalse($robots->needsRefresh('feed.test.invalid', self::NOW + 3599));
        self::assertTrue($robots->needsRefresh('feed.test.invalid', self::NOW + 3600));
    }

    /** A file that is not valid UTF-8 is stored (the database needs text) and still applied. */
    public function testRobotsInvalidUtf8Body(): void
    {
        $robots = $this->robots();
        self::assertSame('parsed', $robots->recordReply('feed.test.invalid', 200, "User-agent: *\nDisallow: /x\n# caf\xE9 \xFF\n", self::NOW));
        self::assertFalse($robots->isAllowed('feed.test.invalid', '/x'));
        self::assertTrue($robots->isAllowed('feed.test.invalid', '/y'));
    }

    /** A new reply replaces the old one, including its Crawl-delay. */
    public function testRobotsReplaceClearsDelay(): void
    {
        $robots = $this->robots();
        $robots->recordReply('feed.test.invalid', 200, "User-agent: *\nCrawl-delay: 9\n", self::NOW);
        self::assertSame(9000, $robots->crawlDelayMs('feed.test.invalid'));
        $robots->recordReply('feed.test.invalid', 200, "User-agent: *\nDisallow:\n", self::NOW + 5);
        self::assertSame(0, $robots->crawlDelayMs('feed.test.invalid'));
    }

    // ---- HttpCache ----------------------------------------------------------------------------------------------

    /** What is stored comes back; a new body has no snapshot until one is recorded. */
    public function testCacheRoundTrip(): void
    {
        $cache = new HttpCache($this->gateway);
        $url = 'https://feed.test.invalid/day?d=1&key=[redacted]';
        self::assertNull($cache->find($this->sourceId, $url));
        $hash = hash('sha256', 'body');
        $cache->store($this->sourceId, $url, $url, '"abc"', 'Mon, 21 Dec 2026 00:00:00 GMT', self::NOW + 3600, $hash, null, self::NOW);
        $entry = $cache->find($this->sourceId, $url);
        self::assertNotNull($entry);
        self::assertSame($url, $entry->requestUrl);
        self::assertSame('"abc"', $entry->etag);
        self::assertSame('Mon, 21 Dec 2026 00:00:00 GMT', $entry->lastModified);
        self::assertSame(self::NOW + 3600, $entry->maxAgeUntil);
        self::assertNull($entry->lastSnapshotId);
        self::assertSame($hash, $entry->lastSha256);
        self::assertSame(self::NOW, $entry->lastFetchedAt);
        // Recording a snapshot is the only thing that sets it.
        $snapshot = $this->makeSnapshot();
        $cache->recordSnapshot($this->sourceId, $url, $snapshot);
        $found = $cache->find($this->sourceId, $url);
        self::assertNotNull($found);
        self::assertSame($snapshot, $found->lastSnapshotId);
        // Another address and another provider are separate records.
        self::assertNull($cache->find($this->sourceId, 'https://feed.test.invalid/day?d=2'));
        self::assertNull($cache->find($this->makeSource('prov-b'), $url));
    }

    /** Storing again replaces the record (one row per provider and address). */
    public function testCacheStoreReplaces(): void
    {
        $cache = new HttpCache($this->gateway);
        $url = 'https://feed.test.invalid/day';
        $cache->store($this->sourceId, $url, $url, '"one"', null, null, hash('sha256', 'a'), null, self::NOW);
        $cache->store($this->sourceId, $url, $url, '"two"', null, null, hash('sha256', 'b'), null, self::NOW + 10);
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM `http_cache`'));
        $entry = $cache->find($this->sourceId, $url);
        self::assertNotNull($entry);
        self::assertSame('"two"', $entry->etag);
        self::assertSame(self::NOW + 10, $entry->lastFetchedAt);
    }

    /** A 304 moves the check time and freshness on, and takes a new validator only when one is sent. */
    public function testCacheRefresh(): void
    {
        $cache = new HttpCache($this->gateway);
        $url = 'https://feed.test.invalid/day';
        $cache->store($this->sourceId, $url, $url, '"one"', 'Mon, 21 Dec 2026 00:00:00 GMT', null, hash('sha256', 'a'), null, self::NOW);
        $cache->refresh($this->sourceId, $url, null, null, self::NOW + 999, self::NOW + 500);
        $entry = $cache->find($this->sourceId, $url);
        self::assertNotNull($entry);
        self::assertSame('"one"', $entry->etag);
        self::assertSame('Mon, 21 Dec 2026 00:00:00 GMT', $entry->lastModified);
        self::assertSame(self::NOW + 999, $entry->maxAgeUntil);
        self::assertSame(self::NOW + 500, $entry->lastFetchedAt);
        $cache->refresh($this->sourceId, $url, '"two"', null, null, self::NOW + 600);
        $changed = $cache->find($this->sourceId, $url);
        self::assertNotNull($changed);
        self::assertSame('"two"', $changed->etag);
        self::assertNull($changed->maxAgeUntil);
    }

    /** Forgetting removes the record. */
    public function testCacheForget(): void
    {
        $cache = new HttpCache($this->gateway);
        $url = 'https://feed.test.invalid/day';
        $cache->store($this->sourceId, $url, $url, null, null, null, hash('sha256', 'a'), null, self::NOW);
        $cache->forget($this->sourceId, $url);
        self::assertNull($cache->find($this->sourceId, $url));
        // Forgetting what is not there is fine.
        $cache->forget($this->sourceId, $url);
    }

    /** A validator that is too long or holds odd characters is dropped, and an over-long address is not cached. */
    public function testCacheDropsStrangeValidatorsAndLongUrls(): void
    {
        $cache = new HttpCache($this->gateway);
        $url = 'https://feed.test.invalid/day';
        $cache->store($this->sourceId, $url, $url, str_repeat('e', 501), "bad\r\nvalue", null, hash('sha256', 'a'), null, self::NOW);
        $entry = $cache->find($this->sourceId, $url);
        self::assertNotNull($entry);
        self::assertNull($entry->etag);
        self::assertNull($entry->lastModified);
        $cache->store($this->sourceId, $url, $url, str_repeat('e', 500), str_repeat('m', 100), null, hash('sha256', 'a'), null, self::NOW);
        $kept = $cache->find($this->sourceId, $url);
        self::assertNotNull($kept);
        self::assertSame(500, strlen((string) $kept->etag));
        // Too long for the column: nothing stored.
        $long = 'https://feed.test.invalid/' . str_repeat('x', 2000);
        $cache->store($this->sourceId, $long, $long, null, null, null, hash('sha256', 'a'), null, self::NOW);
        self::assertNull($cache->find($this->sourceId, $long));
    }

    // ---- ProviderSwitch -----------------------------------------------------------------------------------------

    /**
     * @param list<string> $signedOff Signed-off codes.
     * @return ProviderSwitch A switch using a file in the throw-away folder.
     */
    private function switchFor(array $signedOff = ['prov-a']): ProviderSwitch
    {
        return new ProviderSwitch($this->gateway, $this->folder . DIRECTORY_SEPARATOR . 'disabled-providers.txt', $signedOff);
    }

    /** A signed-off, enabled provider with no file is on. */
    public function testSwitchOn(): void
    {
        self::assertTrue($this->switchFor()->allows('prov-a'));
        self::assertNull($this->switchFor()->blockReason('prov-a'));
    }

    /** No sign-off means off, and a code the database does not know is off. */
    public function testSwitchNotSignedOffAndUnknown(): void
    {
        self::assertSame('not_signed_off', $this->switchFor([])->blockReason('prov-a'));
        self::assertSame('not_signed_off', $this->switchFor(['other'])->blockReason('prov-a'));
        self::assertSame('unknown_source', $this->switchFor(['ghost'])->blockReason('ghost'));
    }

    /** The admin switch is read every time. */
    public function testSwitchAdminFlag(): void
    {
        $switch = $this->switchFor();
        self::assertTrue($switch->allows('prov-a'));
        $this->gateway->update('sources', ['is_enabled' => false], ['id' => $this->sourceId]);
        self::assertSame('admin_switch', $switch->blockReason('prov-a'));
        $this->gateway->update('sources', ['is_enabled' => true], ['id' => $this->sourceId]);
        self::assertTrue($switch->allows('prov-a'));
    }

    /** The legal hold keeps a provider off even when the admin flag is on. */
    public function testSwitchLegalHold(): void
    {
        $switch = $this->switchFor();
        $this->state->update($this->sourceId, ['legal_hold' => true]);
        self::assertSame('legal_hold', $switch->blockReason('prov-a'));
        $this->state->update($this->sourceId, ['legal_hold' => false]);
        self::assertTrue($switch->allows('prov-a'));
    }

    /** The file switch: a code, "*", comments, other codes, and a change between two calls. */
    public function testSwitchFile(): void
    {
        $path = $this->folder . DIRECTORY_SEPARATOR . 'disabled-providers.txt';
        $switch = $this->switchFor();
        self::assertTrue($switch->allows('prov-a'));
        file_put_contents($path, "# nothing yet\nother-provider\n   \n");
        self::assertTrue($switch->allows('prov-a'));
        file_put_contents($path, "other-provider\n  prov-a  # paused by the owner\n");
        self::assertSame('file_switch', $switch->blockReason('prov-a'));
        file_put_contents($path, "# prov-a is only in a comment\n");
        self::assertTrue($switch->allows('prov-a'));
        file_put_contents($path, "*\n");
        self::assertSame('file_switch', $switch->blockReason('prov-a'));
        unlink($path);
        self::assertTrue($switch->allows('prov-a'));
    }

    /** A file that exists but cannot be read switches everything off. */
    public function testSwitchUnreadableFile(): void
    {
        $path = $this->folder . DIRECTORY_SEPARATOR . 'disabled-providers.txt';
        file_put_contents($path, "other\n");
        chmod($path, 0000);
        if (is_readable($path)) {
            self::markTestSkipped('This account can read a file with no permissions (running as root), so the case cannot be made.');
        }
        self::assertSame('file_switch', $this->switchFor()->blockReason('prov-a'));
    }

    // ---- ProviderIncidents --------------------------------------------------------------------------------------

    /**
     * @return ProviderRef The test provider.
     */
    private function ref(): ProviderRef
    {
        return new ProviderRef($this->sourceId, 'prov-a', 2, new HostPolicy(['feed.test.invalid'], [], [], 1048576, 5000, 30000, 3), 0, 100);
    }

    /**
     * @return list<array<string, int|float|string|null>> The audit rows, oldest first.
     */
    private function auditRows(): array
    {
        return $this->gateway->fetchAll('SELECT * FROM `audit_log` ORDER BY `id`');
    }

    /** A block switches the provider off, writes an audit row and raises an alert. */
    public function testIncidentBlocked(): void
    {
        $alerts = new RecordingAlertSink();
        (new ProviderIncidents($this->gateway, $this->clock, $alerts))->blocked($this->ref(), 'The provider answered 403.');
        self::assertSame(0, (int) $this->sourceValue('is_enabled'));
        $rows = $this->auditRows();
        self::assertCount(1, $rows);
        self::assertSame('collector.provider_blocked', $rows[0]['action']);
        self::assertSame('system', $rows[0]['actor_type']);
        self::assertSame('source', $rows[0]['target_type']);
        self::assertSame('prov-a', $rows[0]['target_id']);
        self::assertSame(self::NOW, (int) $rows[0]['occurred_at']);
        $details = json_decode((string) $rows[0]['details_json'], true);
        self::assertIsArray($details);
        self::assertSame('The provider answered 403.', $details['reason']);
        self::assertCount(1, $alerts->alerts);
        self::assertSame('provider_blocked', $alerts->alerts[0]['kind']);
        self::assertSame('prov-a', $alerts->alerts[0]['source']);
    }

    /** A legal notice switches off, sets the legal hold and raises an alert. */
    public function testIncidentLegal(): void
    {
        $alerts = new RecordingAlertSink();
        (new ProviderIncidents($this->gateway, $this->clock, $alerts))->legal($this->ref());
        self::assertSame(0, (int) $this->sourceValue('is_enabled'));
        self::assertSame(1, (int) $this->stateValue('legal_hold'));
        $rows = $this->auditRows();
        self::assertCount(1, $rows);
        self::assertSame('collector.provider_legal', $rows[0]['action']);
        self::assertSame('provider_legal', $alerts->alerts[0]['kind']);
        // Turning the admin flag back on does not lift the hold.
        $this->gateway->update('sources', ['is_enabled' => true], ['id' => $this->sourceId]);
        self::assertSame('legal_hold', $this->switchFor()->blockReason('prov-a'));
    }

    /** A long wait and a tier 1 robots refusal write audit rows and alerts, and change nothing else. */
    public function testIncidentLongWaitAndRobots(): void
    {
        $alerts = new RecordingAlertSink();
        $incidents = new ProviderIncidents($this->gateway, $this->clock, $alerts);
        $incidents->longWait($this->ref(), 100000);
        $incidents->robotsDisallowed($this->ref());
        $rows = $this->auditRows();
        self::assertCount(2, $rows);
        self::assertSame('collector.provider_paused', $rows[0]['action']);
        self::assertSame('collector.robots_disallowed', $rows[1]['action']);
        self::assertSame(['provider_paused', 'robots_disallowed'], [$alerts->alerts[0]['kind'], $alerts->alerts[1]['kind']]);
        self::assertSame(1, (int) $this->sourceValue('is_enabled'));
    }

    /**
     * @return int A new snapshot row id (the cache points at snapshots).
     */
    private function makeSnapshot(): int
    {
        return $this->gateway->insert('snapshots', [
            'source_id' => $this->sourceId,
            'request_url' => 'https://feed.test.invalid/day',
            'http_status' => 200,
            'content_type' => 'application/xml',
            'sha256' => hash('sha256', 'body'),
            'bytes_raw' => 4,
            'bytes_gz' => 24,
            'storage_path' => 'prov-a/2026/12/' . hash('sha256', 'body') . '.gz',
            'fetched_at' => self::NOW,
            'expires_at' => self::NOW + 86400,
        ]);
    }
}
