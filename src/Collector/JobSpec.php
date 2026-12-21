<?php
/**
 * A request to queue one job (collector design section 2).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;
use JsonException;

/**
 * Immutable description of a job to queue. The constructor refuses anything the `jobs` table could not hold, so a
 * bad request fails at the call site and not half way into a database write.
 */
final readonly class JobSpec
{
    /**
     * Fetch the schedule for one provider, channel and day.
     */
    public const KIND_FETCH_DAY = 'fetch_day';

    /**
     * Look for new channels at one provider.
     */
    public const KIND_DISCOVER = 'discover';

    /**
     * Look for days with missing schedule data.
     */
    public const KIND_GAP_SCAN = 'gap_scan';

    /**
     * Priority the planner uses (lower runs first).
     */
    public const PRIORITY_PLANNER = 100;

    /**
     * Priority the gap finder uses.
     */
    public const PRIORITY_GAP = 50;

    /**
     * Priority of a "run now" request.
     */
    public const PRIORITY_RUN_NOW = 10;

    /**
     * Largest priority number accepted.
     */
    public const PRIORITY_MAX = 1000;

    /**
     * Most bytes of payload text (8 KiB).
     */
    public const PAYLOAD_MAX_BYTES = 8192;

    /**
     * @param string      $kind        One of the KIND_* constants.
     * @param int         $sourceId    The provider (`sources` row) the job is for.
     * @param int|null    $channelId   The channel, or null when the job is not about one channel.
     * @param string|null $targetDay   The provider's schedule day as YYYY-MM-DD, or null.
     * @param int         $priority    0 to 1000; lower runs first.
     * @param string|null $payloadJson Extra JSON text, 8 KiB at most. Never put a secret in it.
     * @throws InvalidArgumentException When a value cannot be stored.
     */
    public function __construct(
        public string $kind, // job kind
        public int $sourceId, // provider id
        public ?int $channelId, // channel id or null
        public ?string $targetDay, // schedule day or null
        public int $priority, // lower runs first
        public ?string $payloadJson // JSON text or null
    ) {
        // The kind must be one the worker knows.
        if ($kind !== self::KIND_FETCH_DAY && $kind !== self::KIND_DISCOVER && $kind !== self::KIND_GAP_SCAN) {
            throw new InvalidArgumentException('Unknown job kind.');
        }
        // Ids are database ids, so they start at 1.
        if ($sourceId < 1) {
            throw new InvalidArgumentException('The source id must be 1 or more.');
        }
        if ($channelId !== null && $channelId < 1) {
            throw new InvalidArgumentException('The channel id must be 1 or more.');
        }
        // The day must be a real calendar date written as YYYY-MM-DD.
        if ($targetDay !== null) {
            $this->assertDay($targetDay);
        }
        if ($priority < 0 || $priority > self::PRIORITY_MAX) {
            throw new InvalidArgumentException('The priority must be 0 to 1000.');
        }
        // The payload must be small and valid JSON.
        if ($payloadJson !== null) {
            $this->assertPayload($payloadJson);
        }
    }

    /**
     * @param int $priority The new priority.
     * @return self A copy with only the priority changed.
     * @throws InvalidArgumentException When the priority is out of range.
     */
    public function withPriority(int $priority): self
    {
        // Same job, different urgency.
        return new self($this->kind, $this->sourceId, $this->channelId, $this->targetDay, $priority, $this->payloadJson);
    }

    /**
     * Builds the key that makes one open job per kind, provider, channel and day: `kind:source:channel-or-0:day-or--`.
     *
     * @return string The key (at most 200 characters, ASCII).
     */
    public function dedupeKey(): string
    {
        $channel = '0'; // no channel is written as 0
        if ($this->channelId !== null) {
            $channel = (string) $this->channelId;
        }
        $day = '-'; // no day is written as a dash
        if ($this->targetDay !== null) {
            $day = $this->targetDay;
        }
        return $this->kind . ':' . $this->sourceId . ':' . $channel . ':' . $day;
    }

    /**
     * @param string $day The text to check.
     * @throws InvalidArgumentException When it is not a real date written as YYYY-MM-DD.
     */
    private function assertDay(string $day): void
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $parts) !== 1) {
            throw new InvalidArgumentException('The target day must be written YYYY-MM-DD.');
        }
        // checkdate rejects 2027-02-30 and similar. Docs: https://www.php.net/manual/en/function.checkdate.php
        if (!checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException('The target day is not a real date.');
        }
    }

    /**
     * @param string $text The payload text to check.
     * @throws InvalidArgumentException When it is too long or is not valid JSON.
     */
    private function assertPayload(string $text): void
    {
        if (strlen($text) > self::PAYLOAD_MAX_BYTES) {
            throw new InvalidArgumentException('The payload is larger than 8 KiB.');
        }
        try {
            json_decode($text, true, 32, JSON_THROW_ON_ERROR); // only checking that it parses
        } catch (JsonException) {
            throw new InvalidArgumentException('The payload is not valid JSON.');
        }
    }
}
