<?php
/**
 * WebDAV Storage Provider (Nextcloud, OwnCloud, pCloud, Box, Synology).
 *
 * @package Marn_Easy_Migrate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class WPZM_Storage_WebDAV
 */
class WPZM_Storage_WebDAV implements WPZM_Storage_Interface {

	/**
	 * {@inheritdoc}
	 */
	public function get_id() {
		return 'webdav';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label() {
		return __( 'WebDAV', 'marn-easy-migrate' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_description() {
		return __( 'Nextcloud, OwnCloud, pCloud WebDAV, Box WebDAV, and NAS servers.', 'marn-easy-migrate' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_icon() {
		return 'dashicons-admin-links';
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_configured( array $config ) {
		return ! empty( $config['url'] ) && ! empty( $config['username'] );
	}

	/**
	 * Build normalized WebDAV base URL.
	 *
	 * @param array $config Provider config.
	 * @return string
	 */
	private function get_base_url( array $config ) {
		$url = trailingslashit( trim( (string) ( $config['url'] ?? '' ) ) );
		return $url;
	}

	/**
	 * Build Authorization header for Basic Auth.
	 *
	 * @param array $config Provider config.
	 * @return array
	 */
	private function get_auth_headers( array $config ) {
		$user = (string) ( $config['username'] ?? '' );
		$pass = (string) ( $config['password'] ?? '' );

		return array(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'Authorization' => 'Basic ' . base64_encode( $user . ':' . $pass ),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function test_connection( array $config ) {
		if ( ! $this->is_configured( $config ) ) {
			return array(
				'success' => false,
				'message' => __( 'WebDAV URL and username are required.', 'marn-easy-migrate' ),
			);
		}

		$url = $this->get_base_url( $config );
		if ( ! wp_http_validate_url( $url ) ) {
			return array(
				'success' => false,
				'message' => __( 'Invalid WebDAV URL.', 'marn-easy-migrate' ),
			);
		}

		$headers          = $this->get_auth_headers( $config );
		$headers['Depth'] = '0';

		$res = wp_remote_request(
			$url,
			array(
				'method'  => 'PROPFIND',
				'headers' => $headers,
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $res ) ) {
			return array(
				'success' => false,
				'message' => $res->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 207 === $code || ( $code >= 200 && $code < 300 ) ) {
			return array(
				'success' => true,
				'message' => __( 'WebDAV connection successful!', 'marn-easy-migrate' ),
			);
		}

		return array(
			'success' => false,
			'message' => sprintf(
				/* translators: %d: HTTP status code */
				__( 'WebDAV connection failed (HTTP %d). Please check URL and credentials.', 'marn-easy-migrate' ),
				$code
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

		$safe_name = sanitize_file_name( basename( $remote_name ) );
		$url       = $this->get_base_url( $config ) . rawurlencode( $safe_name );

		if ( ! wp_http_validate_url( $url ) ) {
			return array(
				'success' => false,
				'message' => __( 'Invalid WebDAV destination URL.', 'marn-easy-migrate' ),
			);
		}

		$file_size = (int) filesize( $local_path );
		$mem_limit = function_exists( 'wp_convert_hr_to_bytes' ) ? (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) : 0;
		if ( $mem_limit > 0 && ( $file_size * 2 ) > ( $mem_limit - memory_get_usage( true ) ) ) {
			return array(
				'success' => false,
				'message' => __( 'Backup file is too large for PHP memory_limit during WebDAV upload. Consider using FTP/FTPS or S3-Compatible storage (which uses 5 MB multipart streaming) for large archives.', 'marn-easy-migrate' ),
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$body = file_get_contents( $local_path );
		if ( false === $body ) {
			return array(
				'success' => false,
				'message' => __( 'Could not read local backup file for WebDAV upload.', 'marn-easy-migrate' ),
			);
		}

		$headers                 = $this->get_auth_headers( $config );
		$headers['Content-Type'] = 'application/zip';

		$res = wp_remote_request(
			$url,
			array(
				'method'  => 'PUT',
				'headers' => $headers,
				'body'    => $body,
				'timeout' => 300,
			)
		);

		if ( is_wp_error( $res ) ) {
			return array(
				'success' => false,
				'message' => $res->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 200 && $code < 300 ) {
			return array(
				'success' => true,
				'message' => __( 'Backup uploaded to WebDAV successfully.', 'marn-easy-migrate' ),
			);
		}

		return array(
			'success' => false,
			'message' => sprintf(
				/* translators: %d: HTTP status code */
				__( 'WebDAV upload failed with HTTP %d.', 'marn-easy-migrate' ),
				$code
			),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function list_files( array $config ) {
		$url = $this->get_base_url( $config );
		if ( ! wp_http_validate_url( $url ) ) {
			return array(
				'success' => false,
				'message' => __( 'Invalid WebDAV URL.', 'marn-easy-migrate' ),
			);
		}

		$headers          = $this->get_auth_headers( $config );
		$headers['Depth'] = '1';

		$res = wp_remote_request(
			$url,
			array(
				'method'  => 'PROPFIND',
				'headers' => $headers,
				'timeout' => 45,
			)
		);

		if ( is_wp_error( $res ) ) {
			return array(
				'success' => false,
				'message' => $res->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 207 !== $code && ( $code < 200 || $code >= 300 ) ) {
			return array(
				'success' => false,
				'message' => sprintf(
					/* translators: %d: HTTP status code */
					__( 'Failed to list WebDAV files (HTTP %d).', 'marn-easy-migrate' ),
					$code
				),
			);
		}

		$body  = wp_remote_retrieve_body( $res );
		$files = array();

		if ( preg_match_all( '/<(?:[a-zA-Z0-9_-]+:)?response\b[^>]*>(.*?)<\/(?:[a-zA-Z0-9_-]+:)?response>/is', $body, $matches ) ) {
			foreach ( $matches[1] as $block ) {
				$href_raw = preg_match( '/<(?:[a-zA-Z0-9_-]+:)?href[^>]*>([^<]+)<\/(?:[a-zA-Z0-9_-]+:)?href>/is', $block, $hm ) ? html_entity_decode( trim( $hm[1] ), ENT_XML1, 'UTF-8' ) : '';
				$href     = rawurldecode( (string) wp_parse_url( $href_raw, PHP_URL_PATH ) );
				$name     = basename( rtrim( $href, '/' ) );
				if ( '' === $name || ! str_ends_with( strtolower( $name ), '.zip' ) ) {
					continue;
				}

				$size = preg_match( '/<(?:[a-zA-Z0-9_-]+:)?getcontentlength[^>]*>(\d+)<\/(?:[a-zA-Z0-9_-]+:)?getcontentlength>/is', $block, $sm ) ? (int) $sm[1] : 0;
				$date = preg_match( '/<(?:[a-zA-Z0-9_-]+:)?getlastmodified[^>]*>([^<]+)<\/(?:[a-zA-Z0-9_-]+:)?getlastmodified>/is', $block, $dm ) ? trim( $dm[1] ) : '';
				$ts   = '' !== $date ? strtotime( $date ) : 0;

				$files[] = array(
					'name'      => $name,
					'size_raw'  => $size,
					'size'      => ( $size > 0 ) ? size_format( $size, 2 ) : __( 'Unknown', 'marn-easy-migrate' ),
					'timestamp' => (int) $ts,
					'date'      => $ts ? wp_date( 'Y-m-d H:i', $ts ) : '-',
				);
			}
		}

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
		$safe_name = sanitize_file_name( basename( $remote_name ) );
		$url       = $this->get_base_url( $config ) . rawurlencode( $safe_name );

		if ( ! wp_http_validate_url( $url ) ) {
			return array(
				'success' => false,
				'message' => __( 'Invalid WebDAV file URL.', 'marn-easy-migrate' ),
			);
		}

		$res = wp_remote_get(
			$url,
			array(
				'headers'  => $this->get_auth_headers( $config ),
				'stream'   => true,
				'filename' => $local_path,
				'timeout'  => 300,
			)
		);

		if ( is_wp_error( $res ) ) {
			if ( file_exists( $local_path ) ) {
				wp_delete_file( $local_path );
			}
			return array(
				'success' => false,
				'message' => $res->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code < 200 || $code >= 300 || ! file_exists( $local_path ) || filesize( $local_path ) <= 0 ) {
			if ( file_exists( $local_path ) ) {
				wp_delete_file( $local_path );
			}
			return array(
				'success' => false,
				'message' => sprintf(
					/* translators: %d: HTTP status code */
					__( 'Failed to download backup from WebDAV (HTTP %d).', 'marn-easy-migrate' ),
					$code
				),
			);
		}

		return array(
			'success' => true,
			'message' => __( 'Backup downloaded from WebDAV successfully.', 'marn-easy-migrate' ),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function delete( $remote_name, array $config ) {
		$safe_name = sanitize_file_name( basename( $remote_name ) );
		$url       = $this->get_base_url( $config ) . rawurlencode( $safe_name );

		if ( ! wp_http_validate_url( $url ) ) {
			return array(
				'success' => false,
				'message' => __( 'Invalid WebDAV URL.', 'marn-easy-migrate' ),
			);
		}

		$res = wp_remote_request(
			$url,
			array(
				'method'  => 'DELETE',
				'headers' => $this->get_auth_headers( $config ),
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $res ) ) {
			return array(
				'success' => false,
				'message' => $res->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		return array(
			'success' => ( $code >= 200 && $code < 300 ),
			'message' => ( $code >= 200 && $code < 300 ) ? __( 'Remote file deleted.', 'marn-easy-migrate' ) : __( 'Could not delete WebDAV file.', 'marn-easy-migrate' ),
		);
	}
}
