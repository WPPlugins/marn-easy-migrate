<?php
/**
 * Admin interface and AJAX handlers for Marn Easy Migrate.
 *
 * @package Marn_Easy_Migrate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class WPZM_Admin
 */
class WPZM_Admin {

	/**
	 * Singleton instance.
	 *
	 * @var WPZM_Admin|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return WPZM_Admin
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_admin_menus' ) );
		add_action( 'network_admin_menu', array( $this, 'register_admin_menus' ) );
		add_action( 'admin_init', array( $this, 'handle_legacy_redirects' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// AJAX Endpoints.
		add_action( 'wp_ajax_wpzm_export', array( $this, 'ajax_export' ) );
		add_action( 'wp_ajax_wpzm_upload_import', array( $this, 'ajax_upload_import' ) );
		add_action( 'wp_ajax_wpzm_restore_backup', array( $this, 'ajax_restore_backup' ) );
		add_action( 'wp_ajax_wpzm_delete_backup', array( $this, 'ajax_delete_backup' ) );
		add_action( 'wp_ajax_wpzm_get_backups', array( $this, 'ajax_get_backups' ) );
		add_action( 'wp_ajax_wpzm_download_backup', array( $this, 'handle_download_backup' ) );
		add_action( 'wp_ajax_wpzm_import_progress', array( $this, 'ajax_import_progress' ) );
		add_action( 'wp_ajax_wpzm_check_export_status', array( $this, 'ajax_check_export_status' ) );
	}

	/**
	 * Send JSON response using standard WordPress JSON helpers.
	 *
	 * @param bool  $success Whether the response is successful.
	 * @param mixed $data    Response data.
	 * @return void
	 */
	public static function send_clean_json( $success, $data = null ) {
		if ( $success ) {
			wp_send_json_success( $data );
		} else {
			wp_send_json_error( $data );
		}
	}

	/**
	 * Handle legacy menu slug redirection.
	 *
	 * @return void
	 */
	public function handle_legacy_redirects() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Safe read-only admin menu slug redirect.
		if ( isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Safe read-only admin menu slug redirect.
			$page = sanitize_key( wp_unslash( $_GET['page'] ) );
			if ( in_array( $page, array( 'marn-zip-migrate' ), true ) ) {
				wp_safe_redirect( admin_url( 'admin.php?page=marn-easy-migrate' ) );
				exit;
			}
		}
	}

	/**
	 * Register Admin Menus.
	 *
	 * @return void
	 */
	public function register_admin_menus() {
		$capability = wpzm_required_capability();

		// Main Menu.
		add_menu_page(
			__( 'Marn Easy Migrate', 'marn-easy-migrate' ),
			__( 'Marn Easy Migrate', 'marn-easy-migrate' ),
			$capability,
			'marn-easy-migrate',
			array( $this, 'render_export_page' ),
			'dashicons-update-alt',
			80
		);

		// Submenus.
		add_submenu_page(
			'marn-easy-migrate',
			__( 'Export', 'marn-easy-migrate' ),
			__( 'Export', 'marn-easy-migrate' ),
			$capability,
			'marn-easy-migrate',
			array( $this, 'render_export_page' )
		);

		add_submenu_page(
			'marn-easy-migrate',
			__( 'Import', 'marn-easy-migrate' ),
			__( 'Import', 'marn-easy-migrate' ),
			$capability,
			'marn-easy-migrate-import',
			array( $this, 'render_import_page' )
		);

		add_submenu_page(
			'marn-easy-migrate',
			__( 'Backups', 'marn-easy-migrate' ),
			__( 'Backups', 'marn-easy-migrate' ),
			$capability,
			'marn-easy-migrate-backups',
			array( $this, 'render_backups_page' )
		);
	}

	/**
	 * Enqueue Admin Assets.
	 *
	 * @param string $hook_suffix Current page hook.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( false === strpos( $hook_suffix, 'marn-easy-migrate' ) && false === strpos( $hook_suffix, 'marn-zip-migrate' ) ) {
			return;
		}

		wp_enqueue_style(
			'wpzm-admin-css',
			WPZM_URL . 'assets/css/admin.css',
			array(),
			WPZM_VERSION
		);

		wp_enqueue_script(
			'wpzm-admin-js',
			WPZM_URL . 'assets/js/admin.js',
			array( 'jquery' ),
			WPZM_VERSION,
			true
		);

		wp_localize_script(
			'wpzm-admin-js',
			'wpzmVars',
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'backupsUrl'     => admin_url( 'admin.php?page=marn-easy-migrate-backups' ),
				'nonce'          => wp_create_nonce( 'wpzm_admin_nonce' ),
				'maxUploadBytes' => function_exists( 'wp_max_upload_size' ) ? (int) wp_max_upload_size() : 0,
				'strings'        => array(
					'exporting'          => __( 'Exporting site database and files as a ZIP package...', 'marn-easy-migrate' ),
					'exportSuccess'      => __( 'Backup file created successfully!', 'marn-easy-migrate' ),
					'uploading'          => __( 'Uploading backup file...', 'marn-easy-migrate' ),
					'uploadDonePrep'     => __( 'Upload completed 100%! Extracting archive and preparing import...', 'marn-easy-migrate' ),
					'extracting'         => __( 'Extracting ZIP file and preparing data...', 'marn-easy-migrate' ),
					'processingData'     => __( 'Processing data...', 'marn-easy-migrate' ),
					'restoringSystem'    => __( 'Restoring system...', 'marn-easy-migrate' ),
					'restoringDb'        => __( 'Importing database and performing URL search & replace...', 'marn-easy-migrate' ),
					'restoringFiles'     => __( 'Restoring wp-content files...', 'marn-easy-migrate' ),
					'importSuccess'      => __( 'Site import completed successfully!', 'marn-easy-migrate' ),
					'refreshingPage'     => __( 'Refreshing page...', 'marn-easy-migrate' ),
					'confirmRestore'     => __( 'Warning: Restoring a backup will overwrite your current site files and database. Are you sure you want to proceed?', 'marn-easy-migrate' ),
					'confirmDelete'      => __( 'Are you sure you want to delete this backup file?', 'marn-easy-migrate' ),
					'pleaseWait'         => __( 'Please wait. Do not close this window until the process is complete.', 'marn-easy-migrate' ),
					'errorOccurred'      => __( 'An error occurred while processing.', 'marn-easy-migrate' ),
					'bgExportTitle'      => __( 'Backing up in background...', 'marn-easy-migrate' ),
					'bgExportStatus'     => __( 'Web connection timed out (Cloudflare 100s), but the server is still compressing files in the background.', 'marn-easy-migrate' ),
					'bgExportSubstatus'  => __( 'Monitoring file progress... You can stay on this page or click "Go to Backups List" below at any time.', 'marn-easy-migrate' ),
					'bgExportRunning'    => __( 'Server is compressing files in the background...', 'marn-easy-migrate' ),
					'bgExportLatestSize' => __( 'Latest file size:', 'marn-easy-migrate' ),
					'bgExportLongWait'   => __( 'This operation is taking longer than expected. Please check results in the "Backups" tab.', 'marn-easy-migrate' ),
					'invalidFile'        => __( 'Please select a valid .zip file.', 'marn-easy-migrate' ),
					'titleExport'        => __( 'Export Site', 'marn-easy-migrate' ),
					'titleExportDone'    => __( 'Backup Created Successfully', 'marn-easy-migrate' ),
					'titleError'         => __( 'Error Occurred', 'marn-easy-migrate' ),
					'titleImport'        => __( 'Import Site', 'marn-easy-migrate' ),
					'titleImportDone'    => __( 'Import Completed', 'marn-easy-migrate' ),
					'titleImportFail'    => __( 'Import Failed', 'marn-easy-migrate' ),
					'titleRestore'       => __( 'Restoring Backup', 'marn-easy-migrate' ),
					'titleRestoreDone'   => __( 'Restore Completed', 'marn-easy-migrate' ),
					'titleRestoreFail'   => __( 'Restore Failed', 'marn-easy-migrate' ),
					'backupSavedServer'  => __( 'Saved as a backup file on the server.', 'marn-easy-migrate' ),
					'btnDownload'        => __( 'Download to Computer', 'marn-easy-migrate' ),
					'btnViewBackups'     => __( 'Go to Backups List', 'marn-easy-migrate' ),
					'btnClose'           => __( 'Close Window', 'marn-easy-migrate' ),
					/* translators: %s: backup storage directory path */
					'uploadFailedHint'   => sprintf( __( "File upload failed (file size exceeds server PHP limit or connection was lost).\n\nAlternative: You can manually place the .zip file in:\n%s\nand then go to the \"Backups\" tab to restore it directly without web upload.", 'marn-easy-migrate' ), wpzm_get_backup_dir() ),
				),
			)
		);
	}

	/**
	 * Render Common Brand Header & Navigation Tabs.
	 *
	 * @param string $active_tab Active tab identifier.
	 * @return void
	 */
	public function render_header( $active_tab = 'export' ) {
		$backup_count = count( WPZM_Backup_Manager::get_backups() );
		?>
		<h1 class="wp-heading-inline screen-reader-text"><?php esc_html_e( 'Marn Easy Migrate', 'marn-easy-migrate' ); ?></h1>
		<hr class="wp-header-end">

		<div class="wpzm-brand-bar">
			<div class="wpzm-brand-left">
				<div class="wpzm-brand-icon">
					<span class="dashicons dashicons-database-export"></span>
				</div>
				<div class="wpzm-brand-text">
					<div class="wpzm-brand-title-wrap">
						<span class="wpzm-brand-title"><?php esc_html_e( 'Marn Easy Migrate', 'marn-easy-migrate' ); ?></span>
						<span class="wpzm-badge-version">v<?php echo esc_html( WPZM_VERSION ); ?></span>
					</div>
					<p class="wpzm-brand-desc"><?php esc_html_e( 'Professional backup, export, and migration tool for WordPress.', 'marn-easy-migrate' ); ?></p>
				</div>
			</div>
			<div class="wpzm-brand-stats">
				<?php
				$server_soft = isset( $_SERVER['SERVER_SOFTWARE'] ) && is_scalar( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : '';
				$is_nginx    = ( false !== stripos( $server_soft, 'nginx' ) );

				if ( $is_nginx ) :
					?>
					<div class="wpzm-stat-chip" style="background:#fef3c7; color:#92400e; border:1px solid #fde68a;" title="<?php esc_attr_e( 'Nginx detected: Recommended to block direct access to the backup directory in Nginx config.', 'marn-easy-migrate' ); ?>">
						<span class="dashicons dashicons-warning" style="color:#d97706;"></span>
						<span><?php esc_html_e( 'Storage: In Uploads (Salted & Authenticated)', 'marn-easy-migrate' ); ?></span>
					</div>
				<?php else : ?>
					<div class="wpzm-stat-chip wpzm-chip-success">
						<span class="dashicons dashicons-shield-alt"></span>
						<span><?php esc_html_e( 'Storage: Protected by .htaccess', 'marn-easy-migrate' ); ?></span>
					</div>
				<?php endif; ?>
			</div>
		</div>

		<nav class="wpzm-nav-tabs">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=marn-easy-migrate' ) ); ?>" class="wpzm-nav-tab <?php echo 'export' === $active_tab ? 'is-active' : ''; ?>">
				<span class="dashicons dashicons-upload"></span>
				<span><?php esc_html_e( 'Export', 'marn-easy-migrate' ); ?></span>
			</a>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=marn-easy-migrate-import' ) ); ?>" class="wpzm-nav-tab <?php echo 'import' === $active_tab ? 'is-active' : ''; ?>">
				<span class="dashicons dashicons-download"></span>
				<span><?php esc_html_e( 'Import', 'marn-easy-migrate' ); ?></span>
			</a>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=marn-easy-migrate-backups' ) ); ?>" class="wpzm-nav-tab <?php echo 'backups' === $active_tab ? 'is-active' : ''; ?>">
				<span class="dashicons dashicons-backup"></span>
				<span><?php esc_html_e( 'Backups', 'marn-easy-migrate' ); ?></span>
				<?php if ( $backup_count > 0 ) : ?>
					<span class="wpzm-tab-badge"><?php echo esc_html( $backup_count ); ?></span>
				<?php endif; ?>
			</a>
		</nav>
		<?php
	}

	/**
	 * Render Export Page.
	 *
	 * @return void
	 */
	public function render_export_page() {
		if ( ! current_user_can( wpzm_required_capability() ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'marn-easy-migrate' ) );
		}
		?>
		<div class="wrap wpzm-wrap">
			<?php $this->render_header( 'export' ); ?>

			<div class="wpzm-card">
				<div class="wpzm-header">
					<h2>
						<span class="dashicons dashicons-upload"></span>
						<?php esc_html_e( 'Export & Backup Site', 'marn-easy-migrate' ); ?>
					</h2>
					<p class="wpzm-header-subtext"><?php esc_html_e( 'Create a .ZIP package containing database and wp-content files, safely stored on your server.', 'marn-easy-migrate' ); ?></p>
				</div>

				<div class="wpzm-body">
					<!-- Search and Replace Box -->
					<div class="wpzm-section-title">
						<span class="dashicons dashicons-search"></span>
						<div>
							<strong><?php esc_html_e( 'Search & Replace in Database', 'marn-easy-migrate' ); ?></strong>
							<span class="wpzm-section-hint"><?php esc_html_e( 'Automatically replace domains or strings (safe for serialized data)', 'marn-easy-migrate' ); ?></span>
						</div>
					</div>

					<div class="wpzm-sr-box">
						<div id="wpzm-sr-rows">
							<div class="wpzm-sr-row">
								<span class="wpzm-sr-tag wpzm-tag-search"><?php esc_html_e( 'Search', 'marn-easy-migrate' ); ?></span>
								<input type="text" class="wpzm-sr-search" placeholder="<?php esc_attr_e( 'e.g. https://old-domain.com', 'marn-easy-migrate' ); ?>" />
								<span class="wpzm-sr-tag wpzm-tag-replace"><?php esc_html_e( 'Replace with', 'marn-easy-migrate' ); ?></span>
								<input type="text" class="wpzm-sr-replace" placeholder="<?php esc_attr_e( 'e.g. https://new-domain.com', 'marn-easy-migrate' ); ?>" />
								<button type="button" class="wpzm-btn-remove-sr dashicons dashicons-no-alt" style="display:none;" title="<?php esc_attr_e( 'Delete this row', 'marn-easy-migrate' ); ?>"></button>
							</div>
						</div>
						<button type="button" id="wpzm-add-sr" class="button wpzm-btn-outline">
							<span class="dashicons dashicons-plus-alt2"></span> <?php esc_html_e( 'Add Search & Replace Row', 'marn-easy-migrate' ); ?>
						</button>
					</div>

					<!-- Advanced Options -->
					<div class="wpzm-accordion">
						<div class="wpzm-accordion-header" id="wpzm-toggle-advanced">
							<div class="wpzm-accordion-header-left">
								<span class="dashicons dashicons-admin-generic"></span>
								<div>
									<strong><?php esc_html_e( 'Advanced Options', 'marn-easy-migrate' ); ?></strong>
									<span class="wpzm-accordion-sub"><?php esc_html_e( 'Exclude specific data to reduce backup file size', 'marn-easy-migrate' ); ?></span>
								</div>
							</div>
							<span class="dashicons dashicons-arrow-down-alt2 wpzm-accordion-arrow"></span>
						</div>
						<div class="wpzm-accordion-content" id="wpzm-advanced-content" style="display:none;">
							<div class="wpzm-options-grid">
								<label class="wpzm-checkbox-card">
									<input type="checkbox" id="wpzm_exclude_spam" value="1" checked />
									<div class="wpzm-checkbox-info">
										<strong><?php esc_html_e( 'Do not export spam comments', 'marn-easy-migrate' ); ?></strong>
										<span><?php esc_html_e( 'Exclude spam and trashed comments in comments table', 'marn-easy-migrate' ); ?></span>
									</div>
								</label>
								<label class="wpzm-checkbox-card">
									<input type="checkbox" id="wpzm_exclude_revisions" value="1" />
									<div class="wpzm-checkbox-info">
										<strong><?php esc_html_e( 'Do not export post revisions', 'marn-easy-migrate' ); ?></strong>
										<span><?php esc_html_e( 'Exclude older post revisions to significantly reduce database size', 'marn-easy-migrate' ); ?></span>
									</div>
								</label>
								<label class="wpzm-checkbox-card">
									<input type="checkbox" id="wpzm_exclude_media" value="1" />
									<div class="wpzm-checkbox-info">
										<strong><?php esc_html_e( 'Do not export media files (Uploads / Media Library)', 'marn-easy-migrate' ); ?></strong>
										<span><?php esc_html_e( 'Exclude images and videos to drastically decrease backup size (Page Builder CSS and fonts are still preserved)', 'marn-easy-migrate' ); ?></span>
									</div>
								</label>
								<label class="wpzm-checkbox-card">
									<input type="checkbox" id="wpzm_exclude_themes" value="1" />
									<div class="wpzm-checkbox-info">
										<strong><?php esc_html_e( 'Do not export themes', 'marn-easy-migrate' ); ?></strong>
										<span><?php esc_html_e( 'Exclude themes directory inside wp-content', 'marn-easy-migrate' ); ?></span>
									</div>
								</label>
								<label class="wpzm-checkbox-card">
									<input type="checkbox" id="wpzm_exclude_plugins" value="1" />
									<div class="wpzm-checkbox-info">
										<strong><?php esc_html_e( 'Do not export plugins', 'marn-easy-migrate' ); ?></strong>
										<span><?php esc_html_e( 'Exclude plugins directory inside wp-content', 'marn-easy-migrate' ); ?></span>
									</div>
								</label>
							</div>
						</div>
					</div>

					<!-- Export Action Hero Area -->
					<div class="wpzm-export-hero-card">
						<div class="wpzm-hero-content">
							<div class="wpzm-hero-icon-box">
								<span class="dashicons dashicons-media-archive"></span>
							</div>
							<div class="wpzm-hero-text">
								<h3><?php esc_html_e( 'Create Full Website Backup (.ZIP Package)', 'marn-easy-migrate' ); ?></h3>
								<p><?php esc_html_e( 'Backup MySQL database and all wp-content files safely on the server. Ready for download or restoration at any time.', 'marn-easy-migrate' ); ?></p>
							</div>
						</div>
						<div class="wpzm-hero-action">
							<button type="button" id="wpzm-btn-export-file" class="wpzm-btn-hero">
								<span class="dashicons dashicons-cloud-saved"></span>
								<span><?php esc_html_e( 'Create Backup Now', 'marn-easy-migrate' ); ?></span>
							</button>
						</div>
						<div class="wpzm-hero-note">
							<span class="dashicons dashicons-yes-alt"></span>
							<span><?php esc_html_e( 'Files are stored automatically in the server Backups list without immediate local download.', 'marn-easy-migrate' ); ?></span>
						</div>
					</div>
				</div>
			</div>
		</div>

		<?php $this->render_modal(); ?>
		<?php
	}

	/**
	 * Render Import Page.
	 *
	 * @return void
	 */
	public function render_import_page() {
		if ( ! current_user_can( wpzm_required_capability() ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'marn-easy-migrate' ) );
		}
		?>
		<div class="wrap wpzm-wrap">
			<?php $this->render_header( 'import' ); ?>

			<div class="wpzm-card">
				<div class="wpzm-header">
					<h2>
						<span class="dashicons dashicons-download"></span>
						<?php esc_html_e( 'Import & Restore Site', 'marn-easy-migrate' ); ?>
					</h2>
					<p class="wpzm-header-subtext"><?php esc_html_e( 'Upload a .ZIP backup file to restore database and wp-content with automatic domain update.', 'marn-easy-migrate' ); ?></p>
				</div>

				<div class="wpzm-body">
					<!-- Warning banner -->
					<div class="wpzm-alert-card wpzm-alert-warning">
						<span class="dashicons dashicons-warning"></span>
						<div>
							<strong><?php esc_html_e( 'Important notice before importing:', 'marn-easy-migrate' ); ?></strong>
							<span><?php esc_html_e( 'Restoring will overwrite your existing database and website files. If you wish to preserve the current site, create a backup first in the "Export" tab.', 'marn-easy-migrate' ); ?></span>
						</div>
					</div>

					<!-- Drag and drop zone -->
					<div class="wpzm-dropzone" id="wpzm-dropzone">
						<input type="file" id="wpzm-file-input" accept=".zip" style="display:none;" />
						<div class="wpzm-dropzone-icon">
							<span class="dashicons dashicons-cloud-upload"></span>
						</div>
						<h3 class="wpzm-dropzone-title">
							<?php esc_html_e( 'Drag and drop your backup file (.ZIP) here', 'marn-easy-migrate' ); ?>
						</h3>
						<p class="wpzm-dropzone-subtitle"><?php esc_html_e( 'or click the button below to choose a file from your computer', 'marn-easy-migrate' ); ?></p>
						<button type="button" class="wpzm-btn-import-from" id="wpzm-btn-browse-file">
							<span class="dashicons dashicons-media-archive"></span>
							<span><?php esc_html_e( 'Select .ZIP File from Computer', 'marn-easy-migrate' ); ?></span>
						</button>
					</div>

					<div class="wpzm-host-limit-notice" style="margin-top: 16px; color: #50575e; font-size: 13px; line-height: 1.7;">
						<p style="margin: 0 0 6px 0;">
							<?php
							printf(
								/* translators: 1: maximum upload file size, 2: Unlimited Extension link */
								esc_html__( 'Your host restricts uploads to %1$s. Our %2$s bypasses this!', 'marn-easy-migrate' ),
								'<strong>' . esc_html( size_format( wp_max_upload_size() ) ) . '</strong>',
								'<a href="https://marn-easy-migrate.marnstudio.click/" target="_blank" rel="noopener noreferrer" style="color: #2271b1; text-decoration: underline;">' . esc_html__( 'Unlimited Extension', 'marn-easy-migrate' ) . '</a>'
							);
							?>
						</p>
						<p style="margin: 0;">
							<?php
							printf(
								/* translators: %s: guide link */
								esc_html__( 'If you prefer a manual fix, follow our step-by-step guide on %s.', 'marn-easy-migrate' ),
								'<a href="https://wordpress.org/documentation/article/common-wordpress-errors/#upload-file-exceeds-the-upload-max-filesize-directive-in-php-ini" target="_blank" rel="noopener noreferrer" style="color: #2271b1; text-decoration: underline;">' . esc_html__( 'raising your upload limit', 'marn-easy-migrate' ) . '</a>'
							);
							?>
						</p>
					</div>
				</div>
			</div>
		</div>

		<?php $this->render_modal(); ?>
		<?php
	}

	/**
	 * Render Backups Page.
	 *
	 * @return void
	 */
	public function render_backups_page() {
		if ( ! current_user_can( wpzm_required_capability() ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'marn-easy-migrate' ) );
		}

		$backups = WPZM_Backup_Manager::get_backups();
		?>
		<div class="wrap wpzm-wrap">
			<?php $this->render_header( 'backups' ); ?>

			<div class="wpzm-card">
				<div class="wpzm-header wpzm-header-flex">
					<div>
						<h2>
							<span class="dashicons dashicons-backup"></span>
							<?php esc_html_e( 'Server Backup Files', 'marn-easy-migrate' ); ?>
							<span class="wpzm-count-badge"><?php echo esc_html( count( $backups ) ); ?></span>
						</h2>
						<p class="wpzm-header-subtext"><?php esc_html_e( 'All backup files stored on your hosting server. You can download, restore, or delete them anytime.', 'marn-easy-migrate' ); ?></p>
					</div>
					<button type="button" id="wpzm-create-backup-btn" class="button wpzm-btn-primary">
						<span class="dashicons dashicons-plus-alt2"></span> <?php esc_html_e( 'Create New Backup', 'marn-easy-migrate' ); ?>
					</button>
				</div>

				<div class="wpzm-body wpzm-body-table">
					<table class="wp-list-table widefat fixed striped wpzm-backup-table">
						<thead>
							<tr>
								<th class="manage-column"><?php esc_html_e( 'Backup File (.ZIP)', 'marn-easy-migrate' ); ?></th>
								<th class="manage-column" style="width: 170px;"><?php esc_html_e( 'Date Created', 'marn-easy-migrate' ); ?></th>
								<th class="manage-column" style="width: 120px;"><?php esc_html_e( 'Size', 'marn-easy-migrate' ); ?></th>
								<th class="manage-column" style="width: 160px; text-align: right;"><?php esc_html_e( 'Actions', 'marn-easy-migrate' ); ?></th>
							</tr>
						</thead>
						<tbody id="wpzm-backups-tbody">
							<?php if ( empty( $backups ) ) : ?>
								<tr class="no-items">
									<td colspan="4" class="wpzm-empty-cell">
										<div class="wpzm-empty-state">
											<div class="wpzm-empty-icon">
												<span class="dashicons dashicons-backup"></span>
											</div>
											<h4><?php esc_html_e( 'No backup files found yet', 'marn-easy-migrate' ); ?></h4>
											<p><?php esc_html_e( 'Click the button below to create your website\'s first backup.', 'marn-easy-migrate' ); ?></p>
											<button type="button" class="button wpzm-btn-primary wpzm-create-first-backup-btn">
												<span class="dashicons dashicons-plus-alt2"></span> <?php esc_html_e( 'Create First Backup', 'marn-easy-migrate' ); ?>
											</button>
										</div>
									</td>
								</tr>
							<?php else : ?>
								<?php foreach ( $backups as $b ) : ?>
									<tr data-file="<?php echo esc_attr( $b['filename'] ); ?>">
										<td class="wpzm-col-name">
											<div class="wpzm-file-badge">
												<span class="dashicons dashicons-media-archive"></span>
											</div>
											<div class="wpzm-file-info">
												<strong class="wpzm-filename-text"><?php echo esc_html( $b['filename'] ); ?></strong>
												<span class="wpzm-badge-pill">ZIP Archive</span>
												<?php if ( ! empty( $b['filepath'] ) ) : ?>
													<span class="wpzm-file-path" title="<?php echo esc_attr( $b['filepath'] ); ?>" style="display:block; font-size:11px; color:#6b7280; font-family:monospace; margin-top:2px;">
														<span class="dashicons dashicons-admin-generic" style="font-size:12px; width:12px; height:12px; vertical-align:middle;"></span>
														<?php echo esc_html( $b['filepath'] ); ?>
													</span>
												<?php endif; ?>
											</div>
										</td>
										<td>
											<span class="wpzm-date-text">
												<span class="dashicons dashicons-clock"></span>
												<?php echo esc_html( $b['date_formatted'] ); ?>
											</span>
										</td>
										<td>
											<span class="wpzm-size-badge"><?php echo esc_html( $b['filesize'] ); ?></span>
										</td>
										<td style="text-align: right;">
											<div class="wpzm-action-buttons">
												<a href="<?php echo esc_url( $b['download_url'] ); ?>" class="button button-small wpzm-action-btn wpzm-btn-download" title="<?php esc_attr_e( 'Download to Computer', 'marn-easy-migrate' ); ?>" download="<?php echo esc_attr( $b['filename'] ); ?>">
													<span class="dashicons dashicons-download"></span>
												</a>
												<button type="button" class="button button-small wpzm-action-btn wpzm-btn-restore" data-file="<?php echo esc_attr( $b['filename'] ); ?>" title="<?php esc_attr_e( 'Restore Site', 'marn-easy-migrate' ); ?>">
													<span class="dashicons dashicons-image-rotate"></span>
												</button>
												<button type="button" class="button button-small wpzm-action-btn wpzm-btn-delete" data-file="<?php echo esc_attr( $b['filename'] ); ?>" title="<?php esc_attr_e( 'Delete this file', 'marn-easy-migrate' ); ?>">
													<span class="dashicons dashicons-trash"></span>
												</button>
											</div>
										</td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</div>
			</div>
		</div>

		<?php $this->render_modal(); ?>
		<?php
	}

	/**
	 * Common Progress / Status / Success Modal.
	 *
	 * @return void
	 */
	private function render_modal() {
		?>
		<div id="wpzm-modal" class="wpzm-modal-backdrop" style="display:none;">
			<div class="wpzm-modal-dialog">
				<div class="wpzm-modal-header">
					<h3 id="wpzm-modal-title"><?php esc_html_e( 'In Progress...', 'marn-easy-migrate' ); ?></h3>
				</div>
				<div class="wpzm-modal-body">
					<!-- Progress Mode -->
					<div id="wpzm-modal-progress-section">
						<div class="wpzm-progress-bar-container" id="wpzm-progress-bar-container">
							<div id="wpzm-progress-bar" class="wpzm-progress-bar" style="width: 0%;"></div>
						</div>
						<p id="wpzm-modal-status" class="wpzm-modal-status"><?php esc_html_e( 'Processing...', 'marn-easy-migrate' ); ?></p>
						<p id="wpzm-modal-substatus" class="wpzm-modal-substatus"><?php esc_html_e( 'Please do not close this window until the process completes.', 'marn-easy-migrate' ); ?></p>
					</div>

					<!-- Success Box for Server-Stored Export -->
					<div id="wpzm-modal-success-box" class="wpzm-success-box" style="display:none;">
						<div class="wpzm-success-icon-wrap">
							<span class="dashicons dashicons-yes-alt"></span>
						</div>
						<h4 id="wpzm-success-heading" class="wpzm-success-title"><?php esc_html_e( 'Backup created successfully!', 'marn-easy-migrate' ); ?></h4>
						<p class="wpzm-success-subtitle"><?php esc_html_e( 'File has been saved to server backups (no auto download).', 'marn-easy-migrate' ); ?></p>

						<div class="wpzm-success-details">
							<div class="wpzm-detail-row">
								<span class="wpzm-detail-label"><?php esc_html_e( 'File Name:', 'marn-easy-migrate' ); ?></span>
								<strong id="wpzm-success-filename" class="wpzm-detail-val">...</strong>
							</div>
							<div class="wpzm-detail-row">
								<span class="wpzm-detail-label"><?php esc_html_e( 'Size:', 'marn-easy-migrate' ); ?></span>
								<span id="wpzm-success-filesize" class="wpzm-size-badge">...</span>
							</div>
							<div class="wpzm-detail-row">
								<span class="wpzm-detail-label"><?php esc_html_e( 'Status:', 'marn-easy-migrate' ); ?></span>
								<span class="wpzm-badge-stored">
									<span class="dashicons dashicons-yes"></span>
									<?php esc_html_e( 'Saved in Server Backups', 'marn-easy-migrate' ); ?>
								</span>
							</div>
						</div>
					</div>

					<!-- Success Box for Restore / Import -->
					<div id="wpzm-modal-restore-success-box" class="wpzm-success-box" style="display:none;">
						<div class="wpzm-success-icon-wrap" style="background:#ecfdf5; border-color:#6ee7b7; color:#059669;">
							<span class="dashicons dashicons-yes-alt"></span>
						</div>
						<h4 id="wpzm-restore-success-heading" class="wpzm-success-title"><?php esc_html_e( 'Data restored successfully!', 'marn-easy-migrate' ); ?></h4>
						<p id="wpzm-restore-success-subtitle" class="wpzm-success-subtitle" style="margin-bottom:18px;">
							<?php esc_html_e( 'Your website files and database have been restored 100% successfully.', 'marn-easy-migrate' ); ?>
						</p>

						<div class="wpzm-alert-card wpzm-alert-tip" style="text-align:left; margin-bottom:10px; padding:12px 14px; font-size:12.5px;">
							<span class="dashicons dashicons-info" style="font-size:18px; width:18px; height:18px;"></span>
							<div>
								<strong><?php esc_html_e( 'Recommendations after restore:', 'marn-easy-migrate' ); ?></strong>
								<span><?php esc_html_e( 'URLs updated and caches cleared. If prompted to log in again, please use the administrator username and password from the original source site.', 'marn-easy-migrate' ); ?></span>
							</div>
						</div>
					</div>

					<!-- Host Upload Limit Notice Modal -->
					<div id="wpzm-modal-limit-section" style="display:none; text-align:center; padding: 15px 12px 10px;">
						<div style="margin: 0 auto 16px; width: 48px; height: 48px; border-radius: 50%; border: 3px solid #ef4444; color: #ef4444; font-size: 28px; font-weight: 700; display: flex; align-items: center; justify-content: center; line-height: 1; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;">
							!
						</div>
						<div id="wpzm-modal-limit-body" style="font-size: 13.5px; line-height: 1.8; color: #334155; text-align: left; margin-bottom: 24px;">
							<?php
							$guide_url = 'https://wordpress.org/documentation/article/common-wordpress-errors/#upload-file-exceeds-the-upload-max-filesize-directive-in-php-ini';
							printf(
								/* translators: %s: maximum upload file size */
								esc_html__( 'Your file is larger than %s, the maximum upload size defined by your host.', 'marn-easy-migrate' ),
								esc_html( size_format( wp_max_upload_size() ) )
							);
							echo '<br>';
							printf(
								/* translators: %s: Unlimited Extension link */
								esc_html__( '%s can bypass this maximum!', 'marn-easy-migrate' ),
								'<a href="https://marn-easy-migrate.marnstudio.click/" target="_blank" rel="noopener noreferrer" style="color:#2563eb;text-decoration:underline;">' . esc_html__( 'Unlimited Extension', 'marn-easy-migrate' ) . '</a>'
							);
							echo '<br>';
							printf(
								/* translators: %s: guide link */
								esc_html__( 'If you prefer a manual fix, follow our step-by-step guide on %s.', 'marn-easy-migrate' ),
								'<a href="' . esc_url( $guide_url ) . '" target="_blank" rel="noopener noreferrer" style="color:#2563eb;text-decoration:underline;">' . esc_html__( 'raising your upload limit', 'marn-easy-migrate' ) . '</a>'
							);
							?>
						</div>
						<div style="text-align: center;">
							<button type="button" class="button wpzm-btn-modal-close wpzm-btn-modal-alert-close">
								<?php esc_html_e( 'Close', 'marn-easy-migrate' ); ?>
							</button>
						</div>
					</div>
				</div>

				<div class="wpzm-modal-footer" id="wpzm-modal-footer" style="display:none;">
					<a href="#" id="wpzm-modal-download-btn" class="button wpzm-btn-modal-download" style="display:none;" download>
						<span class="dashicons dashicons-download"></span>
						<span><?php esc_html_e( 'Download to Computer', 'marn-easy-migrate' ); ?></span>
					</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=marn-easy-migrate-backups' ) ); ?>" id="wpzm-modal-backups-btn" class="button wpzm-btn-modal-secondary" style="display:none;">
						<span class="dashicons dashicons-backup"></span>
						<span><?php esc_html_e( 'Go to Backups List', 'marn-easy-migrate' ); ?></span>
					</a>
					<button type="button" id="wpzm-modal-reload-btn" class="button wpzm-btn-primary" style="display:none; font-weight:700; padding:6px 18px;">
						<span class="dashicons dashicons-update"></span>
						<span><?php esc_html_e( 'Done / Refresh Page to Apply', 'marn-easy-migrate' ); ?></span>
					</button>
					<button type="button" id="wpzm-modal-close-btn" class="button wpzm-btn-modal-close">
						<?php esc_html_e( 'Close Window', 'marn-easy-migrate' ); ?>
					</button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * AJAX handler for site export.
	 *
	 * @return void
	 */
	public function ajax_export() {
		check_ajax_referer( 'wpzm_admin_nonce', 'nonce' );

		if ( ! current_user_can( wpzm_required_capability() ) ) {
			self::send_clean_json( false, array( 'message' => __( 'Permission denied.', 'marn-easy-migrate' ) ) );
		}

		$search_replace = array();
		if ( isset( $_POST['search_replace'] ) && is_array( $_POST['search_replace'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each scalar field is checked with wp_check_invalid_utf8() inside the loop to preserve valid search/replace strings.
			$raw_pairs = wp_unslash( $_POST['search_replace'] );
			foreach ( $raw_pairs as $row ) {
				if ( is_array( $row ) && isset( $row['search'], $row['replace'] ) && is_scalar( $row['search'] ) && is_scalar( $row['replace'] ) ) {
					$search_replace[] = array(
						'search'  => wp_check_invalid_utf8( (string) $row['search'] ),
						'replace' => wp_check_invalid_utf8( (string) $row['replace'] ),
					);
				}
			}
		}

		$options = array(
			'search_replace'         => $search_replace,
			'exclude_spam_comments'  => ! empty( $_POST['exclude_spam'] ),
			'exclude_post_revisions' => ! empty( $_POST['exclude_revisions'] ),
			'exclude_media'          => ! empty( $_POST['exclude_media'] ),
			'exclude_themes'         => ! empty( $_POST['exclude_themes'] ),
			'exclude_plugins'        => ! empty( $_POST['exclude_plugins'] ),
		);

		$exporter = new WPZM_Exporter();
		$result   = $exporter->export( $options );

		if ( ! empty( $result['success'] ) ) {
			self::send_clean_json( true, $result );
		} else {
			self::send_clean_json( false, $result );
		}
	}

	/**
	 * AJAX handler to check if a background export is actively running or recently completed.
	 *
	 * @return void
	 */
	public function ajax_check_export_status() {
		check_ajax_referer( 'wpzm_admin_nonce', 'nonce' );

		if ( ! current_user_can( wpzm_required_capability() ) ) {
			self::send_clean_json( false, array( 'message' => __( 'Permission denied.', 'marn-easy-migrate' ) ) );
		}

		$backup_dir = wpzm_get_backup_dir();
		if ( ! is_dir( $backup_dir ) ) {
			self::send_clean_json( true, array( 'status' => 'idle' ) );
		}

		$files = @scandir( $backup_dir );
		if ( false === $files ) {
			self::send_clean_json( true, array( 'status' => 'idle' ) );
		}

		$has_active_tmp  = false;
		$tmp_size        = 0;
		$latest_zip      = null;
		$latest_mtime    = 0;
		$locked_filename = null;
		$has_active_lock = false;

		$lock_data = get_option( 'wpzm_export_active' );
		if ( is_array( $lock_data ) && ! empty( $lock_data['started_at'] ) && ( ( time() - (int) $lock_data['started_at'] ) < 1800 ) ) {
			$has_active_lock = true;
			if ( ! empty( $lock_data['filename'] ) && is_string( $lock_data['filename'] ) ) {
				$locked_filename = sanitize_file_name( $lock_data['filename'] );
			}
		}

		foreach ( $files as $f ) {
			if ( '.' === $f || '..' === $f ) {
				continue;
			}
			$path = $backup_dir . '/' . $f;
			if ( ! is_file( $path ) ) {
				continue;
			}

			$f_lower = strtolower( $f );
			if ( 0 === strpos( $f_lower, 'pclzip-' ) || str_ends_with( $f_lower, '.tmp' ) ) {
				$mtime = filemtime( $path );
				if ( ( time() - $mtime ) < 300 ) {
					$has_active_tmp = true;
					$tmp_size      += (int) filesize( $path );
				}
			}

			if ( str_ends_with( $f_lower, '.zip' ) ) {
				$mtime = filemtime( $path );
				if ( $mtime > $latest_mtime ) {
					$latest_mtime = $mtime;
					$latest_zip   = $f;
				}
			}
		}

		$has_export_dir = false;
		foreach ( $files as $f ) {
			if ( 0 === strpos( $f, 'tmp_export_' ) ) {
				$path = $backup_dir . '/' . $f;
				if ( is_dir( $path ) && ( ( time() - filemtime( $path ) ) < 600 ) ) {
					$has_export_dir = true;
					break;
				}
			}
		}

		if ( $has_active_lock || $has_active_tmp || $has_export_dir ) {
			$target_zip = ( $locked_filename && file_exists( $backup_dir . '/' . $locked_filename ) ) ? $locked_filename : $latest_zip;
			$zip_size   = 0;
			if ( $target_zip && file_exists( $backup_dir . '/' . $target_zip ) ) {
				clearstatcache( true, $backup_dir . '/' . $target_zip );
				$zip_size = (int) filesize( $backup_dir . '/' . $target_zip );
			}
			$total_current = max( $tmp_size, $zip_size );

			self::send_clean_json(
				true,
				array(
					'status'       => 'running',
					'filename'     => $target_zip,
					'filesize'     => size_format( $total_current, 2 ),
					'filesize_raw' => $total_current,
				)
			);
		}

		if ( $latest_zip && ( ( time() - $latest_mtime ) < 900 ) ) {
			clearstatcache( true, $backup_dir . '/' . $latest_zip );
			$filesize = (int) filesize( $backup_dir . '/' . $latest_zip );
			self::send_clean_json(
				true,
				array(
					'status'       => 'done',
					'filename'     => $latest_zip,
					'filesize'     => size_format( $filesize, 2 ),
					'filesize_raw' => $filesize,
					'download_url' => WPZM_Backup_Manager::get_backup_url( $latest_zip ),
				)
			);
		}

		self::send_clean_json( true, array( 'status' => 'idle' ) );
	}

	/**
	 * AJAX handler for uploading and importing a ZIP backup.
	 *
	 * @return void
	 */
	public function ajax_upload_import() {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}

		check_ajax_referer( 'wpzm_admin_nonce', 'nonce' );

		if ( ! current_user_can( wpzm_required_capability() ) ) {
			self::send_clean_json( false, array( 'message' => __( 'Permission denied.', 'marn-easy-migrate' ) ) );
		}

		if ( ! wpzm_can_import() ) {
			self::send_clean_json( false, array( 'message' => __( 'Import is disabled because DISALLOW_FILE_MODS is enabled on this site.', 'marn-easy-migrate' ) ) );
		}

		if ( empty( $_FILES['backup_file'] ) || ! is_array( $_FILES['backup_file'] ) || empty( $_FILES['backup_file']['tmp_name'] ) || ! isset( $_FILES['backup_file']['name'] ) || ! is_scalar( $_FILES['backup_file']['name'] ) ) {
			self::send_clean_json( false, array( 'message' => __( 'No file was uploaded.', 'marn-easy-migrate' ) ) );
		}

		$file = $_FILES['backup_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( ! empty( $file['error'] ) ) {
			self::send_clean_json( false, array( 'message' => __( 'File upload error occurred.', 'marn-easy-migrate' ) ) );
		}

		$filename = sanitize_file_name( wp_unslash( (string) $file['name'] ) );
		if ( ! str_ends_with( strtolower( $filename ), '.zip' ) ) {
			self::send_clean_json( false, array( 'message' => __( 'Only standard .ZIP backup archives are accepted.', 'marn-easy-migrate' ) ) );
		}

		// Verify ZIP signature ("PK\x03\x04") instead of trusting the extension.
		$magic = '';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fh = @fopen( $file['tmp_name'], 'rb' );
		if ( $fh ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$magic = fread( $fh, 4 );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fh );
		}
		if ( "PK\x03\x04" !== $magic ) {
			self::send_clean_json( false, array( 'message' => __( 'Only standard .ZIP backup archives are accepted.', 'marn-easy-migrate' ) ) );
		}

		// Pre-flight check: verify this ZIP contains WordPress backup contents (database.sql or package.json).
		$is_valid_backup = false;
		if ( class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();
			if ( true === $zip->open( $file['tmp_name'] ) ) {
				if ( false !== $zip->locateName( 'database.sql' ) || false !== $zip->locateName( 'package.json' ) ) {
					$is_valid_backup = true;
				}
				$zip->close();
			}
		} elseif ( class_exists( 'WPZM_Zip_Reader' ) ) {
			$reader = new WPZM_Zip_Reader( $file['tmp_name'] );
			if ( $reader->open() ) {
				$entries = $reader->get_entries();
				if ( isset( $entries['database.sql'] ) || isset( $entries['package.json'] ) ) {
					$is_valid_backup = true;
				}
				$reader->close();
			}
		} else {
			$is_valid_backup = true;
		}

		if ( ! $is_valid_backup ) {
			self::send_clean_json(
				false,
				array(
					'message' => __( "Selected file is not a valid website backup (database.sql or package.json not found inside the .zip).\n\nIf you want to install or update a plugin, please go to Plugins -> Add New in WordPress admin.", 'marn-easy-migrate' ),
				)
			);
		}

		// Move to backups folder under an unguessable name.
		$backup_dir = wpzm_get_backup_dir();
		$filename   = substr( $filename, 0, -4 ) . '-' . strtolower( wp_generate_password( 12, false ) ) . '.zip';
		$target     = trailingslashit( $backup_dir ) . $filename;

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;
		$moved = false;
		if ( $wp_filesystem ) {
			$moved = $wp_filesystem->move( $file['tmp_name'], $target, true );
		}
		if ( ! $moved ) {
			if ( @copy( $file['tmp_name'], $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
				wp_delete_file( $file['tmp_name'] );
				$moved = true;
			}
		}

		if ( ! $moved ) {
			self::send_clean_json( false, array( 'message' => __( 'Failed to save uploaded backup file.', 'marn-easy-migrate' ) ) );
		}

		// Execute import.
		WPZM_Importer::clear_progress();
		$importer = new WPZM_Importer();
		$res      = $importer->import( $target );

		if ( ! empty( $res['success'] ) ) {
			self::send_clean_json( true, $res );
		} else {
			self::send_clean_json( false, $res );
		}
	}

	/**
	 * AJAX handler for restoring an existing backup file.
	 *
	 * @return void
	 */
	public function ajax_restore_backup() {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}

		check_ajax_referer( 'wpzm_admin_nonce', 'nonce' );

		if ( ! current_user_can( wpzm_required_capability() ) ) {
			self::send_clean_json( false, array( 'message' => __( 'Permission denied.', 'marn-easy-migrate' ) ) );
		}

		if ( ! wpzm_can_import() ) {
			self::send_clean_json( false, array( 'message' => __( 'Import is disabled because DISALLOW_FILE_MODS is enabled on this site.', 'marn-easy-migrate' ) ) );
		}

		$filename = ( isset( $_POST['file'] ) && is_scalar( $_POST['file'] ) ) ? sanitize_file_name( wp_unslash( $_POST['file'] ) ) : '';
		if ( empty( $filename ) || ! str_ends_with( strtolower( $filename ), '.zip' ) ) {
			self::send_clean_json( false, array( 'message' => __( 'Invalid backup filename.', 'marn-easy-migrate' ) ) );
		}

		$backup_dir      = wpzm_get_backup_dir();
		$target          = trailingslashit( $backup_dir ) . $filename;
		$real_backup_dir = realpath( $backup_dir );
		$real_target     = realpath( $target );

		if (
			! $real_backup_dir ||
			! $real_target ||
			0 !== strpos( wp_normalize_path( $real_target ), trailingslashit( wp_normalize_path( $real_backup_dir ) ) ) ||
			! is_file( $real_target ) ||
			is_link( $target )
		) {
			self::send_clean_json( false, array( 'message' => __( 'Backup file does not exist.', 'marn-easy-migrate' ) ) );
		}

		// Verify ZIP signature ("PK\x03\x04").
		$magic = '';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fh = @fopen( $real_target, 'rb' );
		if ( $fh ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$magic = fread( $fh, 4 );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fh );
		}
		if ( "PK\x03\x04" !== $magic ) {
			self::send_clean_json( false, array( 'message' => __( 'Only standard .ZIP backup archives are accepted.', 'marn-easy-migrate' ) ) );
		}

		// Pre-flight check: verify this ZIP contains WordPress backup contents (database.sql or package.json).
		$is_valid_backup = false;
		if ( class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();
			if ( true === $zip->open( $real_target ) ) {
				if ( false !== $zip->locateName( 'database.sql' ) || false !== $zip->locateName( 'package.json' ) ) {
					$is_valid_backup = true;
				}
				$zip->close();
			}
		} elseif ( class_exists( 'WPZM_Zip_Reader' ) ) {
			$reader = new WPZM_Zip_Reader( $real_target );
			if ( $reader->open() ) {
				$entries = $reader->get_entries();
				if ( isset( $entries['database.sql'] ) || isset( $entries['package.json'] ) ) {
					$is_valid_backup = true;
				}
				$reader->close();
			}
		} else {
			$is_valid_backup = true;
		}

		if ( ! $is_valid_backup ) {
			self::send_clean_json(
				false,
				array(
					'message' => __( "Selected file is not a valid website backup (database.sql or package.json not found inside the .zip).\n\nIf you want to install or update a plugin, please go to Plugins -> Add New in WordPress admin.", 'marn-easy-migrate' ),
				)
			);
		}

		WPZM_Importer::clear_progress();
		$importer = new WPZM_Importer();
		$res      = $importer->import( $real_target );

		if ( ! empty( $res['success'] ) ) {
			self::send_clean_json( true, $res );
		} else {
			self::send_clean_json( false, $res );
		}
	}

	/**
	 * AJAX handler to delete a backup file.
	 *
	 * @return void
	 */
	public function ajax_delete_backup() {
		check_ajax_referer( 'wpzm_admin_nonce', 'nonce' );

		if ( ! current_user_can( wpzm_required_capability() ) ) {
			self::send_clean_json( false, array( 'message' => __( 'Permission denied.', 'marn-easy-migrate' ) ) );
		}

		$filename = ( isset( $_POST['file'] ) && is_scalar( $_POST['file'] ) ) ? sanitize_file_name( wp_unslash( $_POST['file'] ) ) : '';
		if ( empty( $filename ) ) {
			self::send_clean_json( false, array( 'message' => __( 'Invalid file name.', 'marn-easy-migrate' ) ) );
		}

		$deleted = WPZM_Backup_Manager::delete_backup( $filename );
		if ( $deleted ) {
			self::send_clean_json( true, array( 'message' => __( 'Backup deleted successfully.', 'marn-easy-migrate' ) ) );
		} else {
			self::send_clean_json( false, array( 'message' => __( 'Could not delete backup file.', 'marn-easy-migrate' ) ) );
		}
	}

	/**
	 * AJAX handler to fetch current list of backups.
	 *
	 * @return void
	 */
	public function ajax_get_backups() {
		check_ajax_referer( 'wpzm_admin_nonce', 'nonce' );

		if ( ! current_user_can( wpzm_required_capability() ) ) {
			self::send_clean_json( false, array( 'message' => __( 'Permission denied.', 'marn-easy-migrate' ) ) );
		}

		$backups = WPZM_Backup_Manager::get_backups();
		self::send_clean_json( true, array( 'backups' => $backups ) );
	}

	/**
	 * Handle streaming download for a backup.
	 *
	 * @return void
	 */
	public function handle_download_backup() {
		if ( ! current_user_can( wpzm_required_capability() ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'marn-easy-migrate' ) );
		}

		$filename = ( isset( $_GET['file'] ) && is_scalar( $_GET['file'] ) ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
		check_admin_referer( 'wpzm_download_' . $filename );

		WPZM_Backup_Manager::stream_download( $filename );
	}

	/**
	 * AJAX handler for polling live import progress.
	 *
	 * @return void
	 */
	public function ajax_import_progress() {
		check_ajax_referer( 'wpzm_admin_nonce', 'nonce' );

		if ( ! current_user_can( wpzm_required_capability() ) ) {
			self::send_clean_json( false, array( 'message' => __( 'Permission denied.', 'marn-easy-migrate' ) ) );
		}

		$progress = WPZM_Importer::get_progress();
		self::send_clean_json( true, $progress );
	}
}
