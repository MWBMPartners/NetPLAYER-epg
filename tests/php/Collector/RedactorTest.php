<?php
/**
 * Tests for Redactor: fake secrets never survive in URLs, headers or text (threat model T5).
 *
 * Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Collector\Redactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks redaction.
 */
final class RedactorTest extends TestCase
{
    /**
     * @return array<string,array{0:string}> Every built-in secret parameter name, in mixed case too.
     */
    public static function secretParams(): array
    {
        // Names from the design.
        $names = ['key', 'apikey', 'api_key', 'token', 'access_token', 'client_id', 'clientid', 'secret', 'signature', 'sig', 'KEY', 'ApiKey', 'Client_ID', 'SIG', '%6bey'];
        // One case per name.
        $cases = [];
        // Walk the names.
        foreach ($names as $name) {
            $cases[$name] = [$name];
        }
        // Give the cases to PHPUnit.
        return $cases;
    }

    /**
     * @param string $name Parameter name that holds a secret.
     */
    #[DataProvider('secretParams')]
    public function testUrlHidesSecretParameters(string $name): void
    {
        // A fake key in the query, with an ordinary parameter beside it.
        $out = (new Redactor())->url('https://guide.provider.com/day?d=2027-01-01&' . $name . '=abcdef123456&x=1');
        // The secret is gone, the rest is intact.
        self::assertStringNotContainsString('abcdef123456', $out);
        self::assertStringContainsString('d=2027-01-01', $out);
        self::assertStringContainsString('x=1', $out);
        self::assertStringContainsString($name . '=[redacted]', $out);
    }

    /**
     * Extra parameter names, fragments, user info and valueless parameters.
     */
    public function testUrlExtrasAndEdges(): void
    {
        // A provider-specific name is hidden only when listed.
        $redactor = new Redactor();
        // Not listed: stays.
        self::assertStringContainsString('widget=abcdef123456', $redactor->url('https://guide.provider.com/x?widget=abcdef123456'));
        // Listed (any case): hidden.
        self::assertSame('https://guide.provider.com/x?widget=[redacted]', $redactor->url('https://guide.provider.com/x?widget=abcdef123456', ['WIDGET']));
        // User info is hidden.
        $out = $redactor->url('https://bob:abcdef123456@guide.provider.com/x');
        self::assertStringNotContainsString('abcdef123456', $out);
        // A valueless parameter and a fragment survive.
        self::assertSame('https://guide.provider.com/x?flag&token=[redacted]#top', $redactor->url('https://guide.provider.com/x?flag&token=abcdef123456#top'));
        // No query at all is unchanged.
        self::assertSame('https://guide.provider.com/x', $redactor->url('https://guide.provider.com/x'));
    }

    /**
     * A known credential value is hidden even in the path of a URL.
     */
    public function testUrlHidesKnownValueInPath(): void
    {
        // The value is registered.
        $redactor = new Redactor(['abcdef123456']);
        // It sits in the path.
        self::assertSame('https://guide.provider.com/v1/[redacted]/day', $redactor->url('https://guide.provider.com/v1/abcdef123456/day'));
    }

    /**
     * Headers: built-in names, credential names, case, and known values in other headers.
     */
    public function testHeaders(): void
    {
        // One known value.
        $redactor = new Redactor(['abcdef123456']);
        // A mixed set of headers.
        $out = $redactor->headers([
            'Authorization' => 'Bearer abcdef123456',
            'proxy-authorization' => 'Basic abcdef123456',
            'COOKIE' => 'sid=abcdef123456',
            'Set-Cookie' => 'sid=abcdef123456; Path=/',
            'X-Api-Token' => 'zzzzzz999999',
            'Accept' => 'application/json',
            'X-Echo' => 'value abcdef123456 here',
        ], ['x-api-token']);
        // Every secret is gone.
        self::assertStringNotContainsString('abcdef123456', implode('|', $out));
        self::assertStringNotContainsString('zzzzzz999999', implode('|', $out));
        // Secret headers lose the whole value; others keep their text.
        self::assertSame('[redacted]', $out['Authorization']);
        self::assertSame('[redacted]', $out['X-Api-Token']);
        self::assertSame('application/json', $out['Accept']);
        self::assertSame('value [redacted] here', $out['X-Echo']);
    }

    /**
     * Text: every known value goes, longest first, and short values are ignored.
     */
    public function testText(): void
    {
        // Two values where one contains the other, plus a too-short one.
        $redactor = new Redactor(['abcdef', 'abcdef123456', 'abc']);
        // The longer is replaced whole, the short one is not registered.
        self::assertSame('error for [redacted] and [redacted] abc', $redactor->text('error for abcdef123456 and abcdef abc'));
        // A value added later is used too.
        $redactor->addSecret('qwerty987654');
        $redactor->addSecret('qwerty987654');
        self::assertSame('x [redacted] y', $redactor->text('x qwerty987654 y'));
        // Exactly 5 characters is ignored, exactly 6 is hidden.
        self::assertSame('12345', $redactor->text('12345'));
        self::assertSame('[redacted]', $redactor->text('abcdef'));
    }
}
