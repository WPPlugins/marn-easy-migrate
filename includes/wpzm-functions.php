<?php
/**
 * Core helper functions for Marn Easy Migrate.
 *
 * @package Marn_Easy_Migrate
 */

defined( 'ABSPATH' ) || exit;

// PHP 7.4 backwards compatibility polyfills.
if ( ! function_exists( 'str_starts_with' ) ) {
	/**
	 * Polyfill for str_starts_with (PHP 8.0+).
	 *
	 * @param string $haystack The string to search in.
	 * @param string $needle   The substring to search for.
	 * @return bool
	 */
	function str_starts_with( $haystack, $needle ) {
		return 0 === strncmp( $haystack, $needle, strlen( $needle ) );
	}
}

if ( ! function_exists( 'str_ends_with' ) ) {
	/**
	 * Polyfill for str_ends_with (PHP 8.0+).
	 *
	 * @param string $haystack The string to search in.
	 * @param string $needle   The substring to search for.
	 * @return bool
	 */
	function str_ends_with( $haystack, $needle ) {
		return '' === $needle || ( '' !== $haystack && substr( $haystack, -strlen( $needle ) ) === $needle );
	}
}

if ( ! function_exists( 'str_contains' ) ) {
	/**
	 * Polyfill for str_contains (PHP 8.0+).
	 *
	 * @param string $haystack The string to search in.
	 * @param string $needle   The substring to search for.
	 * @return bool
	 */
	function str_contains( $haystack, $needle ) {
		return '' === $needle || false !== strpos( $haystack, $needle );
	}
}

/**
 * Recursively create directory with safe permissions fallback.
 *
 * Tries WordPress core wp_mkdir_p and WP_Filesystem with 0755/0750
 * (never world-writable 0777).
 *
 * @since 1.0.2
 *
 * @param string $target Directory path to create.
 * @param int    $perms  Optional octal permissions (default 0755).
 * @return bool True if directory exists and is accessible.
 */
function wpzm_mkdir_p( $target, $perms = 0755 ) {
	if ( empty( $target ) ) {
		return false;
	}
	$target = wp_normalize_path( untrailingslashit( $target ) );
	if ( is_dir( $target ) ) {
		return true;
	}

	$safe_perms = defined( 'FS_CHMOD_DIR' ) ? ( FS_CHMOD_DIR & 0755 ) : ( $perms & 0755 );
	if ( $safe_perms <= 0 ) {
		$safe_perms = 0755;
	}

	// Tier 1: Standard WordPress wp_mkdir_p.
	if ( function_exists( 'wp_mkdir_p' ) && @wp_mkdir_p( $target ) ) {
		return true;
	}

	// Tier 2: WP_Filesystem fallback.
	if ( ! function_exists( 'WP_Filesystem' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	WP_Filesystem();
	global $wp_filesystem;
	if ( $wp_filesystem && $wp_filesystem->mkdir( $target, $safe_perms ) ) {
		return true;
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
	if ( @mkdir( $target, $safe_perms, true ) ) {
		return true;
	}

	return is_dir( $target );
}

/**
 * Test whether a directory exists (or can be created) and is actually writable by PHP.
 *
 * @since 1.0.2
 *
 * @param string $dir Directory path to test.
 * @return bool
 */
function wpzm_is_dir_writable_test( $dir ) {
	if ( empty( $dir ) ) {
		return false;
	}
	$dir = wp_normalize_path( untrailingslashit( $dir ) );
	if ( ! file_exists( $dir ) ) {
		if ( ! wpzm_mkdir_p( $dir ) ) {
			return false;
		}
	}

	if ( function_exists( 'wp_is_writable' ) ) {
		return wp_is_writable( $dir );
	}

	if ( ! function_exists( 'WP_Filesystem' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	WP_Filesystem();
	global $wp_filesystem;
	if ( $wp_filesystem ) {
		return $wp_filesystem->is_writable( $dir );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
	return is_writable( $dir );
}

/**
 * Get or generate the per-site secret salt used for backup directory protection.
 *
 * @since 1.0.1
 *
 * @return string 16-character alphanumeric salt.
 */
function wpzm_get_secret_salt() {
	$salt = get_option( 'wpzm_secret_salt' );
	if ( empty( $salt ) || ! is_string( $salt ) || strlen( $salt ) < 16 ) {
		$salt = wp_generate_password( 16, false, false );
		update_option( 'wpzm_secret_salt', $salt, false );
	}
	return $salt;
}

/**
 * Get the backup storage directory inside wp_upload_dir().
 *
 * Always resolves within WordPress uploads directory using wp_upload_dir()
 * and protects files from direct HTTP access via .htaccess, web.config, and index.html.
 *
 * @since 1.0.0
 *
 * @return string Full path to backup folder.
 */
function wpzm_get_backup_dir() {
	static $resolved_dir = null;
	if ( null !== $resolved_dir ) {
		return $resolved_dir;
	}

	$salt       = wpzm_get_secret_salt();
	$upload_dir = wp_upload_dir();
	$basedir    = ! empty( $upload_dir['basedir'] ) ? wp_normalize_path( $upload_dir['basedir'] ) : '';

	$salted_dir       = ! empty( $basedir ) ? trailingslashit( $basedir ) . 'marn-easy-migrate-' . $salt : '';
	$legacy_salted    = ! empty( $basedir ) ? trailingslashit( $basedir ) . 'marn-zip-backups-' . $salt : '';
	$legacy_plain_dir = ! empty( $basedir ) ? trailingslashit( $basedir ) . 'marn-zip-backups' : '';

	/**
	 * Filters the backup storage directory inside uploads.
	 *
	 * @since 1.0.1
	 *
	 * @param string $dir Absolute path to the backup directory.
	 */
	$dir = untrailingslashit( wp_normalize_path( apply_filters( 'wpzm_backup_dir', $salted_dir ) ) );

	if ( empty( $dir ) || ! wpzm_is_dir_writable_test( $dir ) ) {
		$dir = $salted_dir;
	}

	wpzm_mkdir_p( $dir );

	// Migrate any existing .zip files from legacy folders inside uploads.
	$dirs_to_migrate = array();
	if ( ! empty( $legacy_plain_dir ) && is_dir( $legacy_plain_dir ) ) {
		$dirs_to_migrate[] = $legacy_plain_dir;
	}
	if ( ! empty( $legacy_salted ) && $dir !== $legacy_salted && is_dir( $legacy_salted ) ) {
		$dirs_to_migrate[] = $legacy_salted;
	}

	foreach ( $dirs_to_migrate as $from_dir ) {
		if ( untrailingslashit( wp_normalize_path( $from_dir ) ) !== untrailingslashit( wp_normalize_path( $dir ) ) && is_dir( $from_dir ) ) {
			$old_items = @scandir( $from_dir );
			if ( false !== $old_items ) {
				foreach ( $old_items as $item ) {
					if ( str_ends_with( strtolower( $item ), '.zip' ) ) {
						$old_file = trailingslashit( $from_dir ) . $item;
						$new_file = trailingslashit( $dir ) . $item;
						if ( is_file( $old_file ) && ! is_link( $old_file ) && ! file_exists( $new_file ) ) {
							if ( ! function_exists( 'WP_Filesystem' ) ) {
								require_once ABSPATH . 'wp-admin/includes/file.php';
							}
							WP_Filesystem();
							global $wp_filesystem;
							$moved = false;
							if ( $wp_filesystem ) {
								$moved = $wp_filesystem->move( $old_file, $new_file, false );
							}
							if ( ! $moved && @copy( $old_file, $new_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
								wp_delete_file( $old_file );
							}
						}
					}
				}
			}
		}
	}

	// Clean any legacy executable .php guard files that may exist from older versions.
	foreach ( array( 'index.php', '.export_active.php', '.import_progress.php' ) as $legacy_php ) {
		if ( file_exists( $dir . '/' . $legacy_php ) ) {
			wp_delete_file( $dir . '/' . $legacy_php );
		}
	}

	// Always ensure non-executable directory protection files exist.
	// All downloads are authenticated via admin-ajax.php (WPZM_Backup_Manager::stream_download).
	$protect = array(
		'.htaccess'  => "# Protect backup directory: deny all direct HTTP access and directory listing.\nOptions -Indexes\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n<FilesMatch \"(\\.|^\\.)(zip|php|phtml|php3|php4|php5|php7|php8|phps|phar|inc|json|sql|part|tmp|bak|log|html)$\">\n\t<IfModule mod_authz_core.c>\n\t\tRequire all denied\n\t</IfModule>\n\t<IfModule !mod_authz_core.c>\n\t\tOrder deny,allow\n\t\tDeny from all\n\t</IfModule>\n</FilesMatch>\n",
		'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<directoryBrowse enabled=\"false\" />\n\t\t<security>\n\t\t\t<requestFiltering>\n\t\t\t\t<fileExtensions>\n\t\t\t\t\t<add fileExtension=\".zip\" allowed=\"false\" />\n\t\t\t\t\t<add fileExtension=\".json\" allowed=\"false\" />\n\t\t\t\t\t<add fileExtension=\".sql\" allowed=\"false\" />\n\t\t\t\t\t<add fileExtension=\".part\" allowed=\"false\" />\n\t\t\t\t\t<add fileExtension=\".tmp\" allowed=\"false\" />\n\t\t\t\t\t<add fileExtension=\".bak\" allowed=\"false\" />\n\t\t\t\t\t<add fileExtension=\".log\" allowed=\"false\" />\n\t\t\t\t</fileExtensions>\n\t\t\t</requestFiltering>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n",
		'index.html' => "<!-- Silence is golden. -->\n",
	);
	foreach ( $protect as $name => $contents ) {
		$path = $dir . '/' . $name;
		if ( is_dir( $dir ) && ! file_exists( $path ) ) {
			@file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	$resolved_dir = $dir;
	return $dir;
}

/**
 * Get a randomized temporary working directory path inside the backup directory.
 *
 * @since 1.0.1
 *
 * @param string $type Short label, e.g. 'export' or 'import'.
 * @return string Full path (not yet created).
 */
function wpzm_get_temp_dir_path( $type ) {
	$clean_type = function_exists( 'sanitize_key' ) ? sanitize_key( $type ) : preg_replace( '/[^a-z0-9_-]/', '', strtolower( $type ) );
	return trailingslashit( wp_normalize_path( wpzm_get_backup_dir() ) ) . 'tmp_' . $clean_type . '_' . strtolower( wp_generate_password( 24, false ) );
}

/**
 * Create and return a verified writable temporary working directory inside wp_upload_dir().
 *
 * @since 1.0.2
 *
 * @param string $type             Short label, e.g. 'import' or 'export'.
 * @param string $preferred_parent Optional preferred parent folder inside uploads.
 * @return string|false Absolute path to the created writable temp directory, or false on failure.
 */
function wpzm_create_temp_dir( $type = 'import', $preferred_parent = '' ) {
	$clean_type = function_exists( 'sanitize_key' ) ? sanitize_key( $type ) : preg_replace( '/[^a-z0-9_-]/', '', strtolower( $type ) );
	$suffix     = 'tmp_' . $clean_type . '_' . strtolower( wp_generate_password( 24, false ) );
	$candidates = array();

	$uploads    = wp_upload_dir();
	$upload_dir = ! empty( $uploads['basedir'] ) ? wp_normalize_path( $uploads['basedir'] ) : '';

	// 0. Preferred parent directory if provided and located inside uploads.
	if ( ! empty( $preferred_parent ) && is_dir( $preferred_parent ) ) {
		$norm_pref = wp_normalize_path( $preferred_parent );
		if ( ! empty( $upload_dir ) && 0 === strpos( $norm_pref, $upload_dir ) ) {
			$candidates[] = trailingslashit( $norm_pref ) . $suffix;
		}
	}

	// 1. Inside backup directory (within wp_upload_dir).
	$backup_dir = wpzm_get_backup_dir();
	if ( ! empty( $backup_dir ) ) {
		$candidates[] = trailingslashit( wp_normalize_path( $backup_dir ) ) . $suffix;
	}

	// 2. Direct child of wp_upload_dir()['basedir'].
	if ( ! empty( $upload_dir ) ) {
		$candidates[] = trailingslashit( $upload_dir ) . 'wpzm_' . $suffix;
	}

	foreach ( $candidates as $cand ) {
		$cand = wp_normalize_path( $cand );
		if ( wpzm_mkdir_p( $cand, 0755 ) && wpzm_is_dir_writable_test( $cand ) ) {
			$index_file    = trailingslashit( $cand ) . 'index.html';
			$htaccess_file = trailingslashit( $cand ) . '.htaccess';
			if ( ! file_exists( $index_file ) ) {
				@file_put_contents( $index_file, "<!-- Silence is golden. -->\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
			if ( ! file_exists( $htaccess_file ) ) {
				@file_put_contents( $htaccess_file, "Options -Indexes\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
			return $cand;
		}
	}

	return false;
}

/**
 * Remove leftover temporary working directories (tmp_*) from the backup folder and uploads directory.
 *
 * @since 1.0.1
 * @return void
 */
function wpzm_cleanup_temp_dirs() {
	$backup_dir    = wpzm_get_backup_dir();
	$dirs_to_check = array( $backup_dir );
	$upload_dir    = wp_upload_dir();

	if ( ! empty( $upload_dir['basedir'] ) ) {
		$up_base = untrailingslashit( wp_normalize_path( $upload_dir['basedir'] ) );
		if ( is_dir( $up_base ) ) {
			$dirs_to_check[] = $up_base;
		}
	}

	foreach ( array_unique( $dirs_to_check ) as $target_dir ) {
		if ( ! is_dir( $target_dir ) ) {
			continue;
		}
		$items = @scandir( $target_dir );
		if ( false === $items ) {
			continue;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path        = $target_dir . '/' . $item;
			$is_wpzm_tmp = ( 0 === strpos( $item, 'tmp_' ) || 0 === strpos( $item, 'wpzm_tmp_' ) );
			if ( $is_wpzm_tmp && is_dir( $path ) ) {
				// Clean directories older than 30 minutes.
				if ( time() - filemtime( $path ) > 1800 ) {
					wpzm_recursive_delete( $path );
				}
			} elseif (
				( 0 === strpos( $item, 'tmp_upload_' ) || in_array( $item, array( '.import_progress.php', '.export_active.php', '.import_progress.json', '.export_active.json' ), true ) ) &&
				is_file( $path )
			) {
				// Clean temporary upload files older than 1 hour.
				if ( time() - filemtime( $path ) > 3600 ) {
					wp_delete_file( $path );
				}
			}
		}
	}

	// Clean stale export/import status options older than 1 hour.
	$export_state = get_option( 'wpzm_export_active' );
	if ( is_array( $export_state ) && ! empty( $export_state['started_at'] ) && ( time() - (int) $export_state['started_at'] ) > 3600 ) {
		delete_option( 'wpzm_export_active' );
	}
	$import_state = get_option( 'wpzm_import_progress' );
	if ( is_array( $import_state ) && ! empty( $import_state['timestamp'] ) && ( time() - (int) $import_state['timestamp'] ) > 3600 ) {
		delete_option( 'wpzm_import_progress' );
	}
}

/**
 * Capability required to use the plugin.
 *
 * Defaults to 'manage_options' or 'export' capability to allow administrators
 * and users with export permissions to manage backups without being restricted.
 *
 * @since 1.0.1
 *
 * @return string
 */
function wpzm_required_capability() {
	$cap = 'manage_options';

	if ( current_user_can( 'export' ) ) {
		$cap = 'export';
	} elseif ( current_user_can( 'manage_options' ) ) {
		$cap = 'manage_options';
	}

	/**
	 * Filters the capability required to use Marn Easy Migrate.
	 *
	 * @since 1.0.1
	 *
	 * @param string $cap Capability name.
	 */
	return apply_filters( 'wpzm_required_capability', $cap );
}

/**
 * Whether imports/restores (which write code files) are allowed on this site.
 *
 * @since 1.0.1
 *
 * @return bool
 */
function wpzm_can_import() {
	return ! ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS );
}

/**
 * Helper to recursively delete a directory.
 *
 * @since 1.0.0
 *
 * @param string $dir Target directory.
 * @return bool
 */
function wpzm_recursive_delete( $dir ) {
	if ( empty( $dir ) || ! file_exists( $dir ) ) {
		return true;
	}
	if ( ! is_dir( $dir ) ) {
		wp_delete_file( $dir );
		return ! file_exists( $dir );
	}

	if ( ! function_exists( 'WP_Filesystem' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	WP_Filesystem();
	global $wp_filesystem;
	if ( $wp_filesystem ) {
		return $wp_filesystem->delete( $dir, true );
	}

	$items = @scandir( $dir );
	if ( false === $items ) {
		return false;
	}
	foreach ( $items as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}
		$path = $dir . DIRECTORY_SEPARATOR . $item;
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			wpzm_recursive_delete( $path );
		} else {
			wp_delete_file( $path );
		}
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	return @rmdir( $dir );
}

/**
 * Routine cleanup of orphaned temp directories on admin requests (throttled hourly).
 *
 * @since 1.0.1
 * @return void
 */
function wpzm_maybe_routine_cleanup() {
	if ( ! is_admin() ) {
		return;
	}
	$last_cleanup = get_transient( 'wpzm_last_cleanup' );
	if ( false === $last_cleanup ) {
		wpzm_cleanup_temp_dirs();
		set_transient( 'wpzm_last_cleanup', time(), 3600 );
	}
}
add_action( 'admin_init', 'wpzm_maybe_routine_cleanup' );

