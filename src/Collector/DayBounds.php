<?php
/**
 * The UTC span one schedule day covers (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Half-open span [startAt, endAt) in Unix seconds. A local day is 23 or 25 hours long on clock-change days.
 */
final readonly class DayBounds
{
    /**
     * @param int $startAt First second of the day, Unix seconds (included).
     * @param int $endAt   First second after the day, Unix seconds (excluded).
     * @throws InvalidArgumentException When the end is not after the start.
     */
    public function __construct(
        public int $startAt, // start, included
        public int $endAt // end, excluded
    ) {
        if ($endAt <= $startAt) {
            throw new InvalidArgumentException('A day must end after it starts.');
        }
    }

    /**
     * Works out the bounds of one local calendar day, using the zone's own clock-change rules. Adapters call this
     * from `Provider::dayBounds()`. Docs: https://www.php.net/manual/en/datetimeimmutable.createfromformat.php
     *
     * @param string $targetDay Local day as YYYY-MM-DD.
     * @param string $timeZone  IANA zone name.
     * @return self The span from local midnight to the next local midnight.
     * @throws InvalidArgumentException When the day is not a real date or the zone is unknown.
     */
    public static function forLocalDay(string $targetDay, string $timeZone): self
    {
        // Shape first, so odd input never reaches the date parser.
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $targetDay) !== 1) {
            throw new InvalidArgumentException('The target day must look like YYYY-MM-DD.');
        }
        // An unknown zone is refused with our own message.
        if (!in_array($timeZone, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException('The time zone is not a known zone.');
        }
        $zone = new DateTimeZone($timeZone); // the schedule's zone
        // The leading ! sets every unparsed field (the time) to zero, so this is local midnight.
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $targetDay, $zone);
        // 2027-02-30 would roll over to March, so compare the round trip.
        if ($start === false || $start->format('Y-m-d') !== $targetDay) {
            throw new InvalidArgumentException('The target day is not a real date.');
        }
        // "+1 day" keeps the wall clock, so it lands on the next local midnight whatever the day's length.
        $end = $start->modify('+1 day');
        return new self($start->getTimestamp(), $end->getTimestamp());
    }

    /**
     * @return int How many seconds the day lasts (86400 normally, 82800 or 90000 on clock-change days).
     */
    public function seconds(): int
    {
        return $this->endAt - $this->startAt;
    }
}
