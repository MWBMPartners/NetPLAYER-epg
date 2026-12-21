<?php
/**
 * Tests for RetryAfter: seconds, the three HTTP date forms, past dates, junk and the ceiling. PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Collector\RetryAfter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks Retry-After reading. A made-up "now" of 2026-12-21 00:00:00 UTC is used for the date forms.
 */
final class RetryAfterTest extends TestCase
{
    /**
     * The made-up current time: 2026-12-21 00:00:00 UTC in Unix seconds.
     */
    private const NOW = 1797811200;

    /**
     * @return array<string, array{string, int|null}> Header text and the expected seconds.
     */
    public static function cases(): array
    {
        return [
            'plain seconds' => ['120', 120],
            'zero' => ['0', 0],
            'spaces around' => ['  45 ', 45],
            'imf-fixdate 90 s ahead' => ['Mon, 21 Dec 2026 00:01:30 GMT', 90],
            'rfc 850 form 1 h ahead' => ['Monday, 21-Dec-26 01:00:00 GMT', 3600],
            'asctime form, two spaces' => ['Mon Dec  21 00:00:10 2026', 10],
            'date in the past means no wait' => ['Sun, 20 Dec 2026 00:00:00 GMT', 0],
            'huge number is lowered' => ['99999999999999999999', RetryAfter::MAX_SECONDS],
            'ten digits is lowered' => ['4000000000', RetryAfter::MAX_SECONDS],
            'far future date is lowered' => ['Fri, 31 Dec 2100 00:00:00 GMT', RetryAfter::MAX_SECONDS],
            'empty' => ['', null],
            'negative' => ['-5', null],
            'decimal' => ['1.5', null],
            'words' => ['soon', null],
            'date with trailing junk' => ['Mon, 21 Dec 2026 00:01:30 GMT extra', null],
            'impossible date' => ['Mon, 31 Feb 2026 00:00:00 GMT', null],
        ];
    }

    /**
     * @param string $header The header value.
     * @param int|null $expected Expected seconds, or null when not understood.
     */
    #[DataProvider('cases')]
    public function testParse(string $header, ?int $expected): void
    {
        self::assertSame($expected, RetryAfter::parse($header, self::NOW));
    }
}
