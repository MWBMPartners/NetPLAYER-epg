<?php
/**
 * What SafeHttpClient hands back for ONE hop of a request (collector design section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Immutable result of a single hop. When the reply was a redirect, `$next` holds the already-validated next request
 * (absolute https or same-origin path, conditional headers dropped, credentials re-decided at the next hop) and the
 * caller decides whether to send it. Nothing here holds a secret: addresses are redacted.
 */
final readonly class HopResult
{
    /**
     * @param HttpReply $reply This hop's reply (its `redirects` is 0 and its final URL is this hop's own, redacted).
     * @param OutboundRequest|null $next The request for the next hop when this reply was a redirect, otherwise null.
     * @param string|null $permanentTo Where a 301 or 308 sent us (secrets hidden), or null.
     */
    public function __construct(
        public HttpReply $reply, // this hop's reply
        public ?OutboundRequest $next, // next hop, if redirected
        public ?string $permanentTo // redacted permanent target
    ) {
    }
}
