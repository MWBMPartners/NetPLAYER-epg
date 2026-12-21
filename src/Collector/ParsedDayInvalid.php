<?php
/**
 * A parsed day that failed a check (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use RuntimeException;

/**
 * The reply is garbled: the caller retries later and counts a breaker failure. Messages name the rule and the
 * position of the airing, never the reply's text.
 */
final class ParsedDayInvalid extends RuntimeException
{
}
