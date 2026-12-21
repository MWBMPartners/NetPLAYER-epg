<?php
/**
 * Thrown when a dead letter cannot be resolved because it is missing or already resolved.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use RuntimeException;

/**
 * The dead letter does not exist, or a person has already requeued or discarded it.
 */
final class DeadLetterNotOpen extends RuntimeException
{
}
