<?php
/**
 * Checks the shape of the source register, config/sources/register.json (collector design, build step 2).
 *
 * Every source must be signed off by the owner before it can be enabled (D-002). This class only checks
 * the shape of the file. It makes no network call and reads no file; the bin script does the reading.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Returns a plain list of problems with a register. An empty list means the register is well formed.
 * JSON object reference: https://www.rfc-editor.org/rfc/rfc8259
 */
final class SourceRegisterChecker
{
    /**
     * Every key an entry must have. An unknown key is an error.
     *
     * @var list<string>
     */
    public const REQUIRED_KEYS = [
        'id',
        'name',
        'tier',
        'signed_off',
        'signed_off_by',
        'signed_off_on',
        'enabled',
        'source_doc',
        'terms_url',
        'hosts',
        'http_hosts',
        'auth_hosts',
        'min_gap_ms',
        'daily_budget',
        'max_bytes',
        'redact_params',
    ];

    /**
     * The tiers from docs/FETCH-ETIQUETTE.md: 1 official, 2 provider by provider, 3 any URL.
     *
     * @var list<int>
     */
    public const TIERS = [1, 2, 3];

    /**
     * The smallest gap allowed between two requests to one host, in milliseconds (code floor, collector design section 3).
     */
    public const MIN_GAP_FLOOR_MS = 1000;

    /**
     * Check a decoded register.
     *
     * @param mixed $register The decoded JSON: an object with one key, "sources", holding a list of entries.
     * @param list<string> $docFiles File names (not paths) of every docs/sources/*.md file, README excluded.
     * @return list<string> One plain-English message per problem. Empty when the register is well formed.
     */
    public function check(mixed $register, array $docFiles): array
    {
        // Collected problems.
        $errors = [];
        // The whole register must be a JSON object.
        if (is_array($register) === false) {
            return ['The register must be a JSON object.'];
        }
        // Only the top-level key "sources" is allowed.
        foreach (array_keys($register) as $key) {
            // Any other key is reported.
            if ($key !== 'sources') {
                $errors[] = 'The register has an unknown top-level key "' . (string) $key . '".';
            }
        }
        // "sources" must be present and must be a list.
        if (array_key_exists('sources', $register) === false || is_array($register['sources']) === false) {
            $errors[] = 'The top-level key "sources" must be a list.';
            return $errors;
        }
        // Ids already seen, to catch duplicates.
        $seenIds = [];
        // Document file names already claimed by an entry, to catch duplicates.
        $docsSeen = [];
        // Check every entry in turn.
        foreach ($register['sources'] as $index => $entry) {
            // A label for messages, naming the entry by position.
            $label = 'Entry ' . (string) $index;
            // Problems for this entry.
            $errors = array_merge($errors, $this->checkEntry($label, $entry, $docFiles, $seenIds, $docsSeen));
        }
        // Every docs/sources/*.md file needs an entry.
        foreach ($docFiles as $docFile) {
            // A file with no entry is reported.
            if (isset($docsSeen[$docFile]) === false) {
                $errors[] = 'No register entry points at docs/sources/' . $docFile . '.';
            }
        }
        return $errors;
    }

    /**
     * Check one entry.
     *
     * @param string $label Name of the entry for messages.
     * @param mixed $entry The decoded entry.
     * @param list<string> $docFiles Known document file names.
     * @param array<string,bool> $seenIds Ids already used. Updated by this call.
     * @param array<string,bool> $docsSeen Document file names already used. Updated by this call.
     * @return list<string> Problems with this entry.
     */
    private function checkEntry(string $label, mixed $entry, array $docFiles, array &$seenIds, array &$docsSeen): array
    {
        // Problems for this entry.
        $errors = [];
        // Each entry must be an object.
        if (is_array($entry) === false) {
            return [$label . ' must be an object.'];
        }
        // Every required key must be present.
        foreach (self::REQUIRED_KEYS as $key) {
            // A missing key is reported.
            if (array_key_exists($key, $entry) === false) {
                $errors[] = $label . ' is missing "' . $key . '".';
            }
        }
        // Unknown keys are reported, so a typo cannot hide a setting.
        foreach (array_keys($entry) as $key) {
            // Not in the list of allowed keys.
            if (in_array((string) $key, self::REQUIRED_KEYS, true) === false) {
                $errors[] = $label . ' has an unknown key "' . (string) $key . '".';
            }
        }
        // The id: a short lower-case word, unique in the register.
        $id = '';
        // Only check the id when it is present.
        if (array_key_exists('id', $entry) === true) {
            // The id value.
            $value = $entry['id'];
            // It must be a string of lower-case letters, digits and hyphens.
            if (is_string($value) === false || preg_match('/^[a-z0-9][a-z0-9-]*$/', $value) !== 1) {
                $errors[] = $label . ' has a bad "id". Use lower-case letters, digits and hyphens.';
            } else {
                // Remember the id for the rest of the checks.
                $id = $value;
                // Duplicates are reported.
                if (isset($seenIds[$id]) === true) {
                    $errors[] = 'The id "' . $id . '" is used more than once.';
                }
                $seenIds[$id] = true;
            }
        }
        // The name: any non-empty text.
        if (array_key_exists('name', $entry) === true && (is_string($entry['name']) === false || trim($entry['name']) === '')) {
            $errors[] = $label . ' needs a "name".';
        }
        // The tier must be exactly one of the integers 1, 2 or 3.
        if (array_key_exists('tier', $entry) === true && (is_int($entry['tier']) === false || in_array($entry['tier'], self::TIERS, true) === false)) {
            $errors[] = $label . ' has a bad "tier". It must be 1, 2 or 3.';
        }
        // Read the sign-off and enable flags.
        $signedOff = null;
        // Whether signed_off is a real boolean.
        if (array_key_exists('signed_off', $entry) === true) {
            // The value.
            $value = $entry['signed_off'];
            // Must be true or false, not text or a number.
            if (is_bool($value) === false) {
                $errors[] = $label . ' has a bad "signed_off". It must be true or false.';
            } else {
                // Keep the value for the rules below.
                $signedOff = $value;
            }
        }
        // The enabled flag.
        $enabled = null;
        // Whether enabled is a real boolean.
        if (array_key_exists('enabled', $entry) === true) {
            // The value.
            $value = $entry['enabled'];
            // Must be true or false.
            if (is_bool($value) === false) {
                $errors[] = $label . ' has a bad "enabled". It must be true or false.';
            } else {
                // Keep the value for the rules below.
                $enabled = $value;
            }
        }
        // Sign-off details. Null means nobody has signed off.
        $signedOffBy = $this->nullableString($entry, 'signed_off_by');
        // The date of sign-off, checked as a real calendar date.
        $signedOffOn = null;
        // Only check the date when it is present.
        if (array_key_exists('signed_off_on', $entry) === true && $entry['signed_off_on'] !== null) {
            // The value.
            $value = $entry['signed_off_on'];
            // It must be YYYY-MM-DD and a real date.
            if (is_string($value) === false || $this->isDate($value) === false) {
                $errors[] = $label . ' has a bad "signed_off_on". Use a real date as YYYY-MM-DD, or null.';
            } else {
                $signedOffOn = $value;
            }
        }
        // Rule: a signed-off source needs a name and a date of sign-off.
        if ($signedOff === true && ($signedOffBy === null || $signedOffOn === null)) {
            $errors[] = $label . ' is signed off but has no "signed_off_by" or "signed_off_on".';
        }
        // Rule: a source not signed off has no sign-off details and must stay disabled.
        if ($signedOff === false) {
            // Sign-off details must be empty.
            if ($signedOffBy !== null || $signedOffOn !== null) {
                $errors[] = $label . ' is not signed off, so "signed_off_by" and "signed_off_on" must be null.';
            }
            // Not signed off forces enabled to be false.
            if ($enabled === true) {
                $errors[] = $label . ' is not signed off, so "enabled" must be false.';
            }
        }
        // The document this entry describes.
        if (array_key_exists('source_doc', $entry) === true) {
            // The value.
            $value = $entry['source_doc'];
            // It must point into docs/sources/ and be a Markdown file.
            if (is_string($value) === false || preg_match('#^docs/sources/[a-z0-9-]+\.md$#', $value) !== 1) {
                $errors[] = $label . ' has a bad "source_doc". Use docs/sources/<name>.md.';
            } else {
                // The file name on its own.
                $fileName = substr($value, strlen('docs/sources/'));
                // The file must exist in docs/sources/.
                if (in_array($fileName, $docFiles, true) === false) {
                    $errors[] = $label . ' points at ' . $value . ', which does not exist.';
                }
                // Two entries may not share one document.
                if (isset($docsSeen[$fileName]) === true) {
                    $errors[] = 'More than one entry points at ' . $value . '.';
                }
                $docsSeen[$fileName] = true;
            }
        }
        // The terms link: null, or an https address.
        if (array_key_exists('terms_url', $entry) === true && $entry['terms_url'] !== null) {
            // The value.
            $value = $entry['terms_url'];
            // It must be a plain https address.
            if (is_string($value) === false || $this->isHttpsUrl($value) === false) {
                $errors[] = $label . ' has a bad "terms_url". It must be an https address, or null.';
            }
        }
        // Hosts: null (not known yet) or a list of plain host names.
        $hosts = [];
        // Only check the list when it is present.
        if (array_key_exists('hosts', $entry) === true && $entry['hosts'] !== null) {
            // Problems with the list.
            $hostErrors = $this->hostListErrors($label, 'hosts', $entry['hosts']);
            $errors = array_merge($errors, $hostErrors);
            // Keep the names when the list is fine.
            if ($hostErrors === []) {
                $hosts = $entry['hosts'];
            }
        }
        // Rule: a source that is enabled must name at least one host.
        if ($enabled === true && $hosts === []) {
            $errors[] = $label . ' is enabled but has no "hosts".';
        }
        // Plain http is not allowed in this register: http_hosts must be null or an empty list.
        if (array_key_exists('http_hosts', $entry) === true && $entry['http_hosts'] !== null) {
            // Any entry at all is refused.
            if (is_array($entry['http_hosts']) === false || $entry['http_hosts'] !== []) {
                $errors[] = $label . ' has "http_hosts". Only https is allowed, so it must be null or an empty list.';
            }
        }
        // Auth hosts: null or a list of hosts, each one also in "hosts".
        if (array_key_exists('auth_hosts', $entry) === true && $entry['auth_hosts'] !== null) {
            // Problems with the list.
            $authErrors = $this->hostListErrors($label, 'auth_hosts', $entry['auth_hosts']);
            $errors = array_merge($errors, $authErrors);
            // Each auth host must be a known host.
            if ($authErrors === [] && is_array($entry['auth_hosts']) === true) {
                foreach ($entry['auth_hosts'] as $authHost) {
                    // A credential may only go to a host on the list.
                    if (is_string($authHost) === true && in_array($authHost, $hosts, true) === false) {
                        $errors[] = $label . ' sends credentials to "' . $authHost . '", which is not in "hosts".';
                    }
                }
            }
        }
        // Positive whole numbers, or null.
        $errors = array_merge($errors, $this->positiveIntErrors($label, 'daily_budget', $entry));
        $errors = array_merge($errors, $this->positiveIntErrors($label, 'max_bytes', $entry));
        // The gap between requests must never be below the code floor.
        if (array_key_exists('min_gap_ms', $entry) === true && $entry['min_gap_ms'] !== null) {
            // The value.
            $value = $entry['min_gap_ms'];
            // Must be a whole number at or above the floor.
            if (is_int($value) === false || $value < self::MIN_GAP_FLOOR_MS) {
                $errors[] = $label . ' has a bad "min_gap_ms". It must be at least ' . (string) self::MIN_GAP_FLOOR_MS . ', or null.';
            }
        }
        // Parameter names to hide in logs: null, or a list of non-empty names.
        if (array_key_exists('redact_params', $entry) === true && $entry['redact_params'] !== null) {
            // The value.
            $value = $entry['redact_params'];
            // Must be a list of non-empty strings.
            if (is_array($value) === false || $this->isNonEmptyStringList($value) === false) {
                $errors[] = $label . ' has a bad "redact_params". It must be a list of names, or null.';
            }
        }
        return $errors;
    }

    /**
     * Read a value that is either null or a non-empty string.
     *
     * @param array<mixed> $entry The entry.
     * @param string $key The key to read.
     * @return string|null The string, or null when the key is null or missing.
     */
    private function nullableString(array $entry, string $key): ?string
    {
        // Missing or null means no value.
        if (array_key_exists($key, $entry) === false || $entry[$key] === null) {
            return null;
        }
        // A string keeps its value; anything else counts as no value (the caller reports the bad type elsewhere).
        if (is_string($entry[$key]) === true && trim($entry[$key]) !== '') {
            return $entry[$key];
        }
        return null;
    }

    /**
     * Check a list of host names (plain names, no scheme, port, path or address literal).
     *
     * @param string $label Name of the entry for messages.
     * @param string $key The key being checked ("hosts" or "auth_hosts").
     * @param mixed $value The value found in the file.
     * @return list<string> Problems found. Empty when the list is fine.
     */
    private function hostListErrors(string $label, string $key, mixed $value): array
    {
        // The value must be a list.
        if (is_array($value) === false || array_is_list($value) === false) {
            return [$label . ' has a bad "' . $key . '". It must be a list of host names.'];
        }
        // Problems found.
        $errors = [];
        // Host names already seen in this list.
        $seen = [];
        // Check each name in turn.
        foreach ($value as $host) {
            // Not text.
            if (is_string($host) === false) {
                $errors[] = $label . ' has a non-text entry in "' . $key . '".';
                continue;
            }
            // Must be a plain, lower-case host name (https only: no scheme, no port, no path).
            if ($this->isPlainHost($host) === false) {
                $errors[] = $label . ' has a bad host "' . $host . '" in "' . $key . '". Use a plain lower-case host name, for example guide.example.com.';
                continue;
            }
            // Duplicates are reported.
            if (isset($seen[$host]) === true) {
                $errors[] = $label . ' lists the host "' . $host . '" twice in "' . $key . '".';
            }
            $seen[$host] = true;
        }
        return $errors;
    }

    /**
     * Check an optional positive whole number.
     *
     * @param string $label Name of the entry for messages.
     * @param string $key The key to check.
     * @param array<mixed> $entry The entry.
     * @return list<string> Problems found. Empty when fine.
     */
    private function positiveIntErrors(string $label, string $key, array $entry): array
    {
        // Null or missing is allowed.
        if (array_key_exists($key, $entry) === false || $entry[$key] === null) {
            return [];
        }
        // Must be a whole number of at least 1.
        if (is_int($entry[$key]) === false || $entry[$key] < 1) {
            return [$label . ' has a bad "' . $key . '". It must be a whole number of at least 1, or null.'];
        }
        return [];
    }

    /**
     * Whether a host name is plain: lower-case ASCII labels with at least one dot, and no address literal.
     *
     * @param string $host The candidate.
     * @return bool True when it is a plain host name.
     */
    private function isPlainHost(string $host): bool
    {
        // IP addresses are not host names here.
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }
        // Labels of letters, digits and inner hyphens, joined by dots; at least two labels.
        return preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host) === 1;
    }

    /**
     * Whether a string is an https address with a host and no user info.
     *
     * @param string $url The candidate.
     * @return bool True when it is an https address.
     */
    private function isHttpsUrl(string $url): bool
    {
        // Split the address; an unreadable one is refused.
        $parts = parse_url($url);
        // Refuse anything that did not parse.
        if ($parts === false) {
            return false;
        }
        // The scheme must be https.
        if (isset($parts['scheme']) === false || strtolower($parts['scheme']) !== 'https') {
            return false;
        }
        // A host is needed, and user info is refused.
        if (isset($parts['host']) === false || $parts['host'] === '' || isset($parts['user']) === true) {
            return false;
        }
        return true;
    }

    /**
     * Whether a string is a real calendar date written YYYY-MM-DD.
     *
     * @param string $value The candidate.
     * @return bool True when it is a real date.
     */
    private function isDate(string $value): bool
    {
        // Shape check first.
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) !== 1) {
            return false;
        }
        // Then the calendar check (rejects 2026-02-30).
        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    /**
     * Whether a list holds only non-empty strings.
     *
     * @param array<mixed> $value The candidate list.
     * @return bool True when every entry is a non-empty string.
     */
    private function isNonEmptyStringList(array $value): bool
    {
        // The list must be a list, not an object.
        if (array_is_list($value) === false) {
            return false;
        }
        // Each entry must be a non-empty string.
        foreach ($value as $item) {
            // Anything else fails.
            if (is_string($item) === false || trim($item) === '') {
                return false;
            }
        }
        return true;
    }
}
