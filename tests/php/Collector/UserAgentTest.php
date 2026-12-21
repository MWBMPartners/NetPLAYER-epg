<?php
/**
 * Tests for UserAgent: the shape and the refusal of missing or placeholder contacts (D-019).
 *
 * Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Collector\UserAgent;
use NetPlayerEpg\Version;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks the header value and the constructor's refusals.
 */
final class UserAgentTest extends TestCase
{
    /**
     * @return array<string,array{0:string,1:string}> Contact page and mailbox pairs that must be refused.
     */
    public static function badContacts(): array
    {
        // Each case: page, mailbox.
        return [
            'missing both' => ['', ''],
            'missing url' => ['', 'epg@guide-team.org'],
            'missing mailbox' => ['https://guide-team.org/bot', ''],
            'http page' => ['http://guide-team.org/bot', 'epg@guide-team.org'],
            'no scheme' => ['guide-team.org/bot', 'epg@guide-team.org'],
            'bad mailbox' => ['https://guide-team.org/bot', 'not-an-email'],
            'example.org page' => ['https://example.org/epg-bot', 'epg@guide-team.org'],
            'example.com subdomain' => ['https://www.example.com/bot', 'epg@guide-team.org'],
            'example mailbox' => ['https://guide-team.org/bot', 'epg-bot@example.org'],
            'example tld' => ['https://guide-team.example/bot', 'epg@guide-team.org'],
            '.invalid page' => ['https://guide-team.invalid/bot', 'epg@guide-team.org'],
            '.invalid mailbox' => ['https://guide-team.org/bot', 'epg@guide-team.invalid'],
            '.test page' => ['https://guide-team.test/bot', 'epg@guide-team.org'],
            '.test mailbox' => ['https://guide-team.org/bot', 'epg@guide-team.test'],
            'localhost page' => ['https://localhost/bot', 'epg@guide-team.org'],
            'localhost mailbox' => ['https://guide-team.org/bot', 'epg@localhost'],
            'space in page' => ['https://guide-team.org/my bot', 'epg@guide-team.org'],
            'semicolon in page' => ['https://guide-team.org/a;b', 'epg@guide-team.org'],
            'bracket in page' => ['https://guide-team.org/a)b', 'epg@guide-team.org'],
            'newline in page' => ["https://guide-team.org/a\nX: y", 'epg@guide-team.org'],
        ];
    }

    /**
     * @param string $url Contact page.
     * @param string $mailbox Contact mailbox.
     */
    #[DataProvider('badContacts')]
    public function testRefusesBadContacts(string $url, string $mailbox): void
    {
        // The constructor throws, so no request can be built.
        $this->expectException(InvalidArgumentException::class);
        new UserAgent($url, $mailbox);
    }

    /**
     * The exact header shape.
     */
    public function testFormat(): void
    {
        // A made-up but non-placeholder contact.
        $agent = new UserAgent('https://guide-team.org/bot', 'epg@guide-team.org');
        // Version comes from Version::CURRENT.
        self::assertSame('NetPLAYER-EPG/' . Version::CURRENT . ' (+https://guide-team.org/bot; epg@guide-team.org)', $agent->toString());
        // An explicit version is used.
        $custom = new UserAgent('https://guide-team.org/bot', 'epg@guide-team.org', '2.3.4');
        self::assertSame('NetPLAYER-EPG/2.3.4 (+https://guide-team.org/bot; epg@guide-team.org)', $custom->toString());
    }

    /**
     * fromConfig reads the two keys.
     */
    public function testFromConfig(): void
    {
        // Good settings.
        $agent = UserAgent::fromConfig(['contact_url' => 'https://guide-team.org/bot', 'contact_mailbox' => 'epg@guide-team.org']);
        self::assertStringContainsString('(+https://guide-team.org/bot; epg@guide-team.org)', $agent->toString());
    }

    /**
     * fromConfig refuses missing keys, wrong types and the shipped placeholder file.
     */
    public function testFromConfigRefusals(): void
    {
        // Count each refusal.
        $refused = 0;
        // Try several bad settings.
        $bad = [
            [],
            ['contact_url' => 'https://guide-team.org/bot'],
            ['contact_mailbox' => 'epg@guide-team.org'],
            ['contact_url' => 42, 'contact_mailbox' => 'epg@guide-team.org'],
            ['contact_url' => 'https://guide-team.org/bot', 'contact_mailbox' => null],
            require dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'collector.example.php',
        ];
        // Each must throw.
        foreach ($bad as $config) {
            try {
                UserAgent::fromConfig($config);
            } catch (InvalidArgumentException) {
                $refused++;
            }
        }
        // All six were refused.
        self::assertSame(6, $refused);
    }
}
