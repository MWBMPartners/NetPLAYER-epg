<?php
/**
 * The ways a fetch can end (collector design section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Outcome names. The worker maps each to a job result (design section 2).
 */
enum OutcomeKind: string
{
    /** A 200 reply: the body is in the outcome (and may be unchanged from the last one). */
    case Ok = 'ok';

    /** Nothing changed: reuse the last snapshot. */
    case NotModified = 'not_modified';

    /** A 404 for a day that has not happened yet: normal, try again at the next refresh. */
    case NotPublished = 'not_published';

    /** A 429 or 503: wait as the outcome says. */
    case Throttled = 'throttled';

    /** A timeout, connection fault, other 5xx or odd reply: retry with back-off. */
    case Transient = 'transient';

    /** A 401, 403 or challenge page: the provider has been switched off. */
    case Blocked = 'blocked';

    /** A 451: the provider has been switched off and held. */
    case Legal = 'legal';

    /** Refused for good (our safety rules, robots.txt, a permanent 4xx). */
    case Refused = 'refused';

    /** Not sent now; try again at the time in the outcome. Not a failure. */
    case Deferred = 'deferred';
}
