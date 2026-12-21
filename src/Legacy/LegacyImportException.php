<?php
/**
 * A problem that stops a legacy import (docs/DATABASE-DESIGN.md section 4, step 11).
 *
 * Messages never contain row data (B5): the old exports may hold personal data.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Legacy;

use RuntimeException;

/**
 * The import cannot go on (a missing source, a refused file, a damaged dump).
 */
class LegacyImportException extends RuntimeException
{
}
