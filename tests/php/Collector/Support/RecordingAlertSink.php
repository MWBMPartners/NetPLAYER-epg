<?php
/**
 * An alert sink that remembers every alert, for tests.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector\Support;

use NetPlayerEpg\Collector\AlertSink;

/**
 * Test double for AlertSink.
 */
final class RecordingAlertSink implements AlertSink
{
    /**
     * @var list<array{kind: string, source: string, message: string}> Every alert raised, in order.
     */
    public array $alerts = [];

    /**
     * @param string $kind Short code.
     * @param string $sourceCode The provider's code.
     * @param string $message Plain-English text.
     */
    public function raise(string $kind, string $sourceCode, string $message): void
    {
        // Remember it.
        $this->alerts[] = ['kind' => $kind, 'source' => $sourceCode, 'message' => $message];
    }
}
