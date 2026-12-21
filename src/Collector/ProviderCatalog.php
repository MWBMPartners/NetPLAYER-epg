<?php
/**
 * The providers the collector may run, built from the source register (collector design section 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use InvalidArgumentException;

/**
 * Holds one ProviderRef for every provider that passes every gate, and a reason for every one that does not.
 *
 * A provider runs only when ALL of these hold (settings may make it slower or smaller, never faster or larger):
 * 1. the register entry says `signed_off` and names who signed it off and when;
 * 2. the register entry says `enabled`;
 * 3. an adapter exists for it;
 * 4. a `sources` row with the same code exists (the admin switch and the job rows need it);
 * 5. it lists at least one host;
 * 6. it has a `daily_budget` of 1 or more. CHOICE: a provider with no budget is REFUSED, not given a default,
 *    because a budget is the one number that stops a mistake becoming a flood (FETCH-ETIQUETTE section 3).
 *
 * The admin switch, the file switch and the legal hold are checked later, on every claim and request, by ProviderSwitch.
 */
final class ProviderCatalog
{
    /**
     * Body cap used when the register gives none (1 MiB, the smallest cap in use, so the default errs on the safe side).
     */
    public const DEFAULT_MAX_BYTES = 1048576;

    /**
     * Connect timeout from FETCH-ETIQUETTE section 3 (10 seconds).
     */
    public const CONNECT_TIMEOUT_MS = 10000;

    /**
     * Request timeout from FETCH-ETIQUETTE section 3 (30 seconds).
     */
    public const REQUEST_TIMEOUT_MS = 30000;

    /**
     * Redirect limit (the host policy lowers it to 3 at most).
     */
    public const MAX_REDIRECTS = 3;

    /**
     * @var array<string, ProviderRef> Usable providers by code.
     */
    private array $byCode = [];

    /**
     * @var array<int, ProviderRef> Usable providers by `sources.id`.
     */
    private array $bySourceId = [];

    /**
     * @param list<ProviderRef>     $refs    The usable providers.
     * @param array<string, string> $skipped Code => short reason for every register entry that is not usable.
     */
    public function __construct(array $refs, private readonly array $skipped = [])
    {
        foreach ($refs as $ref) {
            $this->byCode[$ref->code] = $ref;
            $this->bySourceId[$ref->sourceId] = $ref;
        }
    }

    /**
     * Builds the catalog from the decoded register.
     *
     * @param mixed                $register     The decoded `register.json`.
     * @param array<string, int>   $sourceIds    `sources.code` => `sources.id`.
     * @param list<string>         $adapterCodes Codes the ProviderRegistry holds.
     * @return self The catalog.
     * @throws InvalidArgumentException When the register is not an object with a "sources" list.
     */
    public static function fromRegister(mixed $register, array $sourceIds, array $adapterCodes): self
    {
        if (!is_array($register) || !isset($register['sources']) || !is_array($register['sources'])) {
            throw new InvalidArgumentException('The source register must hold a "sources" list.');
        }
        $refs = []; // usable providers
        $skipped = []; // code => reason
        foreach ($register['sources'] as $entry) {
            if (!is_array($entry) || !isset($entry['id']) || !is_string($entry['id']) || $entry['id'] === '') {
                continue; // a malformed entry has no code to report under; bin/check-source-register.php catches it
            }
            $code = $entry['id'];
            $reason = self::refusal($entry, $code, $sourceIds, $adapterCodes);
            if ($reason !== null) {
                $skipped[$code] = $reason;
                continue;
            }
            $built = self::build($entry, $code, $sourceIds[$code]);
            if ($built instanceof ProviderRef) {
                $refs[] = $built;
            } else {
                $skipped[$code] = $built;
            }
        }
        return new self($refs, $skipped);
    }

    /**
     * @return list<ProviderRef> Every usable provider, in code order.
     */
    public function all(): array
    {
        $codes = array_keys($this->byCode);
        sort($codes);
        $out = [];
        foreach ($codes as $code) {
            $out[] = $this->byCode[(string) $code];
        }
        return $out;
    }

    /**
     * @param string $code The provider code.
     * @return ProviderRef|null The provider, or null when it is not usable.
     */
    public function byCode(string $code): ?ProviderRef
    {
        if (!array_key_exists($code, $this->byCode)) {
            return null;
        }
        return $this->byCode[$code];
    }

    /**
     * @param int $sourceId The `sources.id`.
     * @return ProviderRef|null The provider, or null when it is not usable.
     */
    public function bySourceId(int $sourceId): ?ProviderRef
    {
        if (!array_key_exists($sourceId, $this->bySourceId)) {
            return null;
        }
        return $this->bySourceId[$sourceId];
    }

    /**
     * @return list<string> Codes of the usable providers, for ProviderSwitch.
     */
    public function signedOffCodes(): array
    {
        $codes = array_map('strval', array_keys($this->byCode));
        sort($codes);
        return $codes;
    }

    /**
     * @return array<string, string> Code => reason for every register entry that cannot run.
     */
    public function skipped(): array
    {
        return $this->skipped;
    }

    /**
     * @param array<array-key, mixed> $entry        One register entry.
     * @param string                  $code         Its code.
     * @param array<string, int>      $sourceIds    Known `sources` rows.
     * @param list<string>            $adapterCodes Known adapters.
     * @return string|null A short reason it may not run, or null when the gates pass.
     */
    private static function refusal(array $entry, string $code, array $sourceIds, array $adapterCodes): ?string
    {
        if (!isset($entry['signed_off']) || $entry['signed_off'] !== true) {
            return 'not_signed_off';
        }
        // A sign-off with no name or no date is not a sign-off.
        if (!isset($entry['signed_off_by']) || !is_string($entry['signed_off_by']) || $entry['signed_off_by'] === '') {
            return 'not_signed_off';
        }
        if (!isset($entry['signed_off_on']) || !is_string($entry['signed_off_on']) || $entry['signed_off_on'] === '') {
            return 'not_signed_off';
        }
        if (!isset($entry['enabled']) || $entry['enabled'] !== true) {
            return 'register_disabled';
        }
        if (!in_array($code, $adapterCodes, true)) {
            return 'no_adapter';
        }
        if (!array_key_exists($code, $sourceIds)) {
            return 'no_source_row';
        }
        return null;
    }

    /**
     * @param array<array-key, mixed> $entry    One register entry that passed the first gates.
     * @param string                  $code     Its code.
     * @param int                     $sourceId Its `sources.id`.
     * @return ProviderRef|string The provider, or a short refusal reason.
     */
    private static function build(array $entry, string $code, int $sourceId): ProviderRef|string
    {
        $hosts = self::textList($entry, 'hosts');
        if ($hosts === []) {
            return 'no_hosts';
        }
        if (!isset($entry['daily_budget']) || !is_int($entry['daily_budget']) || $entry['daily_budget'] < 1) {
            return 'no_daily_budget';
        }
        $tier = 0; // checked by ProviderRef
        if (isset($entry['tier']) && is_int($entry['tier'])) {
            $tier = $entry['tier'];
        }
        $minGap = 0; // 0 lets the tier's own default gap apply
        if (isset($entry['min_gap_ms']) && is_int($entry['min_gap_ms']) && $entry['min_gap_ms'] > 0) {
            $minGap = $entry['min_gap_ms'];
        }
        $maxBytes = self::DEFAULT_MAX_BYTES;
        if (isset($entry['max_bytes']) && is_int($entry['max_bytes']) && $entry['max_bytes'] > 0) {
            $maxBytes = $entry['max_bytes'];
        }
        try {
            $policy = new HostPolicy(
                $hosts,
                self::textList($entry, 'http_hosts'),
                self::textList($entry, 'auth_hosts'),
                $maxBytes,
                self::CONNECT_TIMEOUT_MS,
                self::REQUEST_TIMEOUT_MS,
                self::MAX_REDIRECTS,
                self::textList($entry, 'redact_params')
            );
            return new ProviderRef($sourceId, $code, $tier, $policy, $minGap, $entry['daily_budget']);
        } catch (InvalidArgumentException) {
            return 'bad_policy';
        }
    }

    /**
     * @param array<array-key, mixed> $entry One register entry.
     * @param string                  $key   The key holding a list of text (null or missing means an empty list).
     * @return list<string> The text values; anything that is not text is dropped.
     */
    private static function textList(array $entry, string $key): array
    {
        if (!isset($entry[$key]) || !is_array($entry[$key])) {
            return [];
        }
        $out = [];
        foreach ($entry[$key] as $value) {
            if (is_string($value) && $value !== '') {
                $out[] = $value;
            }
        }
        return $out;
    }
}
