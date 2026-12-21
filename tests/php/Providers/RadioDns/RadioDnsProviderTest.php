<?php
/**
 * Tests for the RadioDNS SPI adapter, on hand-written fixtures only (tests/fixtures/radiodns/).
 *
 * Made-up data only (B5). No network. PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Providers\RadioDns;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use NetPlayerEpg\Collector\ChannelMapping;
use NetPlayerEpg\Collector\DiscoveryContext;
use NetPlayerEpg\Collector\FetchedBodies;
use NetPlayerEpg\Collector\NormalisedAiring;
use NetPlayerEpg\Collector\ParsedDay;
use NetPlayerEpg\Collector\ParsedDayInvalid;
use NetPlayerEpg\Collector\ParsedDayValidator;
use NetPlayerEpg\Collector\Redactor;
use NetPlayerEpg\Epg\FieldCatalog;
use NetPlayerEpg\Providers\RadioDns\RadioDnsProvider;
use NetPlayerEpg\Providers\RadioDns\SpiHostNotRegistered;
use NetPlayerEpg\Providers\RadioDns\SpiXml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks planning, parsing, time handling and the safety rules.
 */
final class RadioDnsProviderTest extends TestCase
{
    /** The made-up registered host. */
    private const HOST = 'spi.example.test';

    /** A made-up ClientID, used only to prove it never shows up anywhere. */
    private const CLIENT_ID = 'CLIENTID-SECRET-1234567890';

    /**
     * @param string $name A fixture file name.
     * @return string Its contents.
     */
    private function fixture(string $name): string
    {
        $path = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '..'
            . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'radiodns' . DIRECTORY_SEPARATOR . $name;
        $body = file_get_contents($path);
        $this->assertIsString($body, 'fixture missing: ' . $name);
        return $body;
    }

    /**
     * @return RadioDnsProvider An adapter with the made-up host registered.
     */
    private function provider(): RadioDnsProvider
    {
        return new RadioDnsProvider([self::HOST]);
    }

    /**
     * @return ChannelMapping A mapping for the made-up DAB service.
     */
    private function mapping(): ChannelMapping
    {
        return new ChannelMapping(1, 'sample-dab', 'dab:ce1.ce15.c224.0', ['spi_host' => self::HOST]);
    }

    /**
     * @param string $fixture A fixture file name.
     * @param string $day     The local day.
     * @return ParsedDay The parsed day.
     */
    private function parse(string $fixture, string $day): ParsedDay
    {
        return $this->provider()->parseDay($this->mapping(), $day, new FetchedBodies(['pi' => $this->fixture($fixture)]));
    }

    /**
     * @param string $text A local date-time with offset.
     * @return int Unix seconds.
     */
    private function utc(string $text): int
    {
        return (new DateTimeImmutable($text, new DateTimeZone('UTC')))->getTimestamp();
    }

    /**
     * @return array<string,array{string,string}> Every day fixture and its day.
     */
    public static function dayFixtures(): array
    {
        return [
            'clock forward' => ['pi-2027-03-28.xml', '2027-03-28'],
            'clock back' => ['pi-2027-10-31.xml', '2027-10-31'],
            'empty' => ['pi-empty.xml', '2027-03-28'],
        ];
    }

    #[DataProvider('dayFixtures')]
    public function testEveryDayFixtureParsesAndValidates(string $fixture, string $day): void
    {
        $parsed = $this->parse($fixture, $day);
        // The shared validator must accept what the adapter produces.
        $clean = (new ParsedDayValidator(new FieldCatalog()))->validate($parsed);
        $this->assertSame(count($parsed->airings), count($clean->airings));
    }

    public function testOverlapFixtureParsesButTheValidatorRefusesIt(): void
    {
        $parsed = $this->parse('pi-overlap.xml', '2027-03-28');
        $this->assertCount(2, $parsed->airings);
        $this->expectException(ParsedDayInvalid::class);
        (new ParsedDayValidator(new FieldCatalog()))->validate($parsed);
    }

    public function testEmptyScheduleGivesNoAiringsButFullCoverage(): void
    {
        $parsed = $this->parse('pi-empty.xml', '2027-03-28');
        $this->assertSame([], $parsed->airings);
        $this->assertSame($this->utc('2027-03-28T00:00:00+00:00'), $parsed->coverageFrom);
    }

    public function testClockForwardDayIsTwentyThreeHoursAndTimesAreUtc(): void
    {
        $parsed = $this->parse('pi-2027-03-28.xml', '2027-03-28');
        $this->assertSame(23 * 3600, $parsed->coverageTo - $parsed->coverageFrom);
        $this->assertSame($this->utc('2027-03-28T00:00:00+00:00'), $parsed->coverageFrom);
        $this->assertCount(4, $parsed->airings);
        // 02:30 BST is 01:30 UTC, the moment the 00:30 programme ends.
        $this->assertSame($this->utc('2027-03-28T01:30:00+00:00'), $parsed->airings[2]->startAt);
        $this->assertSame($parsed->airings[1]->endAt, $parsed->airings[2]->startAt);
        $this->assertSame($this->utc('2027-03-28T03:00:00+00:00'), $parsed->airings[2]->endAt);
        // The last programme ends one second before the day does.
        $this->assertSame($parsed->coverageTo - 1, $parsed->airings[3]->endAt);
    }

    public function testClockBackDayIsTwentyFiveHoursAndTimesAreUtc(): void
    {
        $parsed = $this->parse('pi-2027-10-31.xml', '2027-10-31');
        $this->assertSame(25 * 3600, $parsed->coverageTo - $parsed->coverageFrom);
        $this->assertSame($this->utc('2027-10-30T23:00:00+00:00'), $parsed->coverageFrom);
        $this->assertSame($this->utc('2027-11-01T00:00:00+00:00'), $parsed->coverageTo);
        // The same wall-clock 01:30 happens twice: once in BST (00:30 UTC), once in GMT (01:30 UTC).
        $this->assertSame($this->utc('2027-10-31T00:30:00+00:00'), $parsed->airings[1]->startAt);
        $this->assertSame($this->utc('2027-10-31T01:30:00+00:00'), $parsed->airings[2]->startAt);
        // The two are back to back, not overlapping.
        $this->assertSame($parsed->airings[1]->endAt, $parsed->airings[2]->startAt);
    }

    public function testFieldsAreFilled(): void
    {
        $airing = $this->parse('pi-2027-03-28.xml', '2027-03-28')->airings[0];
        $this->assertInstanceOf(NormalisedAiring::class, $airing);
        $this->assertSame('crid://example.test/sample/1', $airing->sourceItemRef);
        $this->assertSame('Night Sample (long)', $airing->fields['title']);
        $this->assertSame('Short text for Night Sample.', $airing->fields['description_short']);
        $this->assertStringContainsString('ampersand & a second', $airing->fields['description']);
        $this->assertSame('["Rock"]', $airing->fields['categories']);
        $this->assertStringContainsString('https://images.example.test/s1.png', $airing->fields['images']);
    }

    public function testDiscoveryListsOneEntryPerBearerAndCreatesNothingElse(): void
    {
        $provider = $this->provider();
        $result = $provider->parseDiscovery(new FetchedBodies(['si' => $this->fixture('si.xml')]));
        $this->assertCount(2, $result->services);
        $this->assertSame('samplefm', $result->services[0]->serviceRef);
        $this->assertSame('fm:ce1.c224.c479.09580', $result->services[0]->bearer);
        $this->assertSame('fm/ce1/c224/c479/09580', $result->services[0]->options['bearer_path']);
        $this->assertSame('dab/ce1/ce15/c224/0', $result->services[1]->options['bearer_path']);
        $this->assertSame('Sample DAB Testville', $result->services[1]->options['service_name']);
    }

    public function testPlanDayBuildsTheExpectedRequest(): void
    {
        $steps = $this->provider()->planDay($this->mapping(), '2027-03-28');
        $this->assertCount(1, $steps);
        $this->assertSame(
            'https://spi.example.test/radiodns/spi/3.1/dab/ce1/ce15/c224/0/20270328_PI.xml',
            $steps[0]->url
        );
        $this->assertSame('pi', $steps[0]->name);
    }

    public function testPlanDiscoveryBuildsTheExpectedRequest(): void
    {
        $steps = $this->provider()->planDiscovery(new DiscoveryContext(1, 'x', ['spi_host' => 'SPI.Example.Test']));
        $this->assertSame('https://spi.example.test/radiodns/spi/3.1/SI.xml', $steps[0]->url);
    }

    public function testCapabilitiesAndBounds(): void
    {
        $provider = $this->provider();
        $this->assertSame('radioplayer-radiodns', $provider->code());
        $this->assertSame('Europe/London', $provider->capabilities()->timeZone);
        $this->assertTrue($provider->capabilities()->hasDiscovery);
        $this->assertSame(25 * 3600, $provider->dayBounds('2027-10-31')->seconds());
    }

    public function testHostNotInRegisterIsRefusedForDayAndDiscovery(): void
    {
        $provider = new RadioDnsProvider(['other.example.test']);
        try {
            $provider->planDay($this->mapping(), '2027-03-28');
            $this->fail('A host outside the register must be refused.');
        } catch (SpiHostNotRegistered $error) {
            $this->assertSame('host not in register: spi.example.test', $error->getMessage());
        }
        $this->expectException(SpiHostNotRegistered::class);
        $provider->planDiscovery(new DiscoveryContext(1, 'x', ['spi_host' => self::HOST]));
    }

    public function testAnEmptyRegisterRefusesEverything(): void
    {
        $this->expectException(SpiHostNotRegistered::class);
        (new RadioDnsProvider())->planDay($this->mapping(), '2027-03-28');
    }

    public function testMissingHostIsRefused(): void
    {
        $this->expectException(SpiHostNotRegistered::class);
        $this->provider()->planDay(new ChannelMapping(1, 'x', 'dab:ce1.ce15.c224.0', []), '2027-03-28');
    }

    /**
     * @return array<string,array{string}> Hosts that are not plain host names.
     */
    public static function oddHosts(): array
    {
        return [
            'port' => ['spi.example.test:8080'],
            'user info' => ['user@spi.example.test'],
            'path' => ['spi.example.test/x'],
            'ip literal' => ['127.0.0.1'],
            'single label' => ['localhost'],
            'backslash' => ['spi.example.test\\evil.test'],
            'newline' => ["spi.example.test\r\nX: y"],
        ];
    }

    #[DataProvider('oddHosts')]
    public function testOddHostsAreRefusedEvenIfListed(string $host): void
    {
        $provider = new RadioDnsProvider([$host]);
        $this->expectException(SpiHostNotRegistered::class);
        $provider->planDay(new ChannelMapping(1, 'x', 'dab:ce1.ce15.c224.0', ['spi_host' => $host]), '2027-03-28');
    }

    /**
     * @return array<string,array{string}> Channel references that are not bearers.
     */
    public static function oddRefs(): array
    {
        return [
            'dots up' => ['../../etc/passwd'],
            'query' => ['dab/ce1?x=1'],
            'single part' => ['dab'],
            'space' => ['dab/ce1 /x'],
        ];
    }

    #[DataProvider('oddRefs')]
    public function testOddChannelReferencesAreRefused(string $ref): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->provider()->planDay(new ChannelMapping(1, 'x', $ref, ['spi_host' => self::HOST]), '2027-03-28');
    }

    public function testBadDayIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->provider()->planDay($this->mapping(), '2027-02-30');
    }

    public function testClientIdIsNeverInAStepAndOnlyItsNameTravels(): void
    {
        $provider = new RadioDnsProvider([self::HOST]);
        $steps = array_merge(
            $provider->planDay($this->mapping(), '2027-03-28'),
            $provider->planDiscovery(new DiscoveryContext(1, 'x', ['spi_host' => self::HOST]))
        );
        foreach ($steps as $step) {
            $this->assertSame(['Authorization' => 'radioplayer-clientid'], $step->credentialHeaders);
            $this->assertSame([], $step->headers);
            // Nothing the adapter builds can hold the value: it never receives it. A redactor that knows the value
            // finds nothing to hide in the URL or the headers.
            $redactor = new Redactor([self::CLIENT_ID]);
            $this->assertSame($step->url, $redactor->text($step->url));
            $this->assertStringNotContainsString(self::CLIENT_ID, $step->url . json_encode($step->headers) . json_encode($step->credentialHeaders));
        }
    }

    public function testClientIdIsNeverInAnyExceptionMessage(): void
    {
        $provider = new RadioDnsProvider([self::HOST]);
        // Hostile and broken bodies that happen to contain the ID text.
        $bodies = [
            '<!DOCTYPE x [<!ENTITY a "' . self::CLIENT_ID . '">]><epg/>',
            '<epg><unclosed>' . self::CLIENT_ID,
            self::CLIENT_ID,
            "\0" . self::CLIENT_ID,
            str_repeat(self::CLIENT_ID, 1000),
        ];
        $small = new RadioDnsProvider([self::HOST], 'Europe/London', 4000);
        foreach ($bodies as $body) {
            foreach ([$provider, $small] as $adapter) {
                try {
                    $adapter->parseDay($this->mapping(), '2027-03-28', new FetchedBodies(['pi' => $body]));
                    $this->fail('A broken body must be refused.');
                } catch (ParsedDayInvalid $error) {
                    $this->assertStringNotContainsString(self::CLIENT_ID, $error->getMessage());
                    $this->assertStringNotContainsString('CLIENTID', $error->getMessage());
                }
            }
        }
        try {
            (new RadioDnsProvider([]))->planDay(
                new ChannelMapping(1, 'x', 'dab:ce1.ce15.c224.0', ['spi_host' => self::CLIENT_ID . '.example.test']),
                '2027-03-28'
            );
            $this->fail('An unregistered host must be refused.');
        } catch (SpiHostNotRegistered $error) {
            // The host is echoed only because it is a plain host name; the ID never is a credential here.
            $this->assertStringNotContainsString('Authorization', $error->getMessage());
        }
    }

    public function testDoctypeAndEntitiesAreRefused(): void
    {
        $provider = $this->provider();
        try {
            $provider->parseDay($this->mapping(), '2027-03-28', new FetchedBodies(['pi' => $this->fixture('doctype-attack.xml')]));
            $this->fail('A DOCTYPE must be refused.');
        } catch (ParsedDayInvalid $error) {
            $this->assertStringNotContainsString('hostname', $error->getMessage());
            $this->assertStringNotContainsString('file:', $error->getMessage());
        }
        $variants = [
            '<!doctype epg><epg/>',
            "<!DOCTYPE\nepg><epg/>",
            '<?xml version="1.0"?><!ENTITY a "b"><epg/>',
            '<?xml version="1.0"?><epg>&undefined;</epg>',
            '<?xml version="1.0"?><!DOCTYPE epg SYSTEM "http://127.0.0.1:1/x.dtd"><epg/>',
        ];
        foreach ($variants as $body) {
            try {
                SpiXml::load($body);
                $this->fail('Hostile XML must be refused: ' . $body);
            } catch (ParsedDayInvalid) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUtf16BodyHidingADoctypeIsRefused(): void
    {
        $body = mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE epg><epg/>', 'UTF-16LE', 'UTF-8');
        $this->expectException(ParsedDayInvalid::class);
        SpiXml::load($body);
    }

    public function testOversizeBodyIsRefused(): void
    {
        $body = $this->fixture('pi-2027-03-28.xml') . str_repeat(' ', 5000);
        $small = new RadioDnsProvider([self::HOST], 'Europe/London', 4000);
        $this->expectException(ParsedDayInvalid::class);
        $small->parseDay($this->mapping(), '2027-03-28', new FetchedBodies(['pi' => $body]));
    }

    public function testRobotPageAndNonScheduleXmlAreRefused(): void
    {
        $provider = $this->provider();
        foreach ([$this->fixture('robot-page.html'), '<?xml version="1.0"?><other/>'] as $body) {
            try {
                $provider->parseDay($this->mapping(), '2027-03-28', new FetchedBodies(['pi' => $body]));
                $this->fail('A non-schedule reply must be refused.');
            } catch (ParsedDayInvalid) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(ParsedDayInvalid::class);
        $provider->parseDiscovery(new FetchedBodies(['si' => $this->fixture('pi-empty.xml')]));
    }

    public function testBadProgrammesAreSkippedNotGuessed(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><epg xmlns="http://www.worlddab.org/schemas/spi/31"><schedule>'
            . '<programme id="a"><longName>No zone</longName><location><time time="2027-03-28T10:00:00" duration="PT1H"/></location></programme>'
            . '<programme id="b"><longName>Bad duration</longName><location><time time="2027-03-28T10:00:00Z" duration="PT"/></location></programme>'
            . '<programme id="c"><location><time time="2027-03-28T10:00:00Z" duration="PT1H"/></location></programme>'
            . '<programme id="d"><longName>Fake date</longName><location><time time="2027-02-30T10:00:00Z" duration="PT1H"/></location></programme>'
            . '<programme id="e"><longName>Good</longName><location><time time="2027-03-28T10:00:00Z" duration="PT1H"/></location></programme>'
            . '<programme id="f g"><longName>Spaced id</longName><location><time time="2027-03-28T12:00:00Z" duration="PT1H"/></location></programme>'
            . '</schedule></epg>';
        $parsed = $this->provider()->parseDay($this->mapping(), '2027-03-28', new FetchedBodies(['pi' => $xml]));
        $this->assertCount(2, $parsed->airings);
        $this->assertSame('e', $parsed->airings[0]->sourceItemRef);
        $this->assertNull($parsed->airings[1]->sourceItemRef);
    }

    public function testConstructorChecks(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RadioDnsProvider([], 'Nowhere/Land');
    }

    public function testSizeCapMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RadioDnsProvider([], 'Europe/London', 0);
    }
}
