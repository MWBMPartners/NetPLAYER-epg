# D-022: May an API key be carried inside the guide's web address for IPTV players?

**Date:** 2026-12-21
**Decided by:** the owner (Lance, MWBM Partners), answering a Claude Question in the M1 policy session.
**Status:** In force
**Supersedes:** none

## Question (plain words)
May an API key be carried inside the guide's web address for IPTV players?

## Answer
The owner chose: yes, but only a separate download-only key type.

A key kind that can fetch guide files and nothing else may be sent in the web address. It is hidden from our logs and snapshots, can be revoked instantly, and all other key types must use the Authorization header.

## What this rules out
Putting any normal (full-scope) key in a web address; logging the address with the key in it.

## Where it is implemented
Issues #59 (API keys), #58 (REST API), #21 (threat T1), #22 (redaction).
