<?php
/**
 * Raised when an SPI host is missing or not in the source register (docs/COLLECTOR-DESIGN.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Providers\RadioDns;

use RuntimeException;

/**
 * The shared handler buries the job with "host not in register" when it sees this. The message names the host
 * only after it has been checked to be a plain host name, and never holds a credential.
 */
final class SpiHostNotRegistered extends RuntimeException
{
}
