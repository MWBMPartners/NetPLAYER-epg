# Source register

One file per provider: `docs/sources/<provider>.md`. Nothing is collected from a provider until its file exists and the owner has signed it off (D-002, issue #19).

Each file records: which tier (1 official, 2 provider by provider, 3 any URL), the exact address or feed, terms and licence, what data it gives, rate limits observed, risk (low/medium/high), sign-off (who, when), and how to switch it off.

| Provider | Tier | Sign-off | File |
|---|---|---|---|
| Radioplayer / RadioDNS | 1 (needs ClientID) | not signed off | [radioplayer-radiodns.md](radioplayer-radiodns.md) |
| BBC Developer Portal | 1 (needs key) | not signed off | [bbc-developer-portal.md](bbc-developer-portal.md) |
| Bauer Media | 3 | not signed off | [bauer-media.md](bauer-media.md) |
| Global (Global Player) | 3 | not signed off | [global-radio.md](global-radio.md) |

Starting notes from the old Python prototype: `providers/UK_Sky.py`, `UK_Freely.py`, `UK_ITV.py`, `BauerRadio.py`, `RadioPlayer.py`, `UK_GlobalRadio.py`, `UK_Sky.regions.*`.
