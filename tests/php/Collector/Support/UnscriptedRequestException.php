<?php
/**
 * Thrown by FakeTransport when a URL was requested that no test scripted.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector\Support;

use LogicException;

/**
 * Proves that nothing else was requested than the test expected.
 */
final class UnscriptedRequestException extends LogicException
{
}
