<?php
/**
 * Sends one pinned request (collector design section 0).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * The only part that really touches the network. Policy (which hosts, which addresses, redirects) lives in
 * SafeHttpClient; implementations here must not follow redirects.
 */
interface HttpTransport
{
    /**
     * @param PinnedRequest $request The checked request.
     * @return TransportReply The reply, redirects not followed.
     * @throws TransportFailed When the transfer could not be completed.
     */
    public function send(PinnedRequest $request): TransportReply;
}
