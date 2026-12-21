<?php
/**
 * Tests the small pure helpers (time reading and text cleaning) with made-up values.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Legacy;

use NetPlayerEpg\Legacy\LegacyText;
use NetPlayerEpg\Legacy\LegacyTimes;
use PHPUnit\Framework\TestCase;

/**
 * LegacyTimes and LegacyText.
 */
final class LegacyHelpersTest extends TestCase
{
    /** Timestamps are UTC. */
    public function testUtc(): void
    {
        self::assertSame(1796119200, LegacyTimes::utc('2026-12-01 10:00:00'));
    }

    /** Datetimes are UK time: summer is one hour behind UTC, winter equal. */
    public function testLondon(): void
    {
        self::assertSame(gmmktime(11, 0, 0, 7, 1, 2026), LegacyTimes::london('2026-07-01 12:00:00'));
        self::assertSame(gmmktime(12, 0, 0, 12, 1, 2026), LegacyTimes::london('2026-12-01 12:00:00'));
    }

    /** Zero, impossible and odd dates read as no date. */
    public function testNoDate(): void
    {
        self::assertNull(LegacyTimes::utc('0000-00-00 00:00:00'));
        self::assertNull(LegacyTimes::utc('2026-02-31 10:00:00'));
        self::assertNull(LegacyTimes::utc('2026-12-01 25:00:00'));
        self::assertNull(LegacyTimes::utc('yesterday'));
        self::assertNull(LegacyTimes::utc(null));
    }

    /** Cleaning, cutting, splitting and slugs. */
    public function testText(): void
    {
        self::assertSame('a b', LegacyText::line("a\tb\n"));
        self::assertNull(LegacyText::line("  \n"));
        self::assertNull(LegacyText::line("bad \xFF utf8"));
        self::assertSame("a\nb", LegacyText::block("a\nb\x00"));
        self::assertSame('héllo', LegacyText::fit('héllo wörld', 5));
        self::assertSame(['a', 'b'], LegacyText::lines("a\r\n b \n\na"));
        self::assertSame('zeta-1.x', LegacyText::slug(' Zeta 1.X!', 40));
        self::assertSame('', LegacyText::slug('!!!', 40));
    }
}
