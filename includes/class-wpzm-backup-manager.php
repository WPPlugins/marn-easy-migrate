<?php
/**
 * Backup Manager for listing, downloading, and deleting ZIP backups.
 *
 * @package Marn_Easy_Migrate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class WPZM_Backup_Manager
 */
class WPZM_Backup_Manager {

	/**
	 * Get list of all available zip backups.
	 *
	 * @return array
	 */
	public static function get_backups() {
		$backup_dir = wpzm_get_backup_dir();
		$backups    = array();

		if ( ! is_dir( $backup_dir ) ) {
			return $backups;
		}

		$files = scandir( $backup_dir );
		if ( false === $files ) {
			return $backups;
		}

		foreach ( $files as $file ) {
			if ( '.' === $file || '..' === $file || ! str_ends_with( strtolower( $file ), '.zip' ) ) {
				continue;
			}

			$filepath = trailingslashit( $backup_dir ) . $file;
			if ( ! is_file( $filepath ) ) {
				continue;
			}

			$mtime    = filemtime( $filepath );
			$filesize = filesize( $filepath );

			$backups[] = array(
				'filename'       => $file,
				'filepath'       => $filepath,
				'filesize'       => size_format( $filesize, 2 ),
				'filesize_raw'   => $filesize,
				'timestamp'      => $mtime,
				'date_formatted' => human_time_diff( $mtime, time() ) . ' ' . __( 'ago', 'marn-easy-migrate' ),
				'download_url'   => self::get_backup_url( $file ),
			);
		}

		// Sort newest first.
		usort(
			$backups,
			function ( $a, $b ) {
				return $b['timestamp'] - $a['timestamp'];
			}
		);

		return $backups;
	}

	/**
	 * Delete a specific backup file.
	 *
	 * @since 1.0.0
	 *
	 * @param string $filename Name of zip file.
	 * @return bool
	 */
	public static function delete_backup( $filename ) {
		$filename        = sanitize_file_name( (string) $filename );
		$backup_dir      = wpzm_get_backup_dir();
		$filepath        = trailingslashit( $backup_dir ) . $filename;
		$real_backup_dir = realpath( $backup_dir );
		$real_filepath   = realpath( $filepath );

		if (
			$real_backup_dir &&
			$real_filepath &&
			0 === strpos( wp_normalize_path( $real_filepath ), trailingslashit( wp_normalize_path( $real_backup_dir ) ) ) &&
			is_file( $real_filepath ) &&
			! is_link( $filepath ) &&
			str_ends_with( strtolower( $filename ), '.zip' )
		) {
			wp_delete_file( $real_filepath );
			return ! file_exists( $real_filepath );
		}

		return false;
	}

	/**
	 * Get authenticated URL for downloading a backup file.
	 *
	 * Always routes through admin-ajax.php with capability and per-file nonce verification
	 * so backup archives are never exposed via unauthenticated static URLs.
	 *
	 * @since 1.0.0
	 *
	 * @param string $filename Name of zip file.
	 * @return string Download URL.
	 */
	public static function get_backup_url( $filename ) {
		$filename = sanitize_file_name( (string) $filename );

		return add_query_arg(
			array(
				'action'   => 'wpzm_download_backup',
				'file'     => $filename,
				'_wpnonce' => wp_create_nonce( 'wpzm_download_' . $filename ),
			),
			admin_url( 'admin-ajax.php' )
		);
	}

	/**
	 * Handle safe authenticated streaming download of a backup file.
	 *
	 * Streams via PHP with 64KB chunks and HTTP Range support to prevent socket buffer saturation.
	 *
	 * @since 1.0.0
	 *
	 * @param string $filename File name.
	 * @return void
	 */
	public static function stream_download( $filename ) {
		$filename = sanitize_file_name( (string) $filename );

		if ( function_exists( 'ignore_user_abort' ) ) {
			@ignore_user_abort( true );
		}

		$backup_dir = wpzm_get_backup_dir();
		$filepath   = trailingslashit( $backup_dir ) . $filename;

		// Verify file exists, is inside backup directory, is not a symlink, and ends with .zip.
		$real_backup_dir = realpath( $backup_dir );
		$real_filepath   = realpath( $filepath );

		if (
			! $real_backup_dir ||
			! $real_filepath ||
			0 !== strpos( wp_normalize_path( $real_filepath ), trailingslashit( wp_normalize_path( $real_backup_dir ) ) ) ||
			! is_file( $real_filepath ) ||
			is_link( $filepath ) ||
			! str_ends_with( strtolower( $filename ), '.zip' )
		) {
			wp_die( esc_html__( 'Backup file not found.', 'marn-easy-migrate' ) );
		}

		$filesize = @filesize( $real_filepath );
		if ( false === $filesize || $filesize <= 0 ) {
			wp_die( esc_html__( 'Invalid backup file size.', 'marn-easy-migrate' ) );
		}

		// Disable web server output buffering and compression where supported.
		if ( function_exists( 'apache_setenv' ) ) {
			@apache_setenv( 'no-gzip', '1' );
			@apache_setenv( 'noabort', '1' );
		}

		while ( ob_get_level() > 0 ) {
			@ob_end_clean();
		}

		if ( session_id() ) {
			@session_write_close();
		}

		$safe_header_name = str_replace( array( '"', "\r", "\n", '\\' ), '', $filename );

		// Anti-buffering & Anti-timeout headers for Nginx, LiteSpeed, Apache, and Cloudflare.
		header( 'X-Accel-Buffering: no' );
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		header( 'Content-Description: File Transfer' );
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $safe_header_name . '"; filename*=UTF-8\'\'' . rawurlencode( $safe_header_name ) );
		header( 'Expires: 0' );
		header( 'Cache-Control: public, must-revalidate, max-age=0, no-transform' );
		header( 'Pragma: public' );
		header( 'Accept-Ranges: bytes' );

		// Parse HTTP Range Requests (RFC 7233) for resumable downloads.
		$start    = 0;
		$end      = $filesize - 1;
		$is_range = false;

		if ( isset( $_SERVER['HTTP_RANGE'] ) && is_scalar( $_SERVER['HTTP_RANGE'] ) ) {
			$range_header = sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_RANGE'] ) );
			if ( preg_match( '/bytes=\s*(\d+)-(\d*)/i', $range_header, $matches ) ) {
				$start = (float) $matches[1];
				if ( ! empty( $matches[2] ) ) {
					$end = min( (float) $matches[2], $filesize - 1 );
				}
				if ( $start <= $end && $start < $filesize ) {
					$is_range = true;
				} else {
					header( 'HTTP/1.1 416 Range Not Satisfiable' );
					header( 'Content-Range: bytes */' . $filesize );
					exit;
				}
			}
		}

		$length = ( $end - $start ) + 1;

		if ( $is_range ) {
			header( 'HTTP/1.1 206 Partial Content' );
			header( sprintf( 'Content-Range: bytes %.0f-%.0f/%.0f', $start, $end, $filesize ) );
		} else {
			header( 'HTTP/1.1 200 OK' );
		}

		header( sprintf( 'Content-Length: %.0f', $length ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = @fopen( $real_filepath, 'rb' );
		if ( false === $handle ) {
			wp_die( esc_html__( 'Unable to open file for download streaming.', 'marn-easy-migrate' ) );
		}

		if ( $start > 0 ) {
			fseek( $handle, (int) $start );
		}

		$bytes_remaining = $length;
		$chunk_size      = 65536; // 64KB chunks match FastCGI protocol limits.

		while ( ! feof( $handle ) && $bytes_remaining > 0 ) {
			$read_size = (int) min( $chunk_size, $bytes_remaining );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$buffer = fread( $handle, $read_size );

			if ( false === $buffer || '' === $buffer ) {
				break;
			}

			echo $buffer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			$bytes_remaining -= strlen( $buffer );

			if ( ob_get_level() > 0 ) {
				@ob_flush();
			}
			@flush();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		exit;
	}
}
