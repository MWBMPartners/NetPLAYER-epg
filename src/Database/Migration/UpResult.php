<?php
/**
 * What `MigrationRunner::up()` did.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database\Migration;

/**
 * Value object: the migrations applied and the result of the structure check that follows.
 */
final readonly class UpResult
{
    /**
     * @param list<int>    $applied  Version numbers applied by this run, in order.
     * @param list<string> $problems What `verify` found; empty when the structure matches schema.json.
     */
    public function __construct(
        public array $applied,
        public array $problems,
    ) {
    }
}
