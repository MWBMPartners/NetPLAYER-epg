# Secrets: where they live and how they are handled

**Issue:** #22 (M1). **Rules:** B4 (no secrets in git; config outside the web root), rule A20 (only `public_html/` is public), B13 (deploy secrets only in GitHub's encrypted secrets), D-004 (shared hosting first). **Related:** `docs/THREAT-MODEL.md` (T5).

Terms: a *secret* is anything that lets someone act as us, such as a password, key or token. *libsodium* is the encryption library built into PHP (the `sodium` extension, listed in `docs/REQUIREMENTS.md`). *Rotation* means replacing a secret with a new one and retiring the old one.

## 1. Inventory
| Secret | Where it lives | Form |
|---|---|---|
| Database password | `config/database.php` | Plain text (needed to start the app), file mode 0600 |
| Master encryption key (32 random bytes) | `config/secret.key` (on a VPS later: an environment variable) | Raw key, file mode 0400 |
| Provider credentials: Radioplayer/RadioDNS ClientID (#43), BBC (#44), later paid feeds (#77) and TMDB/TheTVDB (#79, #80) | `config/credentials.enc.json` | Encrypted with the master key |
| API key pepper (the secret used to hash partner keys, #59) | `config/credentials.enc.json` | Encrypted |
| Partner API keys | Database | Only an HMAC-SHA-256 hash and a short public prefix. The full key is shown once and never stored |
| Admin passwords | Database | Argon2id hash (B4). Never stored or logged as plain text |
| Admin TOTP seeds (#61) | Database | Encrypted with the master key |
| Passkey public keys (#61) | Database | Not secret, stored as is |
| Deploy credentials (server login, SFTP) | GitHub Actions encrypted secrets only (B13) | Never in the repo |
| Outgoing mail login (only if email alerts are chosen, `docs/FETCH-ETIQUETTE.md` question 4) | `config/credentials.enc.json` | Encrypted |

None of these is ever in git. The repo carries only `config/*.example.*` files with fake values, and `.gitignore` excludes the real ones.

## 2. How the encryption works
- Each value is encrypted with `sodium_crypto_aead_xchacha20poly1305_ietf_encrypt()`. It uses a fresh random *nonce* (a one-time number) and the secret's name as "additional data", so a value cannot be moved into another slot unnoticed.
- The key is created at install with `sodium_crypto_aead_xchacha20poly1305_ietf_keygen()` by a `bin/` command, never typed by hand.
- Decrypted values exist only in memory, for the request that needs them, and are wiped with `sodium_memzero()` afterwards.
- **What it protects against:** a copy of the credentials file, or a database backup, leaking on its own.
- **What it does not protect against:** someone who can run code as our user on the server, because they can read the key too. That is why file permissions and the folder layout matter as much as the encryption.

## 3. Setting and changing secrets
- **Main route: a command over SSH.** `bin/secrets set <name>` reads the value from the keyboard without showing it, so it is never saved in shell history.
- Never pass a secret as a command-line argument or in a cron line. Other users on a shared server can see running commands.
- **If the host has no SSH (open question 1):** a write-only admin form. It requires signing in again (passkey or TOTP), never shows the stored value, and writes only "secret X changed by Y" to the audit log.
- The admin site never displays a secret once it is saved.

## 4. Rotation
| Secret | When | How |
|---|---|---|
| Master key | Yearly, and at once on any suspicion | `bin/secrets rotate-key` creates a new key, re-encrypts everything and runs a test. The old key is deleted only after the new one is confirmed working |
| Provider credentials | When the provider requires it, when someone with access leaves, or on suspicion | Get a new credential from the provider's portal, set it, then revoke the old one there |
| Partner API keys | On request, on suspicion, or at contract end | Issue a new key. The old one keeps working for an overlap period (default 14 days, a setting); if leaked, it is revoked at once |
| Database password | On suspicion, after hosting staff have had access, or when someone with access leaves | Change it in the host panel and in `config/database.php` together |
| Admin passwords | Only on suspicion (no forced periodic change, following current NIST guidance) | Self-service. TOTP and passkeys are reset only after an identity check |
| Deploy credentials | On suspicion, or when someone leaves | Update them in GitHub's encrypted secrets |

## 5. Never logged, never shown, never sent
- These must never appear in logs, error messages, snapshots, exports, dashboards, git, CI output, issue comments or AI-tool prompts (B4): passwords, the master key, decrypted credentials, full API keys, TOTP seeds, session IDs, CSRF tokens, `Authorization` and `Cookie` headers.
- The HTTP client (#30) and snapshot store (#32) write `[redacted]` in place of:
  - the `Authorization`, `Cookie` and `Set-Cookie` headers
  - query parameters named like `key`, `apikey`, `api_key`, `token`, `client_id`, `secret`, `signature` or `sig` (the list is kept in code and can be extended per provider in its source file)
- Logs identify API keys only by their public prefix.
- `display_errors` is off in production. Database connection errors are logged without host, user or password.
- A unit test sends known fake secrets through every logger and fails if any of them appears.

## 6. Backups
- Database backups hold only hashed or encrypted secrets. They are still confidential, because they contain personal data (`docs/DATA-INVENTORY.md`).
- The master key is backed up separately from both the database and `config/credentials.enc.json` (open question 2). A backup that holds the key and the encrypted file together defeats the encryption.
- Losing the key can be recovered from: provider credentials are entered again and admins set up TOTP again. Do not make extra copies "just in case".
- Backups are made and their restore tested as B13 requires (at least once a quarter). This has no issue yet; see the gaps in `docs/THREAT-MODEL.md`.

## 7. Shared-hosting constraints (D-004)
- **No safe environment variables.** Most shared hosts only let you set them in `.htaccess` inside `public_html/`, which is the public side. So the key is a file in `config/`.
- **PHP must run as our own account** (PHP-FPM or suPHP). If it runs as a shared user such as `nobody`, other customers' scripts might read our files. The install check reports this to the owner as a blocker.
- **Permissions:** `config/` 0700, its files 0600, the key 0400. The install check refuses to run if they are looser.
- **Error log location.** Many shared hosts write PHP's `error_log` file into the script's own folder, which would be inside `public_html/`. We set `error_log` to `storage/logs/` explicitly.
- **Sessions and temp files** go in `storage/sessions/` and `storage/tmp/`, never the shared `/tmp`.
- **The host can see `config/`.** Its own backups and staff have access. We accept and record this, and it is why the valuable credentials are encrypted.
- No `phpinfo()` page anywhere, ever.
- **On a VPS later,** the key moves to an environment variable or a root-owned file outside the site folder. The code supports both.

## 8. If a secret leaks
1. Rotate it at once (section 4) and revoke the old one where it was issued.
2. Check the logs for any use of the old secret.
3. If it was a provider credential, tell the provider if their terms require it.
4. If personal data may have been exposed, follow the breach steps in `docs/DATA-INVENTORY.md`. The regulator may need telling within 72 hours (B5), and the owner decides.
5. Record what happened in the issue tracker, without the secret itself.

## Open questions for the owner
1. **Does the hosting account give SSH (command-line) access?** This is a fact about your host rather than a preference.
   - If yes, secrets are set only by command, so no secret ever passes through a web page. **Recommended.**
   - If no, the write-only admin form is built.
   The form adds one more web page an attacker could aim at. SSH-only means whoever manages secrets needs SSH access.
2. **Where is the offline copy of the master key kept?**
   - (a) In the owner's password manager, apart from the backups. **Recommended.**
   - (b) With the server backups.
   - (c) Nowhere.
   With (b), one stolen backup reveals every provider credential. With (c), losing the server means re-entering every provider credential, and every admin has to set up their two-factor app again.

## Answers (2026-12-21)
The questions above were answered by the owner or settled from their principles. Records: docs/decisions/D-018 to D-026.
1. No SSH on the current host, so secrets are set by the write-only admin form (D-020).
2. The offline copy of the master key lives in the owner's password manager (D-026, applied reading).
