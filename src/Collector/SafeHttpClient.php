<?php
/**
 * The one outbound HTTP client: address rules, caps and hand-followed redirects (collector design section 1, threat model T3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Makes GET requests safely. It has no database. Every hop (the first request and each redirect) is checked
 * the same way: URL rules, host allowlist, every DNS answer public, connection pinned to the checked address.
 * It never lets cURL follow a redirect. Choices where the design left room are listed in docs/COLLECTOR-DESIGN.md
 * section 1 notes and the step 5 report: always the safest option.
 * Pinning docs: https://curl.se/libcurl/c/CURLOPT_RESOLVE.html
 */
final class SafeHttpClient
{
    /**
     * Milliseconds kept back at the end of the deadline for the caller's own wrap-up (design: deadline - now - 2000).
     */
    public const DEADLINE_RESERVE_MS = 2000;

    /**
     * Redirect codes that are followed (design section 1, check 5).
     */
    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    /**
     * Header names a caller can never set: the client owns them, or they could change how the request is framed.
     */
    private const FORBIDDEN_HEADERS = [
        'host', 'user-agent', 'authorization', 'proxy-authorization', 'cookie', 'accept-encoding',
        'connection', 'content-length', 'transfer-encoding', 'te', 'upgrade', 'expect', 'range',
    ];

    /**
     * Header names even a credential may not use.
     */
    private const FORBIDDEN_CREDENTIAL_HEADERS = [
        'host', 'user-agent', 'proxy-authorization', 'accept-encoding', 'connection',
        'content-length', 'transfer-encoding', 'te', 'upgrade', 'expect', 'range',
    ];

    /**
     * @param HttpTransport $transport Sends the pinned request (never follows redirects).
     * @param Resolver $resolver Looks up every A and AAAA address of a host.
     * @param MilliClock $clock Millisecond clock, for deadlines.
     * @param UserAgent $userAgent Who we say we are.
     * @param Redactor $redactor Hides secrets in anything returned or thrown.
     * @param CredentialSource $credentials Source of credential values by name.
     */
    public function __construct(
        private readonly HttpTransport $transport, // sends requests
        private readonly Resolver $resolver, // DNS lookups
        private readonly MilliClock $clock, // time
        private readonly UserAgent $userAgent, // identity
        private readonly Redactor $redactor, // secret hiding
        private readonly CredentialSource $credentials // secrets
    ) {
    }

    /**
     * @param OutboundRequest $request What to fetch.
     * @param HostPolicy $policy The provider's limits.
     * @param int $deadlineMs Unix milliseconds by which the whole call (all hops) must be over.
     * @return HttpReply The final reply.
     * @throws RequestRefused When a safety rule refuses the request (permanent).
     * @throws TransportFailed When the transfer fails or the deadline leaves no time (may be retryable).
     */
    public function get(OutboundRequest $request, HostPolicy $policy, int $deadlineMs): HttpReply
    {
        // The call's start time, for the total duration.
        $startedMs = $this->clock->nowMs();
        // The request for this hop, and the hops followed so far.
        $current = $request;
        $hops = 0;
        // The first permanent (301 or 308) target, redacted.
        $permanentTo = null;
        // Go hop by hop; every path out returns or throws.
        while (true) {
            $result = $this->hop($current, $policy, $deadlineMs, $hops);
            // Remember the first permanent move, for the dashboard.
            if ($permanentTo === null) {
                $permanentTo = $result->permanentTo;
            }
            // Not a redirect: this is the answer.
            if ($result->next === null) {
                return new HttpReply(
                    $result->reply->status,
                    $result->reply->headers,
                    $result->reply->body,
                    $result->reply->finalUrl,
                    $result->reply->primaryIp,
                    $hops,
                    $permanentTo,
                    $this->clock->nowMs() - $startedMs
                );
            }
            // Next hop.
            $current = $result->next;
            $hops++;
        }
    }

    /**
     * Sends exactly ONE hop and never follows a redirect. A caller that wants to apply its own rules between hops
     * (switches, pacing, robots.txt, budget) calls this in a loop. Every safety check of get() applies to the hop: URL
     * rules, host list, public addresses only, pinned connection, size cap, header rules, credentials only to listed
     * https hosts. A redirect reply is validated here (one Location, https or same-origin path, hop limit) and handed
     * back as the next request, with If-* headers dropped and, for another origin, only Accept headers kept.
     *
     * @param OutboundRequest $request This hop's request (the first one, or a `next` from an earlier HopResult).
     * @param HostPolicy $policy The provider's limits.
     * @param int $deadlineMs Unix milliseconds by which the whole call (all hops) must be over.
     * @param int $hopIndex How many redirect hops were followed before this one (0 for the caller's own request).
     * @return HopResult The reply, and the next request when it was a redirect.
     * @throws RequestRefused When a safety rule refuses the hop, or a redirect is not allowed (permanent).
     * @throws TransportFailed When the transfer fails or the deadline leaves no time (may be retryable).
     */
    public function hop(OutboundRequest $request, HostPolicy $policy, int $deadlineMs, int $hopIndex = 0): HopResult
    {
        // The hop's start time.
        $startedMs = $this->clock->nowMs();
        // Redirect limit: the setting, never above 3.
        $maxRedirects = $policy->effectiveMaxRedirects();
        // Body cap: the lower of the policy's and the request's.
        $maxBytes = $policy->maxBytes;
        // A lower request cap wins.
        if ($request->maxBytes !== null && $request->maxBytes < $maxBytes) {
            $maxBytes = $request->maxBytes;
        }
        // Check the caller's own headers (a later hop's headers are a subset, so this is cheap and safe).
        $this->checkHeaders($request);
        // Rule 1: URL checks.
        $parsed = UrlPolicy::check($request->url, $policy->httpHosts, $policy->extraPorts);
        // Rule 2: the host must be exactly on the list (the parsed host is lower case).
        if (!in_array($parsed->host, $policy->hosts, true)) {
            throw new RequestRefused('host_not_allowed', 'The host is not on the provider\'s allowed list.');
        }
        // Rule 3: resolve, and refuse if any address is not public. Pick the address to connect to.
        $ip = $this->pickAddress($parsed->host);
        // Time left for this hop, after the reserve.
        $remainingMs = $deadlineMs - $this->clock->nowMs() - self::DEADLINE_RESERVE_MS;
        // No time left: stop before sending anything. A later run may have time.
        if ($remainingMs < 1) {
            throw new TransportFailed(TransportFailed::TIMEOUT, true, 'The deadline leaves no time for the request.');
        }
        // Whole-transfer limit: the policy's, shortened by the deadline.
        $totalMs = min($policy->requestTimeoutMs, $remainingMs);
        // Connect limit: never longer than the whole transfer.
        $connectMs = min($policy->connectTimeoutMs, $totalMs);
        // Build the headers for this hop.
        $headers = $this->hopHeaders($request, $policy, $parsed, $request->headers, $hopIndex === 0);
        // Plain http is allowed only for listed hosts (UrlPolicy already enforced this).
        $allowHttp = $parsed->scheme === 'http' && in_array($parsed->host, $policy->httpHosts, true);
        // The checked, pinned request.
        $pinned = new PinnedRequest('GET', $parsed->toString(), $parsed->host, $parsed->port, $ip, $headers, $connectMs, $totalMs, $maxBytes, $allowHttp);
        // Send it. TransportFailed passes straight up.
        $reply = $this->transport->send($pinned);
        // Rule 4: the transfer must have used the address we checked.
        if (!$this->sameAddress($reply->primaryIp, $ip)) {
            throw new RequestRefused('ip_mismatch', 'The connection used a different address from the one checked.');
        }
        // A body that hit the size cap (or somehow exceeds it) is never returned.
        if ($reply->sizeCapAborted || strlen($reply->body) > $maxBytes) {
            throw new TransportFailed(TransportFailed::SIZE_CAP, false, 'The reply was bigger than the size cap.');
        }
        // This hop's reply, with the address hidden.
        $hopReply = new HttpReply(
            $reply->status,
            $reply->headers,
            $reply->body,
            $this->redactor->url($parsed->toString(), $policy->redactParams),
            $reply->primaryIp,
            0,
            null,
            $this->clock->nowMs() - $startedMs
        );
        // Not a redirect: this is the answer.
        if (!in_array($reply->status, self::REDIRECT_STATUSES, true)) {
            return new HopResult($hopReply, null, null);
        }
        // Rule 5: one more hop than allowed is refused.
        if ($hopIndex >= $maxRedirects) {
            throw new RequestRefused('too_many_redirects', 'The request was redirected more times than allowed.');
        }
        // Work out the next URL from the one Location header.
        $next = $this->nextUrl($reply, $parsed);
        // The first permanent move is reported, with secrets hidden.
        $permanentTo = null;
        if ($reply->status === 301 || $reply->status === 308) {
            $permanentTo = $this->redactor->url($next, $policy->redactParams);
        }
        // A redirect target is a different resource: conditional headers never go along.
        $carried = $this->dropConditional($request->headers);
        // Different host, port or scheme: only plain Accept headers go along.
        if (!$this->sameOrigin($parsed, $next)) {
            $carried = $this->keepAcceptOnly($carried);
        }
        // The next request: same credential names (the next hop decides whether they may be sent), caps and types.
        $nextRequest = new OutboundRequest($next, $carried, $request->credentialHeaders, $request->expectedTypes, $request->maxBytes);
        return new HopResult($hopReply, $nextRequest, $permanentTo);
    }

    /**
     * Checks the caller's headers: valid names, safe values, none of the client's own, no clashes.
     *
     * @param OutboundRequest $request The request.
     * @throws RequestRefused When a header is not acceptable.
     */
    private function checkHeaders(OutboundRequest $request): void
    {
        // Lower-case names seen so far, to catch a clash between plain and credential headers.
        $seen = [];
        // Plain headers.
        foreach ($request->headers as $name => $value) {
            // Numeric-looking names arrive as ints; treat as text.
            $nameText = (string) $name;
            // Token characters only.
            if (preg_match('/^[A-Za-z0-9-]+$/', $nameText) !== 1) {
                throw new RequestRefused('bad_header', 'A request header name is not valid.');
            }
            // The value must be one clean line.
            if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new RequestRefused('bad_header', 'A request header value holds a control character.');
            }
            // Headers the client owns are refused.
            if (in_array(strtolower($nameText), self::FORBIDDEN_HEADERS, true)) {
                throw new RequestRefused('forbidden_header', 'That request header is set by the client only.');
            }
            // Remember it.
            $seen[strtolower($nameText)] = true;
        }
        // Credential headers.
        foreach ($request->credentialHeaders as $name => $credentialName) {
            // Numeric-looking names arrive as ints; treat as text.
            $nameText = (string) $name;
            // Token characters only.
            if (preg_match('/^[A-Za-z0-9-]+$/', $nameText) !== 1) {
                throw new RequestRefused('bad_header', 'A credential header name is not valid.');
            }
            // Headers the client owns are refused.
            if (in_array(strtolower($nameText), self::FORBIDDEN_CREDENTIAL_HEADERS, true)) {
                throw new RequestRefused('forbidden_header', 'That credential header is set by the client only.');
            }
            // A credential header must not repeat a plain one.
            if (isset($seen[strtolower($nameText)])) {
                throw new RequestRefused('header_clash', 'A header is given both as plain and as credential.');
            }
            // Remember it.
            $seen[strtolower($nameText)] = true;
        }
    }

    /**
     * Builds the headers for one hop: User-Agent, carried headers and, where allowed, credentials.
     *
     * @param OutboundRequest $request The request.
     * @param HostPolicy $policy The provider's limits.
     * @param ParsedUrl $parsed This hop's checked URL.
     * @param array<string,string> $carried Plain headers still carried at this hop.
     * @param bool $firstHop True for the caller's own request, false for a redirect hop.
     * @return array<string,string> The headers to send.
     * @throws RequestRefused When credentials are needed but cannot go to this hop.
     */
    private function hopHeaders(OutboundRequest $request, HostPolicy $policy, ParsedUrl $parsed, array $carried, bool $firstHop): array
    {
        // The identity header always goes first, and always with the carried headers.
        $headers = ['User-Agent' => $this->userAgent->toString()];
        // Carried plain headers.
        foreach ($carried as $name => $value) {
            // Keep each one.
            $headers[(string) $name] = $value;
        }
        // Credentials: only to a listed host, only over https.
        $mayAuth = $parsed->scheme === 'https' && in_array($parsed->host, $policy->authHosts, true);
        // The very first hop with credentials to an unlisted host or plain http is a set-up mistake: refuse it.
        if ($request->credentialHeaders !== [] && !$mayAuth && $firstHop) {
            throw new RequestRefused('credential_host', 'Credentials may only be sent over https to a host on the credential list.');
        }
        // On a redirect hop that may not carry credentials, they are simply left off.
        if (!$mayAuth) {
            return $headers;
        }
        // Add each credential header.
        foreach ($request->credentialHeaders as $name => $credentialName) {
            // Read the value now, never earlier.
            $value = $this->credentials->get($credentialName);
            // A missing credential is a set-up fault; the message names no value.
            if ($value === null || $value === '') {
                throw new RequestRefused('credential_missing', 'A needed credential is not available.');
            }
            // Must be one clean line.
            if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new RequestRefused('credential_invalid', 'A credential holds a control character.');
            }
            // Make sure the value is hidden from every record from now on.
            $this->redactor->addSecret($value);
            // Add the header.
            $headers[(string) $name] = $value;
        }
        // Done.
        return $headers;
    }

    /**
     * Looks up the host, refuses any non-public answer, and chooses the address to connect to.
     *
     * @param string $host Checked host name.
     * @return string The first IPv4 address, otherwise the first IPv6 address.
     * @throws RequestRefused When there is no address, or any address is not public.
     */
    private function pickAddress(string $host): string
    {
        // Every A and AAAA answer.
        $addresses = $this->resolver->addresses($host);
        // No answer: refused (design check 3).
        if ($addresses === []) {
            throw new RequestRefused('no_address', 'The host name has no address.');
        }
        // First IPv4 and first IPv6 seen.
        $firstV4 = null;
        $firstV6 = null;
        // ANY non-public answer refuses the host.
        foreach ($addresses as $address) {
            // Must be a real IP address in the first place.
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                throw new RequestRefused('bad_address', 'The host name resolved to something that is not an address.');
            }
            // Must be public.
            if (!IpPolicy::isPublic($address)) {
                throw new RequestRefused('private_address', 'The host name resolved to an address that is not public.');
            }
            // Note the first of each family.
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                if ($firstV4 === null) {
                    $firstV4 = $address;
                }
            } elseif ($firstV6 === null) {
                $firstV6 = $address;
            }
        }
        // IPv4 preferred.
        if ($firstV4 !== null) {
            return $firstV4;
        }
        // Otherwise IPv6 (the loop guarantees one exists).
        return (string) $firstV6;
    }

    /**
     * @param string $reported The address the transport says it used.
     * @param string $pinned The address we pinned.
     * @return bool True when both are the same address (written in any equivalent form).
     */
    private function sameAddress(string $reported, string $pinned): bool
    {
        // Compare the raw bytes, so 2001:db8::1 and 2001:0db8:0:0:0:0:0:1 match.
        $a = @inet_pton($reported);
        $b = @inet_pton($pinned);
        // Unparsable means no match.
        if ($a === false || $b === false) {
            return false;
        }
        // Same bytes, same address. IPv4-mapped forms are not unwrapped: they differ and are refused.
        return $a === $b;
    }

    /**
     * Reads the one Location header of a redirect and turns it into a full URL string.
     *
     * @param TransportReply $reply The redirect reply.
     * @param ParsedUrl $current The URL that was just fetched.
     * @return string The next URL (checked again at the next hop).
     * @throws RequestRefused When the Location is missing, repeated or in a refused form.
     */
    private function nextUrl(TransportReply $reply, ParsedUrl $current): string
    {
        // Exactly one Location header.
        $values = [];
        // Header names are stored in lower case.
        if (isset($reply->headers['location'])) {
            $values = $reply->headers['location'];
        }
        // None or several: refused.
        if (count($values) !== 1) {
            throw new RequestRefused('redirect_location', 'A redirect must carry exactly one Location header.');
        }
        // The value.
        $location = $values[0];
        // Absolute https is accepted as is.
        if (preg_match('~^https://~i', $location) === 1) {
            return $location;
        }
        // An http target is never followed, even for hosts allowed plain http.
        if (preg_match('~^http://~i', $location) === 1) {
            throw new RequestRefused('redirect_scheme', 'A redirect to plain http is not followed.');
        }
        // Path-absolute ("/x") stays on the same host; "//host" and every other form is refused.
        if (strlen($location) >= 1 && $location[0] === '/' && substr($location, 0, 2) !== '//') {
            // Rebuild from the current origin so the same scheme, host and port are kept.
            $origin = $current->toString();
            // Cut the current path and query off.
            return substr($origin, 0, strlen($origin) - strlen($current->pathAndQuery)) . $location;
        }
        // Anything else (scheme-relative, relative, other schemes).
        throw new RequestRefused('redirect_form', 'A redirect Location must be an absolute https URL or a path starting with a single slash.');
    }

    /**
     * @param ParsedUrl $current The URL just fetched.
     * @param string $next The next URL text.
     * @return bool True when the next URL has the same scheme, host and port.
     */
    private function sameOrigin(ParsedUrl $current, string $next): bool
    {
        // The current origin text.
        $origin = substr($current->toString(), 0, strlen($current->toString()) - strlen($current->pathAndQuery));
        // The next URL must start with it, followed by a path, query or end (not more host characters).
        if (strncasecmp($next, $origin, strlen($origin)) !== 0) {
            return false;
        }
        // The character after the origin.
        $after = substr($next, strlen($origin), 1);
        // A host that merely begins the same way (example.com.evil) is a different origin.
        return $after === '' || $after === '/' || $after === '?' || $after === '#';
    }

    /**
     * @param array<string,string> $headers Carried headers.
     * @return array<string,string> The headers without If-* conditional headers.
     */
    private function dropConditional(array $headers): array
    {
        // Rebuild without the conditional ones.
        $kept = [];
        // Look at each.
        foreach ($headers as $name => $value) {
            // "If-None-Match", "If-Modified-Since" and the other If-* headers describe the old resource.
            if (strncasecmp((string) $name, 'if-', 3) !== 0) {
                $kept[(string) $name] = $value;
            }
        }
        // The rest.
        return $kept;
    }

    /**
     * @param array<string,string> $headers Carried headers.
     * @return array<string,string> Only the Accept and Accept-Language headers.
     */
    private function keepAcceptOnly(array $headers): array
    {
        // Rebuild with the harmless ones.
        $kept = [];
        // Look at each.
        foreach ($headers as $name => $value) {
            // Lower-case for comparison.
            $lower = strtolower((string) $name);
            // Only these two are content negotiation, not identity.
            if ($lower === 'accept' || $lower === 'accept-language') {
                $kept[(string) $name] = $value;
            }
        }
        // The rest.
        return $kept;
    }
}
