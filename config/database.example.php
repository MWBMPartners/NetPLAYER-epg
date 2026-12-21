<?php
/**
 * Example database settings. Copy to config/database.php (which git ignores) and edit.
 * Every value below is FAKE. Never commit real passwords (docs/SECRETS.md).
 *
 * Shape: see the header of bin/migrate.php.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

return [
    // 'sqlite' keeps everything in one file (storage/database/ is never inside public_html/).
    'engine' => 'sqlite',
    'path' => dirname(__DIR__) . '/storage/database/netplayer.sqlite',

    // For MySQL or MariaDB use these instead (fake values):
    // 'engine' => 'mysql',
    // 'host' => 'db.example.invalid',
    // 'port' => 3306,
    // 'user' => 'netplayer_app',
    // 'password' => 'not-a-real-password',
    // 'database' => 'netplayer_epg',
    // 'tls' => true,

    // Optional: a separate account with ALTER/DROP rights, used only by bin/migrate.php.
    // 'migrate' => ['user' => 'netplayer_migrate', 'password' => 'not-a-real-password'],
];
