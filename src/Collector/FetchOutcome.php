<?php
/**
 * What PoliteFetcher hands back (collector design section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Immutable result of one fetch. Built only through the named constructors below. Nothing here holds a secret:
 * addresses are the redacted ones.
 */
final readonly class FetchOutcome
{
    /**
     * @param OutcomeKind $kind How it ended.
     * @param string|null $reason Short code (for example robots, budget, http_500) for logs and the dead-letter list.
     * @param string|null $body The reply body (Ok only).
     * @param bool $unchanged True when the body is the same as the last stored one (Ok only): parsing can be skipped.
     * @param int|null $snapshotId The stored snapshot to reuse (NotModified, or Ok when unchanged).
     * @param int|null $retryAtMs Unix milliseconds before which a retry is pointless (Throttled, Deferred), or null.
     * @param int|null $status The HTTP status, when there was a reply.
     * @param string|null $finalUrl The final address (secrets hidden), when there was a reply.
     * @param string|null $contentType The reply's Content-Type, when there was a reply.
     * @param string|null $permanentRedirectTo Where a 301 or 308 sent us (secrets hidden), so the source file can be updated.
     */
    private function __construct(
        public OutcomeKind $kind, // how it ended
        public ?string $reason, // short code
        public ?string $body, // body
        public bool $unchanged, // same as before
        public ?int $snapshotId, // snapshot to reuse
        public ?int $retryAtMs, // earliest retry
        public ?int $status, // HTTP status
        public ?string $finalUrl, // redacted address
        public ?string $contentType, // media type
        public ?string $permanentRedirectTo // moved address
    ) {
    }

    /**
     * @param HttpReply $reply The 200 reply.
     * @param bool $unchanged Whether the body equals the last stored one.
     * @param int|null $snapshotId The existing snapshot when unchanged.
     * @return self An Ok outcome.
     */
    public static function ok(HttpReply $reply, bool $unchanged, ?int $snapshotId): self
    {
        // Carry the reply's facts.
        return new self(OutcomeKind::Ok, null, $reply->body, $unchanged, $snapshotId, null, $reply->status, $reply->finalUrl, $reply->firstHeader('content-type'), $reply->permanentRedirectTo);
    }

    /**
     * @param int $snapshotId The snapshot to reuse.
     * @param string $reason Why (not_modified, fresh).
     * @param HttpReply|null $reply The 304 reply, or null when no request was made.
     * @return self A NotModified outcome.
     */
    public static function notModified(int $snapshotId, string $reason, ?HttpReply $reply): self
    {
        // A reply is only there after a real request.
        $status = null;
        $final = null;
        $moved = null;
        if ($reply !== null) {
            $status = $reply->status;
            $final = $reply->finalUrl;
            $moved = $reply->permanentRedirectTo;
        }
        return new self(OutcomeKind::NotModified, $reason, null, false, $snapshotId, null, $status, $final, null, $moved);
    }

    /**
     * @param HttpReply $reply The 404 reply.
     * @return self A NotPublished outcome.
     */
    public static function notPublished(HttpReply $reply): self
    {
        // Not a failure.
        return new self(OutcomeKind::NotPublished, 'not_published', null, false, null, null, $reply->status, $reply->finalUrl, null, $reply->permanentRedirectTo);
    }

    /**
     * @param HttpReply $reply The 429 or 503 reply.
     * @param int $retryAtMs Unix milliseconds before which nothing may be sent.
     * @return self A Throttled outcome.
     */
    public static function throttled(HttpReply $reply, int $retryAtMs): self
    {
        // The wait is the retry time.
        return new self(OutcomeKind::Throttled, 'http_' . $reply->status, null, false, null, $retryAtMs, $reply->status, $reply->finalUrl, null, $reply->permanentRedirectTo);
    }

    /**
     * @param string $reason Short code.
     * @param HttpReply|null $reply The reply, when there was one.
     * @return self A Transient outcome.
     */
    public static function transient(string $reason, ?HttpReply $reply): self
    {
        // A reply is optional.
        $status = null;
        $final = null;
        if ($reply !== null) {
            $status = $reply->status;
            $final = $reply->finalUrl;
        }
        return new self(OutcomeKind::Transient, $reason, null, false, null, null, $status, $final, null, null);
    }

    /**
     * @param string $reason Short code.
     * @param HttpReply $reply The reply.
     * @return self A Blocked outcome.
     */
    public static function blocked(string $reason, HttpReply $reply): self
    {
        // Facts of the reply only.
        return new self(OutcomeKind::Blocked, $reason, null, false, null, null, $reply->status, $reply->finalUrl, null, null);
    }

    /**
     * @param HttpReply $reply The 451 reply.
     * @return self A Legal outcome.
     */
    public static function legal(HttpReply $reply): self
    {
        // Facts of the reply only.
        return new self(OutcomeKind::Legal, 'http_451', null, false, null, null, $reply->status, $reply->finalUrl, null, null);
    }

    /**
     * @param string $reason Short code (robots, a request-refusal code, http_404, ...).
     * @param HttpReply|null $reply The reply, when there was one.
     * @return self A Refused outcome.
     */
    public static function refused(string $reason, ?HttpReply $reply): self
    {
        // A reply is optional.
        $status = null;
        $final = null;
        if ($reply !== null) {
            $status = $reply->status;
            $final = $reply->finalUrl;
        }
        return new self(OutcomeKind::Refused, $reason, null, false, null, null, $status, $final, null, null);
    }

    /**
     * @param string $reason Short code (switched_off, paused, throttled, budget, pacing, robots_unavailable, deadline).
     * @param int|null $retryAtMs Unix milliseconds when trying again makes sense, or null when unknown.
     * @return self A Deferred outcome.
     */
    public static function deferred(string $reason, ?int $retryAtMs): self
    {
        // No request was made.
        return new self(OutcomeKind::Deferred, $reason, null, false, null, $retryAtMs, null, null, null, null);
    }
}
