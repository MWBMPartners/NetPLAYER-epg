<?php
/**
 * A URL that has passed the checks of UrlPolicy.
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Collector;

/**
 * Immutable parts of a checked URL. The fragment (after "#") is already dropped.
 */
final readonly class ParsedUrl
{
    /**
     * @param string $scheme "https" or "http", lower case.
     * @param string $host Lower-case ASCII host name (never an IP address).
     * @param int $port The port to connect to.
     * @param string $pathAndQuery Path plus optional "?query", always starting with "/".
     */
    public function __construct(
        public string $scheme, // https or http
        public string $host, // checked host name
        public int $port, // port number
        public string $pathAndQuery // what follows the host
    ) {
    }

    /**
     * @return string The full URL again, with the port written only when it is not the scheme's default.
     */
    public function toString(): string
    {
        // Start with the scheme and host.
        $url = $this->scheme . '://' . $this->host;
        // The default port for the scheme is left out.
        $default = 443;
        // http uses 80.
        if ($this->scheme === 'http') {
            $default = 80;
        }
        // Add the port only when it differs from the default.
        if ($this->port !== $default) {
            $url .= ':' . $this->port;
        }
        // Finish with the path and query.
        return $url . $this->pathAndQuery;
    }
}
