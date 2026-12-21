<?php
/**
 * A made-up adapter for the worker tests: one step per day, a plain-text format, no network.
 *
 * The day's reply is lines of `HH:MM|minutes|Title` (the schedule day's own clock, Europe/London). A line that says
 * `GARBLED` makes the parser refuse the reply. The services reply is lines of `bearer|serviceRef`.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector\Support;

use NetPlayerEpg\Collector\ChannelMapping;
use NetPlayerEpg\Collector\DayBounds;
use NetPlayerEpg\Collector\DiscoveredService;
use NetPlayerEpg\Collector\DiscoveryContext;
use NetPlayerEpg\Collector\DiscoveryResult;
use NetPlayerEpg\Collector\FetchedBodies;
use NetPlayerEpg\Collector\FetchStep;
use NetPlayerEpg\Collector\NormalisedAiring;
use NetPlayerEpg\Collector\ParsedDay;
use NetPlayerEpg\Collector\ParsedDayInvalid;
use NetPlayerEpg\Collector\Provider;
use NetPlayerEpg\Collector\ProviderCapabilities;
use RuntimeException;

/**
 * Test double for `Provider`.
 */
final class FakeDayProvider implements Provider
{
    /**
     * The made-up host every address uses.
     */
    public const HOST = 'feed.test.invalid';

    /**
     * @param string $code The provider code.
     * @param int    $maxDaysAhead How far ahead the provider publishes.
     */
    public function __construct(private readonly string $code = 'prov-a', private readonly int $maxDaysAhead = 3)
    {
    }

    /**
     * @param string $channelRef The provider's channel reference.
     * @param string $day        The schedule day.
     * @return string The address of that day's file.
     */
    public static function dayUrl(string $channelRef, string $day): string
    {
        return 'https://' . self::HOST . '/guide/' . $channelRef . '/' . $day;
    }

    /**
     * @return string The address of the services list.
     */
    public static function servicesUrl(): string
    {
        return 'https://' . self::HOST . '/services';
    }

    public function code(): string
    {
        return $this->code;
    }

    public function parserVersion(): string
    {
        return '2026.12.1';
    }

    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities('Europe/London', $this->maxDaysAhead, 1, ['text/plain'], true);
    }

    public function dayBounds(string $targetDay): DayBounds
    {
        return DayBounds::forLocalDay($targetDay, 'Europe/London');
    }

    public function planDay(ChannelMapping $map, string $targetDay): array
    {
        return [new FetchStep('day', self::dayUrl($map->sourceChannelRef, $targetDay), [], [], ['text/plain'])];
    }

    public function parseDay(ChannelMapping $map, string $targetDay, FetchedBodies $bodies): ParsedDay
    {
        $bounds = $this->dayBounds($targetDay);
        $airings = [];
        foreach (explode("\n", trim($bodies->get('day'))) as $line) {
            if ($line === '') {
                continue;
            }
            if ($line === 'LEAKY') {
                // An adapter whose own message quotes an address with a made-up key and password (issue #102).
                throw new RuntimeException('cannot read https://user:pw9secret@' . self::HOST . '/day?apikey=LEAKKEY99&x=1#frag');
            }
            if ($line === 'GARBLED') {
                throw new ParsedDayInvalid('The made-up reply is garbled.');
            }
            $parts = explode('|', $line);
            $clock = explode(':', $parts[0]);
            $start = $bounds->startAt + (int) $clock[0] * 3600 + (int) $clock[1] * 60;
            $airings[] = new NormalisedAiring($start, $start + (int) $parts[1] * 60, 'ref-' . $parts[0], ['title' => $parts[2]]);
        }
        return new ParsedDay($bounds->startAt, $bounds->endAt, $airings);
    }

    public function planDiscovery(DiscoveryContext $ctx): array
    {
        return [new FetchStep('services', self::servicesUrl(), [], [], ['text/plain'])];
    }

    public function parseDiscovery(FetchedBodies $bodies): DiscoveryResult
    {
        $services = [];
        foreach (explode("\n", trim($bodies->get('services'))) as $line) {
            if ($line === '') {
                continue;
            }
            $parts = explode('|', $line);
            $services[] = new DiscoveredService($parts[1], $parts[0], ['bearer_path' => str_replace(':', '/', $parts[0])]);
        }
        return new DiscoveryResult($services);
    }
}
