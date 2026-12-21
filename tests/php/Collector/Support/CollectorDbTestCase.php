<?php
/**
 * Shared set-up for the collector tests that need a real database: an empty schema, all migrations, a fake clock.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector\Support;

use NetPlayerEpg\Database\Clock;
use NetPlayerEpg\Database\DatabaseGateway;
use NetPlayerEpg\Database\Migration\MigrationRunner;
use NetPlayerEpg\Database\SchemaCatalog;
use NetPlayerEpg\Database\SettingsRepository;
use NetPlayerEpg\Tests\Database\FixedClock;
use PHPUnit\Framework\TestCase;

/**
 * Base class (not a test itself: the name does not end in "Test"). A subclass for one engine uses SqliteEngineTrait
 * or MysqliEngineTrait. Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 */
abstract class CollectorDbTestCase extends TestCase
{
    /**
     * The frozen start time (2026-12-21 00:00:00 UTC) in Unix seconds.
     */
    protected const NOW = 1797811200;

    /**
     * @var DatabaseGateway The database under test.
     */
    protected DatabaseGateway $gateway;

    /**
     * @var FakeMilliClock The fake clock shared by everything under test.
     */
    protected FakeMilliClock $clock;

    /**
     * @var SettingsRepository Settings access (the seeded collector settings are there).
     */
    protected SettingsRepository $settings;

    /**
     * @var string A throw-away folder for lock files and switch files.
     */
    protected string $folder = '';

    /**
     * @param SchemaCatalog $catalog Name allowlist for the driver.
     * @param Clock $clock Time source for the driver.
     * @return DatabaseGateway A connection to an empty database (skips or fails when the engine is not configured).
     */
    abstract protected function createGateway(SchemaCatalog $catalog, Clock $clock): DatabaseGateway;

    /**
     * @param DatabaseGateway $gateway Connection to drop the schema's tables through.
     */
    abstract protected function dropEverything(DatabaseGateway $gateway): void;

    /**
     * Opens an empty database, applies every migration and builds the clock and settings.
     */
    protected function setUp(): void
    {
        // The schema file gives the driver its name allowlist.
        $text = file_get_contents(dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'schema.json');
        self::assertIsString($text);
        $schema = json_decode($text, true);
        self::assertIsArray($schema);
        // An empty database.
        $this->gateway = $this->createGateway(new SchemaCatalog($schema), new FixedClock(self::NOW));
        $this->dropEverything($this->gateway);
        // A throw-away folder.
        $this->folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'npe-polite-' . bin2hex(random_bytes(6));
        mkdir($this->folder, 0700, true);
        // Every migration.
        $runner = new MigrationRunner(
            $this->gateway,
            new FixedClock(self::NOW),
            dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'migrations',
            $this->folder . DIRECTORY_SEPARATOR . 'migrate.lock',
            $schema
        );
        $runner->up();
        // The fake clock and the settings.
        $this->clock = new FakeMilliClock(self::NOW * 1000);
        $this->settings = new SettingsRepository($this->gateway, $this->clock);
    }

    /**
     * Drops the tables, closes the connection and removes the throw-away folder.
     */
    protected function tearDown(): void
    {
        // The database may not exist when set-up skipped.
        if (isset($this->gateway)) {
            $this->dropEverything($this->gateway);
            $this->gateway->close();
        }
        // The folder.
        if ($this->folder !== '' && is_dir($this->folder)) {
            chmod($this->folder, 0700);
            $this->removeTree($this->folder);
        }
    }

    /**
     * @param string $code The provider code.
     * @param bool $enabled Whether the admin switch is on.
     * @return int The new `sources.id`.
     */
    protected function makeSource(string $code, bool $enabled = true): int
    {
        // A made-up provider row.
        return $this->gateway->insert('sources', [
            'code' => $code,
            'name' => 'Made-up source',
            'kind' => 'provider',
            'default_rank' => 10,
            'is_enabled' => $enabled,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ]);
    }

    /**
     * @param string $path Folder to remove with everything in it.
     */
    private function removeTree(string $path): void
    {
        // List the folder.
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        // Remove each item.
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path . DIRECTORY_SEPARATOR . $item;
            if (is_dir($full) && !is_link($full)) {
                $this->removeTree($full);
            } else {
                @chmod($full, 0600);
                unlink($full);
            }
        }
        rmdir($path);
    }
}
