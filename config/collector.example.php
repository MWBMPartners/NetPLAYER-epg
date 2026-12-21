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

    // Optional. Leave these out to use the defaults shown. Paths are absolute or start from the folder you run in.
    // The source register: which providers are signed off, their hosts, daily budget and limits.
    // 'register_path' => '/home/ACCOUNT/netplayer-epg/config/sources/register.json',
    // Where stored replies (snapshots) are kept. Must be OUTSIDE public_html (rule A20) and writable by the cron user.
    // 'snapshot_root' => '/home/ACCOUNT/netplayer-epg/storage/snapshots',
    // The file switch: one provider code per line, "*" for all, "#" starts a comment. Works even when the database is down.
    // 'disabled_providers_file' => '/home/ACCOUNT/netplayer-epg/config/disabled-providers.txt',
];
