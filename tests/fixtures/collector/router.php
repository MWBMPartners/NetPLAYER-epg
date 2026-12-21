<?php
/**
 * Router for the localhost test server started by CurlTransportTest (php -S). Made-up content only.
 * Docs: https://www.php.net/manual/en/features.commandline.webserver.php
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

/**
 * @param array<mixed> $source An array such as $_SERVER or the query.
 * @param string $key The key to read.
 * @return string The value as text, or an empty string when absent.
 */
function pick(array $source, string $key): string
{
    // Absent keys give an empty string.
    if (!isset($source[$key]) || !is_scalar($source[$key])) {
        return '';
    }
    // Present: as text.
    return (string) $source[$key];
}

// The path part of the request.
$path = (string) parse_url(pick($_SERVER, 'REQUEST_URI'), PHP_URL_PATH);
// Query parameters as an array.
$query = [];
parse_str(pick($_SERVER, 'QUERY_STRING'), $query);

// Record every request so tests can prove which ones arrived.
$logFile = getenv('NPE_TEST_REQUEST_LOG');
// Only when the test asked for a log.
if (is_string($logFile) && $logFile !== '') {
    // One line: method, URI, Host header, then the User-Agent header.
    $line = pick($_SERVER, 'REQUEST_METHOD') . ' ' . pick($_SERVER, 'REQUEST_URI') . ' host=' . pick($_SERVER, 'HTTP_HOST') . ' ua=' . pick($_SERVER, 'HTTP_USER_AGENT') . "\n";
    // Appended under a lock because several workers may run.
    file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
}

// Small plain reply.
if ($path === '/ok') {
    // A custom header the test reads back.
    header('X-Test-Reply: yes');
    header('Content-Type: text/plain');
    echo 'hello';
    return;
}
// Echo the request headers back as text.
if ($path === '/echo-headers') {
    header('Content-Type: text/plain');
    // One line per header received.
    foreach (getallheaders() as $name => $value) {
        echo $name . ': ' . $value . "\n";
    }
    return;
}
// A body of the requested size, made of letters.
if ($path === '/big') {
    header('Content-Type: text/plain');
    echo str_repeat('a', (int) pick($query, 'bytes'));
    return;
}
// Ten mebibytes of zeros, gzip-compressed (a "decompression bomb").
if ($path === '/gzip-bomb') {
    header('Content-Type: text/plain');
    header('Content-Encoding: gzip');
    echo gzencode(str_repeat("\0", 10 * 1024 * 1024), 9);
    return;
}
// Many header lines.
if ($path === '/many-headers') {
    // The requested number of distinct headers.
    for ($i = 0; $i < (int) pick($query, 'count'); $i++) {
        header('X-Filler-' . $i . ': v');
    }
    echo 'x';
    return;
}
// One enormous header.
if ($path === '/huge-header') {
    header('X-Huge: ' . str_repeat('h', (int) pick($query, 'bytes')));
    echo 'x';
    return;
}
// A slow reply.
if ($path === '/sleep') {
    usleep((int) pick($query, 'ms') * 1000);
    echo 'late';
    return;
}
// A redirect that must not be followed.
if ($path === '/redirect') {
    header('Location: /ok', true, 302);
    echo 'moved';
    return;
}
// Anything else.
http_response_code(404);
echo 'not found';
