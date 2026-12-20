# Source register

One file per provider: `docs/sources/<provider>.md`. Nothing is collected from a provider until its file exists and the owner has signed it off (D-002, issue #19).

Each file records: which tier (1 official, 2 provider by provider, 3 any URL), the exact address or feed, terms and licence, what data it gives, rate limits observed, risk (low/medium/high), sign-off (who, when), and how to switch it off.

| Provider | Tier | Sign-off | File |
|---|---|---|---|
| (none yet) | | | |

Starting notes from the old Python prototype: `providers/UK_Sky.py`, `UK_Freely.py`, `UK_ITV.py`, `BauerRadio.py`, `RadioPlayer.py`, `UK_GlobalRadio.py`, `UK_Sky.regions.*`.
