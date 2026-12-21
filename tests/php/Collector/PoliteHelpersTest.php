<?php
/**
 * Tests for CacheControl, ChallengePage and Backoff (pure helpers). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Collector\Backoff;
use NetPlayerEpg\Collector\CacheControl;
use NetPlayerEpg\Collector\ChallengePage;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Small pure-helper checks.
 */
final class PoliteHelpersTest extends TestCase
{
    /** No header asks for nothing. */
    public function testCacheControlAbsent(): void
    {
        $control = CacheControl::fromHeader(null);
        self::assertFalse($control->noStore);
        self::assertFalse($control->noCache);
        self::assertNull($control->maxAgeSeconds);
    }

    /** Directives are read in any case, with quotes and spaces. */
    public function testCacheControlDirectives(): void
    {
        $control = CacheControl::fromHeader('Public, MAX-AGE="3600" , No-Cache');
        self::assertTrue($control->noCache);
        self::assertFalse($control->noStore);
        self::assertSame(3600, $control->maxAgeSeconds);
        self::assertTrue(CacheControl::fromHeader('no-store')->noStore);
    }

    /** A bad, repeated or huge max-age is handled safely. */
    public function testCacheControlMaxAgeEdges(): void
    {
        self::assertNull(CacheControl::fromHeader('max-age=abc')->maxAgeSeconds);
        self::assertNull(CacheControl::fromHeader('max-age=-5')->maxAgeSeconds);
        self::assertSame(10, CacheControl::fromHeader('max-age=10, max-age=99')->maxAgeSeconds);
        self::assertSame(CacheControl::MAX_AGE_CEILING, CacheControl::fromHeader('max-age=99999999999')->maxAgeSeconds);
        self::assertSame(0, CacheControl::fromHeader('max-age=0')->maxAgeSeconds);
    }

    /** HTML that was not asked for is a challenge page; HTML that was asked for is not. */
    public function testChallengeByType(): void
    {
        self::assertTrue(ChallengePage::detect('text/html; charset=utf-8', '<html>hello</html>', ['application/xml']));
        self::assertFalse(ChallengePage::detect('text/html', '<html>hello</html>', ['text/html']));
        // No expected types stated: the type alone proves nothing.
        self::assertFalse(ChallengePage::detect('text/html', '<html>hello</html>', []));
    }

    /** Marker phrases are found in unexpected replies, in any case. */
    public function testChallengeByMarker(): void
    {
        self::assertTrue(ChallengePage::detect(null, 'Please Verify You Are Human to continue', ['application/json']));
        self::assertTrue(ChallengePage::detect('text/plain', 'cf-chl-bypass', []));
        self::assertTrue(ChallengePage::detect('application/octet-stream', 'ARE YOU A ROBOT?', ['application/json']));
        self::assertTrue(ChallengePage::detect('text/html', 'a captcha is needed', ['text/html']));
    }

    /** A programme description that says "captcha" inside an expected data type never counts. */
    public function testMarkerInsideExpectedDataIsFine(): void
    {
        self::assertFalse(ChallengePage::detect('application/xml; charset=utf-8', '<p>A film about a captcha</p>', ['application/xml']));
        self::assertFalse(ChallengePage::detect('application/json', '{"d":"are you a robot?"}', ['application/json']));
    }

    /** Only the start of the body is searched. */
    public function testMarkerBeyondScanWindowIsIgnored(): void
    {
        $body = str_repeat('a', 70000) . 'captcha';
        self::assertFalse(ChallengePage::detect('text/plain', $body, []));
    }

    /** Backoff stays between half and all of the base, and the base doubles up to six hours. */
    public function testBackoffRanges(): void
    {
        $random = new Randomizer(new Mt19937(7));
        $expected = [0 => 60, 1 => 120, 2 => 240, 3 => 480, 8 => 15360, 9 => 21600, 30 => 21600];
        foreach ($expected as $attempt => $base) {
            for ($i = 0; $i < 50; $i++) {
                $delay = Backoff::delaySeconds($attempt, $random);
                self::assertGreaterThanOrEqual(intdiv($base + 1, 2), $delay);
                self::assertLessThanOrEqual($base, $delay);
            }
        }
        // A negative count is treated as zero.
        $delay = Backoff::delaySeconds(-3, $random);
        self::assertGreaterThanOrEqual(30, $delay);
        self::assertLessThanOrEqual(60, $delay);
    }

    /** The same seed gives the same jitter, so tests can pin it. */
    public function testBackoffIsSeedable(): void
    {
        $a = Backoff::delaySeconds(4, new Randomizer(new Mt19937(99)));
        $b = Backoff::delaySeconds(4, new Randomizer(new Mt19937(99)));
        self::assertSame($a, $b);
    }
}
