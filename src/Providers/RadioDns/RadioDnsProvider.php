<?php
/**
 * Provider adapter for RadioDNS SPI schedules (docs/COLLECTOR-DESIGN.md section 5, docs/sources/radioplayer-radiodns.md).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Providers\RadioDns;

use DateTimeImmutable;
use DateTimeZone;
use DOMElement;
use InvalidArgumentException;
use NetPlayerEpg\Collector\ChannelMapping;
use NetPlayerEpg\Collector\DayBounds;
use NetPlayerEpg\Collector\DiscoveredService;
use NetPlayerEpg\Collector\DiscoveryContext;
use NetPlayerEpg\Collector\DiscoveryResult;
use NetPlayerEpg\Collector\FetchedBodies;
use NetPlayerEpg\Collector\FetchStep;
use NetPlayerEpg\Collector\NormalisedAiring;
use NetPlayerEpg\Collector\ParsedDay;
use NetPlayerEpg\Collector\ParsedDayInvalid;
use NetPlayerEpg\Collector\Provider;
use NetPlayerEpg\Collector\ProviderCapabilities;

/**
 * Reads RadioDNS "Service and Programme Information" (SPI, ETSI TS 102 818 v3.x) files. It is pure: it plans
 * requests and reads bodies, and does no network, file or database work.
 *
 * Safety rules, all enforced here:
 * - A host is used only when it is in the list given to the constructor (the register's `hosts`). The list is
 *   empty by default, so a freshly built adapter refuses everything: it stays off until a person fills in the
 *   register (D-002, D-008).
 * - The Radioplayer ClientID is never seen by this class. A step names the credential (`credentialHeaders`); the
 *   fetcher looks up the value and sends it only to `auth_hosts`. So the ID cannot reach a snapshot, a URL, a log
 *   line or an exception message from here.
 * - Bodies go through `SpiXml::load()`, which refuses any DOCTYPE or entity and never loads anything external.
 *
 * Unverified details (no live feed was read, issue #43): the exact file path and the date basis of the daily
 * file follow the design document's reading of ETSI TS 102 818 and must be checked against a real reply before
 * sign-off. Docs: https://www.etsi.org/deliver/etsi_ts/102800_102899/102818/
 */
final class RadioDnsProvider implements Provider
{
    /** The provider code: equals `sources.code` and the register code. */
    public const CODE = 'radioplayer-radiodns';

    /** The name of the credential that holds the ClientID (a name, never the value). */
    public const CREDENTIAL_NAME = 'radioplayer-clientid';

    /** The header the ClientID travels in. */
    public const CREDENTIAL_HEADER = 'Authorization';

    /** Path prefix of every SPI file on a station's SPI host (docs/sources/radioplayer-radiodns.md). */
    private const SPI_ROOT = '/radiodns/spi/3.1/';

    /** The longest title or short description stored (the catalogue limit is 500 characters). */
    private const SHORT_MAX = 500;

    /** The longest image address stored (the catalogue limit for addresses is 2000). */
    private const URL_MAX = 2000;

    /** @var list<string> Registered SPI hosts, lower case. */
    private array $registeredHosts = [];

    /**
     * @param list<string> $registeredHosts SPI hosts from the source register. Empty means every host is refused.
     * @param string       $timeZone        The schedule's time zone (default Europe/London, as for UK radio).
     * @param int          $maxBytes        Size cap for one reply.
     * @throws InvalidArgumentException When the zone is unknown or the cap is not positive.
     */
    public function __construct(
        array $registeredHosts = [], // register hosts
        private readonly string $timeZone = 'Europe/London', // schedule zone
        private readonly int $maxBytes = SpiXml::DEFAULT_MAX_BYTES // reply size cap
    ) {
        if (!in_array($timeZone, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException('The time zone is not a known zone.');
        }
        if ($maxBytes < 1) {
            throw new InvalidArgumentException('The size cap must be positive.');
        }
        foreach ($registeredHosts as $host) {
            $this->registeredHosts[] = strtolower($host);
        }
    }

    /**
     * @return string The provider code.
     */
    public function code(): string
    {
        return self::CODE;
    }

    /**
     * @return string The parser version.
     */
    public function parserVersion(): string
    {
        return '2026.12.1';
    }

    /**
     * @return ProviderCapabilities What this adapter can do. Days back is 0 and days ahead 7: cautious guesses
     *                              until a real feed is read (issue #43).
     */
    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities($this->timeZone, 7, 0, ['application/xml', 'text/xml'], true);
    }

    /**
     * @param string $targetDay Local day, YYYY-MM-DD.
     * @return DayBounds The UTC span of that local day (23 or 25 hours on clock-change days).
     */
    public function dayBounds(string $targetDay): DayBounds
    {
        return DayBounds::forLocalDay($targetDay, $this->timeZone);
    }

    /**
     * One request: the station's Programme Information file for the day. The host comes from the mapping's
     * `spi_host` option and the file's place from `sourceChannelRef` (a bearer such as `dab:ce1.ce15.c224.0`
     * or the path form `dab/ce1/ce15/c224/0`).
     *
     * @param ChannelMapping $map       The channel.
     * @param string         $targetDay Local day, YYYY-MM-DD.
     * @return list<FetchStep> The one request.
     * @throws SpiHostNotRegistered When the host is missing or not registered.
     * @throws InvalidArgumentException When the day or the bearer is malformed.
     */
    public function planDay(ChannelMapping $map, string $targetDay): array
    {
        DayBounds::forLocalDay($targetDay, $this->timeZone); // proves the day is real
        $host = $this->checkedHost($this->lookup($map->options, 'spi_host'));
        $path = self::bearerToPath($map->sourceChannelRef);
        $date = str_replace('-', '', $targetDay); // YYYYMMDD
        $url = 'https://' . $host . self::SPI_ROOT . $path . '/' . $date . '_PI.xml';
        return [
            new FetchStep(
                'pi',
                $url,
                [],
                [self::CREDENTIAL_HEADER => self::CREDENTIAL_NAME],
                ['application/xml', 'text/xml'],
                $this->maxBytes
            ),
        ];
    }

    /**
     * @param ChannelMapping $map       The channel (unused: the file is already the channel's).
     * @param string         $targetDay Local day, YYYY-MM-DD.
     * @param FetchedBodies  $bodies    The replies; step `pi` holds the file.
     * @return ParsedDay Coverage is the local day; one airing per usable programme.
     * @throws ParsedDayInvalid When the body is hostile, too big or not an SPI schedule.
     */
    public function parseDay(ChannelMapping $map, string $targetDay, FetchedBodies $bodies): ParsedDay
    {
        $bounds = $this->dayBounds($targetDay);
        $document = SpiXml::load($bodies->get('pi'), $this->maxBytes);
        $root = $document->documentElement;
        if ($root === null || $root->localName !== 'epg') {
            throw new ParsedDayInvalid('The reply is not an SPI schedule.');
        }
        $airings = []; // programmes found
        foreach ($document->getElementsByTagNameNS('*', 'programme') as $programme) {
            $airing = $this->readProgramme($programme);
            if ($airing !== null) {
                $airings[] = $airing;
            }
        }
        return new ParsedDay($bounds->startAt, $bounds->endAt, $airings);
    }

    /**
     * @param DiscoveryContext $ctx What to look for; the host is `broadcastIds['spi_host']`.
     * @return list<FetchStep> The one request for the station's service list (SI.xml).
     * @throws SpiHostNotRegistered When the host is missing or not registered.
     */
    public function planDiscovery(DiscoveryContext $ctx): array
    {
        $host = $this->checkedHost($this->lookup($ctx->broadcastIds, 'spi_host'));
        return [
            new FetchStep(
                'si',
                'https://' . $host . self::SPI_ROOT . 'SI.xml',
                [],
                [self::CREDENTIAL_HEADER => self::CREDENTIAL_NAME],
                ['application/xml', 'text/xml'],
                $this->maxBytes
            ),
        ];
    }

    /**
     * @param FetchedBodies $bodies The replies; step `si` holds SI.xml.
     * @return DiscoveryResult One service entry per bearer found. Nothing is created as a channel here.
     * @throws ParsedDayInvalid When the body is hostile, too big or not an SPI service list.
     */
    public function parseDiscovery(FetchedBodies $bodies): DiscoveryResult
    {
        $document = SpiXml::load($bodies->get('si'), $this->maxBytes);
        $root = $document->documentElement;
        if ($root === null || $root->localName !== 'serviceInformation') {
            throw new ParsedDayInvalid('The reply is not an SPI service list.');
        }
        $services = []; // found
        foreach ($document->getElementsByTagNameNS('*', 'service') as $service) {
            $this->readService($service, $services);
        }
        return new DiscoveryResult($services);
    }

    /**
     * Adds one entry per usable bearer of a service.
     *
     * @param DOMElement              $service  A `service` element.
     * @param list<DiscoveredService> $services The list to add to.
     */
    private function readService(DOMElement $service, array &$services): void
    {
        $name = $this->firstText($service, ['longName', 'mediumName', 'shortName']); // display name
        $ref = null; // the provider's service id
        foreach (SpiXml::children($service, 'radiodns') as $radiodns) {
            $candidate = $radiodns->getAttribute('serviceIdentifier');
            if (preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $candidate) === 1) {
                $ref = $candidate;
                break;
            }
        }
        foreach (SpiXml::children($service, 'bearer') as $bearer) {
            $id = $bearer->getAttribute('id'); // e.g. dab:ce1.ce15.c224.0
            if (preg_match('/^[a-z0-9:._-]{1,200}$/D', $id) !== 1) {
                continue; // a malformed bearer is skipped, never stored
            }
            $options = ['bearer_path' => self::bearerToPath($id)];
            if ($name !== null) {
                $options['service_name'] = mb_substr($name, 0, self::SHORT_MAX, 'UTF-8');
            }
            $serviceRef = $ref;
            if ($serviceRef === null) {
                $serviceRef = $id; // no radiodns id: the bearer itself is the id
            }
            $services[] = new DiscoveredService($serviceRef, $id, $options);
        }
    }

    /**
     * Reads one programme. A programme with no usable time, duration or title is skipped (not guessed).
     *
     * @param DOMElement $programme A `programme` element.
     * @return NormalisedAiring|null The airing, or null when it cannot be read safely.
     */
    private function readProgramme(DOMElement $programme): ?NormalisedAiring
    {
        $span = $this->readSpan($programme); // [start, end] in Unix seconds
        if ($span === null) {
            return null;
        }
        $start = $span[0];
        $end = $span[1];
        // Title: longName, else mediumName, else shortName.
        $title = $this->firstText($programme, ['longName', 'mediumName', 'shortName']);
        if ($title === null) {
            return null;
        }
        $fields = ['title' => mb_substr($title, 0, self::SHORT_MAX, 'UTF-8')];
        foreach (SpiXml::children($programme, 'mediaDescription') as $media) {
            $short = SpiXml::childText($media, 'shortDescription');
            if ($short !== null && !array_key_exists('description_short', $fields)) {
                $fields['description_short'] = mb_substr($short, 0, self::SHORT_MAX, 'UTF-8');
            }
            $long = SpiXml::childText($media, 'longDescription');
            if ($long !== null && !array_key_exists('description', $fields)) {
                $fields['description'] = $long;
            }
            $images = $this->readImages($media);
            if ($images !== '' && !array_key_exists('images', $fields)) {
                $fields['images'] = $images;
            }
        }
        $categories = []; // genre names, else the genre href
        foreach (SpiXml::children($programme, 'genre') as $genre) {
            $label = SpiXml::childText($genre, 'name');
            if ($label === null) {
                $label = trim($genre->getAttribute('href'));
            }
            if ($label !== '') {
                $categories[] = mb_substr($label, 0, self::SHORT_MAX, 'UTF-8');
            }
        }
        if ($categories !== []) {
            $fields['categories'] = json_encode($categories, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        return new NormalisedAiring($start, $end, $this->readRef($programme), $fields);
    }

    /**
     * @param DOMElement $programme A `programme` element.
     * @return array{int,int}|null Start and end in Unix seconds from the first usable `location/time`, or null.
     */
    private function readSpan(DOMElement $programme): ?array
    {
        foreach (SpiXml::children($programme, 'location') as $location) {
            foreach (SpiXml::children($location, 'time') as $time) {
                $start = self::parseTime($time->getAttribute('time'));
                $seconds = self::parseDuration($time->getAttribute('duration'));
                if ($start !== null && $seconds !== null) {
                    return [$start, $start + $seconds]; // the first usable time wins
                }
            }
        }
        return null;
    }

    /**
     * @param DOMElement $media A `mediaDescription` element.
     * @return string JSON text of image entries, or '' when none is usable. Only https addresses are kept.
     */
    private function readImages(DOMElement $media): string
    {
        $images = []; // usable images
        foreach (SpiXml::children($media, 'multimedia') as $item) {
            $url = trim($item->getAttribute('url'));
            if (strlen($url) > self::URL_MAX || preg_match('#^https://[^\s<>"]+$#D', $url) !== 1) {
                continue; // not https, too long or holds odd characters
            }
            $images[] = ['url' => $url, 'type' => $item->getAttribute('type')];
        }
        if ($images === []) {
            return '';
        }
        return json_encode($images, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param DOMElement $programme A `programme` element.
     * @return string|null The crid (`id`), else `shortId`, when printable ASCII of 1 to 255 characters; else null.
     */
    private function readRef(DOMElement $programme): ?string
    {
        foreach (['id', 'shortId'] as $attribute) {
            $value = $programme->getAttribute($attribute);
            if (preg_match('/^[\x21-\x7E]{1,255}$/D', $value) === 1) {
                return $value;
            }
        }
        return null;
    }

    /**
     * @param DOMElement   $parent A parent element.
     * @param list<string> $names  Child names in order of preference.
     * @return string|null The first non-empty trimmed text, or null.
     */
    private function firstText(DOMElement $parent, array $names): ?string
    {
        foreach ($names as $name) {
            $text = SpiXml::childText($parent, $name);
            if ($text !== null) {
                return $text;
            }
        }
        return null;
    }

    /**
     * @param string $text An ISO 8601 date-time WITH an offset or Z, e.g. 2027-03-28T02:30:00+01:00.
     * @return int|null Unix seconds (UTC), or null when the text is not exactly that shape or not a real moment.
     */
    private static function parseTime(string $text): ?int
    {
        // Offset required: a time with no zone would have to be guessed.
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(Z|[+-][0-9]{2}:[0-9]{2})$/D', $text) !== 1) {
            return null;
        }
        $moment = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:sP', $text);
        $errors = DateTimeImmutable::getLastErrors();
        if ($moment === false) {
            return null;
        }
        // 2027-02-30 would roll over silently; the warning count catches it.
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }
        return $moment->getTimestamp(); // always UTC seconds
    }

    /**
     * @param string $text An ISO 8601 duration of the form PT#H#M#S (each part optional, at least one).
     * @return int|null Seconds (more than zero), or null when malformed.
     */
    private static function parseDuration(string $text): ?int
    {
        if (preg_match('/^PT(?:([0-9]{1,3})H)?(?:([0-9]{1,4})M)?(?:([0-9]{1,6})S)?$/D', $text, $parts) !== 1) {
            return null;
        }
        $hours = 0;
        $minutes = 0;
        $seconds = 0;
        if (isset($parts[1])) {
            $hours = (int) $parts[1]; // an unmatched group is '' or absent, which stays 0
        }
        if (isset($parts[2])) {
            $minutes = (int) $parts[2]; // an unmatched group is '' or absent, which stays 0
        }
        if (isset($parts[3])) {
            $seconds = (int) $parts[3]; // an unmatched group is '' or absent, which stays 0
        }
        $total = $hours * 3600 + $minutes * 60 + $seconds;
        if ($total < 1) {
            return null; // "PT" alone or zero length
        }
        return $total;
    }

    /**
     * @param array<string,mixed> $values A map.
     * @param string              $key    A key.
     * @return mixed The value, or null when the key is absent.
     */
    private function lookup(array $values, string $key): mixed
    {
        if (!array_key_exists($key, $values)) {
            return null;
        }
        return $values[$key];
    }

    /**
     * @param mixed $host A host name from the mapping or context.
     * @return string The host, lower case, when it is a plain host name that is in the register list.
     * @throws SpiHostNotRegistered When it is missing, malformed or not registered.
     */
    private function checkedHost(mixed $host): string
    {
        if (!is_string($host) || $host === '') {
            throw new SpiHostNotRegistered('No SPI host is known for this channel.');
        }
        $lower = strtolower($host);
        // A plain DNS name only: no scheme, port, path, user info or IP literal syntax can pass.
        if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $lower) !== 1) {
            throw new SpiHostNotRegistered('The SPI host is not a plain host name.');
        }
        if (!in_array($lower, $this->registeredHosts, true)) {
            throw new SpiHostNotRegistered('host not in register: ' . $lower);
        }
        return $lower;
    }

    /**
     * @param string $ref A bearer (`dab:ce1.ce15.c224.0`) or path (`dab/ce1/ce15/c224/0`).
     * @return string The path form, lower case, 2 to 7 parts of letters and digits.
     * @throws InvalidArgumentException When it is not one of those shapes.
     */
    private static function bearerToPath(string $ref): string
    {
        $path = strtolower(str_replace([':', '.'], '/', $ref));
        if (preg_match('#^[a-z0-9]+(/[a-z0-9]+){1,6}$#D', $path) !== 1) {
            throw new InvalidArgumentException('The channel reference is not a RadioDNS bearer.');
        }
        return $path;
    }
}
