<?php
/**
 * Tests for the clocks, sleepers and Version.
 *
 * Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Collector\SystemMilliClock;
use NetPlayerEpg\Collector\SystemSleeper;
use NetPlayerEpg\Tests\Collector\Support\FakeMilliClock;
use NetPlayerEpg\Tests\Collector\Support\FakeSleeper;
use NetPlayerEpg\Version;
use PHPUnit\Framework\TestCase;

/**
 * Checks the time and waiting helpers.
 */
final class ClocksTest extends TestCase
{
    /**
     * The fake clock is frozen until advanced and gives whole seconds too.
     */
    public function testFakeMilliClock(): void
    {
        // Start at 1 700 000 000 500 ms.
        $clock = new FakeMilliClock(1_700_000_000_500);
        self::assertSame(1_700_000_000_500, $clock->nowMs());
        self::assertSame(1_700_000_000, $clock->now());
        // Move on 700 ms: the second rolls over.
        $clock->advanceMs(700);
        self::assertSame(1_700_000_001_200, $clock->nowMs());
        self::assertSame(1_700_000_001, $clock->now());
    }

    /**
     * The fake sleeper advances the clock and records every call.
     */
    public function testFakeSleeper(): void
    {
        // A clock and a sleeper tied to it.
        $clock = new FakeMilliClock(0);
        $sleeper = new FakeSleeper($clock);
        // Sleep twice, then once with zero and once negative.
        $sleeper->sleepMs(1000);
        $sleeper->sleepMs(250);
        $sleeper->sleepMs(0);
        $sleeper->sleepMs(-5);
        // Time moved by the positive waits only; all calls recorded.
        self::assertSame(1250, $clock->nowMs());
        self::assertSame([1000, 250, 0, -5], $sleeper->calls);
    }

    /**
     * The real clock agrees with PHP's time and the millisecond value matches the second value.
     */
    public function testSystemMilliClock(): void
    {
        // Read the real clock.
        $clock = new SystemMilliClock();
        $before = time();
        $ms = $clock->nowMs();
        $after = time();
        // Milliseconds lie between the two time() readings.
        self::assertGreaterThanOrEqual($before * 1000, $ms);
        self::assertLessThan(($after + 1) * 1000, $ms);
        // now() is whole seconds.
        self::assertGreaterThanOrEqual($before, $clock->now());
    }

    /**
     * The real sleeper waits roughly as asked, and ignores zero or negative.
     */
    public function testSystemSleeper(): void
    {
        // A short real wait.
        $sleeper = new SystemSleeper();
        $start = microtime(true);
        $sleeper->sleepMs(20);
        // At least about 15 ms passed (allowing for timer rounding).
        self::assertGreaterThanOrEqual(0.015, microtime(true) - $start);
        // Zero and negative return at once.
        $start = microtime(true);
        $sleeper->sleepMs(0);
        $sleeper->sleepMs(-100);
        self::assertLessThan(0.05, microtime(true) - $start);
    }

    /**
     * The version is a semantic version.
     */
    public function testVersion(): void
    {
        // Major.minor.patch.
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', Version::CURRENT);
    }
}
