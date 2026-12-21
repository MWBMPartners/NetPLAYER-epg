<?php
/**
 * Tests for SourceRegisterChecker: the shape rules for config/sources/register.json (collector design, build step 2).
 *
 * Made-up data only (B5), except the last test, which reads the real register and the real docs/sources folder.
 * PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Collector\SourceRegisterChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks good and bad registers.
 */
final class SourceRegisterCheckerTest extends TestCase
{
    /**
     * The one document name the test registers use.
     */
    private const DOC_FILE = 'example-provider.md';

    /**
     * A correct entry that the bad-case tests change one key at a time.
     *
     * @return array<string,mixed> The entry.
     */
    private function validEntry(): array
    {
        // A made-up, not-signed-off source. Hosts are example names only.
        return [
            'id' => 'example-provider',
            'name' => 'Example provider',
            'tier' => 3,
            'signed_off' => false,
            'signed_off_by' => null,
            'signed_off_on' => null,
            'enabled' => false,
            'source_doc' => 'docs/sources/example-provider.md',
            'terms_url' => null,
            'hosts' => ['guide.example.com'],
            'http_hosts' => null,
            'auth_hosts' => null,
            'min_gap_ms' => 10000,
            'daily_budget' => null,
            'max_bytes' => null,
            'redact_params' => null,
        ];
    }

    /**
     * Wrap entries in the register shape.
     *
     * @param list<array<string,mixed>> $entries The entries.
     * @return array<string,mixed> The register.
     */
    private function register(array $entries): array
    {
        // The top-level object holds one key.
        return ['sources' => $entries];
    }

    /**
     * Run the checker on one entry, with the example document present.
     *
     * @param array<string,mixed> $entry The entry.
     * @return list<string> Problems found.
     */
    private function problemsFor(array $entry): array
    {
        // Check the register holding just this entry.
        return (new SourceRegisterChecker())->check($this->register([$entry]), [self::DOC_FILE]);
    }

    /**
     * A correct register has no problems.
     */
    public function testValidRegisterPasses(): void
    {
        // Nothing should be reported.
        $this->assertSame([], $this->problemsFor($this->validEntry()));
    }

    /**
     * A register with no sources list is refused.
     */
    public function testNonObjectRegisterIsRefused(): void
    {
        // A plain string is not a register.
        $problems = (new SourceRegisterChecker())->check('not a register', []);
        // One problem, about the shape.
        $this->assertCount(1, $problems);
        $this->assertStringContainsString('JSON object', $problems[0]);
    }

    /**
     * A register with an unknown top-level key is refused.
     */
    public function testUnknownTopLevelKeyIsRefused(): void
    {
        // Add a stray key next to sources.
        $register = $this->register([$this->validEntry()]);
        $register['extra'] = true;
        // Check it.
        $problems = (new SourceRegisterChecker())->check($register, [self::DOC_FILE]);
        // The stray key is named.
        $this->assertStringContainsString('"extra"', implode("\n", $problems));
    }

    /**
     * Two entries with the same id are refused.
     */
    public function testDuplicateIdIsRefused(): void
    {
        // Two copies of one entry (the same document too, so only the id differs by intent below).
        $first = $this->validEntry();
        $second = $this->validEntry();
        // Same id on purpose.
        $second['source_doc'] = 'docs/sources/example-provider.md';
        // Check both together.
        $problems = (new SourceRegisterChecker())->check($this->register([$first, $second]), [self::DOC_FILE]);
        // The duplicate id is named.
        $this->assertStringContainsString('"example-provider" is used more than once', implode("\n", $problems));
    }

    /**
     * A document with no entry is refused.
     */
    public function testDocumentWithoutEntryIsRefused(): void
    {
        // The register is empty but a document exists.
        $problems = (new SourceRegisterChecker())->check($this->register([]), [self::DOC_FILE]);
        // The missing entry is named.
        $this->assertStringContainsString('No register entry points at docs/sources/example-provider.md', implode("\n", $problems));
    }

    /**
     * An entry pointing at a document that does not exist is refused.
     */
    public function testMissingDocumentIsRefused(): void
    {
        // Check against an empty docs folder.
        $problems = (new SourceRegisterChecker())->check($this->register([$this->validEntry()]), []);
        // The missing file is named.
        $this->assertStringContainsString('which does not exist', implode("\n", $problems));
    }

    /**
     * A missing required key is refused.
     */
    public function testMissingKeyIsRefused(): void
    {
        // Remove one required key.
        $entry = $this->validEntry();
        unset($entry['terms_url']);
        // The missing key is named.
        $this->assertStringContainsString('missing "terms_url"', implode("\n", $this->problemsFor($entry)));
    }

    /**
     * Every bad value, one key at a time, is refused with a message naming the problem.
     *
     * @param array<string,mixed> $changes Keys to change in the valid entry.
     * @param string $fragment Text the message must contain.
     */
    #[DataProvider('badEntries')]
    public function testBadEntryIsRefused(array $changes, string $fragment): void
    {
        // Start from a valid entry and apply the change.
        $entry = array_merge($this->validEntry(), $changes);
        // Some problem must mention the fragment.
        $problems = $this->problemsFor($entry);
        $this->assertNotSame([], $problems);
        $this->assertStringContainsString($fragment, implode("\n", $problems));
    }

    /**
     * Bad changes to a valid entry: each row is the changed keys and the text the message must contain.
     *
     * @return array<string,array{0:array<string,mixed>,1:string}> Name => [changes, fragment].
     */
    public static function badEntries(): array
    {
        // Each case.
        return [
            'tier 4' => [['tier' => 4], 'bad "tier"'],
            'tier as text' => [['tier' => '1'], 'bad "tier"'],
            'bad id capitals' => [['id' => 'Example'], 'bad "id"'],
            'empty name' => [['name' => ' '], 'needs a "name"'],
            'signed_off as text' => [['signed_off' => 'no'], 'bad "signed_off"'],
            'enabled as text' => [['enabled' => 'yes'], 'bad "enabled"'],
            'not signed off but enabled' => [['enabled' => true, 'hosts' => ['guide.example.com']], '"enabled" must be false'],
            'not signed off but has sign-off name' => [['signed_off_by' => 'Someone'], 'must be null'],
            'signed off without date' => [['signed_off' => true, 'signed_off_by' => 'Someone'], 'no "signed_off_by" or "signed_off_on"'],
            'impossible sign-off date' => [['signed_off' => true, 'signed_off_by' => 'Someone', 'signed_off_on' => '2026-02-30'], 'bad "signed_off_on"'],
            'sign-off date wrong shape' => [['signed_off_on' => '21/12/2026'], 'bad "signed_off_on"'],
            'host with scheme' => [['hosts' => ['https://guide.example.com']], 'bad host'],
            'host with port' => [['hosts' => ['guide.example.com:443']], 'bad host'],
            'host with path' => [['hosts' => ['guide.example.com/a']], 'bad host'],
            'host as IP address' => [['hosts' => ['192.0.2.10']], 'bad host'],
            'host with capitals' => [['hosts' => ['Guide.example.com']], 'bad host'],
            'host without a dot' => [['hosts' => ['localhost']], 'bad host'],
            'duplicate host' => [['hosts' => ['guide.example.com', 'guide.example.com']], 'twice'],
            'hosts not a list' => [['hosts' => 'guide.example.com'], 'bad "hosts"'],
            'enabled with no hosts' => [['enabled' => true, 'signed_off' => true, 'signed_off_by' => 'Someone', 'signed_off_on' => '2026-12-21', 'hosts' => []], 'no "hosts"'],
            'http hosts present' => [['http_hosts' => ['guide.example.com']], 'Only https is allowed'],
            'auth host not in hosts' => [['auth_hosts' => ['other.example.com']], 'not in "hosts"'],
            'terms url plain http' => [['terms_url' => 'http://terms.example.com/a'], 'bad "terms_url"'],
            'terms url not a URL' => [['terms_url' => 'terms.example.com'], 'bad "terms_url"'],
            'terms url with user info' => [['terms_url' => 'https://user@terms.example.com/a'], 'bad "terms_url"'],
            'gap below floor' => [['min_gap_ms' => 500], 'bad "min_gap_ms"'],
            'gap as text' => [['min_gap_ms' => '10000'], 'bad "min_gap_ms"'],
            'budget zero' => [['daily_budget' => 0], 'bad "daily_budget"'],
            'max bytes as text' => [['max_bytes' => '1000'], 'bad "max_bytes"'],
            'redact param empty' => [['redact_params' => ['']], 'bad "redact_params"'],
            'unknown key' => [['sneaky' => 1], 'unknown key "sneaky"'],
            'source_doc outside folder' => [['source_doc' => '../secret.md'], 'bad "source_doc"'],
        ];
    }

    /**
     * A valid enabled source passes once it is signed off, with a name and date.
     */
    public function testSignedOffEnabledSourcePasses(): void
    {
        // Sign off and enable.
        $entry = $this->validEntry();
        $entry['signed_off'] = true;
        $entry['signed_off_by'] = 'Example Owner';
        $entry['signed_off_on'] = '2026-12-21';
        $entry['enabled'] = true;
        // Nothing should be reported.
        $this->assertSame([], $this->problemsFor($entry));
    }

    /**
     * Two entries may not share one document.
     */
    public function testTwoEntriesForOneDocumentAreRefused(): void
    {
        // Two different ids, same document.
        $first = $this->validEntry();
        $second = $this->validEntry();
        $second['id'] = 'example-other';
        // Check both.
        $problems = (new SourceRegisterChecker())->check($this->register([$first, $second]), [self::DOC_FILE]);
        // The shared document is named.
        $this->assertStringContainsString('More than one entry points at docs/sources/example-provider.md', implode("\n", $problems));
    }

    /**
     * The real register and the real docs/sources folder pass the checker.
     */
    public function testShippedRegisterMatchesDocs(): void
    {
        // The project root, from this test file's folder.
        $root = dirname(__DIR__, 3);
        // Read the real register.
        $json = file_get_contents($root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'sources' . DIRECTORY_SEPARATOR . 'register.json');
        $this->assertIsString($json);
        $register = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        // Every .md in docs/sources except the index.
        $docFiles = [];
        foreach (glob($root . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'sources' . DIRECTORY_SEPARATOR . '*.md') ?: [] as $path) {
            // Skip the index file.
            if (basename($path) !== 'README.md') {
                $docFiles[] = basename($path);
            }
        }
        // Check it; nothing should be reported.
        $this->assertSame([], (new SourceRegisterChecker())->check($register, $docFiles));
    }
}
