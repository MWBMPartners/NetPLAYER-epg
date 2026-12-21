# Data inventory: what we hold, why, and for how long

**Issue:** #23 (M1). **Standard:** B5. **Laws:** UK GDPR, the Data Protection Act 2018 and PECR (as amended, including by the Data (Use and Access) Act 2025), and EU GDPR for any partner contacts in the EU. Where they differ, the stricter rule applies.
**Decisions:** D-001 (named partners only), D-009 (legacy import), D-015 (7 days back kept). **Related:** `docs/SECRETS.md`, `docs/THREAT-MODEL.md`.
This is a technical baseline, not legal advice. Lawful bases and retention periods marked *proposed* need the owner's confirmation (open questions 1 and 5).

Terms:
- *Personal data*: anything about an identifiable person, such as a name, email or IP address.
- *Lawful basis*: the legal reason GDPR requires before personal data can be used.
- *Controller*: the organisation responsible for the data, here MWBM Partners Ltd.
- *Pseudonymise*: replace names with codes.

**Correction to the summary on issue #23:** admin accounts are not the only personal data. Partner contacts, IP addresses in logs, and the names of presenters and performers in programme listings are personal data too.

## 1. Inventory (every "kept for" period is a setting; the defaults are proposed)
| # | Data | Personal? | Purpose | Lawful basis (proposed) | Kept for | Who can see it | How it is deleted |
|---|---|---|---|---|---|---|---|
| 1 | Channel and station details (names, numbers, LCNs, logos, broadcasters, networks, time zone) | No | The guide | Not personal; use governed by provider terms (D-002, #19) | While the channel is listed | Admins; partners via API (D-001) | An admin retires the channel |
| 2 | Programme and airing data (titles, times, descriptions, credits, images, deep links) | Partly: presenter, cast and guest names | The guide | Legitimate interests (passing on already-public broadcast listings to named partners) | Served: 14 days ahead, 7 back (D-015). Database: open question 2 | Admins; partners via API | Automatic purge; a single item by admin manual edit (D-005) |
| 3 | Raw snapshots of provider replies | Partly, as row 2 | Replaying after parser fixes (#32) | Legitimate interests | 30 days (#32) | Server and admins only | Automatic purge |
| 4 | Logos | No | The guide (D-006) | Not personal | While in use, plus 90 days | Admins; partners | Automatic purge of unused logos |
| 5 | Partner (API-key holder) records: organisation, contact name, work email, optional phone, key prefix, scopes, agreement date | Yes (the contact) | Managing access; contact about changes, abuse or security | Contract with the organisation; legitimate interests for the named contact | While any key is active, then 12 months | Admins only | An admin deletes the partner and revokes its keys; logs keep only the key prefix |
| 6 | API request logs: time, key prefix, endpoint, status, size, IP address, user agent | Yes (IP address) | Rate limits; detecting abuse and leaks (D-001); security | Legitimate interests | Full rows 30 days, then daily counts per key only (no IP) | Admins only | Automatic purge |
| 7 | Admin accounts: name, email, Argon2id hash, encrypted TOTP seed, passkey public keys, role, last sign-in | Yes | Running the system securely (#61) | Legitimate interests, or the employment or service contract | While active; deleted 30 days after removal | Admins with the account role | An admin removes the account |
| 8 | Admin sign-in history (time, IP, user agent, result) | Yes | Detecting break-ins | Legitimate interests | 12 months | Admins only | Automatic purge |
| 9 | Admin audit log (who changed priorities, edits, keys, off switches) | Yes (admin ID) | Accountability and security | Legitimate interests | 12 months, then the admin ID becomes "former admin" | Admins only | Automatic purge or pseudonymise |
| 10 | Collector data: jobs, errors, dead letters, provider health | No | Running the collector (#31, #34) | Not personal | Finished jobs 30 days; dead letters until resolved | Admins | Automatic purge |
| 11 | Pre-built exports in `storage/` | Partly, as row 2 | Delivery to partners (#55, #56) | As row 2 | Replaced on every build | Partners with keys (D-001) | Overwritten |
| 12 | Backups | As the rows they copy | Recovery (B13) | As the source rows | 30 days, rolling | Owner | Expire automatically |
| 13 | Legacy exports in `_sql/_legacy/exports/` (D-009) | Yes, a lot (section 2) | Source for the one-off import (#28) | Open question 3 | Open question 3 | Owner's machine only | The owner deletes the files |

**Notes:**
- Row 6: if the NetPLAYER app calls the API straight from viewers' devices, this row holds every viewer's IP address (`docs/THREAT-MODEL.md`, question 1).
- Cookies: the admin site uses only a strictly necessary session cookie, so no consent banner is needed under PECR. There is no analytics or tracking.

## 2. The legacy exports (D-009)
- There are three files. They sit only on the developer's machine, in a folder git ignores. They are never committed, never uploaded to the server and never shown to AI tools (B5). Only table names were read to write this section.
- **Personal-data tables in the full `netplayer` export, none imported (D-009):** `tblUsers`, `tblUserLog`, `tblClients`, `tblLicenses`, `tblLicenseDevices`, `tblStoreOrders`, `tblStoreOrderItems`, `tblStorePayments`, `tblChannelViewsLog`, `tblActivityTaskLog`.
- **Other tables that are not EPG data, also not imported:** `tblLicenseTypes`, `tblStoreItems`, `tblBlogPosts`, `tblBlogCategories`, `tblPages`, `tblPageCategories`, `tblWebsites`.
- **Imported as the low-priority Legacy source (#28):** `tblStations`, `tblBroadcasters`, `tblNetworks`, `tblLCNs`, `tblLCNCategories`, `tblChannelGraphics`, `tblGuide`. The importer works from a fixed list of allowed tables and refuses everything else.
- **To check during #28, because the names alone do not say:** `iptvChannels`, `iptvChannelGroup`, `iptvChannels_copy`, `iptvGenres`, `tblUKRadioPlayer`, `tblMedia`, `iptvChannelStreams`. Stream addresses may contain access tokens, and D-009 does not mention streams, so they stay out unless the owner says otherwise.
- The `netplayer_epg` and `netplayer_smartchannel` exports contain structure only, no rows.

## 3. People's rights (B5)
- Requests to see, export, correct, delete or object go to the privacy contact (open question 4). They are answered within one month.
- **Partner contacts and admins:** an admin finds the records by email, exports them as JSON, then corrects or deletes them (rows 5 to 9). Log rows are found by key prefix or account ID.
- **Presenters and performers named in listings:** an objection is handled with a manual edit that removes the name from that airing (manual edits sit on top, D-005), plus a rule for future airings if needed.
- The admin tools for this belong in M8. No issue exists yet.

## 4. Sharing and transfers (B5)
- Partners receive guide data only (rows 2 and 11), never anyone else's personal data.
- *Processors* (outside services that hold our personal data):
  - the hosting company: needs a data processing agreement, and its server location recorded here
  - an email service, only if email alerts are chosen
- GitHub holds code and issues only, never personal data.
- No personal data leaves the UK or EU without a lawful transfer safeguard.

## 5. Protection and breaches (B5)
- HTTPS everywhere. Secrets and TOTP seeds are encrypted (`docs/SECRETS.md`). Rows 5 to 9 are readable only by admins, and every access to them is logged.
- **Breach steps:** detect (alerts, logs), contain (rotate secrets as in `docs/SECRETS.md`, switch off the affected part), then assess. The owner decides whether to tell the ICO within 72 hours, and to tell affected people without undue delay if they are at high risk.
- A plain-English privacy notice for partners and admins is needed (B5). No issue exists yet.

## 6. How retention is enforced
A nightly clean-up job deletes or pseudonymises each kind of row when its period ends. No issue exists yet; it is listed in the gaps in `docs/THREAT-MODEL.md`.

## Open questions for the owner
1. **Do you approve the proposed retention periods in section 1?**
   - (a) Approve as shown. **Recommended.**
   - (b) Change some of them.
   Example: keeping a partner contact for 12 months after their last key ends means we can still reach that person about a dispute for a year, but their details exist that long. Shorter periods hold less; longer periods hold more.
2. **Are past airings kept in the database after the 7 days that are served?** D-015 fixes what is served. D-009 imports old guide history. Neither says how long the database keeps it.
   - (a) Keep older airings in an archive that is never served, for 5 years (a setting). **Recommended.**
   - (b) Delete everything older than 7 days.
   With (a), the names of presenters and guests in old listings stay in our database longer. The risk is low, because those listings were broadcast publicly. Option (b) throws away the history D-009 asked for.
3. **What happens to the legacy export files after the #28 import?** They hold old customers' names, emails, licences, orders and viewing logs.
   - (a) Once the import is verified, delete the full export and keep only a trimmed copy containing the allowed tables. **Recommended.**
   - (b) Keep the full export, encrypted and offline.
   - (c) Leave things as they are.
   With (a), old NetPLAYER customers' data no longer sits on a laptop. With (b) or (c), keeping it needs its own lawful basis and retention period, and a lost or stolen laptop would be a personal-data breach that may have to be reported to the ICO. A live copy elsewhere, if the old service still runs, is not affected.
4. **Who receives privacy requests?** Recommended: a role mailbox on a domain you own, named in the privacy notice. Without one, people cannot use their rights, and requests must be answered within a month.
5. **Do you confirm the proposed lawful bases?** This is a legal decision for the owner (B5). Recommended: confirm them as proposed, or take legal advice first. A wrong basis leaves MWBM open to action by the ICO.

## Answers (2026-12-21)
The questions above were answered by the owner or settled from their principles. Records: docs/decisions/D-018 to D-026.
1. Retention: activity logs 365 days by default as a setting, other periods as drafted (D-024).
2. Past airings are kept permanently; the default served look-back is 1 day, up to 7 by parameter (D-023). Row 2's database period is therefore: for ever.
3. After the #28 import the full legacy exports are deleted by the owner; a trimmed copy stays (D-021).
4. Privacy requests go to a role mailbox (D-026, applied reading).
5. Lawful bases confirmed as drafted (D-025).
