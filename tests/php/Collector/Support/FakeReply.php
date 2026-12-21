<?php
/**
 * A scripted reply for FakeTransport.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector\Support;

use NetPlayerEpg\Collector\TransportFailed;
use NetPlayerEpg\Collector\TransportReply;

/**
 * Describes what FakeTransport should answer, including how long the pretend transfer took.
 */
final readonly class FakeReply
{
    /**
     * @param int $status HTTP status.
     * @param array<string,list<string>> $headers Lower-case header map.
     * @param string $body Body text.
     * @param string $primaryIp Address the pretend transfer used.
     * @param int $durationMs Pretend transfer time; advances the fake clock.
     * @param bool $sizeCapAborted Whether the pretend transfer hit the size cap.
     * @param TransportFailed|null $failure When set, the transport throws this instead of replying.
     */
    public function __construct(
        public int $status = 200, // HTTP status
        public array $headers = [], // header map
        public string $body = '', // body
        public string $primaryIp = '203.0.113.10', // made-up documentation address
        public int $durationMs = 0, // pretend duration
        public bool $sizeCapAborted = false, // size cap flag
        public ?TransportFailed $failure = null // failure to throw
    ) {
    }

    /**
     * @return TransportReply The scripted reply as a real TransportReply.
     */
    public function toReply(): TransportReply
    {
        // Copy the fields across, counting the body bytes.
        return new TransportReply($this->status, $this->headers, $this->body, $this->primaryIp, $this->durationMs, strlen($this->body), $this->sizeCapAborted);
    }
}
