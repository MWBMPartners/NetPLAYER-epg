# Requirements and prerequisites: NetPLAYER EPG

## To build and run
- PHP 8.4 or newer (targets 8.5 and 8.6). Extensions: `mysqli`, `sqlite3`, `curl`, `zlib`, `sodium`, `mbstring`, `xml`/`dom`. Optional: `imagick` with librsvg (SVG to PNG), later `pgsql` and `sqlsrv`.
- MySQL 8.x or MariaDB; SQLite for tests and small installs.
- A way to run cron every 1 to 5 minutes. No always-on process is required (D-004).
- HTTPS for the API and admin site. The domain's web root must be set to `public_html/` (rule A20); everything else sits beside it.
- Composer for dev tools only (PHPUnit, PHPStan); runtime dependencies kept minimal and licence-checked (B14).

## Needed from the owner (tracked as issues)
- Radioplayer developer account and RadioDNS ClientID (#43).
- BBC Developer Portal access (#44).
- Decision on Radio Times / Digiguide licences (#50).
- Budget decision for paid listings before M10 (#77).
- Sign-off of each source in `docs/sources/` before it is used (D-002, #19).

## Standards that apply (re-checked each session)
B1 comments, B2 testing, B3 web, B4 security, B5 privacy, B6 accessibility, B7 PHP, B8 databases, B11 CI, B12 releases, B13 live safety, B14 licences. B9 (Swift) and B10 (Rust) do not apply.

## Hard rules for this project
- PHP: full notation for conditionals (no shorthand), MySQLi with prepared statements, no PDO, backtick every SQL identifier.
- Never commit `_sql/_legacy/` (large, contains personal data) or any secret.
- Every PHP-built interface is fully responsive, modern, professional (not generic or AI-looking) and valid HTML5 (D-012), with B3, B6 and the C6 polish check.
- All code in every language is fully commented (B1), validated and linted automatically in CI, and modern and to industry standard (D-013).
- All output timestamps are UTC (D-016); the internal JSON carries each as both a Unix number and ISO 8601 text (D-017); tests cover BST/GMT changes.
- Output file formats keep a schema and spec in `docs/spec/`, validated in CI.
