<?php
/**
 * Tests the cURL options CurlTransport builds, the pinned-address comparison and the request/reply value objects.
 * No network is used, so TLS settings can be checked here even though php -S cannot serve HTTPS.
 *
 * Made-up data only (B5). Option reference: https://curl.se/libcurl/c/curl_easy_setopt.html
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Collector\CurlTransport;
use NetPlayerEpg\Collector\PinnedRequest;
use NetPlayerEpg\Collector\RequestRefused;
use NetPlayerEpg\Collector\TransportFailed;
use NetPlayerEpg\Collector\TransportReply;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks option wiring without sending anything.
 */
final class CurlTransportOptionsTest extends TestCase
{
    /**
     * @param string $url The URL.
     * @param string $ip The pinned address.
     * @param bool $allowHttp Whether plain http is allowed.
     * @param int $port The port.
     * @return PinnedRequest A request with fixed made-up values.
     */
    private function make(string $url, string $ip, bool $allowHttp, int $port): PinnedRequest
    {
        // Fixed timeouts and cap.
        return new PinnedRequest('GET', $url, 'feed.test.invalid', $port, $ip, ['Accept' => 'text/xml'], 10000, 28000, 20_971_520, $allowHttp);
    }

    /**
     * An https request gets every safety option.
     */
    public function testHttpsOptions(): void
    {
        // Build the options.
        $options = (new CurlTransport())->buildOptions($this->make('https://feed.test.invalid/guide.xml', '203.0.113.5', false, 443));
        // Redirects are never followed.
        self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        // No proxy, and the environment is ignored.
        self::assertSame('', $options[CURLOPT_PROXY]);
        self::assertSame('*', $options[CURLOPT_NOPROXY]);
        // TLS: certificate and host name checked, TLS 1.2 minimum.
        self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        self::assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        self::assertSame(CURL_SSLVERSION_TLSv1_2, $options[CURLOPT_SSLVERSION]);
        // Timeouts and slow-connection limits.
        self::assertSame(10000, $options[CURLOPT_CONNECTTIMEOUT_MS]);
        self::assertSame(28000, $options[CURLOPT_TIMEOUT_MS]);
        self::assertSame(1024, $options[CURLOPT_LOW_SPEED_LIMIT]);
        self::assertSame(15, $options[CURLOPT_LOW_SPEED_TIME]);
        // gzip asked for, size cap declared.
        self::assertSame('gzip', $options[CURLOPT_ENCODING]);
        self::assertSame(20_971_520, $options[CURLOPT_MAXFILESIZE_LARGE]);
        // The pin.
        self::assertSame(['feed.test.invalid:443:203.0.113.5'], $options[CURLOPT_RESOLVE]);
        // No cookie engine switched on.
        self::assertArrayNotHasKey(CURLOPT_COOKIEFILE, $options);
        self::assertArrayNotHasKey(CURLOPT_COOKIEJAR, $options);
        // Only https is allowed, for the request and for redirects.
        self::assertSame('https', $options[CURLOPT_PROTOCOLS_STR]);
        self::assertSame('https', $options[CURLOPT_REDIR_PROTOCOLS_STR]);
        // Header lines include ours.
        self::assertContains('Accept: text/xml', $options[CURLOPT_HTTPHEADER]);
    }

    /**
     * An http-allowed request widens only the protocol list.
     */
    public function testHttpAllowedOptions(): void
    {
        // Plain http on port 8080.
        $options = (new CurlTransport())->buildOptions($this->make('http://feed.test.invalid:8080/x', '203.0.113.5', true, 8080));
        // Both schemes now.
        self::assertSame('http,https', $options[CURLOPT_PROTOCOLS_STR]);
        self::assertSame('http,https', $options[CURLOPT_REDIR_PROTOCOLS_STR]);
        // TLS settings are still set for any https hop.
        self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        self::assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        self::assertSame(['feed.test.invalid:8080:203.0.113.5'], $options[CURLOPT_RESOLVE]);
    }

    /**
     * IPv6 addresses go in brackets in the pin.
     */
    public function testIpv6PinUsesBrackets(): void
    {
        // A documentation-range IPv6 address.
        $options = (new CurlTransport())->buildOptions($this->make('https://feed.test.invalid/x', '2001:db8::5', false, 443));
        // Brackets.
        self::assertSame(['feed.test.invalid:443:[2001:db8::5]'], $options[CURLOPT_RESOLVE]);
    }

    /**
     * The pinned-address comparison normalises IPv6 and rejects mismatches and rubbish.
     */
    #[DataProvider('ipCases')]
    public function testPrimaryIpMatches(string $pinned, string $actual, bool $expected): void
    {
        // Compare.
        self::assertSame($expected, CurlTransport::primaryIpMatches($pinned, $actual));
    }

    /**
     * @return array<string,array{string,string,bool}> Cases.
     */
    public static function ipCases(): array
    {
        // Pinned, actual, expected.
        return [
            'same v4' => ['203.0.113.5', '203.0.113.5', true],
            'different v4' => ['203.0.113.5', '203.0.113.6', false],
            'same v6 different spelling' => ['2001:db8::1', '2001:0db8:0:0:0:0:0:1', true],
            'different v6' => ['2001:db8::1', '2001:db8::2', false],
            'v4 versus v6' => ['203.0.113.5', '2001:db8::1', false],
            'v4 versus mapped v6' => ['203.0.113.5', '::ffff:203.0.113.5', false],
            'empty actual' => ['203.0.113.5', '', false],
            'rubbish pinned' => ['not-an-ip', '203.0.113.5', false],
        ];
    }

    /**
     * PinnedRequest refuses unusable input.
     */
    public function testPinnedRequestValidation(): void
    {
        // Wrong method.
        $this->expectInvalid(static fn (): PinnedRequest => new PinnedRequest('POST', 'https://a.test.invalid/', 'a.test.invalid', 443, '203.0.113.5', [], 1, 1, 1, false));
        // Pinned value is not an IP.
        $this->expectInvalid(static fn (): PinnedRequest => new PinnedRequest('GET', 'https://a.test.invalid/', 'a.test.invalid', 443, 'a.test.invalid', [], 1, 1, 1, false));
        // Bad port.
        $this->expectInvalid(static fn (): PinnedRequest => new PinnedRequest('GET', 'https://a.test.invalid/', 'a.test.invalid', 0, '203.0.113.5', [], 1, 1, 1, false));
        // Zero cap.
        $this->expectInvalid(static fn (): PinnedRequest => new PinnedRequest('GET', 'https://a.test.invalid/', 'a.test.invalid', 443, '203.0.113.5', [], 1, 1, 0, false));
        // Header injection in a value.
        $this->expectInvalid(static fn (): PinnedRequest => new PinnedRequest('GET', 'https://a.test.invalid/', 'a.test.invalid', 443, '203.0.113.5', ['X-A' => "b\r\nX-Evil: 1"], 1, 1, 1, false));
        // Header injection in a name.
        $this->expectInvalid(static fn (): PinnedRequest => new PinnedRequest('GET', 'https://a.test.invalid/', 'a.test.invalid', 443, '203.0.113.5', ["X-A\r\nX-Evil" => 'b'], 1, 1, 1, false));
    }

    /**
     * Plain http without the flag, and other schemes, are refused for good.
     */
    public function testPinnedRequestSchemeRefused(): void
    {
        // http without the flag.
        try {
            $this->make('http://feed.test.invalid/', '203.0.113.5', false, 80);
            self::fail('Expected a refusal.');
        } catch (RequestRefused $error) {
            self::assertSame('scheme', $error->getReason());
        }
        // A file URL even with the flag.
        try {
            $this->make('file:///etc/passwd', '203.0.113.5', true, 80);
            self::fail('Expected a refusal.');
        } catch (RequestRefused $error) {
            self::assertSame('scheme', $error->getReason());
        }
    }

    /**
     * The failure and reply value objects expose what they were given.
     */
    public function testValueObjects(): void
    {
        // A failure.
        $failure = new TransportFailed(TransportFailed::TLS, false, 'Secure connection failed.');
        self::assertSame('tls', $failure->getReason());
        self::assertFalse($failure->isRetryable());
        self::assertSame('Secure connection failed.', $failure->getMessage());
        // A reply with two values for one header.
        $reply = new TransportReply(200, ['set-thing' => ['a', 'b']], 'x', '203.0.113.5', 12, 1, false);
        self::assertSame('a', $reply->firstHeader('Set-Thing'));
        self::assertNull($reply->firstHeader('other'));
    }

    /**
     * @param callable():PinnedRequest $build Code that must throw InvalidArgumentException.
     */
    private function expectInvalid(callable $build): void
    {
        // Whether the exception arrived.
        $thrown = false;
        // Run it.
        try {
            $build();
        } catch (InvalidArgumentException) {
            // Expected.
            $thrown = true;
        }
        // It must have been thrown.
        self::assertTrue($thrown);
    }
}
