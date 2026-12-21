<?php
/**
 * Proves the channel, priority, airing and resolved-airing repositories and the source-order rule, on every
 * engine (docs/DATABASE-DESIGN.md section 4, step 9). Runs migrations 0001 to 0007 from `_sql/migrations/`.
 *
 * A subclass supplies an empty database for one engine. Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Epg;

use InvalidArgumentException;
use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Migration\MigrationRunner;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\SourceRepository;
use NetPlayerEpg\Epg\AiringRepository;
use NetPlayerEpg\Epg\ChannelPriorityRepository;
use NetPlayerEpg\Epg\ChannelRepository;
use NetPlayerEpg\Epg\ChannelSourceMapRepository;
use NetPlayerEpg\Epg\FieldCatalog;
use NetPlayerEpg\Epg\ResolvedAiringRepository;
use NetPlayerEpg\Epg\SourceOrder;
use NetPlayerEpg\Tests\Database\FixedClock;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Shared repository tests. Abstract, so PHPUnit does not run it directly.
 */
abstract class EpgContractTest extends TestCase
{
    /** The frozen time everything is written at. */
    protected const NOW = 1797811200;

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
        $this->folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'npe-epg-' . bin2hex(random_bytes(6));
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

    // ---- source order -------------------------------------------------------------------------------------------

    /** With no priority rows and no channel ranks, default ranks decide; manual is first and legacy last. */
    public function testDefaultRankOrderWithManualFirstAndLegacyLast(): void
    {
        $channel = $this->makeChannel('ord-default');
        $b = $this->makeSource('prov-b', 'provider', 20);
        $a = $this->makeSource('prov-a', 'provider', 10);
        $this->makeSource('prov-off', 'provider', 1, false); // disabled: never listed
        self::assertSame(
            [$this->sourceId('manual'), $a, $b, $this->sourceId('legacy')],
            $this->order()->orderFor($channel, 'titles'),
        );
    }

    /** Manual stays first and legacy last even when their ranks say otherwise. */
    public function testManualAndLegacyIgnoreTheirRanks(): void
    {
        $channel = $this->makeChannel('ord-fixed');
        $a = $this->makeSource('prov-a', 'provider', 10);
        $this->gateway->update('sources', ['default_rank' => 5000000], ['code' => 'manual']); // manual ranked last
        $this->gateway->update('sources', ['default_rank' => -100], ['code' => 'legacy']); // legacy ranked first
        self::assertSame(
            [$this->sourceId('manual'), $a, $this->sourceId('legacy')],
            $this->order()->orderFor($channel, 'times'),
        );
        // Even a priority row that puts legacy and manual in odd places cannot move them.
        $this->priorities()->setOrder($channel, 'times', [$this->sourceId('legacy'), $a, $this->sourceId('manual')]);
        self::assertSame(
            [$this->sourceId('manual'), $a, $this->sourceId('legacy')],
            $this->order()->orderFor($channel, 'times'),
        );
    }

    /** A channel's own rank beats the source's default rank. */
    public function testChannelRankBeatsDefaultRank(): void
    {
        $channel = $this->makeChannel('ord-chanrank');
        $a = $this->makeSource('prov-a', 'provider', 10);
        $b = $this->makeSource('prov-b', 'provider', 20);
        $c = $this->makeSource('prov-c', 'provider', 30);
        $maps = new ChannelSourceMapRepository($this->gateway, new FixedClock(self::NOW));
        $maps->set($channel, $c, 'c-ref', null, 1, true); // c is ranked best on this channel
        $maps->set($channel, $a, 'a-ref', null, null, true); // no channel rank: default 10 applies
        self::assertSame(
            [$this->sourceId('manual'), $c, $a, $b, $this->sourceId('legacy')],
            $this->order()->orderFor($channel, 'descriptions'),
        );
        // On another channel the default ranks apply.
        $other = $this->makeChannel('ord-chanrank-two');
        self::assertSame(
            [$this->sourceId('manual'), $a, $b, $c, $this->sourceId('legacy')],
            $this->order()->orderFor($other, 'descriptions'),
        );
    }

    /** A group's own priority rows beat the channel rank, and apply to that group only. */
    public function testGroupPriorityBeatsChannelRank(): void
    {
        $channel = $this->makeChannel('ord-group');
        $a = $this->makeSource('prov-a', 'provider', 10);
        $b = $this->makeSource('prov-b', 'provider', 20);
        $c = $this->makeSource('prov-c', 'provider', 30);
        $maps = new ChannelSourceMapRepository($this->gateway, new FixedClock(self::NOW));
        $maps->set($channel, $a, 'a-ref', null, 1, true); // channel rank would put a first
        $this->priorities()->setOrder($channel, 'descriptions', [$c, $b]); // this group wants c then b
        $manual = $this->sourceId('manual');
        $legacy = $this->sourceId('legacy');
        // Listed sources first in their order; the unlisted one (a) follows, by channel rank.
        self::assertSame([$manual, $c, $b, $a, $legacy], $this->order()->orderFor($channel, 'descriptions'));
        // Another group has no rows: the channel rank applies (a, then b, then c).
        self::assertSame([$manual, $a, $b, $c, $legacy], $this->order()->orderFor($channel, 'times'));
    }

    /** The `*` rows apply to every group that has no rows of its own, and a group's rows beat `*`. */
    public function testStarRowsFallBack(): void
    {
        $channel = $this->makeChannel('ord-star');
        $a = $this->makeSource('prov-a', 'provider', 10);
        $b = $this->makeSource('prov-b', 'provider', 20);
        $manual = $this->sourceId('manual');
        $legacy = $this->sourceId('legacy');
        $this->priorities()->setOrder($channel, '*', [$b, $a]);
        self::assertSame([$manual, $b, $a, $legacy], $this->order()->orderFor($channel, 'titles'), '`*` applies');
        $this->priorities()->setOrder($channel, 'titles', [$a, $b]);
        self::assertSame([$manual, $a, $b, $legacy], $this->order()->orderFor($channel, 'titles'), 'the group beats `*`');
        self::assertSame([$manual, $b, $a, $legacy], $this->order()->orderFor($channel, 'times'), 'other groups still use `*`');
    }

    /** A disabled source is left out, even when a priority row names it. */
    public function testDisabledSourceExcluded(): void
    {
        $channel = $this->makeChannel('ord-disabled');
        $a = $this->makeSource('prov-a', 'provider', 10);
        $b = $this->makeSource('prov-b', 'provider', 20);
        $this->priorities()->setOrder($channel, 'titles', [$b, $a]);
        $this->gateway->update('sources', ['is_enabled' => 0], ['id' => $b]);
        self::assertSame([$this->sourceId('manual'), $a, $this->sourceId('legacy')], $this->order()->orderFor($channel, 'titles'));
    }

    /** Equal ranks go to the lower source id. */
    public function testTieGoesToLowerId(): void
    {
        $channel = $this->makeChannel('ord-tie');
        $first = $this->makeSource('prov-first', 'provider', 10);
        $second = $this->makeSource('prov-second', 'provider', 10);
        self::assertLessThan($second, $first);
        self::assertSame([$this->sourceId('manual'), $first, $second, $this->sourceId('legacy')], $this->order()->orderFor($channel, 'ratings'));
        // A tie made by channel ranks is broken the same way.
        $maps = new ChannelSourceMapRepository($this->gateway, new FixedClock(self::NOW));
        $maps->set($channel, $second, 'second-ref', null, 7, true);
        $maps->set($channel, $first, 'first-ref', null, 7, true);
        self::assertSame([$this->sourceId('manual'), $first, $second, $this->sourceId('legacy')], $this->order()->orderFor($channel, 'ratings'));
    }

    /** An unknown group is refused by the source order and by the priority repository. */
    public function testUnknownGroupRefused(): void
    {
        $channel = $this->makeChannel('ord-badgroup');
        try {
            $this->order()->orderFor($channel, 'nonsense');
            self::fail('Unknown group accepted by SourceOrder.');
        } catch (InvalidArgumentException) {
            // expected
        }
        $this->expectException(InvalidArgumentException::class);
        $this->priorities()->setOrder($channel, 'nonsense', []);
    }

    /** setOrder replaces the stored order exactly, and an empty list clears it. */
    public function testSetOrderReplacesAndClears(): void
    {
        $channel = $this->makeChannel('prio-set');
        $a = $this->makeSource('prov-a', 'provider', 10);
        $b = $this->makeSource('prov-b', 'provider', 20);
        $c = $this->makeSource('prov-c', 'provider', 30);
        $repository = $this->priorities();
        $repository->setOrder($channel, 'titles', [$a, $b, $c]);
        self::assertSame([['source_id' => $a, 'rank' => 0], ['source_id' => $b, 'rank' => 1], ['source_id' => $c, 'rank' => 2]], $repository->readOrder($channel, 'titles'));
        $repository->setOrder($channel, 'titles', [$c, $a]);
        self::assertSame([['source_id' => $c, 'rank' => 0], ['source_id' => $a, 'rank' => 1]], $repository->readOrder($channel, 'titles'), 'b is gone');
        $repository->setOrder($channel, 'titles', []);
        self::assertSame([], $repository->readOrder($channel, 'titles'));
        try {
            $repository->setOrder($channel, 'titles', [$a, $a]);
            self::fail('A repeated source was accepted.');
        } catch (InvalidArgumentException) {
            // expected
        }
    }

    // ---- channels -----------------------------------------------------------------------------------------------

    /** Create, find, update, retire and list active by kind. */
    public function testChannelLifecycle(): void
    {
        $channels = $this->channels();
        $origin = $this->sourceId('manual');
        $id = $channels->create('made-up.one', 'Made-up One', 'tv', 'Europe/London', $origin, ['short_name' => 'MU1', 'branding_json' => ['colour' => '#112233']]);
        $radio = $channels->create('made-up.radio', 'Made-up Radio', 'radio', 'Europe/London', $origin);
        $found = $channels->findByCode('made-up.one');
        self::assertNotNull($found);
        self::assertSame($id, $found['id']);
        self::assertSame('active', $found['status']);
        self::assertSame(self::NOW, $found['created_at']);
        self::assertSame('MU1', $found['short_name']);
        self::assertSame('{"colour":"#112233"}', $found['branding_json']);
        self::assertSame($id, $channels->findById($id)['id'] ?? null);
        self::assertNull($channels->findByCode('not-there'));
        self::assertSame(1, $channels->update($id, ['name' => 'Made-up One HD', 'tagline' => 'A made-up tagline']));
        self::assertSame('Made-up One HD', $channels->findById($id)['name'] ?? null);
        self::assertSame([$id], array_column($channels->listActiveByKind('tv'), 'id'));
        self::assertSame([$radio], array_column($channels->listActiveByKind('radio'), 'id'));
        self::assertSame(1, $channels->retire($id));
        $retired = $channels->findById($id);
        self::assertSame('retired', $retired['status'] ?? null);
        self::assertSame(self::NOW, $retired['retired_at'] ?? null);
        self::assertSame([], $channels->listActiveByKind('tv'), 'a retired channel is not listed');
        self::assertNotNull($channels->findById($id), 'but the row stays');
    }

    /** Bad channel input is refused: codes, kinds, whitespace in keys, unknown or empty changes. */
    public function testChannelInputRefused(): void
    {
        $channels = $this->channels();
        $origin = $this->sourceId('manual');
        $bad = [
            ['BAD', 'tv', 'Europe/London'], ['bad code', 'tv', 'Europe/London'], ['bad ', 'tv', 'Europe/London'],
            ['good-code', 'film', 'Europe/London'], ['good-code', 'tv', 'Europe/London '], ['good-code', 'tv', "Europe/\tLondon"],
        ];
        foreach ($bad as [$code, $kind, $zone]) {
            try {
                $channels->create($code, 'Name', $kind, $zone, $origin);
                self::fail('Bad channel input accepted: ' . $code . '/' . $kind . '/' . $zone);
            } catch (InvalidArgumentException) {
                // expected
            }
        }
        $id = $channels->create('good-code', 'Name', 'tv', 'Europe/London', $origin);
        foreach ([[], ['code' => 'other'], ['status' => 'retired'], ['country' => 'G '], ['name' => '']] as $changes) {
            try {
                $channels->update($id, $changes);
                self::fail('Bad channel change accepted.');
            } catch (InvalidArgumentException) {
                // expected
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $channels->findByCode('has space ');
    }

    /** A mapping is created, replaced for the same channel and source, and found by the source's own id. */
    public function testChannelSourceMap(): void
    {
        $channel = $this->makeChannel('map-one');
        $a = $this->makeSource('prov-a', 'provider', 10);
        $maps = new ChannelSourceMapRepository($this->gateway, new FixedClock(self::NOW));
        $maps->set($channel, $a, 'ref-1', 'Made-up name', 5, true, ['k' => 'v'], 1234);
        $row = $maps->find($channel, $a);
        self::assertNotNull($row);
        self::assertSame('ref-1', $row['source_channel_ref']);
        self::assertSame(5, $row['rank']);
        self::assertSame('{"k":"v"}', $row['options_json']);
        $maps->set($channel, $a, 'ref-2', null, null, false);
        self::assertCount(1, $maps->listForChannel($channel), 'one row per channel and source');
        $changed = $maps->findBySourceRef($a, 'ref-2');
        self::assertNotNull($changed);
        self::assertSame(0, $changed['is_enabled']);
        self::assertNull($changed['rank']);
        self::assertNull($maps->findBySourceRef($a, 'ref-1'));
        foreach (['ref-3 ', " ref-3", "ref\n3"] as $badRef) {
            try {
                $maps->set($channel, $a, $badRef, null, null, true);
                self::fail('A bad reference was accepted.');
            } catch (InvalidArgumentException) {
                // expected
            }
        }
    }

    // ---- airings ------------------------------------------------------------------------------------------------

    /** A time-range query returns exactly the airings that overlap the range, and nothing else. */
    public function testRangeQueryReturnsExactlyOverlappingAirings(): void
    {
        $channel = $this->makeChannel('rng-one');
        $other = $this->makeChannel('rng-two');
        $airings = $this->airings();
        $base = 1800000000;
        $before = $airings->create($channel, $base, $base + 100, 'before'); // ends exactly at the range start: no overlap
        $starts = $airings->create($channel, $base + 50, $base + 150, 'straddle start'); // overlaps the start
        $inside = $airings->create($channel, $base + 120, $base + 180, 'inside'); // inside the range
        $ends = $airings->create($channel, $base + 190, $base + 300, 'straddle end'); // overlaps the end
        $after = $airings->create($channel, $base + 200, $base + 400, 'after'); // starts exactly at the range end: no overlap
        $wide = $airings->create($channel, $base - 500, $base + 900, 'wide'); // contains the range
        $airings->create($other, $base + 120, $base + 180, 'other channel'); // wrong channel
        $found = $airings->findByChannelAndRange($channel, $base + 100, $base + 200);
        self::assertSame([$wide, $starts, $inside, $ends], array_column($found, 'id'));
        self::assertNotContains($before, array_column($found, 'id'));
        self::assertNotContains($after, array_column($found, 'id'));
        // Withdrawn airings are hidden unless asked for, and the row stays either way.
        self::assertSame(1, $airings->markWithdrawn($inside));
        self::assertSame([$wide, $starts, $ends], array_column($airings->findByChannelAndRange($channel, $base + 100, $base + 200), 'id'));
        self::assertSame([$wide, $starts, $inside, $ends], array_column($airings->findByChannelAndRange($channel, $base + 100, $base + 200, true), 'id'));
        self::assertSame('withdrawn', $airings->findById($inside)['status'] ?? null);
    }

    /** Bad airing times and values are refused. */
    public function testAiringInputRefused(): void
    {
        $channel = $this->makeChannel('air-bad');
        $airings = $this->airings();
        foreach ([[100, 100], [100, 50], [-5, 10]] as [$start, $end]) {
            try {
                $airings->create($channel, $start, $end, 'x');
                self::fail('A bad time range was accepted.');
            } catch (InvalidArgumentException) {
                // expected
            }
        }
        try {
            $airings->findByChannelAndRange($channel, 10, 10);
            self::fail('An empty query range was accepted.');
        } catch (InvalidArgumentException) {
            // expected
        }
        $id = $airings->create($channel, 100, 200, 'x');
        $source = $this->makeSource('prov-a', 'provider', 10);
        $badSources = [['ref-1 ', 'ref', 50], ["\tref", 'ref', 50], ['ref', 'nonsense', 50], ['ref', 'ref', 101], ['ref', 'ref', -1]];
        foreach ($badSources as [$ref, $method, $confidence]) {
            try {
                $airings->upsertSource($id, $source, $ref, 100, 200, $confidence, $method, false);
                self::fail('A bad source listing was accepted.');
            } catch (InvalidArgumentException) {
                // expected
            }
        }
    }

    /** A source listing is created once per airing and source; first-seen is kept, last-seen moves. */
    public function testAiringSourceUpsertKeepsFirstSeen(): void
    {
        $channel = $this->makeChannel('air-src');
        $source = $this->makeSource('prov-a', 'provider', 10);
        $id = $this->airings()->create($channel, 100, 200, 'x');
        $early = new AiringRepository($this->gateway, new FixedClock(self::NOW + 10), $this->fields);
        $late = new AiringRepository($this->gateway, new FixedClock(self::NOW + 99), $this->fields);
        $early->upsertSource($id, $source, 'item-1', 100, 200, 90, 'ref', false);
        $late->upsertSource($id, $source, 'item-1', 110, 210, 95, 'time_title', false);
        $rows = $late->listSources($id);
        self::assertCount(1, $rows);
        self::assertSame(self::NOW + 10, $rows[0]['first_seen_at']);
        self::assertSame(self::NOW + 99, $rows[0]['last_seen_at']);
        self::assertSame(110, $rows[0]['start_at']);
        self::assertSame(95, $rows[0]['match_confidence']);
        self::assertSame([$id], array_column($late->findSourcesByItemRef($source, 'item-1'), 'airing_id'));
        self::assertSame(1, $late->markSourceWithdrawn($id, $source));
        self::assertSame(1, $late->listSources($id)[0]['is_withdrawn']);
    }

    /** The newest value from the same source replaces the older one; an older value does not replace a newer one. */
    public function testNewestValueFromSameSourceWins(): void
    {
        $channel = $this->makeChannel('val-one');
        $a = $this->makeSource('prov-a', 'provider', 10);
        $b = $this->makeSource('prov-b', 'provider', 20);
        $airings = $this->airings();
        $id = $airings->create($channel, 100, 200, 'x');
        self::assertTrue($airings->setValue($id, $a, 'title', 'Old title', false, 1000));
        self::assertTrue($airings->setValue($id, $a, 'title', 'New title', false, 2000), 'a newer value replaces');
        self::assertFalse($airings->setValue($id, $a, 'title', 'Stale title', false, 1500), 'an older value is ignored');
        self::assertTrue($airings->setValue($id, $b, 'title', 'Other source title', false, 500), 'another source keeps its own value');
        $values = $airings->listValues($id);
        self::assertCount(2, $values, 'one row per airing, source and field');
        self::assertSame('New title', $values[0]['value_text']);
        self::assertSame(2000, $values[0]['observed_at']);
        self::assertSame('Other source title', $values[1]['value_text']);
        // Equal times replace: the later call wins.
        self::assertTrue($airings->setValue($id, $a, 'title', 'Same-time title', false, 2000));
        self::assertSame('Same-time title', $airings->listValues($id)[0]['value_text']);
    }

    /** Values are checked: unknown field, wrong type, too long; only manual may clear a field. */
    public function testValueInputRefused(): void
    {
        $channel = $this->makeChannel('val-bad');
        $a = $this->makeSource('prov-a', 'provider', 10);
        $airings = $this->airings();
        $id = $airings->create($channel, 100, 200, 'x');
        $bad = [['nonsense', 'x'], ['title', str_repeat('x', 501)], ['is_live', 'yes'], ['season_number', '1.5'], ['credits', 'not json']];
        foreach ($bad as [$field, $value]) {
            try {
                $airings->setValue($id, $a, $field, $value, false, 1);
                self::fail('A bad value was accepted for ' . $field . '.');
            } catch (InvalidArgumentException) {
                // expected
            }
        }
        try {
            $airings->setValue($id, $a, 'title', null, true, 1);
            self::fail('A non-manual source cleared a field.');
        } catch (InvalidArgumentException) {
            // expected
        }
        self::assertTrue($airings->setValue($id, $this->sourceId('manual'), 'title', null, true, 1), 'manual may clear a field');
        self::assertSame(1, $airings->listValues($id)[0]['is_cleared']);
    }

    /** Airings, their sources and values, and resolved rows have no delete method of any kind (D-023). */
    public function testNoDeleteMethodsExist(): void
    {
        $classes = [AiringRepository::class, ResolvedAiringRepository::class];
        foreach ($classes as $class) {
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                self::assertDoesNotMatchRegularExpression(
                    '/delete|remove|purge|drop|truncate|erase|destroy|prune|expire|clean/i',
                    $method->getName(),
                    $class . '::' . $method->getName() . ' looks like a delete method',
                );
            }
        }
        // No repository may send DELETE for the four protected tables: check the source text of the two classes.
        foreach ($classes as $class) {
            $file = (new ReflectionClass($class))->getFileName();
            self::assertIsString($file);
            $code = file_get_contents($file);
            self::assertIsString($code);
            self::assertDoesNotMatchRegularExpression('/->delete\(|DELETE\s+FROM/i', $code, $class . ' must never delete rows');
        }
        // The other repositories must not reach those tables with a delete either.
        foreach ([ChannelRepository::class, ChannelSourceMapRepository::class, ChannelPriorityRepository::class, SourceOrder::class] as $class) {
            $file = (new ReflectionClass($class))->getFileName();
            self::assertIsString($file);
            $code = file_get_contents($file);
            self::assertIsString($code);
            self::assertDoesNotMatchRegularExpression("/delete\(\s*'(airings|airing_sources|airing_values|resolved_airings)'/", $code);
        }
    }

    // ---- resolved airings ---------------------------------------------------------------------------------------

    /** A resolved row is created, then replaced by the same airing id; hidden rows are excluded unless asked for. */
    public function testResolvedUpsertAndHiddenExcludedByDefault(): void
    {
        $channel = $this->makeChannel('res-one');
        $airings = $this->airings();
        $resolved = new ResolvedAiringRepository($this->gateway, new FixedClock(self::NOW + 5));
        $base = 1800000000;
        $one = $airings->create($channel, $base, $base + 100, 'one');
        $two = $airings->create($channel, $base + 100, $base + 200, 'two');
        $three = $airings->create($channel, $base + 150, $base + 250, 'three');
        $hash = hash('sha256', '{"title":"One"}');
        $resolved->upsert($one, $channel, $base, $base + 100, 'One', false, '{"title":"One"}', '{"titles":"made-up"}', $hash);
        $resolved->upsert($two, $channel, $base + 100, $base + 200, 'Two', false, '{"title":"Two"}', '{}', hash('sha256', '{"title":"Two"}'));
        $resolved->upsert($three, $channel, $base + 150, $base + 250, 'Three', true, '{"title":"Three"}', '{}', hash('sha256', '{"title":"Three"}'));
        $row = $resolved->find($one);
        self::assertNotNull($row);
        self::assertSame('One', $row['title']);
        self::assertSame($hash, $row['content_hash']);
        self::assertSame(self::NOW + 5, $row['resolved_at'], 'resolved_at comes from the injected clock');
        // Replace row one; there is still one row for it.
        $resolved->upsert($one, $channel, $base, $base + 100, 'One again', false, '{"title":"One again"}', '{}', hash('sha256', '{"title":"One again"}'));
        self::assertSame('One again', $resolved->find($one)['title'] ?? null);
        $count = $this->gateway->fetchValue('SELECT COUNT(*) FROM `resolved_airings` WHERE `airing_id` = ?', [$one]);
        self::assertSame(1, (int) $count);
        // Hidden row three is left out by default, included on request.
        self::assertSame([$one, $two], array_column($resolved->listForChannel($channel, $base, $base + 300), 'airing_id'));
        self::assertSame([$one, $two, $three], array_column($resolved->listForChannel($channel, $base, $base + 300, true), 'airing_id'));
        // The range is exact: nothing overlaps a range that starts when the last row ends.
        self::assertSame([], $resolved->listForChannel($channel, $base + 250, $base + 400, true));
        // A narrower window passed in returns only what overlaps it.
        self::assertSame([$two], array_column($resolved->listForChannel($channel, $base + 100, $base + 120), 'airing_id'));
    }

    /** Bad resolved input is refused. */
    public function testResolvedInputRefused(): void
    {
        $channel = $this->makeChannel('res-bad');
        $id = $this->airings()->create($channel, 100, 200, 'x');
        $resolved = new ResolvedAiringRepository($this->gateway, new FixedClock(self::NOW));
        $good = hash('sha256', '{}');
        $bad = [
            [200, 100, '{}', '{}', $good], [100, 200, 'not json', '{}', $good], [100, 200, '{}', 'not json', $good],
            [100, 200, '{}', '{}', 'ABC'], [100, 200, '{}', '{}', strtoupper($good)],
        ];
        foreach ($bad as [$start, $end, $data, $sources, $hash]) {
            try {
                $resolved->upsert($id, $channel, $start, $end, 'T', false, $data, $sources, $hash);
                self::fail('Bad resolved input was accepted.');
            } catch (InvalidArgumentException) {
                // expected
            }
        }
    }

    // ---- key whitespace (issue #96) -----------------------------------------------------------------------------

    /** Every key-typed value is refused with leading or trailing whitespace or a control character, on every repository. */
    public function testWhitespaceKeysRefusedEverywhere(): void
    {
        $channel = $this->makeChannel('ws-one');
        $source = $this->makeSource('prov-a', 'provider', 10);
        $airing = $this->airings()->create($channel, 100, 200, 'x');
        $bad = ['key ', ' key', "key\t", "\nkey", "k\x01ey", "key\x7F"];
        foreach ($bad as $value) {
            $attempts = [
                'channel code' => fn () => $this->channels()->create($value, 'N', 'tv', 'Europe/London', $source),
                'channel code lookup' => fn () => $this->channels()->findByCode($value),
                'channel time zone' => fn () => $this->channels()->create('ws-two', 'N', 'tv', $value, $source),
                'channel country' => fn () => $this->channels()->update($channel, ['country' => $value]),
                'mapping reference' => fn () => (new ChannelSourceMapRepository($this->gateway, new FixedClock(self::NOW)))->set($channel, $source, $value, null, null, true),
                'mapping lookup' => fn () => (new ChannelSourceMapRepository($this->gateway, new FixedClock(self::NOW)))->findBySourceRef($source, $value),
                'item reference' => fn () => $this->airings()->upsertSource($airing, $source, $value, 100, 200, 50, 'ref', false),
                'item lookup' => fn () => $this->airings()->findSourcesByItemRef($source, $value),
                'key field value' => fn () => $this->airings()->setValue($airing, $source, 'episode_ref', $value, false, 1),
                'priority group' => fn () => $this->priorities()->setOrder($channel, $value, [$source]),
            ];
            foreach ($attempts as $label => $attempt) {
                try {
                    $attempt();
                    self::fail('A key with whitespace or a control character was accepted: ' . $label);
                } catch (InvalidArgumentException) {
                    // expected
                }
            }
        }
        self::assertSame(1, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `channels`'), 'no bad row was written');
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /** @return SourceOrder The source order under test. */
    private function order(): SourceOrder
    {
        return new SourceOrder(new SourceRepository($this->gateway), $this->priorities(), new ChannelSourceMapRepository($this->gateway, new FixedClock(self::NOW)), $this->fields);
    }

    /** @return ChannelPriorityRepository The priorities repository. */
    private function priorities(): ChannelPriorityRepository
    {
        return new ChannelPriorityRepository($this->gateway, new FixedClock(self::NOW), $this->fields);
    }

    /** @return ChannelRepository The channel repository. */
    private function channels(): ChannelRepository
    {
        return new ChannelRepository($this->gateway, new FixedClock(self::NOW));
    }

    /** @return AiringRepository The airing repository. */
    private function airings(): AiringRepository
    {
        return new AiringRepository($this->gateway, new FixedClock(self::NOW), $this->fields);
    }

    /**
     * @param string $code Made-up channel code.
     * @return int The new channel id.
     */
    private function makeChannel(string $code): int
    {
        return $this->channels()->create($code, 'Made-up channel ' . $code, 'tv', 'Europe/London', $this->sourceId('manual'));
    }

    /**
     * @param string $code    Made-up source code.
     * @param string $kind    Source kind.
     * @param int    $rank    Default rank.
     * @param bool   $enabled Whether the source is enabled.
     * @return int The new source id.
     */
    private function makeSource(string $code, string $kind, int $rank, bool $enabled = true): int
    {
        $flag = 0; // bool stored as 0 or 1
        if ($enabled) {
            $flag = 1;
        }
        return $this->gateway->insert('sources', [
            'code' => $code,
            'name' => 'Made-up source',
            'kind' => $kind,
            'default_rank' => $rank,
            'is_enabled' => $flag,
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
