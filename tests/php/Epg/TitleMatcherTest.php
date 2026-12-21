<?php
/**
 * Proves the title key and title similarity helpers (docs/DATABASE-DESIGN.md section 4, step 10). No database.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Epg;

use NetPlayerEpg\Epg\TitleMatcher;
use PHPUnit\Framework\TestCase;

/**
 * Tests for `TitleMatcher`.
 */
final class TitleMatcherTest extends TestCase
{
    /** Case and punctuation do not matter. */
    public function testKeyIgnoresCaseAndPunctuation(): void
    {
        self::assertSame('the news at six', TitleMatcher::key("  The News -- at SIX! "));
    }

    /** Letters of other scripts and digits are kept. */
    public function testKeyKeepsOtherScriptsAndDigits(): void
    {
        self::assertSame('жизнь 2', TitleMatcher::key('жизнь, 2'));
    }

    /** An empty or symbol-only title becomes the untitled key; bad UTF-8 does too. */
    public function testKeyFallsBackToUntitled(): void
    {
        self::assertSame(TitleMatcher::UNTITLED, TitleMatcher::key(''));
        self::assertSame(TitleMatcher::UNTITLED, TitleMatcher::key('!!! ---'));
        self::assertSame(TitleMatcher::UNTITLED, TitleMatcher::key("bad \xC3\x28 bytes"));
    }

    /** A long title is cut to 200 characters with no trailing space. */
    public function testKeyIsCutToTheColumnLimit(): void
    {
        $key = TitleMatcher::key(str_repeat('word ', 100));
        self::assertLessThanOrEqual(TitleMatcher::KEY_MAX, strlen($key));
        self::assertSame(rtrim($key), $key);
    }

    /** Identical keys score 100 and unlike keys score low. */
    public function testSimilarity(): void
    {
        self::assertSame(100, TitleMatcher::similarity('news', 'news'));
        self::assertSame(100, TitleMatcher::similarity(TitleMatcher::UNTITLED, TitleMatcher::UNTITLED));
        self::assertLessThan(60, TitleMatcher::similarity('drama one', 'quiz night'));
        self::assertGreaterThanOrEqual(60, TitleMatcher::similarity('the news', 'the news at six'));
    }
}
