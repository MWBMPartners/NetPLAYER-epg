<?php
/**
 * Somewhere to tell a person that something needs attention (D-026, D-027).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Raises an alert. The audit-log row is always written first and is the record; an alert is the extra nudge
 * (the dashboard now, an email later, once the email sender is built, D-027).
 */
interface AlertSink
{
    /**
     * @param string $kind Short code such as provider_blocked, provider_legal, provider_paused or robots_disallowed.
     * @param string $sourceCode The provider's code.
     * @param string $message Plain-English text with no URL and no secret in it.
     */
    public function raise(string $kind, string $sourceCode, string $message): void;
}
