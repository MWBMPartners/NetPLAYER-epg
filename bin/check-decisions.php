<?php
/**
 * Decision-register shape check.
 *
 * Checks that docs/decisions/ (one file per decision, plus a README index) is
 * well formed, append-only and trustworthy enough to be worth searching. It is
 * the NetPLAYER EPG adaptation of the shared starter in the owner's
 * decisions-starter folder (issue #12). The starter targets a different record
 * layout, so this version reads this repository's own layout:
 *
 *   docs/decisions/D-NNN-short-slug.md   first line "# D-NNN: question"
 *   docs/decisions/README.md             index table with one row per record
 *
 * WHAT IT CHECKS
 *   1. The folder and its index exist and the folder holds decision files.
 *   2. Every file is named D-NNN-slug.md and its first line carries the same number.
 *   3. Numbers are unique and never reused.
 *   4. Every record has the labelled parts a record needs.
 *   5. Every "Supersedes" names a record that exists and is older.
 *   6. A record that is superseded (in whole or in part) says so in the index
 *      Status column. Records are never edited, so the index is where this lives.
 *   7. The index and the folder agree, in both directions.
 *   8. The count only grows (MINIMUM_RECORDS is raised by hand when records are added).
 *   9. Instruction files point at a record number instead of restating a decision.
 *
 * WHAT IT CANNOT DO: tell whether the register was searched before a question
 * was asked, whether a record is still true, or whether it was implemented.
 * Those are habits and reviews, not checks.
 *
 * Usage: php bin/check-decisions.php   (exit code 0 = pass, 1 = fail)
 *
 * Written in the full form required by the project's PHP standard (braces
 * everywhere, no ternary, no null-coalescing, no match).
 * PHP reference: https://www.php.net/manual/en/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1); // Reject silent type juggling (https://www.php.net/manual/en/language.types.declarations.php#language.types.declarations.strict)

// The decision folder, relative to the repository root.
const DECISIONS_DIR = 'docs' . DIRECTORY_SEPARATOR . 'decisions';
// The index file inside it.
const INDEX_FILE = 'README.md';
// The register is append-only, so this number only ever goes up (raise it by hand when records are added).
const MINIMUM_RECORDS = 17;
// Files that explain rules and must POINT at a record number rather than restate a decision.
const POINTER_FILES = [
    '.claude' . DIRECTORY_SEPARATOR . 'CLAUDE.md',
    '.OpenAI' . DIRECTORY_SEPARATOR . 'CONTEXT.md',
    'AGENTS.md',
];
// The labelled parts every record must carry.
const REQUIRED_PARTS = [
    '**Date:**',
    '**Decided by:**',
    '**Status:**',
    '**Supersedes:**',
    '## Question',
    '## What this rules out',
    '## Where it is implemented',
];

/**
 * Read a whole file as text.
 *
 * @param string $path Absolute path of the file.
 * @return string The file contents, or an empty string if it cannot be read.
 */
function readText(string $path): string
{
    $text = file_get_contents($path); // Read the file (https://www.php.net/manual/en/function.file-get-contents.php)
    if ($text === false) { // The read failed
        return ''; // Treat an unreadable file as empty; the shape checks will then report it
    }
    return $text; // Hand back the contents
}

/**
 * Run every check and print the result.
 *
 * @return int Process exit code: 0 when every check passes, 1 otherwise.
 */
function main(): int
{
    $root = dirname(__DIR__); // The repository root is the parent of bin/
    $folder = $root . DIRECTORY_SEPARATOR . DECISIONS_DIR; // Absolute path of the decisions folder
    $indexPath = $folder . DIRECTORY_SEPARATOR . INDEX_FILE; // Absolute path of the index
    $problems = []; // Every problem found, as plain sentences

    if (is_dir($folder) === false) { // The folder is missing
        echo 'FAIL: ' . DECISIONS_DIR . " is not there. It is the one register of owner decisions.\n";
        return 1; // Nothing else can be checked
    }
    if (is_file($indexPath) === false) { // The index is missing
        echo 'FAIL: ' . DECISIONS_DIR . DIRECTORY_SEPARATOR . INDEX_FILE . " is not there, so nothing lists the decisions.\n";
        return 1; // Nothing else can be checked
    }

    $names = []; // File names of the decision records
    $entries = scandir($folder); // List the folder (https://www.php.net/manual/en/function.scandir.php)
    if ($entries === false) { // The folder could not be listed
        echo 'FAIL: ' . DECISIONS_DIR . " could not be read.\n";
        return 1;
    }
    foreach ($entries as $entry) { // Look at each entry
        if (substr($entry, -3) === '.md' && $entry !== INDEX_FILE) { // A Markdown file that is not the index
            $names[] = $entry; // It should be a decision record
        }
    }
    sort($names, SORT_STRING); // Read them in number order

    if (count($names) === 0) { // The folder holds no records
        echo 'FAIL: ' . DECISIONS_DIR . " holds no decision files.\n";
        return 1;
    }

    $records = []; // Decision number => ['file' => ..., 'body' => ...]
    foreach ($names as $name) { // Check each record's name and first line
        $body = readText($folder . DIRECTORY_SEPARATOR . $name); // The record's text
        $nameMatch = [];
        if (preg_match('/^D-(\d{3})-[a-z0-9-]+\.md$/', $name, $nameMatch) !== 1) { // The file name has the wrong shape
            $problems[] = $name . ': the file name is not D-NNN-short-slug.md, so the folder cannot be read in order.';
            continue; // Cannot go further with this file
        }
        $number = 'D-' . $nameMatch[1]; // The number the file name claims
        $lines = explode("\n", $body); // Split into lines to read the first one
        $titleMatch = [];
        if (preg_match('/^#\s+(D-\d{3}):\s+(.+?)\s*$/', rtrim($lines[0], "\r"), $titleMatch) !== 1) { // First line is not "# D-NNN: question"
            $problems[] = $name . ': the first line is not "# D-NNN: the question", so nothing can cite it by number.';
            continue;
        }
        if ($titleMatch[1] !== $number) { // The heading and the file name disagree
            $problems[] = $name . ': the heading says ' . $titleMatch[1] . ' but the file name says ' . $number . '.';
        }
        if (isset($records[$number]) === true) { // Number already seen: reused
            $problems[] = $number . ' appears twice (' . $name . ' and ' . $records[$number]['file'] . '). Numbers are never reused.';
            continue;
        }
        $records[$number] = ['file' => $name, 'body' => $body]; // Remember the record
    }

    $supersededBy = []; // Older number => list of newer numbers that supersede it
    foreach ($records as $number => $record) { // Check each record's parts and supersession
        if (strpos($record['body'], '## Answer') === false && strpos($record['body'], '## Questions and answers') === false) { // Records may hold one answer or several question-and-answer pairs
            $problems[] = $number . ' (' . $record['file'] . ') has no "## Answer" or "## Questions and answers" section.';
        }
        foreach (REQUIRED_PARTS as $part) { // Every labelled part must be present
            if (strpos($record['body'], $part) === false) { // Part missing
                $problems[] = $number . ' (' . $record['file'] . ') has no "' . $part . '", so the record is incomplete.';
            }
        }
        $supersedesLine = []; // The text after "**Supersedes:**"
        if (preg_match('/^\*\*Supersedes:\*\*\s*(.+)$/m', $record['body'], $supersedesLine) === 1 && stripos(trim($supersedesLine[1]), 'none') !== 0) { // Found the line, and it does not start with "none" (a record that only refines or completes another supersedes nothing)
            $cited = []; // Decision numbers named on it
            preg_match_all('/D-\d{3}/', $supersedesLine[1], $cited); // Collect every D-NNN
            foreach (array_unique($cited[0]) as $other) { // Check each named record
                if ($other === $number) { // A record cannot supersede itself
                    $problems[] = $number . ' says it supersedes itself.';
                } elseif (isset($records[$other]) === false) { // Named record does not exist
                    $problems[] = $number . ' says it supersedes ' . $other . ', which is not a record here.';
                } elseif (strcmp($other, $number) > 0) { // Named record is newer
                    $problems[] = $number . ' says it supersedes ' . $other . ', which is newer than it.';
                } else { // A valid supersession
                    $supersededBy[$other][] = $number; // Remember it for the index check
                }
            }
        }
    }

    $indexText = readText($indexPath); // The index text
    $indexRows = []; // Decision number => its status cell in the index
    $rowMatches = [];
    preg_match_all('/^\|\s*\[(D-\d{3})\]\(([^)]+)\)\s*\|[^|]*\|[^|]*\|\s*([^|]+?)\s*\|\s*$/m', $indexText, $rowMatches, PREG_SET_ORDER); // Each table row
    foreach ($rowMatches as $row) { // Check each index row
        $indexRows[$row[1]] = $row[3]; // Keep the number and its status
        if (in_array($row[2], $names, true) === false) { // The row links to a file that is not there
            $problems[] = INDEX_FILE . ' links to ' . $row[2] . ', which is not in the folder.';
        } elseif (isset($records[$row[1]]) === true && $records[$row[1]]['file'] !== $row[2]) { // The row links to the wrong file for that number
            $problems[] = INDEX_FILE . ' links ' . $row[1] . ' to ' . $row[2] . ', but that record is ' . $records[$row[1]]['file'] . '.';
        }
    }
    foreach (array_keys($records) as $number) { // Every record must be indexed
        if (isset($indexRows[$number]) === false) { // Record has no index row
            $problems[] = $number . ' is not listed in ' . INDEX_FILE . '. An index that stops listing everything is the same fault as no index.';
        }
    }
    foreach ($supersededBy as $older => $newer) { // A superseded record must say so in the index
        if (isset($indexRows[$older]) === true && trim($indexRows[$older]) === 'In force') { // Index still says plain "In force"
            $problems[] = $older . ' is superseded by ' . implode(', ', $newer) . ' but the index Status still says "In force". Use "In force (part)" or "Superseded by D-NNN".';
        }
    }

    if (count($records) < MINIMUM_RECORDS) { // Fewer records than the register is known to hold
        $problems[] = count($records) . ' record(s) found, below MINIMUM_RECORDS (' . MINIMUM_RECORDS . '). The register is append-only, so history has been dropped. If records were added, raise MINIMUM_RECORDS in the same change.';
    }

    $unpointed = 0; // Count of dated owner claims with no record number nearby
    foreach (POINTER_FILES as $relative) { // The instruction files must point, not restate
        $path = $root . DIRECTORY_SEPARATOR . $relative; // Absolute path
        if (is_file($path) === false) { // Not every tool folder exists
            continue; // Skip files that are not there
        }
        $lines = explode("\n", readText($path)); // Split into lines
        foreach ($lines as $lineNo => $line) { // Look at each line
            if (preg_match('/(?:the owner,?|owner\'?s? (?:decision|choice) of)\s+\d{1,2} [A-Z][a-z]+ \d{4}/i', $line) !== 1) { // Not a dated owner claim
                continue;
            }
            $window = implode("\n", array_slice($lines, max(0, $lineNo - 2), 5)); // The line plus two either side
            if (preg_match('/\bD-\d{3}\b/', $window) !== 1) { // No record number within reach
                $unpointed++; // Count it
                $problems[] = $relative . ' line ' . ($lineNo + 1) . ' states a dated owner decision with no D-NNN within two lines: ' . substr(trim($line), 0, 90);
            }
        }
    }

    $highest = 0; // Highest record number found
    foreach (array_keys($records) as $number) { // Compare each
        $highest = max($highest, (int) substr($number, 2)); // Number part as an integer
    }
    echo 'Decision register: ' . count($records) . ' record(s), highest D-' . sprintf('%03d', $highest) . ', minimum ' . MINIMUM_RECORDS . ', ' . $unpointed . " un-pointed claim(s) in instruction files\n";

    if (count($problems) > 0) { // Something failed
        echo "\n";
        foreach ($problems as $problem) { // Print every problem, however small
            echo 'FAIL: ' . $problem . "\n";
        }
        echo "\n" . count($problems) . " problem(s).\n";
        return 1;
    }
    echo "OK: every record is well formed, indexed and pointed to rather than restated.\n";
    echo "   This CANNOT tell whether the register was searched before a question, nor whether a record is still true.\n";
    return 0; // All checks passed
}

exit(main()); // Run and hand the result to the shell
