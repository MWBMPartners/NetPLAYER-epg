<?php
/**
 * Tests for RobotsRules (RFC 9309): groups, longest match, Allow tie, wildcards, end anchor, encoding, Crawl-delay. PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Collector\RobotsRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pure parser checks with made-up robots.txt files. Docs: https://www.rfc-editor.org/rfc/rfc9309
 */
final class RobotsRulesTest extends TestCase
{
    /**
     * @param string $body A robots.txt.
     * @return RobotsRules The rules for our token.
     */
    private function rules(string $body): RobotsRules
    {
        return RobotsRules::parse($body, 'NetPLAYER-EPG');
    }

    /** An empty file allows everything. */
    public function testEmptyFileAllowsAll(): void
    {
        self::assertTrue($this->rules('')->isAllowed('/anything?x=1'));
        self::assertNull($this->rules('')->crawlDelayMs());
    }

    /** Disallow: / blocks all; an empty Disallow blocks nothing. */
    public function testDisallowAllAndEmptyDisallow(): void
    {
        self::assertFalse($this->rules("User-agent: *\nDisallow: /\n")->isAllowed('/guide'));
        self::assertTrue($this->rules("User-agent: *\nDisallow:\n")->isAllowed('/guide'));
    }

    /** Our own group beats the "*" group, whichever comes first. */
    public function testSpecificGroupBeatsStar(): void
    {
        $body = "User-agent: *\nDisallow: /\n\nUser-agent: netplayer-epg\nDisallow: /private\n";
        $rules = $this->rules($body);
        self::assertTrue($rules->isAllowed('/guide'));
        self::assertFalse($rules->isAllowed('/private/x'));
        // The "*" group alone applies to someone else.
        self::assertFalse(RobotsRules::parse($body, 'OtherBot')->isAllowed('/guide'));
    }

    /** Several User-agent lines in a row share one group; two groups naming us are merged. */
    public function testSharedAndMergedGroups(): void
    {
        $shared = "User-agent: other\nUser-agent: NetPLAYER-EPG\nDisallow: /a\n";
        self::assertFalse($this->rules($shared)->isAllowed('/a'));
        $merged = "User-agent: NetPLAYER-EPG\nDisallow: /a\n\nUser-agent: x\nDisallow: /z\n\nUser-agent: NetPLAYER-EPG\nDisallow: /b\n";
        $rules = $this->rules($merged);
        self::assertFalse($rules->isAllowed('/a'));
        self::assertFalse($rules->isAllowed('/b'));
        self::assertTrue($rules->isAllowed('/z'));
    }

    /** The longest matching rule wins, in either order. */
    public function testLongestMatchWins(): void
    {
        $one = $this->rules("User-agent: *\nDisallow: /guide\nAllow: /guide/today\n");
        self::assertFalse($one->isAllowed('/guide/tomorrow'));
        self::assertTrue($one->isAllowed('/guide/today'));
        $two = $this->rules("User-agent: *\nAllow: /guide/today\nDisallow: /guide\n");
        self::assertTrue($two->isAllowed('/guide/today/1'));
        self::assertFalse($two->isAllowed('/guide'));
    }

    /** When Allow and Disallow match equally long, Allow wins. */
    public function testAllowWinsTie(): void
    {
        self::assertTrue($this->rules("User-agent: *\nDisallow: /page\nAllow: /page\n")->isAllowed('/page'));
        self::assertTrue($this->rules("User-agent: *\nAllow: /page\nDisallow: /page\n")->isAllowed('/page'));
    }

    /**
     * @return array<string, array{string, string, bool}> Rule, path, whether allowed.
     */
    public static function patternCases(): array
    {
        return [
            'star in the middle' => ['Disallow: /a/*/c', '/a/b/c', false],
            'star matches nothing' => ['Disallow: /a/*c', '/a/c', false],
            'star not matching' => ['Disallow: /a/*/c', '/a/b/d', true],
            'trailing star same as none' => ['Disallow: /a*', '/abc', false],
            'dollar anchors the end' => ['Disallow: /*.xml$', '/guide/day.xml', false],
            'dollar does not match longer' => ['Disallow: /*.xml$', '/guide/day.xml?x=1', true],
            'dollar exact path' => ['Disallow: /end$', '/end', false],
            'dollar exact path longer' => ['Disallow: /end$', '/ending', true],
            'prefix match' => ['Disallow: /fish', '/fish.html', false],
            'prefix is case sensitive' => ['Disallow: /fish', '/Fish', true],
            'prefix must start at root' => ['Disallow: /fish', '/x/fish', true],
            'query is part of the path' => ['Disallow: /*?id=', '/page?id=7', false],
            'percent encoded unreserved is decoded' => ['Disallow: /a%62c', '/abc', false],
            'percent encoded in path is decoded' => ['Disallow: /abc', '/a%62c', false],
            'lower case hex matches upper case hex' => ['Disallow: /a%2fb', '/a%2Fb', false],
            'encoded slash stays distinct' => ['Disallow: /a/b', '/a%2Fb', true],
            'raw non-ascii equals its encoding' => ['Disallow: /caf%C3%A9', "/caf\xC3\xA9", false],
            'raw non-ascii in the rule' => ['Disallow: /caf' . "\xC3\xA9", '/caf%c3%a9', false],
            'many stars stay fast and correct' => ['Disallow: /*a*a*a*a*a*a*a*a*a*a*b', '/' . 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', true],
        ];
    }

    /**
     * @param string $line The rule line.
     * @param string $path The path to test.
     * @param bool $allowed Expected answer.
     */
    #[DataProvider('patternCases')]
    public function testPatterns(string $line, string $path, bool $allowed): void
    {
        self::assertSame($allowed, $this->rules("User-agent: *\n" . $line . "\n")->isAllowed($path));
    }

    /** An empty path is "/". */
    public function testEmptyPathIsRoot(): void
    {
        self::assertFalse($this->rules("User-agent: *\nDisallow: /\n")->isAllowed(''));
    }

    /** Field names are case-insensitive; comments, blank lines, odd line endings and a BOM are fine. */
    public function testFormattingTolerance(): void
    {
        $body = "\xEF\xBB\xBFUSER-AGENT: *   # everyone\r\n\r\nDISALLOW: /x # no\rALLOW: /x/y\nnot a field line\nSitemap: https://example.test/s.xml\n";
        $rules = $this->rules($body);
        self::assertFalse($rules->isAllowed('/x'));
        self::assertTrue($rules->isAllowed('/x/y'));
        self::assertTrue($rules->isAllowed('/other'));
    }

    /** Rules before any User-agent line are ignored. */
    public function testRulesBeforeGroupIgnored(): void
    {
        self::assertTrue($this->rules("Disallow: /\nUser-agent: *\nDisallow: /b\n")->isAllowed('/a'));
    }

    /** Crawl-delay is read in seconds (decimals allowed), capped, and the longest of merged groups wins. */
    public function testCrawlDelay(): void
    {
        self::assertSame(10000, $this->rules("User-agent: *\nCrawl-delay: 10\n")->crawlDelayMs());
        self::assertSame(1500, $this->rules("User-agent: *\nCrawl-delay: 1.5\n")->crawlDelayMs());
        self::assertSame(RobotsRules::MAX_CRAWL_DELAY_MS, $this->rules("User-agent: *\nCrawl-delay: 999999\n")->crawlDelayMs());
        self::assertNull($this->rules("User-agent: *\nCrawl-delay: soon\n")->crawlDelayMs());
        self::assertNull($this->rules("User-agent: *\nCrawl-delay: -4\n")->crawlDelayMs());
        // The delay of our own group is used, not the "*" group's.
        self::assertSame(2000, $this->rules("User-agent: *\nCrawl-delay: 60\n\nUser-agent: NetPLAYER-EPG\nCrawl-delay: 2\n")->crawlDelayMs());
        // The first valid delay in a group wins; across merged groups the longest wins.
        self::assertSame(3000, $this->rules("User-agent: *\nCrawl-delay: 3\nCrawl-delay: 9\n")->crawlDelayMs());
        self::assertSame(8000, $this->rules("User-agent: NetPLAYER-EPG\nCrawl-delay: 4\n\nUser-agent: NetPLAYER-EPG\nCrawl-delay: 8\n")->crawlDelayMs());
    }

    /** A very long rule line and a flood of rules are ignored safely. */
    public function testLimits(): void
    {
        $long = "User-agent: *\nDisallow: /" . str_repeat('a', 5000) . "\n";
        self::assertTrue($this->rules($long)->isAllowed('/' . str_repeat('a', 5000)));
        $many = "User-agent: *\n" . str_repeat("Disallow: /x\n", 10050) . "Disallow: /late\n";
        // The rules past the cap are dropped, so "/late" is not blocked, but earlier ones still work.
        $rules = $this->rules($many);
        self::assertFalse($rules->isAllowed('/x'));
        self::assertTrue($rules->isAllowed('/late'));
    }

    /** Normalising is stable and idempotent. */
    public function testNormalise(): void
    {
        self::assertSame('/abc', RobotsRules::normalise('/a%62c'));
        self::assertSame('/a%2Fb', RobotsRules::normalise('/a%2fb'));
        self::assertSame('/a%20b', RobotsRules::normalise('/a b'));
        self::assertSame('/a%', RobotsRules::normalise('/a%'));
        self::assertSame('/a%zz', RobotsRules::normalise('/a%zz'));
        self::assertSame('/*$', RobotsRules::normalise('/*$'));
        self::assertSame(RobotsRules::normalise('/a%2Fb'), RobotsRules::normalise(RobotsRules::normalise('/a%2fb')));
    }
}
