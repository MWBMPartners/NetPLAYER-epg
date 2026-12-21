<?php
/**
 * A millisecond clock that only moves when a test says so.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector\Support;

use NetPlayerEpg\Collector\MilliClock;

/**
 * Test clock: frozen until advanceMs() is called.
 */
final class FakeMilliClock implements MilliClock
{
    /**
     * @param int $nowMs The starting time in Unix milliseconds.
     */
    public function __construct(private int $nowMs) // current fake time
    {
    }

    /**
     * @return int Current fake time in Unix seconds.
     */
    public function now(): int
    {
        // Whole seconds from the milliseconds.
        return intdiv($this->nowMs, 1000);
    }

    /**
     * @return int Current fake time in Unix milliseconds.
     */
    public function nowMs(): int
    {
        // The stored time.
        return $this->nowMs;
    }

    /**
     * @param int $ms Milliseconds to move forward.
     */
    public function advanceMs(int $ms): void
    {
        // Move the fake time on.
        $this->nowMs += $ms;
    }
}
