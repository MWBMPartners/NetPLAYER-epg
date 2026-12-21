# D-018: How does the NetPLAYER app get guide data from this system?

**Date:** 2026-12-21
**Decided by:** the owner (Lance, MWBM Partners), answering a Claude Question in the M1 policy session.
**Status:** In force
**Supersedes:** none

## Question (plain words)
How does the NetPLAYER app get guide data from this system?

## Answer
The owner chose: through a NetPLAYER server, not directly from viewers' devices.

The NetPLAYER app never contacts this system. A NetPLAYER-side server holds the API key and passes guide data on to the app.

## What this rules out
A key built into the app; any direct call from a viewer's phone or TV to this API; collecting viewers' IP addresses in our logs.

## Where it is implemented
Issues #21 (threat T1), #58 (REST API), #59 (API keys), #23 (data inventory row 6). NetPLAYER's own server side is outside this repository.
