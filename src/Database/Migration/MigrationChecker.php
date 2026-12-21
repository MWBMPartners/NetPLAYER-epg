<?php
/**
 * Static checks on the migration files (used by `bin/check-migrations.php` and CI).
 *
 * Needs no database. Checks (docs/DATABASE-DESIGN.md section 3): up/down pairs present; the same names in every
 * engine folder; a B1 header with the copyright line; no banned statements; and, against a git ref, that no
 * migration file already on that ref has been changed or removed (B13: an applied migration is never edited).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Database\Migration;

/**
 * Pure file checks plus one `git` lookup.
 */
final class MigrationChecker
{
    /** The line every migration header must contain (B1). */
    public const COPYRIGHT = 'Copyright © 2026 MWBM Partners. All rights reserved.';

    /** How many lines at the top of a file may hold the header. */
    private const HEADER_LINES = 15;

    /**
     * Banned statement patterns, tested on code with comments removed (design section 3).
     *
     * @var array<string, string> Label => regular expression.
     */
    private const BANNED = [
        'trigger' => '/\bCREATE\s+(?:OR\s+REPLACE\s+)?(?:DEFINER\s*=\s*\S+\s+)?TRIGGER\b/i',
        'procedure or function' => '/\bCREATE\s+(?:OR\s+REPLACE\s+)?(?:DEFINER\s*=\s*\S+\s+)?(?:PROCEDURE|FUNCTION)\b/i',
        'view' => '/\bCREATE\s+(?:OR\s+REPLACE\s+)?(?:ALGORITHM\s*=\s*\w+\s+)?(?:DEFINER\s*=\s*\S+\s+)?(?:SQL\s+SECURITY\s+\w+\s+)?VIEW\b/i',
        'DELIMITER' => '/^\s*DELIMITER\b/im',
        'USE' => '/^\s*USE\s+\S/im',
        'GRANT' => '/\bGRANT\b/i',
        'DROP DATABASE' => '/\bDROP\s+(?:DATABASE|SCHEMA)\b/i',
    ];

    /**
     * Check the files in the folder.
     *
     * @param string $migrationsDir Folder with one sub-folder per engine.
     * @return list<string> Problems found; empty when everything is fine.
     */
    public function check(string $migrationsDir): array
    {
        $problems = [];
        $engineDirs = glob(rtrim($migrationsDir, '/\\') . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR); // Docs: https://www.php.net/manual/en/function.glob.php
        if ($engineDirs === false || $engineDirs === []) {
            return ['No engine folders found in ' . $migrationsDir];
        }
        sort($engineDirs);
        $nameSets = []; // engine => list of base names (NNNN_name.up|down)
        foreach ($engineDirs as $dir) {
            $engine = basename($dir);
            $names = []; // base names in this folder
            $entries = scandir($dir);
            if ($entries === false) {
                $problems[] = $engine . ': folder cannot be read';
                continue;
            }
            foreach ($entries as $entry) {
                if (str_starts_with($entry, '.')) {
                    continue; // .gitkeep and links
                }
                if (preg_match('/^(\d{4})_([a-z][a-z0-9_]{0,98})\.(up|down)\.sql$/', $entry) !== 1) {
                    $problems[] = $engine . '/' . $entry . ': bad file name';
                    continue;
                }
                $names[] = $entry;
                foreach ($this->checkFile($dir . DIRECTORY_SEPARATOR . $entry, $engine . '/' . $entry) as $problem) {
                    $problems[] = $problem; // header and banned statements
                }
            }
            sort($names);
            $nameSets[$engine] = $names;
            // Every up needs its down and the other way round.
            foreach ($names as $name) {
                $partner = $this->partner($name);
                if (!in_array($partner, $names, true)) {
                    $problems[] = $engine . '/' . $name . ': missing partner ' . $partner;
                }
            }
        }
        // Every engine folder must hold the same names.
        $reference = null;
        $referenceEngine = '';
        foreach ($nameSets as $engine => $names) {
            if ($reference === null) {
                $reference = $names;
                $referenceEngine = (string) $engine;
                continue;
            }
            foreach (array_diff($reference, $names) as $name) {
                $problems[] = $engine . ': missing ' . $name . ' (present in ' . $referenceEngine . ')';
            }
            foreach (array_diff($names, $reference) as $name) {
                $problems[] = $referenceEngine . ': missing ' . $name . ' (present in ' . $engine . ')';
            }
        }
        return $problems;
    }

    /**
     * Check that no migration file on a git ref has been changed or removed here.
     *
     * @param string $migrationsDir Folder with one sub-folder per engine (inside the repository).
     * @param string $ref           A git ref such as `origin/alpha`.
     * @return list<string> Problems found.
     */
    public function checkAgainstBase(string $migrationsDir, string $ref): array
    {
        $dir = realpath($migrationsDir);
        if ($dir === false) {
            return ['Migration folder not found: ' . $migrationsDir];
        }
        $top = $this->git($dir, ['rev-parse', '--show-toplevel']);
        if ($top === null || count($top) < 1) {
            return ['Cannot ask git about ' . $migrationsDir];
        }
        $root = rtrim($top[0], '/\\'); // repository root
        $relative = ltrim(substr($dir, strlen($root)), '/\\'); // folder inside the repository
        $listing = $this->git($root, ['ls-tree', '-r', '--name-only', $ref, '--', $relative]);
        if ($listing === null) {
            return ['Git does not know the ref ' . $ref];
        }
        $problems = [];
        foreach ($listing as $path) {
            if ($path === '' || !str_ends_with($path, '.sql')) {
                continue; // only SQL files matter
            }
            $before = $this->gitRaw($root, ['show', $ref . ':' . $path]);
            $current = $root . DIRECTORY_SEPARATOR . $path;
            if (!is_file($current)) {
                $problems[] = $path . ': exists on ' . $ref . ' but has been removed';
                continue;
            }
            $now = file_get_contents($current);
            if ($before === null || $now === false || $this->lf($before) !== $this->lf($now)) {
                $problems[] = $path . ': exists on ' . $ref . ' but has been changed';
            }
        }
        return $problems;
    }

    /**
     * @param string $path  Full path.
     * @param string $label Name for messages.
     * @return list<string> Header and banned-statement problems.
     */
    private function checkFile(string $path, string $label): array
    {
        $text = file_get_contents($path);
        if ($text === false) {
            return [$label . ': cannot be read'];
        }
        $problems = [];
        // B1 header: the first lines are `--` comments and include the copyright line.
        $lines = array_slice(explode("\n", str_replace("\r\n", "\n", $text)), 0, self::HEADER_LINES);
        $hasHeader = false;
        foreach ($lines as $line) {
            if (str_starts_with(ltrim($line), '--') && str_contains($line, self::COPYRIGHT)) {
                $hasHeader = true;
            }
        }
        if (!$hasHeader || !str_starts_with(ltrim($text), '--')) {
            $problems[] = $label . ': needs a B1 header of -- comment lines with "' . self::COPYRIGHT . '"';
        }
        // Banned statements are looked for in code only, so a comment may mention them.
        $code = $this->withoutComments($text);
        foreach (self::BANNED as $name => $pattern) {
            if (preg_match($pattern, $code) === 1) {
                $problems[] = $label . ': banned statement (' . $name . ')';
            }
        }
        return $problems;
    }

    /**
     * @param string $sql SQL text.
     * @return string The text without `--` lines and block comments.
     */
    private function withoutComments(string $sql): string
    {
        $noBlocks = preg_replace('~/\*.*?\*/~s', '', $sql); // Docs: https://www.php.net/manual/en/function.preg-replace.php
        $lines = [];
        foreach (explode("\n", (string) $noBlocks) as $line) {
            if (!str_starts_with(ltrim($line), '--')) {
                $lines[] = $line; // keep code lines
            }
        }
        return implode("\n", $lines);
    }

    /**
     * @param string $name File name ending .up.sql or .down.sql.
     * @return string The other half of the pair.
     */
    private function partner(string $name): string
    {
        if (str_ends_with($name, '.up.sql')) {
            return substr($name, 0, -7) . '.down.sql';
        }
        return substr($name, 0, -9) . '.up.sql';
    }

    /**
     * @param string $text Any text.
     * @return string The text with LF line endings.
     */
    private function lf(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /**
     * @param string       $cwd  Folder to run in.
     * @param list<string> $args Git arguments.
     * @return list<string>|null Output lines, or null when git failed.
     */
    private function git(string $cwd, array $args): ?array
    {
        $raw = $this->gitRaw($cwd, $args);
        if ($raw === null) {
            return null;
        }
        return explode("\n", rtrim($raw, "\n"));
    }

    /**
     * @param string       $cwd  Folder to run in.
     * @param list<string> $args Git arguments.
     * @return string|null Output, or null when git failed.
     */
    private function gitRaw(string $cwd, array $args): ?string
    {
        $command = 'git -C ' . escapeshellarg($cwd);
        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg($arg);
        }
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptors, $pipes); // Docs: https://www.php.net/manual/en/function.proc-open.php
        if (!is_resource($process)) {
            return null;
        }
        $output = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]); // drain
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if ($status !== 0 || $output === false) {
            return null;
        }
        return $output;
    }
}
