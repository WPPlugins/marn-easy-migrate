<?php
/**
 * FTP / FTPS Storage Provider for Marn Easy Migrate.
 *
 * @package Marn_Easy_Migrate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class WPZM_Storage_FTP
 */
class WPZM_Storage_FTP implements WPZM_Storage_Interface {

	/**
	 * Last directory error encountered during mkdir/chdir.
	 *
	 * @var string
	 */
	private $last_dir_error = '';

	/**
	 * {@inheritdoc}
	 */
	public function get_id() {
		return 'ftp';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label() {
		return __( 'FTP / FTPS', 'marn-easy-migrate' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_description() {
		return __( 'Transfer backups directly to any FTP or FTPS (SSL/TLS) server.', 'marn-easy-migrate' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_icon() {
		return 'dashicons-networking';
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_configured( array $config ) {
		return ! empty( $config['host'] ) && ! empty( $config['username'] );
	}

	/**
	 * Open and authenticate an FTP/FTPS connection.
	 *
	 * @param array $config Provider settings.
	 * @return array { success: bool, conn?: resource|\FTP\Connection, message?: string }
	 */
	private function connect( array $config ) {
		if ( ! function_exists( 'ftp_connect' ) ) {
			return array(
				'success' => false,
				'message' => __( 'The PHP FTP extension is not enabled on this server.', 'marn-easy-migrate' ),
			);
		}

		$host    = isset( $config['host'] ) ? trim( (string) $config['host'] ) : '';
		$port    = ! empty( $config['port'] ) ? (int) $config['port'] : 21;
		$user    = isset( $config['username'] ) ? (string) $config['username'] : '';
		$pass    = isset( $config['password'] ) ? (string) $config['password'] : '';
		$use_ssl = ! empty( $config['use_ssl'] );
		$passive = ! isset( $config['passive'] ) || ! empty( $config['passive'] );

		if ( '' === $host || '' === $user ) {
			return array(
				'success' => false,
				'message' => __( 'FTP host and username are required.', 'marn-easy-migrate' ),
			);
		}

		if ( $use_ssl && function_exists( 'ftp_ssl_connect' ) ) {
			$conn = @ftp_ssl_connect( $host, $port, 20 );
		} else {
			$conn = @ftp_connect( $host, $port, 20 );
		}

		if ( ! $conn ) {
			return array(
				'success' => false,
				'message' => sprintf(
					/* translators: 1: FTP host, 2: FTP port */
					__( 'Could not connect to FTP server %1$s:%2$d.', 'marn-easy-migrate' ),
					$host,
					$port
				),
			);
		}

		if ( defined( 'FTP_TIMEOUT_SEC' ) ) {
			@ftp_set_option( $conn, FTP_TIMEOUT_SEC, 20 );
		}

		if ( ! @ftp_login( $conn, $user, $pass ) ) {
			@ftp_close( $conn );
			return array(
				'success' => false,
				'message' => __( 'FTP authentication failed. Please check username and password.', 'marn-easy-migrate' ),
			);
		}

		if ( $passive && defined( 'FTP_USEPASVADDRESS' ) ) {
			@ftp_set_option( $conn, FTP_USEPASVADDRESS, false );
		}
		@ftp_pasv( $conn, $passive );

		return array(
			'success' => true,
			'conn'    => $conn,
		);
	}

	/**
	 * Change into an existing remote directory without creating it.
	 *
	 * Tries the given path first; if it begins with '/' and fails, retries relative to the FTP login home directory.
	 *
	 * @param resource|\FTP\Connection $conn        Active FTP connection.
	 * @param string                   $remote_path Remote directory path.
	 * @return bool
	 */
	private function enter_remote_dir( $conn, $remote_path ) {
		$remote_path = trim( str_replace( '\\', '/', (string) $remote_path ) );
		if ( '' === $remote_path || '/' === $remote_path ) {
			return true;
		}

		if ( @ftp_chdir( $conn, $remote_path ) ) {
			return true;
		}

		$trimmed = trim( $remote_path, '/' );
		if ( '' !== $trimmed && $trimmed !== $remote_path && @ftp_chdir( $conn, $trimmed ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Walk and create path segments one by one from the current FTP working directory.
	 *
	 * @param resource|\FTP\Connection $conn  Active FTP connection.
	 * @param array                    $parts Directory segments.
	 * @return bool
	 */
	private function mkdir_and_enter_segments( $conn, array $parts ) {
		foreach ( $parts as $part ) {
			if ( ! @ftp_chdir( $conn, $part ) ) {
				$created = @ftp_mkdir( $conn, $part );
				if ( false === $created ) {
					$err = error_get_last();
					if ( is_array( $err ) && ! empty( $err['message'] ) ) {
						$this->last_dir_error = wp_strip_all_tags( $err['message'] );
					}
				}
				if ( ! @ftp_chdir( $conn, $part ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * List up to 8 top-level entry names in the current FTP directory for diagnostics.
	 *
	 * @param resource|\FTP\Connection $conn Active FTP connection.
	 * @return array
	 */
	private function list_dir_entries( $conn ) {
		$raw   = @ftp_nlist( $conn, '.' );
		$names = array();
		if ( is_array( $raw ) ) {
			foreach ( $raw as $item ) {
				$name = basename( (string) $item );
				if ( '' === $name || '.' === $name || '..' === $name ) {
					continue;
				}
				$names[] = $name;
				if ( count( $names ) >= 8 ) {
					break;
				}
			}
		}
		return $names;
	}

	/**
	 * Ensure target remote directory exists and change into it.
	 *
	 * Supports both absolute paths and relative paths. If an absolute path (e.g. '/backup')
	 * cannot be created at server root due to permissions, automatically falls back to creating
	 * the directory relative to the FTP account's initial home directory.
	 *
	 * @param resource|\FTP\Connection $conn        Active FTP connection.
	 * @param string                   $remote_path Remote directory path.
	 * @return bool
	 */
	private function ensure_remote_dir( $conn, $remote_path ) {
		$remote_path = trim( str_replace( '\\', '/', (string) $remote_path ) );
		if ( '' === $remote_path || '/' === $remote_path ) {
			return true;
		}

		if ( $this->enter_remote_dir( $conn, $remote_path ) ) {
			return true;
		}

		$home_dir = @ftp_pwd( $conn );
		$is_abs   = ( '/' === $remote_path[0] );
		$parts    = array_values( array_filter( explode( '/', trim( $remote_path, '/' ) ), 'strlen' ) );

		if ( empty( $parts ) ) {
			return true;
		}

		// 1. If path started with '/', try creating from '/' first.
		if ( $is_abs && @ftp_chdir( $conn, '/' ) ) {
			if ( $this->mkdir_and_enter_segments( $conn, $parts ) ) {
				return true;
			}
			// Restore initial home directory before fallback.
			if ( is_string( $home_dir ) && '' !== $home_dir ) {
				@ftp_chdir( $conn, $home_dir );
			}
		}

		// 2. Create relative to the FTP account's home directory.
		return $this->mkdir_and_enter_segments( $conn, $parts );
	}

	/**
	 * {@inheritdoc}
	 */
	public function test_connection( array $config ) {
		$this->last_dir_error = '';
		$res                  = $this->connect( $config );
		if ( empty( $res['success'] ) ) {
			return $res;
		}

		$conn        = $res['conn'];
		$home_dir    = @ftp_pwd( $conn );
		$home_items  = $this->list_dir_entries( $conn );
		$remote_path = isset( $config['remote_path'] ) ? (string) $config['remote_path'] : '';

		if ( '' !== trim( $remote_path ) && ! $this->ensure_remote_dir( $conn, $remote_path ) ) {
			$detail = '' !== $this->last_dir_error ? ' (' . $this->last_dir_error . ')' : '';
			$hint   = ! empty( $home_items )
				? ' ' . sprintf(
					/* translators: %s: comma-separated list of existing folders/items in FTP home directory */
					__( 'Available items in home directory: %s', 'marn-easy-migrate' ),
					implode( ', ', $home_items )
				)
				: '';
			@ftp_close( $conn );
			return array(
				'success' => false,
				'message' => sprintf(
					/* translators: 1: initial FTP home directory, 2: optional error detail, 3: optional list of available folders */
					__( 'Connected to FTP server (home directory: %1$s), but could not access or create the specified remote directory.%2$s%3$s', 'marn-easy-migrate' ),
					is_string( $home_dir ) && '' !== $home_dir ? $home_dir : '/',
					$detail,
					$hint
				),
			);
		}

		$active_dir = @ftp_pwd( $conn );
		$items_hint = ! empty( $home_items ) && ( '/' === trim( $remote_path ) || '' === trim( $remote_path ) )
			? ' | ' . sprintf(
				/* translators: %s: comma-separated list of items */
				__( 'Items: %s', 'marn-easy-migrate' ),
				implode( ', ', $home_items )
			)
			: '';

		// Verify actual write permission and data-channel connectivity with a tiny temp file.
		$test_file = '.wpzm-write-test-' . strtolower( wp_generate_password( 8, false ) ) . '.tmp';
		$write_ok  = false;
		$write_err = '';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$tmp_stream = @fopen( 'php://temp', 'r+b' );
		if ( $tmp_stream ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fwrite( $tmp_stream, 'wpzm-ftp-test' );
			rewind( $tmp_stream );
			$write_ok = @ftp_fput( $conn, $test_file, $tmp_stream, FTP_BINARY );
			if ( ! $write_ok ) {
				$err = error_get_last();
				if ( is_array( $err ) && ! empty( $err['message'] ) ) {
					$write_err = wp_strip_all_tags( $err['message'] );
				}
			} else {
				@ftp_delete( $conn, $test_file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $tmp_stream );
		}

		@ftp_close( $conn );

		if ( ! $write_ok ) {
			return array(
				'success' => false,
				'message' => sprintf(
					/* translators: 1: active directory, 2: write error detail, 3: optional items list */
					__( 'Connected to %1$s, but cannot write files here (%2$s). Please choose a writable Remote Directory (e.g. /home/username/backup).%3$s', 'marn-easy-migrate' ),
					is_string( $active_dir ) && '' !== $active_dir ? $active_dir : '/',
					'' !== $write_err ? $write_err : __( 'Permission denied or data port blocked', 'marn-easy-migrate' ),
					$items_hint
				),
			);
		}

		return array(
			'success' => true,
			'message' => sprintf(
				/* translators: 1: active remote FTP directory, 2: optional list of items */
				__( 'FTP connection & write test successful! Active directory: %1$s%2$s', 'marn-easy-migrate' ),
				is_string( $active_dir ) && '' !== $active_dir ? $active_dir : '/',
				$items_hint
			),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function upload( $local_path, $remote_name, array $config ) {
		if ( ! is_readable( $local_path ) ) {
			return array(
				'success' => false,
				'message' => __( 'Local backup file is not readable.', 'marn-easy-migrate' ),
			);
		}

		$res = $this->connect( $config );
		if ( empty( $res['success'] ) ) {
			return $res;
		}

		$conn        = $res['conn'];
		$remote_path = isset( $config['remote_path'] ) ? (string) $config['remote_path'] : '';

		if ( '' !== trim( $remote_path ) && ! $this->ensure_remote_dir( $conn, $remote_path ) ) {
			@ftp_close( $conn );
			return array(
				'success' => false,
				'message' => __( 'Could not access or create remote FTP directory.', 'marn-easy-migrate' ),
			);
		}

		if ( function_exists( 'ignore_user_abort' ) ) {
			@ignore_user_abort( true );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
			@set_time_limit( 0 );
		}

		$remote_file = sanitize_file_name( basename( $remote_name ) );
		$uploaded    = false;

		if ( function_exists( 'ftp_nb_put' ) && function_exists( 'ftp_nb_continue' ) ) {
			$ret = @ftp_nb_put( $conn, $remote_file, $local_path, FTP_BINARY );
			while ( FTP_MOREDATA === $ret ) {
				if ( function_exists( 'set_time_limit' ) ) {
					// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
					@set_time_limit( 0 );
				}
				$ret = @ftp_nb_continue( $conn );
			}
			$uploaded = ( FTP_FINISHED === $ret );
		} else {
			$uploaded = @ftp_put( $conn, $remote_file, $local_path, FTP_BINARY );
		}

		$last_err = error_get_last();
		@ftp_close( $conn );

		if ( ! $uploaded ) {
			$detail = ( is_array( $last_err ) && ! empty( $last_err['message'] ) ) ? ' (' . wp_strip_all_tags( $last_err['message'] ) . ')' : '';
			return array(
				'success' => false,
				'message' => __( 'Failed to upload backup file to FTP server.', 'marn-easy-migrate' ) . $detail,
			);
		}

		return array(
			'success' => true,
			'message' => __( 'Backup uploaded to FTP server successfully.', 'marn-easy-migrate' ),
		);
	}

	/**
	 * Upload a single byte-range chunk of a local backup file to FTP using resumable offset (REST + STOR).
	 *
	 * Keeps each HTTP AJAX request short (a few seconds per 8 MB slice) so large archives
	 * never hit PHP max_execution_time or reverse-proxy timeouts.
	 *
	 * @param string $local_path  Absolute local file path.
	 * @param string $remote_name Target filename.
	 * @param int    $offset      Starting byte offset.
	 * @param int    $chunk_size  Maximum bytes to upload in this call (default 8 MB).
	 * @param array  $config      Provider settings array.
	 * @return array
	 */
	public function upload_chunk( $local_path, $remote_name, $offset, $chunk_size, array $config ) {
		if ( ! is_readable( $local_path ) ) {
			return array(
				'success' => false,
				'message' => __( 'Local backup file is not readable.', 'marn-easy-migrate' ),
			);
		}

		$total_size = (int) filesize( $local_path );
		$offset     = max( 0, (int) $offset );
		$chunk_size = max( 1024 * 1024, min( 16 * 1024 * 1024, (int) $chunk_size ) );

		if ( $total_size <= 0 ) {
			return array(
				'success' => false,
				'message' => __( 'Local backup file is empty.', 'marn-easy-migrate' ),
			);
		}

		$res = $this->connect( $config );
		if ( empty( $res['success'] ) ) {
			return $res;
		}

		$conn        = $res['conn'];
		$remote_path = isset( $config['remote_path'] ) ? (string) $config['remote_path'] : '';

		if ( '' !== trim( $remote_path ) && ! $this->ensure_remote_dir( $conn, $remote_path ) ) {
			@ftp_close( $conn );
			return array(
				'success' => false,
				'message' => __( 'Could not access or create remote FTP directory.', 'marn-easy-migrate' ),
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$src = @fopen( $local_path, 'rb' );
		if ( ! $src ) {
			@ftp_close( $conn );
			return array(
				'success' => false,
				'message' => __( 'Could not open local backup file for reading.', 'marn-easy-migrate' ),
			);
		}

		if ( $offset > 0 ) {
			fseek( $src, $offset );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$tmp_stream = @fopen( 'php://temp/maxmemory:2097152', 'r+b' );
		if ( ! $tmp_stream ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $src );
			@ftp_close( $conn );
			return array(
				'success' => false,
				'message' => __( 'Could not allocate temporary buffer stream.', 'marn-easy-migrate' ),
			);
		}

		$bytes_read = 0;
		$remaining  = $chunk_size;
		while ( $remaining > 0 && ! feof( $src ) ) {
			$to_read = min( 65536, $remaining );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$buf = fread( $src, $to_read );
			if ( false === $buf || '' === $buf ) {
				break;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fwrite( $tmp_stream, $buf );
			$len         = strlen( $buf );
			$bytes_read += $len;
			$remaining  -= $len;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $src );
		rewind( $tmp_stream );

		$remote_file = sanitize_file_name( basename( $remote_name ) );
		if ( 0 === $offset ) {
			// Remove any partial leftover file with the same name before starting.
			@ftp_delete( $conn, $remote_file );
		}

		$uploaded = @ftp_fput( $conn, $remote_file, $tmp_stream, FTP_BINARY, $offset );
		$last_err = error_get_last();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $tmp_stream );
		@ftp_close( $conn );

		if ( ! $uploaded ) {
			$detail = ( is_array( $last_err ) && ! empty( $last_err['message'] ) ) ? ' (' . wp_strip_all_tags( $last_err['message'] ) . ')' : '';
			return array(
				'success' => false,
				'message' => __( 'Failed to upload backup chunk to FTP server.', 'marn-easy-migrate' ) . $detail,
			);
		}

		$next_offset = min( $total_size, $offset + $bytes_read );
		$is_done     = ( $next_offset >= $total_size || 0 === $bytes_read );
		$percent     = (int) min( 100, round( ( $next_offset / $total_size ) * 100 ) );

		return array(
			'success'            => true,
			'done'               => $is_done,
			'next_offset'        => $next_offset,
			'total_size'         => $total_size,
			'percent'            => $percent,
			'uploaded_formatted' => size_format( $next_offset, 2 ),
			'total_formatted'    => size_format( $total_size, 2 ),
			'message'            => $is_done
				? __( 'Backup uploaded to FTP server successfully.', 'marn-easy-migrate' )
				: __( 'Uploading backup chunk to FTP server...', 'marn-easy-migrate' ),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function list_files( array $config ) {
		$res = $this->connect( $config );
		if ( empty( $res['success'] ) ) {
			return $res;
		}

		$conn        = $res['conn'];
		$remote_path = isset( $config['remote_path'] ) ? trim( (string) $config['remote_path'] ) : '';

		if ( '' !== $remote_path && '/' !== $remote_path && ! $this->enter_remote_dir( $conn, $remote_path ) ) {
			@ftp_close( $conn );
			return array(
				'success' => true,
				'files'   => array(),
			);
		}

		$raw_list = @ftp_nlist( $conn, '.' );
		$files    = array();

		if ( is_array( $raw_list ) ) {
			foreach ( $raw_list as $item ) {
				$name = basename( (string) $item );
				if ( '' === $name || '.' === $name || '..' === $name || ! str_ends_with( strtolower( $name ), '.zip' ) ) {
					continue;
				}
				$size  = @ftp_size( $conn, $name );
				$mtime = @ftp_mdtm( $conn, $name );

				$files[] = array(
					'name'      => $name,
					'size_raw'  => ( $size > 0 ) ? (int) $size : 0,
					'size'      => ( $size > 0 ) ? size_format( $size, 2 ) : __( 'Unknown', 'marn-easy-migrate' ),
					'timestamp' => ( $mtime > 0 ) ? (int) $mtime : 0,
					'date'      => ( $mtime > 0 ) ? wp_date( 'Y-m-d H:i', $mtime ) : '-',
				);
			}
		}

		@ftp_close( $conn );

		usort(
			$files,
			static function ( $a, $b ) {
				return $b['timestamp'] - $a['timestamp'];
			}
		);

		return array(
			'success' => true,
			'files'   => $files,
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function download( $remote_name, $local_path, array $config ) {
		$res = $this->connect( $config );
		if ( empty( $res['success'] ) ) {
			return $res;
		}

		$conn        = $res['conn'];
		$remote_path = isset( $config['remote_path'] ) ? trim( (string) $config['remote_path'] ) : '';

		if ( '' !== $remote_path && '/' !== $remote_path && ! $this->enter_remote_dir( $conn, $remote_path ) ) {
			@ftp_close( $conn );
			return array(
				'success' => false,
				'message' => __( 'Remote FTP directory does not exist.', 'marn-easy-migrate' ),
			);
		}

		$safe_name = sanitize_file_name( basename( $remote_name ) );
		$ok        = @ftp_get( $conn, $local_path, $safe_name, FTP_BINARY );
		@ftp_close( $conn );

		if ( ! $ok || ! file_exists( $local_path ) ) {
			return array(
				'success' => false,
				'message' => __( 'Failed to download backup file from FTP server.', 'marn-easy-migrate' ),
			);
		}

		return array(
			'success' => true,
			'message' => __( 'Backup downloaded from FTP server successfully.', 'marn-easy-migrate' ),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function delete( $remote_name, array $config ) {
		$res = $this->connect( $config );
		if ( empty( $res['success'] ) ) {
			return $res;
		}

		$conn        = $res['conn'];
		$remote_path = isset( $config['remote_path'] ) ? trim( (string) $config['remote_path'] ) : '';

		if ( '' !== $remote_path && '/' !== $remote_path && ! $this->enter_remote_dir( $conn, $remote_path ) ) {
			@ftp_close( $conn );
			return array(
				'success' => false,
				'message' => __( 'Remote FTP directory does not exist.', 'marn-easy-migrate' ),
			);
		}

		$safe_name = sanitize_file_name( basename( $remote_name ) );
		$ok        = @ftp_delete( $conn, $safe_name );
		@ftp_close( $conn );

		return array(
			'success' => (bool) $ok,
			'message' => $ok ? __( 'Remote file deleted.', 'marn-easy-migrate' ) : __( 'Could not delete remote file.', 'marn-easy-migrate' ),
		);
	}
}
