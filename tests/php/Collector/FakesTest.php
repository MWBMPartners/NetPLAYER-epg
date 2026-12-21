<?php
/**
 * Tests the fakes the later collector steps rely on.
 *
 * Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Collector\PinnedRequest;
use NetPlayerEpg\Collector\TransportFailed;
use NetPlayerEpg\Tests\Collector\Support\FakeDnsLookup;
use NetPlayerEpg\Tests\Collector\Support\FakeMilliClock;
use NetPlayerEpg\Tests\Collector\Support\FakeReply;
use NetPlayerEpg\Tests\Collector\Support\FakeResolver;
use NetPlayerEpg\Tests\Collector\Support\FakeTransport;
use NetPlayerEpg\Tests\Collector\Support\UnscriptedRequestException;
use PHPUnit\Framework\TestCase;

/**
 * Checks FakeTransport, FakeResolver and FakeDnsLookup.
 */
final class FakesTest extends TestCase
{
    /**
     * @param string $url The URL.
     * @return PinnedRequest A request with made-up values.
     */
    private function request(string $url): PinnedRequest
    {
        // Pinned to a documentation address.
        return new PinnedRequest('GET', $url, 'feed.test.invalid', 443, '203.0.113.5', [], 1000, 2000, 1000, false);
    }

    /**
     * Scripted replies come back in order, are recorded, and move the fake clock.
     */
    public function testScriptedRepliesRecordAndAdvanceClock(): void
    {
        // A transport on a fake clock.
        $clock = new FakeMilliClock(1000);
        $transport = new FakeTransport($clock);
        // Two replies for one URL.
        $transport->script('https://feed.test.invalid/a', new FakeReply(200, [], 'one', '203.0.113.5', 300), new FakeReply(404, [], 'two', '203.0.113.5', 50));
        // First request.
        $first = $transport->send($this->request('https://feed.test.invalid/a'));
        self::assertSame(200, $first->status);
        self::assertSame('one', $first->body);
        self::assertSame(3, $first->bytesReceived);
        self::assertSame(1300, $clock->nowMs());
        // Second request gets the second reply.
        $second = $transport->send($this->request('https://feed.test.invalid/a'));
        self::assertSame(404, $second->status);
        self::assertSame(1350, $clock->nowMs());
        // Both requests were recorded.
        self::assertCount(2, $transport->requests);
        self::assertSame('203.0.113.5', $transport->requests[0]->pinnedIp);
    }

    /**
     * A scripted failure is thrown.
     */
    public function testScriptedFailureIsThrown(): void
    {
        // Script a timeout.
        $transport = new FakeTransport(new FakeMilliClock(0));
        $transport->script('https://feed.test.invalid/a', new FakeReply(failure: new TransportFailed(TransportFailed::TIMEOUT, true, 'Timed out.')));
        // It throws.
        $this->expectException(TransportFailed::class);
        $transport->send($this->request('https://feed.test.invalid/a'));
    }

    /**
     * An unscripted URL throws, and the attempt is still recorded.
     */
    public function testUnscriptedUrlThrows(): void
    {
        // Nothing scripted.
        $transport = new FakeTransport(new FakeMilliClock(0));
        try {
            $transport->send($this->request('https://feed.test.invalid/other'));
            self::fail('Expected UnscriptedRequestException.');
        } catch (UnscriptedRequestException) {
            // The attempt was recorded.
            self::assertCount(1, $transport->requests);
        }
        // A URL whose queue is used up also throws.
        $transport->script('https://feed.test.invalid/a', new FakeReply());
        $transport->send($this->request('https://feed.test.invalid/a'));
        $this->expectException(UnscriptedRequestException::class);
        $transport->send($this->request('https://feed.test.invalid/a'));
    }

    /**
     * The resolver and DNS fakes return their maps.
     */
    public function testResolverAndDnsLookupFakes(): void
    {
        // Resolver map.
        $resolver = new FakeResolver(['feed.test.invalid' => ['203.0.113.5', '2001:db8::5']]);
        self::assertSame(['203.0.113.5', '2001:db8::5'], $resolver->addresses('feed.test.invalid'));
        self::assertSame([], $resolver->addresses('unknown.test.invalid'));
        // DNS lookup maps.
        $dns = new FakeDnsLookup(['radio.test.invalid' => 'cdn.test.invalid'], ['_radioepg._tcp.test.invalid' => [['host' => 'epg.test.invalid', 'port' => 443]]]);
        self::assertSame('cdn.test.invalid', $dns->cname('radio.test.invalid'));
        self::assertNull($dns->cname('none.test.invalid'));
        self::assertSame([['host' => 'epg.test.invalid', 'port' => 443]], $dns->srv('_radioepg._tcp.test.invalid'));
        self::assertSame([], $dns->srv('none.test.invalid'));
    }
}
