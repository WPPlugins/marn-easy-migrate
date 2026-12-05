<?php
/**
 * S3-Compatible Storage Provider (AWS S3, Cloudflare R2, DigitalOcean Spaces, Backblaze B2, Wasabi, MinIO).
 *
 * Uses pure PHP AWS Signature Version 4 with WordPress HTTP API and S3 Multipart Upload
 * for low-memory transfers without external SDK dependencies.
 *
 * @package Marn_Easy_Migrate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class WPZM_Storage_S3
 */
class WPZM_Storage_S3 implements WPZM_Storage_Interface {

	/**
	 * {@inheritdoc}
	 */
	public function get_id() {
		return 's3';
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_label() {
		return __( 'S3-Compatible Storage', 'marn-easy-migrate' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_description() {
		return __( 'Amazon S3, Cloudflare R2, DigitalOcean Spaces, Backblaze B2, Wasabi, and MinIO.', 'marn-easy-migrate' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_icon() {
		return 'dashicons-cloud';
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_configured( array $config ) {
		return ! empty( $config['bucket'] ) && ! empty( $config['access_key'] ) && ! empty( $config['secret_key'] );
	}

	/**
	 * Build normalized S3 base endpoint URL and host (path-style for maximum S3-compatible support).
	 *
	 * @param array $config Provider config.
	 * @return array { scheme: string, host: string, region: string, bucket: string, prefix: string }
	 */
	private function parse_endpoint( array $config ) {
		$region   = ! empty( $config['region'] ) ? trim( (string) $config['region'] ) : 'us-east-1';
		$bucket   = trim( (string) ( $config['bucket'] ?? '' ) );
		$endpoint = trim( (string) ( $config['endpoint'] ?? '' ) );
		$prefix   = trim( str_replace( '\\', '/', (string) ( $config['prefix'] ?? '' ) ), '/' );

		if ( '' === $endpoint ) {
			$endpoint = 'https://s3.' . $region . '.amazonaws.com';
		} elseif ( 0 !== stripos( $endpoint, 'http://' ) && 0 !== stripos( $endpoint, 'https://' ) ) {
			$endpoint = 'https://' . $endpoint;
		}

		$parsed = wp_parse_url( rtrim( $endpoint, '/' ) );
		$scheme = ! empty( $parsed['scheme'] ) ? $parsed['scheme'] : 'https';
		$host   = ! empty( $parsed['host'] ) ? $parsed['host'] : 's3.' . $region . '.amazonaws.com';
		if ( ! empty( $parsed['port'] ) ) {
			$host .= ':' . (int) $parsed['port'];
		}

		return array(
			'scheme' => $scheme,
			'host'   => $host,
			'region' => $region,
			'bucket' => $bucket,
			'prefix' => $prefix,
		);
	}

	/**
	 * Build full object key including optional prefix.
	 *
	 * @param string $prefix Optional folder prefix.
	 * @param string $name   Filename.
	 * @return string
	 */
	private function build_object_key( $prefix, $name ) {
		$name = ltrim( str_replace( '\\', '/', (string) $name ), '/' );
		return ( '' !== $prefix ) ? $prefix . '/' . $name : $name;
	}

	/**
	 * URI-encode S3 path segments per AWS SigV4 specification.
	 *
	 * @param string $path Raw URI path.
	 * @return string
	 */
	private function encode_uri_path( $path ) {
		$segments = explode( '/', ltrim( $path, '/' ) );
		$encoded  = array_map( 'rawurlencode', $segments );
		return '/' . implode( '/', $encoded );
	}

	/**
	 * Execute a signed AWS Signature Version 4 HTTP request via WordPress HTTP API.
	 *
	 * @param string $method        HTTP verb (GET, PUT, POST, DELETE, HEAD).
	 * @param array  $config        Provider configuration.
	 * @param string $object_key    Object key relative to bucket (empty for bucket-level calls).
	 * @param array  $query_params  Query string parameters.
	 * @param string $body          Raw request body.
	 * @param array  $extra_headers Additional HTTP headers.
	 * @param array  $wp_args       Additional wp_remote_request arguments.
	 * @return array|WP_Error
	 */
	private function signed_request( $method, array $config, $object_key = '', array $query_params = array(), $body = '', array $extra_headers = array(), array $wp_args = array() ) {
		$ep         = $this->parse_endpoint( $config );
		$access_key = (string) ( $config['access_key'] ?? '' );
		$secret_key = (string) ( $config['secret_key'] ?? '' );

		$raw_path = '/' . $ep['bucket'];
		if ( '' !== $object_key ) {
			$raw_path .= '/' . ltrim( $object_key, '/' );
		}
		$canonical_uri = $this->encode_uri_path( $raw_path );

		// Canonical query string (sorted by key).
		ksort( $query_params );
		$qs_parts = array();
		foreach ( $query_params as $k => $v ) {
			$qs_parts[] = rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $v );
		}
		$canonical_qs = implode( '&', $qs_parts );

		$amz_date   = gmdate( 'Ymd\THis\Z' );
		$date_stamp = gmdate( 'Ymd' );
		$payload    = hash( 'sha256', (string) $body );

		$headers = array(
			'host'                 => $ep['host'],
			'x-amz-content-sha256' => $payload,
			'x-amz-date'           => $amz_date,
		);
		foreach ( $extra_headers as $hk => $hv ) {
			$headers[ strtolower( $hk ) ] = trim( (string) $hv );
		}
		ksort( $headers );

		$canonical_headers = '';
		$signed_keys       = array();
		foreach ( $headers as $hk => $hv ) {
			$canonical_headers .= $hk . ':' . $hv . "\n";
			$signed_keys[]      = $hk;
		}
		$signed_headers = implode( ';', $signed_keys );

		$canonical_request = implode(
			"\n",
			array(
				strtoupper( $method ),
				$canonical_uri,
				$canonical_qs,
				$canonical_headers,
				$signed_headers,
				$payload,
			)
		);

		$scope          = $date_stamp . '/' . $ep['region'] . '/s3/aws4_request';
		$string_to_sign = implode(
			"\n",
			array(
				'AWS4-HMAC-SHA256',
				$amz_date,
				$scope,
				hash( 'sha256', $canonical_request ),
			)
		);

		$k_date    = hash_hmac( 'sha256', $date_stamp, 'AWS4' . $secret_key, true );
		$k_region  = hash_hmac( 'sha256', $ep['region'], $k_date, true );
		$k_service = hash_hmac( 'sha256', 's3', $k_region, true );
		$k_signing = hash_hmac( 'sha256', 'aws4_request', $k_service, true );
		$signature = hash_hmac( 'sha256', $string_to_sign, $k_signing );

		$req_headers = array(
			'Authorization'        => 'AWS4-HMAC-SHA256 Credential=' . $access_key . '/' . $scope . ', SignedHeaders=' . $signed_headers . ', Signature=' . $signature,
			'x-amz-date'           => $amz_date,
			'x-amz-content-sha256' => $payload,
		);
		foreach ( $extra_headers as $hk => $hv ) {
			$req_headers[ $hk ] = $hv;
		}

		$url = $ep['scheme'] . '://' . $ep['host'] . $canonical_uri;
		if ( '' !== $canonical_qs ) {
			$url .= '?' . $canonical_qs;
		}

		$args = array_merge(
			array(
				'method'  => strtoupper( $method ),
				'headers' => $req_headers,
				'body'    => $body,
				'timeout' => 120,
			),
			$wp_args
		);

		return wp_remote_request( $url, $args );
	}

	/**
	 * {@inheritdoc}
	 */
	public function test_connection( array $config ) {
		if ( ! $this->is_configured( $config ) ) {
			return array(
				'success' => false,
				'message' => __( 'Bucket name, Access Key, and Secret Key are required.', 'marn-easy-migrate' ),
			);
		}

		$ep    = $this->parse_endpoint( $config );
		$query = array(
			'list-type' => '2',
			'max-keys'  => '1',
		);
		if ( '' !== $ep['prefix'] ) {
			$query['prefix'] = $ep['prefix'] . '/';
		}

		$response = $this->signed_request( 'GET', $config, '', $query );
		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return array(
				'success' => true,
				'message' => __( 'S3 connection successful!', 'marn-easy-migrate' ),
			);
		}

		return array(
			'success' => false,
			'message' => sprintf(
				/* translators: %d: HTTP response status code */
				__( 'S3 returned HTTP error %d. Please verify endpoint, region, bucket, and keys.', 'marn-easy-migrate' ),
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

		$ep         = $this->parse_endpoint( $config );
		$object_key = $this->build_object_key( $ep['prefix'], sanitize_file_name( basename( $remote_name ) ) );
		$file_size  = (int) filesize( $local_path );
		$part_size  = 5 * 1024 * 1024; // 5 MB minimum S3 multipart size.

		// Small file: single PUT upload.
		if ( $file_size <= $part_size ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$data = file_get_contents( $local_path );
			if ( false === $data ) {
				return array(
					'success' => false,
					'message' => __( 'Could not read local backup file.', 'marn-easy-migrate' ),
				);
			}

			$res = $this->signed_request(
				'PUT',
				$config,
				$object_key,
				array(),
				$data,
				array( 'Content-Type' => 'application/zip' )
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
					'message' => __( 'Backup uploaded to S3 storage successfully.', 'marn-easy-migrate' ),
				);
			}

			return array(
				'success' => false,
				'message' => sprintf(
					/* translators: %d: HTTP status code */
					__( 'S3 upload failed with HTTP status %d.', 'marn-easy-migrate' ),
					$code
				),
			);
		}

		// Large file: S3 Multipart Upload (5 MB parts, low memory).
		$init_res = $this->signed_request(
			'POST',
			$config,
			$object_key,
			array( 'uploads' => '' ),
			'',
			array( 'Content-Type' => 'application/zip' )
		);
		if ( is_wp_error( $init_res ) || (int) wp_remote_retrieve_response_code( $init_res ) >= 300 ) {
			return array(
				'success' => false,
				'message' => __( 'Failed to initiate S3 multipart upload.', 'marn-easy-migrate' ),
			);
		}

		$init_body = wp_remote_retrieve_body( $init_res );
		if ( ! preg_match( '/<UploadId>([^<]+)<\/UploadId>/', $init_body, $m ) ) {
			return array(
				'success' => false,
				'message' => __( 'Invalid S3 multipart upload response.', 'marn-easy-migrate' ),
			);
		}
		$upload_id = $m[1];

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fh = @fopen( $local_path, 'rb' );
		if ( ! $fh ) {
			return array(
				'success' => false,
				'message' => __( 'Could not open local backup file for multipart upload.', 'marn-easy-migrate' ),
			);
		}

		$part_number = 1;
		$etags       = array();
		$failed_msg  = '';

		while ( ! feof( $fh ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$chunk = fread( $fh, $part_size );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}

			$part_res = $this->signed_request(
				'PUT',
				$config,
				$object_key,
				array(
					'partNumber' => (string) $part_number,
					'uploadId'   => $upload_id,
				),
				$chunk
			);

			if ( is_wp_error( $part_res ) ) {
				$failed_msg = $part_res->get_error_message();
				break;
			}

			$part_code = (int) wp_remote_retrieve_response_code( $part_res );
			$etag      = wp_remote_retrieve_header( $part_res, 'etag' );
			if ( $part_code < 200 || $part_code >= 300 || empty( $etag ) ) {
				$failed_msg = sprintf(
					/* translators: 1: part number, 2: HTTP status code */
					__( 'S3 multipart upload failed on part %1$d (HTTP %2$d).', 'marn-easy-migrate' ),
					$part_number,
					$part_code
				);
				break;
			}

			$etags[ $part_number ] = trim( (string) $etag, '"' );
			++$part_number;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fh );

		if ( '' !== $failed_msg ) {
			$this->signed_request( 'DELETE', $config, $object_key, array( 'uploadId' => $upload_id ) );
			return array(
				'success' => false,
				'message' => $failed_msg,
			);
		}

		$xml = '<CompleteMultipartUpload>';
		foreach ( $etags as $num => $tag ) {
			$xml .= '<Part><PartNumber>' . (int) $num . '</PartNumber><ETag>"' . esc_html( $tag ) . '"</ETag></Part>';
		}
		$xml .= '</CompleteMultipartUpload>';

		$complete_res = $this->signed_request(
			'POST',
			$config,
			$object_key,
			array( 'uploadId' => $upload_id ),
			$xml,
			array( 'Content-Type' => 'application/xml' )
		);

		if ( is_wp_error( $complete_res ) || (int) wp_remote_retrieve_response_code( $complete_res ) >= 300 ) {
			return array(
				'success' => false,
				'message' => __( 'Failed to finalize S3 multipart upload.', 'marn-easy-migrate' ),
			);
		}

		return array(
			'success' => true,
			'message' => __( 'Backup uploaded to S3 storage successfully.', 'marn-easy-migrate' ),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function list_files( array $config ) {
		$ep    = $this->parse_endpoint( $config );
		$query = array(
			'list-type' => '2',
			'max-keys'  => '100',
		);
		if ( '' !== $ep['prefix'] ) {
			$query['prefix'] = $ep['prefix'] . '/';
		}

		$res = $this->signed_request( 'GET', $config, '', $query );
		if ( is_wp_error( $res ) ) {
			return array(
				'success' => false,
				'message' => $res->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code < 200 || $code >= 300 ) {
			return array(
				'success' => false,
				'message' => sprintf(
					/* translators: %d: HTTP status code */
					__( 'Failed to list S3 files (HTTP %d).', 'marn-easy-migrate' ),
					$code
				),
			);
		}

		$body  = wp_remote_retrieve_body( $res );
		$files = array();

		if ( preg_match_all( '/<Contents>(.*?)<\/Contents>/s', $body, $matches ) ) {
			foreach ( $matches[1] as $block ) {
				$key  = preg_match( '/<Key>([^<]+)<\/Key>/', $block, $km ) ? html_entity_decode( $km[1], ENT_XML1, 'UTF-8' ) : '';
				$size = preg_match( '/<Size>(\d+)<\/Size>/', $block, $sm ) ? (int) $sm[1] : 0;
				$date = preg_match( '/<LastModified>([^<]+)<\/LastModified>/', $block, $dm ) ? $dm[1] : '';

				if ( '' === $key || ! str_ends_with( strtolower( $key ), '.zip' ) ) {
					continue;
				}

				$ts = '' !== $date ? strtotime( $date ) : 0;

				$files[] = array(
					'name'      => basename( $key ),
					'remote_id' => $key,
					'size_raw'  => $size,
					'size'      => size_format( $size, 2 ),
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
	 * Resolve and validate an S3 object key, rejecting path traversal or null bytes.
	 *
	 * @param string $prefix      Configured folder prefix.
	 * @param string $remote_name Remote filename or key.
	 * @return string Empty string if invalid.
	 */
	private function resolve_safe_key( $prefix, $remote_name ) {
		$remote_name = str_replace( '\\', '/', (string) $remote_name );
		if ( '' === $remote_name || false !== strpos( $remote_name, "\0" ) || in_array( '..', explode( '/', $remote_name ), true ) ) {
			return '';
		}
		$key = ( false !== strpos( $remote_name, '/' ) ) ? ltrim( $remote_name, '/' ) : $this->build_object_key( $prefix, $remote_name );
		if ( '' !== $prefix && 0 !== strpos( $key, $prefix . '/' ) ) {
			$key = $this->build_object_key( $prefix, basename( $key ) );
		}
		return $key;
	}

	/**
	 * {@inheritdoc}
	 */
	public function download( $remote_name, $local_path, array $config ) {
		$ep         = $this->parse_endpoint( $config );
		$object_key = $this->resolve_safe_key( $ep['prefix'], $remote_name );
		if ( '' === $object_key ) {
			return array(
				'success' => false,
				'message' => __( 'Invalid S3 object key.', 'marn-easy-migrate' ),
			);
		}

		$res = $this->signed_request(
			'GET',
			$config,
			$object_key,
			array(),
			'',
			array(),
			array(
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
					__( 'Failed to download backup from S3 (HTTP %d).', 'marn-easy-migrate' ),
					$code
				),
			);
		}

		return array(
			'success' => true,
			'message' => __( 'Backup downloaded from S3 successfully.', 'marn-easy-migrate' ),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function delete( $remote_name, array $config ) {
		$ep         = $this->parse_endpoint( $config );
		$object_key = $this->resolve_safe_key( $ep['prefix'], $remote_name );
		if ( '' === $object_key ) {
			return array(
				'success' => false,
				'message' => __( 'Invalid S3 object key.', 'marn-easy-migrate' ),
			);
		}

		$res = $this->signed_request( 'DELETE', $config, $object_key );
		if ( is_wp_error( $res ) ) {
			return array(
				'success' => false,
				'message' => $res->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		return array(
			'success' => ( $code >= 200 && $code < 300 ),
			'message' => ( $code >= 200 && $code < 300 ) ? __( 'Remote file deleted.', 'marn-easy-migrate' ) : __( 'Could not delete S3 file.', 'marn-easy-migrate' ),
		);
	}
}
