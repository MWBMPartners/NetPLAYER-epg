<?php
/**
 * A transport that answers from a script and never touches the network.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector\Support;

use NetPlayerEpg\Collector\HttpTransport;
use NetPlayerEpg\Collector\PinnedRequest;
use NetPlayerEpg\Collector\TransportReply;

/**
 * Test transport. Replies are queued per URL; every request is recorded.
 */
final class FakeTransport implements HttpTransport
{
    /**
     * @var array<string,list<FakeReply>> Queued replies by exact URL.
     */
    private array $script = [];

    /**
     * @var list<PinnedRequest> Every request received, in order.
     */
    public array $requests = [];

    /**
     * @var \Closure|null Called with the request after each reply is chosen, so a test can change the world "during" a request.
     */
    public ?\Closure $onSend = null;

    /**
     * @param FakeMilliClock $clock Clock advanced by each reply's pretend duration.
     */
    public function __construct(private readonly FakeMilliClock $clock) // clock to advance
    {
    }

    /**
     * Queues replies for a URL; they are used one per request, in order.
     *
     * @param string $url The exact URL.
     * @param FakeReply ...$replies One or more replies.
     */
    public function script(string $url, FakeReply ...$replies): void
    {
        // Append to anything already queued for this URL.
        foreach ($replies as $reply) {
            $this->script[$url][] = $reply;
        }
    }

    /**
     * @param PinnedRequest $request The request.
     * @return TransportReply The next scripted reply.
     * @throws UnscriptedRequestException When nothing is queued for the URL.
     */
    public function send(PinnedRequest $request): TransportReply
    {
        // Record first, so a failing request is still visible to the test.
        $this->requests[] = $request;
        // Nothing queued: this URL should never have been asked for.
        if (!isset($this->script[$request->url]) || $this->script[$request->url] === []) {
            throw new UnscriptedRequestException('No reply scripted for a requested URL.');
        }
        // Take the oldest reply.
        $reply = array_shift($this->script[$request->url]);
        // The pretend transfer takes time.
        $this->clock->advanceMs($reply->durationMs);
        // A scripted failure is thrown.
        if ($reply->failure !== null) {
            throw $reply->failure;
        }
        // A test may change something (a switch, say) while this request is "in flight".
        if ($this->onSend !== null) {
            ($this->onSend)($request);
        }
        // Otherwise answer.
        return $reply->toReply();
    }
}
