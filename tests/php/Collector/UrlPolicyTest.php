<?php
/**
 * Tests for UrlPolicy: every URL rule of the collector design, section 1.
 *
 * Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Collector\RequestRefused;
use NetPlayerEpg\Collector\UrlPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks accepted and refused URLs.
 */
final class UrlPolicyTest extends TestCase
{
    /**
     * @return array<string,array{0:string,1:string}> URL => expected reason code.
     */
    public static function refusedUrls(): array
    {
        // Each case: URL, reason.
        return [
            'http not listed' => ['http://guide.test-provider.com/a', 'scheme'],
            'ftp' => ['ftp://guide.provider.com/a', 'scheme'],
            'file' => ['file:///etc/passwd', 'scheme'],
            'no scheme' => ['guide.provider.com/a', 'scheme'],
            'user info' => ['https://user:pw@guide.provider.com/a', 'user_info'],
            'user only' => ['https://user@guide.provider.com/a', 'user_info'],
            'empty user' => ['https://@guide.provider.com/a', 'user_info'],
            'user trick' => ['https://guide.provider.com@evil.com/a', 'user_info'],
            'unlisted port' => ['https://guide.provider.com:8443/a', 'port'],
            'ipv4 literal' => ['https://127.0.0.1/a', 'ip_literal'],
            'ipv6 literal' => ['https://[::1]/a', 'ip_literal'],
            'ipv6 mapped literal' => ['https://[::ffff:127.0.0.1]/a', 'ip_literal'],
            'hex trick' => ['https://0x7f.1/a', 'bad_host'],
            'decimal trick' => ['https://2130706433/a', 'bad_host'],
            'octal trick' => ['https://0177.0.0.1/a', 'bad_host'],
            'short trick' => ['https://127.1/a', 'bad_host'],
            'all hex trick' => ['https://0x7f000001/a', 'bad_host'],
            'trailing dot' => ['https://guide.provider.com./a', 'bad_host'],
            'underscore host' => ['https://gu_ide.provider.com/a', 'bad_host'],
            'empty label' => ['https://guide..provider.com/a', 'bad_host'],
            'non-ascii host' => ["https://g\u{00fc}ide.provider.com/a", 'bad_character'],
            'space' => ['https://guide.provider.com/a b', 'bad_character'],
            'backslash' => ['https://guide.provider.com\\@evil.com/a', 'bad_character'],
            'backslash path' => ['https://guide.provider.com/a\\b', 'bad_character'],
            'CR LF' => ["https://guide.provider.com/a\r\nHost: evil.com", 'bad_character'],
            'LF' => ["https://guide.provider.com/a\nb", 'bad_character'],
            'tab' => ["https://guide.provider.com/a\tb", 'bad_character'],
            'NUL' => ["https://guide.provider.com/a\0b", 'bad_character'],
            'too long' => ['https://guide.provider.com/' . str_repeat('a', 2000), 'too_long'],
            'no host' => ['https:///a', 'malformed'],
        ];
    }

    /**
     * @param string $url URL that must be refused.
     * @param string $reason Expected reason code.
     */
    #[DataProvider('refusedUrls')]
    public function testRefuses(string $url, string $reason): void
    {
        // Expect the permanent refusal.
        try {
            UrlPolicy::check($url);
            self::fail('The URL should have been refused.');
        } catch (RequestRefused $refused) {
            // The code says which rule fired.
            self::assertSame($reason, $refused->getReason());
            // The message never repeats the URL (it may hold a key).
            self::assertStringNotContainsString('provider.com', $refused->getMessage());
        }
    }

    /**
     * A URL of exactly 2000 characters passes.
     */
    public function testAcceptsMaximumLength(): void
    {
        // Build a URL of exactly 2000 characters.
        $base = 'https://guide.provider.com/';
        // Pad the path.
        $url = $base . str_repeat('a', 2000 - strlen($base));
        // It passes.
        self::assertSame(2000, strlen($url));
        // And parses.
        self::assertSame('guide.provider.com', UrlPolicy::check($url)->host);
    }

    /**
     * Plain https is accepted, the host is lower-cased and the fragment dropped.
     */
    public function testAcceptsHttpsAndDropsFragment(): void
    {
        // A normal URL with mixed case, a query and a fragment.
        $parsed = UrlPolicy::check('HTTPS://Guide.Provider.com/epg/day?d=2027-01-01&x=1#top');
        // Parts as expected.
        self::assertSame('https', $parsed->scheme);
        self::assertSame('guide.provider.com', $parsed->host);
        self::assertSame(443, $parsed->port);
        self::assertSame('/epg/day?d=2027-01-01&x=1', $parsed->pathAndQuery);
        self::assertSame('https://guide.provider.com/epg/day?d=2027-01-01&x=1', $parsed->toString());
    }

    /**
     * An empty path becomes "/".
     */
    public function testEmptyPathBecomesSlash(): void
    {
        // Host only.
        self::assertSame('/', UrlPolicy::check('https://guide.provider.com')->pathAndQuery);
    }

    /**
     * Plain http works only for a listed host.
     */
    public function testHttpOnlyForListedHosts(): void
    {
        // Listed host passes.
        $parsed = UrlPolicy::check('http://old.provider.com/a', ['old.provider.com']);
        // Port 80, written back without a port.
        self::assertSame(80, $parsed->port);
        self::assertSame('http://old.provider.com/a', $parsed->toString());
        // A different host is still refused.
        $this->expectException(RequestRefused::class);
        UrlPolicy::check('http://other.provider.com/a', ['old.provider.com']);
    }

    /**
     * Ports 443 and 80 are fine, others only when listed.
     */
    public function testPorts(): void
    {
        // Explicit default port.
        self::assertSame(443, UrlPolicy::check('https://guide.provider.com:443/a')->port);
        // A listed port passes and is written back.
        $parsed = UrlPolicy::check('https://guide.provider.com:8443/a', [], [8443]);
        self::assertSame(8443, $parsed->port);
        self::assertSame('https://guide.provider.com:8443/a', $parsed->toString());
    }
}
