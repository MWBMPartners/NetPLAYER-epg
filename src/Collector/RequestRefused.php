<?php
/**
 * Thrown when a request is refused for good by our own safety rules (threat model T3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use RuntimeException;

/**
 * A permanent refusal: retrying the same request can never work. The message never holds the URL,
 * because a URL may carry a key (threat model T5).
 */
final class RequestRefused extends RuntimeException
{
    /**
     * @param string $reason Short machine-readable code, for example "scheme" or "user_info".
     * @param string $detail Plain-English explanation without any secret in it.
     */
    public function __construct(private readonly string $reason, string $detail)
    {
        // The exception message is the plain-English detail.
        parent::__construct($detail);
    }

    /**
     * @return string The short reason code.
     */
    public function getReason(): string
    {
        // Hand back the stored code.
        return $this->reason;
    }
}
