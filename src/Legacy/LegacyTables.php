<?php
/**
 * The fixed list of old-database tables the importer may read (D-009, D-021, B5 minimum data).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Legacy;

/**
 * Every other table in the old export (users, licences, orders, logs and so on) is never read.
 */
final class LegacyTables
{
    /** Stations (become channels). */
    public const STATIONS = 'tblStations';

    /** Broadcasters (become organisations). */
    public const BROADCASTERS = 'tblBroadcasters';

    /** Networks (become organisations). */
    public const NETWORKS = 'tblNetworks';

    /** Logical channel numbers. */
    public const LCNS = 'tblLCNs';

    /** Number ranges that name a category. */
    public const LCN_CATEGORIES = 'tblLCNCategories';

    /** Channel logos and other graphics. */
    public const GRAPHICS = 'tblChannelGraphics';

    /** Old guide rows. */
    public const GUIDE = 'tblGuide';

    /** Every table the importer may read. */
    public const ALLOWED = [
        self::STATIONS,
        self::BROADCASTERS,
        self::NETWORKS,
        self::LCNS,
        self::LCN_CATEGORIES,
        self::GRAPHICS,
        self::GUIDE,
    ];

    /**
     * @param string $table A table name from the old database.
     * @return bool True when the importer may read it.
     */
    public static function isAllowed(string $table): bool
    {
        return in_array($table, self::ALLOWED, true);
    }
}
