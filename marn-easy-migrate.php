<?php
/**
 * Plugin Name:       Marn Easy Migrate
 * Plugin URI:        https://marn-easy-migrate.marnstudio.click/
 * Description:       Export and import full WordPress site (database and files) as a clean .zip package with automated domain/path replacement.
 * Version:           1.2.4
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Marnstudio
 * Author URI:        https://profiles.wordpress.org/marnstudio/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       marn-easy-migrate
 *
 * @package Marn_Easy_Migrate
 */

defined( 'ABSPATH' ) || exit;

// Bail early if another copy (e.g. legacy "Marn zip migrate") is already loaded to avoid fatal redeclare errors.
if ( defined( 'WPZM_VERSION' ) || function_exists( 'wpzm_activate' ) || class_exists( 'WPZM_Admin', false ) ) {
	add_action(
		'admin_notices',
		static function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Marn Easy Migrate: another version of this plugin (e.g. Marn zip migrate) is active. Please deactivate and delete the old version.', 'marn-easy-migrate' ) . '</p></div>';
		}
	);
	return;
}

// Plugin constants.
define( 'WPZM_VERSION', '1.2.4' );
define( 'WPZM_FILE', __FILE__ );
define( 'WPZM_PATH', plugin_dir_path( __FILE__ ) );
define( 'WPZM_URL', plugin_dir_url( __FILE__ ) );

// Require helper functions and classes.
require_once WPZM_PATH . 'includes/wpzm-functions.php';
require_once WPZM_PATH . 'includes/class-wpzm-stream-zip.php';
require_once WPZM_PATH . 'includes/class-wpzm-replacer.php';
require_once WPZM_PATH . 'includes/class-wpzm-exporter.php';
require_once WPZM_PATH . 'includes/class-wpzm-zip-reader.php';
require_once WPZM_PATH . 'includes/class-wpzm-importer.php';
require_once WPZM_PATH . 'includes/class-wpzm-backup-manager.php';
require_once WPZM_PATH . 'includes/storage/interface-wpzm-storage.php';
require_once WPZM_PATH . 'includes/storage/class-wpzm-storage-ftp.php';
require_once WPZM_PATH . 'includes/storage/class-wpzm-storage-s3.php';
require_once WPZM_PATH . 'includes/storage/class-wpzm-storage-webdav.php';
require_once WPZM_PATH . 'includes/storage/class-wpzm-storage-manager.php';
require_once WPZM_PATH . 'includes/class-wpzm-scheduler.php';
require_once WPZM_PATH . 'includes/class-wpzm-admin.php';

if ( ! function_exists( 'wpzm_activate' ) ) {
	/**
	 * Plugin activation hook.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	function wpzm_activate() {
		wpzm_get_backup_dir();
		add_option( 'wpzm_activated_at', time(), '', false );
	}
}
register_activation_hook( __FILE__, 'wpzm_activate' );

if ( ! function_exists( 'wpzm_deactivate' ) ) {
	/**
	 * Plugin deactivation hook.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	function wpzm_deactivate() {
		// Clean any pending temp files, scheduled cron events, and active state options.
		wpzm_cleanup_temp_dirs();
		wp_clear_scheduled_hook( 'wpzm_scheduled_backup_event' );
		delete_option( 'wpzm_export_active' );
		delete_option( 'wpzm_import_progress' );
		delete_transient( 'wpzm_schedule_running' );
	}
}
register_deactivation_hook( __FILE__, 'wpzm_deactivate' );

if ( ! function_exists( 'wpzm_init' ) ) {
	/**
	 * Initialize the plugin.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	function wpzm_init() {
		WPZM_Scheduler::init();
		WPZM_Admin::get_instance();
	}
}
add_action( 'plugins_loaded', 'wpzm_init' );
