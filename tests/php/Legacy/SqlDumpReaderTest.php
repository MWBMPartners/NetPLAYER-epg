<?php
/**
 * Tests the dump reader on a small made-up dump (B5: no real data).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Legacy;

use NetPlayerEpg\Legacy\LegacyImportException;
use NetPlayerEpg\Legacy\SqlDumpReader;
use PHPUnit\Framework\TestCase;

/**
 * SqlDumpReader behaviour.
 */
final class SqlDumpReaderTest extends TestCase
{
    /** @var string A throw-away folder that plays the part of _sql/_legacy. */
    private string $root = '';

    /** Make the folder and a made-up dump in the HeidiSQL layout. */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'npe-legacy-' . bin2hex(random_bytes(6));
        mkdir($this->root . DIRECTORY_SEPARATOR . 'exports', 0700, true);
        $dump = "-- made-up dump\n"
            . "/*!40103 SET TIME_ZONE='+00:00' */;\n"
            . "CREATE TABLE IF NOT EXISTS `tblUsers` (\n  `id` int\n) ENGINE=MyISAM;\n"
            . "/*!40000 ALTER TABLE `tblUsers` DISABLE KEYS */;\n"
            . "INSERT IGNORE INTO `tblUsers` (`id`, `userEmail`) VALUES\n"
            . "\t(1, 'someone@example.invalid'),\n"
            . "\t(2, 'other@example.invalid');\n"
            . "/*!40000 ALTER TABLE `tblUsers` ENABLE KEYS */;\n"
            . "CREATE TABLE IF NOT EXISTS `tblStations` (\n  `stationUID` bigint\n) ENGINE=MyISAM;\n"
            . "INSERT IGNORE INTO `tblStations` (`stationUID`, `stationName`, `stationSynopsis`) VALUES\n"
            . "\t(1, 'Alpha', 'two\\nlines'),\n"
            . "\t(2, 'Beta ''B''', NULL),\n"
            . "\t(3, 'Gamma', 'raw break\nsecond half');\n"
            . "INSERT IGNORE INTO `tblStations` (`stationUID`, `stationName`, `stationSynopsis`) VALUES\n"
            . "\t(4, 'Delta', 'x');\n"
            . "INSERT IGNORE INTO `tblLCNs` (`lcnUID`, `lcnNo`) VALUES\n"
            . "\t(1, 101);\n";
        file_put_contents($this->root . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR . 'made-up.sql', $dump);
    }

    /** Remove the folder. */
    protected function tearDown(): void
    {
        $file = $this->root . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR . 'made-up.sql';
        if (is_file($file)) {
            unlink($file);
        }
        if (is_dir($this->root . DIRECTORY_SEPARATOR . 'exports')) {
            rmdir($this->root . DIRECTORY_SEPARATOR . 'exports');
        }
        if (is_dir($this->root)) {
            rmdir($this->root);
        }
    }

    /** @return SqlDumpReader A reader on the made-up dump. */
    private function reader(): SqlDumpReader
    {
        return new SqlDumpReader($this->root . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR . 'made-up.sql', $this->root);
    }

    /** Rows of an allowed table come back as column maps, across several INSERTs and a row with a raw line break. */
    public function testReadsAllowedTable(): void
    {
        $rows = iterator_to_array($this->reader()->rows('tblStations'), false);
        self::assertCount(4, $rows);
        self::assertSame(['stationUID' => '1', 'stationName' => 'Alpha', 'stationSynopsis' => "two\nlines"], $rows[0]);
        self::assertSame("Beta 'B'", $rows[1]['stationName']);
        self::assertNull($rows[1]['stationSynopsis']);
        self::assertSame("raw break\nsecond half", $rows[2]['stationSynopsis']);
        self::assertSame('4', $rows[3]['stationUID']);
    }

    /** A table that is not allowed cannot be asked for. */
    public function testRefusesTableOutsideTheList(): void
    {
        $this->expectException(LegacyImportException::class);
        iterator_to_array($this->reader()->rows('tblUsers'), false);
    }

    /** Other tables are listed as skipped, and their rows are never returned. */
    public function testListsSkippedTables(): void
    {
        $reader = $this->reader();
        iterator_to_array($reader->rows('tblLCNs'), false);
        iterator_to_array($reader->rows('tblStations'), false);
        self::assertSame(['tblUsers'], $reader->skippedTables());
    }

    /** A file outside the allowed folder is refused. */
    public function testRefusesFileOutsideTheFolder(): void
    {
        $outside = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'npe-outside-' . bin2hex(random_bytes(6)) . '.sql';
        file_put_contents($outside, "-- nothing\n");
        try {
            $this->expectException(LegacyImportException::class);
            new SqlDumpReader($outside, $this->root);
        } finally {
            unlink($outside);
        }
    }

    /** A path that climbs out of the folder with .. is refused too. */
    public function testRefusesDotDotEscape(): void
    {
        $this->expectException(LegacyImportException::class);
        new SqlDumpReader($this->root . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . basename($this->root) . '-nothing', $this->root);
    }
}
