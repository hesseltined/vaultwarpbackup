=== Holdfast ===
Contributors: hesseltined
Tags: backup, restore, migration
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up a WordPress site, restore it, and move the copy to another install.

== Description ==

Holdfast copies plugins, themes, uploads, and the database tables for this install. You can keep the copy on the server, send it by SFTP or S3, or connect Google Drive or Dropbox with your own app credentials.

Restore picks the parts you want. A different domain can be written into the database, including values stored in PHP serialized strings.

A schedule can run every 12 hours, or daily, weekly, or monthly at an hour you choose. You can also take a full backup before WordPress, plugin, and theme updates.

The archive format is Holdfast's own. It does not open backups made by other plugins.

== Installation ==

1. Copy this directory into `wp-content/plugins/`. Name the folder `holdfast`.
2. Activate Holdfast.
3. Open Tools, then Holdfast.

SFTP needs the PHP ssh2 extension. Google Drive and Dropbox need an OAuth client that you create. Site-to-site copy needs HTTPS on both sites.

== Frequently Asked Questions ==

= Where are the files stored? =

Holdfast prefers a `holdfast-data` directory next to the WordPress folder, outside the web root. If that location is not writable, it uses `wp-content/holdfast-private` and denies web access.

= What does an incremental backup skip? =

The database is copied in full every time. After the first backup, later runs pack only the files that changed, and they record deletions. Keep the earlier full backup. Restore needs that chain.

= Can I decrypt a database archive if I lose the passphrase? =

No. The passphrase is not stored inside the archive.

== Changelog ==

= 1.0.0 =
* First release. Backup, restore, SFTP, S3, Google Drive, Dropbox, incremental files, and a keyed site-to-site pull.
