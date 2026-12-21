<?php
/**
 * The `discover` job: ask a provider which services it knows for one mapped channel (collector design section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Epg\ChannelSourceMapRepository;
use RuntimeException;

/**
 * Fetches the provider's service list for one channel and records the matching service's facts in that
 * channel's mapping options. CHOICE (safest reading of the design): only an EXISTING mapping is ever changed, and
 * only when the service's bearer is exactly the mapping's channel reference. Services that match nothing are
 * counted, never turned into channels (admins curate channels). The planner does not queue discovery; a person or
 * "run now" does.
 */
final class DiscoveryHandler implements JobHandler
{
    /**
     * Seconds a job waits when its provider is not usable at the moment it runs.
     */
    private const UNAVAILABLE_WAIT_SECONDS = 900;

    /**
     * @param ProviderCatalog            $catalog  The usable providers.
     * @param ProviderRegistry           $registry The adapters.
     * @param ChannelMappingLookup       $mappings The channel mappings.
     * @param StepRunner                 $runner   Fetches and snapshots the steps.
     * @param ChannelSourceMapRepository $maps     Writes the mapping options.
     * @param DatabaseGateway            $gateway The database (the channel's broadcast ids).
     * @param SnapshotStore              $store    Marks snapshots as parsed.
     * @param CircuitBreaker             $breaker  Counts a garbled reply as a failure.
     * @param MilliClock                 $clock    Time.
     * @param Redactor                   $redactor Hides secrets in any message before it becomes a job result (#102).
     */
    public function __construct(
        private readonly ProviderCatalog $catalog, // usable providers
        private readonly ProviderRegistry $registry, // adapters
        private readonly ChannelMappingLookup $mappings, // mappings
        private readonly StepRunner $runner, // fetch steps
        private readonly ChannelSourceMapRepository $maps, // mapping writer
        private readonly DatabaseGateway $gateway, // database
        private readonly SnapshotStore $store, // snapshots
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
        if ($job->kind !== JobSpec::KIND_DISCOVER || $job->channelId === null) {
            return JobResult::bury('A discover job needs a channel.');
        }
        $now = $this->clock->now();
        $ref = $this->catalog->bySourceId($job->sourceId);
        if ($ref === null) {
            return JobResult::defer('provider_not_available', $now + self::UNAVAILABLE_WAIT_SECONDS);
        }
        if (!$this->registry->has($ref->code)) {
            return JobResult::bury('No adapter is registered for this provider.');
        }
        $provider = $this->registry->get($ref->code);
        if (!$provider->capabilities()->hasDiscovery) {
            return JobResult::bury('This provider has no discovery.');
        }
        $map = $this->mappings->findActive($job->sourceId, $job->channelId);
        if ($map === null) {
            return JobResult::done('The channel is no longer mapped to this provider.');
        }
        try {
            $steps = $provider->planDiscovery(new DiscoveryContext($job->sourceId, $map->channelCode, $this->discoveryFacts($job->channelId, $map)));
        } catch (InvalidArgumentException | RuntimeException $problem) {
            // Includes an SPI host that is not in the register: permanent until the register changes.
            return JobResult::bury($this->shorten($problem->getMessage()));
        }
        if ($steps === []) {
            return JobResult::bury('The adapter planned no discovery steps.');
        }
        $context = ['kind' => JobSpec::KIND_DISCOVER, 'channel_code' => $map->channelCode];
        $run = $this->runner->run($ref, $job, $steps, $context, $deadlineMs, false);
        if ($run->stop !== null) {
            return $run->stop;
        }
        if ($run->bodies === null) {
            return JobResult::retryLater('No reply was fetched.');
        }
        try {
            $result = $provider->parseDiscovery($run->bodies);
        } catch (InvalidArgumentException | RuntimeException $problem) {
            $this->breaker->recordFailure($job->sourceId, $this->clock->now());
            return JobResult::retryLater('garbled reply: ' . $this->shorten($problem->getMessage()));
        }
        $matched = 0;
        $unmatched = 0;
        foreach ($result->services as $service) {
            if ($service->bearer === $map->sourceChannelRef) {
                $this->record($job, $map, $service);
                $matched++;
            } else {
                $unmatched++;
            }
        }
        foreach ($run->snapshotIds as $id) {
            $this->store->markParsed($id, $provider->parserVersion());
        }
        return JobResult::done('discovery: matched=' . $matched . ' unmatched=' . $unmatched);
    }

    /**
     * @param int            $channelId The channel.
     * @param ChannelMapping $map       Its mapping.
     * @return array<string, string> The text facts an adapter may need: the channel's broadcast ids and the mapping options.
     */
    private function discoveryFacts(int $channelId, ChannelMapping $map): array
    {
        $facts = [];
        $json = $this->gateway->fetchValue('SELECT `broadcast_ids_json` FROM `channels` WHERE `id` = ?', [$channelId]);
        if (is_string($json) && $json !== '') {
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                foreach ($decoded as $key => $value) {
                    if (is_string($value)) {
                        $facts[(string) $key] = $value;
                    }
                }
            }
        }
        // Mapping options win, so a host written by an admin is what the adapter sees.
        foreach ($map->options as $key => $value) {
            if (is_string($value)) {
                $facts[(string) $key] = $value;
            }
        }
        return $facts;
    }

    /**
     * Writes the matched service into the channel's mapping options, keeping every other field of the mapping.
     *
     * @param Job               $job     The job.
     * @param ChannelMapping    $map     The mapping.
     * @param DiscoveredService $service The matching service.
     */
    private function record(Job $job, ChannelMapping $map, DiscoveredService $service): void
    {
        if ($job->channelId === null) {
            return; // checked by handle(); keeps the types honest
        }
        $row = $this->maps->find($job->channelId, $job->sourceId);
        if ($row === null) {
            return;
        }
        $options = array_merge($map->options, $service->options);
        $options['service_ref'] = $service->serviceRef;
        $name = null;
        if ($row['source_channel_name'] !== null) {
            $name = (string) $row['source_channel_name'];
        }
        $rank = null;
        if ($row['rank'] !== null) {
            $rank = (int) $row['rank'];
        }
        $this->maps->set($job->channelId, $job->sourceId, (string) $row['source_channel_ref'], $name, $rank, (int) $row['is_enabled'] === 1, $options, $this->clock->now());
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
