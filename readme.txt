=== Vault Warp Backup ===
Contributors: hesseltined
Tags: backup, restore, migration
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.4.26
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up a WordPress site, restore it, and move the copy to another install.

== Description ==

Vault Warp copies plugins, themes, uploads, and the database tables for this install. You can keep the copy on the server and send it to one remote: FTP, SFTP, S3, Google Drive, or Dropbox. Google Drive and Dropbox use an OAuth client you create.

Restore picks the parts you want. A different domain can be written into the database, including values stored in PHP serialized strings.

A schedule can run every 2, 4, 8, or 12 hours, or daily, weekly, every 2 weeks, or monthly. Daily and longer runs use an hour you choose. You can also take a full backup before WordPress, plugin, and theme updates.

The archive format is Vault Warp's own. It does not open backups made by other plugins.

== Installation ==

1. Copy this directory into `wp-content/plugins/`. Name the folder `vault-warp`.
2. Activate Vault Warp Backup.
3. Open Tools, then Vault Warp Backup.

FTP sends the password and the files without encryption. SFTP needs the PHP ssh2 extension. Google Drive and Dropbox need an OAuth client that you create. Site-to-site copy needs HTTPS on both sites.

== Frequently Asked Questions ==

= How do updates install? =

The plugin is not on wordpress.org. Each site asks GitHub for the latest release of hesseltined/vaultwarpbackup. When that release is newer and includes an asset named vault-warp.zip, WordPress downloads it and installs it. The check runs about hourly. A running backup or restore waits.

The zip GitHub builds from the source tree is not the update. Its folder name is the repository name. The release asset has to unpack to a folder named vault-warp.

To publish a release, set the version in vault-warp.php and this file, push, run scripts/build-release-zip.sh, and attach dist/vault-warp.zip to a release tagged vX.Y.Z.

Add define('VAULT_WARP_AUTO_UPDATE', false); to wp-config.php on a site that should only show the update and not install it.

= Where are the files stored? =

Vault Warp prefers a `vault-warp-data` directory next to the WordPress folder, outside the web root. If that location is not writable, it uses `wp-content/vault-warp-private` and denies web access with `.htaccess` and `web.config`.

nginx ignores those files. Vault Warp checks the folder twice a day and shows a warning on its screen when a file there can be fetched. Add this to the nginx site and reload:

`location ^~ /wp-content/vault-warp-private/ { deny all; }`

= What does an incremental backup skip? =

The database is copied in full every time. After the first backup, later runs pack only the files that changed, and they record deletions. Keep the earlier full backup. Restore needs that chain.

= What data does Vault Warp store? =

Backups of this site’s files and database, the settings you save, and an activity log. Settings can include remote passwords and the encryption passphrase. A backup is sent to a remote only when you choose one. The update check asks GitHub whether a newer release exists. No account is created, no payment is taken, and no cookie is set on the public site.

Central is at https://vaultwarp.technologist.services . Create an account there. Central is off until an administrator enrolls the site with a server address and a one-time code. A report then sends the site address, the plugin and WordPress versions, the schedule, and the last backup result. It does not send passwords, the passphrase, or backup files. The server address is the one you enter. It is not limited to one hostname.

Install counting is off until an administrator turns it on. It is recommended. After that, an update sends four things to technologist.services: the plugin name, the version that was running, the version that was installed, and the time. The report does not include the site address, the server address, or anything that identifies the server. Totals are on https://www.technologist.services/index.php/plugin-counts/ . The Vault Warp screen asks about once a month until you allow counting or choose not to be asked again. You can turn it off later on the Advanced tab.

A backup contains whatever the site stores, including personal data. The site owner decides why those copies exist and how long they are kept. Delete a backup from the list when you no longer need it. Removing the plugin deletes its settings and schedule. The backup files stay on disk until you delete them.

= Can I decrypt a database archive if I lose the passphrase? =

No. The passphrase is not stored inside the archive.

== Changelog ==

= 1.4.26 =
* A check-in from Central asks the site to report its status and pull any waiting command.

= 1.4.25 =
* A signed command from Central can install the newest Vault Warp release from GitHub.

= 1.4.24 =
* After a command is queued, Central asks the site to pull it. The request carries no command.

= 1.4.23 =
* The keep counts sit in one row for this server and one row for the remote.

= 1.4.22 =
* Central emails a report of every linked site, including the schedule, retention, and any site without a current backup. A signed command can start a backup or change the schedule and retention. The site pulls the command.

= 1.4.21 =
* The connection key and its button sit together instead of across the page.

= 1.4.20 =
* Central has a key field and Add on the Sites page. The site has a copy button for the key.

= 1.4.19 =
* A connection key is created on the site and pasted into Central while you are signed in.

= 1.4.18 =
* Central lists the backup files that are on each linked server.

= 1.4.17 =
* Central shows the backups each linked site still has.

= 1.4.16 =
* Connect opens Central and asks you to allow the site. There is no code to find.

= 1.4.15 =
* Central has its own tab, next to Backup/Restore.

= 1.4.14 =
* The Advanced tab links to Vault Warp Central.

= 1.4.13 =
* Optional Central status. Off until you enroll. A report is the site address, versions, schedule, and last backup result.

= 1.4.12 =
* Version step so an opted-in install can report the move from 1.4.11. The report is still the plugin name, the two version numbers, and the time.

= 1.4.11 =
* Install counts are listed on technologist.services. A report is the plugin name, the two version numbers, and the time.

= 1.4.10 =
* Optional install counting. Off until an administrator allows it. An update then sends the old version, the new version, and the time, and nothing that identifies the server.

= 1.4.9 =
* The retention default is 5 days, 4 weeks, 12 months, and 1 year on this server, with 2 years on the remote. A retention rule list fills both sides.

= 1.4.8 =
* Retention is daily, weekly, monthly, and yearly counts. A backup stays while any of those counts still includes it.

= 1.4.7 =
* Advanced explains the GPL license, what Vault Warp stores, and how to delete it.

= 1.4.6 =
* Saving a new encryption passphrase offers a one-time download of that passphrase. Restore and site copy wait until PROCEED is typed.

= 1.4.5 =
* A restore can rewrite the backup's table prefix to this site's prefix, or to a new prefix saved in wp-config.php.

= 1.4.4 =
* Advanced, Product migration, copies an UpdraftPlus schedule, retention, and remote storage into Vault Warp, then opens the review wizard.

= 1.4.3 =
* Sites install newer releases from GitHub. The release asset is vault-warp.zip.

= 1.4.2 =
* The review-copy wizard starts with Keep selected for the schedule and the mail address.

= 1.4.1 =
* Same-site database restore leaves two-factor sign-in in place unless the restore form asks to turn it off.
* The restore-complete window in the admin has a Close button.

= 1.4.0 =
* Downloads and log downloads use their own form, so a download link is not a token for deleting or restoring a backup.
* A backup id that is not a Vault Warp id cannot create a folder.
* New encrypted database archives are HFENC2. Older HFENC1 archives still open. A truncated or extended archive does not decrypt.
* A restore keeps this site's address for its own progress checks. The New URL field is only the address written into the database.
* SFTP remembers the server host key. FTP can use FTPS. S3 endpoints must be HTTPS unless you tick the local-test option. Remote requests do not follow redirects.
* A share key can only download the files listed in that backup, and the destination tells the source when the copy is finished.
* Stored passwords, job passphrases, and the one-time share key are sealed to the field that holds them.
* An incremental restore only writes the parts you ticked. The restore guard file is never replaced. A symlink at the destination is removed before the file is written.
* Two-factor sign-in stays on when you restore this same site, unless you tick the box to turn it off.
* Uninstall removes the leftover options, the restore guard, and the two-factor reset flag.
* Too many failed share-key attempts turn the key off. The log hides share keys, bearer tokens, and passwords in addresses.
* Downloads send no-cache and nosniff headers. The tab cookie is Secure on HTTPS.

= 1.3.2 =
* Backup files and folders are readable only by the web server user. The emailed report is a temporary file and is deleted after it is sent. A failed decrypt deletes the partial database file.
* An uploaded bundle only unpacks manifest.json and the backup parts Vault Warp writes. The folder must not already exist. Unpacking stops if the files expand past 8 GB or past 50 times the zip size. Each listed file has to match its checksum, and a mismatch deletes the folder.

= 1.3.1 =
* Database restore treats comments as comments, refuses MySQL executable comments, and allows an INSERT value list to contain only quoted text, NULL, numbers, and hex. CREATE TABLE is refused when SELECT, DEFINER, a directory clause, or FEDERATED/CONNECT remains after quoted text and names are ignored.

= 1.3.0 =
* Database restore runs only the statement shapes Vault Warp writes, on tables with this site's prefix. Stored procedures, triggers, views, DEFINER clauses, file reads, and other tables are refused.
* The signed-out progress check no longer returns the log after a copy finishes.
* The job file and the log are readable only by the web server user.
* Remote passwords, keys, and the database passphrase are stored encrypted with this site's AUTH keys. Backups still carry them readable, inside the encrypted dump when encryption is on, and the destination encrypts them again.
* Site copy only fetches from public HTTPS addresses and does not follow redirects.
* While a copy runs, only redirects to the source site's address are sent back to this site.
* Zip entries stored as symbolic links are skipped, and entry names with `.` or `..` segments are refused.
* Share keys must be used within 30 minutes. A copy in progress keeps working for up to two hours. The source logs the address that asked for the backup.
* The share endpoint counts failed keys per address and stops answering after 100 in an hour. The response no longer repeats the database passphrase, which the key already carries.
* A warning appears when the backup folder can be read over the web, with the nginx rule to fix it.

= 1.2.9 =
* The plugin and the Tools menu are named Vault Warp Backup.

= 1.2.8 =
* The last step of the post-copy wizard shows Save, not Next.

= 1.2.7 =
* The backup-complete window keeps the Vault Warp colors, finished steps, and progress bars.

= 1.2.6 =
* Each backup in the list can have a note.

= 1.2.5 =
* Existing backups can be downloaded as one file, as well as copied to remote storage.

= 1.2.4 =
* If a restore cannot create a folder, the message says the server is not allowed to write there.

= 1.2.3 =
* A finished site copy switches this window to complete and asks you to log in. It does not reload the page on its own, so the browser does not ask you to leave the site.

= 1.2.2 =
* The logo stays in the top-right corner while you scroll and move between tabs.

= 1.2.1 =
* The Vault Warp logo is on the plugin screen. A site copy stays on this site until the database and the address change are finished.

= 1.2.0 =
* The plugin is now Vault Warp. Screens use the navy, cyan, and green from the logo.

= 1.1.60 =
* A finished restore reloads on its own. The browser no longer asks you to leave the site.

= 1.1.59 =
* A site copy keeps the remote login, suggests this site's own folder, and checks that the login works.

= 1.1.58 =
* After you log in, a finished restore reloads instead of leaving the old in-progress window on screen.

= 1.1.57 =
* After a site copy, Vault Warp walks through the passphrase, backup location, schedule, and mail settings that came from the other site.

= 1.1.56 =
* A site copy keeps the backups that were already on the destination. Retention will not remove them.

= 1.1.55 =
* A site copy finishes the database before it leaves the destination. The page then reloads, says the copy is complete, and asks for a login.

= 1.1.54 =
* Backup now opens a panel for what to copy, whether to send it off the server, and whether retention should leave it alone. Advanced can show this server's PHP, database, WordPress, and disk details.

= 1.1.53 =
* A restore leaves Vault Warp in place when the copy in the backup is older. Plugins can be chosen one at a time.

= 1.1.52 =
* The log a person sees uses the backup name and plain words. A site copy or restore turns off two-factor sign-in, including the requirement that was forcing the old code.

= 1.1.51 =
* Backup, restore, site-copy, and remote-copy mail is a short report with the result, the facts, the file sizes, and the checksums. The log stays attached. A failure uses the same layout.

= 1.1.50 =
* A site-copy key includes the source address and the database passphrase. The destination uses the address stored in the backup itself.

= 1.1.49 =
* When a database passphrase is already saved, the Files tab shows a masked passphrase instead of an empty box. Saving other settings does not replace it.

= 1.1.48 =
* A finished backup is named with the domain, date, and time. Backup now says the database uses the passphrase saved on the Files tab. After a restore, a must-use plugin that expects a missing server setting can be removed.

= 1.1.47 =
* A finished restore says Restore complete. Close dismisses that window, including after you sign in again. A finished backup is not started again, and a scheduled backup waits until that window is closed.

= 1.1.46 =
* A restore unpacks plugins without loading them, so a half-written plugin cannot stop the restore.

= 1.1.45 =
* A downloaded backup is named with the domain, the part, the date, and the time, such as yesitsmedoug.com-plugins-2026-11-30-7-32-pm.zip.

= 1.1.44 =
* A site copy no longer replaces the backups already stored on the destination. Those backups stay until you delete them. Retention does not age them out.

= 1.1.43 =
* A site copy takes the database passphrase from the source site. A typed passphrase is only needed when the backup was encrypted with a different one.

= 1.1.42 =
* On the source, the site address is listed before the share key, in the same order the destination asks for them.

= 1.1.41 =
* The share key and the site address use the same row: a copy button, then the value.

= 1.1.40 =
* A site copy downloads every file and checks it before changing this site. The progress window says Copying files, then Checking files, then Restoring.

= 1.1.39 =
* The share key has a copy button. Create a one-hour key is hidden while a key is already active.

= 1.1.38 =
* Restore has a Clean option. It removes files in the ticked parts that the backup does not contain, and drops database tables the backup does not replace. Vault Warp stays in place while the restore runs.

= 1.1.37 =
* After a restore, two-factor sign-in is turned off for administrator accounts. The next login shows a notice to set it up again.

= 1.1.36 =
* A database restore keeps going through the whole dump. Reaching the end of the file no longer stops the job while statements are still waiting.

= 1.1.35 =
* A database restore continues when a row is already present. WordPress writes some of those rows while the restore is running.

= 1.1.34 =
* A database restore keeps its place in a file, so replacing the options table cannot stop the job. The database bar shows bytes done, bytes remaining, and the total. Plugin and theme folders are no longer skipped by the cache rule. A site copy uses the address stored in the backup when that field was left blank.

= 1.1.33 =
* The sharing line names the site and the backup time. The storage id stays inside the backup.

= 1.1.32 =
* Site copy shows percent, bytes remaining, and the total byte count. Sharing a backup includes a button that copies this site's address. The copy page fields use the width of the page. A download no longer turns on WordPress maintenance mode, which had stopped the next step.

= 1.1.31 =
* A finished backup mails the log file when the address and the mail option are set. A failure mails the log as well. The activity log records whether the mailer accepted the message.

= 1.1.30 =
* View log opens the backup log in a window, with a button to download the file.

= 1.1.29 =
* More than one remote can be turned on. A backup is sent to each selected place.

= 1.1.28 =
* An existing backup on this server can be copied to remote storage from the backup list.

= 1.1.27 =
* The finished backup window no longer tells you to click the shaded area. Close is at the top and the bottom.

= 1.1.26 =
* FTP and SFTP share one host, user, password, and folder. A checkbox turns on SFTP and sets the port to 22.

= 1.1.25 =
* Backup now stays on this server unless Copy to remote storage is checked. A scheduled backup still uses the remote setting.

= 1.1.24 =
* SFTP resume no longer uses append mode. That mode hung after the first chunk, so later bytes never left this server.

= 1.1.23 =
* An Advanced tab shows the activity log. Backups, restores, site copies, remote sends, tests, and settings changes are each recorded. Passwords are left out.

= 1.1.22 =
* The backup window shows a Remote copy bar while files are sent off this server, with the part name and how many megabytes are done.

= 1.1.21 =
* Remote storage can test a login, or write a file, read it back, and delete it. Local and remote retention are separate. A remote user who cannot delete files is named on the retention settings, along with the test file path.

= 1.1.20 =
* Backup Complete closes from the shaded area around the window, or from Close.

= 1.1.19 =
* A remote upload that stops making progress ends the job and keeps the copy on this server.

= 1.1.18 =
* The clock choices show the current time, not a sample hour.

= 1.1.17 =
* Backup progress opens in a window over the page. Backup Complete stays there until you click somewhere else.

= 1.1.16 =
* The progress list is removed when a backup finishes, and the backup list is shown again.

= 1.1.15 =
* Times can be shown in the site timezone or UTC, and on a 12-hour or 24-hour clock.

= 1.1.14 =
* A downloaded backup is named domain-part-date-time, such as yesitsmedoug.com-plugins-2026-11-30-152104.zip.

= 1.1.13 =
* Restore shows every part immediately. The screen no longer waits for the first chunk of work before the progress list appears.

= 1.1.12 =
* The screen no longer reloads itself, and it no longer warns about losing data unless a restore is actually running.
* A backup and a restore each show every phase, with a bar for each part.

= 1.1.11 =
* When the other site refuses to share a backup, the screen shows Stopped and drops the leave-page warning.

= 1.1.10 =
* Choosing a zip opens only from the Choose a zip button.
* A running restore warns you to stay on this screen, and asks before you leave.

= 1.1.9 =
* A site copy shows each step, and a bar for each part, while the destination downloads and restores the backup.

= 1.1.8 =
* The separate Restore tab is gone. Backup and restore share the Backup/Restore tab.

= 1.1.7 =
* Site copy has Source and Destination buttons. Each one shows only the fields for that role.

= 1.1.6 =
* Site copy is two steps: create a key on the site that has the backup, then paste it on the empty site.

= 1.1.5 =
* The schedule can run every 2, 4, or 8 hours, or every 2 weeks.

= 1.1.4 =
* The Backup tab lists each backup as one row. Each part is its own download, and Restore can put back one part, such as themes.
* Must-use plugins are packed in their own file when that folder exists.

= 1.1.3 =
* Each backup lists its parts. Download one part, or all of them in one zip.
* Delete uses a checkbox column and asks before removing anything.

= 1.1.2 =
* A successful remote connection test saves those settings and says so.
* A refresh reopens the last tab.
* The schedule screen states what each timing choice does.

= 1.1.1 =
* The extra screen password is gone. A WordPress administrator opens Vault Warp from Tools.

= 1.1.0 =
* The tools screen is split into Backup, Schedule, Files, Remote storage, Restore, and Site copy.
* FTP is a remote destination. A backup can stay on the server and also go to one remote.
* Remote storage includes a connection test.

= 1.0.0 =
* First release. Backup, restore, SFTP, S3, Google Drive, Dropbox, incremental files, and a keyed site-to-site pull.
