<?php
/**
 * Tests for SafeHttpClient: allowlist, address checks, pinning, redirects, credentials, caps and deadlines.
 *
 * Fakes only: no network and no real waiting. Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use InvalidArgumentException;
use NetPlayerEpg\Collector\HostPolicy;
use NetPlayerEpg\Collector\OutboundRequest;
use NetPlayerEpg\Collector\Redactor;
use NetPlayerEpg\Collector\RequestRefused;
use NetPlayerEpg\Collector\SafeHttpClient;
use NetPlayerEpg\Collector\TransportFailed;
use NetPlayerEpg\Collector\UserAgent;
use NetPlayerEpg\Tests\Collector\Support\ArrayCredentialSource;
use NetPlayerEpg\Tests\Collector\Support\FakeMilliClock;
use NetPlayerEpg\Tests\Collector\Support\FakeReply;
use NetPlayerEpg\Tests\Collector\Support\FakeResolver;
use NetPlayerEpg\Tests\Collector\Support\FakeTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks every rule SafeHttpClient enforces, using only the fakes.
 */
final class SafeHttpClientTest extends TestCase
{
    /**
     * A made-up public IPv4 address for the main test host.
     */
    private const IP_MAIN = '93.184.216.34';

    /**
     * A made-up public IPv4 address for the second test host.
     */
    private const IP_OTHER = '8.8.4.4';

    /**
     * Start time of the fake clock, in Unix milliseconds.
     */
    private const START_MS = 1_800_000_000_000;

    /**
     * @var FakeMilliClock The fake clock.
     */
    private FakeMilliClock $clock;

    /**
     * @var FakeTransport The fake transport.
     */
    private FakeTransport $transport;

    /**
     * @var Redactor The redactor shared with the client.
     */
    private Redactor $redactor;

    /**
     * Builds the clock, transport and redactor afresh for each test.
     */
    protected function setUp(): void
    {
        // Fresh fakes.
        $this->clock = new FakeMilliClock(self::START_MS);
        $this->transport = new FakeTransport($this->clock);
        $this->redactor = new Redactor();
    }

    /**
     * @param array<string,list<string>> $dns Host to addresses map.
     * @param array<string,string> $secrets Credential values by name.
     * @return SafeHttpClient A client over the fakes.
     */
    private function client(array $dns = [], array $secrets = []): SafeHttpClient
    {
        // Default DNS: two public hosts.
        if ($dns === []) {
            $dns = ['feed.test.invalid' => [self::IP_MAIN], 'cdn.test.invalid' => [self::IP_OTHER]];
        }
        // Real UserAgent with made-up contacts.
        $agent = new UserAgent('https://guide-team.org/bot', 'epg@guide-team.org', '9.9.9');
        // Wire it up.
        return new SafeHttpClient($this->transport, new FakeResolver($dns), $this->clock, $agent, $this->redactor, new ArrayCredentialSource($secrets));
    }

    /**
     * @param list<string> $hosts Allowed hosts.
     * @param list<string> $httpHosts Plain-http hosts.
     * @param list<string> $authHosts Credential hosts.
     * @param int $maxRedirects Redirect limit.
     * @return HostPolicy A policy with made-up limits.
     */
    private function policy(array $hosts = ['feed.test.invalid', 'cdn.test.invalid'], array $httpHosts = [], array $authHosts = [], int $maxRedirects = 3): HostPolicy
    {
        // 1 MiB cap, 5 s connect, 30 s transfer.
        return new HostPolicy($hosts, $httpHosts, $authHosts, 1_048_576, 5000, 30000, $maxRedirects, ['sessiontoken']);
    }

    /**
     * @return int A deadline far enough away not to matter.
     */
    private function farDeadline(): int
    {
        // One hour on.
        return self::START_MS + 3_600_000;
    }

    /**
     * @param string $location The Location header value.
     * @param int $status The redirect status.
     * @return FakeReply A redirect reply from the main address.
     */
    private function redirect(string $location, int $status = 302): FakeReply
    {
        // Main address, Location header.
        return new FakeReply($status, ['location' => [$location]], '', self::IP_MAIN);
    }

    /**
     * @param string $reason The expected refusal code.
     * @param callable $call The call that must be refused.
     */
    private function assertRefused(string $reason, callable $call): void
    {
        // Run it.
        try {
            $call();
        } catch (RequestRefused $refused) {
            // The reason code is what matters.
            self::assertSame($reason, $refused->getReason());
            return;
        }
        // No refusal: fail.
        self::fail('Expected a refusal with reason ' . $reason . '.');
    }

    /**
     * A plain request is sent pinned, with our User-Agent, and returns the reply.
     */
    public function testHappyPath(): void
    {
        // One scripted reply.
        $this->transport->script('https://feed.test.invalid/guide.xml', new FakeReply(200, ['content-type' => ['text/xml']], '<tv/>', self::IP_MAIN, 120));
        // Fetch.
        $reply = $this->client()->get(new OutboundRequest('https://feed.test.invalid/guide.xml#frag'), $this->policy(), $this->farDeadline());
        // The answer.
        self::assertSame(200, $reply->status);
        self::assertSame('<tv/>', $reply->body);
        self::assertSame(0, $reply->redirects);
        self::assertNull($reply->permanentRedirectTo);
        self::assertSame(120, $reply->durationMs);
        self::assertSame('text/xml', $reply->firstHeader('Content-Type'));
        self::assertSame('https://feed.test.invalid/guide.xml', $reply->finalUrl);
        // One request, pinned, with the right identity and limits.
        self::assertCount(1, $this->transport->requests);
        $sent = $this->transport->requests[0];
        self::assertSame(self::IP_MAIN, $sent->pinnedIp);
        self::assertSame(443, $sent->port);
        self::assertSame('NetPLAYER-EPG/9.9.9 (+https://guide-team.org/bot; epg@guide-team.org)', $sent->headers['User-Agent']);
        self::assertSame(5000, $sent->connectTimeoutMs);
        self::assertSame(30000, $sent->totalTimeoutMs);
        self::assertSame(1_048_576, $sent->maxBytes);
    }

    /**
     * A host that is not on the list is refused before any lookup or request.
     */
    public function testHostNotOnAllowlistIsRefused(): void
    {
        // Resolves fine, but is not listed.
        $client = $this->client(['other.test.invalid' => [self::IP_MAIN]]);
        // Refused.
        $this->assertRefused('host_not_allowed', fn () => $client->get(new OutboundRequest('https://other.test.invalid/a'), $this->policy(), $this->farDeadline()));
        // Nothing was sent.
        self::assertSame([], $this->transport->requests);
    }

    /**
     * @return array<string,array{0:string,1:string}> URL and expected reason.
     */
    public static function badUrls(): array
    {
        // A selection; UrlPolicy has its own full tests.
        return [
            'http not listed' => ['http://feed.test.invalid/a', 'scheme'],
            'user info' => ['https://user@feed.test.invalid/a', 'user_info'],
            'ip literal' => ['https://93.184.216.34/a', 'ip_literal'],
            'file scheme' => ['file:///etc/passwd', 'scheme'],
            'unlisted port' => ['https://feed.test.invalid:8443/a', 'port'],
        ];
    }

    /**
     * @param string $url The URL.
     * @param string $reason The expected reason code.
     */
    #[DataProvider('badUrls')]
    public function testBadUrlsAreRefusedWithoutARequest(string $url, string $reason): void
    {
        // Refused.
        $this->assertRefused($reason, fn () => $this->client()->get(new OutboundRequest($url), $this->policy(), $this->farDeadline()));
        // Nothing was sent.
        self::assertSame([], $this->transport->requests);
    }

    /**
     * Plain http works only for hosts listed for it.
     */
    public function testPlainHttpAllowedOnlyForListedHost(): void
    {
        // Script the http URL.
        $this->transport->script('http://feed.test.invalid/a', new FakeReply(200, [], 'ok', self::IP_MAIN));
        // Listed: works, and the port is 80.
        $reply = $this->client()->get(new OutboundRequest('http://feed.test.invalid/a'), $this->policy(['feed.test.invalid'], ['feed.test.invalid']), $this->farDeadline());
        self::assertSame(200, $reply->status);
        self::assertSame(80, $this->transport->requests[0]->port);
    }

    /**
     * One private address among the DNS answers refuses the host.
     */
    public function testOnePrivateDnsAnswerRefusesTheHost(): void
    {
        // A public answer plus a private one.
        $client = $this->client(['feed.test.invalid' => [self::IP_MAIN, '10.0.0.7']]);
        // Refused.
        $this->assertRefused('private_address', fn () => $client->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), $this->farDeadline()));
        // Nothing was sent.
        self::assertSame([], $this->transport->requests);
    }

    /**
     * @return array<string,array{0:string}> Addresses that are never public.
     */
    public static function privateAddresses(): array
    {
        // A spread of ranges (IpPolicy has the full table tests).
        return [
            'loopback' => ['127.0.0.1'],
            'metadata' => ['169.254.169.254'],
            'private 192.168' => ['192.168.1.1'],
            'carrier-grade nat' => ['100.64.0.1'],
            'ipv6 loopback' => ['::1'],
            'ipv4 mapped' => ['::ffff:93.184.216.34'],
            'ipv6 unique local' => ['fd00::1'],
        ];
    }

    /**
     * @param string $address The non-public address.
     */
    #[DataProvider('privateAddresses')]
    public function testNonPublicAddressIsRefused(string $address): void
    {
        // The host resolves only to that address.
        $client = $this->client(['feed.test.invalid' => [$address]]);
        // Refused.
        $this->assertRefused('private_address', fn () => $client->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), $this->farDeadline()));
        // Nothing was sent.
        self::assertSame([], $this->transport->requests);
    }

    /**
     * No address at all, or an answer that is not an address, is refused.
     */
    public function testNoAddressAndGarbageAddressAreRefused(): void
    {
        // Empty answer.
        $empty = $this->client(['feed.test.invalid' => []]);
        $this->assertRefused('no_address', fn () => $empty->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), $this->farDeadline()));
        // A text answer.
        $garbage = $this->client(['feed.test.invalid' => ['not-an-address']]);
        $this->assertRefused('bad_address', fn () => $garbage->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), $this->farDeadline()));
        // Nothing was sent.
        self::assertSame([], $this->transport->requests);
    }

    /**
     * IPv4 is chosen over IPv6 even when IPv6 is listed first; IPv6 is used when it is all there is.
     */
    public function testAddressChoicePrefersFirstIpv4ThenIpv6(): void
    {
        // Script both URLs (same URL twice, two replies).
        $this->transport->script(
            'https://feed.test.invalid/a',
            new FakeReply(200, [], 'v4', self::IP_MAIN),
            new FakeReply(200, [], 'v6', '2606:4700::1111')
        );
        // IPv6 listed first, IPv4 second.
        $mixed = $this->client(['feed.test.invalid' => ['2606:4700::1111', self::IP_MAIN]]);
        $mixed->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), $this->farDeadline());
        self::assertSame(self::IP_MAIN, $this->transport->requests[0]->pinnedIp);
        // IPv6 only; the written form differs from the reported one but means the same address.
        $only6 = $this->client(['feed.test.invalid' => ['2606:4700:0:0:0:0:0:1111']]);
        $only6->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), $this->farDeadline());
        self::assertSame('2606:4700:0:0:0:0:0:1111', $this->transport->requests[1]->pinnedIp);
    }

    /**
     * A transfer that used another address from the pinned one is refused.
     */
    public function testPrimaryIpMismatchIsRefused(): void
    {
        // The pretend transfer used a different address.
        $this->transport->script('https://feed.test.invalid/a', new FakeReply(200, [], 'x', self::IP_OTHER));
        // Refused.
        $this->assertRefused('ip_mismatch', fn () => $this->client()->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), $this->farDeadline()));
    }

    /**
     * A same-host path redirect is followed, the next hop is checked again, and the call counts it.
     */
    public function testPathRedirectIsFollowed(): void
    {
        // 302 to a path, then the page.
        $this->transport->script('https://feed.test.invalid/a?x=1', $this->redirect('/b?y=2'));
        $this->transport->script('https://feed.test.invalid/b?y=2', new FakeReply(200, [], 'done', self::IP_MAIN, 10));
        // Fetch.
        $reply = $this->client()->get(new OutboundRequest('https://feed.test.invalid/a?x=1'), $this->policy(), $this->farDeadline());
        // Followed once, not permanent.
        self::assertSame('done', $reply->body);
        self::assertSame(1, $reply->redirects);
        self::assertNull($reply->permanentRedirectTo);
        self::assertSame('https://feed.test.invalid/b?y=2', $reply->finalUrl);
    }

    /**
     * Redirects to another allowed host are followed and the host is looked up and pinned afresh.
     */
    public function testRedirectToAnotherAllowedHostIsRepinned(): void
    {
        // To the CDN host.
        $this->transport->script('https://feed.test.invalid/a', $this->redirect('https://cdn.test.invalid/file'));
        $this->transport->script('https://cdn.test.invalid/file', new FakeReply(200, [], 'data', self::IP_OTHER));
        // Fetch.
        $this->client()->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), $this->farDeadline());
        // The second request used the second host's address.
        self::assertSame(self::IP_OTHER, $this->transport->requests[1]->pinnedIp);
        self::assertSame('cdn.test.invalid', $this->transport->requests[1]->host);
    }

    /**
     * A redirect to a host that resolves to a private address is refused before it is requested.
     */
    public function testRedirectToPrivateIpIsRefused(): void
    {
        // The CDN host now resolves to a private address.
        $client = $this->client(['feed.test.invalid' => [self::IP_MAIN], 'cdn.test.invalid' => ['192.168.0.9']]);
        $this->transport->script('https://feed.test.invalid/a', $this->redirect('https://cdn.test.invalid/file'));
        // Refused.
        $this->assertRefused('private_address', fn () => $client->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), $this->farDeadline()));
        // Only the first request was made.
        self::assertCount(1, $this->transport->requests);
    }

    /**
     * @return array<string,array{0:string,1:string}> Location value and expected reason.
     */
    public static function badRedirects(): array
    {
        // Each refused form.
        return [
            'host not on the list' => ['https://elsewhere.test.invalid/x', 'host_not_allowed'],
            'plain http' => ['http://feed.test.invalid/x', 'redirect_scheme'],
            'http even for http host' => ['http://cdn.test.invalid/x', 'redirect_scheme'],
            'scheme-relative' => ['//cdn.test.invalid/x', 'redirect_form'],
            'scheme-relative to unlisted' => ['//elsewhere.test.invalid/x', 'redirect_form'],
            'dot-dot relative' => ['../x', 'redirect_form'],
            'plain relative' => ['x/y', 'redirect_form'],
            'other scheme' => ['ftp://feed.test.invalid/x', 'redirect_form'],
            'ip literal' => ['https://93.184.216.34/x', 'ip_literal'],
            'user info' => ['https://a@feed.test.invalid/x', 'user_info'],
            'backslash trick' => ['/\\cdn.test.invalid/x', 'bad_character'],
            'empty' => ['', 'redirect_form'],
        ];
    }

    /**
     * @param string $location The Location header.
     * @param string $reason The expected reason code.
     */
    #[DataProvider('badRedirects')]
    public function testBadRedirectsAreRefused(string $location, string $reason): void
    {
        // The first reply redirects somewhere bad.
        $this->transport->script('https://feed.test.invalid/a', $this->redirect($location));
        // Refused, and the policy lists plain http for cdn to prove it is still not followed.
        $policy = $this->policy(['feed.test.invalid', 'cdn.test.invalid'], ['cdn.test.invalid']);
        $this->assertRefused($reason, fn () => $this->client()->get(new OutboundRequest('https://feed.test.invalid/a'), $policy, $this->farDeadline()));
        // No second request.
        self::assertCount(1, $this->transport->requests);
    }

    /**
     * A redirect with no Location, or two, is refused.
     */
    public function testMissingOrRepeatedLocationIsRefused(): void
    {
        // No Location.
        $this->transport->script('https://feed.test.invalid/none', new FakeReply(302, [], '', self::IP_MAIN));
        $this->assertRefused('redirect_location', fn () => $this->client()->get(new OutboundRequest('https://feed.test.invalid/none'), $this->policy(), $this->farDeadline()));
        // Two Locations.
        $this->transport->script('https://feed.test.invalid/two', new FakeReply(302, ['location' => ['/a', '/b']], '', self::IP_MAIN));
        $this->assertRefused('redirect_location', fn () => $this->client()->get(new OutboundRequest('https://feed.test.invalid/two'), $this->policy(), $this->farDeadline()));
    }

    /**
     * Three hops are fine; a fourth redirect is refused.
     */
    public function testFourthHopIsRefused(): void
    {
        // Three redirects then success.
        $this->transport->script('https://feed.test.invalid/a', $this->redirect('/b'));
        $this->transport->script('https://feed.test.invalid/b', $this->redirect('/c'));
        $this->transport->script('https://feed.test.invalid/c', $this->redirect('/d'));
        $this->transport->script('https://feed.test.invalid/d', new FakeReply(200, [], 'end', self::IP_MAIN));
        // Three hops: allowed.
        $reply = $this->client()->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), $this->farDeadline());
        self::assertSame(3, $reply->redirects);
        // Now a chain of four redirects.
        $this->transport->script('https://feed.test.invalid/p', $this->redirect('/q'));
        $this->transport->script('https://feed.test.invalid/q', $this->redirect('/r'));
        $this->transport->script('https://feed.test.invalid/r', $this->redirect('/s'));
        $this->transport->script('https://feed.test.invalid/s', $this->redirect('/t'));
        // The fourth redirect reply is refused, and /t is never asked for.
        $this->assertRefused('too_many_redirects', fn () => $this->client()->get(new OutboundRequest('https://feed.test.invalid/p'), $this->policy(), $this->farDeadline()));
    }

    /**
     * The setting may lower the limit but never raise it above 3.
     */
    public function testRedirectLimitCanBeLoweredButNotRaised(): void
    {
        // A limit of 1: the second redirect is refused.
        $this->transport->script('https://feed.test.invalid/a', $this->redirect('/b'));
        $this->transport->script('https://feed.test.invalid/b', $this->redirect('/c'));
        $this->assertRefused('too_many_redirects', fn () => $this->client()->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(maxRedirects: 1), $this->farDeadline()));
        // A limit of 0: even one redirect is refused.
        $this->transport->script('https://feed.test.invalid/z', $this->redirect('/y'));
        $this->assertRefused('too_many_redirects', fn () => $this->client()->get(new OutboundRequest('https://feed.test.invalid/z'), $this->policy(maxRedirects: 0), $this->farDeadline()));
        // A limit of 50 is treated as 3.
        $policy = $this->policy(maxRedirects: 50);
        self::assertSame(3, $policy->effectiveMaxRedirects());
        $this->transport->script('https://feed.test.invalid/p', $this->redirect('/q'));
        $this->transport->script('https://feed.test.invalid/q', $this->redirect('/r'));
        $this->transport->script('https://feed.test.invalid/r', $this->redirect('/s'));
        $this->transport->script('https://feed.test.invalid/s', $this->redirect('/t'));
        $this->assertRefused('too_many_redirects', fn () => $this->client()->get(new OutboundRequest('https://feed.test.invalid/p'), $policy, $this->farDeadline()));
    }

    /**
     * A 301 or 308 records where the source moved, with secrets hidden; a 302 does not.
     */
    public function testPermanentRedirectIsRecordedAndRedacted(): void
    {
        // 301 to a new path carrying a key, then success.
        $this->transport->script('https://feed.test.invalid/old', $this->redirect('/new?apikey=SECRETVALUE99&day=1', 301));
        $this->transport->script('https://feed.test.invalid/new?apikey=SECRETVALUE99&day=1', new FakeReply(200, [], 'ok', self::IP_MAIN));
        // Fetch.
        $reply = $this->client()->get(new OutboundRequest('https://feed.test.invalid/old'), $this->policy(), $this->farDeadline());
        // Recorded with the key hidden, and the final URL hides it too.
        self::assertSame('https://feed.test.invalid/new?apikey=[redacted]&day=1', $reply->permanentRedirectTo);
        self::assertStringNotContainsString('SECRETVALUE99', $reply->finalUrl);
        // A 308 behaves the same way; a 302 then 301 records the 301 only.
        $this->transport->script('https://feed.test.invalid/s', $this->redirect('/t', 308));
        $this->transport->script('https://feed.test.invalid/t', new FakeReply(200, [], 'ok', self::IP_MAIN));
        self::assertSame('https://feed.test.invalid/t', $this->client()->get(new OutboundRequest('https://feed.test.invalid/s'), $this->policy(), $this->farDeadline())->permanentRedirectTo);
        // A temporary redirect records nothing (already shown in testPathRedirectIsFollowed).
    }

    /**
     * A provider-listed redactable parameter is hidden in the final URL.
     */
    public function testPolicyRedactParamsAreHiddenInFinalUrl(): void
    {
        // A request with the provider's own secret parameter name.
        $this->transport->script('https://feed.test.invalid/a?sessiontoken=abc123xyz', new FakeReply(200, [], 'ok', self::IP_MAIN));
        // Fetch.
        $reply = $this->client()->get(new OutboundRequest('https://feed.test.invalid/a?sessiontoken=abc123xyz'), $this->policy(), $this->farDeadline());
        // Hidden in the returned address.
        self::assertSame('https://feed.test.invalid/a?sessiontoken=[redacted]', $reply->finalUrl);
    }

    /**
     * Credentials go only to hosts on the credential list, and are left off a redirect to another host.
     */
    public function testCredentialHeaderIsDroppedAcrossHosts(): void
    {
        // Only feed may receive credentials; cdn is merely allowed.
        $policy = $this->policy(['feed.test.invalid', 'cdn.test.invalid'], [], ['feed.test.invalid']);
        $this->transport->script('https://feed.test.invalid/a', $this->redirect('https://cdn.test.invalid/file'));
        $this->transport->script('https://cdn.test.invalid/file', new FakeReply(200, [], 'data', self::IP_OTHER));
        // Fetch with a credential header and a harmless Accept header.
        $request = new OutboundRequest('https://feed.test.invalid/a', ['Accept' => 'text/xml'], ['X-Api-Key' => 'prov_key'], []);
        $this->client([], ['prov_key' => 'S3CRETKEYVALUE'])->get($request, $policy, $this->farDeadline());
        // First hop carried it.
        self::assertSame('S3CRETKEYVALUE', $this->transport->requests[0]->headers['X-Api-Key']);
        // Second hop did not, nor anything else but the User-Agent and Accept.
        self::assertArrayNotHasKey('X-Api-Key', $this->transport->requests[1]->headers);
        self::assertSame('text/xml', $this->transport->requests[1]->headers['Accept']);
    }

    /**
     * Credentials are kept on a redirect inside the credential list, and hidden by the redactor.
     */
    public function testCredentialHeaderKeptWithinAuthHostsAndRegisteredForRedaction(): void
    {
        // Both hosts may receive credentials.
        $policy = $this->policy(['feed.test.invalid', 'cdn.test.invalid'], [], ['feed.test.invalid', 'cdn.test.invalid']);
        $this->transport->script('https://feed.test.invalid/a', $this->redirect('https://cdn.test.invalid/file'));
        $this->transport->script('https://cdn.test.invalid/file', new FakeReply(200, [], 'data', self::IP_OTHER));
        // Fetch.
        $request = new OutboundRequest('https://feed.test.invalid/a', [], ['X-Api-Key' => 'prov_key']);
        $this->client([], ['prov_key' => 'S3CRETKEYVALUE'])->get($request, $policy, $this->farDeadline());
        // Both hops carried it.
        self::assertSame('S3CRETKEYVALUE', $this->transport->requests[1]->headers['X-Api-Key']);
        // The redactor now knows the value.
        self::assertSame('[redacted]', $this->redactor->headers(['X-Api-Key' => 'S3CRETKEYVALUE'], ['X-Api-Key'])['X-Api-Key']);
        self::assertStringNotContainsString('S3CRETKEYVALUE', $this->redactor->text('failed with S3CRETKEYVALUE inside'));
    }

    /**
     * A credential bound for a host that may not receive it is refused on the first hop (a set-up fault).
     */
    public function testCredentialToUnlistedHostIsRefused(): void
    {
        // No auth hosts at all.
        $request = new OutboundRequest('https://feed.test.invalid/a', [], ['X-Api-Key' => 'prov_key']);
        $client = $this->client([], ['prov_key' => 'S3CRETKEYVALUE']);
        // Refused.
        $this->assertRefused('credential_host', fn () => $client->get($request, $this->policy(), $this->farDeadline()));
        // Nothing was sent.
        self::assertSame([], $this->transport->requests);
    }

    /**
     * Credentials are never sent over plain http, even to a host on the credential list.
     */
    public function testCredentialOverPlainHttpIsRefused(): void
    {
        // The host is listed for http and for credentials.
        $policy = $this->policy(['feed.test.invalid'], ['feed.test.invalid'], ['feed.test.invalid']);
        $request = new OutboundRequest('http://feed.test.invalid/a', [], ['X-Api-Key' => 'prov_key']);
        $client = $this->client([], ['prov_key' => 'S3CRETKEYVALUE']);
        // Refused.
        $this->assertRefused('credential_host', fn () => $client->get($request, $policy, $this->farDeadline()));
        self::assertSame([], $this->transport->requests);
    }

    /**
     * A credential that does not exist, or has a control character, is refused with no value in the message.
     */
    public function testMissingOrBadCredentialIsRefused(): void
    {
        // Policy lets feed receive credentials.
        $policy = $this->policy(['feed.test.invalid'], [], ['feed.test.invalid']);
        $request = new OutboundRequest('https://feed.test.invalid/a', [], ['X-Api-Key' => 'prov_key']);
        // Missing.
        $this->assertRefused('credential_missing', fn () => $this->client()->get($request, $policy, $this->farDeadline()));
        // Control character in the value.
        $bad = $this->client([], ['prov_key' => "abc\r\nX-Evil: 1"]);
        $this->assertRefused('credential_invalid', fn () => $bad->get($request, $policy, $this->farDeadline()));
        self::assertSame([], $this->transport->requests);
    }

    /**
     * Conditional headers are not forwarded to a redirect target.
     */
    public function testConditionalHeadersAreDroppedOnRedirect(): void
    {
        // Same-host redirect.
        $this->transport->script('https://feed.test.invalid/a', $this->redirect('/b'));
        $this->transport->script('https://feed.test.invalid/b', new FakeReply(200, [], 'ok', self::IP_MAIN));
        // Request with a conditional and an ordinary header.
        $request = new OutboundRequest('https://feed.test.invalid/a', ['If-None-Match' => '"abc"', 'Accept' => 'text/xml']);
        $this->client()->get($request, $this->policy(), $this->farDeadline());
        // First hop had both; second only the ordinary one.
        self::assertSame('"abc"', $this->transport->requests[0]->headers['If-None-Match']);
        self::assertArrayNotHasKey('If-None-Match', $this->transport->requests[1]->headers);
        self::assertSame('text/xml', $this->transport->requests[1]->headers['Accept']);
    }

    /**
     * @return array<string,array{0:array<string,string>,1:array<string,string>,2:string}> Headers, credential headers, reason.
     */
    public static function badHeaders(): array
    {
        // Each refused header setup.
        return [
            'user agent override' => [['User-Agent' => 'x'], [], 'forbidden_header'],
            'host override' => [['host' => 'evil.test'], [], 'forbidden_header'],
            'authorization as plain' => [['Authorization' => 'Bearer x'], [], 'forbidden_header'],
            'cookie' => [['Cookie' => 'a=b'], [], 'forbidden_header'],
            'header injection value' => [['Accept' => "x\r\nX-Evil: 1"], [], 'bad_header'],
            'colon in name' => [['A:b' => 'x'], [], 'bad_header'],
            'credential host header' => [[], ['Host' => 'prov_key'], 'forbidden_header'],
            'clash' => [['X-Api-Key' => 'x'], ['x-api-key' => 'prov_key'], 'header_clash'],
        ];
    }

    /**
     * @param array<string,string> $headers Plain headers.
     * @param array<string,string> $credentialHeaders Credential headers.
     * @param string $reason Expected reason.
     */
    #[DataProvider('badHeaders')]
    public function testBadHeadersAreRefused(array $headers, array $credentialHeaders, string $reason): void
    {
        // Build and try.
        $request = new OutboundRequest('https://feed.test.invalid/a', $headers, $credentialHeaders);
        $policy = $this->policy(['feed.test.invalid'], [], ['feed.test.invalid']);
        $client = $this->client([], ['prov_key' => 'S3CRETKEYVALUE']);
        // Refused.
        $this->assertRefused($reason, fn () => $client->get($request, $policy, $this->farDeadline()));
        // Nothing was sent.
        self::assertSame([], $this->transport->requests);
    }

    /**
     * The deadline shortens the transfer limit: remaining time minus the 2 s reserve.
     */
    public function testDeadlineShortensTheTimeout(): void
    {
        // Script a reply.
        $this->transport->script('https://feed.test.invalid/a', new FakeReply(200, [], 'ok', self::IP_MAIN));
        // 10 s to go: 8 s after the reserve.
        $this->client()->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), self::START_MS + 10_000);
        self::assertSame(8000, $this->transport->requests[0]->totalTimeoutMs);
        // Connect cannot exceed the transfer limit: 3 s to go gives 1 s.
        $this->transport->script('https://feed.test.invalid/b', new FakeReply(200, [], 'ok', self::IP_MAIN));
        $this->client()->get(new OutboundRequest('https://feed.test.invalid/b'), $this->policy(), self::START_MS + 3000);
        self::assertSame(1000, $this->transport->requests[1]->totalTimeoutMs);
        self::assertSame(1000, $this->transport->requests[1]->connectTimeoutMs);
    }

    /**
     * Time spent on one hop shortens the next hop's limit.
     */
    public function testElapsedTimeShortensLaterHops(): void
    {
        // First hop takes 5 s.
        $this->transport->script('https://feed.test.invalid/a', new FakeReply(302, ['location' => ['/b']], '', self::IP_MAIN, 5000));
        $this->transport->script('https://feed.test.invalid/b', new FakeReply(200, [], 'ok', self::IP_MAIN));
        // 20 s deadline: first hop gets 18 s, second 20 - 5 - 2 = 13 s.
        $this->client()->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), self::START_MS + 20_000);
        self::assertSame(18000, $this->transport->requests[0]->totalTimeoutMs);
        self::assertSame(13000, $this->transport->requests[1]->totalTimeoutMs);
    }

    /**
     * With less than the reserve left nothing is sent, and the failure is retryable.
     */
    public function testNoTimeLeftSendsNothing(): void
    {
        // Only 1.5 s to the deadline.
        try {
            $this->client()->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), self::START_MS + 1500);
            self::fail('Expected a TransportFailed.');
        } catch (TransportFailed $failed) {
            // A timeout, worth retrying later.
            self::assertSame(TransportFailed::TIMEOUT, $failed->getReason());
            self::assertTrue($failed->isRetryable());
        }
        // Nothing was sent.
        self::assertSame([], $this->transport->requests);
    }

    /**
     * A deadline used up by earlier hops stops a redirect chain before the next request.
     */
    public function testDeadlineExpiringMidChainStopsBeforeNextHop(): void
    {
        // The first hop eats the time.
        $this->transport->script('https://feed.test.invalid/a', new FakeReply(302, ['location' => ['/b']], '', self::IP_MAIN, 9000));
        // Deadline 10 s: after 9 s only 1 s is left, less than the reserve.
        $this->expectException(TransportFailed::class);
        try {
            $this->client()->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), self::START_MS + 10_000);
        } finally {
            // Only the first request went out.
            self::assertCount(1, $this->transport->requests);
        }
    }

    /**
     * The policy's own timeout wins when it is shorter than the time left.
     */
    public function testPolicyTimeoutWinsWhenShorter(): void
    {
        // Policy transfer limit 4 s.
        $policy = new HostPolicy(['feed.test.invalid'], [], [], 1000, 2000, 4000, 3);
        $this->transport->script('https://feed.test.invalid/a', new FakeReply(200, [], 'ok', self::IP_MAIN));
        // Plenty of time left.
        $this->client()->get(new OutboundRequest('https://feed.test.invalid/a'), $policy, $this->farDeadline());
        self::assertSame(4000, $this->transport->requests[0]->totalTimeoutMs);
        self::assertSame(2000, $this->transport->requests[0]->connectTimeoutMs);
    }

    /**
     * A reply cut short by the size cap is never returned; a lower request cap is passed on.
     */
    public function testSizeCapIsEnforced(): void
    {
        // The transport reports the cap was hit.
        $this->transport->script('https://feed.test.invalid/a', new FakeReply(200, [], 'part', self::IP_MAIN, 0, true));
        try {
            $this->client()->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), $this->farDeadline());
            self::fail('Expected a TransportFailed.');
        } catch (TransportFailed $failed) {
            // Permanent: the same request will be too big again.
            self::assertSame(TransportFailed::SIZE_CAP, $failed->getReason());
            self::assertFalse($failed->isRetryable());
        }
        // A request cap lower than the policy's is the one sent.
        $this->transport->script('https://feed.test.invalid/b', new FakeReply(200, [], 'ok', self::IP_MAIN));
        $this->client()->get(new OutboundRequest('https://feed.test.invalid/b', [], [], [], 500), $this->policy(), $this->farDeadline());
        self::assertSame(500, $this->transport->requests[1]->maxBytes);
        // A request cap higher than the policy's is ignored.
        $this->transport->script('https://feed.test.invalid/c', new FakeReply(200, [], 'ok', self::IP_MAIN));
        $this->client()->get(new OutboundRequest('https://feed.test.invalid/c', [], [], [], 99_999_999), $this->policy(), $this->farDeadline());
        self::assertSame(1_048_576, $this->transport->requests[2]->maxBytes);
    }

    /**
     * A body longer than the cap is refused even if the transport did not flag it.
     */
    public function testOverlongBodyIsRefusedEvenWithoutFlag(): void
    {
        // 600 bytes against a 500 byte cap.
        $this->transport->script('https://feed.test.invalid/a', new FakeReply(200, [], str_repeat('x', 600), self::IP_MAIN));
        // Refused as too big.
        $this->expectException(TransportFailed::class);
        $this->client()->get(new OutboundRequest('https://feed.test.invalid/a', [], [], [], 500), $this->policy(), $this->farDeadline());
    }

    /**
     * Transport failures pass through unchanged, and error statuses are returned for the caller to judge.
     */
    public function testTransportFailureAndErrorStatusesPassThrough(): void
    {
        // A scripted timeout.
        $this->transport->script('https://feed.test.invalid/a', new FakeReply(0, [], '', self::IP_MAIN, 30000, false, new TransportFailed(TransportFailed::TIMEOUT, true, 'slow')));
        try {
            $this->client()->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), $this->farDeadline());
            self::fail('Expected a TransportFailed.');
        } catch (TransportFailed $failed) {
            // Same exception.
            self::assertSame(TransportFailed::TIMEOUT, $failed->getReason());
        }
        // A 503 and a 304 come back as ordinary replies.
        $this->transport->script('https://feed.test.invalid/b', new FakeReply(503, ['retry-after' => ['120']], '', self::IP_MAIN));
        $this->transport->script('https://feed.test.invalid/c', new FakeReply(304, [], '', self::IP_MAIN));
        self::assertSame(503, $this->client()->get(new OutboundRequest('https://feed.test.invalid/b'), $this->policy(), $this->farDeadline())->status);
        self::assertSame(304, $this->client()->get(new OutboundRequest('https://feed.test.invalid/c'), $this->policy(), $this->farDeadline())->status);
    }

    /**
     * An unscripted URL fails loudly: no hidden extra requests happen.
     */
    public function testNoUnexpectedRequestsAreMade(): void
    {
        // A redirect whose target is not scripted.
        $this->transport->script('https://feed.test.invalid/a', $this->redirect('/b'));
        // The second request is the unscripted one; it is recorded before it fails.
        try {
            $this->client()->get(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), $this->farDeadline());
            self::fail('Expected an unscripted request.');
        } catch (\Throwable $thrown) {
            // Exactly the two expected requests.
            self::assertCount(2, $this->transport->requests);
        }
    }

    /**
     * Policy and request values that cannot work are refused at construction.
     */
    public function testValueObjectsRejectBadValues(): void
    {
        // Upper-case host.
        $this->expectException(InvalidArgumentException::class);
        new HostPolicy(['Feed.test.invalid'], [], [], 1, 1, 1, 1);
    }

    /**
     * The credential and plain-http lists can only narrow the host list.
     */
    public function testPolicyListsMustBeSubsetsOfHosts(): void
    {
        // An auth host that is not an allowed host.
        $this->expectException(InvalidArgumentException::class);
        new HostPolicy(['feed.test.invalid'], [], ['cdn.test.invalid'], 1, 1, 1, 1);
    }

    /**
     * An empty host list, bad limits and a bad port are refused.
     */
    public function testPolicyRejectsEmptyHostsAndBadLimits(): void
    {
        // Each bad construction.
        $builds = [
            fn () => new HostPolicy([], [], [], 1, 1, 1, 1),
            fn () => new HostPolicy(['a.test.invalid'], [], [], 0, 1, 1, 1),
            fn () => new HostPolicy(['a.test.invalid'], [], [], 1, 1, 1, -1),
            fn () => new HostPolicy(['a.test.invalid'], [], [], 1, 1, 1, 1, [], [70000]),
            fn () => new OutboundRequest(''),
            fn () => new OutboundRequest('https://a.test.invalid/', [], [], [], 0),
            fn () => new OutboundRequest('https://a.test.invalid/', [], ['X-Key' => '']),
        ];
        // Each one must throw.
        foreach ($builds as $build) {
            // Must throw.
            try {
                $build();
                self::fail('Expected an InvalidArgumentException.');
            } catch (InvalidArgumentException $expected) {
                // Fine.
                self::assertNotSame('', $expected->getMessage());
            }
        }
    }

    /**
     * A listed extra port is allowed and pinned; an unlisted one is refused (checked above).
     */
    public function testListedExtraPortIsAllowed(): void
    {
        // Policy listing 8443.
        $policy = new HostPolicy(['feed.test.invalid'], [], [], 1000, 2000, 4000, 3, [], [8443]);
        $this->transport->script('https://feed.test.invalid:8443/a', new FakeReply(200, [], 'ok', self::IP_MAIN));
        // Fetch.
        $this->client()->get(new OutboundRequest('https://feed.test.invalid:8443/a'), $policy, $this->farDeadline());
        self::assertSame(8443, $this->transport->requests[0]->port);
    }

    /**
     * One hop sends one request only: a redirect is handed back as the next request, not followed.
     */
    public function testHopSendsOneRequestAndHandsBackTheNext(): void
    {
        $this->transport->script('https://feed.test.invalid/a?apikey=SECRET1', $this->redirect('/b?apikey=SECRET1', 301));
        $request = new OutboundRequest('https://feed.test.invalid/a?apikey=SECRET1', ['Accept' => 'application/xml', 'If-None-Match' => '"x"']);
        $result = $this->client()->hop($request, $this->policy(), $this->farDeadline());
        self::assertCount(1, $this->transport->requests);
        self::assertSame(301, $result->reply->status);
        self::assertNotNull($result->next);
        self::assertSame('https://feed.test.invalid/b?apikey=SECRET1', $result->next->url);
        // Conditional headers do not go to the next hop; Accept does.
        self::assertSame(['Accept' => 'application/xml'], $result->next->headers);
        // The permanent target is reported with secrets hidden.
        self::assertNotNull($result->permanentTo);
        self::assertStringNotContainsString('SECRET1', $result->permanentTo);
        self::assertStringNotContainsString('SECRET1', $result->reply->finalUrl);
    }

    /**
     * A reply that is not a redirect has no next request.
     */
    public function testHopWithoutRedirectHasNoNext(): void
    {
        $this->transport->script('https://feed.test.invalid/a', new FakeReply(200, [], 'data', self::IP_MAIN));
        $result = $this->client()->hop(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), $this->farDeadline());
        self::assertNull($result->next);
        self::assertSame('data', $result->reply->body);
    }

    /**
     * The hop limit counts the hops already followed: the redirect after the third is refused, the safety rules still apply.
     */
    public function testHopLimitAndSafetyRulesStillApply(): void
    {
        $this->transport->script('https://feed.test.invalid/a', $this->redirect('/b'));
        $this->assertRefused('too_many_redirects', fn () => $this->client()->hop(new OutboundRequest('https://feed.test.invalid/a'), $this->policy(), $this->farDeadline(), 3));
        // A hop to an unlisted host is refused before anything is sent.
        $before = count($this->transport->requests);
        $this->assertRefused('host_not_allowed', fn () => $this->client()->hop(new OutboundRequest('https://elsewhere.test.invalid/a'), $this->policy(), $this->farDeadline(), 1));
        self::assertCount($before, $this->transport->requests);
    }
}
