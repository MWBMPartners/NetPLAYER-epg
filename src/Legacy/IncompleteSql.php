<?php
/**
 * Signals that a row's text ran out before the row ended (so the next line of the file must be added).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Legacy;

/**
 * Raised by SqlTupleParser when the text stops inside a row or a quoted string.
 */
final class IncompleteSql extends LegacyParseException
{
}
