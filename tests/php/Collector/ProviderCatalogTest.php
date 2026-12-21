<?php
/**
 * Proves the gates a provider must pass before the collector may run it (collector design sections 2 and 5).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Collector\ProviderCatalog;
use PHPUnit\Framework\TestCase;

final class ProviderCatalogTest extends TestCase
{
    /**
     * @param array<string, mixed> $changes Values that replace the ones of a fully signed-off entry.
     * @return array<string, mixed> A register entry.
     */
    private function entry(array $changes = []): array
    {
        return array_merge([
            'id' => 'prov-a',
            'name' => 'Made-up provider',
            'tier' => 2,
            'signed_off' => true,
            'signed_off_by' => 'Made Up',
            'signed_off_on' => '2026-12-01',
            'enabled' => true,
            'source_doc' => 'docs/sources/prov-a.md',
            'terms_url' => 'https://feed.test.invalid/terms',
            'hosts' => ['feed.test.invalid'],
            'http_hosts' => null,
            'auth_hosts' => null,
            'min_gap_ms' => 6000,
            'daily_budget' => 500,
            'max_bytes' => 2000000,
            'redact_params' => ['apikey'],
        ], $changes);
    }

    /**
     * @param array<string, mixed> $entry One entry.
     * @return ProviderCatalog The catalog built from it, with an adapter and a source row for `prov-a`.
     */
    private function catalogFor(array $entry): ProviderCatalog
    {
        return ProviderCatalog::fromRegister(['sources' => [$entry]], ['prov-a' => 7], ['prov-a']);
    }

    /** A fully signed-off, enabled provider with host and budget becomes usable, with its own limits. */
    public function testUsableProvider(): void
    {
        $catalog = $this->catalogFor($this->entry());
        $ref = $catalog->byCode('prov-a');
        self::assertNotNull($ref);
        self::assertSame(7, $ref->sourceId);
        self::assertSame(500, $ref->dailyBudget);
        self::assertSame(6000, $ref->minGapMs);
        self::assertSame(2000000, $ref->policy->maxBytes);
        self::assertSame(['apikey'], $ref->policy->redactParams);
        self::assertSame($ref, $catalog->bySourceId(7));
        self::assertSame(['prov-a'], $catalog->signedOffCodes());
        self::assertSame([], $catalog->skipped());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> Entry changes and the reason they cause. */
    public static function refusals(): array
    {
        return [
            'not signed off' => [['signed_off' => false], 'not_signed_off'],
            'sign-off without a name' => [['signed_off_by' => null], 'not_signed_off'],
            'sign-off without a date' => [['signed_off_on' => null], 'not_signed_off'],
            'switched off in the register' => [['enabled' => false], 'register_disabled'],
            'no hosts' => [['hosts' => []], 'no_hosts'],
            'hosts missing' => [['hosts' => null], 'no_hosts'],
            'no daily budget' => [['daily_budget' => null], 'no_daily_budget'],
            'zero daily budget' => [['daily_budget' => 0], 'no_daily_budget'],
            'budget as text' => [['daily_budget' => '500'], 'no_daily_budget'],
            'bad tier' => [['tier' => 9], 'bad_policy'],
        ];
    }

    /**
     * @param array<string, mixed> $changes What to change in a good entry.
     * @param string               $reason  The reason the provider must be refused for.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testRefusals(array $changes, string $reason): void
    {
        $catalog = $this->catalogFor($this->entry($changes));
        self::assertNull($catalog->byCode('prov-a'));
        self::assertSame(['prov-a' => $reason], $catalog->skipped());
        self::assertSame([], $catalog->signedOffCodes());
    }

    /** No adapter, or no `sources` row, also means no run. */
    public function testNoAdapterAndNoSourceRow(): void
    {
        $noAdapter = ProviderCatalog::fromRegister(['sources' => [$this->entry()]], ['prov-a' => 7], []);
        self::assertSame(['prov-a' => 'no_adapter'], $noAdapter->skipped());
        $noRow = ProviderCatalog::fromRegister(['sources' => [$this->entry()]], [], ['prov-a']);
        self::assertSame(['prov-a' => 'no_source_row'], $noRow->skipped());
    }

    /** Missing limits take the safe defaults: the tier's own gap, a 1 MiB cap, no extra hosts. */
    public function testDefaults(): void
    {
        $catalog = $this->catalogFor($this->entry(['min_gap_ms' => null, 'max_bytes' => null, 'redact_params' => null]));
        $ref = $catalog->byCode('prov-a');
        self::assertNotNull($ref);
        self::assertSame(0, $ref->minGapMs);
        self::assertSame(ProviderCatalog::DEFAULT_MAX_BYTES, $ref->policy->maxBytes);
        self::assertSame([], $ref->policy->redactParams);
        self::assertSame([], $ref->policy->httpHosts);
        self::assertSame([], $ref->policy->authHosts);
    }

    /** A register that is not a "sources" list is refused, and an entry with no code is ignored. */
    public function testBadRegister(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ProviderCatalog::fromRegister(['other' => []], [], []);
    }

    /** An entry without a code is skipped without a crash. */
    public function testEntryWithoutCode(): void
    {
        $catalog = ProviderCatalog::fromRegister(['sources' => [['name' => 'No code'], 'junk']], [], []);
        self::assertSame([], $catalog->all());
        self::assertSame([], $catalog->skipped());
    }
}
