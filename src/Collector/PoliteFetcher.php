<?php
/**
 * The polite layer over SafeHttpClient: switches, robots.txt, budget, pacing, breaker, conditional requests and reply
 * classification (collector design section 1, FETCH-ETIQUETTE sections 3 to 7).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Database\SettingsRepository;

/**
 * Makes one GET to a provider, in the design's order, and says how it ended as a FetchOutcome. It never throws for
 * a provider's behaviour: refusals, failures and waits are all outcomes. The worker (step 10) maps them to job results.
 *
 * Redirects are followed here, one hop at a time (SafeHttpClient::hop(), at most 3 redirects, every hop checked against
 * the provider's host list). Before EVERY hop the full politeness sequence runs again: switches, breaker, the source-wide
 * wait, robots.txt for the destination host and path, the budget, and pacing. A provider switched off, paused or
 * disallowed mid-chain gets no further request.
 */
final class PoliteFetcher
{
    /**
     * Words in a reply that mean "this is a challenge page" are handled by ChallengePage. This is the header that holds them.
     */
    private const CONTENT_TYPE = 'content-type';

    /**
     * @param SafeHttpClient $client The safe HTTP client.
     * @param MilliClock $clock Millisecond clock.
     * @param Sleeper $sleeper Waits (a fake in tests).
     * @param Redactor $redactor Hides secrets in addresses.
     * @param SettingsRepository $settings Settings (`collector.share_window_seconds`).
     * @param ProviderSwitch $switch The off switches.
     * @param CircuitBreaker $breaker The circuit breaker.
     * @param SourceThrottle $throttle The wait after a 429 or 503.
     * @param TokenBucket $bucket The daily budget.
     * @param Pacer $pacer The gap between requests to a host.
     * @param RobotsPolicy $robots The stored robots.txt files.
     * @param HttpCache $cache The conditional-request cache.
     * @param ProviderIncidents $incidents Blocks, legal notices and long waits.
     */
    public function __construct(
        private readonly SafeHttpClient $client, // HTTP
        private readonly MilliClock $clock, // time
        private readonly Sleeper $sleeper, // waiting
        private readonly Redactor $redactor, // secret hiding
        private readonly SettingsRepository $settings, // settings
        private readonly ProviderSwitch $switch, // off switches
        private readonly CircuitBreaker $breaker, // breaker
        private readonly SourceThrottle $throttle, // 429 wait
        private readonly TokenBucket $bucket, // budget
        private readonly Pacer $pacer, // gaps
        private readonly RobotsPolicy $robots, // robots.txt
        private readonly HttpCache $cache, // conditional cache
        private readonly ProviderIncidents $incidents // incidents
    ) {
    }

    /**
     * @param ProviderRef $provider The provider.
     * @param FetchStep $step What to fetch.
     * @param int $deadlineMs Unix milliseconds by which the call must be over.
     * @param bool $futureDay True when the day asked for has not happened yet, so a 404 means "not published yet".
     * @return FetchOutcome How it ended.
     */
    public function fetch(ProviderRef $provider, FetchStep $step, int $deadlineMs, bool $futureDay = false): FetchOutcome
    {
        // The address, checked once here so the host and path are trustworthy for robots.txt and pacing.
        try {
            $parsed = UrlPolicy::check($step->url, $provider->policy->httpHosts, $provider->policy->extraPorts);
        } catch (RequestRefused $refused) {
            return FetchOutcome::refused($refused->getReason(), null);
        }
        // The host must be on the provider's list before anything is asked of it (including robots.txt).
        if (!in_array($parsed->host, $provider->policy->hosts, true)) {
            return FetchOutcome::refused('host_not_allowed', null);
        }
        $host = $parsed->host;
        // The address with secrets hidden: the only form that is stored or compared.
        $redacted = $this->redactor->url($step->url, $provider->policy->redactParams);
        // Step 1: switches.
        $off = $this->switchOutcome($provider);
        if ($off !== null) {
            return $off;
        }
        // Step 2: the breaker.
        $nowSec = $this->clock->now();
        $status = $this->breaker->peek($provider->sourceId, $nowSec);
        if (!$status->allowed) {
            return FetchOutcome::deferred('paused', $this->secondsToMs($status->pausedUntil));
        }
        // Step 3: the source-wide wait after a 429 or 503.
        $waitUntil = $this->throttle->retryAfterUntil($provider->sourceId);
        if ($waitUntil !== null && $waitUntil > $nowSec) {
            return FetchOutcome::deferred('throttled', $waitUntil * 1000);
        }
        // Step 4: robots.txt.
        $robotsOutcome = $this->robotsStep($provider, $host, $parsed->pathAndQuery, $deadlineMs);
        if ($robotsOutcome !== null) {
            return $robotsOutcome;
        }
        // Step 5: a fresh copy needs no request at all. The cache is keyed by the full address, secrets included.
        $entry = $this->cache->find($provider->sourceId, $step->url);
        $fresh = $this->freshSnapshot($entry, $this->clock->now());
        if ($fresh !== null) {
            return FetchOutcome::notModified($fresh, 'fresh', null);
        }
        // Steps 6 and 7: the budget and pacing for the first hop.
        $notNow = $this->takeBudgetAndPace($provider, $host, $deadlineMs);
        if ($notNow !== null) {
            return $notNow;
        }
        // Step 8: send. If this request ends a pause, it is the one trial.
        $this->breaker->startTrial($provider->sourceId, $this->clock->now());
        $request = $this->buildRequest($step, $entry);
        $sent = $this->sendHops($provider, $request, $host, $deadlineMs);
        // A refusal, fault or stop ends here.
        if ($sent instanceof FetchOutcome) {
            return $sent;
        }
        // A reply: classify it.
        return $this->classify($provider, $step, $sent, $redacted, $entry, $futureDay);
    }

    /**
     * Sends the request one hop at a time, running the politeness steps again before every redirect hop.
     *
     * @param ProviderRef $provider The provider.
     * @param OutboundRequest $first The first hop's request.
     * @param string $host The first hop's host.
     * @param int $deadlineMs The deadline.
     * @return HttpReply|FetchOutcome The final reply, or the outcome that ended the chain (nothing more was sent).
     */
    private function sendHops(ProviderRef $provider, OutboundRequest $first, string $host, int $deadlineMs): HttpReply|FetchOutcome
    {
        $request = $first;
        $startedMs = $this->clock->nowMs();
        $permanentTo = null;
        $hops = 0;
        $hopHost = $host;
        // One hop at a time; the politeness steps run again before each redirect hop.
        while (true) {
            try {
                $result = $this->client->hop($request, $provider->policy, $deadlineMs, $hops);
            } catch (RequestRefused $refused) {
                // Permanent: our own safety rules said no. Not the provider's fault, so the breaker is not touched.
                $this->markPaced($provider, $hopHost);
                return FetchOutcome::refused($refused->getReason(), null);
            } catch (TransportFailed $failed) {
                // A retryable fault counts against the provider; a permanent one (a size cap) is a refusal.
                $this->markPaced($provider, $hopHost);
                if ($failed->isRetryable()) {
                    $this->breaker->recordFailure($provider->sourceId, $this->clock->now());
                    return FetchOutcome::transient($failed->getReason(), null);
                }
                return FetchOutcome::refused($failed->getReason(), null);
            }
            // Whatever happened, the next request to this host waits its gap.
            $this->markPaced($provider, $hopHost);
            // The first permanent move is reported.
            if ($permanentTo === null) {
                $permanentTo = $result->permanentTo;
            }
            // Not a redirect: this is the answer.
            if ($result->next === null) {
                $final = $result->reply;
                return new HttpReply($final->status, $final->headers, $final->body, $final->finalUrl, $final->primaryIp, $hops, $permanentTo, $this->clock->nowMs() - $startedMs);
            }
            // A redirect. The hop limit was already enforced by the client; now our own rules for the next hop.
            $request = $result->next;
            $hops++;
            try {
                $nextParsed = UrlPolicy::check($request->url, $provider->policy->httpHosts, $provider->policy->extraPorts);
            } catch (RequestRefused $refused) {
                return FetchOutcome::refused($refused->getReason(), null);
            }
            $hopHost = $nextParsed->host;
            $stop = $this->beforeRedirectHop($provider, $nextParsed, $deadlineMs);
            if ($stop !== null) {
                return $stop;
            }
        }
    }

    /**
     * Steps 6 and 7 (and the look-again after the wait) for one request: takes a budget token, waits the gap, and gives the
     * token back when the request cannot be sent after all.
     *
     * @param ProviderRef $provider The provider.
     * @param string $host The host about to be asked.
     * @param int $deadlineMs The deadline.
     * @return FetchOutcome|null A Deferred outcome when the request may not be sent now, otherwise null.
     */
    private function takeBudgetAndPace(ProviderRef $provider, string $host, int $deadlineMs): ?FetchOutcome
    {
        // Step 6: the budget.
        $nowMs = $this->clock->nowMs();
        $budget = $this->bucket->tryTake($provider->sourceId, $provider->dailyBudget, $nowMs);
        if (!$budget->taken) {
            return FetchOutcome::deferred('budget', $budget->refillAtMs);
        }
        // Step 7: pacing. The gap is the largest of the tier, the register and robots.txt Crawl-delay.
        $wait = $this->pacer->waitMs($host, $nowMs);
        if ($nowMs + $wait + $provider->policy->requestTimeoutMs > $deadlineMs) {
            // Nothing is sent, so the budget is given back.
            $this->bucket->refund($provider->sourceId, $provider->dailyBudget, $nowMs);
            return FetchOutcome::deferred('pacing', $nowMs + $wait);
        }
        // Sleep through the gap (a fake in tests).
        if ($wait > 0) {
            $this->sleeper->sleepMs($wait);
        }
        // A switch may have been flipped, or the breaker opened, while waiting: look again.
        $recheck = $this->recheck($provider);
        if ($recheck !== null) {
            $this->bucket->refund($provider->sourceId, $provider->dailyBudget, $this->clock->nowMs());
            return $recheck;
        }
        // No time left for even a short request: give the budget back and let a later run try.
        if ($deadlineMs - $this->clock->nowMs() - SafeHttpClient::DEADLINE_RESERVE_MS < 1) {
            $this->bucket->refund($provider->sourceId, $provider->dailyBudget, $this->clock->nowMs());
            return FetchOutcome::deferred('deadline', null);
        }
        return null;
    }

    /**
     * Everything that must hold before a redirect hop is sent: the host list, the switches, the breaker, the source-wide
     * wait, robots.txt for the destination, then the budget and pacing.
     *
     * @param ProviderRef $provider The provider.
     * @param ParsedUrl $parsed The redirect target, already through UrlPolicy.
     * @param int $deadlineMs The deadline.
     * @return FetchOutcome|null An outcome that ends the fetch (nothing more is sent), or null to send the hop.
     */
    private function beforeRedirectHop(ProviderRef $provider, ParsedUrl $parsed, int $deadlineMs): ?FetchOutcome
    {
        // The destination must be on the provider's list before anything is asked of it (including robots.txt).
        if (!in_array($parsed->host, $provider->policy->hosts, true)) {
            return FetchOutcome::refused('host_not_allowed', null);
        }
        // Switches and the breaker, as at the start.
        $stop = $this->recheck($provider);
        if ($stop !== null) {
            return $stop;
        }
        // The source-wide wait after a 429 or 503.
        $waitUntil = $this->throttle->retryAfterUntil($provider->sourceId);
        if ($waitUntil !== null && $waitUntil > $this->clock->now()) {
            return FetchOutcome::deferred('throttled', $waitUntil * 1000);
        }
        // robots.txt for the destination host and path (read through the same budget and pacing when due).
        $robotsOutcome = $this->robotsStep($provider, $parsed->host, $parsed->pathAndQuery, $deadlineMs);
        if ($robotsOutcome !== null) {
            return $robotsOutcome;
        }
        // The budget and pacing for this hop.
        return $this->takeBudgetAndPace($provider, $parsed->host, $deadlineMs);
    }

    /**
     * @param ProviderRef $provider The provider.
     * @return FetchOutcome|null A Deferred outcome when a switch is off, otherwise null.
     */
    private function switchOutcome(ProviderRef $provider): ?FetchOutcome
    {
        // Any switch stops it.
        if (!$this->switch->allows($provider->code)) {
            return FetchOutcome::deferred('switched_off', null);
        }
        return null;
    }

    /**
     * Looks at the switches and the breaker again after a wait.
     *
     * @param ProviderRef $provider The provider.
     * @return FetchOutcome|null A Deferred outcome when sending is no longer allowed, otherwise null.
     */
    private function recheck(ProviderRef $provider): ?FetchOutcome
    {
        // Switches first.
        $off = $this->switchOutcome($provider);
        if ($off !== null) {
            return $off;
        }
        // Then the breaker.
        $status = $this->breaker->peek($provider->sourceId, $this->clock->now());
        if (!$status->allowed) {
            return FetchOutcome::deferred('paused', $this->secondsToMs($status->pausedUntil));
        }
        return null;
    }

    /**
     * Step 4: makes sure the host's robots.txt is known and obeys it.
     *
     * @param ProviderRef $provider The provider.
     * @param string $host The host.
     * @param string $pathAndQuery The path and query to be fetched.
     * @param int $deadlineMs The deadline.
     * @return FetchOutcome|null An outcome when the address may not be fetched now, otherwise null.
     */
    private function robotsStep(ProviderRef $provider, string $host, string $pathAndQuery, int $deadlineMs): ?FetchOutcome
    {
        // Read (or re-read) the file when due.
        if ($this->robots->needsRefresh($host, $this->clock->now())) {
            $deferred = $this->readRobots($provider, $host, $deadlineMs);
            if ($deferred !== null) {
                return $deferred;
            }
        }
        // Allowed: carry on.
        if ($this->robots->isAllowed($host, $pathAndQuery)) {
            return null;
        }
        // Not allowed. If the file could not be read, that is temporary: try again soon.
        $stored = $this->robots->status($host);
        if ($stored !== RobotsPolicy::PARSED && $stored !== RobotsPolicy::ALLOW_ALL) {
            return FetchOutcome::deferred('robots_unavailable', $this->clock->nowMs() + RobotsPolicy::FAILURE_RETRY_SECONDS * 1000);
        }
        // The file forbids it: never overridden (D-026). An official API's disallow is also reported.
        if ($provider->tier === 1) {
            $this->incidents->robotsDisallowed($provider);
        }
        return FetchOutcome::refused('robots', null);
    }

    /**
     * Reads robots.txt through the same client, budget and pacing as any other request.
     *
     * @param ProviderRef $provider The provider.
     * @param string $host The host.
     * @param int $deadlineMs The deadline.
     * @return FetchOutcome|null A Deferred outcome when the read could not be made now, otherwise null (the result is stored).
     */
    private function readRobots(ProviderRef $provider, string $host, int $deadlineMs): ?FetchOutcome
    {
        // The budget.
        $nowMs = $this->clock->nowMs();
        $budget = $this->bucket->tryTake($provider->sourceId, $provider->dailyBudget, $nowMs);
        if (!$budget->taken) {
            return FetchOutcome::deferred('budget', $budget->refillAtMs);
        }
        // Pacing.
        $wait = $this->pacer->waitMs($host, $nowMs);
        if ($nowMs + $wait + $provider->policy->requestTimeoutMs > $deadlineMs) {
            $this->bucket->refund($provider->sourceId, $provider->dailyBudget, $nowMs);
            return FetchOutcome::deferred('pacing', $nowMs + $wait);
        }
        if ($wait > 0) {
            $this->sleeper->sleepMs($wait);
        }
        // Switches may have changed while waiting.
        $recheck = $this->recheck($provider);
        if ($recheck !== null) {
            $this->bucket->refund($provider->sourceId, $provider->dailyBudget, $this->clock->nowMs());
            return $recheck;
        }
        // The deadline.
        if ($deadlineMs - $this->clock->nowMs() - SafeHttpClient::DEADLINE_RESERVE_MS < 1) {
            $this->bucket->refund($provider->sourceId, $provider->dailyBudget, $this->clock->nowMs());
            return FetchOutcome::deferred('deadline', null);
        }
        // Ask for the file (https only; the size is capped at 512 KiB), one hop at a time like any other request.
        $request = new OutboundRequest('https://' . $host . '/robots.txt', ['Accept' => 'text/plain'], [], ['text/plain'], RobotsPolicy::MAX_BYTES);
        $hops = 0;
        $hopHost = $host;
        // The politeness steps run again before every redirect hop (never robots.txt for robots.txt itself).
        while (true) {
            try {
                $result = $this->client->hop($request, $provider->policy, $deadlineMs, $hops);
            } catch (RequestRefused | TransportFailed $problem) {
                // Refused, timed out or too many redirects: everything is disallowed until it can be read.
                $this->robots->recordFailure($host, $this->clock->now());
                $this->markPaced($provider, $hopHost);
                return null;
            }
            // Whatever happened, the next request to this host waits its gap.
            $this->markPaced($provider, $hopHost);
            // Not a redirect: a reply (any status) is stored by the rules in RobotsPolicy.
            if ($result->next === null) {
                $this->robots->recordReply($host, $result->reply->status, $result->reply->body, $this->clock->now());
                return null;
            }
            // A redirect. The limit of 3 was already enforced by the client; now our own rules for the next hop.
            $request = $result->next;
            $hops++;
            try {
                $nextParsed = UrlPolicy::check($request->url, $provider->policy->httpHosts, $provider->policy->extraPorts);
            } catch (RequestRefused $refused) {
                $this->robots->recordFailure($host, $this->clock->now());
                return null;
            }
            // Leaving the provider's host list is a failed read.
            if (!in_array($nextParsed->host, $provider->policy->hosts, true)) {
                $this->robots->recordFailure($host, $this->clock->now());
                return null;
            }
            $hopHost = $nextParsed->host;
            $stop = $this->beforeRobotsRedirectHop($provider, $hopHost, $deadlineMs);
            if ($stop !== null) {
                return $stop;
            }
        }
    }

    /**
     * What must hold before a robots.txt redirect hop is sent: switches, breaker, the source-wide wait, then budget and
     * pacing. robots.txt is not checked against robots.txt.
     *
     * @param ProviderRef $provider The provider.
     * @param string $host The redirect target's host (already on the provider's list).
     * @param int $deadlineMs The deadline.
     * @return FetchOutcome|null A Deferred outcome when the hop may not be sent now (nothing is stored), otherwise null.
     */
    private function beforeRobotsRedirectHop(ProviderRef $provider, string $host, int $deadlineMs): ?FetchOutcome
    {
        // Switches and the breaker, as at the start.
        $stop = $this->recheck($provider);
        if ($stop !== null) {
            return $stop;
        }
        // The source-wide wait after a 429 or 503.
        $waitUntil = $this->throttle->retryAfterUntil($provider->sourceId);
        if ($waitUntil !== null && $waitUntil > $this->clock->now()) {
            return FetchOutcome::deferred('throttled', $waitUntil * 1000);
        }
        // The budget and pacing for this hop.
        return $this->takeBudgetAndPace($provider, $host, $deadlineMs);
    }

    /**
     * @param CacheEntry|null $entry The cache record.
     * @param int $nowSec Current Unix seconds.
     * @return int|null The snapshot to reuse when the copy is fresh, otherwise null.
     */
    private function freshSnapshot(?CacheEntry $entry, int $nowSec): ?int
    {
        // Nothing stored, or nothing saved to reuse.
        if ($entry === null || $entry->lastSnapshotId === null) {
            return null;
        }
        // The provider said it is fresh (max-age).
        if ($entry->maxAgeUntil !== null && $entry->maxAgeUntil > $nowSec) {
            return $entry->lastSnapshotId;
        }
        // The same address was fetched a moment ago: share that reply (design step 5).
        $window = max(0, $this->settings->getInt('collector.share_window_seconds'));
        if ($entry->lastFetchedAt >= $nowSec - $window) {
            return $entry->lastSnapshotId;
        }
        return null;
    }

    /**
     * @param FetchStep $step What to fetch.
     * @param CacheEntry|null $entry The cache record.
     * @return OutboundRequest The request, with conditional headers when a stored copy can be reused.
     */
    private function buildRequest(FetchStep $step, ?CacheEntry $entry): OutboundRequest
    {
        // The caller's headers, without any conditional ones: those are ours to add.
        $headers = [];
        foreach ($step->headers as $name => $value) {
            // Drop If-* headers of any case.
            if (strncasecmp((string) $name, 'if-', 3) === 0) {
                continue;
            }
            $headers[(string) $name] = $value;
        }
        // Ask "has it changed?" only when a copy was saved that a "not modified" could reuse.
        if ($entry !== null && $entry->lastSnapshotId !== null) {
            if ($entry->etag !== null) {
                $headers['If-None-Match'] = $entry->etag;
            }
            if ($entry->lastModified !== null) {
                $headers['If-Modified-Since'] = $entry->lastModified;
            }
        }
        // The same request otherwise.
        return new OutboundRequest($step->url, $headers, $step->credentialHeaders, $step->expectedTypes, $step->maxBytes);
    }

    /**
     * Turns a reply into an outcome and applies its side effects (design section 1 table).
     *
     * @param ProviderRef $provider The provider.
     * @param FetchStep $step What was fetched.
     * @param HttpReply $reply The reply.
     * @param string $redacted The address with secrets hidden.
     * @param CacheEntry|null $entry The cache record from before the request.
     * @param bool $futureDay True when a 404 simply means "not published yet".
     * @return FetchOutcome The outcome.
     */
    private function classify(ProviderRef $provider, FetchStep $step, HttpReply $reply, string $redacted, ?CacheEntry $entry, bool $futureDay): FetchOutcome
    {
        // Time after the request.
        $nowSec = $this->clock->now();
        $status = $reply->status;
        // 200: data, or a challenge page dressed as data.
        if ($status === 200) {
            return $this->classifyOk($provider, $step, $reply, $redacted, $entry, $nowSec);
        }
        // 304: unchanged, reuse the saved copy.
        if ($status === 304) {
            // We only ask when a copy was saved. A 304 without one cannot be used.
            if ($entry === null || $entry->lastSnapshotId === null) {
                $this->breaker->recordFailure($provider->sourceId, $nowSec);
                return FetchOutcome::transient('unexpected_304', $reply);
            }
            $control = CacheControl::fromHeader($this->joined($reply, 'cache-control'));
            $this->cache->refresh($provider->sourceId, $step->url, $reply->firstHeader('etag'), $reply->firstHeader('last-modified'), $this->maxAgeUntil($control, $nowSec), $nowSec);
            $this->breaker->recordSuccess($provider->sourceId, $nowSec);
            return FetchOutcome::notModified($entry->lastSnapshotId, 'not_modified', $reply);
        }
        // 429 and 503: wait as asked.
        if ($status === 429 || $status === 503) {
            return $this->classifyThrottle($provider, $reply, $nowSec);
        }
        // 401 and 403: a possible block.
        if ($status === 401 || $status === 403) {
            $this->incidents->blocked($provider, 'The provider answered ' . $status . '.');
            return FetchOutcome::blocked('http_' . $status, $reply);
        }
        // 451: a legal notice.
        if ($status === 451) {
            $this->incidents->legal($provider);
            return FetchOutcome::legal($reply);
        }
        // 404: normal for a day not published yet, otherwise a permanent "not there".
        if ($status === 404) {
            if ($futureDay) {
                // The provider answered normally, so it counts as healthy.
                $this->breaker->recordSuccess($provider->sourceId, $nowSec);
                return FetchOutcome::notPublished($reply);
            }
            return FetchOutcome::refused('http_404', $reply);
        }
        // 408 (request timeout) and every 5xx: try again with back-off.
        if ($status === 408 || $status >= 500) {
            $this->breaker->recordFailure($provider->sourceId, $nowSec);
            return FetchOutcome::transient('http_' . $status, $reply);
        }
        // Any other 4xx is a permanent "no".
        if ($status >= 400) {
            return FetchOutcome::refused('http_' . $status, $reply);
        }
        // Anything else (1xx, other 2xx, 3xx that were not followed) is odd: retry, and count it.
        $this->breaker->recordFailure($provider->sourceId, $nowSec);
        return FetchOutcome::transient('unexpected_status_' . $status, $reply);
    }

    /**
     * @param ProviderRef $provider The provider.
     * @param FetchStep $step What was fetched.
     * @param HttpReply $reply The 200 reply.
     * @param string $redacted The address with secrets hidden.
     * @param CacheEntry|null $entry The cache record from before the request.
     * @param int $nowSec Current Unix seconds.
     * @return FetchOutcome Ok, or Blocked for a challenge page.
     */
    private function classifyOk(ProviderRef $provider, FetchStep $step, HttpReply $reply, string $redacted, ?CacheEntry $entry, int $nowSec): FetchOutcome
    {
        // A challenge page is a block, not data.
        if (ChallengePage::detect($reply->firstHeader(self::CONTENT_TYPE), $reply->body, $step->expectedTypes)) {
            $this->incidents->blocked($provider, 'The provider answered with a challenge page instead of data.');
            return FetchOutcome::blocked('challenge_page', $reply);
        }
        // What the provider says about keeping it.
        $control = CacheControl::fromHeader($this->joined($reply, 'cache-control'));
        $hash = hash('sha256', $reply->body);
        $unchanged = false;
        $snapshotId = null;
        if ($control->noStore) {
            // Never keep anything about this address.
            $this->cache->forget($provider->sourceId, $step->url);
        } else {
            // The same body as the last saved one: parsing can be skipped.
            if ($entry !== null && $entry->lastSha256 === $hash && $entry->lastSnapshotId !== null) {
                $unchanged = true;
                $snapshotId = $entry->lastSnapshotId;
            }
            // Store the validators. A new body has no saved snapshot yet; whoever saves it records it.
            $this->cache->store($provider->sourceId, $step->url, $redacted, $reply->firstHeader('etag'), $reply->firstHeader('last-modified'), $this->maxAgeUntil($control, $nowSec), $hash, $snapshotId, $nowSec);
        }
        // A good reply closes the breaker and resets the escalation.
        $this->breaker->recordSuccess($provider->sourceId, $nowSec);
        return FetchOutcome::ok($reply, $unchanged, $snapshotId);
    }

    /**
     * @param ProviderRef $provider The provider.
     * @param HttpReply $reply The 429 or 503 reply.
     * @param int $nowSec Current Unix seconds.
     * @return FetchOutcome A Throttled outcome.
     */
    private function classifyThrottle(ProviderRef $provider, HttpReply $reply, int $nowSec): FetchOutcome
    {
        // Retry-After as seconds or as a date; anything else counts as absent.
        $seconds = null;
        $header = $reply->firstHeader('retry-after');
        if ($header !== null) {
            $seconds = RetryAfter::parse($header, $nowSec);
        }
        // Set the wait and halve the budget for 24 hours.
        $decision = $this->throttle->record($provider->sourceId, $seconds, $nowSec);
        // A throttle counts as a failure for the breaker.
        $this->breaker->recordFailure($provider->sourceId, $nowSec);
        // More than a day: pause the provider and tell a person.
        if ($decision->overLimit) {
            $this->breaker->pauseUntil($provider->sourceId, $decision->retryAtSec);
            $this->incidents->longWait($provider, $decision->waitSeconds);
        }
        return FetchOutcome::throttled($reply, $decision->retryAtSec * 1000);
    }

    /**
     * Sets the next allowed time for the host after a request.
     *
     * @param ProviderRef $provider The provider.
     * @param string $host The host.
     */
    private function markPaced(ProviderRef $provider, string $host): void
    {
        // Gap: the largest of tier, register and Crawl-delay.
        $gap = Pacer::gapMs($provider->tier, $provider->minGapMs, $this->robots->crawlDelayMs($host));
        // The gap counts from when the request finished.
        $this->pacer->mark($host, $gap, $this->clock->nowMs());
    }

    /**
     * @param CacheControl $control What the reply said about caching.
     * @param int $nowSec Current Unix seconds.
     * @return int|null When the copy stops being fresh, or null when it must always be re-checked.
     */
    private function maxAgeUntil(CacheControl $control, int $nowSec): ?int
    {
        // no-cache, or no (or zero) max-age: always re-check.
        if ($control->noCache || $control->maxAgeSeconds === null || $control->maxAgeSeconds < 1) {
            return null;
        }
        return $nowSec + $control->maxAgeSeconds;
    }

    /**
     * @param HttpReply $reply The reply.
     * @param string $name Lower-case header name.
     * @return string|null All values joined with commas, or null when absent.
     */
    private function joined(HttpReply $reply, string $name): ?string
    {
        // Header lists are stored by lower-case name.
        if (!isset($reply->headers[$name]) || $reply->headers[$name] === []) {
            return null;
        }
        return implode(',', $reply->headers[$name]);
    }

    /**
     * @param int|null $seconds Unix seconds, or null.
     * @return int|null The same time in milliseconds, or null.
     */
    private function secondsToMs(?int $seconds): ?int
    {
        // Null stays null.
        if ($seconds === null) {
            return null;
        }
        return $seconds * 1000;
    }
}
