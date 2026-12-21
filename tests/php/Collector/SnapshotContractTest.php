<?php
/**
 * Proves SnapshotStore and Replayer on every engine (docs/COLLECTOR-DESIGN.md section 3, step 7).
 *
 * A subclass supplies an empty database for one engine. Migrations 0001 to 0009 run from `_sql/migrations/`.
 * Made-up data and made-up secrets only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Collector\IngestReport;
use NetPlayerEpg\Collector\Redactor;
use NetPlayerEpg\Collector\Replayer;
use NetPlayerEpg\Collector\Snapshot;
use NetPlayerEpg\Collector\SnapshotContext;
use NetPlayerEpg\Collector\SnapshotCorrupt;
use NetPlayerEpg\Collector\SnapshotIngester;
use NetPlayerEpg\Collector\SnapshotMissing;
use NetPlayerEpg\Collector\SnapshotStore;
use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Migration\MigrationRunner;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\SettingsRepository;
use NetPlayerEpg\Tests\Collector\Support\FakeMilliClock;
use NetPlayerEpg\Tests\Database\FixedClock;
use PHPUnit\Framework\TestCase;

/**
 * Shared snapshot tests. Abstract, so PHPUnit does not run it directly.
 */
abstract class SnapshotContractTest extends TestCase
{
    /** The frozen time (2026-12-21 00:00:00 UTC) in Unix seconds. */
    protected const NOW = 1797811200;

    /** A made-up secret that must never be stored. */
    private const SECRET = 'fake-secret-value-12345';

    /** @var DatabaseGateway The database under test. */
    protected DatabaseGateway $gateway;

    /** @var string A throw-away folder holding the lock file and the snapshot root. */
    private string $folder = '';

    /** @var string The snapshot root inside the throw-away folder. */
    private string $root = '';

    /** @var FakeMilliClock The store's clock. */
    private FakeMilliClock $clock;

    /** @var SettingsRepository Settings access. */
    private SettingsRepository $settings;

    /** @var SnapshotStore The store under test. */
    private SnapshotStore $store;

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

    /** Open an empty database, apply every migration and build the store. */
    protected function setUp(): void
    {
        $text = file_get_contents(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'schema.json');
        self::assertIsString($text);
        $schema = json_decode($text, true);
        self::assertIsArray($schema);
        $this->gateway = $this->createGateway(new SchemaCatalog($schema), new FixedClock(self::NOW));
        $this->dropEverything($this->gateway);
        $this->folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'npe-snap-' . bin2hex(random_bytes(6));
        mkdir($this->folder, 0700, true);
        $runner = new MigrationRunner(
            $this->gateway,
            new FixedClock(self::NOW),
            dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'migrations',
            $this->folder . DIRECTORY_SEPARATOR . 'migrate.lock',
            $schema,
        );
        $runner->up();
        $this->root = $this->folder . DIRECTORY_SEPARATOR . 'snapshots';
        $this->clock = new FakeMilliClock(self::NOW * 1000);
        $this->settings = new SettingsRepository($this->gateway, $this->clock);
        $this->store = $this->makeStore($this->root);
    }

    /** Drop the tables, close the connection and remove the throw-away folder. */
    protected function tearDown(): void
    {
        if (isset($this->gateway)) {
            $this->dropEverything($this->gateway);
            $this->gateway->close();
        }
        if ($this->folder !== '' && is_dir($this->folder)) {
            $this->removeTree($this->folder);
        }
    }

    // ---- round trip ---------------------------------------------------------------------------------------------

    /** A body goes in and comes back byte for byte, and the index row is complete. */
    public function testRoundTrip(): void
    {
        $source = $this->makeSource('prov-a');
        $ctx = new SnapshotContext($source, 'https://example.test/guide?day=2026-12-21', null, ['kind' => 'day', 'channel_code' => 'bbc-one', 'target_day' => '2026-12-21', 'step' => 'fetch']);
        $body = "<xml>caf\u{e9} \u{1F600}</xml>\n";
        $snap = $this->store->put($ctx, 200, 'application/xml', $body);
        self::assertSame($body, $this->store->read($snap->id));
        self::assertSame($source, $snap->sourceId);
        self::assertSame(200, $snap->httpStatus);
        self::assertSame('application/xml', $snap->contentType);
        self::assertSame(hash('sha256', $body), $snap->sha256);
        self::assertSame(strlen($body), $snap->bytesRaw);
        self::assertSame(self::NOW, $snap->fetchedAt);
        self::assertSame('https://example.test/guide?day=2026-12-21', $snap->requestUrl);
        self::assertSame(['kind' => 'day', 'channel_code' => 'bbc-one', 'target_day' => '2026-12-21', 'step' => 'fetch'], $snap->context);
        self::assertNull($snap->parserVersion);
        self::assertNull($snap->parsedAt);
        self::assertSame('prov-a/2026/12/' . $snap->sha256 . '.gz', $snap->storagePath);
        self::assertFileExists($this->root . DIRECTORY_SEPARATOR . 'prov-a' . DIRECTORY_SEPARATOR . '2026' . DIRECTORY_SEPARATOR . '12' . DIRECTORY_SEPARATOR . $snap->sha256 . '.gz');
        self::assertSame($snap->bytesGz, filesize($this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $snap->storagePath)));
    }

    /** An empty body is stored and read back. */
    public function testEmptyBody(): void
    {
        $snap = $this->store->put(new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/'), 200, null, '');
        self::assertSame('', $this->store->read($snap->id));
        self::assertNull($snap->contentType);
        self::assertSame([], $snap->context);
    }

    /** The job id is stored when given. */
    public function testJobIdIsStored(): void
    {
        $source = $this->makeSource('prov-a');
        $job = $this->gateway->insert('jobs', [
            'kind' => 'fetch_day', 'source_id' => $source, 'channel_id' => null, 'target_day' => null, 'dedupe_key' => null,
            'status' => 'queued', 'priority' => 0, 'attempts' => 0, 'max_attempts' => 8, 'next_try_at' => self::NOW, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
        $snap = $this->store->put(new SnapshotContext($source, 'https://example.test/', $job), 200, null, 'x');
        self::assertSame($job, $snap->jobId);
    }

    /** An unknown id gives SnapshotMissing from find, read and markParsed. */
    public function testUnknownIdIsMissing(): void
    {
        foreach ([fn () => $this->store->find(999), fn () => $this->store->read(999), fn () => $this->store->markParsed(999, '1.0')] as $call) {
            try {
                $call();
                self::fail('An unknown id was accepted.');
            } catch (SnapshotMissing) {
                // expected
            }
        }
    }

    /** markParsed sets the parser version and the time. */
    public function testMarkParsed(): void
    {
        $snap = $this->store->put(new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/'), 200, null, 'x');
        $this->clock->advanceMs(5000);
        $this->store->markParsed($snap->id, 'radiodns-1.2');
        $again = $this->store->find($snap->id);
        self::assertSame('radiodns-1.2', $again->parserVersion);
        self::assertSame(self::NOW + 5, $again->parsedAt);
        $this->expectException(InvalidArgumentException::class);
        $this->store->markParsed($snap->id, str_repeat('v', 21));
    }

    // ---- checks on what is stored -------------------------------------------------------------------------------

    /** 304 stores nothing, and statuses outside 100 to 599 are refused. */
    public function testStatusRules(): void
    {
        $source = $this->makeSource('prov-a');
        foreach ([304, 99, 600, 0] as $status) {
            try {
                $this->store->put(new SnapshotContext($source, 'https://example.test/'), $status, null, 'x');
                self::fail('Status ' . $status . ' was accepted.');
            } catch (InvalidArgumentException) {
                // expected
            }
        }
        self::assertSame(0, (int) $this->gateway->fetchValue('SELECT COUNT(*) FROM `snapshots`'));
    }

    /** A non-2xx body is cut to 64 KiB; a 2xx body is not. */
    public function testErrorBodyIsCut(): void
    {
        $source = $this->makeSource('prov-a');
        $big = str_repeat('a', 70000);
        $error = $this->store->put(new SnapshotContext($source, 'https://example.test/'), 503, null, $big);
        self::assertSame(65536, $error->bytesRaw);
        self::assertSame(65536, strlen($this->store->read($error->id)));
        $good = $this->store->put(new SnapshotContext($source, 'https://example.test/'), 200, null, $big);
        self::assertSame(70000, $good->bytesRaw);
    }

    /** A 2xx body over the cap is refused at write time. */
    public function testBodyOverCapIsRefused(): void
    {
        $small = $this->makeStore($this->root, 100);
        $this->expectException(InvalidArgumentException::class);
        $small->put(new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/'), 200, null, str_repeat('a', 101));
    }

    /** A file that unpacks past the cap is SnapshotCorrupt on read (gzip bomb guard). */
    public function testUnpackCapOnRead(): void
    {
        $snap = $this->store->put(new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/'), 200, null, str_repeat('a', 500));
        $small = $this->makeStore($this->root, 100); // same files, lower cap
        $this->expectException(SnapshotCorrupt::class);
        $small->read($snap->id);
    }

    /** Fake secrets in the address, the body and the context never reach the row or the file. */
    public function testSecretsAreRedacted(): void
    {
        $store = $this->makeStore($this->root, SnapshotStore::DEFAULT_MAX_BODY_BYTES, new Redactor([self::SECRET]));
        $source = $this->makeSource('prov-a');
        $ctx = new SnapshotContext($source, 'https://example.test/guide?apikey=' . self::SECRET . '&day=1&sess=abc123', null, ['step' => 'step-' . self::SECRET], ['sess']);
        $snap = $store->put($ctx, 200, 'text/plain; x=' . self::SECRET, 'hello ' . self::SECRET . ' world');
        $body = $store->read($snap->id);
        self::assertSame('hello [redacted] world', $body);
        self::assertSame(hash('sha256', $body), $snap->sha256, 'the hash is of the redacted body');
        self::assertStringNotContainsString(self::SECRET, $snap->requestUrl);
        self::assertStringContainsString('apikey=[redacted]', $snap->requestUrl);
        self::assertStringContainsString('sess=[redacted]', $snap->requestUrl);
        $row = $this->gateway->fetchOne('SELECT * FROM `snapshots` WHERE `id` = ?', [$snap->id]);
        self::assertNotNull($row);
        self::assertStringNotContainsString(self::SECRET, implode('|', array_map('strval', $row)));
        $file = file_get_contents($this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $snap->storagePath));
        self::assertIsString($file);
        self::assertStringNotContainsString(self::SECRET, (string) gzdecode($file));
    }

    /** A long address is cut to the column length after redaction. */
    public function testLongUrlIsCut(): void
    {
        $snap = $this->store->put(new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/?q=' . str_repeat('a', 2500)), 200, null, 'x');
        self::assertSame(2000, strlen($snap->requestUrl));
    }

    /** An unknown source, an unsafe source code and a context key outside the list are refused. */
    public function testBadInputsRefused(): void
    {
        try {
            $this->store->put(new SnapshotContext(9999, 'https://example.test/'), 200, null, 'x');
            self::fail('An unknown source was accepted.');
        } catch (InvalidArgumentException) {
            // expected
        }
        $odd = $this->makeSource('ok');
        $this->gateway->update('sources', ['code' => 'Bad_Code'], ['id' => $odd]); // a code that cannot be a folder name
        try {
            $this->store->put(new SnapshotContext($odd, 'https://example.test/'), 200, null, 'x');
            self::fail('An unsafe source code was accepted.');
        } catch (InvalidArgumentException) {
            // expected
        }
        $this->expectException(InvalidArgumentException::class);
        new SnapshotContext($odd, 'https://example.test/', null, ['password' => 'x']);
    }

    // ---- paths and permissions ----------------------------------------------------------------------------------

    /** A root with a public_html segment (any case, either slash) is refused; so are relative and ".." roots. */
    public function testRootRules(): void
    {
        foreach (['/var/www/public_html/storage', '/var/www/PUBLIC_HTML/x', 'C:\\site\\public_html\\snap', '/a/public_html', 'relative/path', '/a/../b'] as $root) {
            try {
                $this->makeStore($root);
                self::fail('Root accepted: ' . $root);
            } catch (InvalidArgumentException) {
                // expected
            }
        }
        $this->expectException(InvalidArgumentException::class);
        new SnapshotStore($this->gateway, $this->clock, $this->settings, new Redactor(), $this->root, 0);
    }

    /** Folders are 0700, files 0600, and a deny-all .htaccess is in the root. */
    public function testModes(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('POSIX file modes do not apply on Windows.');
        }
        $old = umask(0000); // a permissive umask must not weaken the modes
        try {
            $snap = $this->store->put(new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/'), 200, null, 'x');
        } finally {
            umask($old);
        }
        $file = $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $snap->storagePath);
        self::assertSame(0600, fileperms($file) & 0777);
        foreach ([dirname($file), dirname($file, 2), dirname($file, 3), $this->root, $this->root . DIRECTORY_SEPARATOR . 'tmp'] as $folder) {
            self::assertSame(0700, fileperms($folder) & 0777, $folder);
        }
        $htaccess = $this->root . DIRECTORY_SEPARATOR . '.htaccess';
        self::assertFileExists($htaccess);
        self::assertSame(0600, fileperms($htaccess) & 0777);
        self::assertStringContainsString('Require all denied', (string) file_get_contents($htaccess));
        self::assertSame([], glob($this->root . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . '*'), 'no temporary file is left behind');
    }

    /** A row whose path leaves the root is refused on read, and purge never deletes outside the root. */
    public function testTraversalPathRefused(): void
    {
        $source = $this->makeSource('prov-a');
        $snap = $this->store->put(new SnapshotContext($source, 'https://example.test/'), 200, null, 'x');
        $outside = $this->folder . DIRECTORY_SEPARATOR . 'outside.gz';
        file_put_contents($outside, gzencode('x'));
        $bad = [
            '../outside.gz',
            '../../etc/passwd',
            'prov-a/2026/12/../../../outside.gz',
            '/etc/passwd',
            'prov-a\\2026\\12\\' . $snap->sha256 . '.gz',
            'prov-a/2026/12/' . strtoupper($snap->sha256) . '.gz',
            "prov-a/2026/12/" . $snap->sha256 . ".gz\n",
            'Prov-A/2026/12/' . $snap->sha256 . '.gz',
        ];
        foreach ($bad as $path) {
            $this->gateway->update('snapshots', ['storage_path' => $path], ['id' => $snap->id]);
            try {
                $this->store->read($snap->id);
                self::fail('Path accepted: ' . $path);
            } catch (SnapshotCorrupt) {
                // expected
            }
        }
        // A path that matches the pattern but names another hash than the row is also refused.
        $this->gateway->update('snapshots', ['storage_path' => 'prov-a/2026/12/' . str_repeat('a', 64) . '.gz'], ['id' => $snap->id]);
        try {
            $this->store->read($snap->id);
            self::fail('A path with another hash was accepted.');
        } catch (SnapshotCorrupt) {
            // expected
        }
        // Purge removes the bad row but leaves every file outside the pattern alone.
        $this->gateway->update('snapshots', ['storage_path' => '../outside.gz', 'expires_at' => self::NOW - 1], ['id' => $snap->id]);
        self::assertSame(1, $this->store->purgeExpired(self::NOW, 10));
        self::assertFileExists($outside);
    }

    /** A link in place of the file is not followed. */
    public function testSymlinkNotFollowed(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('Links need extra rights on Windows.');
        }
        $snap = $this->store->put(new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/'), 200, null, 'x');
        $file = $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $snap->storagePath);
        $copy = $this->folder . DIRECTORY_SEPARATOR . 'copy.gz';
        copy($file, $copy);
        unlink($file);
        symlink($copy, $file);
        $this->expectException(SnapshotMissing::class);
        $this->store->read($snap->id);
    }

    // ---- damage -------------------------------------------------------------------------------------------------

    /** A deleted file is SnapshotMissing. */
    public function testMissingFile(): void
    {
        $snap = $this->store->put(new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/'), 200, null, 'x');
        unlink($this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $snap->storagePath));
        $this->expectException(SnapshotMissing::class);
        $this->store->read($snap->id);
    }

    /** A file of garbage, a cut file and a valid file with other content are all SnapshotCorrupt. */
    public function testCorruptFiles(): void
    {
        $snap = $this->store->put(new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/'), 200, null, 'the real body');
        $file = $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $snap->storagePath);
        $good = (string) file_get_contents($file);
        $cases = [
            'garbage' => 'not gzip at all',
            'cut short' => substr($good, 0, 12),
            'empty file' => '',
            'other content, same length' => (string) gzencode('THE REAL BODY'),
            'other content, other length' => (string) gzencode('a different body entirely'),
        ];
        foreach ($cases as $label => $bytes) {
            file_put_contents($file, $bytes);
            try {
                $this->store->read($snap->id);
                self::fail('Damage accepted: ' . $label);
            } catch (SnapshotCorrupt) {
                // expected
            }
        }
        // The index row can be wrong too.
        file_put_contents($file, $good);
        self::assertSame('the real body', $this->store->read($snap->id));
        $this->gateway->update('snapshots', ['bytes_raw' => 999], ['id' => $snap->id]);
        $this->expectException(SnapshotCorrupt::class);
        $this->store->read($snap->id);
    }

    /** A damaged shared file is replaced by the next put of the same body. */
    public function testDamagedFileIsRepairedByPut(): void
    {
        $ctx = new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/');
        $snap = $this->store->put($ctx, 200, null, 'body');
        file_put_contents($this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $snap->storagePath), 'junk');
        $second = $this->store->put($ctx, 200, null, 'body');
        self::assertSame('body', $this->store->read($second->id));
        self::assertSame('body', $this->store->read($snap->id));
    }

    // ---- expiry and purge ---------------------------------------------------------------------------------------

    /** expires_at is the fetch time plus the setting; changing the setting changes new rows only. */
    public function testExpiryComesFromTheSetting(): void
    {
        $ctx = new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/');
        $first = $this->store->put($ctx, 200, null, 'one');
        self::assertSame(self::NOW + (30 * 86400), $first->expiresAt, 'seeded default of 30 days');
        $this->settings->set('retention.snapshot_days', 7, 'test');
        $second = $this->store->put($ctx, 200, null, 'two');
        self::assertSame(self::NOW + (7 * 86400), $second->expiresAt);
        self::assertSame(self::NOW + (30 * 86400), $this->store->find($first->id)->expiresAt);
    }

    /** A retention of 0, a negative or a huge number is refused, and nothing is written. */
    public function testBadRetentionRefused(): void
    {
        $ctx = new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/');
        foreach ([0, -1, 4000] as $days) {
            $this->settings->set('retention.snapshot_days', $days, 'test');
            try {
                $this->store->put($ctx, 200, null, 'x');
                self::fail('Retention accepted: ' . $days);
            } catch (InvalidArgumentException) {
                // expected
            }
        }
        self::assertFalse(is_dir($this->root), 'nothing was created');
    }

    /** Purge deletes due rows and their files, keeps the rest, and obeys the limit. */
    public function testPurgeExpired(): void
    {
        $source = $this->makeSource('prov-a');
        $ctx = new SnapshotContext($source, 'https://example.test/');
        $a = $this->store->put($ctx, 200, null, 'a');
        $b = $this->store->put($ctx, 200, null, 'b');
        $c = $this->store->put($ctx, 200, null, 'c');
        $this->gateway->update('snapshots', ['expires_at' => 100], ['id' => $a->id]);
        $this->gateway->update('snapshots', ['expires_at' => 200], ['id' => $b->id]);
        self::assertSame(1, $this->store->purgeExpired(1000, 1), 'the limit holds, oldest first');
        self::assertFileDoesNotExist($this->fileOf($a));
        self::assertFileExists($this->fileOf($b));
        self::assertSame(1, $this->store->purgeExpired(1000, 10));
        self::assertFileDoesNotExist($this->fileOf($b));
        self::assertSame(0, $this->store->purgeExpired(1000, 10), 'nothing else is due');
        self::assertFileExists($this->fileOf($c));
        self::assertSame($c->sha256, $this->store->find($c->id)->sha256);
        // Exactly at the expiry time counts as due.
        self::assertSame(1, $this->store->purgeExpired($c->expiresAt, 10));
    }

    /** A source under legal hold keeps its snapshots; others are purged. Releasing the hold lets the purge run. */
    public function testPurgeSkipsLegalHold(): void
    {
        $held = $this->makeSource('held');
        $free = $this->makeSource('free');
        $this->makeState($held, 1);
        $this->makeState($free, 0);
        $h = $this->store->put(new SnapshotContext($held, 'https://example.test/'), 200, null, 'h');
        $f = $this->store->put(new SnapshotContext($free, 'https://example.test/'), 200, null, 'f');
        $this->gateway->update('snapshots', ['expires_at' => 10], ['id' => $h->id]);
        $this->gateway->update('snapshots', ['expires_at' => 10], ['id' => $f->id]);
        self::assertSame(1, $this->store->purgeExpired(1000, 10));
        self::assertFileExists($this->fileOf($h));
        self::assertFileDoesNotExist($this->fileOf($f));
        $this->gateway->update('source_state', ['legal_hold' => 0], ['source_id' => $held]);
        self::assertSame(1, $this->store->purgeExpired(1000, 10));
        self::assertFileDoesNotExist($this->fileOf($h));
    }

    /** Two rows share one file; the file goes only when the last row goes. */
    public function testPurgeKeepsASharedFile(): void
    {
        $ctx = new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/');
        $one = $this->store->put($ctx, 200, null, 'same');
        $two = $this->store->put($ctx, 200, null, 'same');
        self::assertNotSame($one->id, $two->id, 'a new row is written each time');
        self::assertSame($one->storagePath, $two->storagePath);
        $this->gateway->update('snapshots', ['expires_at' => 10], ['id' => $one->id]);
        self::assertSame(1, $this->store->purgeExpired(1000, 10));
        self::assertFileExists($this->fileOf($two), 'still used by the second row');
        self::assertSame('same', $this->store->read($two->id));
        $this->gateway->update('snapshots', ['expires_at' => 10], ['id' => $two->id]);
        self::assertSame(1, $this->store->purgeExpired(1000, 10));
        self::assertFileDoesNotExist($this->fileOf($two));
    }

    /** Purge copes with a file that is already gone, and rejects a limit below 1. */
    public function testPurgeWithMissingFileAndBadLimit(): void
    {
        $snap = $this->store->put(new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/'), 200, null, 'x');
        unlink($this->fileOf($snap));
        $this->gateway->update('snapshots', ['expires_at' => 10], ['id' => $snap->id]);
        self::assertSame(1, $this->store->purgeExpired(1000, 10));
        $this->expectException(InvalidArgumentException::class);
        $this->store->purgeExpired(1000, 0);
    }

    // ---- replay -------------------------------------------------------------------------------------------------

    /** Replay gives the stored body and row to the ingester and returns its report; no network is involved. */
    public function testReplay(): void
    {
        $snap = $this->store->put(new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/', null, ['kind' => 'day']), 200, null, 'replay me');
        $ingester = new class implements SnapshotIngester {
            /** @var list<array{0:Snapshot,1:string}> What was handed over. */
            public array $calls = [];

            public function ingest(Snapshot $snapshot, string $body): IngestReport
            {
                $this->calls[] = [$snapshot, $body];
                return new IngestReport(strlen($body), 0, 0, 0, $snapshot->id);
            }
        };
        $report = (new Replayer($this->store, $ingester))->replay($snap->id);
        self::assertSame(9, $report->inserted); // the fake reports the body length as "inserted"
        self::assertCount(1, $ingester->calls);
        self::assertSame($snap->id, $ingester->calls[0][0]->id);
        self::assertSame(['kind' => 'day'], $ingester->calls[0][0]->context);
        self::assertSame('replay me', $ingester->calls[0][1]);
    }

    /** A damaged or missing snapshot never reaches the ingester. */
    public function testReplayRefusesBadSnapshots(): void
    {
        $snap = $this->store->put(new SnapshotContext($this->makeSource('prov-a'), 'https://example.test/'), 200, null, 'x');
        $ingester = new class implements SnapshotIngester {
            /** @var int How many times it was called. */
            public int $count = 0;

            public function ingest(Snapshot $snapshot, string $body): IngestReport
            {
                $this->count++;
                return new IngestReport(0, 0, 0, 0, null);
            }
        };
        $replayer = new Replayer($this->store, $ingester);
        file_put_contents($this->fileOf($snap), 'junk');
        try {
            $replayer->replay($snap->id);
            self::fail('A corrupt snapshot was replayed.');
        } catch (SnapshotCorrupt) {
            // expected
        }
        unlink($this->fileOf($snap));
        try {
            $replayer->replay($snap->id);
            self::fail('A missing snapshot was replayed.');
        } catch (SnapshotMissing) {
            // expected
        }
        try {
            $replayer->replay(424242);
            self::fail('An unknown snapshot was replayed.');
        } catch (SnapshotMissing) {
            // expected
        }
        self::assertSame(0, $ingester->count);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /**
     * @param string        $root         Snapshot root.
     * @param int           $maxBodyBytes Body cap.
     * @param Redactor|null $redactor     Redactor, or null for one with no secrets.
     * @return SnapshotStore A store over the test database.
     */
    private function makeStore(string $root, int $maxBodyBytes = SnapshotStore::DEFAULT_MAX_BODY_BYTES, ?Redactor $redactor = null): SnapshotStore
    {
        if ($redactor === null) {
            $redactor = new Redactor();
        }
        return new SnapshotStore($this->gateway, $this->clock, $this->settings, $redactor, $root, $maxBodyBytes);
    }

    /**
     * @param Snapshot $snap A snapshot row.
     * @return string Its file's full path.
     */
    private function fileOf(Snapshot $snap): string
    {
        return $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $snap->storagePath);
    }

    /**
     * @param string $code Source code.
     * @return int The new source id.
     */
    private function makeSource(string $code): int
    {
        return $this->gateway->insert('sources', [
            'code' => $code,
            'name' => 'Made-up source',
            'kind' => 'provider',
            'default_rank' => 10,
            'is_enabled' => 1,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ]);
    }

    /**
     * @param int $sourceId Source id.
     * @param int $hold     1 for a legal hold, 0 for none.
     */
    private function makeState(int $sourceId, int $hold): void
    {
        $this->gateway->insert('source_state', [
            'source_id' => $sourceId,
            'breaker_state' => 'closed',
            'consecutive_failures' => 0,
            'breaker_pause_seconds' => 0,
            'throttle_seconds' => 0,
            'budget_milli' => 0,
            'budget_refilled_ms' => 0,
            'legal_hold' => $hold,
            'updated_at' => self::NOW,
        ]);
    }

    /**
     * @param string $path A folder to remove with everything in it (used only on the test's own throw-away folder).
     */
    private function removeTree(string $path): void
    {
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path . DIRECTORY_SEPARATOR . $item;
            if (is_dir($full) && !is_link($full)) {
                $this->removeTree($full);
            } else {
                unlink($full);
            }
        }
        rmdir($path);
    }
}
