<?php
/**
 * The merge engine: writes a validated parsed day into the guide, matches airings across sources, withdraws what a
 * source no longer shows, and works out the winning value of every field (docs/DATABASE-DESIGN.md section 4, step
 * 10; docs/COLLECTOR-DESIGN.md sections 5 and 6; D-005, D-015, D-023; issue #27).
 *
 * Rules, in order:
 *  1. Matching. Inside one source, the source's own item id finds the airing again (even after a time shift); with no
 *     id, the same start time does. Across sources, an airing on the same channel that starts within
 *     `merge.time_tolerance_seconds` and whose title key scores at least `merge.min_title_similarity` is the same
 *     airing; the best score wins. Anything else becomes a new airing.
 *  2. Values. Each field is stored per source; a newer value from the same source replaces the older one.
 *  3. Withdrawal. A listing the source no longer shows inside the day's coverage is marked withdrawn. Nothing is ever
 *     deleted (D-023). An airing whose listings are all withdrawn is itself marked withdrawn.
 *  4. Resolving. For each field the first source, in the order `SourceOrder` gives for the field's group, that has a
 *     value wins; lower sources fill gaps (D-005). Manual is always first and legacy always last. A cleared field
 *     is hidden. Disabled sources and sources whose listing is withdrawn contribute nothing.
 *  5. Overlaps. When two active airings overlap, the one whose best source ranks higher in the `times` order stays
 *     visible; the other is stored with `is_hidden` = 1. A withdrawn airing is also stored hidden.
 *
 * Choices where the design is open (listed in the step 10 report on issue #27):
 *  - `merge.auto_match_confidence` is not used to refuse a match: the design says a start within tolerance plus a
 *    title score of at least `min_title_similarity` is the same airing. The confidence (title score minus up to 20
 *    points for time distance) is only recorded.
 *  - A field a source stopped sending is kept as it was; only a changed value replaces it.
 *  - A source that is disabled can still be ingested; its values simply do not count until it is enabled.
 *  - The whole day, its resolution and the overlap pass run in one transaction: any failure rolls everything back.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Epg;

use InvalidArgumentException;
use NetPlayerEpg\Collector\AdditiveGuideWriter;
use NetPlayerEpg\Collector\GuideWriter;
use NetPlayerEpg\Collector\IngestReport;
use NetPlayerEpg\Collector\NormalisedAiring;
use NetPlayerEpg\Collector\ParsedDay;
use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\SettingsRepository;
use NetPlayerEpg\Database\SourceRepository;
use UnexpectedValueException;

/**
 * Implements `GuideWriter` on top of the step 9 repositories.
 *
 * @phpstan-type Listing array{airing_id: int, start_at: int, end_at: int, ref: string|null, method: string, confidence: int, withdrawn: bool}
 * @phpstan-type Plan array{airing_id: int|null, existing: Listing|null, method: string, confidence: int}
 */
final class MergeEngine implements GuideWriter, AdditiveGuideWriter
{
    /** Setting: how far apart two sources' start times may be and still be the same airing, in seconds. */
    private const SETTING_TOLERANCE = 'merge.time_tolerance_seconds';

    /** Setting: the lowest title score (0 to 100) that still counts as the same title. */
    private const SETTING_SIMILARITY = 'merge.min_title_similarity';

    /** The most points time distance can take off a match confidence. */
    private const DISTANCE_PENALTY_MAX = 20;

    /** Match method: the source's own item id. */
    private const METHOD_REF = 'ref';

    /** Match method: start time and title. */
    private const METHOD_TIME_TITLE = 'time_title';

    /** Match method: set by a person; never overwritten by the engine. */
    private const METHOD_MANUAL = 'manual';

    /** Source kind that is always first. */
    private const KIND_MANUAL = 'manual';

    /** Flags for the JSON the engine writes: readable text, errors thrown. */
    private const ENCODE_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /** Most rounds of the overlap range growing; each round only grows it, so this is a safety stop. */
    private const CLOSURE_ROUNDS = 50;

    /**
     * @param DatabaseGateway          $gateway  The database.
     * @param Clock                    $clock    Source of the times the engine sets itself.
     * @param AiringRepository         $airings  Airings, listings and values.
     * @param ResolvedAiringRepository $resolved The table the API reads.
     * @param SourceOrder              $order    Which sources win for a channel and field group.
     * @param SourceRepository         $sources  Enabled sources.
     * @param SettingsRepository       $settings The `merge.*` settings.
     * @param FieldCatalog             $catalog  Field groups and types.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway,
        private readonly Clock $clock,
        private readonly AiringRepository $airings,
        private readonly ResolvedAiringRepository $resolved,
        private readonly SourceOrder $order,
        private readonly SourceRepository $sources,
        private readonly SettingsRepository $settings,
        private readonly FieldCatalog $catalog,
    ) {
    }

    /**
     * Writes one validated day and recomputes the resolved rows it touched, all in one transaction.
     *
     * @param int       $sourceId   The `sources` row the day came from.
     * @param int       $channelId  The `channels` row.
     * @param ParsedDay $day        A validated day.
     * @param int|null  $snapshotId The snapshot it was read from, when there is one.
     * @param int       $observedAt When the reply was seen, Unix seconds.
     * @return IngestReport What was done.
     * @throws InvalidArgumentException When the source or channel does not exist or a value is not allowed (nothing is kept).
     */
    public function ingestDay(int $sourceId, int $channelId, ParsedDay $day, ?int $snapshotId, int $observedAt): IngestReport
    {
        return $this->ingestWith($sourceId, $channelId, $day, $snapshotId, $observedAt, true);
    }

    /**
     * Like `ingestDay`, but the day is only ever added to: nothing the source listed before is withdrawn because it is
     * missing from this day. For callers whose rows are a piece of a larger whole, such as the legacy importer (D-021, D-023).
     *
     * @param int       $sourceId   The `sources` row the day came from.
     * @param int       $channelId  The `channels` row.
     * @param ParsedDay $day        A validated day.
     * @param int|null  $snapshotId The snapshot it was read from, when there is one.
     * @param int       $observedAt When the reply was seen, Unix seconds.
     * @return IngestReport What was done (its withdrawn count is always 0).
     * @throws InvalidArgumentException When the source or channel does not exist or a value is not allowed (nothing is kept).
     */
    public function ingestDayAdditive(int $sourceId, int $channelId, ParsedDay $day, ?int $snapshotId, int $observedAt): IngestReport
    {
        return $this->ingestWith($sourceId, $channelId, $day, $snapshotId, $observedAt, false);
    }

    /**
     * Shared body of the two public ingest methods.
     *
     * @param int       $sourceId       Source id.
     * @param int       $channelId      Channel id.
     * @param ParsedDay $day            The day.
     * @param int|null  $snapshotId     Snapshot id.
     * @param int       $observedAt     When it was seen.
     * @param bool      $withdrawAbsent True to withdraw this source's listings in the span that the day no longer shows.
     * @return IngestReport What was done.
     * @throws InvalidArgumentException When the source or channel does not exist or a value is not allowed.
     */
    private function ingestWith(int $sourceId, int $channelId, ParsedDay $day, ?int $snapshotId, int $observedAt, bool $withdrawAbsent): IngestReport
    {
        Validation::assertRange($day->coverageFrom, $day->coverageTo); // the span must be real
        Validation::assertTime($observedAt, 'The observed time');
        // Everything below commits together or not at all. Docs: DatabaseGateway::transaction().
        $report = $this->gateway->transaction(function () use ($sourceId, $channelId, $day, $snapshotId, $observedAt, $withdrawAbsent): IngestReport {
            return $this->ingestInside($sourceId, $channelId, $day, $snapshotId, $observedAt, $withdrawAbsent);
        });
        if (!$report instanceof IngestReport) {
            throw new UnexpectedValueException('The ingest did not return a report.'); // cannot happen
        }
        return $report;
    }

    /**
     * Recomputes the resolved rows of every airing (withdrawn ones too) of a channel that overlaps a time range,
     * and the overlap flags around them. Use it after changing a source's enabled flag, a priority order or a manual
     * value. Writes only rows whose content changed.
     *
     * @param int $channelId Channel id.
     * @param int $fromAt    Range start, Unix seconds.
     * @param int $toAt      Range end, Unix seconds, after the start.
     * @return int How many `resolved_airings` rows were written.
     * @throws InvalidArgumentException When the range is not valid.
     */
    public function resolveChannel(int $channelId, int $fromAt, int $toAt): int
    {
        Validation::assertRange($fromAt, $toAt);
        $written = $this->gateway->transaction(function () use ($channelId, $fromAt, $toAt): int {
            // Every airing that overlaps the range, whatever its status.
            $rows = $this->gateway->fetchAll(
                'SELECT `id` FROM `airings` WHERE `channel_id` = ? AND `start_at` < ? AND `end_at` > ? ORDER BY `id`',
                [$channelId, $toAt, $fromAt],
            );
            $ids = []; // airing ids to resolve
            foreach ($rows as $row) {
                $ids[] = (int) $row['id'];
            }
            return $this->resolveAirings($channelId, $ids, $fromAt, $toAt);
        });
        return (int) $written;
    }

    // ---- ingest -------------------------------------------------------------------------------------------------

    /**
     * The body of `ingestDay`, run inside the transaction.
     *
     * @param int       $sourceId   Source id.
     * @param int       $channelId  Channel id.
     * @param ParsedDay $day        The day.
     * @param int|null  $snapshotId Snapshot id.
     * @param int       $observedAt When it was seen.
     * @param bool      $withdrawAbsent Whether to withdraw this source's listings that the day does not show.
     * @return IngestReport The counts.
     */
    private function ingestInside(int $sourceId, int $channelId, ParsedDay $day, ?int $snapshotId, int $observedAt, bool $withdrawAbsent): IngestReport
    {
        $this->assertRowExists('sources', $sourceId, 'source');
        $this->assertRowExists('channels', $channelId, 'channel');
        $tolerance = $this->settings->getInt(self::SETTING_TOLERANCE); // seconds
        $minSimilarity = $this->settings->getInt(self::SETTING_SIMILARITY); // 0 to 100
        // Work in start order so results never depend on the order the adapter listed them in.
        $incoming = $day->airings; // a copy, so sorting leaves the caller's day alone
        usort($incoming, static function (NormalisedAiring $a, NormalisedAiring $b): int {
            return [$a->startAt, $a->endAt] <=> [$b->startAt, $b->endAt];
        });
        $own = $this->loadOwnListings($sourceId, $channelId, $day->coverageFrom, $day->coverageTo); // this source's listings in the span
        $claimed = []; // airing id => true once an incoming airing has taken it
        $plans = []; // index of incoming airing => how it was matched
        // Pass 1a: the source's own item id.
        foreach ($incoming as $index => $airing) {
            if ($airing->sourceItemRef === null) {
                continue;
            }
            $found = $this->findOwnByRef($sourceId, $channelId, $airing->sourceItemRef, $own, $claimed);
            if ($found !== null) {
                $claimed[$found['airing_id']] = true;
                $plans[$index] = ['airing_id' => $found['airing_id'], 'existing' => $found, 'method' => self::METHOD_REF, 'confidence' => 100];
            }
        }
        // Pass 1b: no id match, so the same start time inside this source.
        foreach ($incoming as $index => $airing) {
            if (array_key_exists($index, $plans)) {
                continue;
            }
            foreach ($own as $listing) {
                if (array_key_exists($listing['airing_id'], $claimed) || $listing['start_at'] !== $airing->startAt) {
                    continue;
                }
                // Two different ids at one start time are two programmes, not one.
                if ($listing['ref'] !== null && $airing->sourceItemRef !== null && $listing['ref'] !== $airing->sourceItemRef) {
                    continue;
                }
                $claimed[$listing['airing_id']] = true;
                $plans[$index] = ['airing_id' => $listing['airing_id'], 'existing' => $listing, 'method' => $listing['method'], 'confidence' => $listing['confidence']];
                break;
            }
        }
        // Pass 2: other sources' airings on the same channel.
        $candidates = $this->loadCandidates($sourceId, $channelId, $day->coverageFrom - $tolerance, $day->coverageTo + $tolerance);
        foreach ($incoming as $index => $airing) {
            if (array_key_exists($index, $plans)) {
                continue;
            }
            $best = $this->bestCandidate($airing, $candidates, $claimed, $tolerance, $minSimilarity);
            if ($best !== null) {
                $claimed[$best['airing_id']] = true;
                $plans[$index] = ['airing_id' => $best['airing_id'], 'existing' => null, 'method' => self::METHOD_TIME_TITLE, 'confidence' => $best['confidence']];
            }
        }
        // Pass 3 and the writes, in start order.
        $inserted = 0; // new listings
        $updated = 0; // listings or values that changed
        $unchanged = 0; // seen again, nothing new
        $touched = []; // airing ids to resolve afterwards
        $rangeFrom = $day->coverageFrom; // span to re-check for overlaps
        $rangeTo = $day->coverageTo;
        foreach ($incoming as $index => $airing) {
            $isNewAiring = false; // true when this run creates the airing
            if (array_key_exists($index, $plans)) {
                $plan = $plans[$index];
                $airingId = (int) $plan['airing_id'];
            } else {
                $airingId = $this->airings->create($channelId, $airing->startAt, $airing->endAt, $this->titleKeyOf($airing));
                $isNewAiring = true;
                $method = self::METHOD_TIME_TITLE;
                if ($airing->sourceItemRef !== null) {
                    $method = self::METHOD_REF;
                }
                $plan = ['airing_id' => $airingId, 'existing' => null, 'method' => $method, 'confidence' => 100];
            }
            $this->reactivateIfWithdrawn($airingId);
            $existing = $plan['existing'];
            $method = $plan['method'];
            $confidence = $plan['confidence'];
            if ($existing !== null && $existing['method'] === self::METHOD_MANUAL) {
                $method = self::METHOD_MANUAL; // a person's match is never overwritten
                $confidence = $existing['confidence'];
            }
            $listingChanged = false; // did the listing itself change
            if ($existing === null) {
                $listingChanged = true; // a brand new listing
            } elseif (
                $existing['start_at'] !== $airing->startAt
                || $existing['end_at'] !== $airing->endAt
                || $existing['ref'] !== $airing->sourceItemRef
                || $existing['withdrawn']
            ) {
                $listingChanged = true;
            }
            $this->airings->upsertSource($airingId, $sourceId, $airing->sourceItemRef, $airing->startAt, $airing->endAt, $confidence, $method, false, $snapshotId);
            $valuesChanged = $this->writeValues($airingId, $sourceId, $airing, $observedAt, $snapshotId, $isNewAiring);
            if ($existing === null) {
                $inserted++;
            } elseif ($listingChanged || $valuesChanged) {
                $updated++;
            } else {
                $unchanged++;
            }
            $touched[$airingId] = true;
        }
        // Withdraw this source's listings that the day no longer shows.
        $withdrawn = 0;
        foreach ($own as $listing) {
            if (!$withdrawAbsent || array_key_exists($listing['airing_id'], $claimed) || $listing['withdrawn']) {
                continue; // additive ingests never withdraw
            }
            $this->airings->markSourceWithdrawn($listing['airing_id'], $sourceId);
            $withdrawn++;
            $touched[$listing['airing_id']] = true;
            // The old position may have hidden or been hidden by neighbours.
            $rangeFrom = min($rangeFrom, $listing['start_at']);
            $rangeTo = max($rangeTo, $listing['end_at']);
            // An airing nobody lists any more is withdrawn too (the row stays, D-023).
            $stillListed = (int) $this->gateway->fetchValue(
                'SELECT COUNT(*) FROM `airing_sources` WHERE `airing_id` = ? AND `is_withdrawn` = ?',
                [$listing['airing_id'], 0],
            );
            if ($stillListed === 0) {
                $this->airings->markWithdrawn($listing['airing_id']);
            }
        }
        $this->resolveAirings($channelId, array_keys($touched), $rangeFrom, $rangeTo);
        return new IngestReport($inserted, $updated, $unchanged, $withdrawn, $snapshotId);
    }

    /**
     * @param string $table `sources` or `channels`.
     * @param int    $id    The id that must exist.
     * @param string $label Plain name for the message.
     * @throws InvalidArgumentException When there is no such row.
     */
    private function assertRowExists(string $table, int $id, string $label): void
    {
        $found = $this->gateway->fetchValue('SELECT `id` FROM `' . $table . '` WHERE `id` = ?', [$id]);
        if ($found === null) {
            throw new InvalidArgumentException('There is no ' . $label . ' with that id.');
        }
    }

    /**
     * Reads the listings a source has on a channel whose start falls inside the day's span.
     *
     * @param int $sourceId  Source id.
     * @param int $channelId Channel id.
     * @param int $fromAt    Span start (included).
     * @param int $toAt      Span end (excluded).
     * @return list<Listing> The listings by start time then airing id.
     */
    private function loadOwnListings(int $sourceId, int $channelId, int $fromAt, int $toAt): array
    {
        $rows = $this->gateway->fetchAll(
            'SELECT `s`.`airing_id`, `s`.`source_item_ref`, `s`.`start_at`, `s`.`end_at`, `s`.`match_confidence`, `s`.`match_method`, `s`.`is_withdrawn`'
            . ' FROM `airing_sources` `s` INNER JOIN `airings` `a` ON `a`.`id` = `s`.`airing_id`'
            . ' WHERE `s`.`source_id` = ? AND `a`.`channel_id` = ? AND `s`.`start_at` >= ? AND `s`.`start_at` < ?'
            . ' ORDER BY `s`.`start_at`, `s`.`airing_id`',
            [$sourceId, $channelId, $fromAt, $toAt],
        );
        $out = []; // typed listings
        foreach ($rows as $row) {
            $out[] = $this->toListing($row);
        }
        return $out;
    }

    /**
     * @param array<string, int|float|string|null> $row A row with the `airing_sources` columns.
     * @return Listing The same, typed.
     */
    private function toListing(array $row): array
    {
        $ref = $row['source_item_ref'];
        $refText = null; // the ref as text, or none
        if ($ref !== null) {
            $refText = (string) $ref;
        }
        return [
            'airing_id' => (int) $row['airing_id'],
            'start_at' => (int) $row['start_at'],
            'end_at' => (int) $row['end_at'],
            'ref' => $refText,
            'method' => (string) $row['match_method'],
            'confidence' => (int) $row['match_confidence'],
            'withdrawn' => (int) $row['is_withdrawn'] === 1,
        ];
    }

    /**
     * Finds this source's own listing for an item id: first in the day's span, then anywhere (the programme may
     * have moved in or out of the span).
     *
     * @param int                $sourceId  Source id.
     * @param int                $channelId Channel id (a listing on another channel is not a match).
     * @param string             $ref       The source's item id.
     * @param list<Listing>      $own       The span's listings.
     * @param array<int, bool>   $claimed   Airing ids already taken in this run.
     * @return Listing|null The listing, or null.
     */
    private function findOwnByRef(int $sourceId, int $channelId, string $ref, array $own, array $claimed): ?array
    {
        foreach ($own as $listing) {
            if ($listing['ref'] === $ref && !array_key_exists($listing['airing_id'], $claimed)) {
                return $listing;
            }
        }
        // Not in the span: ask by id, and keep only this channel's airings that are still free.
        foreach ($this->airings->findSourcesByItemRef($sourceId, $ref) as $row) {
            $listing = $this->toListing($row);
            if (array_key_exists($listing['airing_id'], $claimed)) {
                continue;
            }
            $airing = $this->airings->findById($listing['airing_id']);
            if ($airing !== null && (int) $airing['channel_id'] === $channelId) {
                return $listing;
            }
        }
        return null;
    }

    /**
     * Reads the channel's airings in a time range that this source has no listing for yet.
     *
     * @param int $sourceId  Source id.
     * @param int $channelId Channel id.
     * @param int $fromAt    Earliest start (included).
     * @param int $toAt      Latest start (excluded).
     * @return list<array{airing_id: int, start_at: int, title_key: string}> Possible matches.
     */
    private function loadCandidates(int $sourceId, int $channelId, int $fromAt, int $toAt): array
    {
        $rows = $this->gateway->fetchAll(
            'SELECT `a`.`id`, `a`.`start_at`, `a`.`title_key`, `o`.`id` AS `own_listing`'
            . ' FROM `airings` `a` LEFT JOIN `airing_sources` `o` ON `o`.`airing_id` = `a`.`id` AND `o`.`source_id` = ?'
            . ' WHERE `a`.`channel_id` = ? AND `a`.`start_at` >= ? AND `a`.`start_at` < ?'
            . ' ORDER BY `a`.`start_at`, `a`.`id`',
            [$sourceId, $channelId, $fromAt, $toAt],
        );
        $out = []; // candidates without a listing from this source
        foreach ($rows as $row) {
            if ($row['own_listing'] !== null) {
                continue; // this source already lists it; the same-source passes own that case
            }
            $out[] = ['airing_id' => (int) $row['id'], 'start_at' => (int) $row['start_at'], 'title_key' => (string) $row['title_key']];
        }
        return $out;
    }

    /**
     * Picks the best airing for an incoming programme: start within tolerance, title score at least the minimum;
     * highest confidence first, then the closest start, then the lowest id.
     *
     * @param NormalisedAiring                                                 $airing        The incoming programme.
     * @param list<array{airing_id: int, start_at: int, title_key: string}>   $candidates    Possible matches.
     * @param array<int, bool>                                                 $claimed       Airing ids already taken.
     * @param int                                                              $tolerance     Seconds.
     * @param int                                                              $minSimilarity Title score, 0 to 100.
     * @return array{airing_id: int, confidence: int}|null The match, or null.
     */
    private function bestCandidate(NormalisedAiring $airing, array $candidates, array $claimed, int $tolerance, int $minSimilarity): ?array
    {
        $key = $this->titleKeyOf($airing); // the incoming title key
        $best = null; // best so far: [confidence, distance, id]
        foreach ($candidates as $candidate) {
            if (array_key_exists($candidate['airing_id'], $claimed)) {
                continue;
            }
            $distance = abs($candidate['start_at'] - $airing->startAt); // seconds apart
            if ($distance > $tolerance) {
                continue;
            }
            $similarity = TitleMatcher::similarity($key, $candidate['title_key']);
            if ($similarity < $minSimilarity) {
                continue;
            }
            // Time distance takes off up to 20 points; a tolerance of 0 means only identical starts get here.
            $penalty = 0;
            if ($tolerance > 0) {
                $penalty = intdiv(self::DISTANCE_PENALTY_MAX * $distance, $tolerance);
            }
            $confidence = max(0, $similarity - $penalty);
            $rank = [-$confidence, $distance, $candidate['airing_id']]; // smaller sorts first
            if ($best === null || $rank < $best[0]) {
                $best = [$rank, $candidate['airing_id'], $confidence];
            }
        }
        if ($best === null) {
            return null;
        }
        return ['airing_id' => $best[1], 'confidence' => $best[2]];
    }

    /**
     * @param NormalisedAiring $airing The incoming programme.
     * @return string Its title key (`untitled` when it has no title).
     */
    private function titleKeyOf(NormalisedAiring $airing): string
    {
        if (!array_key_exists('title', $airing->fields)) {
            return TitleMatcher::UNTITLED;
        }
        return TitleMatcher::key($airing->fields['title']);
    }

    /**
     * Puts a withdrawn airing back in the guide when a source shows it again.
     *
     * @param int $airingId Airing id.
     */
    private function reactivateIfWithdrawn(int $airingId): void
    {
        $this->gateway->update('airings', ['status' => 'active', 'updated_at' => $this->clock->now()], ['id' => $airingId, 'status' => 'withdrawn']);
    }

    /**
     * Stores the programme's fields (and its times, as the `start` and `end` fields) for one source. A value that is
     * the same as the stored one is not written; one observed earlier than the stored one is ignored.
     *
     * @param int              $airingId   Airing id.
     * @param int              $sourceId   Source id.
     * @param NormalisedAiring $airing     The incoming programme.
     * @param int              $observedAt When it was seen.
     * @param int|null         $snapshotId Snapshot id.
     * @param bool             $isNew      True when the airing was just created (nothing stored yet).
     * @return bool True when any value was written.
     * @throws InvalidArgumentException When a field name or value is not allowed.
     */
    private function writeValues(int $airingId, int $sourceId, NormalisedAiring $airing, int $observedAt, ?int $snapshotId, bool $isNew): bool
    {
        $desired = []; // field => text to store
        foreach ($airing->fields as $field => $text) {
            $desired[(string) $field] = $text;
        }
        $desired['start'] = (string) $airing->startAt; // the structural times always win over a stray field
        $desired['end'] = (string) $airing->endAt;
        $stored = []; // field => stored row of this source
        if (!$isNew) {
            foreach ($this->airings->listValues($airingId) as $row) {
                if ((int) $row['source_id'] === $sourceId) {
                    $stored[(string) $row['field']] = $row;
                }
            }
        }
        $changed = false; // did anything get written
        foreach ($desired as $field => $text) {
            if (array_key_exists($field, $stored)) {
                $row = $stored[$field];
                $current = $row['value_text'];
                if ($current !== null && (string) $current === $text && (int) $row['is_cleared'] === 0) {
                    continue; // already stored
                }
                if ((int) $row['observed_at'] > $observedAt) {
                    continue; // the stored value is newer
                }
            }
            if ($this->airings->setValue($airingId, $sourceId, $field, $text, false, $observedAt, $snapshotId)) {
                $changed = true;
            }
        }
        return $changed;
    }

    // ---- resolving ----------------------------------------------------------------------------------------------

    /**
     * Resolves some airings of a channel, re-checks overlaps around them and writes the rows that changed.
     *
     * @param int       $channelId Channel id.
     * @param list<int> $touched   Airing ids to resolve (any status).
     * @param int       $rangeFrom Span to re-check for overlaps, start.
     * @param int       $rangeTo   Span to re-check, end.
     * @return int Rows written to `resolved_airings`.
     */
    private function resolveAirings(int $channelId, array $touched, int $rangeFrom, int $rangeTo): int
    {
        if ($touched === []) {
            return 0;
        }
        $enabled = []; // source id => [code, kind]
        foreach ($this->sources->listEnabled() as $source) {
            $enabled[(int) $source['id']] = ['code' => (string) $source['code'], 'kind' => (string) $source['kind']];
        }
        $orders = []; // group => source ids best first
        foreach ($this->catalog->groups() as $group) {
            $orders[$group] = $this->order->orderFor($channelId, $group);
        }
        $drafts = []; // airing id => ResolvedDraft
        foreach ($touched as $airingId) {
            $row = $this->airings->findById($airingId);
            if ($row === null) {
                continue;
            }
            $rangeFrom = min($rangeFrom, (int) $row['start_at']);
            $rangeTo = max($rangeTo, (int) $row['end_at']);
            $draft = $this->buildDraft($row, $enabled, $orders);
            // The airing row carries the current winning times, which matching reads.
            if ($draft->startAt !== (int) $row['start_at'] || $draft->endAt !== (int) $row['end_at']) {
                $this->airings->setTimes($airingId, $draft->startAt, $draft->endAt);
            }
            $rangeFrom = min($rangeFrom, $draft->startAt);
            $rangeTo = max($rangeTo, $draft->endAt);
            $drafts[$airingId] = $draft;
        }
        // Grow the span until no active airing overlapping it reaches outside it: a chain of overlaps is one unit.
        for ($round = 0; $round < self::CLOSURE_ROUNDS; $round++) {
            $rows = $this->gateway->fetchAll(
                'SELECT `id`, `start_at`, `end_at` FROM `airings` WHERE `channel_id` = ? AND `status` = ? AND `start_at` < ? AND `end_at` > ?',
                [$channelId, 'active', $rangeTo, $rangeFrom],
            );
            $newFrom = $rangeFrom;
            $newTo = $rangeTo;
            foreach ($rows as $row) {
                $newFrom = min($newFrom, (int) $row['start_at']);
                $newTo = max($newTo, (int) $row['end_at']);
            }
            if ($newFrom === $rangeFrom && $newTo === $rangeTo) {
                break; // stable
            }
            $rangeFrom = $newFrom;
            $rangeTo = $newTo;
        }
        // Neighbours that are not in the touched list still need their overlap flag checked.
        $rows = $this->gateway->fetchAll(
            'SELECT `id` FROM `airings` WHERE `channel_id` = ? AND `status` = ? AND `start_at` < ? AND `end_at` > ?',
            [$channelId, 'active', $rangeTo, $rangeFrom],
        );
        foreach ($rows as $neighbour) {
            $id = (int) $neighbour['id'];
            if (array_key_exists($id, $drafts)) {
                continue;
            }
            $row = $this->airings->findById($id);
            if ($row !== null) {
                $drafts[$id] = $this->buildDraft($row, $enabled, $orders);
            }
        }
        $hidden = $this->overlapLosers($drafts); // airing id => true for the airings that lose an overlap
        $written = 0;
        foreach ($drafts as $airingId => $draft) {
            $isHidden = $draft->isWithdrawn || array_key_exists($airingId, $hidden);
            if ($this->storeIfChanged($channelId, $draft, $isHidden)) {
                $written++;
            }
        }
        return $written;
    }

    /**
     * Works out the winning values of one airing.
     *
     * @param array<string, int|float|string|null>        $airing  The airing row.
     * @param array<int, array{code: string, kind: string}> $enabled Enabled sources by id.
     * @param array<string, list<int>>                     $orders  Source order by field group.
     * @return ResolvedDraft The result.
     */
    private function buildDraft(array $airing, array $enabled, array $orders): ResolvedDraft
    {
        $airingId = (int) $airing['id'];
        $isWithdrawn = (string) $airing['status'] === 'withdrawn';
        // Which sources count: an enabled source with a listing that is still shown (any listing, for a withdrawn
        // airing), and an enabled manual source that has values.
        $contributing = []; // source id => true
        foreach ($this->airings->listSources($airingId) as $listing) {
            $sourceId = (int) $listing['source_id'];
            if (!array_key_exists($sourceId, $enabled)) {
                continue;
            }
            if ($isWithdrawn || (int) $listing['is_withdrawn'] === 0) {
                $contributing[$sourceId] = true;
            }
        }
        $bySource = []; // source id => field => row
        foreach ($this->airings->listValues($airingId) as $value) {
            $sourceId = (int) $value['source_id'];
            if (array_key_exists($sourceId, $enabled) && $enabled[$sourceId]['kind'] === self::KIND_MANUAL) {
                $contributing[$sourceId] = true; // a manual edit needs no listing
            }
            $bySource[$sourceId][(string) $value['field']] = $value;
        }
        $data = []; // field => typed winning value, in catalogue order
        $winnerOf = []; // field => source id that won it
        $groupBest = []; // group => [best order index, source id]
        foreach ($this->catalog->fieldNames() as $field) {
            $group = $this->catalog->groupOf($field);
            foreach ($orders[$group] as $index => $sourceId) {
                if (!array_key_exists($sourceId, $contributing) || !isset($bySource[$sourceId][$field])) {
                    continue;
                }
                $row = $bySource[$sourceId][$field];
                if ((int) $row['is_cleared'] === 1) {
                    break; // the field is hidden on purpose: nobody lower may fill it
                }
                if ($row['value_text'] === null) {
                    continue; // this source has no value: a lower one fills the gap
                }
                $data[$field] = $this->typed($field, (string) $row['value_text']);
                $winnerOf[$field] = $sourceId;
                if (!array_key_exists($group, $groupBest) || $index < $groupBest[$group][0]) {
                    $groupBest[$group] = [$index, $sourceId];
                }
                break;
            }
        }
        // Times: the winners, or the airing row when no source gave them; the end must follow the start.
        $startAt = (int) $airing['start_at'];
        $endAt = (int) $airing['end_at'];
        if (isset($data['start']) && is_int($data['start'])) {
            $startAt = $data['start'];
            // Prefer the end from the same source as the start, so a mixed pair cannot invert.
            $endAt = $this->endFromSameSource($data, $winnerOf, $bySource, (int) $airing['end_at']);
        } elseif (isset($data['end']) && is_int($data['end']) && $data['end'] > $startAt) {
            $endAt = $data['end'];
        }
        if ($endAt <= $startAt) {
            $startAt = (int) $airing['start_at']; // fall back to the airing's own valid span
            $endAt = (int) $airing['end_at'];
        }
        $data['start'] = $startAt;
        $data['end'] = $endAt;
        $ordered = []; // catalogue order, so the JSON (and its hash) is always the same for the same values
        foreach ($this->catalog->fieldNames() as $field) {
            if (array_key_exists($field, $data)) {
                $ordered[$field] = $data[$field];
            }
        }
        $sources = []; // group => winning source code, in group order
        foreach ($this->catalog->groups() as $group) {
            if (array_key_exists($group, $groupBest)) {
                $sources[$group] = $enabled[$groupBest[$group][1]]['code'];
            }
        }
        $dataJson = json_encode($ordered, self::ENCODE_FLAGS);
        $sourcesJson = json_encode((object) $sources, self::ENCODE_FLAGS);
        $title = null; // winning title, if any
        if (isset($ordered['title']) && is_string($ordered['title'])) {
            $title = $ordered['title'];
        }
        // Overlap priority: the best place any contributing source holds in the `times` order.
        $position = PHP_INT_MAX;
        foreach ($orders['times'] as $index => $sourceId) {
            if (array_key_exists($sourceId, $contributing)) {
                $position = $index;
                break;
            }
        }
        return new ResolvedDraft($airingId, $startAt, $endAt, $title, $dataJson, $sourcesJson, hash('sha256', $dataJson), $position, $isWithdrawn);
    }

    /**
     * @param array<string, mixed>                          $data     Winning values so far.
     * @param array<string, int>                            $winnerOf Winning source per field.
     * @param array<int, array<string, array<string, int|float|string|null>>> $bySource Stored rows.
     * @param int                                           $fallback The airing row's end.
     * @return int The end that goes with the winning start.
     */
    private function endFromSameSource(array $data, array $winnerOf, array $bySource, int $fallback): int
    {
        $start = $data['start'];
        if (isset($data['end']) && is_int($data['end']) && is_int($start) && $data['end'] > $start) {
            return $data['end']; // the winning end already fits the winning start
        }
        $sourceId = $winnerOf['start'];
        if (isset($bySource[$sourceId]['end']) && $bySource[$sourceId]['end']['value_text'] !== null) {
            return (int) $bySource[$sourceId]['end']['value_text'];
        }
        return $fallback;
    }

    /**
     * Turns stored text into the typed value that goes in `data_json`.
     *
     * @param string $field A catalogue field.
     * @param string $text  The stored text.
     * @return mixed A whole number, a boolean, decoded JSON or the text.
     */
    private function typed(string $field, string $text): mixed
    {
        $type = $this->catalog->typeOf($field);
        if ($type === FieldCatalog::TYPE_UNIX || $type === FieldCatalog::TYPE_INT) {
            return (int) $text;
        }
        if ($type === FieldCatalog::TYPE_BOOL) {
            return $text === '1';
        }
        if ($type === FieldCatalog::TYPE_JSON) {
            return json_decode($text, false, 512, JSON_THROW_ON_ERROR); // objects stay objects, lists stay lists
        }
        return $text;
    }

    /**
     * Decides which active airings lose an overlap. Airings are taken best first (best source place, then earlier
     * start, then lower id); one that overlaps an already kept airing is hidden. Hidden airings hide nothing.
     *
     * @param array<int, ResolvedDraft> $drafts The airings of one channel in the checked span.
     * @return array<int, bool> Airing id => true for each loser.
     */
    private function overlapLosers(array $drafts): array
    {
        $active = []; // only airings still in the guide take part
        foreach ($drafts as $draft) {
            if (!$draft->isWithdrawn) {
                $active[] = $draft;
            }
        }
        usort($active, static function (ResolvedDraft $a, ResolvedDraft $b): int {
            return [$a->position, $a->startAt, $a->airingId] <=> [$b->position, $b->startAt, $b->airingId];
        });
        $kept = []; // airings that stay visible
        $losers = []; // airing id => true
        foreach ($active as $draft) {
            $beaten = false; // overlaps a kept airing
            foreach ($kept as $other) {
                if ($draft->startAt < $other->endAt && $draft->endAt > $other->startAt) {
                    $beaten = true;
                    break;
                }
            }
            if ($beaten) {
                $losers[$draft->airingId] = true;
            } else {
                $kept[] = $draft;
            }
        }
        return $losers;
    }

    /**
     * Writes a resolved row only when something in it differs from what is stored.
     *
     * @param int           $channelId Channel id.
     * @param ResolvedDraft $draft     The result.
     * @param bool          $isHidden  Whether the row is hidden.
     * @return bool True when a row was written.
     */
    private function storeIfChanged(int $channelId, ResolvedDraft $draft, bool $isHidden): bool
    {
        $current = $this->resolved->find($draft->airingId);
        if ($current !== null) {
            $hiddenNow = (int) $current['is_hidden'] === 1;
            $sameTitle = $current['title'] === $draft->title;
            if (
                (string) $current['content_hash'] === $draft->contentHash
                && (int) $current['channel_id'] === $channelId
                && (int) $current['start_at'] === $draft->startAt
                && (int) $current['end_at'] === $draft->endAt
                && $sameTitle
                && $hiddenNow === $isHidden
                && (string) $current['sources_json'] === $draft->sourcesJson
            ) {
                return false; // nothing to write
            }
        }
        $this->resolved->upsert($draft->airingId, $channelId, $draft->startAt, $draft->endAt, $draft->title, $isHidden, $draft->dataJson, $draft->sourcesJson, $draft->contentHash);
        return true;
    }
}
