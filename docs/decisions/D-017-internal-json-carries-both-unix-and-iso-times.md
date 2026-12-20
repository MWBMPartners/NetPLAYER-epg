# D-017: Does the internal JSON write times as numbers, as text, or both?

**Date:** 2026-12-20
**Decided by:** the owner (Lance, MWBM Partners). Their answer: "both".
**Status:** In force
**Supersedes:** the "Internal JSON" bullet and the "Applied reading" paragraph of D-016 (D-016 is never edited; this replaces those details only)

## Question (plain words)
In our own JSON file, should each time be a Unix number (seconds since 1 January 1970 UTC), a readable ISO 8601 text such as `2026-12-20T13:00:00Z`, or both?

## Answer
Both. Every timestamp in the internal JSON is written twice, always in UTC:
- the Unix number (whole seconds) is the canonical value, in a field such as `StartTimestamp`;
- the ISO 8601 UTC text, ending in `Z`, sits beside it in a matching field such as `StartTime`.

The two must always describe the same moment; a schema test checks that. Everything else in D-016 stands unchanged: XMLTV uses its UTC form with +0000, iptv-org JSON uses UTC, the channel's time zone name is for display only, and local-time or offset-carrying times are never used.

## What this rules out
A file carrying only one of the two forms; two forms that disagree; any non-UTC offset in either form.

## Where it is implemented
Issues #85 (schema), #56 (JSON exporter), #57 (schema and spec; add a check that each pair matches), #26 (database stores UTC).
