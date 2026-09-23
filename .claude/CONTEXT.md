# Project context — pyEPG (for Claude)

## What it is
A Python tool to download and process TV and radio programme guide data ("EPG" = electronic programme guide)
from UK broadcasters, intended to feed "NetPLAYER" (see `NetPLAYER-NACS.schema.txt` for the planned output shape).
Early-stage: mostly research notes (source web addresses) plus a small amount of code. ~460 lines total.

## Layout
- `main.py` — command-line entry. Options: `--netplayerid`, `--provider`, `--providerchannelid`. Loads every file in
  `providers/` at start-up. Only `BauerRadio` is partly handled.
- `funcGlobal.py` — shared helpers (timezone, Unix timestamp, data-type check).
- `providers/` — one file per source: `BauerRadio.py` (Bauer/Planet Radio API), `RadioPlayer.py` (notes only),
  `UK_Freely.py`, `UK_Sky.py` (notes only), `UK_ITV.py` (notes only), `UK_GlobalRadio.py` (empty),
  `UK_Sky.regions.txt/.xlsx` (Sky region code reference).
- `NetPLAYER-NACS.schema.txt` — draft outline of the output format.
- No tests, no API, no web interface. `requirements.txt` lists dependencies.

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

## Still open (issue #7)
- Freely postcode → network ID lookup not built (`getNetworkID` returns None for postcodes).
- `funcGlobal.getDataType` accepts decimals/True as numbers.
- Bauer `getInfoShowsURL` premium flag may be the wrong way round — owner to confirm.

## How to run
`pip install -r requirements.txt` then `python main.py --provider BauerRadio --providerchannelid ki1`.
Providers are loaded file-by-file from `providers/`; they import shared helpers with `import funcGlobal`
(works because the repo root is on Python's search path when running `main.py`).
Source files use Windows (CRLF) line endings — keep them that way when editing.

## Branches
- `main` — default branch. `alpha` — target for the eventual single PR (does not exist yet).
- Working branch: `claude/great-gauss-xebwvy`.
