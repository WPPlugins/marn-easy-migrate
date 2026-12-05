<?php
/**
 * Storage Manager for registering remote storage providers and encrypting credentials.
 *
 * @package Marn_Easy_Migrate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class WPZM_Storage_Manager
 */
class WPZM_Storage_Manager {

	/**
	 * Option name for storing provider settings.
	 */
	const OPTION_NAME = 'wpzm_storage_settings';

	/**
	 * Secret field keys that must be encrypted at rest.
	 *
	 * @var array
	 */
	private static $secret_fields = array(
		'password',
		'secret_key',
		'access_token',
		'refresh_token',
		'client_secret',
	);

	/**
	 * Registered providers keyed by ID.
	 *
	 * @var array<string, WPZM_Storage_Interface>|null
	 */
	private static $providers = null;

	/**
	 * Get all registered remote storage providers.
	 *
	 * @return array<string, WPZM_Storage_Interface>
	 */
	public static function get_providers() {
		if ( null === self::$providers ) {
			$defaults = array(
				'ftp'    => new WPZM_Storage_FTP(),
				's3'     => new WPZM_Storage_S3(),
				'webdav' => new WPZM_Storage_WebDAV(),
			);

			/**
			 * Filters the registered remote storage providers.
			 *
			 * Extensions can register additional WPZM_Storage_Interface implementations here.
			 *
			 * @since 1.2.0
			 *
			 * @param array<string, WPZM_Storage_Interface> $providers Providers keyed by ID.
			 */
			$filtered = apply_filters( 'wpzm_register_storage_providers', $defaults );

			self::$providers = array();
			if ( is_array( $filtered ) ) {
				foreach ( $filtered as $id => $provider ) {
					if ( $provider instanceof WPZM_Storage_Interface ) {
						self::$providers[ sanitize_key( $provider->get_id() ) ] = $provider;
					}
				}
			}
		}

		return self::$providers;
	}

	/**
	 * Get a specific storage provider by ID.
	 *
	 * @param string $provider_id Provider slug.
	 * @return WPZM_Storage_Interface|null
	 */
	public static function get_provider( $provider_id ) {
		$providers   = self::get_providers();
		$provider_id = sanitize_key( (string) $provider_id );
		return isset( $providers[ $provider_id ] ) ? $providers[ $provider_id ] : null;
	}

	/**
	 * Get decrypted settings for a provider.
	 *
	 * @param string $provider_id Provider slug.
	 * @return array
	 */
	public static function get_provider_config( $provider_id ) {
		$all         = get_option( self::OPTION_NAME, array() );
		$provider_id = sanitize_key( (string) $provider_id );
		$config      = ( is_array( $all ) && isset( $all[ $provider_id ] ) && is_array( $all[ $provider_id ] ) ) ? $all[ $provider_id ] : array();

		foreach ( self::$secret_fields as $field ) {
			if ( ! empty( $config[ $field ] ) && is_string( $config[ $field ] ) ) {
				$config[ $field ] = self::decrypt_secret( $config[ $field ] );
			}
		}

		return $config;
	}

	/**
	 * Save settings for a provider, preserving existing secrets if left blank.
	 *
	 * @param string $provider_id Provider slug.
	 * @param array  $new_config  Sanitized configuration fields.
	 * @return bool
	 */
	public static function save_provider_config( $provider_id, array $new_config ) {
		$provider_id = sanitize_key( (string) $provider_id );
		$all         = get_option( self::OPTION_NAME, array() );
		if ( ! is_array( $all ) ) {
			$all = array();
		}

		$existing = isset( $all[ $provider_id ] ) && is_array( $all[ $provider_id ] ) ? $all[ $provider_id ] : array();
		$to_store = array();

		foreach ( $new_config as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( in_array( $key, self::$secret_fields, true ) ) {
				if ( '' === (string) $value && ! empty( $existing[ $key ] ) ) {
					// Preserve previously stored encrypted secret when user leaves password field blank.
					$to_store[ $key ] = $existing[ $key ];
				} elseif ( '' !== (string) $value ) {
					$to_store[ $key ] = self::encrypt_secret( (string) $value );
				} else {
					$to_store[ $key ] = '';
				}
			} else {
				$to_store[ $key ] = $value;
			}
		}

		$all[ $provider_id ] = $to_store;
		update_option( self::OPTION_NAME, $all, false );

		return true;
	}

	/**
	 * Check whether a provider is configured and ready to use.
	 *
	 * @param string $provider_id Provider slug.
	 * @return bool
	 */
	public static function is_provider_configured( $provider_id ) {
		$provider = self::get_provider( $provider_id );
		if ( ! $provider ) {
			return false;
		}
		$config = self::get_provider_config( $provider_id );
		return $provider->is_configured( $config );
	}

	/**
	 * Get all configured providers as id => label map.
	 *
	 * @return array<string, string>
	 */
	public static function get_configured_providers() {
		$ready = array();
		foreach ( self::get_providers() as $id => $provider ) {
			$config = self::get_provider_config( $id );
			if ( $provider->is_configured( $config ) ) {
				$ready[ $id ] = $provider->get_label();
			}
		}
		return $ready;
	}

	/**
	 * Encrypt a secret string at rest using site-specific WordPress auth salt.
	 *
	 * @param string $plaintext Plain secret string.
	 * @return string
	 */
	private static function encrypt_secret( $plaintext ) {
		if ( '' === $plaintext ) {
			return '';
		}
		if ( ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'openssl_random_pseudo_bytes' ) ) {
			return 'b64:' . base64_encode( $plaintext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		$key = hash( 'sha256', wp_salt( 'auth' ) . '|wpzm_storage', true );
		$iv  = openssl_random_pseudo_bytes( 16 );
		$enc = openssl_encrypt( $plaintext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $enc ) {
			return 'b64:' . base64_encode( $plaintext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		return 'enc:' . base64_encode( $iv . $enc ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a previously encrypted secret string.
	 *
	 * @param string $stored Stored string.
	 * @return string
	 */
	private static function decrypt_secret( $stored ) {
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}

		if ( 0 === strpos( $stored, 'enc:' ) && function_exists( 'openssl_decrypt' ) ) {
			$raw = base64_decode( substr( $stored, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false !== $raw && strlen( $raw ) > 16 ) {
				$iv  = substr( $raw, 0, 16 );
				$enc = substr( $raw, 16 );
				$key = hash( 'sha256', wp_salt( 'auth' ) . '|wpzm_storage', true );
				$dec = openssl_decrypt( $enc, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
				if ( false !== $dec ) {
					return $dec;
				}
			}
		}

		if ( 0 === strpos( $stored, 'b64:' ) ) {
			$dec = base64_decode( substr( $stored, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false !== $dec ) {
				return $dec;
			}
		}

		return $stored;
	}
}
