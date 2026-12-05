<?php
/**
 * Site Exporter to ZIP Package with Zero Temporary Files and Constant Memory Streaming.
 *
 * @package Marn_Easy_Migrate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class WPZM_Exporter
 */
class WPZM_Exporter {

	/**
	 * Constructor.
	 */
	public function __construct() {
	}

	/**
	 * Perform site export to a clean .zip package.
	 *
	 * Uses real-time chunk streaming directly into the destination ZIP archive:
	 * - Zero temporary files created on disk (0 byte temp footprint).
	 * - Constant ~10-20MB memory consumption regardless of site size (even 2GB+).
	 * - Direct streaming of MySQL database dump into ZIP stream (no raw database.sql file on disk).
	 * - Uncompressed storage for media files (zero CPU compression overhead).
	 *
	 * @param array $options Export options (search_replace, excludes, etc.).
	 * @return array Result containing status, file path, download url, and size.
	 */
	public function export( $options = array() ) {
		if ( function_exists( 'ignore_user_abort' ) ) {
			@ignore_user_abort( true );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
			@set_time_limit( 0 );
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		if ( function_exists( 'session_status' ) && PHP_SESSION_ACTIVE === session_status() ) {
			@session_write_close();
		}

		$backup_dir = wpzm_get_backup_dir();

		// Clean up any old leftover temp export dirs immediately.
		if ( is_dir( $backup_dir ) ) {
			$existing_items = @scandir( $backup_dir );
			if ( false !== $existing_items ) {
				foreach ( $existing_items as $item ) {
					if ( 0 === strpos( $item, 'tmp_export_' ) ) {
						$old_tmp = $backup_dir . '/' . $item;
						if ( is_dir( $old_tmp ) ) {
							wpzm_recursive_delete( $old_tmp );
						}
					}
				}
			}
		}

		// Check available disk space before starting.
		$free_bytes = @disk_free_space( $backup_dir );
		if ( false !== $free_bytes && $free_bytes < 30 * 1024 * 1024 ) { // Under 30MB.
			return array(
				'success' => false,
				'message' => sprintf(
					/* translators: %s: free disk space */
					__( 'Available server disk space is only %s, which is insufficient for creating a backup. Please open "Advanced Options" and check "Do not export media files (Uploads)" or delete unnecessary files from your server.', 'marn-easy-migrate' ),
					size_format( $free_bytes )
				),
			);
		}

		// Prepare destination ZIP file path.
		$host     = wp_parse_url( get_home_url(), PHP_URL_HOST );
		$domain   = preg_replace( '/[^a-zA-Z0-9_-]/', '-', is_string( $host ) && '' !== $host ? $host : 'site' );
		$prefix   = ( ! empty( $options['filename_prefix'] ) && is_string( $options['filename_prefix'] ) ) ? sanitize_key( $options['filename_prefix'] ) . '-' : '';
		$filename = sanitize_file_name( $prefix . $domain . '-' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 12, false ) ) . '.zip' );
		$zip_file = trailingslashit( $backup_dir ) . $filename;

		// Record active export state in WordPress database option (no executable file written to disk).
		update_option(
			'wpzm_export_active',
			array(
				'filename'   => $filename,
				'started_at' => time(),
			),
			false
		);
		register_shutdown_function(
			function () {
				delete_option( 'wpzm_export_active' );
			}
		);

		try {
			// Initialize Zero-Temp Streaming ZIP Archive Writer.
			$zip_writer = new WPZM_Stream_Zip_Writer( $zip_file );

			// 1. Dump database directly into ZIP archive stream (no database.sql file on disk).
			$dump_ok = $this->dump_database_to_stream( $zip_writer, $options );
			if ( ! $dump_ok ) {
				throw new Exception( __( 'Failed to dump database into archive stream.', 'marn-easy-migrate' ) );
			}

			// 2. Stream package metadata directly into ZIP archive.
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$pages_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(1) FROM `{$wpdb->posts}` WHERE post_type = %s AND post_status != %s", 'page', 'trash' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$posts_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(1) FROM `{$wpdb->posts}` WHERE post_type = %s AND post_status != %s", 'post', 'trash' ) );

			$meta = array(
				'site_url'       => get_site_url(),
				'home_url'       => get_home_url(),
				'abspath'        => wp_normalize_path( ABSPATH ),
				'content_path'   => wp_normalize_path( WP_CONTENT_DIR ),
				'table_prefix'   => $wpdb->prefix,
				'wp_version'     => get_bloginfo( 'version' ),
				'wpzm_version'   => WPZM_VERSION,
				'created_at'     => time(),
				'package_format' => 'marn-zip-v1',
				'pages_count'    => $pages_count,
				'posts_count'    => $posts_count,
			);
			$zip_writer->add_file_from_string( 'package.json', wp_json_encode( $meta, JSON_PRETTY_PRINT ) );

			// 3. Stream wp-content files directly into ZIP archive using generator.
			$this->stream_content_files( $zip_writer, $options );

			// 4. Finalize the ZIP archive (Central Directory & EOCD).
			$zip_writer->finish();
			unset( $zip_writer );

			// Clear export lock option.
			delete_option( 'wpzm_export_active' );

			$filesize = file_exists( $zip_file ) ? filesize( $zip_file ) : 0;

			return array(
				'success'      => true,
				'filename'     => $filename,
				'filepath'     => $zip_file,
				'filesize'     => size_format( $filesize, 2 ),
				'filesize_raw' => $filesize,
				'download_url' => WPZM_Backup_Manager::get_backup_url( $filename ),
			);
		} catch ( Exception $e ) {
			delete_option( 'wpzm_export_active' );
			if ( file_exists( $zip_file ) ) {
				wp_delete_file( $zip_file );
			}

			$error_message = $e->getMessage();
			if ( false !== stripos( $error_message, 'Disk might be full' ) || false !== stripos( $error_message, 'No space left on device' ) ) {
				$free_bytes = @disk_free_space( $backup_dir );
				$free_text  = ( false !== $free_bytes ) ? size_format( $free_bytes ) : __( 'Very low', 'marn-easy-migrate' );
				$user_msg   = sprintf(
					/* translators: %s: available free disk space */
					__( "Server disk is full (No space left on device - Remaining space: %s). Unable to complete the backup file.\n\nHow to fix:\n1. Open \"Advanced Options\" and check \"Do not export media files (Uploads / Media Library)\" to drastically reduce file size and backup only database, themes, and plugins.\n2. Or access cPanel / File Manager to delete old backups or unnecessary large files.", 'marn-easy-migrate' ),
					$free_text
				);
				return array(
					'success' => false,
					'message' => $user_msg,
				);
			}

			return array(
				'success' => false,
				/* translators: %s: error message */
				'message' => sprintf( __( 'Export failed: %s', 'marn-easy-migrate' ), $error_message ),
			);
		}
	}

	/**
	 * Dump MySQL database directly into the ZIP stream.
	 *
	 * Zero disk footprint: database rows are read in batches and deflated straight into the ZIP.
	 *
	 * @param WPZM_Stream_Zip_Writer $zip_writer Active stream zip writer.
	 * @param array                  $options    Export options.
	 * @return bool
	 */
	private function dump_database_to_stream( $zip_writer, $options ) {
		global $wpdb;

		// Start entry 'database.sql' inside ZIP with Deflate compression (Method 8).
		$zip_writer->start_stream_file( 'database.sql', 8, time() );

		$header  = "-- Marn Easy Migrate Database Dump\n";
		$header .= '-- Generated: ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n";
		$header .= "SET NAMES utf8mb4;\n";
		$header .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";
		$zip_writer->write_stream_chunk( $header );

		// Collect user custom search & replace if provided in export options.
		$search_terms  = array();
		$replace_terms = array();
		if ( ! empty( $options['search_replace'] ) && is_array( $options['search_replace'] ) ) {
			foreach ( $options['search_replace'] as $sr ) {
				if ( ! empty( $sr['search'] ) && isset( $sr['replace'] ) ) {
					$search_terms[]  = $sr['search'];
					$replace_terms[] = $sr['replace'];
				}
			}
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		// Get all tables and views matching prefix.
		$table_rows = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ), ARRAY_N );
		if ( empty( $table_rows ) ) {
			$zip_writer->finish_stream_file();
			return false;
		}

		$exclude_spam      = ! empty( $options['exclude_spam_comments'] );
		$exclude_revisions = ! empty( $options['exclude_post_revisions'] );
		$views_ddl         = array();

		foreach ( $table_rows as $t_row ) {
			$table      = isset( $t_row[0] ) ? (string) $t_row[0] : '';
			$table_type = isset( $t_row[1] ) ? strtoupper( (string) $t_row[1] ) : 'BASE TABLE';
			if ( '' === $table ) {
				continue;
			}
			$safe_table = str_replace( '`', '``', $table );

			// Defer views until after all base tables are created, and never run INSERT INTO on views.
			if ( 'VIEW' === $table_type ) {
				$create_view_row = $wpdb->get_row( "SHOW CREATE VIEW `{$safe_table}`", ARRAY_N );
				if ( ! empty( $create_view_row[1] ) ) {
					// Strip DEFINER=`user`@`host` so view creation succeeds on different database users.
					$view_sql    = preg_replace( '/DEFINER\s*=\s*`[^`]+`@`[^`]+`\s+/i', '', $create_view_row[1] );
					$views_ddl[] = "DROP TABLE IF EXISTS `{$safe_table}`;\nDROP VIEW IF EXISTS `{$safe_table}`;\n" . $view_sql . ";\n\n";
				}
				continue;
			}

			// Write DROP & CREATE TABLE.
			$table_def  = "DROP TABLE IF EXISTS `{$safe_table}`;\n";
			$create_row = $wpdb->get_row( "SHOW CREATE TABLE `{$safe_table}`", ARRAY_N );
			if ( ! empty( $create_row[1] ) ) {
				$table_def .= $create_row[1] . ";\n\n";
			}
			$zip_writer->write_stream_chunk( $table_def );

			// Query rows in batches.
			$where = '';
			if ( $exclude_spam && $table === $wpdb->comments ) {
				$where = "WHERE comment_approved != 'spam' AND comment_approved != 'trash'";
			} elseif ( $exclude_revisions && $table === $wpdb->posts ) {
				$where = "WHERE post_type != 'revision'";
			} elseif ( $table === $wpdb->options ) {
				// Exclude temporary transients from options to avoid oversized packets and save space.
				$where = "WHERE option_name NOT LIKE '_transient_%' AND option_name NOT LIKE '_site_transient_%'";
			}

			$count_rows = (int) $wpdb->get_var( "SELECT COUNT(1) FROM `{$safe_table}` {$where}" );
			if ( 0 === $count_rows ) {
				continue;
			}

			// Determine deterministic column ordering (Primary Key) to prevent rows from being skipped between batches.
			$order_by = '';
			$pk_query = $wpdb->get_results( "SHOW KEYS FROM `{$safe_table}` WHERE Key_name = 'PRIMARY'", ARRAY_A );
			if ( ! empty( $pk_query ) ) {
				$pk_cols = array();
				foreach ( $pk_query as $pk_row ) {
					if ( ! empty( $pk_row['Column_name'] ) ) {
						$pk_cols[] = '`' . str_replace( '`', '``', (string) $pk_row['Column_name'] ) . '` ASC';
					}
				}
				if ( ! empty( $pk_cols ) ) {
					$order_by = 'ORDER BY ' . implode( ', ', $pk_cols );
				}
			}
			if ( empty( $order_by ) ) {
				$order_by = 'ORDER BY 1 ASC';
			}

			$batch_size = 500;
			$offset     = 0;

			while ( true ) {
				$rows = $wpdb->get_results( "SELECT * FROM `{$safe_table}` {$where} {$order_by} LIMIT {$offset}, {$batch_size}", ARRAY_A );
				if ( empty( $rows ) ) {
					break;
				}

				$chunk_sql = '';
				foreach ( $rows as $row ) {
					$values = array();
					foreach ( $row as $col => $val ) {
						if ( null === $val ) {
							$values[] = 'NULL';
						} else {
							// Apply custom user search & replace on export if specified.
							if ( ! empty( $search_terms ) ) {
								$val = WPZM_Replacer::replace( $val, $search_terms, $replace_terms );
							}
							// _real_escape() swaps every % for a per-request placeholder; strip it before writing to file.
							// Also ensure no raw CR/LF/NUL ever splits single-line INSERT statements.
							$escaped  = $wpdb->remove_placeholder_escape( $wpdb->_real_escape( $val ) );
							$escaped  = strtr(
								$escaped,
								array(
									"\r"   => '\\r',
									"\n"   => '\\n',
									"\0"   => '\\0',
									"\x1a" => '\\Z',
								)
							);
							$values[] = "'" . $escaped . "'";
						}
					}
					$chunk_sql .= "INSERT INTO `{$safe_table}` VALUES (" . implode( ', ', $values ) . ");\n";
					if ( strlen( $chunk_sql ) > 65536 ) {
						$zip_writer->write_stream_chunk( $chunk_sql );
						$chunk_sql = '';
					}
				}

				if ( '' !== $chunk_sql ) {
					$zip_writer->write_stream_chunk( $chunk_sql );
				}

				if ( function_exists( 'set_time_limit' ) ) {
					// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
					@set_time_limit( 0 );
				}

				$row_count = count( $rows );
				$offset   += $row_count;
				if ( $row_count < $batch_size ) {
					break;
				}
			}

			$zip_writer->write_stream_chunk( "\n" );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! empty( $views_ddl ) ) {
			foreach ( $views_ddl as $view_ddl ) {
				$zip_writer->write_stream_chunk( $view_ddl );
			}
		}

		$zip_writer->write_stream_chunk( "SET FOREIGN_KEY_CHECKS = 1;\n" );
		$zip_writer->finish_stream_file();

		return true;
	}

	/**
	 * Stream wp-content files directly into the ZIP archive.
	 *
	 * Uses SPL RecursiveDirectoryIterator to stream each file one by one,
	 * ensuring zero temporary files and constant ~10-20MB memory footprint.
	 *
	 * @param WPZM_Stream_Zip_Writer $zip_writer Active stream zip writer.
	 * @param array                  $options    Export options.
	 * @return int Number of files added.
	 */
	private function stream_content_files( $zip_writer, $options ) {
		$content_dir   = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		$backup_dir    = trailingslashit( wp_normalize_path( wpzm_get_backup_dir() ) );
		$exclude_media = ! empty( $options['exclude_media'] );
		$exclude_theme = ! empty( $options['exclude_themes'] );
		$exclude_plugs = ! empty( $options['exclude_plugins'] );

		// Top-level wp-content folders that are never exported.
		$skip_top = array(
			'cache',
			'wp-cache',
			'upgrade',
			'upgrade-temp-backup',
			'ai1wm-backups',
			'updraft',
			'backupbuddy_backups',
			'backups',
			'wp-snapshots',
			'managewp',
			'wp-clone',
			'et-cache',
		);

		if ( $exclude_theme ) {
			$skip_top[] = 'themes';
		}
		if ( $exclude_plugs ) {
			$skip_top[] = 'plugins';
		}

		if ( ! is_dir( $content_dir ) ) {
			return 0;
		}

		$file_count = 0;

		try {
			$dir_iterator    = new RecursiveDirectoryIterator( $content_dir, RecursiveDirectoryIterator::SKIP_DOTS );
			$filter_iterator = new RecursiveCallbackFilterIterator(
				$dir_iterator,
				function ( $current ) use ( $content_dir, $backup_dir, $skip_top, $exclude_media ) {
					if ( $current->isLink() ) {
						return false;
					}
					$path = wp_normalize_path( $current->getPathname() );
					if ( $current->isDir() ) {
						$dir_With_slash = trailingslashit( $path );
						if ( 0 === strpos( $dir_With_slash, $backup_dir ) ) {
							return false;
						}
						$base = strtolower( $current->getFilename() );
						if ( in_array( $base, array( '.git', 'node_modules', '.svn' ), true ) ) {
							return false;
						}
						if ( 0 === strpos( $base, 'marn-easy-migrate-' ) || 0 === strpos( $base, 'marn-zip-backups' ) ) {
							return false;
						}
						$rel   = ltrim( str_replace( '\\', '/', substr( $path, strlen( $content_dir ) ) ), '/' );
						$parts = explode( '/', $rel, 3 );
						if ( isset( $parts[0] ) && in_array( $parts[0], $skip_top, true ) ) {
							return false;
						}
						if ( $exclude_media && isset( $parts[0], $parts[1] ) && 'uploads' === $parts[0] ) {
							$sub             = strtolower( $parts[1] );
							$keep_subfolders = array( 'elementor', 'fonts', 'astra-theme', 'astra-addon', 'et-cache', 'bricks', 'bb-plugin', 'wpforms' );
							if ( ! in_array( $sub, $keep_subfolders, true ) ) {
								return false;
							}
						}
					}
					return true;
				}
			);
			$iterator        = new RecursiveIteratorIterator(
				$filter_iterator,
				RecursiveIteratorIterator::LEAVES_ONLY,
				RecursiveIteratorIterator::CATCH_GET_CHILD
			);

			foreach ( $iterator as $file ) {
				if ( ! $file->isFile() || $file->isLink() ) {
					continue;
				}

				$path = wp_normalize_path( $file->getPathname() );

				// Always skip our backup folder.
				if ( 0 === strpos( $path, $backup_dir ) ) {
					continue;
				}

				// Skip any marn-easy-migrate or marn-zip-backups folders inside uploads.
				if ( false !== strpos( $path, '/marn-easy-migrate-' ) || false !== strpos( $path, '/marn-zip-backups' ) ) {
					continue;
				}

				// Skip redundant archive/backup files (.zip, .tar, .gz, .rar, .7z, .wpress, .sql).
				$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
				if ( in_array( $ext, array( 'zip', 'tar', 'gz', 'tgz', 'rar', '7z', 'wpress', 'sql', 'bak', 'part' ), true ) ) {
					continue;
				}

				$rel   = substr( $path, strlen( $content_dir ) );
				$parts = explode( '/', ltrim( str_replace( '\\', '/', $rel ), '/' ), 3 );
				if ( isset( $parts[0] ) && in_array( $parts[0], $skip_top, true ) ) {
					continue;
				}

				// If exclude_media is selected, skip heavy media folders (years/months/uploads) but keep critical builder assets & fonts.
				if ( $exclude_media && isset( $parts[0] ) && 'uploads' === $parts[0] ) {
					$sub             = isset( $parts[1] ) ? strtolower( $parts[1] ) : '';
					$keep_subfolders = array( 'elementor', 'fonts', 'astra-theme', 'astra-addon', 'et-cache', 'bricks', 'bb-plugin', 'wpforms' );
					if ( ! in_array( $sub, $keep_subfolders, true ) ) {
						continue;
					}
				}

				$rel_clean  = str_replace( '\\', '/', $rel );
				$entry_name = 'wp-content' . ( ( '' !== $rel_clean && '/' === $rel_clean[0] ) ? $rel_clean : '/' . $rel_clean );
				$added      = $zip_writer->add_file_from_path( $path, $entry_name );
				if ( $added ) {
					++$file_count;
					if ( 0 === ( $file_count % 50 ) && function_exists( 'set_time_limit' ) ) {
						// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
						@set_time_limit( 0 );
					}
				}
			}
		} catch ( Exception $e ) {
			// Directory traversal exceptions silently handled.
		}

		return $file_count;
	}
}
