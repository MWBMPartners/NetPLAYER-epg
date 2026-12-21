<?php
/**
 * A parsed robots.txt for one product token, following RFC 9309 (collector design section 1, FETCH-ETIQUETTE section 4).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Pure parser and matcher. The group for the product token is used when one exists, otherwise the "*" group.
 * The longest matching path wins and Allow wins a tie. "*" and a final "$" work in patterns, and percent-encoding is
 * normalised on both sides. Crawl-delay (not part of RFC 9309, but common) is read and capped.
 * Docs: https://www.rfc-editor.org/rfc/rfc9309
 */
final class RobotsRules
{
    /**
     * The longest crawl delay believed: one hour, in milliseconds.
     */
    public const MAX_CRAWL_DELAY_MS = 3600000;

    /**
     * Most rules read from one file (a hostile file cannot make matching slow).
     */
    private const MAX_RULES = 10000;

    /**
     * Longest rule line read, in bytes; longer lines are ignored.
     */
    private const MAX_LINE = 4096;

    /**
     * @param list<array{allow: bool, pattern: string}> $rules The rules that apply to us, patterns already normalised.
     * @param int|null $crawlDelayMs The crawl delay in milliseconds, or null when none applies.
     */
    private function __construct(
        private readonly array $rules, // allow and disallow rules
        private readonly ?int $crawlDelayMs // delay between requests
    ) {
    }

    /**
     * @param string $body The robots.txt text (any line endings; a leading byte-order mark is ignored).
     * @param string $productToken Our product token, for example NetPLAYER-EPG (matched without regard to case).
     * @return self The rules that apply to us.
     */
    public static function parse(string $body, string $productToken): self
    {
        // A byte-order mark at the very start is not part of the first line.
        if (strncmp($body, "\xEF\xBB\xBF", 3) === 0) {
            $body = substr($body, 3);
        }
        // Split on CRLF, CR or LF. A failed split leaves one line.
        $lines = preg_split('/\r\n|\r|\n/', $body);
        if ($lines === false) {
            $lines = [];
        }
        // Groups found, as three lists that share one index: the agent names, the rules and the delay of each group.
        /** @var list<list<string>> $agents */
        $agents = [];
        /** @var list<list<array{allow: bool, pattern: string}>> $ruleSets */
        $ruleSets = [];
        /** @var list<int|null> $delays */
        $delays = [];
        // Index of the group being filled, or null before the first User-agent line.
        $current = null;
        // True while the previous meaningful line was a User-agent line (so the next one joins the same group).
        $lastWasAgent = false;
        // Rules read so far, across all groups.
        $count = 0;
        // Read line by line.
        foreach ($lines as $line) {
            // Drop a comment.
            $hash = strpos($line, '#');
            if ($hash !== false) {
                $line = substr($line, 0, $hash);
            }
            // A line is "field: value".
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            // The field name is case-insensitive.
            $field = strtolower(trim(substr($line, 0, $colon)));
            // The value without surrounding spaces.
            $value = trim(substr($line, $colon + 1));
            // A User-agent line starts a group, or joins the group of the line before it.
            if ($field === 'user-agent') {
                if ($current === null || !$lastWasAgent) {
                    $agents[] = [];
                    $ruleSets[] = [];
                    $delays[] = null;
                    $current = count($agents) - 1;
                }
                $agents[$current][] = strtolower($value);
                $lastWasAgent = true;
                continue;
            }
            // A rule line belongs to the current group; before any group it is ignored.
            if ($field === 'allow' || $field === 'disallow') {
                $lastWasAgent = false;
                // An empty Disallow means "allow everything" and an empty Allow means nothing: no rule is added.
                if ($current === null || $value === '' || strlen($value) > self::MAX_LINE || $count >= self::MAX_RULES) {
                    continue;
                }
                $ruleSets[$current][] = ['allow' => $field === 'allow', 'pattern' => self::normalise($value)];
                $count++;
                continue;
            }
            // Crawl-delay: seconds, possibly with decimals. The first valid one in a group is kept.
            if ($field === 'crawl-delay' && $current !== null) {
                $lastWasAgent = false;
                if ($delays[$current] === null && is_numeric($value) && (float) $value >= 0.0) {
                    $delays[$current] = min(self::MAX_CRAWL_DELAY_MS, (int) round(((float) $value) * 1000));
                }
            }
            // Anything else (Sitemap and unknown fields) is ignored and does not end a group.
        }
        // Groups naming our token take priority; otherwise the "*" groups apply. All matching groups are merged.
        $token = strtolower($productToken);
        $chosen = self::groupsFor($agents, $token);
        if ($chosen === []) {
            $chosen = self::groupsFor($agents, '*');
        }
        // Merge the chosen groups.
        $rules = [];
        $delay = null;
        foreach ($chosen as $index) {
            foreach ($ruleSets[$index] as $rule) {
                $rules[] = $rule;
            }
            // The longest delay among merged groups is the polite choice.
            if ($delays[$index] !== null && ($delay === null || $delays[$index] > $delay)) {
                $delay = $delays[$index];
            }
        }
        // Done.
        return new self($rules, $delay);
    }

    /**
     * @param string $pathAndQuery The path and query of the address (for example /guide/day?d=1). An empty value means "/".
     * @return bool True when fetching it is allowed.
     */
    public function isAllowed(string $pathAndQuery): bool
    {
        // The text to test: normalised, always starting with a slash.
        $target = self::normalise($pathAndQuery);
        if ($target === '' || $target[0] !== '/') {
            $target = '/' . $target;
        }
        // Best match so far: its length, and whether it allows.
        $bestLength = -1;
        $allowed = true;
        // Test every rule.
        foreach ($this->rules as $rule) {
            // Rules that do not match are ignored.
            if (!self::matches($rule['pattern'], $target)) {
                continue;
            }
            // The octet length of the pattern decides specificity.
            $length = strlen($rule['pattern']);
            if ($length > $bestLength) {
                $bestLength = $length;
                $allowed = $rule['allow'];
            } elseif ($length === $bestLength && $rule['allow']) {
                // Allow wins a tie.
                $allowed = true;
            }
        }
        // No matching rule means allowed.
        return $allowed;
    }

    /**
     * @return int|null The crawl delay in milliseconds, or null when the file sets none.
     */
    public function crawlDelayMs(): ?int
    {
        // Stored at parse time.
        return $this->crawlDelayMs;
    }

    /**
     * Makes percent-encoding comparable: encoded unreserved characters are decoded, other encodings are upper-cased,
     * and raw bytes outside printable ASCII are encoded. "*" and "$" stay as they are.
     *
     * @param string $text A path pattern or a path.
     * @return string The normalised text.
     */
    public static function normalise(string $text): string
    {
        // The result and the position.
        $out = '';
        $length = strlen($text);
        $i = 0;
        // Walk the bytes.
        while ($i < $length) {
            $char = $text[$i];
            // A percent sign followed by two hex digits is an encoded byte.
            if ($char === '%' && $i + 2 < $length && ctype_xdigit($text[$i + 1]) && ctype_xdigit($text[$i + 2])) {
                $byte = (int) hexdec(substr($text, $i + 1, 2));
                // Unreserved characters (letters, digits, - . _ ~) are written plainly.
                if (($byte >= 0x30 && $byte <= 0x39) || ($byte >= 0x41 && $byte <= 0x5A) || ($byte >= 0x61 && $byte <= 0x7A) || $byte === 0x2D || $byte === 0x2E || $byte === 0x5F || $byte === 0x7E) {
                    $out .= chr($byte);
                } else {
                    // Anything else stays encoded, with upper-case hex.
                    $out .= '%' . strtoupper(substr($text, $i + 1, 2));
                }
                $i += 3;
                continue;
            }
            // Raw bytes that are not printable ASCII are encoded.
            $code = ord($char);
            if ($code <= 0x20 || $code >= 0x7F) {
                $out .= '%' . strtoupper(bin2hex($char));
            } else {
                $out .= $char;
            }
            $i++;
        }
        // Done.
        return $out;
    }

    /**
     * Wildcard match without regular expressions, so a hostile pattern cannot cause runaway matching.
     * "*" matches any run of characters; a final "$" pins the pattern to the end; otherwise it matches a prefix.
     *
     * @param string $pattern Normalised pattern.
     * @param string $text Normalised path.
     * @return bool True when the pattern matches the start (or all, with "$") of the text.
     */
    private static function matches(string $pattern, string $text): bool
    {
        // A final dollar sign anchors the end.
        $anchored = false;
        if ($pattern !== '' && $pattern[strlen($pattern) - 1] === '$') {
            $anchored = true;
            $pattern = substr($pattern, 0, -1);
        }
        // Without an anchor the pattern matches any text that merely starts this way.
        if (!$anchored) {
            $pattern .= '*';
        }
        // Classic two-pointer wildcard match with one remembered star.
        $p = 0;
        $t = 0;
        $star = -1;
        $mark = 0;
        $pl = strlen($pattern);
        $tl = strlen($text);
        // Consume the text.
        while ($t < $tl) {
            if ($p < $pl && $pattern[$p] === '*') {
                // Remember the star and try matching nothing first.
                $star = $p;
                $mark = $t;
                $p++;
            } elseif ($p < $pl && $pattern[$p] === $text[$t]) {
                // Same character: move both on.
                $p++;
                $t++;
            } elseif ($star !== -1) {
                // Mismatch: let the last star swallow one more character.
                $p = $star + 1;
                $mark++;
                $t = $mark;
            } else {
                return false;
            }
        }
        // Trailing stars match the empty rest.
        while ($p < $pl && $pattern[$p] === '*') {
            $p++;
        }
        // The whole pattern must be used.
        return $p >= $pl;
    }

    /**
     * @param list<list<string>> $agents The agent names of each group.
     * @param string $agent Lower-case agent name to look for.
     * @return list<int> The indexes of the groups naming it.
     */
    private static function groupsFor(array $agents, string $agent): array
    {
        // Collect every group that lists the agent.
        $found = [];
        foreach ($agents as $index => $names) {
            if (in_array($agent, $names, true)) {
                $found[] = $index;
            }
        }
        // The matches.
        return $found;
    }
}
