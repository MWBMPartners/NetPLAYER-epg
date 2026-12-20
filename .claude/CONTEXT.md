# Project context — pyEPG (for Claude)

## What it is
A Python tool to download and process TV and radio programme guide data ("EPG" = electronic programme guide)
from UK broadcasters, intended to feed "NetPLAYER" (see `NetPLAYER-NACS.schema.txt` for the planned output shape).
Early-stage: it runs and builds the right web addresses for Bauer Radio and Freely, but doesn't yet download or
save guide data. User-facing docs: `README.md` (setup, usage, providers table) and `CHANGELOG.md`.

## Layout
- `main.py` — command-line entry. Options: `--netplayerid`, `--provider`, `--providerchannelid`; `--help` lists
  providers + an example (this is the "in-app help"). Loads every file in `providers/` at start-up. Only
  `BauerRadio` is available from the command line so far.
- `funcGlobal.py` — shared helpers (timezone, Unix timestamp, data-type check).
- `providers/` — one file per source: `BauerRadio.py` (Bauer/Planet Radio API), `RadioPlayer.py` (notes only),
  `UK_Freely.py` (URL builders + postcode → network ID lookup), `UK_Sky.py` (notes only), `UK_ITV.py` (notes only), `UK_GlobalRadio.py` (empty),
  `UK_Sky.regions.txt/.xlsx` (Sky region code reference).
- `NetPLAYER-NACS.schema.txt` — draft outline of the output format.
- `tests/test_pyepg.py` — 16 automated tests (`python -m unittest discover tests -v`); no internet needed.
- No API and no web interface (so no OpenAPI/Swagger). `requirements.txt` lists dependencies.

## Dependencies (from imports)
`requests`, optional `pytz` (Python 3.9+ uses built-in `zoneinfo`). MySQL import removed (unused).

## Known problems — all FIXED 2026-09-23 in commit a11b727 (kept here for history)
1. [#2] `providers/__init__.py` uses `from BauerRadio.py import *` — invalid (should be `from .BauerRadio import *`).
2. [#1] `providers/UK_Freely.py` has `from .. import global` — `global` is a reserved word, so the file cannot load;
   this stopped `main.py` from starting.
3. [#3] `funcGlobal.getUNIXTimestamp` calls `funcGlobal.getTimestampModule()` — the function is actually named
   `getTimezoneModule`, and `funcGlobal` isn't imported inside itself. Same misnamed call in `UK_Freely.py`.
4. [#4] `getUNIXTimestamp` sets `tzinfo` to a text string (e.g. "Europe/London") instead of a timezone object.
5. [#5] `main.py` calls `getInfoShowsURL` directly but it lives in `providers/BauerRadio.py` and isn't imported by name.
6. [#6] `mysql.connector` is imported in `main.py`, `BauerRadio.py` and `UK_Freely.py` but never used (fails if not installed).

## Issue #7 status
- Bauer premium flag — fixed, in `alpha` (PR #8).
- Stricter number check (`getDataType`: plain 0–9 whole numbers only) — done on working branch.
- Freely postcode lookup — built on working branch, **not yet checked against the live Freely site** (the cloud
  environment blocks freely.co.uk and the reply format isn't published). `findNetworkID` accepts a bare number or
  JSON key nid/networkId/network_id/network at any depth; anything else → None.

## How to run
`pip install -r requirements.txt` then `python main.py --provider BauerRadio --providerchannelid ki1`.
Providers are loaded file-by-file from `providers/`; they import shared helpers with `import funcGlobal`
(works because the repo root is on Python's search path when running `main.py`).
Source files use Windows (CRLF) line endings — keep them that way when editing.

## Branches
- `main` — default branch. `alpha` — created from `main` 2026-09-23; target for the single PR.
- Working branch: `claude/great-gauss-xebwvy`.
