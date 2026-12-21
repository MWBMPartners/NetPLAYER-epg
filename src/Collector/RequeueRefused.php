<?php
/**
 * Thrown when a dead letter cannot be requeued because the queue refused the new job.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use RuntimeException;

/**
 * The provider already has the most queued jobs allowed. The dead letter stays open and nothing was changed.
 */
final class RequeueRefused extends RuntimeException
{
    /**
     * @param string $reason One of the EnqueueResult::REASON_* constants.
     */
    public function __construct(private readonly string $reason)
    {
        parent::__construct('The job could not be queued again: ' . $reason . '.');
    }

    /**
     * @return string The refusal reason.
     */
    public function reason(): string
    {
        // Stored reason.
        return $this->reason;
    }
}
