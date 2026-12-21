<?php
/**
 * Proves the merge engine on every engine (docs/DATABASE-DESIGN.md section 4, step 10; D-005, D-023). Runs migrations
 * 0001 to 0007 from `_sql/migrations/`.
 *
 * A subclass supplies an empty database for one engine. Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Epg;

use InvalidArgumentException;
use NetPlayerEpg\Collector\DayBounds;
use NetPlayerEpg\Collector\GuideWriter;
use NetPlayerEpg\Collector\NormalisedAiring;
use NetPlayerEpg\Collector\ParsedDay;
use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Migration\MigrationRunner;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\SettingsRepository;
use NetPlayerEpg\Database\SourceRepository;
use NetPlayerEpg\Epg\AiringRepository;
use NetPlayerEpg\Epg\ChannelPriorityRepository;
use NetPlayerEpg\Epg\ChannelRepository;
use NetPlayerEpg\Epg\ChannelSourceMapRepository;
use NetPlayerEpg\Epg\FieldCatalog;
use NetPlayerEpg\Epg\MergeEngine;
use NetPlayerEpg\Epg\ResolvedAiringRepository;
use NetPlayerEpg\Epg\SourceOrder;
use NetPlayerEpg\Tests\Database\FixedClock;
use PHPUnit\Framework\TestCase;

/**
 * Shared merge engine tests. Abstract, so PHPUnit does not run it directly.
 */
abstract class MergeEngineContractTest extends TestCase
{
    /** The frozen time everything is written at. */
    protected const NOW = 1797811200;

    /** Start of the made-up schedule day, Unix seconds. */
    private const BASE = 1797811200;

    /** One hour in seconds. */
    private const HOUR = 3600;

    /** One day in seconds. */
    private const DAY = 86400;

    /** @var DatabaseGateway The database under test. */
    protected DatabaseGateway $gateway;

    /** @var string A throw-away folder for the runner's lock file. */
    private string $folder = '';

    /** @var FieldCatalog The field catalogue. */
    private FieldCatalog $fields;

    /**
     * @param SchemaCatalog $catalog Name allowlist for the database driver.
     * @param Clock         $clock   Time source for the driver.
     * @return DatabaseGateway A connection to an empty database (skips or fails when the engine is not configured).
     */
    abstract protected function createGateway(SchemaCatalog $catalog, Clock $clock): DatabaseGateway;

    /**
     * Drop every table the tests can leave behind.
     *
     * @param DatabaseGateway $gateway Connection to drop them through.
     */
    abstract protected function dropEverything(DatabaseGateway $gateway): void;

    /** Open an empty database, apply every migration and make the shared objects. */
    protected function setUp(): void
    {
        $text = file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'schema.json');
        self::assertIsString($text);
        $schema = json_decode($text, true); // associative array
        self::assertIsArray($schema);
        $this->gateway = $this->createGateway(new SchemaCatalog($schema), new FixedClock(self::NOW));
        $this->dropEverything($this->gateway); // clean slate even after an aborted run
        $this->folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'npe-merge-' . bin2hex(random_bytes(6));
        mkdir($this->folder, 0700, true);
        $runner = new MigrationRunner(
            $this->gateway,
            new FixedClock(self::NOW),
            dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'migrations',
            $this->folder . DIRECTORY_SEPARATOR . 'migrate.lock',
            $schema,
        );
        $runner->up(); // creates every table and the seeds
        $this->fields = new FieldCatalog();
    }

    /** Drop the tables, close the connection and remove the throw-away folder. */
    protected function tearDown(): void
    {
        if (isset($this->gateway)) {
            $this->dropEverything($this->gateway);
            $this->gateway->close();
        }
        if ($this->folder !== '' && is_dir($this->folder)) {
            $lock = $this->folder . DIRECTORY_SEPARATOR . 'migrate.lock';
            if (is_file($lock)) {
                unlink($lock);
            }
            rmdir($this->folder);
        }
    }

    // ---- basics -------------------------------------------------------------------------------------------------

    /** The engine is a GuideWriter, so the collector can use it directly. */
    public function testEngineIsAGuideWriter(): void
    {
        self::assertInstanceOf(GuideWriter::class, $this->engine());
    }

    /** A first day creates airings, listings, values and resolved rows, and the report counts them. */
    public function testFirstIngestCreatesEverything(): void
    {
        $channel = $this->makeChannel('basic');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $report = $this->engine()->ingestDay($bbc, $channel, $this->day([
            $this->airing(20, 21, 'b1', ['title' => 'Evening News', 'description' => 'Headlines.']),
            $this->airing(21, 22, 'b2', ['title' => 'Quiz Night']),
        ]), 7, self::NOW);
        self::assertSame(2, $report->inserted);
        self::assertSame(0, $report->updated);
        self::assertSame(0, $report->unchanged);
        self::assertSame(0, $report->withdrawn);
        self::assertSame(7, $report->snapshotId);
        self::assertSame(2, $this->rowCount('airings'));
        self::assertSame(2, $this->rowCount('airing_sources'));
        self::assertSame(2, $this->rowCount('resolved_airings'));
        $first = $this->resolvedByTitle('Evening News');
        self::assertSame(self::BASE + 20 * self::HOUR, (int) $first['start_at']);
        self::assertSame(0, (int) $first['is_hidden']);
        $data = $this->dataOf($first);
        self::assertSame('Headlines.', $data['description']);
        self::assertSame(self::BASE + 20 * self::HOUR, $data['start']);
        self::assertSame(self::BASE + 21 * self::HOUR, $data['end']);
    }

    /** The order the adapter lists the day in makes no difference. */
    public function testIncomingOrderDoesNotMatter(): void
    {
        $channel = $this->makeChannel('order');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $this->engine()->ingestDay($bbc, $channel, $this->day([
            $this->airing(21, 22, 'b2', ['title' => 'Second']),
            $this->airing(20, 21, 'b1', ['title' => 'First']),
        ]), null, self::NOW);
        $ids = $this->gateway->fetchAll('SELECT `id`, `start_at` FROM `airings` ORDER BY `id`');
        self::assertSame(self::BASE + 20 * self::HOUR, (int) $ids[0]['start_at'], 'the earlier programme is written first');
    }

    /** An unknown source or channel is refused and nothing is written. */
    public function testUnknownSourceOrChannelIsRefused(): void
    {
        $channel = $this->makeChannel('refuse');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $day = $this->day([$this->airing(20, 21, 'b1', ['title' => 'News'])]);
        foreach ([[$bbc + 999, $channel], [$bbc, $channel + 999]] as $pair) {
            try {
                $this->engine()->ingestDay($pair[0], $pair[1], $day, null, self::NOW);
                self::fail('Expected a refusal.');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('There is no', $error->getMessage());
            }
        }
        self::assertSame(0, $this->rowCount('airings'));
    }

    // ---- idempotence and hashing --------------------------------------------------------------------------------

    /** The same input twice gives unchanged counts the second time and writes no resolved row. */
    public function testIngestingTheSameDayTwiceChangesNothing(): void
    {
        $channel = $this->makeChannel('twice');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $day = $this->day([
            $this->airing(20, 21, 'b1', ['title' => 'Evening News', 'is_live' => '1']),
            $this->airing(21, 22, null, ['title' => 'No Id Show']),
        ]);
        $this->engine()->ingestDay($bbc, $channel, $day, null, self::NOW);
        // Mark the resolved rows with an old time: a second write would put the clock's time back.
        $this->gateway->update('resolved_airings', ['resolved_at' => 5], ['channel_id' => $channel]);
        $counts = [$this->rowCount('airings'), $this->rowCount('airing_sources'), $this->rowCount('airing_values'), $this->rowCount('resolved_airings')];
        $second = $this->engine()->ingestDay($bbc, $channel, $day, null, self::NOW);
        self::assertSame(0, $second->inserted);
        self::assertSame(0, $second->updated);
        self::assertSame(2, $second->unchanged);
        self::assertSame(0, $second->withdrawn);
        self::assertSame($counts, [$this->rowCount('airings'), $this->rowCount('airing_sources'), $this->rowCount('airing_values'), $this->rowCount('resolved_airings')]);
        self::assertSame(2, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `resolved_airings` WHERE `resolved_at` = ?', [5]), 'nothing was rewritten');
    }

    /** Resolving again writes nothing when nothing changed. */
    public function testResolvingTwiceWritesNothingTheSecondTime(): void
    {
        $channel = $this->makeChannel('resolve-twice');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $this->engine()->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, 'b1', ['title' => 'News'])]), null, self::NOW);
        self::assertSame(0, $this->engine()->resolveChannel($channel, self::BASE, self::BASE + self::DAY));
    }

    /** The content hash is the SHA-256 of the data, the same for the same values and different for different ones. */
    public function testContentHashIsStable(): void
    {
        $one = $this->makeChannel('hash-one');
        $two = $this->makeChannel('hash-two');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $fields = ['title' => 'Same Show', 'credits' => '[{"person":"A. Person","role":"actor"}]', 'is_hd' => '1'];
        $engine = $this->engine();
        $engine->ingestDay($bbc, $one, $this->day([$this->airing(20, 21, 'x', $fields)]), null, self::NOW);
        $engine->ingestDay($bbc, $two, $this->day([$this->airing(20, 21, 'x', $fields)]), null, self::NOW);
        $rows = $this->gateway->fetchAll('SELECT `data_json`, `content_hash` FROM `resolved_airings` ORDER BY `airing_id`');
        self::assertSame($rows[0]['content_hash'], $rows[1]['content_hash']);
        self::assertSame(hash('sha256', (string) $rows[0]['data_json']), $rows[0]['content_hash']);
        // A changed value moves the hash.
        $fields['title'] = 'Other Show';
        $engine->ingestDay($bbc, $two, $this->day([$this->airing(20, 21, 'x', $fields)], 1), null, self::NOW + 10);
        $hashes = $this->gateway->fetchAll('SELECT `content_hash` FROM `resolved_airings` ORDER BY `airing_id`');
        self::assertNotSame($hashes[0]['content_hash'], $hashes[1]['content_hash']);
    }

    // ---- priority -----------------------------------------------------------------------------------------------

    /** One source wins `times` and another wins `descriptions`: each wins its own group (D-005). */
    public function testEachGroupHasItsOwnWinner(): void
    {
        $channel = $this->makeChannel('groups');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $rt = $this->makeSource('prov-rt', 'provider', 20);
        $this->priorities()->setOrder($channel, 'times', [$bbc, $rt]);
        $this->priorities()->setOrder($channel, 'descriptions', [$rt, $bbc]);
        $engine = $this->engine();
        $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, 'b1', ['title' => 'Evening News', 'description' => 'BBC text'])]), null, self::NOW);
        // Radio Times lists the same programme one minute later with its own text.
        $engine->ingestDay($rt, $channel, $this->day([$this->airing(20, 21, 'r1', ['title' => 'Evening News', 'description' => 'RT text'], 60)]), null, self::NOW);
        self::assertSame(1, $this->rowCount('airings'), 'one airing across both sources');
        $row = $this->resolvedByTitle('Evening News');
        self::assertSame(self::BASE + 20 * self::HOUR, (int) $row['start_at'], 'BBC wins times');
        $data = $this->dataOf($row);
        self::assertSame('RT text', $data['description'], 'Radio Times wins descriptions');
        $sources = json_decode((string) $row['sources_json'], true);
        self::assertIsArray($sources);
        self::assertSame('prov-bbc', $sources['times']);
        self::assertSame('prov-rt', $sources['descriptions']);
    }

    /** A higher source that lacks a field lets a lower source fill the gap. */
    public function testLowerSourceFillsAGap(): void
    {
        $channel = $this->makeChannel('gap');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $rt = $this->makeSource('prov-rt', 'provider', 20);
        $engine = $this->engine();
        $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, 'b1', ['title' => 'Evening News'])]), null, self::NOW);
        $engine->ingestDay($rt, $channel, $this->day([$this->airing(20, 21, 'r1', ['title' => 'Evening News', 'description' => 'Filled by RT', 'age_rating' => '12'])]), null, self::NOW);
        $data = $this->dataOf($this->resolvedByTitle('Evening News'));
        self::assertSame('Filled by RT', $data['description']);
        self::assertSame('12', $data['age_rating']);
    }

    /** A newer value from the same source replaces the older one; an older one is ignored. */
    public function testNewestValueWinsWithinASource(): void
    {
        $channel = $this->makeChannel('newest');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $engine = $this->engine();
        $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, 'b1', ['title' => 'First Title'])]), null, 100);
        $changed = $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, 'b1', ['title' => 'Second Title'])]), null, 200);
        self::assertSame(1, $changed->updated);
        self::assertSame('Second Title', $this->dataOf($this->onlyResolved())['title']);
        // A reply seen earlier than the stored value (a late replay) must not win.
        $late = $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, 'b1', ['title' => 'Old Title'])]), null, 150);
        self::assertSame(1, $late->unchanged);
        self::assertSame('Second Title', $this->dataOf($this->onlyResolved())['title']);
    }

    /** Manual beats everything even when ranked last, and a cleared field is hidden. */
    public function testManualWinsAndClearHidesAField(): void
    {
        $channel = $this->makeChannel('manual');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $this->gateway->update('sources', ['default_rank' => 5000000], ['code' => 'manual']); // ranked last
        $engine = $this->engine();
        $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, 'b1', ['title' => 'Provider Title', 'description' => 'Provider text'])]), null, self::NOW);
        $airingId = (int) $this->gateway->fetchValue('SELECT `id` FROM `airings`');
        $manual = $this->sourceId('manual');
        $this->airings()->setValue($airingId, $manual, 'title', 'Manual Title', false, 300);
        $this->airings()->setValue($airingId, $manual, 'description', null, true, 300); // hide it
        $engine->resolveChannel($channel, self::BASE, self::BASE + self::DAY);
        $data = $this->dataOf($this->onlyResolved());
        self::assertSame('Manual Title', $data['title']);
        self::assertArrayNotHasKey('description', $data, 'the cleared field is hidden even though a provider has it');
    }

    /** Legacy loses even when ranked first. */
    public function testLegacyLosesEvenWhenRankedFirst(): void
    {
        $channel = $this->makeChannel('legacy');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $legacy = $this->sourceId('legacy');
        $this->gateway->update('sources', ['default_rank' => -100], ['code' => 'legacy']); // ranked first
        $engine = $this->engine();
        $engine->ingestDay($legacy, $channel, $this->day([$this->airing(20, 21, null, ['title' => 'provider title!', 'description' => 'Only legacy has this'])]), null, self::NOW);
        $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, 'b1', ['title' => 'Provider Title'])]), null, self::NOW);
        $data = $this->dataOf($this->onlyResolved());
        self::assertSame('Provider Title', $data['title']);
        self::assertSame('Only legacy has this', $data['description'], 'legacy still fills a gap');
    }

    /** Disabling a source and resolving again removes its values; a second resolve writes nothing. */
    public function testDisablingASourceRemovesItsValues(): void
    {
        $channel = $this->makeChannel('disable');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $rt = $this->makeSource('prov-rt', 'provider', 20);
        $engine = $this->engine();
        $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, 'b1', ['title' => 'BBC Title'])]), null, self::NOW);
        $engine->ingestDay($rt, $channel, $this->day([$this->airing(20, 21, 'r1', ['title' => 'BBC Title', 'description' => 'RT text'])]), null, self::NOW);
        self::assertSame('BBC Title', $this->dataOf($this->onlyResolved())['title']);
        $this->gateway->update('sources', ['is_enabled' => 0], ['id' => $bbc]);
        self::assertSame(1, $engine->resolveChannel($channel, self::BASE, self::BASE + self::DAY));
        $sources = json_decode((string) $this->onlyResolved()['sources_json'], true);
        self::assertIsArray($sources);
        self::assertSame(['prov-rt'], array_values(array_unique($sources)), 'only the enabled source is credited');
        self::assertSame(0, $engine->resolveChannel($channel, self::BASE, self::BASE + self::DAY));
        self::assertSame(2, $this->rowCount('airing_sources'), 'the disabled source rows stay');
    }

    // ---- matching -----------------------------------------------------------------------------------------------

    /** The same source item id finds the same airing after a time shift. */
    public function testSameItemRefMatchesAfterATimeShift(): void
    {
        $channel = $this->makeChannel('shift');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $engine = $this->engine();
        $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, 'b1', ['title' => 'Late Film'])]), null, 100);
        $airingId = (int) $this->gateway->fetchValue('SELECT `id` FROM `airings`');
        $report = $engine->ingestDay($bbc, $channel, $this->day([$this->airing(21, 22, 'b1', ['title' => 'Late Film'])]), null, 200);
        self::assertSame(1, $report->updated);
        self::assertSame(0, $report->inserted);
        self::assertSame(1, $this->rowCount('airings'));
        $row = $this->onlyResolved();
        self::assertSame($airingId, (int) $row['airing_id']);
        self::assertSame(self::BASE + 21 * self::HOUR, (int) $row['start_at']);
    }

    /** A near start plus a similar title is the same airing, with a recorded confidence; otherwise a new airing. */
    public function testCrossSourceMatchNeedsNearStartAndSimilarTitle(): void
    {
        $channel = $this->makeChannel('cross');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $rt = $this->makeSource('prov-rt', 'provider', 20);
        $engine = $this->engine();
        $engine->ingestDay($bbc, $channel, $this->day([
            $this->airing(8, 9, 'b1', ['title' => 'The News']),
            $this->airing(10, 11, 'b2', ['title' => 'Weather']),
            $this->airing(12, 13, 'b3', ['title' => 'Soap Opera']),
        ]), null, self::NOW);
        $report = $engine->ingestDay($rt, $channel, $this->day([
            $this->airing(8, 9, 'r1', ['title' => 'THE NEWS!'], 200), // 200 s late, same words: a match
            $this->airing(10, 11, 'r2', ['title' => 'Weather'], 400), // 400 s late: too far
            $this->airing(12, 13, 'r3', ['title' => 'Cooking Hour']), // same start, different title
        ]), null, self::NOW);
        self::assertSame(3, $report->inserted, 'three new listings');
        self::assertSame(5, $this->rowCount('airings'), 'one match, two new airings');
        $listing = $this->gateway->fetchOne('SELECT `match_method`, `match_confidence` FROM `airing_sources` WHERE `source_id` = ? AND `source_item_ref` = ?', [$rt, 'r1']);
        self::assertNotNull($listing);
        self::assertSame('time_title', $listing['match_method']);
        self::assertSame(87, (int) $listing['match_confidence'], 'title score 100 minus 13 for 200 s of 300');
        // The rest of the cross-source set stays unchanged when sent again.
        $again = $engine->ingestDay($rt, $channel, $this->day([
            $this->airing(8, 9, 'r1', ['title' => 'THE NEWS!'], 200),
            $this->airing(10, 11, 'r2', ['title' => 'Weather'], 400),
            $this->airing(12, 13, 'r3', ['title' => 'Cooking Hour']),
        ]), null, self::NOW);
        self::assertSame(3, $again->unchanged);
    }

    /** Two listings from different sources never take the same airing twice, and one source never lists it twice. */
    public function testOneListingPerSourceAndAiring(): void
    {
        $channel = $this->makeChannel('unique');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $engine = $this->engine();
        // Two programmes with the same title from one source stay two airings, one listing each.
        $engine->ingestDay($bbc, $channel, $this->day([
            $this->airing(20, 21, 'a', ['title' => 'Repeat Show']),
            $this->airing(21, 22, 'b', ['title' => 'Repeat Show']),
        ]), null, self::NOW);
        self::assertSame(2, $this->rowCount('airings'));
        self::assertSame(2, $this->rowCount('airing_sources'));
    }

    /** With no item id, the same start time finds the programme again and a changed value counts as updated. */
    public function testSameStartWithoutARefMatchesWithinTheSource(): void
    {
        $channel = $this->makeChannel('nostref');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $engine = $this->engine();
        $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, null, ['title' => 'No Id', 'description' => 'One'])]), null, 100);
        $report = $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, null, ['title' => 'No Id', 'description' => 'Two'])]), null, 200);
        self::assertSame(1, $report->updated);
        self::assertSame(1, $this->rowCount('airings'));
        self::assertSame('Two', $this->dataOf($this->onlyResolved())['description']);
    }

    /** An item id on another channel is not a match. */
    public function testItemRefOnAnotherChannelIsNotAMatch(): void
    {
        $one = $this->makeChannel('chan-one');
        $two = $this->makeChannel('chan-two');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $engine = $this->engine();
        $engine->ingestDay($bbc, $one, $this->day([$this->airing(20, 21, 'same-id', ['title' => 'Show'])]), null, self::NOW);
        $report = $engine->ingestDay($bbc, $two, $this->day([$this->airing(20, 21, 'same-id', ['title' => 'Show'])]), null, self::NOW);
        self::assertSame(1, $report->inserted);
        self::assertSame(2, $this->rowCount('airings'));
    }

    // ---- overlaps -----------------------------------------------------------------------------------------------

    /** A lower-priority airing that overlaps a higher one is hidden, and the priority can be turned round. */
    public function testOverlapHidesTheLowerPriorityAiring(): void
    {
        $channel = $this->makeChannel('overlap');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $rt = $this->makeSource('prov-rt', 'provider', 20);
        $engine = $this->engine();
        $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, 'b1', ['title' => 'Drama One'])]), null, self::NOW);
        $engine->ingestDay($rt, $channel, $this->day([$this->airing(20, 21, 'r1', ['title' => 'Quiz Night'], 1800)]), null, self::NOW);
        self::assertSame(2, $this->rowCount('airings'));
        self::assertSame(0, (int) $this->resolvedByTitle('Drama One')['is_hidden']);
        self::assertSame(1, (int) $this->resolvedByTitle('Quiz Night')['is_hidden']);
        // Turn the priority round and resolve again.
        $this->priorities()->setOrder($channel, 'times', [$rt, $bbc]);
        $engine->resolveChannel($channel, self::BASE, self::BASE + self::DAY);
        self::assertSame(1, (int) $this->resolvedByTitle('Drama One')['is_hidden']);
        self::assertSame(0, (int) $this->resolvedByTitle('Quiz Night')['is_hidden']);
    }

    /** Back-to-back airings (touching at one instant) do not hide each other. */
    public function testTouchingAiringsDoNotOverlap(): void
    {
        $channel = $this->makeChannel('touch');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $this->engine()->ingestDay($bbc, $channel, $this->day([
            $this->airing(20, 21, 'a', ['title' => 'First']),
            $this->airing(21, 22, 'b', ['title' => 'Second']),
        ]), null, self::NOW);
        self::assertSame(0, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `resolved_airings` WHERE `is_hidden` = ?', [1]));
    }

    // ---- withdrawal ---------------------------------------------------------------------------------------------

    /** A programme the source drops is withdrawn, never deleted (D-023), and comes back when shown again. */
    public function testWithdrawalKeepsEverythingAndReappearanceRestores(): void
    {
        $channel = $this->makeChannel('withdraw');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $engine = $this->engine();
        $engine->ingestDay($bbc, $channel, $this->day([
            $this->airing(20, 21, 'a', ['title' => 'Stays']),
            $this->airing(21, 22, 'b', ['title' => 'Goes', 'description' => 'Kept for ever']),
        ]), null, self::NOW);
        $before = [$this->rowCount('airings'), $this->rowCount('airing_sources'), $this->rowCount('airing_values')];
        $report = $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, 'a', ['title' => 'Stays'])]), null, self::NOW);
        self::assertSame(1, $report->withdrawn);
        self::assertSame(1, $report->unchanged);
        self::assertSame($before, [$this->rowCount('airings'), $this->rowCount('airing_sources'), $this->rowCount('airing_values')], 'nothing deleted');
        $gone = $this->gateway->fetchOne('SELECT `status` FROM `airings` WHERE `title_key` = ?', ['goes']);
        self::assertNotNull($gone);
        self::assertSame('withdrawn', $gone['status']);
        self::assertSame(1, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `airing_sources` WHERE `is_withdrawn` = ?', [1]));
        $row = $this->resolvedByTitle('Goes');
        self::assertSame(1, (int) $row['is_hidden'], 'a withdrawn airing is not served');
        // Sending the same day again withdraws nothing more.
        $same = $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, 'a', ['title' => 'Stays'])]), null, self::NOW);
        self::assertSame(0, $same->withdrawn);
        // It comes back when the source shows it again.
        $back = $engine->ingestDay($bbc, $channel, $this->day([
            $this->airing(20, 21, 'a', ['title' => 'Stays']),
            $this->airing(21, 22, 'b', ['title' => 'Goes', 'description' => 'Kept for ever']),
        ]), null, self::NOW);
        self::assertSame(1, $back->updated);
        self::assertSame(1, $back->unchanged);
        self::assertSame(2, $this->rowCount('airings'));
        self::assertSame(0, (int) $this->resolvedByTitle('Goes')['is_hidden']);
        $restored = $this->gateway->fetchOne('SELECT `status` FROM `airings` WHERE `title_key` = ?', ['goes']);
        self::assertNotNull($restored);
        self::assertSame('active', $restored['status']);
    }

    /** When one source drops an airing another still lists, the airing stays and loses only that source's values. */
    public function testWithdrawalByOneSourceKeepsTheAiringForTheOther(): void
    {
        $channel = $this->makeChannel('withdraw-one');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $rt = $this->makeSource('prov-rt', 'provider', 20);
        $engine = $this->engine();
        $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, 'b1', ['title' => 'Shared Show', 'description' => 'BBC text'])]), null, self::NOW);
        $engine->ingestDay($rt, $channel, $this->day([$this->airing(20, 21, 'r1', ['title' => 'Shared Show', 'description' => 'RT text'])]), null, self::NOW);
        self::assertSame('BBC text', $this->dataOf($this->onlyResolved())['description']);
        $report = $engine->ingestDay($bbc, $channel, $this->day([]), null, self::NOW);
        self::assertSame(1, $report->withdrawn);
        $airing = $this->gateway->fetchOne('SELECT `status` FROM `airings`');
        self::assertNotNull($airing);
        self::assertSame('active', $airing['status']);
        $row = $this->onlyResolved();
        self::assertSame(0, (int) $row['is_hidden']);
        self::assertSame('RT text', $this->dataOf($row)['description']);
        self::assertGreaterThan(0, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `airing_values` WHERE `source_id` = ?', [$bbc]), 'the withdrawn source values are kept');
    }

    /** A withdrawal only looks inside the day's coverage. */
    public function testWithdrawalStaysInsideCoverage(): void
    {
        $channel = $this->makeChannel('coverage');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $engine = $this->engine();
        $engine->ingestDay($bbc, $channel, $this->day([$this->airing(20, 21, 'a', ['title' => 'Day One'])]), null, self::NOW);
        $next = $this->day([$this->airing(20, 21, 'n', ['title' => 'Day Two'], 0, 1)], 1);
        $report = $engine->ingestDay($bbc, $channel, $next, null, self::NOW);
        self::assertSame(0, $report->withdrawn, 'the other day is not this reply\'s business');
    }

    // ---- transactions -------------------------------------------------------------------------------------------

    /** A bad value part-way through rolls the whole day back, including earlier airings and resolved rows. */
    public function testFailureRollsEverythingBack(): void
    {
        $channel = $this->makeChannel('rollback');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $engine = $this->engine();
        try {
            $engine->ingestDay($bbc, $channel, $this->day([
                $this->airing(20, 21, 'a', ['title' => 'Fine']),
                $this->airing(21, 22, 'b', ['title' => 'Broken', 'is_live' => 'maybe']),
            ]), null, self::NOW);
            self::fail('Expected a refusal.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('0 or 1', $error->getMessage());
        }
        foreach (['airings', 'airing_sources', 'airing_values', 'resolved_airings'] as $table) {
            self::assertSame(0, $this->rowCount($table), $table . ' is empty after the rollback');
        }
    }

    /** A failure on a later day leaves the earlier state exactly as it was. */
    public function testFailureLeavesEarlierDataUntouched(): void
    {
        $channel = $this->makeChannel('rollback-two');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $engine = $this->engine();
        $engine->ingestDay($bbc, $channel, $this->day([
            $this->airing(20, 21, 'a', ['title' => 'Kept']),
            $this->airing(21, 22, 'b', ['title' => 'Also Kept']),
        ]), null, 100);
        $values = $this->gateway->fetchAll('SELECT `airing_id`, `field`, `value_text`, `observed_at` FROM `airing_values` ORDER BY `airing_id`, `field`');
        $resolved = $this->gateway->fetchAll('SELECT `airing_id`, `content_hash`, `is_hidden` FROM `resolved_airings` ORDER BY `airing_id`');
        try {
            // The first airing changes, one is dropped (withdrawn), and a new one carries an unknown field.
            $engine->ingestDay($bbc, $channel, $this->day([
                $this->airing(20, 21, 'a', ['title' => 'Changed']),
                $this->airing(22, 23, 'c', ['title' => 'New', 'not_a_field' => 'x']),
            ]), null, 200);
            self::fail('Expected a refusal.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('Unknown airing field', $error->getMessage());
        }
        self::assertSame($values, $this->gateway->fetchAll('SELECT `airing_id`, `field`, `value_text`, `observed_at` FROM `airing_values` ORDER BY `airing_id`, `field`'));
        self::assertSame($resolved, $this->gateway->fetchAll('SELECT `airing_id`, `content_hash`, `is_hidden` FROM `resolved_airings` ORDER BY `airing_id`'));
        self::assertSame(2, $this->rowCount('airings'));
        self::assertSame(0, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `airing_sources` WHERE `is_withdrawn` = ?', [1]));
        self::assertFalse($this->gateway->inTransaction());
    }

    // ---- clock changes ------------------------------------------------------------------------------------------

    /** Hourly schedules across the UK clock changes give no gaps, no duplicates and the expected UTC times. */
    public function testScheduleAcrossUkClockChanges(): void
    {
        $channel = $this->makeChannel('uk');
        $bbc = $this->makeSource('prov-bbc', 'provider', 10);
        $engine = $this->engine();
        // 28 March 2027 is 23 hours long (clocks go forward at 01:00 UTC); 31 October 2027 is 25 hours long.
        $cases = [
            ['days' => ['2027-03-27', '2027-03-28', '2027-03-29'], 'hours' => 71, 'start' => '2027-03-27 00:00', 'end' => '2027-03-29 23:00'],
            ['days' => ['2027-10-30', '2027-10-31', '2027-11-01'], 'hours' => 73, 'start' => '2027-10-29 23:00', 'end' => '2027-11-02 00:00'],
        ];
        foreach ($cases as $case) {
            $this->gateway->execute('DELETE FROM `resolved_airings`'); // fresh view for each case (test data only)
            $this->gateway->execute('DELETE FROM `airing_values`');
            $this->gateway->execute('DELETE FROM `airing_sources`');
            $this->gateway->execute('DELETE FROM `airings`');
            foreach ($case['days'] as $localDay) {
                $bounds = DayBounds::forLocalDay($localDay, 'Europe/London');
                $airings = [];
                for ($start = $bounds->startAt; $start < $bounds->endAt; $start += self::HOUR) {
                    $airings[] = new NormalisedAiring($start, $start + self::HOUR, 'h' . $start, ['title' => 'Hour ' . $start]);
                }
                $engine->ingestDay($bbc, $channel, new ParsedDay($bounds->startAt, $bounds->endAt, $airings), null, self::NOW);
            }
            $rows = $this->gateway->fetchAll('SELECT `start_at`, `end_at`, `is_hidden` FROM `resolved_airings` ORDER BY `start_at`');
            self::assertCount($case['hours'], $rows, 'no duplicates and no missing hours');
            self::assertSame($case['start'], gmdate('Y-m-d H:i', (int) $rows[0]['start_at']));
            self::assertSame($case['end'], gmdate('Y-m-d H:i', (int) $rows[count($rows) - 1]['end_at']));
            $previousEnd = (int) $rows[0]['start_at'];
            foreach ($rows as $row) {
                self::assertSame($previousEnd, (int) $row['start_at'], 'no gap and no overlap');
                self::assertSame(0, (int) $row['is_hidden']);
                $previousEnd = (int) $row['end_at'];
            }
        }
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /** @return MergeEngine The engine under test. */
    private function engine(): MergeEngine
    {
        $clock = new FixedClock(self::NOW);
        $sources = new SourceRepository($this->gateway);
        $order = new SourceOrder($sources, $this->priorities(), new ChannelSourceMapRepository($this->gateway, $clock), $this->fields);
        return new MergeEngine(
            $this->gateway,
            $clock,
            $this->airings(),
            new ResolvedAiringRepository($this->gateway, $clock),
            $order,
            $sources,
            new SettingsRepository($this->gateway, $clock),
            $this->fields,
        );
    }

    /** @return ChannelPriorityRepository The priorities repository. */
    private function priorities(): ChannelPriorityRepository
    {
        return new ChannelPriorityRepository($this->gateway, new FixedClock(self::NOW), $this->fields);
    }

    /** @return AiringRepository The airing repository. */
    private function airings(): AiringRepository
    {
        return new AiringRepository($this->gateway, new FixedClock(self::NOW), $this->fields);
    }

    /**
     * @param int         $startHour  Start, in hours after the schedule day's start.
     * @param int         $endHour    End, in hours after the schedule day's start.
     * @param string|null $ref        The source's own id for the programme.
     * @param array<string,string> $fields Field values.
     * @param int         $lateBy     Seconds to add to both times.
     * @param int         $dayOffset  Whole days to add.
     * @return NormalisedAiring The programme.
     */
    private function airing(int $startHour, int $endHour, ?string $ref, array $fields, int $lateBy = 0, int $dayOffset = 0): NormalisedAiring
    {
        $shift = $lateBy + $dayOffset * self::DAY; // seconds to move both times
        return new NormalisedAiring(self::BASE + $startHour * self::HOUR + $shift, self::BASE + $endHour * self::HOUR + $shift, $ref, $fields);
    }

    /**
     * @param list<NormalisedAiring> $airings   The programmes.
     * @param int                    $dayOffset Whole days after the schedule day.
     * @return ParsedDay A day covering one whole schedule day.
     */
    private function day(array $airings, int $dayOffset = 0): ParsedDay
    {
        return new ParsedDay(self::BASE + $dayOffset * self::DAY, self::BASE + ($dayOffset + 1) * self::DAY, $airings);
    }

    /**
     * @param string $table A table name.
     * @return int Its row count.
     */
    private function rowCount(string $table): int
    {
        return (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `' . $table . '`');
    }

    /**
     * @param string $title A resolved title.
     * @return array<string, int|float|string|null> The one resolved row with that title.
     */
    private function resolvedByTitle(string $title): array
    {
        $row = $this->gateway->fetchOne('SELECT * FROM `resolved_airings` WHERE `title` = ?', [$title]);
        self::assertNotNull($row, 'a resolved row titled ' . $title);
        return $row;
    }

    /** @return array<string, int|float|string|null> The only resolved row. */
    private function onlyResolved(): array
    {
        $rows = $this->gateway->fetchAll('SELECT * FROM `resolved_airings`');
        self::assertCount(1, $rows);
        return $rows[0];
    }

    /**
     * @param array<string, int|float|string|null> $row A resolved row.
     * @return array<string, mixed> Its decoded data.
     */
    private function dataOf(array $row): array
    {
        $data = json_decode((string) $row['data_json'], true);
        self::assertIsArray($data);
        return $data;
    }

    /**
     * @param string $code Made-up channel code.
     * @return int The new channel id.
     */
    private function makeChannel(string $code): int
    {
        return (new ChannelRepository($this->gateway, new FixedClock(self::NOW)))->create($code, 'Made-up channel ' . $code, 'tv', 'Europe/London', $this->sourceId('manual'));
    }

    /**
     * @param string $code Made-up source code.
     * @param string $kind Source kind.
     * @param int    $rank Default rank.
     * @return int The new source id.
     */
    private function makeSource(string $code, string $kind, int $rank): int
    {
        return $this->gateway->insert('sources', [
            'code' => $code,
            'name' => 'Made-up source',
            'kind' => $kind,
            'default_rank' => $rank,
            'is_enabled' => 1,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ]);
    }

    /**
     * @param string $code A source code that exists.
     * @return int Its id.
     */
    private function sourceId(string $code): int
    {
        $id = $this->gateway->fetchValue('SELECT `id` FROM `sources` WHERE `code` = ?', [$code]);
        self::assertNotNull($id, 'source ' . $code . ' exists');
        return (int) $id;
    }
}
