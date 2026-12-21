<?php
/**
 * Switches a provider off and writes the audit row when it blocks us or sends a legal notice (collector design section 1).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;

/**
 * The three incidents that need a person: a block, a legal notice and a very long wait. Each one writes an
 * `audit_log` row (actor `system`), and a block or legal notice also turns the provider off. Switching back on needs
 * an admin and a reason (M8), and after a block or legal notice the owner's sign-off.
 */
final class ProviderIncidents
{
    /**
     * @param DatabaseGateway $gateway The database.
     * @param Clock $clock Source of times.
     * @param AlertSink $alerts Where alerts go.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway, // database
        private readonly Clock $clock, // time
        private readonly AlertSink $alerts // alerts
    ) {
    }

    /**
     * 401, 403 or a challenge page: stop the provider at once.
     *
     * @param ProviderRef $provider The provider.
     * @param string $why Short plain-English reason (no URL, no secret).
     */
    public function blocked(ProviderRef $provider, string $why): void
    {
        // Switch off and record, together.
        $this->gateway->transaction(function () use ($provider, $why): void {
            $this->switchOff($provider);
            $this->audit('collector.provider_blocked', $provider, $why);
        });
        // Then tell a person.
        $this->alerts->raise('provider_blocked', $provider->code, 'The provider appears to have blocked us: ' . $why);
    }

    /**
     * 451: a legal notice. Switch off, set the legal hold (snapshots are kept, serving stops) and tell the owner.
     *
     * @param ProviderRef $provider The provider.
     */
    public function legal(ProviderRef $provider): void
    {
        // Switch off, hold and record, together.
        $this->gateway->transaction(function () use ($provider): void {
            $this->switchOff($provider);
            // The state row may not exist yet; update() creates it with safe defaults when needed.
            $state = new SourceStateStore($this->gateway, $this->clock);
            $state->update($provider->sourceId, ['legal_hold' => true]);
            $this->audit('collector.provider_legal', $provider, 'The provider answered 451 (unavailable for legal reasons).');
        });
        // Then tell a person.
        $this->alerts->raise('provider_legal', $provider->code, 'The provider answered 451. It is switched off until the owner decides.');
    }

    /**
     * A Retry-After of more than 24 hours: the provider is paused (by the caller) and a person is told.
     *
     * @param ProviderRef $provider The provider.
     * @param int $waitSeconds The wait the provider asked for.
     */
    public function longWait(ProviderRef $provider, int $waitSeconds): void
    {
        // Record it.
        $this->audit('collector.provider_paused', $provider, 'The provider asked us to wait ' . $waitSeconds . ' seconds, more than 24 hours.');
        // Tell a person.
        $this->alerts->raise('provider_paused', $provider->code, 'The provider asked us to wait more than 24 hours. It is paused.');
    }

    /**
     * A tier 1 official API whose robots.txt disallows the address: reported to the owner (FETCH-ETIQUETTE section 4).
     *
     * @param ProviderRef $provider The provider.
     */
    public function robotsDisallowed(ProviderRef $provider): void
    {
        // Record it.
        $this->audit('collector.robots_disallowed', $provider, 'robots.txt disallows an address of an official API.');
        // Tell a person.
        $this->alerts->raise('robots_disallowed', $provider->code, 'robots.txt disallows an address of an official API.');
    }

    /**
     * @param ProviderRef $provider The provider to turn off.
     */
    private function switchOff(ProviderRef $provider): void
    {
        // The admin switch.
        $this->gateway->update('sources', ['is_enabled' => false, 'updated_at' => $this->clock->now()], ['id' => $provider->sourceId]);
    }

    /**
     * @param string $action The audit action name.
     * @param ProviderRef $provider The provider.
     * @param string $why Plain-English reason.
     */
    private function audit(string $action, ProviderRef $provider, string $why): void
    {
        // One row, actor "system". The details hold the reason only: never a URL or a secret.
        $this->gateway->insert('audit_log', [
            'occurred_at' => $this->clock->now(),
            'actor_type' => 'system',
            'actor_id' => null,
            'actor_label' => 'collector',
            'action' => $action,
            'target_type' => 'source',
            'target_id' => $provider->code,
            'details_json' => json_encode(['reason' => $why], JSON_THROW_ON_ERROR),
        ]);
    }
}
