<?php
/**
 * Decides which days are due for a fetch and queues them (collector design section 2, RefreshPlanner;
 * FETCH-ETIQUETTE section 3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use DateTimeImmutable;
use DateTimeZone;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\SettingsRepository;
use Random\Randomizer;

/**
 * Plans at most once every 15 minutes (the gate is a `locks` row that expires after 15 minutes, so it needs no new
 * table). For each allowed provider and each enabled, active channel mapping, a day is due when its last successful
 * read is older than the rhythm for that day:
 *
 * | Day (provider's own zone)           | Refetch after |
 * |-------------------------------------|---------------|
 * | today, tomorrow                     | 6 hours       |
 * | days 2 to 7                         | 24 hours      |
 * | day 8 up to the reach               | 48 hours      |
 * | yesterday                           | once, after the day ended (a correction) |
 *
 * The reach is the smaller of `served.ahead_days` and the adapter's `maxDaysAhead`. Past days older than yesterday
 * are the gap finder's job. CHOICES, all on the safe side: a failed day is not planned again for an hour; a day that
 * has an open dead letter is not planned at all until a person resolves it (otherwise a poison job would be
 * re-queued for ever); yesterday's correction happens only when the day was fetched before it ended.
 */
final class RefreshPlanner
{
    /**
     * The name of the `locks` row that makes planning happen at most every 15 minutes.
     */
    public const GATE = 'collector.planner';

    /**
     * Seconds between plans.
     */
    public const INTERVAL_SECONDS = 900;

    /**
     * Seconds a failed or unfinished attempt must be old before the day is planned again.
     */
    public const RETRY_GAP_SECONDS = 3600;

    /**
     * Most jobs one plan adds (the rest wait for the next plan, which then runs on the next worker run).
     */
    public const MAX_JOBS_PER_PLAN = 1000;

    /**
     * Seconds after 02:00 UTC at which the daily gap scan becomes due, at most (30 minutes).
     */
    public const GAP_SCAN_SPREAD_SECONDS = 1800;

    /**
     * Seconds from midnight UTC to the earliest gap scan time (02:00).
     */
    public const GAP_SCAN_START_SECONDS = 7200;

    /**
     * First hour of the window for a first back-fill, in the provider's own time (01:00).
     */
    private const WINDOW_START_HOUR = 1;

    /**
     * Last hour of the window (06:00, exclusive).
     */
    private const WINDOW_END_HOUR = 6;

    /**
     * Name of the planner gate's owner text (any fixed text works).
     */
    private const GATE_OWNER = 'planner';

    /**
     * @param DatabaseGateway    $gateway  The database.
     * @param JobQueue           $queue    Where jobs are queued.
     * @param SettingsRepository $settings Reads `served.ahead_days`.
     * @param ProviderRegistry   $registry The adapters (zone and reach of each provider).
     * @param ProviderCatalog    $catalog  The usable providers.
     * @param FetchStateStore    $state    What was fetched when.
     * @param WorkerLock         $locks    The gate.
     * @param Randomizer         $random   Spreads first back-fills.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway, // database
        private readonly JobQueue $queue, // queue
        private readonly SettingsRepository $settings, // settings
        private readonly ProviderRegistry $registry, // adapters
        private readonly ProviderCatalog $catalog, // providers
        private readonly FetchStateStore $state, // fetch state
        private readonly WorkerLock $locks, // gate
        private readonly Randomizer $random // jitter
    ) {
    }

    /**
     * Queues every fetch that is due, unless a plan ran in the last 15 minutes.
     *
     * @param int       $now        Current time, Unix seconds.
     * @param list<int> $allowedIds Providers that may be worked for now (others are left alone).
     * @return int How many jobs were added.
     */
    public function planIfDue(int $now, array $allowedIds): int
    {
        if ($allowedIds === []) {
            return 0;
        }
        // The gate: acquired only when no plan ran in the last 15 minutes.
        if (!$this->locks->tryAcquire(self::GATE, self::GATE_OWNER, $now, self::INTERVAL_SECONDS)) {
            return 0;
        }
        $added = 0;
        $truncated = false;
        foreach ($allowedIds as $sourceId) {
            $ref = $this->catalog->bySourceId($sourceId);
            if ($ref === null || !$this->registry->has($ref->code)) {
                continue;
            }
            $room = self::MAX_JOBS_PER_PLAN - $added;
            if ($room < 1) {
                $truncated = true;
                break;
            }
            $count = $this->planSource($ref, $this->registry->get($ref->code), $now, $room);
            $added += $count;
            if ($count >= $room) {
                $truncated = true;
            }
        }
        if ($truncated) {
            // More is due than one plan may add: open the gate so the next run carries on.
            $this->locks->release(self::GATE, self::GATE_OWNER);
        }
        return $added;
    }

    /**
     * Queues today's gap scan when it is due and has not been queued yet.
     *
     * The time is 02:00 UTC plus 0 to 30 minutes. The "random" part is worked out from the date, so it is the same
     * for every run on that day (a fresh random number on each run would make the time wander). One scan per UTC day:
     * any `gap_scan` job already carrying today's date, in any state, means it is done.
     *
     * @param int       $now        Current time, Unix seconds.
     * @param list<int> $allowedIds Providers that may be worked for now. The scan job is attached to the first one so
     *                              the worker can claim it; with none allowed there is nothing to scan for.
     * @return bool True when a job was queued now.
     */
    public function queueGapScanIfDue(int $now, array $allowedIds): bool
    {
        if ($allowedIds === []) {
            return false;
        }
        $today = gmdate('Y-m-d', $now);
        $midnight = $now - ($now % 86400);
        $spread = crc32($today) % (self::GAP_SCAN_SPREAD_SECONDS + 1);
        if ($now < $midnight + self::GAP_SCAN_START_SECONDS + $spread) {
            return false;
        }
        $existing = (int) $this->gateway->fetchValue(
            'SELECT COUNT(*) FROM `jobs` WHERE `kind` = ? AND `target_day` = ?',
            [JobSpec::KIND_GAP_SCAN, $today],
        );
        if ($existing > 0) {
            return false;
        }
        $result = $this->queue->enqueue(new JobSpec(JobSpec::KIND_GAP_SCAN, $allowedIds[0], null, $today, JobSpec::PRIORITY_GAP, null), $now);
        return $result->outcome === EnqueueOutcome::Added;
    }

    /**
     * @param ProviderRef $ref      The provider.
     * @param Provider    $provider Its adapter.
     * @param int         $now      Current time.
     * @param int         $room     Most jobs this provider may add now.
     * @return int Jobs added.
     */
    private function planSource(ProviderRef $ref, Provider $provider, int $now, int $room): int
    {
        $caps = $provider->capabilities();
        $zone = new DateTimeZone($caps->timeZone);
        $reach = min($this->settings->getInt('served.ahead_days'), $caps->maxDaysAhead);
        $channels = $this->channelIds($ref->sourceId);
        if ($channels === []) {
            return 0;
        }
        $today = (new DateTimeImmutable('@' . $now))->setTimezone($zone)->setTime(0, 0);
        $days = []; // offset => YYYY-MM-DD
        for ($offset = -1; $offset <= $reach; $offset++) {
            $days[$offset] = $this->shiftDay($today, $offset);
        }
        $rows = $this->state->window($ref->sourceId, $days[-1], $days[$reach]);
        $open = $this->openKeys($ref->sourceId);
        $parked = $this->parkedKeys($ref->sourceId);
        $added = 0;
        // Nearer days first, so a capped plan still gets the most useful days queued.
        for ($offset = 0; $offset <= $reach; $offset++) {
            foreach ($channels as $channelId) {
                if ($added >= $room) {
                    return $added;
                }
                $added += $this->planDay($ref, $zone, $channelId, $offset, $days[$offset], $rows, $open, $parked, $now);
            }
        }
        // Yesterday's single correction fetch comes last: it is the least urgent.
        foreach ($channels as $channelId) {
            if ($added >= $room) {
                return $added;
            }
            $added += $this->planDay($ref, $zone, $channelId, -1, $days[-1], $rows, $open, $parked, $now);
        }
        return $added;
    }

    /**
     * @param ProviderRef                         $ref       The provider.
     * @param DateTimeZone                        $zone      The provider's time zone.
     * @param int                                 $channelId The channel.
     * @param int                                 $offset    Days from today (-1 is yesterday).
     * @param string                              $day       The day as YYYY-MM-DD.
     * @param array<string, array{last_attempt_at: int|null, last_success_at: int|null, last_outcome: string|null, last_snapshot_id: int|null}> $rows Fetch state by "channel:day".
     * @param array<string, bool>                 $open      Dedupe keys of jobs already open.
     * @param array<string, bool>                 $parked    "channel:day" keys with an open dead letter.
     * @param int                                 $now       Current time.
     * @return int 1 when a job was added, otherwise 0.
     */
    private function planDay(ProviderRef $ref, DateTimeZone $zone, int $channelId, int $offset, string $day, array $rows, array $open, array $parked, int $now): int
    {
        $key = $channelId . ':' . $day;
        if (array_key_exists($key, $parked)) {
            return 0; // a person must look at this day first
        }
        $spec = new JobSpec(JobSpec::KIND_FETCH_DAY, $ref->sourceId, $channelId, $day, JobSpec::PRIORITY_PLANNER, null);
        if (array_key_exists($spec->dedupeKey(), $open)) {
            return 0; // already queued or running
        }
        $row = null;
        if (array_key_exists($key, $rows)) {
            $row = $rows[$key];
        }
        $dayEnd = $this->dayEnd($day, $zone);
        if (!$this->isDue($offset, $row, $now, $dayEnd)) {
            return 0;
        }
        $notBefore = null;
        if ($row === null && $offset >= 2) {
            $notBefore = $this->backfillTime($zone, $now);
        }
        $result = $this->queue->enqueue($spec, $now, $notBefore);
        if ($result->outcome === EnqueueOutcome::Added) {
            return 1;
        }
        return 0;
    }

    /**
     * @param int                                                                                                      $offset Days from today.
     * @param array{last_attempt_at: int|null, last_success_at: int|null, last_outcome: string|null, last_snapshot_id: int|null}|null $row Fetch state, or null.
     * @param int                                                                                                      $now    Current time.
     * @param int                                                                                                      $dayEnd When the day ended, Unix seconds.
     * @return bool Whether the day should be queued.
     */
    private function isDue(int $offset, ?array $row, int $now, int $dayEnd): bool
    {
        // A recent attempt of any kind is left alone for a while (a failed day is not hammered).
        if ($row !== null && $row['last_attempt_at'] !== null && $now - $row['last_attempt_at'] < self::RETRY_GAP_SECONDS) {
            return false;
        }
        if ($offset < 0) {
            // Yesterday: one correction, only when it was last read before the day ended.
            if ($row === null || $row['last_success_at'] === null) {
                return false;
            }
            return $row['last_success_at'] < $dayEnd && $now >= $dayEnd;
        }
        if ($row === null || ($row['last_success_at'] === null && $row['last_attempt_at'] === null)) {
            return true; // never fetched
        }
        $reference = $row['last_success_at']; // when the day was last read
        if ($row['last_outcome'] === FetchStateStore::OUTCOME_NOT_PUBLISHED && $row['last_attempt_at'] !== null) {
            // "Not published yet" is a normal answer: ask again at the next scheduled refresh, not at once.
            $reference = $row['last_attempt_at'];
            if ($row['last_success_at'] !== null && $row['last_success_at'] > $reference) {
                $reference = $row['last_success_at'];
            }
        }
        if ($reference === null) {
            return true; // attempted before, never read, and the attempt is older than the retry gap
        }
        return $now - $reference >= $this->interval($offset);
    }

    /**
     * @param int $offset Days from today (0 or more).
     * @return int Seconds after which the day is read again.
     */
    private function interval(int $offset): int
    {
        if ($offset <= 1) {
            return 6 * 3600;
        }
        if ($offset <= 7) {
            return 24 * 3600;
        }
        return 48 * 3600;
    }

    /**
     * A random time inside the 01:00 to 06:00 window of the provider's own day. Inside the window it is from now to
     * the window's end; after the window it is tomorrow's window.
     *
     * @param DateTimeZone $zone The provider's zone.
     * @param int          $now  Current time.
     * @return int Unix seconds.
     */
    private function backfillTime(DateTimeZone $zone, int $now): int
    {
        $local = (new DateTimeImmutable('@' . $now))->setTimezone($zone);
        $start = $local->setTime(self::WINDOW_START_HOUR, 0)->getTimestamp();
        $end = $local->setTime(self::WINDOW_END_HOUR, 0)->getTimestamp();
        if ($now >= $end) {
            // Tomorrow's window.
            $tomorrow = $local->modify('+1 day');
            $start = $tomorrow->setTime(self::WINDOW_START_HOUR, 0)->getTimestamp();
            $end = $tomorrow->setTime(self::WINDOW_END_HOUR, 0)->getTimestamp();
        } elseif ($now > $start) {
            $start = $now; // inside the window: spread over what is left of it
        }
        if ($end <= $start) {
            return $now;
        }
        return $this->random->getInt($start, $end - 1);
    }

    /**
     * @param DateTimeImmutable $midnight Local midnight of today.
     * @param int               $offset   Days to add (may be negative).
     * @return string The day as YYYY-MM-DD.
     */
    private function shiftDay(DateTimeImmutable $midnight, int $offset): string
    {
        $text = (string) $offset;
        if ($offset >= 0) {
            $text = '+' . $text;
        }
        return $midnight->modify($text . ' day')->format('Y-m-d');
    }

    /**
     * @param string       $day  The day as YYYY-MM-DD.
     * @param DateTimeZone $zone The provider's zone.
     * @return int Unix seconds when the day ends in that zone.
     */
    private function dayEnd(string $day, DateTimeZone $zone): int
    {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $day, $zone);
        if ($start === false) {
            return PHP_INT_MAX;
        }
        return $start->modify('+1 day')->getTimestamp();
    }

    /**
     * @param int $sourceId Provider.
     * @return list<int> Active channels with this provider switched on, in id order.
     */
    private function channelIds(int $sourceId): array
    {
        $rows = $this->gateway->fetchAll(
            'SELECT m.`channel_id` AS `channel_id` FROM `channel_source_map` m INNER JOIN `channels` c ON c.`id` = m.`channel_id` '
            . 'WHERE m.`source_id` = ? AND m.`is_enabled` = ? AND c.`status` = ? ORDER BY m.`channel_id`',
            [$sourceId, 1, 'active'],
        );
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row['channel_id'];
        }
        return $ids;
    }

    /**
     * @param int $sourceId Provider.
     * @return array<string, bool> Dedupe keys of this provider's open fetch jobs.
     */
    private function openKeys(int $sourceId): array
    {
        $rows = $this->gateway->fetchAll(
            'SELECT `dedupe_key` FROM `jobs` WHERE `source_id` = ? AND `kind` = ? AND `dedupe_key` IS NOT NULL',
            [$sourceId, JobSpec::KIND_FETCH_DAY],
        );
        $keys = [];
        foreach ($rows as $row) {
            $keys[(string) $row['dedupe_key']] = true;
        }
        return $keys;
    }

    /**
     * @param int $sourceId Provider.
     * @return array<string, bool> "channel:day" keys that have an unresolved dead letter.
     */
    private function parkedKeys(int $sourceId): array
    {
        $rows = $this->gateway->fetchAll(
            'SELECT `channel_id`, `target_day` FROM `dead_letters` WHERE `source_id` = ? AND `kind` = ? AND `resolved_at` IS NULL AND `channel_id` IS NOT NULL AND `target_day` IS NOT NULL',
            [$sourceId, JobSpec::KIND_FETCH_DAY],
        );
        $keys = [];
        foreach ($rows as $row) {
            $keys[(int) $row['channel_id'] . ':' . (string) $row['target_day']] = true;
        }
        return $keys;
    }
}
