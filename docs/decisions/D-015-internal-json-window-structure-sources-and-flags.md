# D-015: How is the internal JSON file laid out?

**Date:** 2026-12-20
**Decided by:** the owner (Lance, MWBM Partners), answering four questions about the NACS draft (D-014).
**Status:** In force
**Supersedes:** none (refines D-014)

## Questions and answers (plain words)
1. **How much time does one response cover?** Not just now, next and later. As much as possible: up to 7 or 14 days ahead, and the last 7 days back as well. The past airings are for linking to official on-demand and catch-up services by deep link (a web address that opens that exact programme in the service). One list of airings, each in the same layout; "now" is simply the entry covering the current time.
2. **How are several channels held in one file?** Channels, with each channel's airings inside it (recommended option chosen).
3. **Do partner files show which source supplied each value?** On request only. Normal files show no sources. An option (?include=sources), allowed only for admin API keys, adds a source note per field group. Any credit a licence requires goes in one file-wide credit line.
4. **What do the "available" flags mean?** Both meanings: (a) "also on elsewhere": the same programme is showing in that format on another channel, with a link to it; (b) "channel capability": the channel can broadcast in that format (held in the Channel block). Neither exists in XMLTV or iptv-org, so they are dropped on export.

## Applied from the owner's principles (not asked; tell me if wrong)
- Typos fixed (EpisodeEndTimestamp, Properties); the second availableHD was a slip; Episode moved out from under SeasonGenre; SeasonGenre becomes a Genres list.
- Logos become a list of versions (url, format, width, height, tags, in-use, base64 only with ?embed=logos), SVG first (D-006).
- Times are ISO 8601 in UTC; Duration is calculated. Field names keep the owner's PascalCase; converters rename them per target.
- Fields XMLTV and iptv-org have but the draft lacks are added as optional: channel ID, channel number, credits, categories, keywords, language, country, age rating, star rating, subtitles, images, web links, episode numbering with its system.
- Fields with no equivalent in XMLTV or iptv-org stay in the internal format and are dropped on export (listed in the mapping table, issue #85).

## What this rules out
A now/next/later-only format; one channel per file; sources always visible; losing the past 7 days of airings.

## Where it is implemented
Issue #85 (schema), #86 (catch-up deep links), #57 (schemas and spec), #55 and #56 (exporters), #33 and the retention setting in #23 (7 days back kept).
