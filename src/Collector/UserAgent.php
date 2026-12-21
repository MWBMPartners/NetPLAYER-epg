<?php
/**
 * Who we say we are to providers (D-019, docs/FETCH-ETIQUETTE.md section 2).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Version;

/**
 * The User-Agent header value: NetPLAYER-EPG/<version> (+<contact page>; <contact mailbox>).
 * The constructor throws on a missing or placeholder contact, so no request can be sent without a real one.
 */
final class UserAgent
{
    /**
     * Host names and endings that are placeholders, never real contacts (RFC 2606: https://www.rfc-editor.org/rfc/rfc2606).
     */
    private const PLACEHOLDER_ENDINGS = ['invalid', 'test', 'localhost', 'example'];

    /**
     * @var string The finished header value.
     */
    private readonly string $value;

    /**
     * @param string $contactUrl Contact web page, https only.
     * @param string $contactMailbox Role mailbox that a person reads.
     * @param string $version The collector version.
     * @throws InvalidArgumentException When a contact is missing, malformed or a placeholder.
     */
    public function __construct(string $contactUrl, string $contactMailbox, string $version = Version::CURRENT)
    {
        // Both contact values must be present.
        if ($contactUrl === '' || $contactMailbox === '') {
            throw new InvalidArgumentException('The User-Agent contact page and mailbox must both be set.');
        }
        // Characters that would break the header or its brackets are refused.
        if (preg_match('/[\x00-\x20\x7f-\xff;()\\\\]/', $contactUrl . $contactMailbox) === 1) {
            throw new InvalidArgumentException('The User-Agent contact holds a space, control character, bracket, semicolon or backslash.');
        }
        // Split the URL to look at its scheme and host. Docs: https://www.php.net/manual/en/function.parse-url.php
        $parts = parse_url($contactUrl);
        // A URL that does not parse is refused.
        if ($parts === false) {
            throw new InvalidArgumentException('The User-Agent contact page is not a valid URL.');
        }
        // Only https is allowed for the contact page.
        if (!isset($parts['scheme']) || strtolower($parts['scheme']) !== 'https') {
            throw new InvalidArgumentException('The User-Agent contact page must start with https://.');
        }
        // A host is needed.
        if (!isset($parts['host']) || $parts['host'] === '') {
            throw new InvalidArgumentException('The User-Agent contact page has no host name.');
        }
        // The mailbox must be a valid address. Docs: https://www.php.net/manual/en/filter.filters.validate.php
        if (filter_var($contactMailbox, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('The User-Agent contact mailbox is not a valid email address.');
        }
        // The page host must not be a placeholder.
        if (self::isPlaceholderHost($parts['host'])) {
            throw new InvalidArgumentException('The User-Agent contact page uses a placeholder host (example, .invalid, .test or localhost).');
        }
        // Find the part of the mailbox after the last "@".
        $domain = substr($contactMailbox, (int) strrpos($contactMailbox, '@') + 1);
        // The mailbox domain must not be a placeholder either.
        if (self::isPlaceholderHost($domain)) {
            throw new InvalidArgumentException('The User-Agent contact mailbox uses a placeholder domain (example, .invalid, .test or localhost).');
        }
        // Build the header value in the fixed shape.
        $this->value = 'NetPLAYER-EPG/' . $version . ' (+' . $contactUrl . '; ' . $contactMailbox . ')';
    }

    /**
     * Builds the User-Agent from the settings in config/collector.php.
     *
     * @param array<mixed> $config Settings with the keys contact_url and contact_mailbox.
     * @throws InvalidArgumentException When a key is missing or is not text, or the values are refused.
     */
    public static function fromConfig(array $config): self
    {
        // Read the page, treating anything that is not text as missing.
        $url = '';
        // Only a string counts.
        if (isset($config['contact_url']) && is_string($config['contact_url'])) {
            $url = $config['contact_url'];
        }
        // Read the mailbox the same way.
        $mailbox = '';
        // Only a string counts.
        if (isset($config['contact_mailbox']) && is_string($config['contact_mailbox'])) {
            $mailbox = $config['contact_mailbox'];
        }
        // The constructor does all the checking.
        return new self($url, $mailbox);
    }

    /**
     * @return string The header value to send.
     */
    public function toString(): string
    {
        // Hand back the stored value.
        return $this->value;
    }

    /**
     * @param string $host A host name or mail domain.
     * @return bool True when it is a reserved placeholder name.
     */
    private static function isPlaceholderHost(string $host): bool
    {
        // Compare in lower case without a trailing dot.
        $labels = explode('.', rtrim(strtolower($host), '.'));
        // Any label called "example" (example.org, a.example.com, example.co.uk) is a placeholder.
        if (in_array('example', $labels, true)) {
            return true;
        }
        // The last label (the ending) must not be a reserved one.
        return in_array(end($labels), self::PLACEHOLDER_ENDINGS, true);
    }
}
