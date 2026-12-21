<?php
/**
 * The `fetch_day` job: provider, polite fetch, snapshot, validation, removal guard, guide writer
 * (collector design sections 2 and 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;
use RuntimeException;

/**
 * Handles one provider, one channel and one schedule day. It never throws for a provider's behaviour: every
 * way a job can end is a JobResult (the table in design section 2).
 */
final class DayFetchHandler implements JobHandler
{
    /**
     * Seconds a job waits when its provider is not usable at the moment it runs (switched off between claim and run).
     */
    private const UNAVAILABLE_WAIT_SECONDS = 900;

    /**
     * @param ProviderCatalog      $catalog  The usable providers.
     * @param ProviderRegistry     $registry The adapters.
     * @param ChannelMappingLookup $mappings The channel mappings.
     * @param StepRunner           $runner   Fetches and snapshots the steps.
     * @param DayIngestor          $ingestor Parse, validate, guard and write.
     * @param SnapshotStore        $store    Marks snapshots as parsed.
     * @param FetchStateStore      $state    What was fetched when.
     * @param CircuitBreaker       $breaker  Counts a garbled reply as a failure.
     * @param MilliClock           $clock    Time.
     * @param Redactor             $redactor Hides secrets in any message before it becomes a job result (#102).
     */
    public function __construct(
        private readonly ProviderCatalog $catalog, // usable providers
        private readonly ProviderRegistry $registry, // adapters
        private readonly ChannelMappingLookup $mappings, // mappings
        private readonly StepRunner $runner, // fetch steps
        private readonly DayIngestor $ingestor, // shared steps
        private readonly SnapshotStore $store, // snapshots
        private readonly FetchStateStore $state, // fetch state
        private readonly CircuitBreaker $breaker, // breaker
        private readonly MilliClock $clock, // time
        private readonly Redactor $redactor // secret hiding
    ) {
    }

    /**
     * @param Job $job        The claimed job.
     * @param int $deadlineMs Unix milliseconds by which the handler must be finished.
     * @return JobResult How the job ended.
     */
    public function handle(Job $job, int $deadlineMs): JobResult
    {
        if ($job->kind !== JobSpec::KIND_FETCH_DAY || $job->channelId === null || $job->targetDay === null) {
            return JobResult::bury('A fetch_day job needs a channel and a day.');
        }
        $channelId = $job->channelId;
        $day = $job->targetDay;
        $now = $this->clock->now();
        // Not signed off, or no longer usable: wait, never fail (the claim filter normally stops this first).
        $ref = $this->catalog->bySourceId($job->sourceId);
        if ($ref === null) {
            return JobResult::defer('provider_not_available', $now + self::UNAVAILABLE_WAIT_SECONDS);
        }
        if (!$this->registry->has($ref->code)) {
            return JobResult::bury('No adapter is registered for this provider.');
        }
        $provider = $this->registry->get($ref->code);
        $map = $this->mappings->findActive($job->sourceId, $channelId);
        if ($map === null) {
            return JobResult::done('The channel is no longer mapped to this provider.');
        }
        // Planning is pure, so a refusal here is permanent for this job: a person must look.
        try {
            $bounds = $provider->dayBounds($day);
            $steps = $provider->planDay($map, $day);
        } catch (InvalidArgumentException | RuntimeException $problem) {
            return JobResult::bury('The adapter refused to plan the day: ' . $this->shorten($problem->getMessage()));
        }
        if ($steps === []) {
            return JobResult::bury('The adapter planned no steps for the day.');
        }
        $this->state->recordAttempt($job->sourceId, $channelId, $day, $now);
        $context = ['kind' => JobSpec::KIND_FETCH_DAY, 'channel_code' => $map->channelCode, 'target_day' => $day];
        $run = $this->runner->run($ref, $job, $steps, $context, $deadlineMs, $bounds->startAt > $now);
        if ($run->stop !== null) {
            $this->state->recordOutcome($job->sourceId, $channelId, $day, $run->label, false, null, $this->clock->now());
            return $run->stop;
        }
        if ($run->notPublished) {
            $this->state->recordOutcome($job->sourceId, $channelId, $day, FetchStateStore::OUTCOME_NOT_PUBLISHED, false, null, $this->clock->now());
            return JobResult::done('The provider has not published this day yet.');
        }
        if ($run->bodies === null || $run->snapshotIds === []) {
            return JobResult::retryLater('No reply was fetched.'); // cannot happen; a safe answer if it ever does
        }
        $primary = $run->snapshotIds[0];
        // The same replies as the last successful read, already written: nothing to do (FETCH-ETIQUETTE section 6).
        if ($run->allUnchanged && $this->alreadyWritten($job->sourceId, $channelId, $day, $primary)) {
            $this->state->recordOutcome($job->sourceId, $channelId, $day, FetchStateStore::OUTCOME_UNCHANGED, true, $primary, $this->clock->now());
            return JobResult::done('unchanged');
        }
        try {
            $report = $this->ingestor->ingest($provider, $job->sourceId, $map, $day, $run->bodies, $primary, $this->clock->now());
        } catch (RemovalHeld $held) {
            $this->state->recordOutcome($job->sourceId, $channelId, $day, FetchStateStore::OUTCOME_HELD, false, null, $this->clock->now());
            return JobResult::bury('held_for_review: ' . $this->shorten($held->getMessage()));
        } catch (ParsedDayInvalid $invalid) {
            // A garbled reply counts against the provider's breaker, like any other bad reply.
            $this->breaker->recordFailure($job->sourceId, $this->clock->now());
            $this->state->recordOutcome($job->sourceId, $channelId, $day, FetchStateStore::OUTCOME_GARBLED, false, null, $this->clock->now());
            return JobResult::retryLater('garbled reply: ' . $this->shorten($invalid->getMessage()));
        }
        foreach ($run->snapshotIds as $id) {
            $this->store->markParsed($id, $provider->parserVersion());
        }
        $this->state->recordOutcome($job->sourceId, $channelId, $day, FetchStateStore::OUTCOME_OK, true, $primary, $this->clock->now());
        return JobResult::done('inserted=' . $report->inserted . ' updated=' . $report->updated . ' unchanged=' . $report->unchanged . ' withdrawn=' . $report->withdrawn);
    }

    /**
     * True when this very snapshot was already read and written for the channel and day.
     *
     * @param int    $sourceId  Provider.
     * @param int    $channelId Channel.
     * @param string $day       Schedule day.
     * @param int    $snapshotId The snapshot behind the first step.
     * @return bool Whether the write can be skipped.
     */
    private function alreadyWritten(int $sourceId, int $channelId, string $day, int $snapshotId): bool
    {
        $row = $this->state->find($sourceId, $channelId, $day);
        if ($row === null || $row['last_success_at'] === null || $row['last_snapshot_id'] !== $snapshotId) {
            return false;
        }
        return $row['last_outcome'] === FetchStateStore::OUTCOME_OK || $row['last_outcome'] === FetchStateStore::OUTCOME_UNCHANGED;
    }

    /**
     * @param string $text A message.
     * @return string At most 200 characters, with control characters removed.
     */
    private function shorten(string $text): string
    {
        // Secrets and address queries go first, so the cut below can never leave half a secret behind (#102).
        $clean = preg_replace('/[\x00-\x1F\x7F]/', ' ', $this->redactor->message($text));
        if ($clean === null) {
            $clean = '';
        }
        return mb_substr($clean, 0, 200, 'UTF-8');
    }
}
