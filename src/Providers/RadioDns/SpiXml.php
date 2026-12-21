<?php
/**
 * Safe XML loading for RadioDNS SPI replies (docs/COLLECTOR-DESIGN.md section 5, threat model T6).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Providers\RadioDns;

use DOMDocument;
use DOMElement;
use DOMNode;
use NetPlayerEpg\Collector\ParsedDayInvalid;

/**
 * Turns an untrusted reply body into a DOM tree without ever letting the reply load anything.
 *
 * Rules, in order: a size cap; no NUL bytes (blocks UTF-16 tricks that hide a DOCTYPE); any DOCTYPE or ENTITY
 * text is refused before libxml sees the body; libxml gets LIBXML_NONET (never touch the network) and, where the
 * constant exists, LIBXML_NO_XXE; neither LIBXML_NOENT nor LIBXML_DTDLOAD is ever passed, so entities are not
 * substituted and no DTD is read; a DOCTYPE node in the result is refused as a last check.
 * Docs: https://www.php.net/manual/en/libxml.constants.php
 * and https://www.php.net/manual/en/domdocument.loadxml.php
 *
 * Every refusal is a `ParsedDayInvalid` with a fixed message: nothing from the body is copied into it.
 */
final class SpiXml
{
    /** Default size cap for one reply, in bytes (4 MiB). */
    public const DEFAULT_MAX_BYTES = 4194304;

    /**
     * @param string $body     The reply body.
     * @param int    $maxBytes The most bytes accepted.
     * @return DOMDocument The parsed document.
     * @throws ParsedDayInvalid When the body is too big, hostile or not well-formed XML.
     */
    public static function load(string $body, int $maxBytes = self::DEFAULT_MAX_BYTES): DOMDocument
    {
        // Size first: it is the cheapest check and bounds the work of all the others.
        if (strlen($body) > $maxBytes) {
            throw new ParsedDayInvalid('The reply is larger than the size cap.');
        }
        // A NUL byte means UTF-16 or binary; the text checks below would be blind to it.
        if (str_contains($body, "\0")) {
            throw new ParsedDayInvalid('The reply is not UTF-8 XML.');
        }
        // Any DTD or entity declaration is refused outright, whatever it declares (case-insensitive).
        if (preg_match('/<!\s*(DOCTYPE|ENTITY|ELEMENT|ATTLIST|NOTATION)/i', $body) === 1) {
            throw new ParsedDayInvalid('The reply holds a DTD or entity declaration, which is refused.');
        }
        $flags = LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING; // never fetch, stay quiet
        // LIBXML_NO_XXE exists from PHP 8.4 (libxml 2.13); older builds rely on the checks above.
        if (defined('LIBXML_NO_XXE')) {
            $flags = $flags | (int) constant('LIBXML_NO_XXE');
        }
        $previous = libxml_use_internal_errors(true); // keep libxml from printing; restored below
        try {
            $document = new DOMDocument();
            $document->resolveExternals = false; // belt and braces: never resolve external things
            $document->substituteEntities = false; // never substitute entities
            $loaded = $document->loadXML($body, $flags);
        } finally {
            libxml_clear_errors(); // the messages could quote the body, so drop them
            libxml_use_internal_errors($previous);
        }
        if ($loaded === false) {
            throw new ParsedDayInvalid('The reply is not well-formed XML.');
        }
        // Last check: a DOCTYPE node should be impossible here.
        if ($document->doctype !== null) {
            throw new ParsedDayInvalid('The reply holds a DTD, which is refused.');
        }
        return $document;
    }

    /**
     * @param DOMNode $parent A node.
     * @param string  $name   An element local name (any namespace).
     * @return list<DOMElement> The direct child elements with that local name, in order.
     */
    public static function children(DOMNode $parent, string $name): array
    {
        $found = []; // matching children
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $name) {
                $found[] = $child;
            }
        }
        return $found;
    }

    /**
     * @param DOMNode $parent A node.
     * @param string  $name   An element local name (any namespace).
     * @return string|null Trimmed text of the first such child, or null when absent or empty.
     */
    public static function childText(DOMNode $parent, string $name): ?string
    {
        foreach (self::children($parent, $name) as $child) {
            $text = trim($child->textContent); // element text without padding
            if ($text !== '') {
                return $text;
            }
        }
        return null;
    }
}
