<?php
/**
 * The dump text is not in a shape the reader understands (docs/DATABASE-DESIGN.md section 4, step 11).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Legacy;

/**
 * A damaged or unsupported dump. The message names the kind of problem only, never any text from the file.
 */
class LegacyParseException extends LegacyImportException
{
}
