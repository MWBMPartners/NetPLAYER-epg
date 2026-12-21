<?php
/**
 * Example collector settings. Copy to config/collector.php (which git ignores) and edit.
 * Every value below is a FAKE placeholder: the collector REFUSES to start with them (example.* hosts
 * are rejected on purpose), so you must put in the real contact page and role mailbox (D-019).
 * Never put passwords or keys here (docs/SECRETS.md).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

return [
    // A web page where a provider can read who we are and how to reach us. https only.
    'contact_url' => 'https://example.org/epg-bot',
    // A role mailbox that a person reads every working day. Never a personal address.
    'contact_mailbox' => 'epg-bot@example.org',
];
