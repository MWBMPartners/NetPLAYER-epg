<?php
/**
 * Replays a stored reply through the same parse, validate, guard and write steps as a fresh fetch.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Database\DatabaseGateway;

/**
 * The real SnapshotIngester (collector design section 3, "Replayer"). It makes no network request: it finds the
 * adapter and the channel mapping from the snapshot's own context, rebuilds the day's bodies from the stored
 * snapshots, and runs DayIngestor. The time it passes on is the time the reply was originally fetched, so replaying
 * a snapshot that was already written changes nothing (the merge engine only rewrites rows whose content changed).
 *
 * Limit: only `fetch_day` snapshots can be replayed. A day made of several steps needs every step's snapshot to
 * belong to the same job, which is how they are stored.
 */
final class DaySnapshotIngester implements SnapshotIngester
{
    /**
     * @param DatabaseGateway      $gateway  The database (source codes and sibling snapshots).
     * @param SnapshotStore        $store    Where the replies are kept.
     * @param ProviderRegistry     $registry The adapters.
     * @param ChannelMappingLookup $mappings The channel mappings.
     * @param DayIngestor          $ingestor The shared parse, validate, guard and write steps.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway, // database
        private readonly SnapshotStore $store, // snapshots
        private readonly ProviderRegistry $registry, // adapters
        private readonly ChannelMappingLookup $mappings, // mappings
        private readonly DayIngestor $ingestor // shared steps
    ) {
    }

    /**
     * @param Snapshot $snapshot The index row of the stored reply.
     * @param string   $body     The stored reply body (already read and hash-checked).
     * @return IngestReport What was written.
     * @throws SnapshotException    When the snapshot cannot be replayed (not a day, unknown adapter or channel, a step missing).
     * @throws ParsedDayInvalid     When the adapter or the validator refuses the stored reply.
     * @throws RemovalHeld          When the removal guard holds the day.
     */
    public function ingest(Snapshot $snapshot, string $body): IngestReport
    {
        if (!isset($snapshot->context['kind']) || $snapshot->context['kind'] !== JobSpec::KIND_FETCH_DAY) {
            throw new SnapshotException('Only a stored day reply can be replayed.');
        }
        if (!isset($snapshot->context['channel_code'], $snapshot->context['target_day'])) {
            throw new SnapshotException('The snapshot does not say which channel and day it is for.');
        }
        $code = $this->sourceCode($snapshot->sourceId);
        if ($code === null || !$this->registry->has($code)) {
            throw new SnapshotException('No adapter is known for the snapshot\'s provider.');
        }
        $provider = $this->registry->get($code);
        $map = $this->mappings->findByChannelCode($snapshot->sourceId, $snapshot->context['channel_code']);
        if ($map === null) {
            throw new SnapshotException('The snapshot\'s channel is not mapped to its provider.');
        }
        $day = $snapshot->context['target_day'];
        $steps = $provider->planDay($map, $day);
        // Find each step's snapshot. The one handed in is used as it is; the others come from the same job.
        $mine = '';
        if (isset($snapshot->context['step'])) {
            $mine = $snapshot->context['step'];
        }
        $siblings = $this->siblings($snapshot);
        $bodies = [];
        $ids = [$snapshot->id];
        foreach ($steps as $step) {
            if ($step->name === $mine || (count($steps) === 1 && $mine === '')) {
                $bodies[$step->name] = $body;
                continue;
            }
            if (!array_key_exists($step->name, $siblings)) {
                throw new SnapshotException('A step of this day has no stored reply to replay.');
            }
            $bodies[$step->name] = $this->store->read($siblings[$step->name]);
            $ids[] = $siblings[$step->name];
        }
        $report = $this->ingestor->ingest($provider, $snapshot->sourceId, $map, $day, new FetchedBodies($bodies), $snapshot->id, $snapshot->fetchedAt);
        foreach ($ids as $id) {
            $this->store->markParsed($id, $provider->parserVersion());
        }
        return $report;
    }

    /**
     * @param int $sourceId The `sources.id`.
     * @return string|null The code, or null.
     */
    private function sourceCode(int $sourceId): ?string
    {
        $code = $this->gateway->fetchValue('SELECT `code` FROM `sources` WHERE `id` = ?', [$sourceId]);
        if ($code === null) {
            return null;
        }
        return (string) $code;
    }

    /**
     * @param Snapshot $snapshot The snapshot.
     * @return array<string, int> Step name => snapshot id for the other snapshots of the same job (newest wins).
     */
    private function siblings(Snapshot $snapshot): array
    {
        if ($snapshot->jobId === null) {
            return [];
        }
        $rows = $this->gateway->fetchAll(
            'SELECT `id`, `context_json` FROM `snapshots` WHERE `job_id` = ? AND `id` <> ? ORDER BY `id` DESC',
            [$snapshot->jobId, $snapshot->id],
        );
        $found = [];
        foreach ($rows as $row) {
            if ($row['context_json'] === null) {
                continue;
            }
            $context = json_decode((string) $row['context_json'], true);
            if (!is_array($context) || !isset($context['step']) || !is_string($context['step'])) {
                continue;
            }
            if (!array_key_exists($context['step'], $found)) {
                $found[$context['step']] = (int) $row['id']; // newest first, so the first seen wins
            }
        }
        return $found;
    }
}
