<?php
/**
 * A provider code nobody registered.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use RuntimeException;

/**
 * Thrown when a job names a provider that the fixed list does not hold. The message never echoes the code.
 */
final class UnknownProvider extends RuntimeException
{
}
