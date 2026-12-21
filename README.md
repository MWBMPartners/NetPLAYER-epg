# NetPLAYER EPG
Channel and Programme Information System for NetPLAYER and associated applications/systems

NetPLAYER EPG collects programme guide information ("EPG" – Electronic Programme Guide: what's on, when, and on which
channel) from UK TV and radio providers, and prepares it for **NetPLAYER**. The planned output layout is sketched
in [`NetPLAYER-NACS.schema.txt`](NetPLAYER-NACS.schema.txt).

> **Direction changed (2026-12-20):** this project is being rebuilt as a PHP system. Read `docs/PROJECT-PLAN.md`; the current state is in `docs/HANDOFF.md`. The Python notes further down describe the old prototype, which will be retired (issue #18).
>
> **Status: early development (PHP).** Built so far: the database layer, the merge engine, the legacy importer and the collector engine with one reference provider on fixtures. Nothing is fetched from a real provider yet (sources need the owner's sign-off, `docs/sources/`), and there is no API or admin screen yet.

## The PHP system

Needs PHP 8.4 or newer and [Composer](https://getcomposer.org/). Copy `config/database.example.php` and `config/collector.example.php` to `config/database.php` and `config/collector.php` (git ignores the copies) and fill them in.

```bash
composer install
composer test        # PHPUnit
composer stan        # PHPStan level 8
composer cs          # code style
php bin/migrate.php up                       # create or update the database
php bin/collector.php status                 # providers, queue and dead letters
php bin/collector.php run                    # one time-boxed collector run (cron calls this; see docs/COLLECTOR-CRON.md)
php bin/import-legacy.php --file=_sql/_legacy/exports/NAME.sql --dry-run
php bin/check-decisions.php                  # decision register check (also run in CI)
```

Documents: `docs/GOALS.md`, `docs/REQUIREMENTS.md`, `docs/PROJECT-PLAN.md`, `docs/DATABASE-DESIGN.md`, `docs/COLLECTOR-DESIGN.md`, `docs/COLLECTOR-CRON.md`, `docs/FETCH-ETIQUETTE.md`, `docs/THREAT-MODEL.md`, `docs/SECRETS.md`, `docs/DATA-INVENTORY.md`, `docs/sources/` (source register) and `docs/decisions/` (every owner decision).

## The old Python prototype

> It starts and builds the right web addresses for Bauer Radio and Freely. It does not download or save guide data.

## Requirements

- Python 3.9 or newer (3.6–3.8 also work: `requirements.txt` then installs `pytz` for timezone handling)
- The packages in [`requirements.txt`](requirements.txt)

```bash
pip install -r requirements.txt
```

## How to use

Run from the command line:

```bash
python main.py --provider BauerRadio --providerchannelid ki1
```

| Option | What it means |
|---|---|
| `--provider` | Which provider to get data from (see the table below), e.g. `BauerRadio` |
| `--providerchannelid` | The provider's own ID for the channel, e.g. Bauer station code `ki1` (Kiss) |
| `--netplayerid` | A NetPLAYER channel ID *(not yet supported)* |
| `--help` | Show the built-in help |

You can run `main.py` from any folder; it finds its `providers` folder itself.

## Providers

| Provider | File | What works today |
|---|---|---|
| Bauer Media radio (Kiss, Hits Radio, Absolute, …) | `providers/BauerRadio.py` | Builds web addresses for shows, now playing and podcasts. Shows are available from the command line. |
| Freely (UK TV) | `providers/UK_Freely.py` | Builds web addresses for channel list, now/next and full schedule. Can look up a Freely network ID from a postcode.\* |
| Sky UK | `providers/UK_Sky.py` | Notes only. Region codes in `UK_Sky.regions.txt` / `.xlsx`. |
| ITV | `providers/UK_ITV.py` | Notes only |
| Radioplayer | `providers/RadioPlayer.py` | Notes only |
| Global Radio | `providers/UK_GlobalRadio.py` | Placeholder (empty) |

\* The Freely postcode lookup hasn't yet been checked against the live Freely website, because Freely doesn't publish
the format of its reply. It returns nothing (rather than a wrong answer) if the reply isn't understood. See
[issue #7](https://github.com/MWBMPartners/pyEPG/issues/7).

## Project layout

```
main.py                     Command-line entry point
funcGlobal.py               Shared helpers (timestamps, timezone, number checks)
providers/                  One file per data provider (see table above)
tests/                      Automated tests
NetPLAYER-NACS.schema.txt   Draft outline of the output format
requirements.txt            Python packages needed
```

## Running the tests

```bash
python -m unittest discover tests -v
```

The tests don't need internet access; replies from the providers' websites are simulated.

## Notes for contributors

- Work happens on a working branch and is merged into `alpha` through a single pull request.
- The Python files use Windows-style line endings (CRLF). Please keep them that way.
- Timestamps are worked out for the `Europe/London` timezone by default and handle summer/winter time.
- See [CHANGELOG.md](CHANGELOG.md) for what has changed.
- AI assistants (Claude Code, Codex, etc.): start with [`docs/HANDOFF.md`](docs/HANDOFF.md) and
  [`AGENTS.md`](AGENTS.md).
