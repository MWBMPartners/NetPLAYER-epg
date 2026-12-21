<?php
/**
 * What a legacy import did (docs/DATABASE-DESIGN.md section 4, step 11).
 *
 * Holds counts, fixed reason codes and table names only: never a value from a row (B5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Legacy;

/**
 * The report of one run.
 */
final class LegacyReport
{
    /** @var array<string, int> Counter name => count. */
    private array $counts = [];

    /** @var list<string> Plain-English notes (fixed texts). */
    private array $notes = [];

    /** @var list<string> Tables found in the dump and never read. */
    private array $skippedTables = [];

    /**
     * @param bool $dryRun True when nothing was kept.
     */
    public function __construct(public readonly bool $dryRun)
    {
    }

    /**
     * @param string $key Counter name, such as `channels.created`.
     * @param int    $by  How much to add.
     */
    public function add(string $key, int $by = 1): void
    {
        if (!array_key_exists($key, $this->counts)) {
            $this->counts[$key] = 0;
        }
        $this->counts[$key] += $by;
    }

    /**
     * @param string $key Counter name.
     * @return int Its count (0 when never added).
     */
    public function count(string $key): int
    {
        if (!array_key_exists($key, $this->counts)) {
            return 0;
        }
        return $this->counts[$key];
    }

    /**
     * Counts a row left out, by group and reason.
     *
     * @param string $group  Group such as `stations`.
     * @param string $reason Fixed reason code.
     */
    public function skip(string $group, string $reason): void
    {
        $this->add($group . '.skipped');
        $this->add('skip.' . $group . '.' . $reason);
    }

    /**
     * @param string $text A fixed note (no row data).
     */
    public function note(string $text): void
    {
        if (!in_array($text, $this->notes, true)) {
            $this->notes[] = $text;
        }
    }

    /**
     * @param list<string> $tables Names of tables in the dump that were not read.
     */
    public function setSkippedTables(array $tables): void
    {
        $this->skippedTables = $tables;
    }

    /**
     * @return array<string, int> Every counter, sorted by name.
     */
    public function counts(): array
    {
        $copy = $this->counts;
        ksort($copy);
        return $copy;
    }

    /**
     * @return list<string> The tables that were present but never read.
     */
    public function skippedTables(): array
    {
        return $this->skippedTables;
    }

    /**
     * @return list<string> The notes.
     */
    public function notes(): array
    {
        return $this->notes;
    }

    /**
     * @return list<string> The report as lines of text.
     */
    public function lines(): array
    {
        $lines = [];
        if ($this->dryRun) {
            $lines[] = 'LEGACY IMPORT: DRY RUN (nothing was kept; every figure is what a real run would do).';
        } else {
            $lines[] = 'LEGACY IMPORT: finished.';
        }
        foreach ($this->counts() as $key => $count) {
            $lines[] = '  ' . $key . ' = ' . $count;
        }
        if ($this->skippedTables === []) {
            $lines[] = 'Tables skipped unread: none seen.';
        } else {
            $lines[] = 'Tables skipped unread (' . count($this->skippedTables) . '): ' . implode(', ', $this->skippedTables);
        }
        foreach ($this->notes as $note) {
            $lines[] = 'Note: ' . $note;
        }
        return $lines;
    }
}
