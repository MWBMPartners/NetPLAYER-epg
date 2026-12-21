# Third-party notices

Every outside component, specification or source this project uses or draws on, with its licence (standard B14). Nothing is bundled yet; this list grows as code is added. Each pull request that adds a dependency or copies material updates it.

## Material we draw on

| Component | Used for | Licence | Status |
|---|---|---|---|
| [iptv-org/epg](https://github.com/iptv-org/epg) and [iptv-org/iptv](https://github.com/iptv-org/iptv) | Ideas, channel data shape and grabber logic, ported to PHP (issue #37) | Unlicense (public domain dedication) | Studied; no code copied yet. Credit given here and in any file that adapts it. |
| [XMLTV](https://wiki.xmltv.org/index.php/XMLTVFormat) format | The XMLTV output format | The format is described publicly; its DTD is GPL | **The DTD is not shipped.** We write our own XSD (issue #57) and refer to the official DTD by URL only. |
| [RadioDNS / Radioplayer](https://radiodns.org/) services | UK radio programme data | Terms set by the service; free account to be applied for (issues #43) | Not yet used. See `docs/sources/` once signed off. |

## PHP and JavaScript dependencies

Development tools only (installed with `composer install`, never shipped to the server). Production code has no third-party packages yet.

| Package | Licence | Used for |
|---|---|---|
| phpunit/phpunit 12 and its sebastian/*, phar-io/*, phpunit/* helpers | BSD-3-Clause | Tests |
| phpstan/phpstan 2 | MIT | Static analysis |
| squizlabs/php_codesniffer 3 | BSD-3-Clause | Code style |
| nikic/php-parser 5 | BSD-3-Clause | Used by PHPUnit and PHPStan |

The licence check (`bin/check-licences.php`, run in CI) fails if any installed package uses a licence outside the approved list below.

## Licences we accept without asking

MIT, BSD-2-Clause, BSD-3-Clause, Apache-2.0 (keep any NOTICE file), ISC, zlib, Unlicense and CC0-1.0. Anything else needs the owner's approval first (standard B14).
