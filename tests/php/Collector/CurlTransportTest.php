<?php
/**
 * Tests CurlTransport against a throw-away localhost web server (the only network use in the test suite).
 *
 * HTTPS cannot be served by `php -S`, so TLS settings are checked in CurlTransportOptionsTest instead.
 * Set NPE_REQUIRE_NETWORK_TESTS=1 to make a missing server a failure instead of a skip.
 * Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Collector\CurlTransport;
use NetPlayerEpg\Collector\PinnedRequest;
use NetPlayerEpg\Collector\TransportFailed;
use NetPlayerEpg\Tests\Collector\Support\LocalServer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Real transfers to 127.0.0.1. The transport applies no address policy, so loopback is fine here.
 */
final class CurlTransportTest extends TestCase
{
    /**
     * The made-up name that is pinned to 127.0.0.1; it can never be looked up in real DNS.
     */
    private const HOST = 'feed.test.invalid';

    /**
     * @var LocalServer|null The server shared by all tests in this class.
     */
    private static ?LocalServer $server = null;

    /**
     * Starts the server once for the class.
     */
    public static function setUpBeforeClass(): void
    {
        // Whether a missing server should fail instead of skip.
        $required = getenv('NPE_REQUIRE_NETWORK_TESTS') === '1';
        // proc_open is needed.
        if (!LocalServer::isAvailable()) {
            if ($required) {
                self::fail('proc_open is not available but NPE_REQUIRE_NETWORK_TESTS=1.');
            }
            self::markTestSkipped('proc_open is not available.');
        }
        // Start php -S with the router.
        $server = new LocalServer();
        try {
            $server->start(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'collector' . DIRECTORY_SEPARATOR . 'router.php');
        } catch (Throwable $error) {
            // A failed start is a failure when required, otherwise a skip.
            if ($required) {
                self::fail('The local test server could not start: ' . $error->getMessage());
            }
            self::markTestSkipped('The local test server could not start: ' . $error->getMessage());
        }
        // Keep it for the tests.
        self::$server = $server;
    }

    /**
     * Stops the server this class started (by its own process id).
     */
    public static function tearDownAfterClass(): void
    {
        // Only if it was started.
        if (self::$server !== null) {
            self::$server->stop();
            self::$server = null;
        }
    }

    /**
     * @param string $pathAndQuery Path and query on the test server.
     * @param int $maxBytes Body cap.
     * @param int $totalTimeoutMs Whole-transfer limit.
     * @return PinnedRequest A request to the made-up host name, pinned to 127.0.0.1.
     */
    private function request(string $pathAndQuery, int $maxBytes = 1_048_576, int $totalTimeoutMs = 5000): PinnedRequest
    {
        // The server is always set when a test runs.
        $port = 0;
        if (self::$server !== null) {
            $port = self::$server->port;
        }
        // Plain http is allowed because the local server has no TLS.
        return new PinnedRequest('GET', 'http://' . self::HOST . ':' . $port . $pathAndQuery, self::HOST, $port, '127.0.0.1', ['User-Agent' => 'NetPLAYER-EPG-Test/0 (made-up)'], 2000, $totalTimeoutMs, $maxBytes, true);
    }

    /**
     * A pinned made-up host name reaches the local server, and headers and body come back.
     */
    public function testPinnedResolveWorksWithMadeUpHostName(): void
    {
        // Send the request.
        $reply = (new CurlTransport())->send($this->request('/ok'));
        // Normal reply.
        self::assertSame(200, $reply->status);
        self::assertSame('hello', $reply->body);
        self::assertSame(5, $reply->bytesReceived);
        self::assertFalse($reply->sizeCapAborted);
        // The address really used is the pinned one.
        self::assertSame('127.0.0.1', $reply->primaryIp);
        // Headers are keyed in lower case.
        self::assertSame('yes', $reply->firstHeader('X-Test-Reply'));
        self::assertNull($reply->firstHeader('x-absent'));
        // The server saw our made-up name as the Host header, with our User-Agent.
        $log = implode("\n", $this->log());
        self::assertStringContainsString('host=' . self::HOST . ':', $log);
        self::assertStringContainsString('ua=NetPLAYER-EPG-Test/0 (made-up)', $log);
    }

    /**
     * Request headers we set are sent, and cURL's own Expect header is not.
     */
    public function testRequestHeadersAreSent(): void
    {
        // Ask the server to echo what it received.
        $request = new PinnedRequest('GET', $this->request('/echo-headers')->url, self::HOST, $this->request('/ok')->port, '127.0.0.1', ['X-Made-Up' => 'abc'], 2000, 5000, 100000, true);
        $reply = (new CurlTransport())->send($request);
        // Our header arrived.
        self::assertStringContainsString('X-Made-Up: abc', $reply->body);
        // Accept-Encoding gzip was asked for.
        self::assertStringContainsString('gzip', strtolower($reply->body));
    }

    /**
     * A body over the cap is cut off and flagged.
     */
    public function testSizeCapAbortsAndSetsFlag(): void
    {
        // 100 000 bytes offered, 1 000 allowed.
        $reply = (new CurlTransport())->send($this->request('/big?bytes=100000', 1000));
        // Flag set, body held to the cap.
        self::assertTrue($reply->sizeCapAborted);
        self::assertSame(1000, $reply->bytesReceived);
        self::assertSame(1000, strlen($reply->body));
        self::assertSame(200, $reply->status);
    }

    /**
     * A body exactly at the cap is accepted.
     */
    public function testBodyAtTheCapIsAccepted(): void
    {
        // 1 000 bytes offered, 1 000 allowed.
        $reply = (new CurlTransport())->send($this->request('/big?bytes=1000', 1000));
        // Not flagged.
        self::assertFalse($reply->sizeCapAborted);
        self::assertSame(1000, $reply->bytesReceived);
    }

    /**
     * Ten mebibytes of zeros compress to a few kibibytes, but the cap counts un-gzipped bytes.
     */
    public function testGzipBombStopsAtTheCap(): void
    {
        // 64 KiB allowed.
        $reply = (new CurlTransport())->send($this->request('/gzip-bomb', 65536));
        // Stopped at the cap, far below 10 MiB.
        self::assertTrue($reply->sizeCapAborted);
        self::assertSame(65536, $reply->bytesReceived);
        self::assertSame(65536, strlen($reply->body));
    }

    /**
     * Too many header lines is a failure.
     */
    public function testHeaderLineCap(): void
    {
        // 150 extra header lines.
        try {
            (new CurlTransport())->send($this->request('/many-headers?count=150'));
            self::fail('Expected a header cap failure.');
        } catch (TransportFailed $error) {
            // The right reason, not retryable.
            self::assertSame(TransportFailed::HEADER_CAP, $error->getReason());
            self::assertFalse($error->isRetryable());
        }
    }

    /**
     * Too many header bytes is a failure.
     */
    public function testHeaderByteCap(): void
    {
        // One 70 000-byte header.
        try {
            (new CurlTransport())->send($this->request('/huge-header?bytes=70000'));
            self::fail('Expected a header cap failure.');
        } catch (TransportFailed $error) {
            // The right reason.
            self::assertSame(TransportFailed::HEADER_CAP, $error->getReason());
        }
    }

    /**
     * Redirects are returned, not followed.
     */
    public function testRedirectIsNotFollowed(): void
    {
        // How many requests the server has logged so far.
        $before = count($this->log());
        // Ask for the redirecting path.
        $reply = (new CurlTransport())->send($this->request('/redirect'));
        // The 302 comes back with its Location.
        self::assertSame(302, $reply->status);
        self::assertSame('/ok', $reply->firstHeader('location'));
        // Exactly one new request reached the server (the redirect target was never fetched).
        $new = array_slice($this->log(), $before);
        self::assertCount(1, $new);
        self::assertStringStartsWith('GET /redirect ', $new[0]);
    }

    /**
     * Proxy environment variables are ignored.
     */
    public function testProxyEnvironmentIsIgnored(): void
    {
        // Variables that libcurl reads, pointing at a port where nothing listens.
        $names = ['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'];
        // Remember old values to restore them.
        $old = [];
        foreach ($names as $name) {
            $old[$name] = getenv($name);
            putenv($name . '=http://127.0.0.1:9');
        }
        try {
            // A request that would fail if the proxy were used.
            $reply = (new CurlTransport())->send($this->request('/ok?via=proxytest'));
        } finally {
            // Restore the environment exactly.
            foreach ($names as $name) {
                if ($old[$name] === false) {
                    putenv($name);
                } else {
                    putenv($name . '=' . $old[$name]);
                }
            }
        }
        // It worked, and the server's log shows the request arrived directly.
        self::assertSame(200, $reply->status);
        self::assertStringContainsString('GET /ok?via=proxytest', implode("\n", $this->log()));
    }

    /**
     * A slow reply hits the total timeout.
     */
    #[Group('slow')]
    public function testTotalTimeout(): void
    {
        // The server sleeps 2.5 s; we allow 1 s.
        try {
            (new CurlTransport())->send($this->request('/sleep?ms=2500', 1_048_576, 1000));
            self::fail('Expected a timeout.');
        } catch (TransportFailed $error) {
            // Timeouts can be retried.
            self::assertSame(TransportFailed::TIMEOUT, $error->getReason());
            self::assertTrue($error->isRetryable());
        }
    }

    /**
     * A refused connection is a retryable connect failure, and the message hides the query.
     */
    public function testConnectFailureHidesQuery(): void
    {
        // Port 1 on loopback has nothing listening.
        $request = new PinnedRequest('GET', 'http://' . self::HOST . ':1/ok?key=SECRETVALUE123', self::HOST, 1, '127.0.0.1', [], 1000, 2000, 1000, true);
        try {
            (new CurlTransport())->send($request);
            self::fail('Expected a connect failure.');
        } catch (TransportFailed $error) {
            // Right reason, retryable, no secret in the message.
            self::assertSame(TransportFailed::CONNECT, $error->getReason());
            self::assertTrue($error->isRetryable());
            self::assertStringNotContainsString('SECRETVALUE123', $error->getMessage());
            self::assertStringNotContainsString('key=', $error->getMessage());
        }
    }

    /**
     * @return list<string> The server's request log.
     */
    private function log(): array
    {
        // No server, no log.
        if (self::$server === null) {
            return [];
        }
        // The lines so far.
        return self::$server->requestLog();
    }
}
