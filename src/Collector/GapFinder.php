<?php
/**
 * Nightly gap finder: queues fetch jobs for days that have holes in the guide (docs/COLLECTOR-DESIGN.md section 4).
 *
 * Only the DatabaseGateway interface is used, with bound parameters. It never writes airings: it only queues
 * `fetch_day` jobs, and the merge rules decide which source wins.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use DateTimeImmutable;
use DateTimeZone;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\SettingsRepository;
use NetPlayerEpg\Epg\ResolvedAiringRepository;

/**
 * Finds uncovered spans in `resolved_airings`, maps them to each provider's local days and queues the fetches.
 */
final class GapFinder
{
    /**
     * Days back the scan looks (code constant, decisions D-015 and D-023).
     */
    public const LOOKBACK_DAYS = 7;

    /**
     * An hour with no coverage at all is always a gap, even when the minimum gap setting is longer.
     */
    private const HOUR_SECONDS = 3600;

    /**
     * The audit action name for one scan.
     */
    private const AUDIT_ACTION = 'collector.gap_scan';

    /**
     * @param DatabaseGateway         $gateway  The database (mappings, sources, audit log).
     * @param JobQueue                $queue    Where jobs are queued; it dedupes and enforces its own caps.
     * @param SettingsRepository      $settings Reads `gaps.*` and `served.ahead_days`.
     * @param ProviderRegistry        $registry The adapters, for each provider's zone, reach and day bounds.
     * @param ResolvedAiringRepository $airings Reads the guide as it is now.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway,
        private readonly JobQueue $queue,
        private readonly SettingsRepository $settings,
        private readonly ProviderRegistry $registry,
        private readonly ResolvedAiringRepository $airings,
    ) {
    }

    /**
     * Runs one scan.
     *
     * @param int $now Current time, Unix seconds.
     * @return GapReport The counts.
     */
    public function scan(int $now): GapReport
    {
        $ahead = $this->settings->getInt('served.ahead_days'); // 1 to 14
        $minGap = $this->settings->getInt('gaps.min_gap_minutes') * 60; // seconds
        if ($minGap > self::HOUR_SECONDS) {
            $minGap = self::HOUR_SECONDS; // a whole empty hour is always a gap
        }
        if ($minGap < 60) {
            $minGap = 60; // a zero or negative setting would flag every second
        }
        $cap = $this->settings->getInt('gaps.max_jobs_per_scan');
        $pairs = $this->mappings($now); // channel id => list of [source id, code]
        $noProvider = 0; // mappings with no adapter
        $candidates = []; // every day that needs a fetch, before the cap
        $gapCount = 0;
        $outOfReach = 0;
        $channelCount = 0;
        foreach ($pairs as $channelId => $sources) {
            $plans = []; // usable pairs for this channel, with their day lists
            foreach ($sources as $source) {
                if (!$this->registry->has($source['code'])) {
                    $noProvider++; // an unknown adapter is skipped, never guessed at
                    continue;
                }
                $plans[] = $this->plan($source['id'], $this->registry->get($source['code']), $now, $ahead);
            }
            if ($plans === []) {
                continue;
            }
            $channelCount++;
            // One read of the guide per channel, over the widest window any of its providers needs.
            $from = $plans[0]['from'];
            $to = $plans[0]['to'];
            foreach ($plans as $plan) {
                if ($plan['from'] < $from) {
                    $from = $plan['from'];
                }
                if ($plan['to'] > $to) {
                    $to = $plan['to'];
                }
            }
            $spans = $this->coverage($channelId, $from, $to);
            $gapCount += count($this->gapsIn($spans, $from, $to, $minGap));
            foreach ($plans as $plan) {
                // Gaps are measured inside this provider's own window, so a hole outside it never counts.
                $gaps = $this->gapsIn($spans, $plan['from'], $plan['to'], $minGap);
                foreach ($plan['days'] as $day) {
                    if (!$this->touches($gaps, $day['startAt'], $day['endAt'])) {
                        continue; // this day is covered
                    }
                    if (!$day['inReach']) {
                        $outOfReach++;
                        continue;
                    }
                    $candidates[] = [
                        'channelId' => $channelId,
                        'sourceId' => $plan['sourceId'],
                        'day' => $day['day'],
                        'distance' => abs($day['offset']),
                        'offset' => $day['offset'],
                    ];
                }
            }
        }
        $report = $this->queueCandidates($candidates, $cap, $now);
        $final = new GapReport(
            $channelCount,
            $gapCount,
            $report['queued'],
            $report['already'],
            $report['refused'],
            $outOfReach,
            $report['capped'],
            $noProvider,
        );
        $this->audit($final, $now);
        return $final;
    }

    /**
     * Queues the candidates, nearest to today first, so the cap drops the farthest days and not the most useful.
     *
     * @param list<array{channelId:int,sourceId:int,day:string,distance:int,offset:int}> $candidates Days needing a fetch.
     * @param int                                                                        $cap        Most new jobs.
     * @param int                                                                        $now        Current time.
     * @return array{queued:int,already:int,refused:int,capped:int} Counts.
     */
    private function queueCandidates(array $candidates, int $cap, int $now): array
    {
        // Nearest first; ahead before behind on a tie (the future matters more); then ids, so the order is stable.
        usort($candidates, static function (array $a, array $b): int {
            if ($a['distance'] !== $b['distance']) {
                return $a['distance'] <=> $b['distance'];
            }
            if ($a['offset'] !== $b['offset']) {
                return $b['offset'] <=> $a['offset'];
            }
            if ($a['channelId'] !== $b['channelId']) {
                return $a['channelId'] <=> $b['channelId'];
            }
            return $a['sourceId'] <=> $b['sourceId'];
        });
        $counts = ['queued' => 0, 'already' => 0, 'refused' => 0, 'capped' => 0];
        foreach ($candidates as $candidate) {
            if ($counts['queued'] >= $cap) {
                $counts['capped']++; // over the scan cap: counted, not queued
                continue;
            }
            $spec = new JobSpec(
                JobSpec::KIND_FETCH_DAY,
                $candidate['sourceId'],
                $candidate['channelId'],
                $candidate['day'],
                JobSpec::PRIORITY_GAP,
                null,
            );
            $result = $this->queue->enqueue($spec, $now);
            if ($result->outcome === EnqueueOutcome::Added) {
                $counts['queued']++;
            } elseif ($result->outcome === EnqueueOutcome::AlreadyQueued) {
                $counts['already']++;
            } else {
                $counts['refused']++;
            }
        }
        return $counts;
    }

    /**
     * Lists the usable mappings: an enabled mapping, an active channel and an enabled provider that is not paused.
     * Signed-off and file-switch checks belong to the worker, which re-checks every job when it claims it.
     *
     * @param int $now Current time (a provider paused until a later time is left out).
     * @return array<int, list<array{id:int,code:string}>> Channel id => providers, in id order.
     */
    private function mappings(int $now): array
    {
        $rows = $this->gateway->fetchAll(
            'SELECT m.`channel_id` AS `channel_id`, m.`source_id` AS `source_id`, s.`code` AS `code` '
            . 'FROM `channel_source_map` m '
            . 'INNER JOIN `channels` c ON c.`id` = m.`channel_id` '
            . 'INNER JOIN `sources` s ON s.`id` = m.`source_id` '
            . 'WHERE m.`is_enabled` = ? AND c.`status` = ? AND s.`is_enabled` = ? '
            . 'AND (s.`paused_until` IS NULL OR s.`paused_until` <= ?) '
            . 'ORDER BY m.`channel_id`, m.`source_id`',
            [1, 'active', 1, $now],
        );
        $byChannel = [];
        foreach ($rows as $row) {
            $channelId = (int) $row['channel_id'];
            $byChannel[$channelId][] = ['id' => (int) $row['source_id'], 'code' => (string) $row['code']];
        }
        return $byChannel;
    }

    /**
     * Works out the provider-local days in the window, with their bounds and whether the provider reaches them.
     * Days are counted on the provider's own clock, so a clock-change day is 23 or 25 hours long.
     *
     * @param int      $sourceId The provider's source id.
     * @param Provider $provider The adapter.
     * @param int      $now      Current time.
     * @param int      $ahead    Days ahead the guide is served.
     * @return array{sourceId:int,from:int,to:int,days:list<array{day:string,offset:int,startAt:int,endAt:int,inReach:bool}>}
     */
    private function plan(int $sourceId, Provider $provider, int $now, int $ahead): array
    {
        $caps = $provider->capabilities();
        $zone = new DateTimeZone($caps->timeZone);
        // "Today" on the provider's clock. Docs: https://www.php.net/manual/en/datetimeimmutable.settimezone.php
        $today = (new DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d');
        $base = DateTimeImmutable::createFromFormat('!Y-m-d', $today, $zone);
        $days = [];
        $from = 0;
        $to = 0;
        if ($base === false) {
            return ['sourceId' => $sourceId, 'from' => 0, 'to' => 0, 'days' => []]; // cannot happen: the text was just formatted
        }
        for ($offset = -self::LOOKBACK_DAYS; $offset <= $ahead; $offset++) {
            // "+N days" keeps the wall clock, so it lands on a local midnight whatever the length of the days between.
            $day = $base->modify(sprintf('%+d days', $offset))->format('Y-m-d');
            $bounds = $provider->dayBounds($day);
            if ($days === []) {
                $from = $bounds->startAt;
            }
            $to = $bounds->endAt;
            $inReach = true;
            if ($offset > $caps->maxDaysAhead) {
                $inReach = false; // further ahead than the provider publishes
            }
            if ($offset < 0 && -$offset > $caps->pastDays) {
                $inReach = false; // older than the provider still serves
            }
            $days[] = ['day' => $day, 'offset' => $offset, 'startAt' => $bounds->startAt, 'endAt' => $bounds->endAt, 'inReach' => $inReach];
        }
        return ['sourceId' => $sourceId, 'from' => $from, 'to' => $to, 'days' => $days];
    }

    /**
     * Reads the visible airings of a channel and merges them into sorted, separate covered spans.
     *
     * @param int $channelId Channel id.
     * @param int $from      Window start, Unix seconds.
     * @param int $to        Window end, Unix seconds.
     * @return list<array{0:int,1:int}> Covered spans [start, end), sorted, not touching or overlapping.
     */
    private function coverage(int $channelId, int $from, int $to): array
    {
        $rows = $this->airings->listForChannel($channelId, $from, $to, false); // hidden overlap losers do not count
        $spans = [];
        foreach ($rows as $row) {
            $start = (int) $row['start_at'];
            $end = (int) $row['end_at'];
            $last = count($spans) - 1;
            if ($last >= 0 && $start <= $spans[$last][1]) {
                if ($end > $spans[$last][1]) {
                    $spans[$last][1] = $end; // extend the span to cover this airing
                }
                continue;
            }
            $spans[] = [$start, $end];
        }
        return $spans;
    }

    /**
     * @param list<array{0:int,1:int}> $spans  Covered spans, merged and sorted.
     * @param int                      $from   Window start.
     * @param int                      $to     Window end.
     * @param int                      $minGap Shortest gap to report, seconds.
     * @return list<array{0:int,1:int}> Uncovered spans of at least `$minGap` seconds, clipped to the window.
     */
    private function gapsIn(array $spans, int $from, int $to, int $minGap): array
    {
        $gaps = [];
        $cursor = $from; // everything before the cursor is already accounted for
        foreach ($spans as $span) {
            if ($span[1] <= $cursor) {
                continue; // wholly before the window or the cursor
            }
            if ($span[0] >= $to) {
                break; // wholly after the window
            }
            if ($span[0] - $cursor >= $minGap) {
                $gaps[] = [$cursor, $span[0]];
            }
            $cursor = $span[1];
        }
        if ($to - $cursor >= $minGap) {
            $gaps[] = [$cursor, $to];
        }
        return $gaps;
    }

    /**
     * @param list<array{0:int,1:int}> $gaps    Gaps.
     * @param int                      $startAt Day start (included).
     * @param int                      $endAt   Day end (excluded).
     * @return bool True when any gap overlaps the day.
     */
    private function touches(array $gaps, int $startAt, int $endAt): bool
    {
        foreach ($gaps as $gap) {
            if ($gap[0] < $endAt && $gap[1] > $startAt) {
                return true;
            }
        }
        return false;
    }

    /**
     * Writes the counts to `audit_log`.
     *
     * @param GapReport $report The counts.
     * @param int       $now    Current time.
     */
    private function audit(GapReport $report, int $now): void
    {
        $details = json_encode([
            'channels' => $report->channels,
            'gaps' => $report->gaps,
            'queued' => $report->queued,
            'already_queued' => $report->alreadyQueued,
            'refused' => $report->refused,
            'skipped_out_of_reach' => $report->skippedOutOfReach,
            'skipped_by_cap' => $report->skippedByCap,
            'skipped_no_provider' => $report->skippedNoProvider,
        ], JSON_THROW_ON_ERROR);
        $this->gateway->insert('audit_log', [
            'occurred_at' => $now,
            'actor_type' => 'system',
            'actor_id' => null,
            'actor_label' => 'gap finder',
            'action' => self::AUDIT_ACTION,
            'target_type' => null,
            'target_id' => null,
            'details_json' => $details,
        ]);
    }
}
