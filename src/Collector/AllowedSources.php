<?php
/**
 * Works out which providers the worker may claim jobs for right now (collector design section 2, "Claim").
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Database\DatabaseGateway;

/**
 * A provider is allowed when it is in the catalog (signed off in the register), both off switches are clear, the
 * admin pause has passed, the circuit breaker is not holding it, and the wait after a 429 or 503 is over.
 * Jobs of any other provider simply stay queued (the "paused" state of FETCH-ETIQUETTE section 7): no schema change,
 * and never counted as a failure. PoliteFetcher checks the same things again before every request.
 */
final class AllowedSources
{
    /**
     * @param DatabaseGateway $gateway  The database (the admin pause time).
     * @param ProviderCatalog $catalog  Usable providers.
     * @param ProviderSwitch  $switch   The admin switch, the file switch and the legal hold.
     * @param CircuitBreaker  $breaker  The circuit breaker.
     * @param SourceThrottle  $throttle The wait after a 429 or 503.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway, // database
        private readonly ProviderCatalog $catalog, // usable providers
        private readonly ProviderSwitch $switch, // off switches
        private readonly CircuitBreaker $breaker, // breaker
        private readonly SourceThrottle $throttle // 429 wait
    ) {
    }

    /**
     * @param int $now Current time, Unix seconds.
     * @return list<int> The `sources.id` of every provider that may be claimed for now.
     */
    public function ids(int $now): array
    {
        // The admin pause times, one query for all providers. Docs: https://www.php.net/manual/en/language.types.array.php
        $paused = [];
        $rows = $this->gateway->fetchAll('SELECT `id`, `paused_until` FROM `sources` WHERE `paused_until` IS NOT NULL');
        foreach ($rows as $row) {
            $paused[(int) $row['id']] = (int) $row['paused_until'];
        }
        $allowed = [];
        foreach ($this->catalog->all() as $ref) {
            if ($this->reason($ref, $paused, $now) === null) {
                $allowed[] = $ref->sourceId;
            }
        }
        return $allowed;
    }

    /**
     * @param ProviderRef $ref The provider.
     * @param int         $now Current time, Unix seconds.
     * @return string|null A short reason it may not be claimed now, or null when it may.
     */
    public function blockReasonFor(ProviderRef $ref, int $now): ?string
    {
        $paused = [];
        $row = $this->gateway->fetchOne('SELECT `paused_until` FROM `sources` WHERE `id` = ?', [$ref->sourceId]);
        if ($row !== null && $row['paused_until'] !== null) {
            $paused[$ref->sourceId] = (int) $row['paused_until'];
        }
        return $this->reason($ref, $paused, $now);
    }

    /**
     * @param ProviderRef        $ref    The provider.
     * @param array<int, int>    $paused Admin pause end times by source id.
     * @param int                $now    Current time, Unix seconds.
     * @return string|null The reason, or null when allowed.
     */
    private function reason(ProviderRef $ref, array $paused, int $now): ?string
    {
        $blocked = $this->switch->blockReason($ref->code);
        if ($blocked !== null) {
            return $blocked;
        }
        if (array_key_exists($ref->sourceId, $paused) && $paused[$ref->sourceId] > $now) {
            return 'paused';
        }
        if (!$this->breaker->peek($ref->sourceId, $now)->allowed) {
            return 'breaker_open';
        }
        $waitUntil = $this->throttle->retryAfterUntil($ref->sourceId);
        if ($waitUntil !== null && $waitUntil > $now) {
            return 'throttled';
        }
        return null;
    }
}
