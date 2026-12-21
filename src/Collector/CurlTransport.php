<?php
/**
 * The real HTTP transport, built on PHP's cURL extension (collector design section 1, threat model T3).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

use CurlHandle;

/**
 * Sends one GET request to one pinned IP address. It never follows redirects, never uses a proxy, always checks
 * the TLS certificate, and stops reading when the body or the headers grow too big.
 * It applies no address policy itself: SafeHttpClient decides which addresses may be used.
 * Docs: https://www.php.net/manual/en/book.curl.php and https://curl.se/libcurl/c/curl_easy_setopt.html
 */
final class CurlTransport implements HttpTransport
{
    /**
     * Most header bytes accepted (64 KiB).
     */
    public const MAX_HEADER_BYTES = 65536;

    /**
     * Most header lines accepted.
     */
    public const MAX_HEADER_LINES = 100;

    /**
     * Connections slower than this many bytes a second for LOW_SPEED_SECONDS are dropped.
     */
    public const LOW_SPEED_BYTES = 1024;

    /**
     * See LOW_SPEED_BYTES.
     */
    public const LOW_SPEED_SECONDS = 15;

    /**
     * Builds the cURL options for a request, without the per-transfer callbacks. Public so tests can check them.
     *
     * @param PinnedRequest $request The checked request.
     * @return array<int,mixed> Options for curl_setopt_array().
     */
    public function buildOptions(PinnedRequest $request): array
    {
        // Which schemes may be used, both for the request and for any redirect.
        $protocols = 'https';
        if ($request->allowHttp) {
            $protocols = 'http,https';
        }
        // The IP address goes in brackets when it is IPv6.
        $address = $request->pinnedIp;
        if (str_contains($address, ':')) {
            $address = '[' . $address . ']';
        }
        // Start with the options that are the same everywhere.
        $options = [
            CURLOPT_URL => $request->url, // what to fetch
            CURLOPT_HTTPGET => true, // GET only
            CURLOPT_FOLLOWLOCATION => false, // redirects are followed by hand, never by cURL
            CURLOPT_PROXY => '', // no proxy at all
            CURLOPT_NOPROXY => '*', // and proxy environment variables are ignored
            CURLOPT_SSL_VERIFYPEER => true, // check the certificate chain
            CURLOPT_SSL_VERIFYHOST => 2, // check the certificate matches the host name
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2, // TLS 1.2 or newer
            CURLOPT_CONNECTTIMEOUT_MS => $request->connectTimeoutMs, // connection limit
            CURLOPT_TIMEOUT_MS => $request->totalTimeoutMs, // whole-transfer limit
            CURLOPT_LOW_SPEED_LIMIT => self::LOW_SPEED_BYTES, // too-slow limit, bytes a second
            CURLOPT_LOW_SPEED_TIME => self::LOW_SPEED_SECONDS, // for this many seconds
            CURLOPT_ENCODING => 'gzip', // ask for gzip; the write callback counts un-gzipped bytes
            CURLOPT_MAXFILESIZE_LARGE => $request->maxBytes, // refuse a declared size over the cap
            CURLOPT_RESOLVE => [$request->host . ':' . $request->port . ':' . $address], // pin the address
            CURLOPT_FRESH_CONNECT => true, // never reuse a connection to another address
            CURLOPT_FORBID_REUSE => true, // and never keep this one
            CURLOPT_NOSIGNAL => true, // timeouts must not use signals
            CURLOPT_HEADER => false, // headers come through the header callback
        ];
        // Protocol restriction: the string form needs libcurl 7.85; older builds use the bitmask.
        $protocolsStr = $this->constantValue('CURLOPT_PROTOCOLS_STR');
        $redirStr = $this->constantValue('CURLOPT_REDIR_PROTOCOLS_STR');
        if ($protocolsStr !== null && $redirStr !== null) {
            // Modern form.
            $options[$protocolsStr] = $protocols;
            $options[$redirStr] = $protocols;
        } else {
            // Older form: a bit mask of allowed protocols.
            $mask = CURLPROTO_HTTPS;
            if ($request->allowHttp) {
                $mask = CURLPROTO_HTTPS | CURLPROTO_HTTP;
            }
            $options[CURLOPT_PROTOCOLS] = $mask;
            $options[CURLOPT_REDIR_PROTOCOLS] = $mask;
        }
        // Request headers as "Name: value" lines.
        $lines = [];
        foreach ($request->headers as $name => $value) {
            // One line per header.
            $lines[] = $name . ': ' . $value;
        }
        // An empty "Expect" stops cURL adding its own.
        $lines[] = 'Expect:';
        // Attach the header lines.
        $options[CURLOPT_HTTPHEADER] = $lines;
        // The cookie engine is never switched on, so CURLOPT_COOKIEFILE is deliberately not set.
        return $options;
    }

    /**
     * Compares the address cURL really used with the one we pinned. Both are normalised with inet_pton, so
     * "::1" and "0:0:0:0:0:0:0:1" are equal.
     *
     * @param string $pinned The pinned IP address.
     * @param string $actual CURLINFO_PRIMARY_IP.
     * @return bool True when they are the same address.
     */
    public static function primaryIpMatches(string $pinned, string $actual): bool
    {
        // Turn both into raw bytes; invalid text gives false.
        $a = inet_pton($pinned);
        $b = inet_pton($actual);
        // An unreadable address never matches.
        if ($a === false || $b === false) {
            return false;
        }
        // Equal bytes mean the same address.
        return $a === $b;
    }

    /**
     * @param PinnedRequest $request The checked request.
     * @return TransportReply The reply; a transfer stopped by the size cap is returned with the flag set.
     * @throws TransportFailed When the transfer fails.
     */
    public function send(PinnedRequest $request): TransportReply
    {
        // Per-transfer state, shared with the callbacks by reference.
        $body = '';
        $received = 0;
        $sizeCapHit = false;
        $headerBytes = 0;
        $headerLines = 0;
        $headerCapHit = false;
        $headers = [];
        $maxBytes = $request->maxBytes;
        // Start the stop-watch.
        $started = hrtime(true);
        // Create the handle.
        $handle = curl_init();
        // Collect the body, counting un-gzipped bytes.
        $write = static function (CurlHandle $h, string $chunk) use (&$body, &$received, &$sizeCapHit, $maxBytes): int {
            // How many more bytes fit.
            $room = $maxBytes - $received;
            // The chunk fits entirely.
            if (strlen($chunk) <= $room) {
                $body .= $chunk;
                $received += strlen($chunk);
                return strlen($chunk);
            }
            // Keep what fits, flag the overflow, and return a short count so cURL aborts.
            $body .= substr($chunk, 0, $room);
            $received += $room;
            $sizeCapHit = true;
            return 0;
        };
        // Collect headers, enforcing the caps.
        $headerFn = static function (CurlHandle $h, string $line) use (&$headers, &$headerBytes, &$headerLines, &$headerCapHit): int {
            // Count bytes and lines.
            $headerBytes += strlen($line);
            $headerLines++;
            // Over either cap: flag and abort.
            if ($headerBytes > CurlTransport::MAX_HEADER_BYTES || $headerLines > CurlTransport::MAX_HEADER_LINES) {
                $headerCapHit = true;
                return 0;
            }
            // Remove the line ending.
            $text = rtrim($line, "\r\n");
            // A status line starts a new response (for example after "100 Continue"): forget earlier headers.
            if (str_starts_with($text, 'HTTP/')) {
                $headers = [];
                return strlen($line);
            }
            // Blank line or a line without a colon carries nothing.
            $colon = strpos($text, ':');
            if ($colon === false || $colon === 0) {
                return strlen($line);
            }
            // Name in lower case, value trimmed.
            $name = strtolower(trim(substr($text, 0, $colon)));
            $value = trim(substr($text, $colon + 1));
            // Append to that name's list.
            $headers[$name][] = $value;
            // Tell cURL the line was handled.
            return strlen($line);
        };
        // Apply the fixed options and then the callbacks.
        curl_setopt_array($handle, $this->buildOptions($request));
        curl_setopt($handle, CURLOPT_WRITEFUNCTION, $write);
        curl_setopt($handle, CURLOPT_HEADERFUNCTION, $headerFn);
        // Run the transfer.
        curl_exec($handle);
        // What happened.
        $errno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $primaryIp = (string) curl_getinfo($handle, CURLINFO_PRIMARY_IP);
        // Milliseconds taken.
        $durationMs = (int) round((hrtime(true) - $started) / 1_000_000);
        // Header cap beats everything else.
        if ($headerCapHit) {
            throw new TransportFailed(TransportFailed::HEADER_CAP, false, 'The reply headers were too big.');
        }
        // An error that is not our own size abort.
        if ($errno !== 0 && !$sizeCapHit && $errno !== CURLE_FILESIZE_EXCEEDED) {
            throw $this->failureFor($errno);
        }
        // A declared size over the cap (cURL refused before reading the body).
        if ($errno === CURLE_FILESIZE_EXCEEDED) {
            $sizeCapHit = true;
        }
        // The connection must have gone to the pinned address.
        if ($primaryIp !== '' && !self::primaryIpMatches($request->pinnedIp, $primaryIp)) {
            throw new TransportFailed(TransportFailed::ABORTED, false, 'The connection went to an address other than the pinned one.');
        }
        // Hand back the reply.
        return new TransportReply($status, $headers, $body, $primaryIp, $durationMs, $received, $sizeCapHit);
    }

    /**
     * Turns a cURL error number into a TransportFailed with a fixed message (never cURL's own text, which can
     * repeat the URL).
     *
     * @param int $errno The cURL error number, https://curl.se/libcurl/c/libcurl-errors.html
     * @return TransportFailed The exception to throw.
     */
    private function failureFor(int $errno): TransportFailed
    {
        // Time ran out.
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            return new TransportFailed(TransportFailed::TIMEOUT, true, 'The request timed out (cURL error ' . $errno . ').');
        }
        // Name lookup, connect, empty reply, send and receive failures: a later try may work.
        if (in_array($errno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_GOT_NOTHING, CURLE_SEND_ERROR, CURLE_RECV_ERROR, CURLE_PARTIAL_FILE], true)) {
            return new TransportFailed(TransportFailed::CONNECT, true, 'The connection failed (cURL error ' . $errno . ').');
        }
        // TLS problems: 35 handshake, 51 and 60 certificate, 58 and 64 and 66 and 77 local TLS set-up, 83 pinned key.
        if (in_array($errno, [35, 51, 58, 59, 60, 64, 66, 77, 80, 83, 90, 91], true)) {
            return new TransportFailed(TransportFailed::TLS, false, 'The secure connection failed (cURL error ' . $errno . ').');
        }
        // Everything else (including a protocol that is not allowed).
        return new TransportFailed(TransportFailed::ABORTED, false, 'The transfer was stopped (cURL error ' . $errno . ').');
    }

    /**
     * @param string $name A cURL constant name.
     * @return int|null Its value, or null when this PHP or libcurl does not have it.
     */
    private function constantValue(string $name): ?int
    {
        // Missing constant.
        if (!defined($name)) {
            return null;
        }
        // Read it indirectly so older builds do not fail at compile time.
        $value = constant($name);
        // Only integers are option numbers.
        if (!is_int($value)) {
            return null;
        }
        // The option number.
        return $value;
    }
}
