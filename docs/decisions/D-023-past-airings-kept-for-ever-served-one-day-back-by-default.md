# D-023: How long are past airings kept, and how far back are they served?

**Date:** 2026-12-21
**Decided by:** the owner (Lance, MWBM Partners), answering a Claude Question in the M1 policy session.
**Status:** In force
**Supersedes:** D-015 (only the line that the served window goes 7 days back; the 14 days ahead and the rest of D-015 stand)

## Question (plain words)
How long are past airings kept, and how far back are they served?

## Answer
The owner said: keep permanently, but do not serve any older than 7 days in the past. The default served look-back is 1 day in the past, and a partner or user can change it with a parameter in the API call.

The database keeps every airing for ever (no 5-year limit). Anything served is limited to 7 days back at most; the default is 1 day back; a request parameter widens it up to 7. Applied reading: the same default and cap apply to the XMLTV, internal JSON and iptv-org JSON files; the parameter is the same for all three.

## What this rules out
Serving more than 7 days of past airings; deleting old airings on a schedule.

## Where it is implemented
Issues #26 (database), #55, #56, #58 (outputs and API), #86 (catch-up links), #23 (data inventory row 2).
