# Vault Warp feature plan

Purpose: Backlog of backup, restore, and migration work, written from the public feature list reviewed on 2026-11-30.
Author: Doug Hesseltine
Created: 2026-11-30
Modified: 2026-11-30
Version: 1.2.0

This is Vault Warp’s own list. Names and behavior here are what we will build. The archive format stays Vault Warp’s. We do not open another plugin’s backups, and we do not copy their screens, wording, or file layout.

Status key:

- **Have** — works in 1.1.57
- **Partial** — some of it works
- **Later** — not built
- **Skip** — decided against

## Backup and restore

| Feature | What it should do | Status |
|---|---|---|
| Files and database | Pack plugins, themes, uploads, must-use plugins, and other chosen paths. Dump every table that uses this install’s prefix. | Have |
| Grouped parts | Download or restore one group on its own. Example: themes only. | Have |
| Schedule | Run every 2, 4, 8, or 12 hours, or daily, weekly, every 2 weeks, or monthly. | Have. WordPress checks about once an hour, so a run can start later than the exact interval. |
| Restore from the list | One row per backup. Pick the parts, then restore. | Have |
| Backup before updates | Take a full backup before WordPress core, a plugin, or a theme updates, and let that backup finish before the update continues. | Partial. The hook exists. The update only waits 90 seconds. |
| Incremental files | After a full backup, later runs store changed files and deletions, and keep the database complete. | Have |
| Chosen tables | Back up a subset of this install’s tables. | Have. The Files tab has a multi-select. Empty means every prefixed table. |
| Time of day | Daily, weekly, every 2 weeks, and monthly runs can name an hour and minute. | Have. The check itself is hourly, so a run can start later in that hour. The 2, 4, 8, and 12 hour choices ignore the clock. |
| Retention | Keep a count of newest backups, or keep recent days and then one per week. | Partial. A backup can be pinned so retention leaves it, including backups that were already on a site before a copy. No separate rules for files vs database. |
| Reports | Mail a result, include checksums, and keep a log you can open from the row. | Have. One address. The mail is a short report with the result, file sizes, and checksums, and the log is attached. Failures use the same layout. The row opens that log. |
| Activity log | The log on screen uses the backup name and plain words. | Have |
| Server details | Show PHP, database, WordPress, disk, and Vault Warp facts from the Advanced tab. | Have |
| Several remotes at once | Send the same backup to more than one place. | Have. Every remote that is checked receives the backup. A local copy is optional. |
| Other plugins’ backups | Read a dump or an archive made by another tool. | Later. Out of scope until we choose a format on purpose. |
| WP-CLI | `wp vault-warp` for backup, list, and restore. | Have |
| Multisite | Network admin, subsite backup, subsite restore. | Later |
| Files outside wp-content | Include paths such as `wp-config.php` when asked. | Partial. Extra paths are typed in. They are not included unless listed. |
| Other databases | Dump tables that do not use the WordPress prefix, or a second database. | Later |
| Encrypt the database | Passphrase on the database archive. File zips stay unencrypted. | Have |
| Anonymise personal data | Strip names, emails, and password hashes from the dump before it is stored. | Partial. Users and a few user-meta fields only. Comments, orders, and form entries stay as they are. |
| Extra password on the screen | A second password beyond the WordPress administrator. | Skip. Removed in 1.1.1. Administrators with `manage_options` are the gate. |

## Migrate

| Feature | What it should do | Status |
|---|---|---|
| Move with a backup | Download on the source, upload on the destination, restore. | Have |
| Direct site-to-site | Destination pulls the backup over HTTPS. | Partial. The key carries the source address and the database passphrase. Still one backup, for one hour. Not a saved link you reuse. |
| Search and replace | Rewrite the old site address in the database, including serialized values. | Have. A site copy uses the address stored in the backup and rewrites it to this server. The page stays on this server while the database is loading. |
| Copy finishes cleanly | The database load finishes, the page reloads, the screen says the copy is complete, then it asks for a login. | Have |
| Settings review | After a site copy, walk through the passphrase, remote folder, schedule, and mail settings that came from the other site. | Have |
| Keep this server’s backups | A copy does not drop the backups that were already here. Retention leaves them. | Have |
| This server’s Vault Warp | Do not replace Vault Warp when the copy in the backup is older. | Have |
| Two-factor after a copy | A restored database must not demand the other site’s authenticator code. | Have |
| Cleanup after a move | Drop caches, rewrite rules, and other leftovers that break a moved site. | Later. Two-factor sign-in is already turned off. Caches, rewrite rules, and a plugin that forces the old address are not. |
| Pick plugins, themes, and tables | Choose single plugins or themes, not only the whole group, and choose tables for the move. | Partial. A restore can pick individual plugins. Themes are still the whole group. Tables are chosen for the backup, and the dump is what gets restored. |
| Multisite moves | A single site into a network, or a subsite into another network. | Later |

## Storage

| Feature | What it should do | Status |
|---|---|---|
| FTP | Plain FTP. | Have. The password and the files are not encrypted on the wire. |
| SFTP | SSH file transfer. | Have. Needs the PHP ssh2 extension. |
| Amazon S3 | Bucket, region, key, prefix. | Have |
| S3-compatible | Custom endpoint for a non-Amazon host. | Have |
| Google Drive | OAuth client you create, plus a folder id. | Have |
| Dropbox | OAuth app you create, plus a folder. | Have |
| Email a backup | Send the archive as mail. | Later |
| Rackspace Cloud Files | Container upload. | Later |
| DreamObjects | DreamHost object storage. | Later |
| OpenStack Swift | Swift container upload. | Later |
| OneDrive | Microsoft account storage. | Later |
| Backblaze B2 | B2 bucket. | Later |
| FTPS | FTP over TLS. | Later |
| SCP | Copy over SSH without the ssh2 SFTP API. | Later |
| Azure | Blob storage. | Later |
| WebDAV | WebDAV folder. | Later |
| Google Cloud Storage | GCS bucket. | Later |
| pCloud | pCloud folder. | Later |
| Drive and Dropbox folders | Store in a folder you name, not an app-only root. | Have. Drive uses a folder id. Dropbox uses a folder path. |
| S3 encryption and cheaper class | Server-side AES256, and Infrequent Access. | Have. Both are checkboxes on the S3 panel. |
| S3 locked-down user | Document or help create an IAM user that can only reach the backup bucket. | Later |
| One account, many sites | Separate credentials per site inside one provider account. | Later. Each site stores its own keys today. |

## Suggested order

Done since this list was last marked: reports, several remotes at once, a readable log, server details, a site-copy key that carries the address and passphrase, individual plugins on restore, and the site-copy finish (stay on this server, reload, log in, keep this server’s backups, review the copied settings, leave a newer Vault Warp in place, turn off two-factor).

What is left, in the order to build it. Importance first, then how much work it is.

| Order | Item | Why it is next | Importance | Work |
|---|---|---|---|---|
| 1 | Let a pre-update backup finish | The hook exists and then gives up at 90 seconds, so the safety copy can be missing. | High | Medium |
| 2 | Cleanup after a move | Two-factor is already off. Caches, rewrite rules, and a plugin that still sends visitors to the old address are not. | High | Medium |
| 3 | Pick individual themes | Plugins already work this way. Themes are the same kind of restore. | Medium | Small |
| 4 | Separate file and database schedules | One clock still runs both. Useful once the copy is trusted. | Medium | Medium |
| 5 | Anonymise more than users | Comments, orders, and form entries are still in the dump. | Medium | Medium |
| 6 | A site-copy link you can reuse | Today’s key is one backup for one hour. Fine for a move you do once. | Low | Small |
| 7 | Choose extra paths, including `wp-config.php`, from a list | Typed paths work. A list is clearer and less easy to get wrong. | Low | Small |
| 8 | Other databases | Only this install’s prefix is dumped. | Low | Medium |
| 9 | Multisite | No network to move today. Large once there is one. | Low | Large |
| 10 | Another tool’s archive | Still out of scope until a format is chosen on purpose. | Low | Large |
| 11 | More storage hosts | FTP, SFTP, S3, Drive, and Dropbox cover the sites in use. Add a host when one site needs it. | Low | Medium each |
