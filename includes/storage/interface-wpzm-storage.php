<?php
/**
 * Storage Provider Interface for Marn Easy Migrate.
 *
 * @package Marn_Easy_Migrate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Interface WPZM_Storage_Interface
 */
interface WPZM_Storage_Interface {

	/**
	 * Unique storage provider slug (e.g. 'ftp', 's3', 'webdav').
	 *
	 * @return string
	 */
	public function get_id();

	/**
	 * Human-readable provider label.
	 *
	 * @return string
	 */
	public function get_label();

	/**
	 * Short description of supported services.
	 *
	 * @return string
	 */
	public function get_description();

	/**
	 * Dashicon class name.
	 *
	 * @return string
	 */
	public function get_icon();

	/**
	 * Check whether required credentials are configured.
	 *
	 * @param array $config Provider settings array.
	 * @return bool
	 */
	public function is_configured( array $config );

	/**
	 * Test remote connection with given configuration.
	 *
	 * @param array $config Provider settings array.
	 * @return array { success: bool, message: string }
	 */
	public function test_connection( array $config );

	/**
	 * Upload a local .zip backup file to the remote storage.
	 *
	 * @param string $local_path  Absolute local file path.
	 * @param string $remote_name Target filename (e.g. site-2026.zip).
	 * @param array  $config      Provider settings array.
	 * @return array { success: bool, message: string }
	 */
	public function upload( $local_path, $remote_name, array $config );

	/**
	 * List available .zip backup files on the remote storage.
	 *
	 * @param array $config Provider settings array.
	 * @return array { success: bool, files?: array, message?: string }
	 */
	public function list_files( array $config );

	/**
	 * Download a remote .zip backup file to a local destination path.
	 *
	 * @param string $remote_name Remote filename or path key.
	 * @param string $local_path  Absolute local destination path.
	 * @param array  $config      Provider settings array.
	 * @return array { success: bool, message: string }
	 */
	public function download( $remote_name, $local_path, array $config );

	/**
	 * Delete a remote backup file.
	 *
	 * @param string $remote_name Remote filename or path key.
	 * @param array  $config      Provider settings array.
	 * @return array { success: bool, message: string }
	 */
	public function delete( $remote_name, array $config );
}
