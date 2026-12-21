# Third-party notices

Every outside component, specification or source this project uses or draws on, with its licence (standard B14). Nothing is bundled yet; this list grows as code is added. Each pull request that adds a dependency or copies material updates it.

## Material we draw on

| Component | Used for | Licence | Status |
|---|---|---|---|
| [iptv-org/epg](https://github.com/iptv-org/epg) and [iptv-org/iptv](https://github.com/iptv-org/iptv) | Ideas, channel data shape and grabber logic, ported to PHP (issue #37) | Unlicense (public domain dedication) | Studied; no code copied yet. Credit given here and in any file that adapts it. |
| [XMLTV](https://wiki.xmltv.org/index.php/XMLTVFormat) format | The XMLTV output format | The format is described publicly; its DTD is GPL | **The DTD is not shipped.** We write our own XSD (issue #57) and refer to the official DTD by URL only. |
| [RadioDNS / Radioplayer](https://radiodns.org/) services | UK radio programme data | Terms set by the service; free account to be applied for (issues #43) | Not yet used. See `docs/sources/` once signed off. |

## PHP and JavaScript dependencies

None yet. When `composer.json` or a JavaScript package file appears, list each package here with its version, licence and copyright holder, and add the automated licence check (issue #15).

## Licences we accept without asking

MIT, BSD-2-Clause, BSD-3-Clause, Apache-2.0 (keep any NOTICE file), ISC, zlib, Unlicense and CC0-1.0. Anything else needs the owner's approval first (standard B14).
