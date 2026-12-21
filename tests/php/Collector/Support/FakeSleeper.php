<?php
/**
 * A sleeper that does not wait: it moves a fake clock on and remembers each call.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector\Support;

use NetPlayerEpg\Collector\Sleeper;

/**
 * Test sleeper.
 */
final class FakeSleeper implements Sleeper
{
    /**
     * @var list<int> Every wait asked for, in order.
     */
    public array $calls = [];

    /**
     * @param FakeMilliClock $clock The clock to move forward when asked to sleep.
     */
    public function __construct(private readonly FakeMilliClock $clock) // clock to advance
    {
    }

    /**
     * @param int $ms Milliseconds to "wait".
     */
    public function sleepMs(int $ms): void
    {
        // Remember the request, even a zero or negative one.
        $this->calls[] = $ms;
        // Only positive waits move time on.
        if ($ms > 0) {
            $this->clock->advanceMs($ms);
        }
    }
}
