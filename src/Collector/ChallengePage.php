<?php
/**
 * Spots a "are you a robot" page in place of the data we asked for (collector design section 1, FETCH-ETIQUETTE section 7).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Pure helper. A challenge page is a reply that is HTML when we did not ask for HTML, or that holds one of the
 * code-listed marker phrases. The marker search only runs when the reply is not clearly one of the data types we
 * expected, so a programme description that happens to say "captcha" can never switch a provider off.
 */
final class ChallengePage
{
    /**
     * Phrases (lower case) that give a challenge page away.
     */
    private const MARKERS = ['captcha', 'cf-chl', 'are you a robot', 'verify you are human'];

    /**
     * How many bytes at the start of the body are searched.
     */
    private const SCAN_BYTES = 65536;

    /**
     * @param string|null $contentType The Content-Type header, or null when missing.
     * @param string $body The reply body.
     * @param list<string> $expectedTypes Media types the caller expects (for example application/xml); empty means "not stated".
     * @return bool True when the reply looks like a challenge page.
     */
    public static function detect(?string $contentType, string $body, array $expectedTypes): bool
    {
        // The media type only, lower case, without parameters such as charset.
        $media = '';
        if ($contentType !== null) {
            $media = strtolower(trim(explode(';', $contentType)[0]));
        }
        // Lower-case the expected list once.
        $expected = [];
        foreach ($expectedTypes as $type) {
            $expected[] = strtolower($type);
        }
        // HTML that was not asked for is a challenge page.
        if ($media === 'text/html' && $expected !== [] && !in_array('text/html', $expected, true)) {
            return true;
        }
        // A reply of an expected, non-HTML data type is data, whatever words it contains.
        if ($media !== '' && $media !== 'text/html' && in_array($media, $expected, true)) {
            return false;
        }
        // Otherwise look for the marker phrases near the start of the body.
        $head = strtolower(substr($body, 0, self::SCAN_BYTES));
        // Any marker is enough.
        foreach (self::MARKERS as $marker) {
            // Plain substring search.
            if (str_contains($head, $marker)) {
                return true;
            }
        }
        // Nothing suspicious.
        return false;
    }
}
