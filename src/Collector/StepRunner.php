<?php
/**
 * Fetches the steps of one job politely, stores each reply as a snapshot and maps failures to job results
 * (collector design section 5, "Shared work done by DayFetchHandler, not by adapters").
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Used by the day handler and the discovery handler, so both behave the same towards a provider.
 */
final class StepRunner
{
    /**
     * Seconds a blocked or legally held provider's job waits before it is looked at again (the provider is switched
     * off meanwhile, so the claim filter keeps the job from running).
     */
    public const BLOCKED_WAIT_SECONDS = 3600;

    /**
     * Seconds to wait when a provider deferred a job and gave no time (budget, pacing and the like).
     */
    public const DEFER_WAIT_SECONDS = 300;

    /**
     * Seconds to wait when the job's own time ran out.
     */
    public const DEADLINE_WAIT_SECONDS = 60;

    /**
     * @param PoliteFetcher $fetcher  The polite fetcher.
     * @param SnapshotStore $store    Where replies are kept.
     * @param HttpCache     $cache    The conditional-request cache.
     * @param Redactor      $redactor Hides secrets in addresses.
     * @param MilliClock    $clock    Time.
     */
    public function __construct(
        private readonly PoliteFetcher $fetcher, // polite fetcher
        private readonly SnapshotStore $store, // snapshots
        private readonly HttpCache $cache, // cache
        private readonly Redactor $redactor, // secret hiding
        private readonly MilliClock $clock // time
    ) {
    }

    /**
     * @param ProviderRef          $provider   The provider.
     * @param Job                  $job        The claimed job (its id is written on each snapshot).
     * @param list<FetchStep>      $steps      What to fetch, in order.
     * @param array<string,string> $context    Snapshot context: kind, channel_code, target_day (the step name is added).
     * @param int                  $deadlineMs Unix milliseconds by which everything must be over.
     * @param bool                 $futureDay  True when a 404 means "not published yet".
     * @return StepRunResult The bodies, or how the job must end instead.
     */
    public function run(ProviderRef $provider, Job $job, array $steps, array $context, int $deadlineMs, bool $futureDay): StepRunResult
    {
        $bodies = []; // step name => body
        $ids = []; // snapshot ids in step order
        $unchanged = true; // becomes false when any step brought something new
        foreach ($steps as $step) {
            $outcome = $this->fetcher->fetch($provider, $step, $deadlineMs, $futureDay);
            if ($outcome->kind === OutcomeKind::Ok) {
                $stored = $this->storeOk($provider, $job, $step, $outcome, $context);
                $bodies[$step->name] = $stored['body'];
                $ids[] = $stored['id'];
                if (!$outcome->unchanged) {
                    $unchanged = false;
                }
                continue;
            }
            if ($outcome->kind === OutcomeKind::NotModified && $outcome->snapshotId !== null) {
                $reused = $this->reuse($provider, $step, $outcome->snapshotId);
                if ($reused instanceof JobResult) {
                    return new StepRunResult($reused, 'snapshot_missing', false, null, [], false);
                }
                $bodies[$step->name] = $reused;
                $ids[] = $outcome->snapshotId;
                continue;
            }
            if ($outcome->kind === OutcomeKind::NotPublished) {
                return new StepRunResult(null, FetchStateStore::OUTCOME_NOT_PUBLISHED, true, null, [], false);
            }
            return new StepRunResult($this->stopFor($outcome), $outcome->kind->value, false, null, [], false);
        }
        return new StepRunResult(null, '', false, new FetchedBodies($bodies), $ids, $unchanged);
    }

    /**
     * Stores a new reply (or reuses the snapshot of an identical one) and returns its body and snapshot id.
     *
     * @param ProviderRef          $provider The provider.
     * @param Job                  $job      The claimed job.
     * @param FetchStep            $step     The step.
     * @param FetchOutcome         $outcome  An Ok outcome.
     * @param array<string,string> $context  Snapshot context.
     * @return array{body: string, id: int} The body and its snapshot id.
     */
    private function storeOk(ProviderRef $provider, Job $job, FetchStep $step, FetchOutcome $outcome, array $context): array
    {
        $body = '';
        if ($outcome->body !== null) {
            $body = $outcome->body;
        }
        // An identical reply already has a snapshot (the fetcher found it by hash): nothing new to store.
        if ($outcome->unchanged && $outcome->snapshotId !== null) {
            return ['body' => $body, 'id' => $outcome->snapshotId];
        }
        $withStep = $context;
        $withStep['step'] = $step->name;
        $status = 200;
        if ($outcome->status !== null) {
            $status = $outcome->status;
        }
        // The store redacts the address and the body itself (design section 3).
        $snapshot = $this->store->put(
            new SnapshotContext($provider->sourceId, $step->url, $job->id, $withStep, $provider->policy->redactParams),
            $status,
            $outcome->contentType,
            $body
        );
        // Point the cache at it, so the next identical reply is recognised.
        $this->cache->recordSnapshot($provider->sourceId, $this->redactor->url($step->url, $provider->policy->redactParams), $snapshot->id);
        return ['body' => $body, 'id' => $snapshot->id];
    }

    /**
     * Reads back the stored copy for a "not modified" or "still fresh" answer.
     *
     * @param ProviderRef $provider   The provider.
     * @param FetchStep   $step       The step.
     * @param int         $snapshotId The snapshot to reuse.
     * @return string|JobResult The body, or a retry result when the stored copy is gone or damaged.
     */
    private function reuse(ProviderRef $provider, FetchStep $step, int $snapshotId): string|JobResult
    {
        try {
            return $this->store->read($snapshotId);
        } catch (SnapshotException) {
            // Forget the cache entry so the next try asks the provider for a whole new copy.
            $this->cache->forget($provider->sourceId, $this->redactor->url($step->url, $provider->policy->redactParams));
            return JobResult::retryLater('The stored copy of a cached reply was missing or damaged.', $this->clock->now() + 1);
        }
    }

    /**
     * Maps a fetch outcome that is not a success to the job's ending (the design table in section 2).
     *
     * @param FetchOutcome $outcome The outcome.
     * @return JobResult How the job ends.
     */
    private function stopFor(FetchOutcome $outcome): JobResult
    {
        $now = $this->clock->now();
        $reason = 'unknown';
        if ($outcome->reason !== null) {
            $reason = $outcome->reason;
        }
        $retryAt = null; // seconds
        if ($outcome->retryAtMs !== null) {
            $retryAt = intdiv($outcome->retryAtMs + 999, 1000); // round up, never earlier than asked
        }
        if ($outcome->kind === OutcomeKind::Throttled) {
            return JobResult::retryLater('throttled: ' . $reason, $retryAt);
        }
        if ($outcome->kind === OutcomeKind::Transient) {
            return JobResult::retryLater('transient: ' . $reason);
        }
        if ($outcome->kind === OutcomeKind::Blocked || $outcome->kind === OutcomeKind::Legal) {
            return JobResult::defer($outcome->kind->value . ': ' . $reason, $now + self::BLOCKED_WAIT_SECONDS);
        }
        if ($outcome->kind === OutcomeKind::Refused) {
            return JobResult::bury('refused: ' . $reason);
        }
        // Deferred: the provider is off, paused, out of budget, pacing or out of time. Not a failure.
        $wait = $now + self::DEFER_WAIT_SECONDS;
        if ($reason === 'deadline') {
            $wait = $now + self::DEADLINE_WAIT_SECONDS;
        }
        if ($retryAt !== null) {
            $wait = max($retryAt, $now + 1);
        }
        return JobResult::defer('deferred: ' . $reason, $wait);
    }
}
