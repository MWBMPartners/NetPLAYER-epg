<?php
/**
 * Thrown when a request could not be completed (collector design section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use RuntimeException;

/**
 * A failure of the connection itself. The message never holds the URL or its query, because a URL may carry a key
 * (threat model T5).
 */
final class TransportFailed extends RuntimeException
{
    /**
     * The transfer took too long.
     */
    public const TIMEOUT = 'timeout';

    /**
     * The connection could not be made or broke.
     */
    public const CONNECT = 'connect';

    /**
     * The secure (TLS) handshake or certificate check failed.
     */
    public const TLS = 'tls';

    /**
     * The body was too big.
     */
    public const SIZE_CAP = 'size_cap';

    /**
     * The reply headers were too big or too many.
     */
    public const HEADER_CAP = 'header_cap';

    /**
     * The transfer was stopped for another reason.
     */
    public const ABORTED = 'aborted';

    /**
     * @param string $reason One of the class constants.
     * @param bool $retryable True when trying again later could work.
     * @param string $detail Plain-English explanation without any URL in it.
     */
    public function __construct(
        private readonly string $reason, // short code
        private readonly bool $retryable, // may retry
        string $detail
    ) {
        // The message is the detail only.
        parent::__construct($detail);
    }

    /**
     * @return string The short reason code.
     */
    public function getReason(): string
    {
        // Stored code.
        return $this->reason;
    }

    /**
     * @return bool True when a retry could succeed.
     */
    public function isRetryable(): bool
    {
        // Stored flag.
        return $this->retryable;
    }
}
