<?php
/**
 * Marks a value as binary data so a driver binds it as a blob.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database;

/**
 * Wrapper for raw bytes (for example a logo image).
 */
final readonly class Blob
{
    /**
     * @param string $bytes The raw binary content.
     */
    public function __construct(public string $bytes) // keep the bytes unchanged
    {
    }
}
