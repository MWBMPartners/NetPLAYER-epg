<?php
/**
 * Turns fetched bodies into guide data: parse, validate, removal guard, write (collector design section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\SettingsRepository;
use RuntimeException;

/**
 * The one place that does the "shared work" after a fetch. The day handler uses it for a fresh reply and
 * `DaySnapshotIngester` uses it to replay a stored one, so both give the same result for the same bytes.
 */
final class DayIngestor
{
    /**
     * @param ParsedDayValidator $validator The validation rules (T6).
     * @param GuideWriter        $writer    Where the day is written (the merge engine).
     * @param DatabaseGateway    $gateway   The database (to count what the provider already has).
     * @param SettingsRepository $settings  Reads `collector.max_removal_percent`.
     * @param Redactor           $redactor  Hides secrets in an adapter's message before it is kept (#102).
     */
    public function __construct(
        private readonly ParsedDayValidator $validator, // rules
        private readonly GuideWriter $writer, // guide writer
        private readonly DatabaseGateway $gateway, // database
        private readonly SettingsRepository $settings, // settings
        private readonly Redactor $redactor // secret hiding
    ) {
    }

    /**
     * @param Provider       $provider   The adapter.
     * @param int            $sourceId   The provider's `sources.id`.
     * @param ChannelMapping $map        The channel mapping.
     * @param string         $targetDay  The schedule day, YYYY-MM-DD.
     * @param FetchedBodies  $bodies     Every step's body.
     * @param int|null       $snapshotId The snapshot recorded against the written airings.
     * @param int            $observedAt When the reply was seen, Unix seconds.
     * @return IngestReport What was written.
     * @throws ParsedDayInvalid When the adapter cannot read the reply or a validation rule fails (a garbled reply).
     * @throws RemovalHeld      When the removal guard holds the day for a person.
     */
    public function ingest(Provider $provider, int $sourceId, ChannelMapping $map, string $targetDay, FetchedBodies $bodies, ?int $snapshotId, int $observedAt): IngestReport
    {
        try {
            $parsed = $provider->parseDay($map, $targetDay, $bodies);
        } catch (ParsedDayInvalid $invalid) {
            throw $invalid; // already the right kind
        } catch (InvalidArgumentException | RuntimeException $problem) {
            // An adapter that cannot read the reply means a garbled reply, not a crash. The message is the adapter's own
            // (it never holds a body); it is kept short.
            throw new ParsedDayInvalid('The adapter could not read the reply: ' . $this->shorten($problem->getMessage()));
        }
        $clean = $this->validator->validate($parsed);
        // The removal guard: how many airings this provider already has for this channel in the span.
        $existing = $this->countExisting($sourceId, $map->channelId, $clean->coverageFrom, $clean->coverageTo);
        $this->validator->assertRemovalAllowed($existing, count($clean->airings), $this->settings->getInt('collector.max_removal_percent'));
        return $this->writer->ingestDay($sourceId, $map->channelId, $clean, $snapshotId, $observedAt);
    }

    /**
     * @param int $sourceId  Provider.
     * @param int $channelId Channel.
     * @param int $from      Span start, Unix seconds (included).
     * @param int $to        Span end, Unix seconds (excluded).
     * @return int How many airings the provider currently lists for the channel that start in the span.
     */
    private function countExisting(int $sourceId, int $channelId, int $from, int $to): int
    {
        $count = $this->gateway->fetchValue(
            'SELECT COUNT(*) FROM `airing_sources` s INNER JOIN `airings` a ON a.`id` = s.`airing_id` '
            . 'WHERE s.`source_id` = ? AND a.`channel_id` = ? AND s.`is_withdrawn` = ? AND s.`start_at` >= ? AND s.`start_at` < ?',
            [$sourceId, $channelId, 0, $from, $to],
        );
        return (int) $count;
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
