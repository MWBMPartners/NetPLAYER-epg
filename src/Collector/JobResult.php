<?php
/**
 * The answer a job handler gives the worker (collector design section 2).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Immutable. Build one with `done()`, `retryLater()`, `defer()` or `bury()`. Messages are short codes or plain
 * sentences and must never hold a secret, a body or a full address (the queue stores them in `jobs.last_error`).
 */
final readonly class JobResult
{
    /**
     * @param JobResultKind $kind       How the job ended.
     * @param int|null      $nextTryAt  Unix seconds of the next attempt, or null to let the worker choose a back-off.
     * @param string        $message    A short note (the error text for retry and bury; a summary for done).
     */
    private function __construct(
        public JobResultKind $kind, // how it ended
        public ?int $nextTryAt, // next attempt time or null
        public string $message // short note
    ) {
    }

    /**
     * @param string $note A short summary of what was done.
     * @return self A finished job.
     */
    public static function done(string $note = ''): self
    {
        return new self(JobResultKind::Done, null, $note);
    }

    /**
     * @param string   $message   Why it failed.
     * @param int|null $nextTryAt When to try again (Unix seconds), or null for the worker's jittered back-off.
     * @return self A failed attempt.
     */
    public static function retryLater(string $message, ?int $nextTryAt = null): self
    {
        return new self(JobResultKind::RetryLater, $nextTryAt, $message);
    }

    /**
     * @param string $reason    Why it must wait (not a failure).
     * @param int    $nextTryAt When it may run again (Unix seconds).
     * @return self A deferred job.
     */
    public static function defer(string $reason, int $nextTryAt): self
    {
        return new self(JobResultKind::Defer, $nextTryAt, $reason);
    }

    /**
     * @param string $message Why it can never work as it is.
     * @return self A job for the dead-letter list.
     */
    public static function bury(string $message): self
    {
        return new self(JobResultKind::Bury, null, $message);
    }
}
