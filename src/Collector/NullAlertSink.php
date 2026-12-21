<?php
/**
 * An alert sink that does nothing: the audit-log row is the record until the email sender exists (D-027).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Default sink for now. Used until the alert email sender is built.
 */
final class NullAlertSink implements AlertSink
{
    /**
     * @param string $kind Short code.
     * @param string $sourceCode The provider's code.
     * @param string $message Plain-English text.
     */
    public function raise(string $kind, string $sourceCode, string $message): void
    {
        // Nothing to send yet; the audit_log row already holds the record.
    }
}
