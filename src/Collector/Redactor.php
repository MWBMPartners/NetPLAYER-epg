<?php
/**
 * Hides secrets before anything is logged or stored (threat model T5, docs/SECRETS.md section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Replaces secret parts of URLs, headers and free text with "[redacted]".
 */
final class Redactor
{
    /**
     * What replaces a secret.
     */
    public const MASK = '[redacted]';

    /**
     * Shortest credential value that is replaced inside text (shorter ones would mangle ordinary words).
     */
    private const MIN_SECRET_LENGTH = 6;

    /**
     * Query parameter names that always hold secrets (compared in lower case).
     */
    private const SECRET_PARAMS = ['key', 'apikey', 'api_key', 'token', 'access_token', 'client_id', 'clientid', 'secret', 'signature', 'sig'];

    /**
     * Header names that always hold secrets (compared in lower case).
     */
    private const SECRET_HEADERS = ['authorization', 'proxy-authorization', 'cookie', 'set-cookie'];

    /**
     * @var list<string> Known credential values, longest first.
     */
    private array $secrets = [];

    /**
     * @param list<string> $secrets Known credential values to hide wherever they appear in text.
     */
    public function __construct(array $secrets = [])
    {
        // Register each value given.
        foreach ($secrets as $secret) {
            // Short values are ignored by addSecret().
            $this->addSecret($secret);
        }
    }

    /**
     * Remembers a credential value so text() can hide it. Values under 6 characters are ignored.
     *
     * @param string $value The credential value.
     */
    public function addSecret(string $value): void
    {
        // Too-short values would mask ordinary text.
        if (strlen($value) < self::MIN_SECRET_LENGTH) {
            return;
        }
        // Skip values already known.
        if (in_array($value, $this->secrets, true)) {
            return;
        }
        // Keep the value.
        $this->secrets[] = $value;
        // Longest first, so a secret that contains another is replaced whole.
        usort($this->secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
    }

    /**
     * Hides secret query values, user info and known credential values in a URL.
     *
     * @param string $url The URL (any text that looks like one).
     * @param list<string> $extraParams More secret parameter names, for example the provider's redact_params.
     * @return string The URL with secrets replaced.
     */
    public function url(string $url, array $extraParams = []): string
    {
        // Names are compared in lower case.
        $names = self::SECRET_PARAMS;
        // Add the extra names.
        foreach ($extraParams as $extra) {
            // Lower-case each one.
            $names[] = strtolower($extra);
        }
        // Keep any fragment aside, because "#" ends the query.
        $fragment = '';
        // Find where the fragment starts.
        $hashAt = strpos($url, '#');
        // Cut it off when present.
        if ($hashAt !== false) {
            $fragment = substr($url, $hashAt);
            $url = substr($url, 0, $hashAt);
        }
        // Split the query from the rest.
        $queryAt = strpos($url, '?');
        // Only a URL with a query needs this step.
        if ($queryAt !== false) {
            // The part before "?".
            $base = substr($url, 0, $queryAt);
            // The query string after "?".
            $query = substr($url, $queryAt + 1);
            // Work through each name=value pair.
            $pairs = explode('&', $query);
            // Build the cleaned pairs here.
            $clean = [];
            // Look at each pair in turn.
            foreach ($pairs as $pair) {
                // Find the "=" that splits the name from the value.
                $equalsAt = strpos($pair, '=');
                // A pair with no "=" has no value to hide.
                if ($equalsAt === false) {
                    $clean[] = $pair;
                    continue;
                }
                // The name, decoded and lower-cased, so %6bey and KEY are caught.
                $name = strtolower(rawurldecode(substr($pair, 0, $equalsAt)));
                // Hide the value of a secret name.
                if (in_array($name, $names, true)) {
                    $clean[] = substr($pair, 0, $equalsAt) . '=' . self::MASK;
                } else {
                    $clean[] = $pair;
                }
            }
            // Put the URL back together.
            $url = $base . '?' . implode('&', $clean);
        }
        // Hide a password or token written before an "@" in the host part.
        $url = (string) preg_replace('~^([a-z][a-z0-9+.\-]*://)[^/?#@]*@~i', '$1' . self::MASK . '@', $url);
        // Finally hide any known credential value, then restore the fragment (also scrubbed).
        return $this->text($url . $fragment);
    }

    /**
     * Hides secret header values.
     *
     * @param array<string,string> $headers Header name => value.
     * @param list<string> $credentialHeaders Extra header names that hold credentials.
     * @return array<string,string> The same headers with secret values replaced.
     */
    public function headers(array $headers, array $credentialHeaders = []): array
    {
        // Names are compared in lower case.
        $secretNames = self::SECRET_HEADERS;
        // Add the extra names.
        foreach ($credentialHeaders as $name) {
            // Lower-case each one.
            $secretNames[] = strtolower($name);
        }
        // Collect the cleaned headers.
        $clean = [];
        // Look at each header in turn.
        foreach ($headers as $name => $value) {
            // Header names are text even when PHP turned a numeric one into an int.
            $nameText = (string) $name;
            // A secret header loses its whole value.
            if (in_array(strtolower($nameText), $secretNames, true)) {
                $clean[$nameText] = self::MASK;
            } else {
                // Other headers still lose any known credential value.
                $clean[$nameText] = $this->text($value);
            }
        }
        // Return the cleaned list.
        return $clean;
    }

    /**
     * Makes free text that may quote data safe to store or log (an exception message, a job error): known credential
     * values are hidden wherever they appear, and every web address in the text loses its user info, its query string
     * and its fragment (a provider key can sit in any of them, and a key the redactor does not know by name still goes).
     *
     * Redact BEFORE shortening, so a cut can never leave half a secret behind.
     *
     * @param string $text Any text that may quote an address or a secret.
     * @return string The text that is safe to store or log.
     */
    public function message(string $text): string
    {
        // Known values first, wherever they appear.
        $clean = $this->text($text);
        // Then every address: user info out, and the query and fragment cut off whole. Docs: https://www.php.net/manual/en/function.preg-replace-callback.php
        $result = preg_replace_callback(
            '~[a-z][a-z0-9+.\-]*://[^\s"\'<>]+~i',
            function (array $found): string {
                $address = $this->url($found[0]);
                $cut = strcspn($address, '?#');
                if ($cut < strlen($address)) {
                    return substr($address, 0, $cut) . '?' . self::MASK;
                }
                return $address;
            },
            $clean
        );
        // The pattern failed: keep nothing from the text.
        if ($result === null) {
            return self::MASK;
        }
        return $result;
    }

    /**
     * Replaces every known credential value in free text.
     *
     * @param string $text Any text that may be logged or stored.
     * @return string The text with known credential values replaced.
     */
    public function text(string $text): string
    {
        // Replace the longest values first. Docs: https://www.php.net/manual/en/function.str-replace.php
        foreach ($this->secrets as $secret) {
            $text = str_replace($secret, self::MASK, $text);
        }
        // Hand back the cleaned text.
        return $text;
    }
}
