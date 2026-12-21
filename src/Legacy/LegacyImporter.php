<?php
/**
 * Imports the old NetPLAYER stations, broadcasters, networks, channel numbers, logos and guide rows under the lowest
 * priority `legacy` source (docs/DATABASE-DESIGN.md section 4, step 11; issue #28; D-009, D-021, D-023; B5).
 *
 * Rules the code keeps:
 * - Only the tables on `LegacyTables::ALLOWED` are read, and only the columns this class names. Contact emails,
 *   ad-client ids, social links, geo points, stream and now-playing URLs are never read into the new database.
 * - Create-if-missing, never overwrite, never delete: a second run changes nothing. Guide rows already imported (same
 *   station, start and end) are left alone. The only way a row can leave the guide is the merge engine's soft
 *   "withdrawn" mark, and the importer groups rows so that cannot happen to rows of the same dump.
 * - A dry run does everything inside one transaction that is rolled back, and writes no files, so its figures are
 *   what a real run would do.
 * - The report holds counts and fixed reason codes only, never a value from a row.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Legacy;

use DateTimeZone;
use InvalidArgumentException;
use NetPlayerEpg\Collector\GuideWriter;
use NetPlayerEpg\Collector\NormalisedAiring;
use NetPlayerEpg\Collector\ParsedDay;
use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\SourceRepository;
use NetPlayerEpg\Epg\AiringRepository;
use NetPlayerEpg\Epg\ChannelRepository;
use NetPlayerEpg\Epg\ChannelSourceMapRepository;
use NetPlayerEpg\Epg\FieldCatalog;
use Throwable;

/**
 * The legacy importer.
 */
final class LegacyImporter
{
    /** Code of the source every legacy value is stored under. */
    private const SOURCE_CODE = 'legacy';

    /** The platform name given to imported channel numbers. */
    private const LCN_PLATFORM = 'netplayer';

    /** The region given to a channel number that has no country list. */
    private const LCN_REGION_ALL = 'all';

    /** The zone used when a station names none that PHP knows. */
    private const DEFAULT_ZONE = 'Europe/London';

    /** The longest a programme may last (the collector's own rule), in seconds. */
    private const MAX_AIRING_SECONDS = 86400;

    /** Station columns that hold logos, and the tag each gets. */
    private const STATION_LOGO_COLUMNS = [
        'stationLogoBase64' => 'logo',
        'stationSVGLogoBase64' => 'logo',
        'stationIconBase64' => 'icon',
        'stationSVGIconBase64' => 'icon',
        'stationThumbBase64' => 'thumb',
        'stationSVGThumbBase64' => 'thumb',
        'stationImageBackgroundBase64' => 'background',
        'stationImageBackgroundSVGBase64' => 'background',
    ];

    /** Graphics types of the old table and the tag each gets. */
    private const GRAPHICS_TAGS = [
        'Full Logo' => 'full-logo',
        'Logo' => 'logo',
        'Thumb' => 'thumb',
        'Background' => 'background',
        'Icon' => 'icon',
    ];

    /** @var int The `sources` row of `legacy`. */
    private int $legacyId = 0;

    /** @var LegacyReport The report being filled. */
    private LegacyReport $report;

    /** @var bool True during a dry run. */
    private bool $dryRun = false;

    /** @var array<string, array<string, int>> Organisation kind => lower-cased old id => `organisations` id. */
    private array $organisations = [];

    /** @var array<string, int> Old station number => `channels` id. */
    private array $channelByUid = [];

    /** @var array<string, int> Lower-cased station alias => `channels` id. */
    private array $channelByAlias = [];

    /** @var array<string, string> Lower-cased station alias => old station number (to spot clashes). */
    private array $uidByAlias = [];

    /** @var array<string, true> Time zone names PHP knows. */
    private array $zones = [];

    /**
     * @param DatabaseGateway           $gateway    The database.
     * @param Clock                     $clock      Source of the times the importer sets itself.
     * @param SourceRepository          $sources    Finds the `legacy` source.
     * @param ChannelRepository         $channels   Creates channels.
     * @param ChannelSourceMapRepository $channelMap Maps channels to the legacy source.
     * @param AiringRepository          $airings    Finds guide rows already imported.
     * @param GuideWriter               $guide      Writes guide rows (the merge engine).
     * @param FieldCatalog              $catalog    Checks field values.
     * @param LegacyLogoStore|null      $logos      Stores logos, or null to leave logos out.
     */
    public function __construct(
        private readonly DatabaseGateway $gateway,
        private readonly Clock $clock,
        private readonly SourceRepository $sources,
        private readonly ChannelRepository $channels,
        private readonly ChannelSourceMapRepository $channelMap,
        private readonly AiringRepository $airings,
        private readonly GuideWriter $guide,
        private readonly FieldCatalog $catalog,
        private readonly ?LegacyLogoStore $logos,
    ) {
        $this->report = new LegacyReport(false);
    }

    /**
     * Runs the import.
     *
     * @param LegacyReader $reader The old rows.
     * @param bool         $dryRun True to roll everything back at the end and write no files.
     * @return LegacyReport What was (or, for a dry run, would be) done.
     * @throws LegacyImportException When the legacy source is missing or the dump is damaged.
     */
    public function run(LegacyReader $reader, bool $dryRun): LegacyReport
    {
        $source = $this->sources->findByCode(self::SOURCE_CODE);
        if ($source === null || $source['kind'] !== 'legacy') {
            throw new LegacyImportException('The legacy source is missing. Run the migrations first.');
        }
        $this->legacyId = (int) $source['id'];
        $this->dryRun = $dryRun;
        $this->report = new LegacyReport($dryRun);
        $this->organisations = ['broadcaster' => [], 'network' => []];
        $this->channelByUid = [];
        $this->channelByAlias = [];
        $this->uidByAlias = [];
        $this->zones = array_fill_keys(DateTimeZone::listIdentifiers(), true);
        if ($dryRun) {
            $this->gateway->beginTransaction(); // everything below is undone at the end
        }
        try {
            $this->importOrganisations($reader);
            $this->importStations($reader);
            $this->importNumbers($reader);
            $this->importGraphics($reader);
            $this->importGuide($reader);
            $this->report->setSkippedTables($reader->skippedTables());
            if ($this->logos === null) {
                $this->report->note('Logos were not imported because no storage folder was given.');
            }
        } catch (Throwable $e) {
            if ($dryRun && $this->gateway->inTransaction()) {
                $this->gateway->rollBack();
            }
            throw $e;
        }
        if ($dryRun) {
            $this->gateway->rollBack();
        }
        return $this->report;
    }

    // ---- organisations ------------------------------------------------------------------------------------------

    /**
     * Broadcasters and networks become `organisations` (broadcasters first, then networks), then parents are linked.
     *
     * @param LegacyReader $reader The old rows.
     */
    private function importOrganisations(LegacyReader $reader): void
    {
        $definitions = [
            [LegacyTables::BROADCASTERS, 'broadcaster', 'broadcasterID', 'broadcasterName', 'broadcasterParentID', 'broadcasterWebsiteURL'],
            [LegacyTables::NETWORKS, 'network', 'networkID', 'networkName', 'networkParentID', 'networkWebsiteURL'],
        ];
        $parents = []; // list of [organisation id, kind, old parent id]
        foreach ($definitions as $definition) {
            [$table, $kind, $idColumn, $nameColumn, $parentColumn, $websiteColumn] = $definition;
            foreach ($reader->rows($table) as $row) {
                $this->report->add('organisations.read');
                try {
                    $key = $this->line($row, $idColumn);
                    $name = $this->line($row, $nameColumn);
                    if ($key === null || $name === null) {
                        throw new LegacyRowSkipped('no-id-or-name');
                    }
                    $organisationId = $this->resolveOrganisation(
                        $kind,
                        $key,
                        $this->fit($name, 200, 'organisations'),
                        $this->country($row, 'territoryID'),
                        $this->website($row, $websiteColumn),
                    );
                    $this->organisations[$kind][strtolower($key)] = $organisationId;
                    $parentKey = $this->line($row, $parentColumn);
                    if ($parentKey !== null) {
                        $parents[] = [$organisationId, $kind, strtolower($parentKey)];
                    }
                } catch (LegacyRowSkipped $e) {
                    $this->report->skip('organisations', $e->reason);
                } catch (InvalidArgumentException $e) {
                    $this->report->skip('organisations', 'invalid-value');
                }
            }
        }
        // Link parents only where none is set yet, so a person's later edit is never undone.
        foreach ($parents as $entry) {
            [$organisationId, $kind, $parentKey] = $entry;
            if (!array_key_exists($parentKey, $this->organisations[$kind]) || $this->organisations[$kind][$parentKey] === $organisationId) {
                continue;
            }
            $changed = $this->gateway->update(
                'organisations',
                ['parent_id' => $this->organisations[$kind][$parentKey], 'updated_at' => $this->clock->now()],
                ['id' => $organisationId, 'parent_id' => null],
            );
            if ($changed > 0) {
                $this->report->add('organisations.parent-linked');
            }
        }
    }

    /**
     * Finds the organisation this old row already made, or makes it.
     *
     * @param string      $kind    `broadcaster` or `network`.
     * @param string      $key     The old id.
     * @param string      $name    The name.
     * @param string|null $country Two-letter country, or null.
     * @param string|null $website Web address, or null.
     * @return int The `organisations` id.
     * @throws LegacyRowSkipped When no usable code can be made.
     */
    private function resolveOrganisation(string $kind, string $key, string $name, ?string $country, ?string $website): int
    {
        $slug = LegacyText::slug($key, 40); // leaves room for the suffixes below (codes are at most 64)
        if ($slug === '') {
            throw new LegacyRowSkipped('unusable-id');
        }
        $codes = [$slug, $slug . '-' . $kind, $slug . '-' . $kind . '-legacy']; // tried in this order
        foreach ($codes as $code) {
            $found = $this->gateway->fetchOne('SELECT `id`, `kind`, `origin_source_id` FROM `organisations` WHERE `code` = ?', [$code]);
            if ($found === null) {
                $now = $this->clock->now();
                $id = $this->gateway->insert('organisations', [
                    'code' => $code,
                    'name' => $name,
                    'kind' => $kind,
                    'parent_id' => null,
                    'country' => $country,
                    'website_url' => $website,
                    'origin_source_id' => $this->legacyId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->report->add('organisations.created');
                return $id;
            }
            // Reuse only a row this importer made for the same kind; anything else belongs to someone else.
            if ($found['kind'] === $kind && (int) $found['origin_source_id'] === $this->legacyId) {
                $this->report->add('organisations.existing');
                return (int) $found['id'];
            }
        }
        throw new LegacyRowSkipped('code-clash');
    }

    // ---- stations -----------------------------------------------------------------------------------------------

    /**
     * Stations become channels plus legacy mapping rows (ref = the old station number).
     *
     * @param LegacyReader $reader The old rows.
     */
    private function importStations(LegacyReader $reader): void
    {
        foreach ($reader->rows(LegacyTables::STATIONS) as $row) {
            $this->report->add('stations.read');
            try {
                $this->importStation($row);
            } catch (LegacyRowSkipped $e) {
                $this->report->skip('stations', $e->reason);
            } catch (InvalidArgumentException $e) {
                $this->report->skip('stations', 'invalid-value');
            }
        }
    }

    /**
     * @param array<string, string|null> $row One station row.
     * @throws LegacyRowSkipped         When the row cannot be imported.
     * @throws InvalidArgumentException When a value is refused by the repositories.
     */
    private function importStation(array $row): void
    {
        $uid = $this->digits($row, 'stationUID');
        $name = $this->line($row, 'stationName');
        if ($uid === null) {
            throw new LegacyRowSkipped('no-station-number');
        }
        if ($name === null) {
            throw new LegacyRowSkipped('no-name');
        }
        $name = $this->fit($name, 200, 'stations');
        $kind = $this->stationKind($row);
        $aliases = LegacyText::lines($this->rawValue($row, 'stationID'));
        $aliases[] = $uid; // the number itself also finds the channel
        $channelId = $this->gateway->transaction(function () use ($row, $uid, $name, $kind, $aliases): int {
            $mapped = $this->channelMap->findBySourceRef($this->legacyId, $uid);
            if ($mapped !== null) {
                $this->report->add('channels.existing');
                $channelId = (int) $mapped['channel_id'];
            } else {
                $channelId = $this->createChannel($row, $uid, $name, $kind, $aliases);
            }
            foreach (self::STATION_LOGO_COLUMNS as $column => $tag) {
                $value = $this->rawValue($row, $column);
                if ($value !== null && trim($value) !== '') {
                    $this->attachLogo($channelId, $tag, $value);
                }
            }
            return $channelId;
        });
        if (!is_int($channelId)) {
            throw new LegacyImportException('The station transaction returned an unexpected result.');
        }
        $this->channelByUid[$uid] = $channelId;
        foreach ($aliases as $alias) {
            $key = strtolower($alias);
            if (array_key_exists($key, $this->channelByAlias) && $this->channelByAlias[$key] !== $channelId) {
                $this->report->add('aliases.ambiguous'); // the first station keeps the alias
                continue;
            }
            $this->channelByAlias[$key] = $channelId;
            $this->uidByAlias[$key] = $uid;
        }
    }

    /**
     * Makes the channel and its legacy mapping.
     *
     * @param array<string, string|null> $row     The station row.
     * @param string                     $uid     The old station number.
     * @param string                     $name    The cleaned, cut name.
     * @param string                     $kind    `tv` or `radio`.
     * @param list<string>               $aliases The station's alias ids.
     * @return int The new `channels` id.
     * @throws LegacyRowSkipped When no usable code can be made.
     */
    private function createChannel(array $row, string $uid, string $name, string $kind, array $aliases): int
    {
        $slug = LegacyText::slug($aliases[0], 80);
        $codes = []; // codes to try, in order
        if ($slug !== '' && $slug !== $uid) {
            $codes[] = $slug;
            $codes[] = $slug . '-' . $uid;
        } else {
            $codes[] = 'legacy-' . $uid;
        }
        $code = null;
        foreach ($codes as $candidate) {
            if ($this->channels->findByCode($candidate) === null) {
                $code = $candidate;
                break;
            }
        }
        if ($code === null) {
            throw new LegacyRowSkipped('code-clash');
        }
        $zone = $this->line($row, 'timezoneName');
        if ($zone === null || !array_key_exists($zone, $this->zones)) {
            if ($zone !== null) {
                $this->report->add('channels.zone-defaulted');
            }
            $zone = self::DEFAULT_ZONE;
        }
        $optional = []; // optional channel columns
        $callsign = $this->line($row, 'stationCallsign');
        if ($callsign !== null) {
            $optional['short_name'] = $this->fit($callsign, 60, 'stations');
        }
        $country = $this->country($row, 'territoryID');
        if ($country !== null) {
            $optional['country'] = $country;
        }
        $language = $this->line($row, 'stationLang');
        if ($language !== null && preg_match('/^[A-Za-z0-9_-]{1,35}$/D', $language) === 1) {
            $optional['language'] = $language;
        }
        $synopsis = LegacyText::block($this->rawValue($row, 'stationSynopsis'));
        if ($synopsis !== null) {
            $optional['description'] = $synopsis;
        }
        $broadcasterKey = $this->line($row, 'broadcasterID');
        if ($broadcasterKey !== null) {
            $this->addOrganisation($optional, 'broadcaster_id', 'broadcaster', $broadcasterKey);
        }
        $networkKey = $this->line($row, 'networkID');
        if ($networkKey !== null) {
            $this->addOrganisation($optional, 'network_id', 'network', $networkKey);
        }
        $ids = $this->broadcastIds($row);
        if ($ids !== []) {
            $optional['broadcast_ids_json'] = $ids;
        }
        $channelId = $this->channels->create($code, $name, $kind, $zone, $this->legacyId, $optional);
        $this->channelMap->set($channelId, $this->legacyId, $uid, $name, null, true);
        $this->report->add('channels.created');
        return $channelId;
    }

    /**
     * @param array<string, mixed> $optional The optional columns being built.
     * @param string               $column   `broadcaster_id` or `network_id`.
     * @param string               $kind     `broadcaster` or `network`.
     * @param string               $key      The old organisation id.
     */
    private function addOrganisation(array &$optional, string $column, string $kind, string $key): void
    {
        $lower = strtolower($key);
        if (array_key_exists($lower, $this->organisations[$kind])) {
            $optional[$column] = $this->organisations[$kind][$lower];
        } else {
            $this->report->add('channels.organisation-not-found');
        }
    }

    /**
     * The technical broadcast identifiers a station carries (none of them personal).
     *
     * @param array<string, string|null> $row The station row.
     * @return array<string, string> Name => value, only those present.
     */
    private function broadcastIds(array $row): array
    {
        $names = [
            'rds_pi' => 'rdsPIcode',
            'rds_switched_pi' => 'rdsSwitchedPIcode',
            'dab_eid' => 'dabEID',
            'dab_sid' => 'dabSId',
            'dab_scids' => 'dabSCIDs',
            'fcc_facility_id' => 'fccFacilityID',
            'ofcom_licence_no' => 'ofcomLicenseNo',
            'ukradioplayer_id' => 'ukradioplayerID',
        ];
        $ids = [];
        foreach ($names as $name => $column) {
            $value = $this->line($row, $column);
            if ($value !== null) {
                $ids[$name] = $this->fit($value, 100, 'stations');
            }
        }
        return $ids;
    }

    /**
     * @param array<string, string|null> $row The station row.
     * @return string `tv` or `radio`.
     * @throws LegacyRowSkipped When the type is neither.
     */
    private function stationKind(array $row): string
    {
        $type = $this->line($row, 'stationType');
        if ($type === 'Television') {
            return 'tv';
        }
        if ($type === 'Radio') {
            return 'radio';
        }
        throw new LegacyRowSkipped('unknown-type');
    }

    // ---- channel numbers ----------------------------------------------------------------------------------------

    /**
     * Channel numbers become `channel_numbers`, with the category taken from the old range table.
     *
     * @param LegacyReader $reader The old rows.
     */
    private function importNumbers(LegacyReader $reader): void
    {
        $ranges = []; // list of [start, end, title]
        foreach ($reader->rows(LegacyTables::LCN_CATEGORIES) as $row) {
            $this->report->add('lcn-categories.read');
            $start = $this->digits($row, 'lcnrangeStart');
            $title = $this->line($row, 'lcncatTitle');
            if ($start === null || $title === null) {
                $this->report->skip('lcn-categories', 'incomplete');
                continue;
            }
            $end = $this->digits($row, 'lcnrangeEnd');
            if ($end === null) {
                $end = $start; // no end means a single number
            }
            $ranges[] = [(int) $start, (int) $end, $this->fit($title, 100, 'lcn-categories')];
        }
        usort($ranges, static function (array $a, array $b): int {
            return [$a[0], $a[1]] <=> [$b[0], $b[1]];
        });
        foreach ($reader->rows(LegacyTables::LCNS) as $row) {
            $this->report->add('lcns.read');
            try {
                $this->importNumber($row, $ranges);
            } catch (LegacyRowSkipped $e) {
                $this->report->skip('lcns', $e->reason);
            }
        }
    }

    /**
     * @param array<string, string|null> $row    One LCN row.
     * @param list<array{0: int, 1: int, 2: string}> $ranges Category ranges, in order.
     * @throws LegacyRowSkipped When the row cannot be imported.
     */
    private function importNumber(array $row, array $ranges): void
    {
        $number = $this->digits($row, 'lcnNo');
        $uid = $this->digits($row, 'stationUID');
        if ($number === null || $uid === null || (int) $number < 0 || strlen($number) > 9) {
            throw new LegacyRowSkipped('incomplete');
        }
        if (!array_key_exists($uid, $this->channelByUid)) {
            throw new LegacyRowSkipped('no-channel');
        }
        if ($this->line($row, 'lcnActive') === '0') {
            throw new LegacyRowSkipped('inactive');
        }
        // Country or edition limits cannot be stored faithfully, so such numbers are left out rather than widened.
        $restricted = LegacyText::lines($this->rawValue($row, 'lcnLocaleBlacklist')) !== [];
        $restricted = $restricted || LegacyText::lines($this->rawValue($row, 'lcnEditionWhitelist')) !== [];
        $restricted = $restricted || LegacyText::lines($this->rawValue($row, 'lcnEditionBlacklist')) !== [];
        if ($restricted) {
            throw new LegacyRowSkipped('restricted-not-representable');
        }
        $regions = []; // upper-case country codes
        foreach (LegacyText::lines($this->rawValue($row, 'lcnLocaleWhitelist')) as $code) {
            if (preg_match('/^[A-Za-z]{2}$/D', $code) !== 1) {
                throw new LegacyRowSkipped('odd-country-code');
            }
            $regions[strtoupper($code)] = true;
        }
        $regionList = array_map('strval', array_keys($regions));
        if ($regionList === []) {
            $regionList = [self::LCN_REGION_ALL];
        }
        $category = null; // title of the first range that holds the number
        foreach ($ranges as $range) {
            if ((int) $number >= $range[0] && (int) $number <= $range[1]) {
                $category = $range[2];
                break;
            }
        }
        $from = LegacyTimes::london($this->rawValue($row, 'lcnGoLive'));
        $to = LegacyTimes::london($this->rawValue($row, 'lcnKillDate'));
        $channelId = $this->channelByUid[$uid];
        foreach ($regionList as $region) {
            $found = $this->gateway->fetchValue(
                'SELECT `id` FROM `channel_numbers` WHERE `channel_id` = ? AND `platform` = ? AND `region` = ? AND `number` = ?',
                [$channelId, self::LCN_PLATFORM, $region, (int) $number],
            );
            if ($found !== null) {
                $this->report->add('lcns.existing');
                continue;
            }
            $now = $this->clock->now();
            $this->gateway->insert('channel_numbers', [
                'channel_id' => $channelId,
                'platform' => self::LCN_PLATFORM,
                'region' => $region,
                'number' => (int) $number,
                'category' => $category,
                'valid_from' => $from,
                'valid_to' => $to,
                'source_id' => $this->legacyId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->report->add('lcns.created');
        }
    }

    // ---- logos --------------------------------------------------------------------------------------------------

    /**
     * Graphics rows that carry a picture become logos of the station they name.
     *
     * @param LegacyReader $reader The old rows.
     */
    private function importGraphics(LegacyReader $reader): void
    {
        foreach ($reader->rows(LegacyTables::GRAPHICS) as $row) {
            $this->report->add('graphics.read');
            try {
                $alias = $this->line($row, 'graphicsStationID');
                if ($alias === null || !array_key_exists(strtolower($alias), $this->channelByAlias)) {
                    throw new LegacyRowSkipped('no-station');
                }
                $type = $this->line($row, 'graphicsType');
                if ($type === null || !array_key_exists($type, self::GRAPHICS_TAGS)) {
                    throw new LegacyRowSkipped('unknown-type');
                }
                $data = $this->rawValue($row, 'graphicsDataURI');
                if ($data === null || trim($data) === '') {
                    throw new LegacyRowSkipped('no-picture-data'); // address-only graphics are not fetched
                }
                $channelId = $this->channelByAlias[strtolower($alias)];
                $this->gateway->transaction(function () use ($channelId, $type, $data): bool {
                    $this->attachLogo($channelId, self::GRAPHICS_TAGS[$type], $data);
                    return true;
                });
            } catch (LegacyRowSkipped $e) {
                $this->report->skip('graphics', $e->reason);
            }
        }
    }

    /**
     * Stores a logo and links it to a channel (both only when missing). A logo that cannot be used is counted and
     * left out; it never stops the station.
     *
     * @param int    $channelId The channel.
     * @param string $tag       What the picture is for.
     * @param string $dataUri   The `data:` URI.
     */
    private function attachLogo(int $channelId, string $tag, string $dataUri): void
    {
        if ($this->logos === null) {
            $this->report->add('logos.not-imported');
            return;
        }
        try {
            [$logoId, $created] = $this->logos->store($dataUri, $this->dryRun);
        } catch (LegacyRowSkipped $e) {
            $this->report->skip('logos', $e->reason);
            return;
        }
        if ($created) {
            $this->report->add('logos.created');
        }
        $linked = $this->gateway->fetchValue(
            'SELECT `id` FROM `channel_logos` WHERE `channel_id` = ? AND `logo_id` = ?',
            [$channelId, $logoId],
        );
        if ($linked !== null) {
            $this->report->add('channel-logos.existing');
            return;
        }
        $now = $this->clock->now();
        $this->gateway->insert('channel_logos', [
            'channel_id' => $channelId,
            'logo_id' => $logoId,
            'source_id' => $this->legacyId,
            'tags' => $tag,
            'is_in_use' => 1,
            'sort_order' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->report->add('channel-logos.created');
    }

    // ---- guide --------------------------------------------------------------------------------------------------

    /**
     * Guide rows become airings at legacy priority through the merge engine. Rows are grouped by channel and start
     * time and each group is written as one tiny "day" covering only that start second, so the engine can only
     * compare a row with others that start at exactly the same moment.
     *
     * @param LegacyReader $reader The old rows.
     */
    private function importGuide(LegacyReader $reader): void
    {
        // channel id => start => ref => [airing, observed-at]
        $groups = [];
        foreach ($reader->rows(LegacyTables::GUIDE) as $row) {
            $this->report->add('guide.read');
            try {
                $this->collectGuideRow($row, $groups);
            } catch (LegacyRowSkipped $e) {
                $this->report->skip('guide', $e->reason);
            }
        }
        ksort($groups);
        foreach ($groups as $channelId => $byStart) {
            ksort($byStart);
            foreach ($byStart as $start => $members) {
                $this->writeGuideGroup((int) $channelId, (int) $start, $members);
            }
            unset($groups[$channelId]); // free the memory as we go
        }
    }

    /**
     * Turns one guide row into a checked airing and files it under its channel and start time.
     *
     * @param array<string, string|null>                                                $row    The guide row.
     * @param array<int, array<int, array<string, array{0: NormalisedAiring, 1: int}>>> $groups The groups so far.
     * @throws LegacyRowSkipped When the row cannot be used.
     */
    private function collectGuideRow(array $row, array &$groups): void
    {
        $alias = $this->line($row, 'stationID');
        if ($alias === null || !array_key_exists(strtolower($alias), $this->channelByAlias)) {
            throw new LegacyRowSkipped('no-station');
        }
        $key = strtolower($alias);
        $channelId = $this->channelByAlias[$key];
        $uid = $this->uidByAlias[$key];
        $start = LegacyTimes::utc($this->rawValue($row, 'showDateStart'));
        $end = LegacyTimes::utc($this->rawValue($row, 'showDateEnd'));
        if ($start === null || $end === null) {
            throw new LegacyRowSkipped('bad-time');
        }
        if ($end <= $start) {
            throw new LegacyRowSkipped('end-not-after-start');
        }
        if ($end - $start > self::MAX_AIRING_SECONDS) {
            throw new LegacyRowSkipped('longer-than-24-hours');
        }
        $title = $this->line($row, 'showTitle');
        if ($title === null) {
            throw new LegacyRowSkipped('no-title');
        }
        $fields = ['title' => $this->fit($title, 500, 'guide')];
        $description = LegacyText::block($this->rawValue($row, 'showDescription'));
        if ($description !== null) {
            $fields['description'] = $description;
        }
        $host = $this->line($row, 'showHost');
        if ($host !== null) {
            $fields['credits'] = $this->json([['role' => 'presenter', 'name' => $this->fit($host, 200, 'guide')]]);
        }
        $categories = LegacyText::lines($this->rawValue($row, 'showCategories'));
        if ($categories !== []) {
            $fields['categories'] = $this->json($categories);
        }
        $keywords = LegacyText::lines($this->rawValue($row, 'showKeywordsTags'));
        if ($keywords !== []) {
            $fields['keywords'] = $this->json($keywords);
        }
        $images = []; // picture addresses only (embedded pictures are not imported)
        $imageUrl = $this->website($row, 'showImageURL');
        if ($imageUrl !== null) {
            $images[] = ['kind' => 'image', 'url' => $imageUrl];
        }
        $thumbUrl = $this->website($row, 'showThumbnailURL');
        if ($thumbUrl !== null) {
            $images[] = ['kind' => 'thumbnail', 'url' => $thumbUrl];
        }
        if ($images !== []) {
            $fields['images'] = $this->json($images);
        }
        // Keep only values the field catalogue accepts; a bad optional value never costs the whole row.
        foreach ($fields as $name => $value) {
            try {
                $this->catalog->assertValue($name, $value);
            } catch (InvalidArgumentException $e) {
                if ($name === 'title') {
                    throw new LegacyRowSkipped('bad-title');
                }
                unset($fields[$name]);
                $this->report->add('guide.fields-dropped');
            }
        }
        $ref = $uid . ':' . $start . ':' . $end; // the old row's identity: station, start and end
        $observed = LegacyTimes::utc($this->rawValue($row, 'showLastUpdate'));
        if ($observed === null) {
            $observed = LegacyTimes::utc($this->rawValue($row, 'showDateAdded'));
        }
        if ($observed === null) {
            $observed = $start; // a fixed fallback keeps runs repeatable
        }
        if (array_key_exists($channelId, $groups) && array_key_exists($start, $groups[$channelId]) && array_key_exists($ref, $groups[$channelId][$start])) {
            $this->report->add('guide.duplicate');
            return;
        }
        $groups[$channelId][$start][$ref] = [new NormalisedAiring($start, $end, $ref, $fields), $observed];
    }

    /**
     * Writes one group (the rows of one channel that start at the same second), unless every row is already there.
     *
     * @param int                                           $channelId The channel.
     * @param int                                           $start     The shared start second.
     * @param array<string, array{0: NormalisedAiring, 1: int}> $members   ref => [airing, observed-at].
     */
    private function writeGuideGroup(int $channelId, int $start, array $members): void
    {
        $airings = []; // the group's airings
        $observedAt = 0; // newest observation in the group
        $fresh = 0; // rows not imported before
        foreach ($members as $ref => $member) {
            $airings[] = $member[0];
            $observedAt = max($observedAt, $member[1]);
            if ($this->airings->findSourcesByItemRef($this->legacyId, (string) $ref) === []) {
                $fresh++;
            } else {
                $this->report->add('guide.existing');
            }
        }
        if ($fresh === 0) {
            return; // nothing new: change nothing
        }
        try {
            $result = $this->guide->ingestDay($this->legacyId, $channelId, new ParsedDay($start, $start + 1, $airings), null, $observedAt);
        } catch (InvalidArgumentException $e) {
            $this->report->skip('guide', 'engine-refused');
            return;
        }
        $this->report->add('guide.created', $result->inserted);
        $this->report->add('guide.updated', $result->updated);
        $this->report->add('guide.withdrawn', $result->withdrawn);
        if ($result->withdrawn > 0) {
            $this->report->note('Some legacy guide rows were marked withdrawn because a group of rows with the same start changed since an earlier run.');
        }
    }

    // ---- small helpers ------------------------------------------------------------------------------------------

    /**
     * @param array<string, string|null> $row    A row.
     * @param string                     $column A column name.
     * @return string|null The raw value, or null when the column is absent or NULL.
     */
    private function rawValue(array $row, string $column): ?string
    {
        if (!array_key_exists($column, $row)) {
            return null;
        }
        return $row[$column];
    }

    /**
     * @param array<string, string|null> $row    A row.
     * @param string                     $column A column name.
     * @return string|null The cleaned one-line value, or null.
     */
    private function line(array $row, string $column): ?string
    {
        return LegacyText::line($this->rawValue($row, $column));
    }

    /**
     * @param array<string, string|null> $row    A row.
     * @param string                     $column A column name.
     * @return string|null The value when it is a whole number of up to 18 digits, else null.
     */
    private function digits(array $row, string $column): ?string
    {
        $value = $this->line($row, $column);
        if ($value === null || preg_match('/^[0-9]{1,18}$/D', $value) !== 1) {
            return null;
        }
        return $value;
    }

    /**
     * @param array<string, string|null> $row    A row.
     * @param string                     $column A column name.
     * @return string|null A two-letter upper-case country code, or null.
     */
    private function country(array $row, string $column): ?string
    {
        $value = $this->line($row, $column);
        if ($value === null || preg_match('/^[A-Za-z]{2}$/D', $value) !== 1) {
            return null;
        }
        return strtoupper($value);
    }

    /**
     * @param array<string, string|null> $row    A row.
     * @param string                     $column A column name.
     * @return string|null An http or https address of at most 2000 characters, or null.
     */
    private function website(array $row, string $column): ?string
    {
        $value = $this->line($row, $column);
        if ($value === null || strlen($value) > 2000 || preg_match('#^https?://[^\s]+$#Di', $value) !== 1) {
            return null;
        }
        return $value;
    }

    /**
     * Cuts a text to its limit and counts the cut.
     *
     * @param string $value The text.
     * @param int    $max   Most characters.
     * @param string $group Report group for the count.
     * @return string The text, cut when needed.
     */
    private function fit(string $value, int $max, string $group): string
    {
        $fitted = LegacyText::fit($value, $max);
        if ($fitted !== $value) {
            $this->report->add($group . '.truncated');
        }
        return $fitted;
    }

    /**
     * @param array<array-key, mixed> $value A list or object.
     * @return string The JSON text.
     * @throws LegacyRowSkipped When it cannot be encoded.
     */
    private function json(array $value): string
    {
        $text = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($text === false) {
            throw new LegacyRowSkipped('bad-json');
        }
        return $text;
    }
}
