# Vault Warp security review (2026-11-30, second pass)

Purpose: Reference copy of the second security review of Vault Warp Backup, with a fix status for each item.
Author: Doug Hesseltine
Created: 2026-11-30
Modified: 2026-11-30
Version: 1.1.0

Reviewed plugin version: 1.3.0. Items 1 through 15 are addressed in 1.3.1, 1.3.2, and 1.4.0.

## Status

| Item | Severity | Status |
|---|---|---|
| 1. SQL filter bypasses | High | Addressed in 1.3.1 |
| 2. World-readable backup files | High | Addressed in 1.3.2 |
| 3. Uploaded bundle filenames | High | Addressed in 1.3.2 |
| 4. Shared CSRF nonce in download URLs | High | Addressed in 1.4.0 |
| 5. backup_id path traversal | High | Addressed in 1.4.0 |
| 6. HFENC1 chunk authentication | Medium | Addressed in 1.4.0 |
| 7. new_url receives the chain token | Medium | Addressed in 1.4.0 |
| 8. Remote storage transport | Medium | Addressed in 1.4.0 |
| 9. Pull endpoint file scope | Medium | Addressed in 1.4.0 |
| 10. Plaintext secrets outside the seal | Medium | Addressed in 1.4.0 |
| 11. Incremental restore scope and symlinks | Medium | Addressed in 1.4.0 |
| 12. 2FA cleared on same-site restore | Medium | Addressed in 1.4.0 |
| 13. Uninstall leftovers | Low | Addressed in 1.4.0 |
| 14. Rate limit and log redaction | Low | Addressed in 1.4.0 |
| 15. Download headers and cookies | Low | Addressed in 1.4.0 |

## High

### 1. SQL filter bypasses inside INSERT and CREATE TABLE, plus comment handling in the splitter

Location: `includes/lib.php` (`vault_warp_sql_allowed`, `vault_warp_sql_next`).

Risk, as reviewed against 1.3.0:

- `vault_warp_sql_allowed()` only validated the beginning of `INSERT INTO ... VALUES (` and did not inspect anything after `VALUES (`. A tampered backup could place functions or subqueries inside the value list, or append `ON DUPLICATE KEY UPDATE`.
- On `CREATE TABLE`, the denylist missed `SELECT` when table options sat between `)` and `SELECT`, and missed keywords split by comments such as `DATA/**/DIRECTORY`.
- `vault_warp_sql_next()` did not track `-- `, `#`, or `/* ... */`, so a quote or semicolon inside a comment could split statements in the wrong place. MySQL executable comments (`/*! ... */`) could hide a statement that the keyword check never saw.

Resolution in 1.3.1:

1. `vault_warp_sql_next()` skips `-- ` and `#` line comments through the newline, and `/* ... */` block comments, while it is outside a quoted string. An unclosed block comment stays incomplete. A semicolon or quote inside a comment does not end the statement or toggle the quote.
2. `vault_warp_sql_allowed()` strips those same comments before it matches, replacing each comment with whitespace so `DATA/**/DIRECTORY` is still seen as two words. `/*!` returns a refusal. An unclosed comment returns a refusal.
3. After `VALUES`, the only unquoted tokens allowed are `NULL`, numbers, hex literals (`0x...`), commas, parentheses, and whitespace. Quoted strings may contain anything. An unquoted word such as `LOAD_FILE`, `SELECT`, `ON`, or `UNION` is refused.
4. For `CREATE TABLE`, single-quoted strings, double-quoted strings, and backtick identifiers are masked, then the remainder is refused if it still contains `SELECT`, `DEFINER`, `DATA DIRECTORY`, `INDEX DIRECTORY`, `CONNECTION=`, or `ENGINE=FEDERATED` / `ENGINE=CONNECT`.

### 2. Backup archives, temp files, and email attachments remain world-readable, and report temp files are never deleted

Location: `includes/class-job.php` (`dump`, `decrypt`, `restore_db`, `bundle`, `report_attachment`, `save_state`, `write_manifest`, `snapshot_catalog`); `includes/lib.php` (`vault_warp_decrypt_file`).

Risk:

- 1.3.0 made `active-job.json` and `vault-warp.log` mode 0600. Other files written under storage (`database.sql`, `carry.sql`, `database.sql.enc`, zip parts, `bundle.zip`, `manifest.json`, `state.json`, `files.json`, `vault-warp-report.txt`) still follow the process umask, usually 0644, and directories are usually 0755. On a shared host another account can read a database dump, including remote credentials written in readable form by `portable_value()`.
- `report_attachment()` writes `vault-warp-report.txt` and never deletes it after `wp_mail()`.
- If decryption fails after the first chunk, the partial plaintext `database.sql` is left on disk.

Resolution in 1.3.2:

1. `storage_dir()` and `set_dir()` chmod directories to 0700. The first `storage_dir()` call in a request also walks the existing tree, skipping symbolic links, and chmods files to 0600.
2. `Vault_Warp_Paths::write_private()` writes a file and then chmods it to 0600. Storage writes, including archive zips after `ZipArchive::close`, go through that helper or `private_file()`.
3. `send_report()` builds the attachment with `wp_tempnam()`, deletes any leftover `vault-warp-report.txt`, and unlinks the attachment as soon as `wp_mail()` returns.
4. `vault_warp_encrypt_file()` and `vault_warp_decrypt_file()` delete the destination on every failure path and chmod it to 0600 on success.

### 3. Uploaded bundles allow arbitrary filenames and skip integrity and size checks

Location: `includes/class-job.php` (`import_bundle`).

Risk:

- Any entry matching `vault_warp_safe_filename()` is extracted into `sets/<id>/`. That pattern allows `.php`, `.phtml`, and `.phar`. If storage is `wp-content/vault-warp-private/` and nginx ignores `.htaccess`, the upload plants executable PHP under the web root.
- The upload does not check SHA-256 values from `manifest.json`, does not refuse a directory that is already on disk, and has no uncompressed size cap.

Resolution in 1.3.2:

1. `import_bundle()` extracts only `manifest.json` and the names in `payload_names()`. Other names are skipped. A symbolic link under an allowed name refuses the zip.
2. The upload is refused when `sets/<id>/` already exists, before that directory is created.
3. Each allowed entry is streamed with `getStream()`. The running uncompressed total stops at the smaller of 8 GB and 50 times the zip size, with a 1 MB floor so a small backup still fits. `vault_warp_max_bundle_bytes` can lower the absolute cap. The folder is deleted when the cap is hit.
4. After extraction, every file listed in the manifest must match its SHA-256. A missing hash, a mismatch, or an extra payload file deletes the directory. The catalog row is added only after that check.

### 4. Shared master CSRF nonce is leaked in GET download URLs

Location: `includes/class-admin.php`. Download, log, and audit links all carry `_wpnonce` for `vault_warp_action`. The same nonce is what `guard()` accepts for save, delete, restore, share, pull, upload, and remnant removal.

Risk: a download URL in browser history, a proxy log, or a Referer header is a working token for every destructive action for up to a day.

Resolution:

1. Use a separate nonce action for each operation, with the backup id in the download and log actions.
2. Prefer short POST forms for downloads so the nonce is not in the query string.

### 5. Path traversal via unvalidated backup_id in log handlers

Location: `includes/class-admin.php` (`backup_log`, `log`); `includes/class-options.php` (`backup_name`); `includes/class-paths.php` (`set_dir`).

Risk: `backup_log()` and `log()` pass `backup_id` into `backup_name()` and then `set_dir()` without `vault_warp_safe_id()`. `set_dir()` always calls `wp_mkdir_p()`. A `backup_id` containing `../` creates directories anywhere the web server user can write.

Resolution:

1. Make `set_dir()` refuse an id that fails `vault_warp_safe_id()`, and add a read-only path helper that does not create directories. Use the read-only helper from `backup_name()`.
2. Reject an invalid id at the start of `backup_log()` and `log()`.

## Medium

### 6. Encrypted archive format does not authenticate chunk order or end of stream

Location: `includes/lib.php` (`vault_warp_encrypt_file`, `vault_warp_decrypt_file`).

Risk: each AES-256-GCM chunk has its own IV and no associated data tying it to the chunk index or to a final-chunk flag. Truncating or reordering chunks still decrypts as success. PBKDF2-SHA256 at 120,000 rounds is below current guidance for that algorithm.

Resolution:

1. Write new archives as `HFENC2`, and keep reading `HFENC1`.
2. Pass the header, chunk index, and a final-chunk flag as GCM associated data. Decryption succeeds only when the last chunk is marked final and nothing follows it.
3. Raise the password stretch to 600,000 PBKDF2-SHA256 rounds, or Argon2id when sodium is present, and store those parameters in the `HFENC2` header.

### 7. User-supplied new_url sends chain_token to an external host and pins site URLs to it

Location: `includes/class-admin.php` (`restore`); `includes/class-job.php` (`chain_tick`, `pin_destination`); `includes/restore-guard.php`.

Risk: on a manual restore, New URL comes from the form. `chain_tick()` posts the live `chain_token` to that address. The pin filters also publish that address as home and siteurl for the rest of the job.

Resolution: store `self_url` from `home_url()` inside `start()`, and use that for `chain_tick()`, `pin_destination()`, and the restore guard. Keep `new_url` only for the address rewrite.

### 8. Remote storage transport and SSRF

Location: `includes/class-storage.php` (SFTP, FTP, S3, Google Drive); `includes/lib.php` (`vault_warp_public_https_url`).

Risk:

- SFTP never checks the server host key.
- FTP is plaintext, with no FTPS option.
- `s3_endpoint` allows `http://` and private addresses, S3 requests follow redirects, and a multipart ETag is written into XML without escaping.
- The Google Drive upload follows the `Location` header from the session start and sends the bearer token there.
- `vault_warp_public_https_url()` resolves DNS once, then `wp_remote_get()` resolves it again. It does not reject a non-443 port or a user and password in the URL.

Resolution:

1. Save the SFTP host key on the first successful test, and compare `ssh2_fingerprint()` on later connections. Offer a way to replace it when the server key changes.
2. Offer FTPS and use it when the server supports it.
3. Require `https://` for an S3 endpoint unless a local-testing option is on. Set `redirection` to 0 on S3, OAuth, Drive, and Dropbox requests. Accept a Drive session URL only when it is `https` on `*.googleapis.com`. Keep only safe characters in the ETag before it goes into XML.
4. Use `wp_safe_remote_get()` for the site copy, and refuse a non-443 port or userinfo in `vault_warp_public_https_url()`.

### 9. Pull endpoint serves any file in the backup folder, stays open too long, and stores the share key in a transient

Location: `includes/class-rest.php` (`manifest`, `bytes`); `includes/class-admin.php` (`share`).

Risk:

- `bytes()` allows any safe filename in `sets/<id>/`, not only files named in the manifest. A key holder can ask for `log.txt`, `note.txt`, `state.json`, `bundle.zip`, or a plaintext `database.sql`.
- The first `/pull` call extends the key to two hours, and nothing clears it when the copy finishes early.
- `vault_warp_pull_once` stores the raw share token, including the database passphrase, in `wp_options` for up to ten minutes.

Resolution:

1. In `bytes()`, allow only `manifest.json` and names listed in `manifest['files']`. Send `Cache-Control: no-store` and `X-Content-Type-Options: nosniff`.
2. Add an authenticated pull-done call that the destination makes when the last file is stored, so the source clears the key immediately.
3. Seal the one-time display transient with the settings key, and tie it to the user who created it.

### 10. Plaintext secrets in OAuth transients, the active job, and unencrypted dumps

Location: `includes/class-storage.php` (access-token transient); `includes/class-job.php` (job passphrase fields); `includes/class-options.php` (`seal_key`, `portable_value`).

Risk:

- Google Drive and Dropbox access tokens sit in plaintext transients for 45 minutes.
- The restore passphrase and the share key sit in `vault_warp_job` and `active-job.json` until decrypt or fail. A crashed job leaves them there.
- `seal_key()` uses `AUTH_KEY` and `AUTH_SALT` even when they are still the WordPress placeholder `put your unique phrase here`. The seal has no associated data binding a ciphertext to its field name.
- `portable_value()` writes remote passwords in readable form into the database dump. With database encryption off, a backup contains those passwords. `extra.zip` can also contain `wp-config.php`.

Resolution:

1. Seal and unseal with the field name as GCM associated data. Use that for the OAuth transients, the one-time share display, and the passphrase fields on the job.
2. Prefer `wp_salt('auth')`, which WordPress replaces when the placeholder is still in `wp-config.php`. Warn on the plugin screen when `AUTH_KEY` or `AUTH_SALT` is missing or still the placeholder.
3. On the Files tab, warn when encryption is off and remote passwords are saved, or when `wp-config.php` is in the extra paths.

### 11. Incremental restores ignore selected components, and a restore can replace the guard or follow an existing symlink

Location: `includes/class-job.php` (`restore_files`, `restore_this_entry`, `extract_zip`, `extract_increment`).

Risk:

- `restore_this_entry()` only filters `plugins/`. An incremental restore of themes still writes and deletes uploads, must-use plugins, and extra files under the WordPress root.
- Must-use extraction can replace `vault-warp-restore-guard.php` while a restore is running.
- `is_under()` checks the parent directory. If the destination path is already a symlink pointing outside that directory, extraction follows it. `inc-tmp` is never removed.

Resolution:

1. Map each entry prefix to a component and skip it when that component was not selected.
2. Never extract `vault-warp-restore-guard.php`.
3. Unlink a symlink at the destination path before writing the file. Remove `inc-tmp` in both `finish()` and `fail()`.

### 12. clear_admin_2fa() disables Wordfence 2FA on a same-site restore

Location: `includes/class-job.php` (`finish`, `clear_admin_2fa`).

Risk: every database restore deletes Wordfence 2FA secrets and passkeys and turns off the administrator 2FA requirement, including a rollback onto the same site where those secrets are still valid.

Resolution: clear 2FA automatically only for a site copy, or when the backup address and this site's address differ. On a same-site restore, clear it only when an explicit checkbox is ticked.

## Low

### 13. Incomplete cleanup on uninstall

Location: `uninstall.php`.

Risk: uninstall leaves `vault_warp_status`, `vault_warp_setup`, `vault_warp_front_down`, `vault_warp_migrated`, `vault_warp_env_keep`, several transients, `vault_warp_2fa_reset` user meta, and `mu-plugins/vault-warp-restore-guard.php` if a job was interrupted.

Resolution: delete those options, transients, and user meta, and remove the guard file.

### 14. REST pull rate limiting and log redaction gaps

Location: `includes/class-rest.php` (`allowed`); `includes/class-log.php` (`redact`).

Risk: the failure cap is per `REMOTE_ADDR` only, so one shared proxy address locks everyone out and a rotating address never hits a global cap. The redaction pattern does not cover `hf1.` share tokens, `Authorization: Bearer`, `X-Vault-Warp-Key`, or `user:pass@` URLs.

Resolution: add a global failure cap that revokes the active share key, and extend `redact()` to those four shapes.

### 15. Download response headers and cookie flags

Location: `includes/class-admin.php` (`send_download`, `audit`, `log`); `assets/admin.js` (tab and copy-role cookies).

Risk: downloads omit `X-Content-Type-Options: nosniff`, and the file download omits `nocache_headers()`. The log download does not strip quotes and newlines from the filename. The UI cookies omit `Secure` on HTTPS.

Resolution: send the nosniff header and no-cache headers on those responses, sanitize the log filename the same way as other downloads, and add `Secure` to the cookies when the page is HTTPS.
