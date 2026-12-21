<?php
/**
 * The parts of a Cache-Control header the collector obeys (collector design section 1, FETCH-ETIQUETTE section 6).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Immutable result of reading Cache-Control. Only no-store, no-cache and max-age matter to us.
 * Docs: https://www.rfc-editor.org/rfc/rfc9111#section-5.2
 */
final readonly class CacheControl
{
    /**
     * The longest freshness ever believed: 30 days, in seconds.
     */
    public const MAX_AGE_CEILING = 2592000;

    /**
     * @param bool $noStore True when the provider says not to keep the reply at all.
     * @param bool $noCache True when the reply must be re-checked before every reuse.
     * @param int|null $maxAgeSeconds How long the reply stays fresh, or null when not given (or not understood).
     */
    public function __construct(
        public bool $noStore, // do not keep
        public bool $noCache, // always re-check
        public ?int $maxAgeSeconds // freshness lifetime
    ) {
    }

    /**
     * @param string|null $header The header text (several headers already joined with commas), or null when absent.
     * @return self What the header asks for.
     */
    public static function fromHeader(?string $header): self
    {
        // No header: nothing is asked for.
        if ($header === null) {
            return new self(false, false, null);
        }
        // The flags and the age found so far.
        $noStore = false;
        $noCache = false;
        $maxAge = null;
        // Directives are separated by commas.
        foreach (explode(',', $header) as $part) {
            // Split a directive into its name and optional value.
            $pieces = explode('=', trim($part), 2);
            // Names are case-insensitive.
            $name = strtolower(trim($pieces[0]));
            // The value, without quotes, when there is one.
            $value = '';
            if (isset($pieces[1])) {
                $value = trim($pieces[1], " \t\"");
            }
            // Do not keep the reply.
            if ($name === 'no-store') {
                $noStore = true;
            }
            // Re-check before each reuse.
            if ($name === 'no-cache') {
                $noCache = true;
            }
            // Freshness lifetime: digits only; the first valid one wins.
            if ($name === 'max-age' && $maxAge === null && $value !== '' && ctype_digit($value)) {
                // Very long digit strings are "very long".
                if (strlen($value) > 9) {
                    $maxAge = self::MAX_AGE_CEILING;
                } else {
                    $maxAge = min((int) $value, self::MAX_AGE_CEILING);
                }
            }
        }
        // Done.
        return new self($noStore, $noCache, $maxAge);
    }
}
