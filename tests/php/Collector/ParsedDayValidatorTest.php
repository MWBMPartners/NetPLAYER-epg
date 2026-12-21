<?php
/**
 * Tests for the parsed-day checks, the removal guard, DayBounds, the registry and the value objects.
 *
 * Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Collector\ChannelMapping;
use NetPlayerEpg\Collector\DayBounds;
use NetPlayerEpg\Collector\DiscoveryContext;
use NetPlayerEpg\Collector\DiscoveryResult;
use NetPlayerEpg\Collector\FetchedBodies;
use NetPlayerEpg\Collector\FetchStep;
use NetPlayerEpg\Collector\IngestReport;
use NetPlayerEpg\Collector\NormalisedAiring;
use NetPlayerEpg\Collector\ParsedDay;
use NetPlayerEpg\Collector\ParsedDayInvalid;
use NetPlayerEpg\Collector\ParsedDayValidator;
use NetPlayerEpg\Collector\Provider;
use NetPlayerEpg\Collector\ProviderCapabilities;
use NetPlayerEpg\Collector\ProviderRegistry;
use NetPlayerEpg\Collector\RemovalHeld;
use NetPlayerEpg\Collector\UnknownProvider;
use NetPlayerEpg\Epg\FieldCatalog;
use NetPlayerEpg\Tests\Collector\Support\FakeGuideWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks every validation rule and the small types around them.
 */
final class ParsedDayValidatorTest extends TestCase
{
    /** A coverage start used by the tests (2027-01-05 00:00 UTC). */
    private const FROM = 1799107200;

    /** The validator under test. */
    private ParsedDayValidator $validator;

    /**
     * Builds a fresh validator.
     */
    protected function setUp(): void
    {
        $this->validator = new ParsedDayValidator(new FieldCatalog());
    }

    /**
     * @param list<NormalisedAiring> $airings The airings.
     * @return ParsedDay A one-day coverage from FROM.
     */
    private function day(array $airings): ParsedDay
    {
        return new ParsedDay(self::FROM, self::FROM + 86400, $airings);
    }

    /**
     * @param int                  $offset Start offset from FROM, seconds.
     * @param int                  $length Duration, seconds.
     * @param array<string,string> $fields Field values.
     * @param string|null          $ref    Source id.
     * @return NormalisedAiring One airing.
     */
    private function airing(int $offset, int $length, array $fields = [], ?string $ref = null): NormalisedAiring
    {
        return new NormalisedAiring(self::FROM + $offset, self::FROM + $offset + $length, $ref, $fields);
    }

    /**
     * A clean day passes, comes back sorted, and keeps its values.
     */
    public function testValidDayIsSorted(): void
    {
        $result = $this->validator->validate($this->day([
            $this->airing(3600, 3600, ['title' => 'Second'], 'crid://made.up/2'),
            $this->airing(0, 3600, ['title' => 'First', 'is_live' => '1']),
        ]));
        self::assertSame(self::FROM, $result->airings[0]->startAt);
        self::assertSame('First', $result->airings[0]->fields['title']);
        self::assertSame('crid://made.up/2', $result->airings[1]->sourceItemRef);
    }

    /**
     * An empty day is valid (an empty schedule is a real reply).
     */
    public function testEmptyDayIsValid(): void
    {
        self::assertSame([], $this->validator->validate($this->day([]))->airings);
    }

    /**
     * Rule: end must be after start.
     */
    public function testEndMustFollowStart(): void
    {
        $this->expectException(ParsedDayInvalid::class);
        $this->validator->validate($this->day([$this->airing(100, 0)]));
    }

    /**
     * Rule: an end before the start is refused too.
     */
    public function testEndBeforeStartRefused(): void
    {
        $this->expectException(ParsedDayInvalid::class);
        $this->validator->validate($this->day([new NormalisedAiring(self::FROM + 100, self::FROM + 50, null, [])]));
    }

    /**
     * Rule: 24 hours is allowed, one second more is not.
     */
    public function testDurationLimit(): void
    {
        $ok = $this->validator->validate($this->day([$this->airing(0, 86400)]));
        self::assertCount(1, $ok->airings);
        $this->expectException(ParsedDayInvalid::class);
        $this->validator->validate($this->day([$this->airing(0, 86401)]));
    }

    /**
     * @return array<string,array{int,bool}> Start offset => whether it is allowed.
     */
    public static function startProvider(): array
    {
        return [
            'six hours before coverage' => [-21600, true],
            'one second earlier' => [-21601, false],
            'inside' => [100, true],
            'six hours after the end, less one' => [86400 + 21599, true],
            'six hours after the end' => [86400 + 21600, false],
        ];
    }

    /**
     * Rule: start within coverage plus or minus six hours.
     *
     * @param int  $offset  Start offset from the coverage start.
     * @param bool $allowed Whether it should pass.
     */
    #[DataProvider('startProvider')]
    public function testStartSlack(int $offset, bool $allowed): void
    {
        if (!$allowed) {
            $this->expectException(ParsedDayInvalid::class);
        }
        $result = $this->validator->validate($this->day([$this->airing($offset, 60)]));
        self::assertCount(1, $result->airings);
    }

    /**
     * Rule: no overlaps, found whatever order the airings arrive in.
     */
    public function testOverlapRefused(): void
    {
        $this->expectException(ParsedDayInvalid::class);
        $this->validator->validate($this->day([$this->airing(1800, 3600), $this->airing(0, 3600)]));
    }

    /**
     * Rule: two airings with the same start overlap.
     */
    public function testSameStartRefused(): void
    {
        $this->expectException(ParsedDayInvalid::class);
        $this->validator->validate($this->day([$this->airing(0, 60), $this->airing(0, 120)]));
    }

    /**
     * Rule: airings that touch (end equals next start) are fine.
     */
    public function testTouchingAiringsAllowed(): void
    {
        $result = $this->validator->validate($this->day([$this->airing(0, 3600), $this->airing(3600, 3600)]));
        self::assertCount(2, $result->airings);
    }

    /**
     * Rule: field names must be in the catalogue.
     */
    public function testUnknownFieldRefused(): void
    {
        $this->expectException(ParsedDayInvalid::class);
        $this->validator->validate($this->day([$this->airing(0, 60, ['nonsense' => 'x'])]));
    }

    /**
     * Choice: the times travel on the airing, so `start` and `end` fields are refused.
     */
    public function testTimeFieldsRefused(): void
    {
        $this->expectException(ParsedDayInvalid::class);
        $this->validator->validate($this->day([$this->airing(0, 60, ['start' => '5'])]));
    }

    /**
     * Rule: values must pass the catalogue's type check (a bool must be 0 or 1).
     */
    public function testBadTypeRefused(): void
    {
        $this->expectException(ParsedDayInvalid::class);
        $this->validator->validate($this->day([$this->airing(0, 60, ['is_live' => 'yes'])]));
    }

    /**
     * Rule: JSON fields must hold JSON.
     */
    public function testBadJsonRefused(): void
    {
        $this->expectException(ParsedDayInvalid::class);
        $this->validator->validate($this->day([$this->airing(0, 60, ['categories' => '{oops'])]));
    }

    /**
     * Rule: a value longer than the field's limit is refused (title: 500 characters), counted in characters.
     */
    public function testLengthLimit(): void
    {
        $ok = $this->validator->validate($this->day([$this->airing(0, 60, ['title' => str_repeat('é', 500)])]));
        self::assertCount(1, $ok->airings);
        $this->expectException(ParsedDayInvalid::class);
        $this->validator->validate($this->day([$this->airing(0, 60, ['title' => str_repeat('é', 501)])]));
    }

    /**
     * Rule: invalid UTF-8 is refused, never silently repaired.
     */
    public function testInvalidUtf8Refused(): void
    {
        $this->expectException(ParsedDayInvalid::class);
        $this->validator->validate($this->day([$this->airing(0, 60, ['title' => "bad \xC3\x28 bytes"])]));
    }

    /**
     * Rule: control characters are stripped; long text keeps tab, line feed and carriage return.
     */
    public function testControlCharactersStripped(): void
    {
        $result = $this->validator->validate($this->day([$this->airing(0, 60, [
            'title' => "A\x00B\x07C\nD\x7F",
            'description' => "Line1\r\n\tLine2\x1B",
        ])]));
        self::assertSame('ABCD', $result->airings[0]->fields['title']);
        self::assertSame("Line1\r\n\tLine2", $result->airings[0]->fields['description']);
    }

    /**
     * A key field that is empty after cleaning is refused by the catalogue.
     */
    public function testKeyEmptyAfterCleaningRefused(): void
    {
        $this->expectException(ParsedDayInvalid::class);
        $this->validator->validate($this->day([$this->airing(0, 60, ['language' => "\x01"])]));
    }

    /**
     * @return array<string,array{string}> Source ids that must be refused.
     */
    public static function badRefProvider(): array
    {
        return ['empty' => [''], 'space' => ['a b'], 'non-ASCII' => ['crid://é'], 'newline' => ["a\nb"], 'too long' => [str_repeat('a', 256)]];
    }

    /**
     * Choice: a source id is 1 to 255 printable ASCII characters (the column is ASCII).
     *
     * @param string $ref The id.
     */
    #[DataProvider('badRefProvider')]
    public function testBadSourceRefRefused(string $ref): void
    {
        $this->expectException(ParsedDayInvalid::class);
        $this->validator->validate($this->day([$this->airing(0, 60, [], $ref)]));
    }

    /**
     * Choice: a 255-character source id is the longest allowed.
     */
    public function testLongestSourceRefAllowed(): void
    {
        $result = $this->validator->validate($this->day([$this->airing(0, 60, [], str_repeat('a', 255))]));
        self::assertCount(1, $result->airings);
    }

    /**
     * Choice: coverage must be a real span.
     */
    public function testBadCoverageRefused(): void
    {
        $this->expectException(ParsedDayInvalid::class);
        $this->validator->validate(new ParsedDay(self::FROM, self::FROM, []));
    }

    /**
     * Choice: a day holding more than 5000 airings is refused.
     */
    public function testTooManyAiringsRefused(): void
    {
        $airings = []; // 5001 one-second airings
        for ($i = 0; $i <= ParsedDayValidator::MAX_AIRINGS; $i++) {
            $airings[] = $this->airing($i * 2, 1);
        }
        $this->expectException(ParsedDayInvalid::class);
        $this->validator->validate($this->day($airings));
    }

    /**
     * @return array<string,array{int,int,int,bool}> existing, incoming, percent, whether it is held.
     */
    public static function guardProvider(): array
    {
        return [
            'nothing before' => [0, 0, 50, false],
            'same' => [10, 10, 50, false],
            'exactly half kept' => [10, 5, 50, false],
            'one under half' => [10, 4, 50, true],
            'all gone' => [10, 0, 50, true],
            'odd count, half is 2.5' => [5, 2, 50, true],
            'odd count, three kept' => [5, 3, 50, false],
            'grew' => [10, 30, 50, false],
            'zero percent allows no loss' => [10, 9, 0, true],
            'zero percent keeps all' => [10, 10, 0, false],
            'hundred percent allows all' => [10, 0, 100, false],
        ];
    }

    /**
     * Removal guard: held when fewer than N x (1 - percent / 100) remain.
     *
     * @param int  $existing Airings already stored.
     * @param int  $incoming Airings in the new list.
     * @param int  $percent  Percent that may be removed.
     * @param bool $held     Whether the guard should fire.
     */
    #[DataProvider('guardProvider')]
    public function testRemovalGuard(int $existing, int $incoming, int $percent, bool $held): void
    {
        if ($held) {
            $this->expectException(RemovalHeld::class);
        }
        $this->validator->assertRemovalAllowed($existing, $incoming, $percent);
        self::assertFalse($held);
    }

    /**
     * Removal guard: out-of-range numbers are a programming error.
     */
    public function testRemovalGuardRange(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->validator->assertRemovalAllowed(1, 1, 101);
    }

    /**
     * @return array<string,array{string,int}> Local day and its length in hours.
     */
    public static function boundsProvider(): array
    {
        return [
            'normal winter day' => ['2027-01-05', 24],
            'spring forward' => ['2027-03-28', 23],
            'fall back' => ['2027-10-31', 25],
            'day after spring forward' => ['2027-03-29', 24],
            'day before fall back' => ['2027-10-30', 24],
        ];
    }

    /**
     * dayBounds gives 23 and 25 hours on the UK clock-change days.
     *
     * @param string $day   Local day.
     * @param int    $hours Expected length in hours.
     */
    #[DataProvider('boundsProvider')]
    public function testDayBoundsLength(string $day, int $hours): void
    {
        $bounds = DayBounds::forLocalDay($day, 'Europe/London');
        self::assertSame($hours * 3600, $bounds->seconds());
    }

    /**
     * The clock-change days start and end at the right UTC instants.
     */
    public function testDayBoundsInstants(): void
    {
        // 2027-03-28: GMT midnight (00:00Z) to BST midnight (2027-03-28 23:00Z).
        $spring = DayBounds::forLocalDay('2027-03-28', 'Europe/London');
        self::assertSame('2027-03-28T00:00:00+00:00', gmdate('c', $spring->startAt));
        self::assertSame('2027-03-28T23:00:00+00:00', gmdate('c', $spring->endAt));
        // 2027-10-31: BST midnight (2027-10-30 23:00Z) to GMT midnight (2027-10-31 24:00Z = 11-01 00:00Z).
        $fall = DayBounds::forLocalDay('2027-10-31', 'Europe/London');
        self::assertSame('2027-10-30T23:00:00+00:00', gmdate('c', $fall->startAt));
        self::assertSame('2027-11-01T00:00:00+00:00', gmdate('c', $fall->endAt));
    }

    /**
     * @return array<string,array{string,string}> Bad day, zone.
     */
    public static function badBoundsProvider(): array
    {
        return [
            'not a date' => ['tomorrow', 'Europe/London'],
            'rolls over' => ['2027-02-30', 'Europe/London'],
            'no padding' => ['2027-1-5', 'Europe/London'],
            'unknown zone' => ['2027-01-05', 'Mars/Base'],
        ];
    }

    /**
     * dayBounds refuses bad days and zones.
     *
     * @param string $day  The day.
     * @param string $zone The zone.
     */
    #[DataProvider('badBoundsProvider')]
    public function testDayBoundsRefusals(string $day, string $zone): void
    {
        $this->expectException(InvalidArgumentException::class);
        DayBounds::forLocalDay($day, $zone);
    }

    /**
     * A span must end after it starts.
     */
    public function testDayBoundsOrder(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DayBounds(10, 10);
    }

    /**
     * The registry finds providers by code, sorts codes and refuses duplicates, bad codes and unknown lookups.
     */
    public function testRegistry(): void
    {
        $registry = new ProviderRegistry([$this->provider('beta-source'), $this->provider('alpha-source')]);
        self::assertTrue($registry->has('alpha-source'));
        self::assertFalse($registry->has('nope'));
        self::assertSame(['alpha-source', 'beta-source'], $registry->codes());
        self::assertSame('beta-source', $registry->get('beta-source')->code());
        try {
            $registry->get('nope');
            self::fail('Expected UnknownProvider.');
        } catch (UnknownProvider $e) {
            self::assertStringNotContainsString('nope', $e->getMessage());
        }
    }

    /**
     * Two providers with one code are refused.
     */
    public function testRegistryDuplicate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ProviderRegistry([$this->provider('same'), $this->provider('same')]);
    }

    /**
     * A badly formed code is refused.
     */
    public function testRegistryBadCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ProviderRegistry([$this->provider('Bad Code')]);
    }

    /**
     * The fake writer records calls, and its report counts the airings.
     */
    public function testFakeGuideWriter(): void
    {
        $writer = new FakeGuideWriter();
        $day = $this->day([$this->airing(0, 60), $this->airing(60, 60)]);
        $report = $writer->ingestDay(3, 4, $day, 9, 1000);
        self::assertSame(2, $report->inserted);
        self::assertSame(2, $report->seen());
        self::assertSame(9, $report->snapshotId);
        self::assertSame(3, $writer->calls[0]['sourceId']);
        self::assertSame($day, $writer->calls[0]['day']);
    }

    /**
     * Report counts cannot be negative.
     */
    public function testIngestReportNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new IngestReport(-1, 0, 0, 0);
    }

    /**
     * Capabilities refuse an unknown zone and negative reach.
     */
    public function testCapabilitiesChecks(): void
    {
        $ok = new ProviderCapabilities('Europe/London', 7, 1, ['application/xml'], true);
        self::assertSame(7, $ok->maxDaysAhead);
        $this->expectException(InvalidArgumentException::class);
        new ProviderCapabilities('Nowhere/Land', 7, 1, [], false);
    }

    /**
     * Negative reach is refused.
     */
    public function testCapabilitiesNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ProviderCapabilities('UTC', -1, 0, [], false);
    }

    /**
     * Fetch steps refuse a bad name and a non-positive cap.
     */
    public function testFetchStepChecks(): void
    {
        $step = new FetchStep('day.1', 'https://example.test/x', [], ['Authorization' => 'client-id'], ['application/xml'], 100);
        self::assertSame('client-id', $step->credentialHeaders['Authorization']);
    }

    /**
     * A step name with a space is refused.
     */
    public function testFetchStepBadName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FetchStep('bad name', 'https://example.test/x');
    }

    /**
     * A zero size cap is refused.
     */
    public function testFetchStepBadCap(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FetchStep('ok', 'https://example.test/x', [], [], [], 0);
    }

    /**
     * Fetched bodies are found by step name, and a missing one is an error.
     */
    public function testFetchedBodies(): void
    {
        $bodies = new FetchedBodies(['a' => 'one', 'b' => 'two']);
        self::assertTrue($bodies->has('a'));
        self::assertSame('two', $bodies->get('b'));
        self::assertSame(['a', 'b'], $bodies->names());
        $this->expectException(InvalidArgumentException::class);
        $bodies->get('c');
    }

    /**
     * @param string $code The code to report.
     * @return Provider A minimal adapter.
     */
    private function provider(string $code): Provider
    {
        return new class ($code) implements Provider {
            /**
             * @param string $code Provider code.
             */
            public function __construct(private readonly string $code)
            {
            }

            public function code(): string
            {
                return $this->code;
            }

            public function parserVersion(): string
            {
                return '2026.12.1';
            }

            public function capabilities(): ProviderCapabilities
            {
                return new ProviderCapabilities('Europe/London', 7, 0, [], false);
            }

            public function dayBounds(string $targetDay): DayBounds
            {
                return DayBounds::forLocalDay($targetDay, 'Europe/London');
            }

            public function planDay(ChannelMapping $map, string $targetDay): array
            {
                return [];
            }

            public function parseDay(ChannelMapping $map, string $targetDay, FetchedBodies $bodies): ParsedDay
            {
                return new ParsedDay(0, 1, []);
            }

            public function planDiscovery(DiscoveryContext $ctx): array
            {
                return [];
            }

            public function parseDiscovery(FetchedBodies $bodies): DiscoveryResult
            {
                return new DiscoveryResult([]);
            }
        };
    }
}
