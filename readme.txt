=== Marn Easy Migrate ===
Contributors: marnstudio
Donate link: https://marn-easy-migrate.marnstudio.click/
Tags: backup, migration, clone, restore, export
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.2.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Export and import full WordPress site (database and files) as a clean standard .ZIP package with automated domain and path replacement.

== Description ==

**Marn Easy Migrate** is a reliable, lightweight, and modern WordPress migration and backup plugin. It allows you to export your entire WordPress website โ€” both database and files (`wp-content/`) โ€” into a **standard, open .ZIP archive** without locking you into proprietary vendor formats.

Whether you are moving your site to a new host, migrating to a new domain name, cloning a staging environment to production, or creating regular local backups, Marn Easy Migrate makes the process seamless and secure.

### Key Features

* **Standard Open .ZIP Format**: No proprietary file formats. Your backups are standard `.zip` files containing `database.sql`, `package.json` metadata, and `wp-content/` files.
* **Multi-Destination Export & Import**: Export and import backups via Local File, Direct URL, FTP/FTPS, S3-Compatible Storage (Amazon S3, Cloudflare R2, DigitalOcean Spaces, Backblaze B2, Wasabi, MinIO), and WebDAV (Nextcloud, OwnCloud, pCloud, Box).
* **Scheduled Automatic Backups**: Configure Daily, Weekly, or Monthly backups via WP-Cron with automatic retention cleanup (`auto-*.zip` rotation), optional remote storage offload, and email notifications.
* **Drag & Drop Import**: Drag and drop your `.zip` archive into the browser for immediate restoration.
* **Smart Serialized Search & Replace**: Automatically updates old URLs, home/site URLs, and server paths during import. Recalculates byte-length strings (`s:XX:`) accurately to keep widgets, page builder data (Elementor, Divi, Beaver Builder, Bricks), and theme settings 100% intact.
* **Streaming Zip Engine**: Low memory footprint (~10-20MB RAM) that streams files directly into the ZIP archive, preventing server timeouts even on large sites.
* **One-Click Backups Manager**: View, download, restore, or delete backups directly from the WordPress admin dashboard.
* **Enterprise-Grade Security**:
    * Authenticated streaming downloads through `admin-ajax.php` with HTTP Range resume support.
    * Strict protection against Zip Slip and Symbolic Link attacks across all extraction engines.
    * Directory protection inside `wp-content/uploads/` with `.htaccess`, `web.config`, and `index.html`.
    * Cryptographically salted directories and backup filenames.

### Need Unlimited Migration Support?

For high-capacity transfers that exceed standard host upload limits, you can find our **Unlimited Extension** at [https://marn-easy-migrate.marnstudio.click/](https://marn-easy-migrate.marnstudio.click/).

== Installation ==

1. Log in to your WordPress administrator dashboard.
2. Navigate to **Plugins** > **Add New**.
3. Upload the `marn-easy-migrate` zip file and click **Install Now**.
4. Activate the plugin through the **Plugins** menu in WordPress.
5. Access **Marn Easy Migrate** in the admin sidebar to start exporting or importing your website.

== Frequently Asked Questions ==

= What format are backups saved in? =
Backups are saved as standard, unencrypted `.zip` files containing `database.sql`, `package.json` (metadata), and the `wp-content` directory. You can inspect or extract them with standard tools such as 7-Zip, WinRAR, or macOS Archive Utility.

= Does it support large websites? =
Yes. The plugin utilizes direct chunk streaming and batch database dumping, preventing memory exhaustion and timeout errors on shared hosting.

= Will my page builder data or widgets break after changing domains? =
No. Marn Easy Migrate includes a specialized recursive search-and-replace engine (`WPZM_Replacer`) that recalculates string lengths in WordPress serialized data and JSON structures.

= What is the maximum import upload size? =
The upload limit is determined by your hosting server's PHP configuration (`upload_max_filesize` and `post_max_size`). You can increase your server's PHP upload limit manually or use our Unlimited Extension to import larger backup archives.

= Where are backup files stored? =
Backups are stored inside a cryptographically salted folder within `wp-content/uploads/` protected by `.htaccess`, `web.config`, and `index.html`, and all downloads require administrator authentication via `admin-ajax.php`.

== External Services ==

This plugin connects to external storage servers **only** when explicitly configured and triggered by a site administrator:

* **FTP / FTPS**: Connects to the user-specified FTP/FTPS server to upload, list, or download `.zip` backup archives.
* **S3-Compatible Object Storage** (Amazon S3, Cloudflare R2, DigitalOcean Spaces, Backblaze B2, Wasabi, MinIO): Connects to the user-specified S3 endpoint using AWS Signature Version 4 to upload, list, or download `.zip` backup archives.
* **WebDAV** (Nextcloud, OwnCloud, pCloud, Box, NAS): Connects to the user-specified WebDAV directory URL to upload, list, or download `.zip` backup archives.
* **Direct URL Import**: Downloads a `.zip` backup archive from a URL explicitly entered by the site administrator.

No telemetry, tracking, or background data is sent to any third-party service without administrator configuration.

== Screenshots ==

1. Export tab with customizable search & replace, exclusion rules, and multi-destination export.
2. Import tab with drag-and-drop uploader, direct URL import, and remote storage browser.
3. Backups manager listing existing backups with one-click restore and download actions.
4. Scheduled automatic backups with WP-Cron, retention policy, and email notifications.
5. Remote storage settings supporting FTP/FTPS, S3-Compatible storage, and WebDAV.

== Changelog ==

= 1.2.6 =
* Feature: Add one-click "Upload to Remote Storage" action button on existing backups in the Backups tab (FTP/FTPS, S3-Compatible, WebDAV) with live chunked progress.
* Enhancement: Hook `wp_php_error_message` during `ajax_export()` so exact server PHP error details are shown to administrators if an export fails.

= 1.2.5 =
* Reliability: Upgrade FTP remote export to resumable 8 MB chunked AJAX transfers (`WPZM_Storage_FTP::upload_chunk()`) with live MB/% progress so large archives never hit PHP `max_execution_time` or proxy timeouts.
* Enhancement: Hook `wp_php_error_message` during remote uploads so exact PHP error details are reported cleanly to administrators.

= 1.2.4 =
* Enhancement: Perform a real temporary file write/delete test during FTP Test Connection to verify directory write permissions and passive data-channel connectivity.
* Reliability: Reduce FTP socket timeout to 20s to avoid hitting PHP `max_execution_time`, and add a shutdown fatal-error reporter to `ajax_upload_remote()` so exact server errors are displayed clearly.

= 1.2.3 =
* Enhancement: Improve FTP Test Connection diagnostics to display exact `ftp_mkdir()` errors and list available folders in the FTP home directory.

= 1.2.2 =
* Bugfix: Improve FTP remote directory creation (`ensure_remote_dir`) to automatically fall back to the FTP account's home directory when root `/` is not writable, fix nested subdirectory path handling, and report the active FTP directory on Test Connection.

= 1.2.1 =
* Reliability: Split remote storage upload into a dedicated AJAX step (`wpzm_upload_remote`) so large archives receive a fresh PHP execution window after local ZIP creation.
* Bugfix: Improve FTP/FTPS reliability on NAT/shared hosting (`FTP_USEPASVADDRESS = false`, 300s socket timeout, non-blocking `ftp_nb_put()` upload with detailed error reporting).

= 1.2.0 =
* Feature: Add Multi-Destination Export & Import support (FTP/FTPS, S3-Compatible Storage including AWS S3, Cloudflare R2, DigitalOcean Spaces, Backblaze B2, Wasabi, MinIO, WebDAV, and Import from Direct URL) with AES-256 encrypted credential storage.
* Feature: Add Scheduled Automatic Backups (Daily, Weekly, Monthly via WP-Cron) with Retention Policy, optional remote offload, run history logs, and email notifications.
* Developer: Add `wpzm_register_storage_providers` filter for extensible storage integrations.

= 1.1.0 =
* Compliance: Use standard single-request PHP upload in the core plugin and remove internal chunked upload cap flags/filters in accordance with WordPress.org Plugin Directory guidelines.

= 1.0.37 =
* Compliance: Update internationalization text domain to `marn-easy-migrate` matching the plugin slug and remove redundant custom locale checks.

= 1.0.36 =
* Security: Escape translated HTML strings and URLs in modal output in accordance with WordPress coding standards.

= 1.0.35 =
* Maintenance: Codebase cleanup and multi-environment compatibility improvements.

= 1.0.34 =
* Enhancement: Streamlined core migration engine and archive handling.

= 1.0.33 =
* Maintenance: Production release update and package optimization.

= 1.0.31 =
* Bugfix: Prevent fatal 'Cannot redeclare' error when a backup containing a legacy copy of this plugin (Marn zip migrate) is imported.

= 1.0.30 =
* Compliance: Standardize text domain and adapt import chunk sizes dynamically to host server configuration.

= 1.0.29 =
* Privacy: Remove external Google Fonts requests and use native system font stack.
* Compliance: Store active export and import progress states in WordPress options instead of executable PHP files in uploads.
* Compliance: Remove `load_plugin_textdomain()`, bundled `.po`/`.mo` files, unclosed `ob_start()` calls, and global `ini_set`/`set_time_limit` overrides.
* Reliability: Enforce strict return value checks on all `fwrite()` operations in `WPZM_Stream_Zip_Writer` and `WPZM_Zip_Reader`.

= 1.0.28 =
* Bugfix: Fix admin menu slug mismatch preventing 403 permission error when clicking the Export tab.
* Enhancement: Broaden migration capability check to allow site administrators and export roles.
* Enhancement: Register network admin menu hook (`network_admin_menu`) for multisite support.

= 1.0.27 =
* Feature: Complete internationalization (i18n) support.

= 1.0.0 =
* Initial release.

