<?php
/**
 * Admin interface and AJAX handlers for Marn Easy Migrate.
 *
 * @package Marn_Easy_Migrate
 */

defined('ABSPATH') || exit;

/**
 * Class WPZM_Admin
 */
class WPZM_Admin
{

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
	public static function get_instance()
	{
		if (null === self::$instance) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct()
	{
		add_action('admin_menu', array($this, 'register_admin_menus'));
		add_action('network_admin_menu', array($this, 'register_admin_menus'));
		add_action('admin_init', array($this, 'handle_legacy_redirects'));
		add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));

		// AJAX Endpoints.
		add_action('wp_ajax_wpzm_export', array($this, 'ajax_export'));
		add_action('wp_ajax_wpzm_upload_remote', array($this, 'ajax_upload_remote'));
		add_action('wp_ajax_wpzm_upload_import', array($this, 'ajax_upload_import'));
		add_action('wp_ajax_wpzm_restore_backup', array($this, 'ajax_restore_backup'));
		add_action('wp_ajax_wpzm_delete_backup', array($this, 'ajax_delete_backup'));
		add_action('wp_ajax_wpzm_get_backups', array($this, 'ajax_get_backups'));
		add_action('wp_ajax_wpzm_download_backup', array($this, 'handle_download_backup'));
		add_action('wp_ajax_wpzm_import_progress', array($this, 'ajax_import_progress'));
		add_action('wp_ajax_wpzm_check_export_status', array($this, 'ajax_check_export_status'));
		add_action('wp_ajax_wpzm_save_storage', array($this, 'ajax_save_storage'));
		add_action('wp_ajax_wpzm_test_storage', array($this, 'ajax_test_storage'));
		add_action('wp_ajax_wpzm_storage_list_files', array($this, 'ajax_storage_list_files'));
		add_action('wp_ajax_wpzm_storage_import', array($this, 'ajax_storage_import'));
		add_action('wp_ajax_wpzm_import_url', array($this, 'ajax_import_url'));
		add_action('wp_ajax_wpzm_save_schedule', array($this, 'ajax_save_schedule'));
		add_action('wp_ajax_wpzm_run_schedule_now', array($this, 'ajax_run_schedule_now'));
	}

	/**
	 * Send JSON response using standard WordPress JSON helpers.
	 *
	 * @param bool  $success Whether the response is successful.
	 * @param mixed $data    Response data.
	 * @return void
	 */
	public static function send_clean_json($success, $data = null)
	{
		if ($success) {
			wp_send_json_success($data);
		} else {
			wp_send_json_error($data);
		}
	}

	/**
	 * Handle legacy menu slug redirection.
	 *
	 * @return void
	 */
	public function handle_legacy_redirects()
	{
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Safe read-only admin menu slug redirect.
		if (isset($_GET['page']) && is_scalar($_GET['page'])) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Safe read-only admin menu slug redirect.
			$page = sanitize_key(wp_unslash($_GET['page']));
			if (in_array($page, array('marn-zip-migrate'), true)) {
				wp_safe_redirect(admin_url('admin.php?page=marn-easy-migrate'));
				exit;
			}
		}
	}

	/**
	 * Register Admin Menus.
	 *
	 * @return void
	 */
	public function register_admin_menus()
	{
		$capability = wpzm_required_capability();

		// Main Menu.
		add_menu_page(
			__('Marn Easy Migrate', 'marn-easy-migrate'),
			__('Marn Easy Migrate', 'marn-easy-migrate'),
			$capability,
			'marn-easy-migrate',
			array($this, 'render_export_page'),
			'dashicons-update-alt',
			80
		);

		// Submenus.
		add_submenu_page(
			'marn-easy-migrate',
			__('Export', 'marn-easy-migrate'),
			__('Export', 'marn-easy-migrate'),
			$capability,
			'marn-easy-migrate',
			array($this, 'render_export_page')
		);

		add_submenu_page(
			'marn-easy-migrate',
			__('Import', 'marn-easy-migrate'),
			__('Import', 'marn-easy-migrate'),
			$capability,
			'marn-easy-migrate-import',
			array($this, 'render_import_page')
		);

		add_submenu_page(
			'marn-easy-migrate',
			__('Backups', 'marn-easy-migrate'),
			__('Backups', 'marn-easy-migrate'),
			$capability,
			'marn-easy-migrate-backups',
			array($this, 'render_backups_page')
		);

		add_submenu_page(
			'marn-easy-migrate',
			__('Schedule', 'marn-easy-migrate'),
			__('Schedule', 'marn-easy-migrate'),
			$capability,
			'marn-easy-migrate-schedule',
			array($this, 'render_schedule_page')
		);

		add_submenu_page(
			'marn-easy-migrate',
			__('Storage', 'marn-easy-migrate'),
			__('Storage', 'marn-easy-migrate'),
			$capability,
			'marn-easy-migrate-storage',
			array($this, 'render_storage_page')
		);
	}

	/**
	 * Enqueue Admin Assets.
	 *
	 * @param string $hook_suffix Current page hook.
	 * @return void
	 */
	public function enqueue_assets($hook_suffix)
	{
		if (false === strpos($hook_suffix, 'marn-easy-migrate') && false === strpos($hook_suffix, 'marn-zip-migrate')) {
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
			array('jquery'),
			WPZM_VERSION,
			true
		);

		wp_localize_script(
			'wpzm-admin-js',
			'wpzmVars',
			array(
				'ajaxUrl' => admin_url('admin-ajax.php'),
				'backupsUrl' => admin_url('admin.php?page=marn-easy-migrate-backups'),
				'storageUrl' => admin_url('admin.php?page=marn-easy-migrate-storage'),
				'nonce' => wp_create_nonce('wpzm_admin_nonce'),
				'maxUploadBytes' => function_exists('wp_max_upload_size') ? (int) wp_max_upload_size() : 0,
				'strings' => array(
					'exporting' => __('Exporting site database and files as a ZIP package...', 'marn-easy-migrate'),
					'exportSuccess' => __('Backup file created successfully!', 'marn-easy-migrate'),
					'uploading' => __('Uploading backup file...', 'marn-easy-migrate'),
					'uploadDonePrep' => __('Upload completed 100%! Extracting archive and preparing import...', 'marn-easy-migrate'),
					'extracting' => __('Extracting ZIP file and preparing data...', 'marn-easy-migrate'),
					'processingData' => __('Processing data...', 'marn-easy-migrate'),
					'restoringSystem' => __('Restoring system...', 'marn-easy-migrate'),
					'restoringDb' => __('Importing database and performing URL search & replace...', 'marn-easy-migrate'),
					'restoringFiles' => __('Restoring wp-content files...', 'marn-easy-migrate'),
					'importSuccess' => __('Site import completed successfully!', 'marn-easy-migrate'),
					'refreshingPage' => __('Refreshing page...', 'marn-easy-migrate'),
					'confirmRestore' => __('Warning: Restoring a backup will overwrite your current site files and database. Are you sure you want to proceed?', 'marn-easy-migrate'),
					'confirmDelete' => __('Are you sure you want to delete this backup file?', 'marn-easy-migrate'),
					'pleaseWait' => __('Please wait. Do not close this window until the process is complete.', 'marn-easy-migrate'),
					'errorOccurred' => __('An error occurred while processing.', 'marn-easy-migrate'),
					'bgExportTitle' => __('Backing up in background...', 'marn-easy-migrate'),
					'bgExportStatus' => __('Web connection timed out (Cloudflare 100s), but the server is still compressing files in the background.', 'marn-easy-migrate'),
					'bgExportSubstatus' => __('Monitoring file progress... You can stay on this page or click "Go to Backups List" below at any time.', 'marn-easy-migrate'),
					'bgExportRunning' => __('Server is compressing files in the background...', 'marn-easy-migrate'),
					'bgExportLatestSize' => __('Latest file size:', 'marn-easy-migrate'),
					'bgExportLongWait' => __('This operation is taking longer than expected. Please check results in the "Backups" tab.', 'marn-easy-migrate'),
					'invalidFile' => __('Please select a valid .zip file.', 'marn-easy-migrate'),
					'titleExport' => __('Export Site', 'marn-easy-migrate'),
					'titleExportDone' => __('Backup Created Successfully', 'marn-easy-migrate'),
					'titleError' => __('Error Occurred', 'marn-easy-migrate'),
					'titleImport' => __('Import Site', 'marn-easy-migrate'),
					'titleImportDone' => __('Import Completed', 'marn-easy-migrate'),
					'titleImportFail' => __('Import Failed', 'marn-easy-migrate'),
					'titleRestore' => __('Restoring Backup', 'marn-easy-migrate'),
					'titleRestoreDone' => __('Restore Completed', 'marn-easy-migrate'),
					'titleRestoreFail' => __('Restore Failed', 'marn-easy-migrate'),
					'backupSavedServer' => __('Saved as a backup file on the server.', 'marn-easy-migrate'),
					'btnDownload' => __('Download to Computer', 'marn-easy-migrate'),
					'btnViewBackups' => __('Go to Backups List', 'marn-easy-migrate'),
					'btnClose' => __('Close Window', 'marn-easy-migrate'),
					'saving' => __('Saving...', 'marn-easy-migrate'),
					'testing' => __('Testing connection...', 'marn-easy-migrate'),
					'loadingFiles' => __('Loading backup files from remote storage...', 'marn-easy-migrate'),
					'noRemoteFiles' => __('No .zip backup files found in this remote storage.', 'marn-easy-migrate'),
					'downloadingRemote' => __('Downloading backup from remote storage and restoring...', 'marn-easy-migrate'),
					'uploadingRemote' => __('Backup created! Uploading archive to remote storage...', 'marn-easy-migrate'),
					'downloadingUrl' => __('Downloading backup from URL and restoring...', 'marn-easy-migrate'),
					'runningSchedule' => __('Running scheduled backup now...', 'marn-easy-migrate'),
					'invalidUrl' => __('Please enter a valid http:// or https:// .zip URL.', 'marn-easy-migrate'),
					'confirmRemoteImport' => __('Warning: Importing this remote backup will overwrite your current site files and database. Continue?', 'marn-easy-migrate'),
					'restoreBtn' => __('Import & Restore', 'marn-easy-migrate'),
					/* translators: %s: backup storage directory path */
					'uploadFailedHint' => sprintf(__("File upload failed (file size exceeds server PHP limit or connection was lost).\n\nAlternative: You can manually place the .zip file in:\n%s\nand then go to the \"Backups\" tab to restore it directly without web upload.", 'marn-easy-migrate'), wpzm_get_backup_dir()),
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
	public function render_header($active_tab = 'export')
	{
		$backup_count = count(WPZM_Backup_Manager::get_backups());
		?>
		<h1 class="wp-heading-inline screen-reader-text"><?php esc_html_e('Marn Easy Migrate', 'marn-easy-migrate'); ?></h1>
		<hr class="wp-header-end">

		<div class="wpzm-brand-bar">
			<div class="wpzm-brand-left">
				<div class="wpzm-brand-icon">
					<span class="dashicons dashicons-database-export"></span>
				</div>
				<div class="wpzm-brand-text">
					<div class="wpzm-brand-title-wrap">
						<span class="wpzm-brand-title"><?php esc_html_e('Marn Easy Migrate', 'marn-easy-migrate'); ?></span>
						<span class="wpzm-badge-version">v<?php echo esc_html(WPZM_VERSION); ?></span>
					</div>
					<p class="wpzm-brand-desc">
						<?php esc_html_e('Professional backup, export, and migration tool for WordPress.', 'marn-easy-migrate'); ?>
					</p>
				</div>
			</div>
			<div class="wpzm-brand-stats">
				<?php
				$server_soft = isset($_SERVER['SERVER_SOFTWARE']) && is_scalar($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash((string) $_SERVER['SERVER_SOFTWARE'])) : '';
				$is_nginx = (false !== stripos($server_soft, 'nginx'));

				if ($is_nginx):
					?>
					<div class="wpzm-stat-chip" style="background:#fef3c7; color:#92400e; border:1px solid #fde68a;"
						title="<?php esc_attr_e('Nginx detected: Recommended to block direct access to the backup directory in Nginx config.', 'marn-easy-migrate'); ?>">
						<span class="dashicons dashicons-warning" style="color:#d97706;"></span>
						<span><?php esc_html_e('Storage: In Uploads (Salted & Authenticated)', 'marn-easy-migrate'); ?></span>
					</div>
				<?php else: ?>
					<div class="wpzm-stat-chip wpzm-chip-success">
						<span class="dashicons dashicons-shield-alt"></span>
						<span><?php esc_html_e('Storage: Protected by .htaccess', 'marn-easy-migrate'); ?></span>
					</div>
				<?php endif; ?>
			</div>
		</div>

		<nav class="wpzm-nav-tabs">
			<a href="<?php echo esc_url(admin_url('admin.php?page=marn-easy-migrate')); ?>"
				class="wpzm-nav-tab <?php echo 'export' === $active_tab ? 'is-active' : ''; ?>">
				<span class="dashicons dashicons-upload"></span>
				<span><?php esc_html_e('Export', 'marn-easy-migrate'); ?></span>
			</a>
			<a href="<?php echo esc_url(admin_url('admin.php?page=marn-easy-migrate-import')); ?>"
				class="wpzm-nav-tab <?php echo 'import' === $active_tab ? 'is-active' : ''; ?>">
				<span class="dashicons dashicons-download"></span>
				<span><?php esc_html_e('Import', 'marn-easy-migrate'); ?></span>
			</a>
			<a href="<?php echo esc_url(admin_url('admin.php?page=marn-easy-migrate-backups')); ?>"
				class="wpzm-nav-tab <?php echo 'backups' === $active_tab ? 'is-active' : ''; ?>">
				<span class="dashicons dashicons-backup"></span>
				<span><?php esc_html_e('Backups', 'marn-easy-migrate'); ?></span>
				<?php if ($backup_count > 0): ?>
					<span class="wpzm-tab-badge"><?php echo esc_html($backup_count); ?></span>
				<?php endif; ?>
			</a>
			<a href="<?php echo esc_url(admin_url('admin.php?page=marn-easy-migrate-schedule')); ?>"
				class="wpzm-nav-tab <?php echo 'schedule' === $active_tab ? 'is-active' : ''; ?>">
				<span class="dashicons dashicons-calendar-alt"></span>
				<span><?php esc_html_e('Schedule', 'marn-easy-migrate'); ?></span>
			</a>
			<a href="<?php echo esc_url(admin_url('admin.php?page=marn-easy-migrate-storage')); ?>"
				class="wpzm-nav-tab <?php echo 'storage' === $active_tab ? 'is-active' : ''; ?>">
				<span class="dashicons dashicons-cloud"></span>
				<span><?php esc_html_e('Storage', 'marn-easy-migrate'); ?></span>
			</a>
		</nav>
		<?php
	}

	/**
	 * Render Export Page.
	 *
	 * @return void
	 */
	public function render_export_page()
	{
		if (!current_user_can(wpzm_required_capability())) {
			wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'marn-easy-migrate'));
		}
		?>
		<div class="wrap wpzm-wrap">
			<?php $this->render_header('export'); ?>

			<div class="wpzm-card">
				<div class="wpzm-header">
					<h2>
						<span class="dashicons dashicons-upload"></span>
						<?php esc_html_e('Export & Backup Site', 'marn-easy-migrate'); ?>
					</h2>
					<p class="wpzm-header-subtext">
						<?php esc_html_e('Create a .ZIP package containing database and wp-content files, safely stored on your server.', 'marn-easy-migrate'); ?>
					</p>
				</div>

				<div class="wpzm-body">
					<!-- Search and Replace Box -->
					<div class="wpzm-section-title">
						<span class="dashicons dashicons-search"></span>
						<div>
							<strong><?php esc_html_e('Search & Replace in Database', 'marn-easy-migrate'); ?></strong>
							<span
								class="wpzm-section-hint"><?php esc_html_e('Automatically replace domains or strings (safe for serialized data)', 'marn-easy-migrate'); ?></span>
						</div>
					</div>

					<div class="wpzm-sr-box">
						<div id="wpzm-sr-rows">
							<div class="wpzm-sr-row">
								<span
									class="wpzm-sr-tag wpzm-tag-search"><?php esc_html_e('Search', 'marn-easy-migrate'); ?></span>
								<input type="text" class="wpzm-sr-search"
									placeholder="<?php esc_attr_e('e.g. https://old-domain.com', 'marn-easy-migrate'); ?>" />
								<span
									class="wpzm-sr-tag wpzm-tag-replace"><?php esc_html_e('Replace with', 'marn-easy-migrate'); ?></span>
								<input type="text" class="wpzm-sr-replace"
									placeholder="<?php esc_attr_e('e.g. https://new-domain.com', 'marn-easy-migrate'); ?>" />
								<button type="button" class="wpzm-btn-remove-sr dashicons dashicons-no-alt"
									style="display:none;"
									title="<?php esc_attr_e('Delete this row', 'marn-easy-migrate'); ?>"></button>
							</div>
						</div>
						<button type="button" id="wpzm-add-sr" class="button wpzm-btn-outline">
							<span class="dashicons dashicons-plus-alt2"></span>
							<?php esc_html_e('Add Search & Replace Row', 'marn-easy-migrate'); ?>
						</button>
					</div>

					<!-- Advanced Options -->
					<div class="wpzm-accordion">
						<div class="wpzm-accordion-header" id="wpzm-toggle-advanced">
							<div class="wpzm-accordion-header-left">
								<span class="dashicons dashicons-admin-generic"></span>
								<div>
									<strong><?php esc_html_e('Advanced Options', 'marn-easy-migrate'); ?></strong>
									<span
										class="wpzm-accordion-sub"><?php esc_html_e('Exclude specific data to reduce backup file size', 'marn-easy-migrate'); ?></span>
								</div>
							</div>
							<span class="dashicons dashicons-arrow-down-alt2 wpzm-accordion-arrow"></span>
						</div>
						<div class="wpzm-accordion-content" id="wpzm-advanced-content" style="display:none;">
							<div class="wpzm-options-grid">
								<label class="wpzm-checkbox-card">
									<input type="checkbox" id="wpzm_exclude_spam" value="1" checked />
									<div class="wpzm-checkbox-info">
										<strong><?php esc_html_e('Do not export spam comments', 'marn-easy-migrate'); ?></strong>
										<span><?php esc_html_e('Exclude spam and trashed comments in comments table', 'marn-easy-migrate'); ?></span>
									</div>
								</label>
								<label class="wpzm-checkbox-card">
									<input type="checkbox" id="wpzm_exclude_revisions" value="1" />
									<div class="wpzm-checkbox-info">
										<strong><?php esc_html_e('Do not export post revisions', 'marn-easy-migrate'); ?></strong>
										<span><?php esc_html_e('Exclude older post revisions to significantly reduce database size', 'marn-easy-migrate'); ?></span>
									</div>
								</label>
								<label class="wpzm-checkbox-card">
									<input type="checkbox" id="wpzm_exclude_media" value="1" />
									<div class="wpzm-checkbox-info">
										<strong><?php esc_html_e('Do not export media files (Uploads / Media Library)', 'marn-easy-migrate'); ?></strong>
										<span><?php esc_html_e('Exclude images and videos to drastically decrease backup size (Page Builder CSS and fonts are still preserved)', 'marn-easy-migrate'); ?></span>
									</div>
								</label>
								<label class="wpzm-checkbox-card">
									<input type="checkbox" id="wpzm_exclude_themes" value="1" />
									<div class="wpzm-checkbox-info">
										<strong><?php esc_html_e('Do not export themes', 'marn-easy-migrate'); ?></strong>
										<span><?php esc_html_e('Exclude themes directory inside wp-content', 'marn-easy-migrate'); ?></span>
									</div>
								</label>
								<label class="wpzm-checkbox-card">
									<input type="checkbox" id="wpzm_exclude_plugins" value="1" />
									<div class="wpzm-checkbox-info">
										<strong><?php esc_html_e('Do not export plugins', 'marn-easy-migrate'); ?></strong>
										<span><?php esc_html_e('Exclude plugins directory inside wp-content', 'marn-easy-migrate'); ?></span>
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
								<h3><?php esc_html_e('Create Full Website Backup (.ZIP Package)', 'marn-easy-migrate'); ?>
								</h3>
								<p><?php esc_html_e('Backup MySQL database and all wp-content files safely on the server. Ready for download or restoration at any time.', 'marn-easy-migrate'); ?>
								</p>
							</div>
						</div>
						<div class="wpzm-hero-action">
							<div class="wpzm-dropdown-wrap" id="wpzm-export-dropdown-wrap">
								<button type="button" id="wpzm-btn-export-toggle" class="wpzm-btn-hero">
									<span class="dashicons dashicons-cloud-saved"></span>
									<span><?php esc_html_e('Export Site To', 'marn-easy-migrate'); ?></span>
									<span class="dashicons dashicons-arrow-down-alt2"
										style="font-size:16px;width:16px;height:16px;"></span>
								</button>
								<div class="wpzm-dropdown-menu" id="wpzm-export-dropdown-menu" style="display:none;">
									<button type="button" class="wpzm-dropdown-item wpzm-export-dest-btn" data-dest="local">
										<span class="dashicons dashicons-media-archive"></span>
										<span><?php esc_html_e('File (Local Server Backup)', 'marn-easy-migrate'); ?></span>
									</button>
									<?php
									foreach (WPZM_Storage_Manager::get_providers() as $provider_id => $provider):
										$is_ready = WPZM_Storage_Manager::is_provider_configured($provider_id);
										?>
										<button type="button"
											class="wpzm-dropdown-item wpzm-export-dest-btn <?php echo $is_ready ? '' : 'is-unconfigured'; ?>"
											data-dest="<?php echo esc_attr($provider_id); ?>"
											data-configured="<?php echo $is_ready ? '1' : '0'; ?>">
											<span class="dashicons <?php echo esc_attr($provider->get_icon()); ?>"></span>
											<span><?php echo esc_html($provider->get_label()); ?></span>
											<?php if (!$is_ready): ?>
												<span
													class="wpzm-dropdown-tag"><?php esc_html_e('Configure', 'marn-easy-migrate'); ?></span>
											<?php else: ?>
												<span
													class="wpzm-dropdown-tag is-ready"><?php esc_html_e('Ready', 'marn-easy-migrate'); ?></span>
											<?php endif; ?>
										</button>
									<?php endforeach; ?>
								</div>
							</div>
						</div>
						<div class="wpzm-hero-note">
							<span class="dashicons dashicons-yes-alt"></span>
							<span><?php esc_html_e('Files are stored in the server Backups list and can also be uploaded directly to your configured remote storage.', 'marn-easy-migrate'); ?></span>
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
	public function render_import_page()
	{
		if (!current_user_can(wpzm_required_capability())) {
			wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'marn-easy-migrate'));
		}
		?>
		<div class="wrap wpzm-wrap">
			<?php $this->render_header('import'); ?>

			<div class="wpzm-card">
				<div class="wpzm-header">
					<h2>
						<span class="dashicons dashicons-download"></span>
						<?php esc_html_e('Import & Restore Site', 'marn-easy-migrate'); ?>
					</h2>
					<p class="wpzm-header-subtext">
						<?php esc_html_e('Upload a .ZIP backup file to restore database and wp-content with automatic domain update.', 'marn-easy-migrate'); ?>
					</p>
				</div>

				<div class="wpzm-body">
					<!-- Warning banner -->
					<div class="wpzm-alert-card wpzm-alert-warning">
						<span class="dashicons dashicons-warning"></span>
						<div>
							<strong><?php esc_html_e('Important notice before importing:', 'marn-easy-migrate'); ?></strong>
							<span><?php esc_html_e('Restoring will overwrite your existing database and website files. If you wish to preserve the current site, create a backup first in the "Export" tab.', 'marn-easy-migrate'); ?></span>
						</div>
					</div>

					<!-- Drag and drop zone -->
					<div class="wpzm-dropzone" id="wpzm-dropzone">
						<input type="file" id="wpzm-file-input" accept=".zip" style="display:none;" />
						<div class="wpzm-dropzone-icon">
							<span class="dashicons dashicons-cloud-upload"></span>
						</div>
						<h3 class="wpzm-dropzone-title">
							<?php esc_html_e('Drag and drop your backup file (.ZIP) here', 'marn-easy-migrate'); ?>
						</h3>
						<p class="wpzm-dropzone-subtitle">
							<?php esc_html_e('or click the button below to choose a file from your computer', 'marn-easy-migrate'); ?>
						</p>
						<div class="wpzm-dropdown-wrap" id="wpzm-import-dropdown-wrap">
							<button type="button" class="wpzm-btn-import-from" id="wpzm-btn-import-toggle">
								<span class="dashicons dashicons-media-archive"></span>
								<span><?php esc_html_e('Import From', 'marn-easy-migrate'); ?></span>
								<span class="dashicons dashicons-arrow-down-alt2"
									style="font-size:15px;width:15px;height:15px;"></span>
							</button>
							<div class="wpzm-dropdown-menu" id="wpzm-import-dropdown-menu" style="display:none;">
								<button type="button" class="wpzm-dropdown-item" id="wpzm-btn-browse-file">
									<span class="dashicons dashicons-upload"></span>
									<span><?php esc_html_e('File (Computer)', 'marn-easy-migrate'); ?></span>
								</button>
								<button type="button" class="wpzm-dropdown-item" id="wpzm-btn-import-url-open">
									<span class="dashicons dashicons-admin-site-alt3"></span>
									<span><?php esc_html_e('URL (Direct .ZIP Link)', 'marn-easy-migrate'); ?></span>
								</button>
								<?php
								foreach (WPZM_Storage_Manager::get_providers() as $provider_id => $provider):
									$is_ready = WPZM_Storage_Manager::is_provider_configured($provider_id);
									?>
									<button type="button"
										class="wpzm-dropdown-item wpzm-import-source-btn <?php echo $is_ready ? '' : 'is-unconfigured'; ?>"
										data-source="<?php echo esc_attr($provider_id); ?>"
										data-label="<?php echo esc_attr($provider->get_label()); ?>"
										data-configured="<?php echo $is_ready ? '1' : '0'; ?>">
										<span class="dashicons <?php echo esc_attr($provider->get_icon()); ?>"></span>
										<span><?php echo esc_html($provider->get_label()); ?></span>
										<?php if (!$is_ready): ?>
											<span
												class="wpzm-dropdown-tag"><?php esc_html_e('Configure', 'marn-easy-migrate'); ?></span>
										<?php else: ?>
											<span
												class="wpzm-dropdown-tag is-ready"><?php esc_html_e('Ready', 'marn-easy-migrate'); ?></span>
										<?php endif; ?>
									</button>
								<?php endforeach; ?>
							</div>
						</div>
					</div>

					<!-- Import from URL Panel -->
					<div id="wpzm-import-url-box" class="wpzm-inline-panel" style="display:none;">
						<h4>
							<span class="dashicons dashicons-admin-site-alt3"></span>
							<?php esc_html_e('Import Backup from Direct URL', 'marn-easy-migrate'); ?>
						</h4>
						<p class="wpzm-panel-desc">
							<?php esc_html_e('Enter a direct HTTP/HTTPS URL to a .zip backup archive. The server will download and restore it directly.', 'marn-easy-migrate'); ?>
						</p>
						<div class="wpzm-inline-form-row">
							<input type="url" id="wpzm-import-url-input" class="regular-text"
								placeholder="https://example.com/backup.zip" />
							<button type="button" id="wpzm-btn-start-url-import" class="button wpzm-btn-primary">
								<span class="dashicons dashicons-download"></span>
								<?php esc_html_e('Download & Import', 'marn-easy-migrate'); ?>
							</button>
						</div>
					</div>

					<!-- Remote Storage Browser Panel -->
					<div id="wpzm-remote-browser-box" class="wpzm-inline-panel" style="display:none;">
						<div class="wpzm-panel-header-flex">
							<h4 id="wpzm-remote-browser-title">
								<span class="dashicons dashicons-cloud"></span>
								<span><?php esc_html_e('Remote Backups', 'marn-easy-migrate'); ?></span>
							</h4>
							<button type="button" id="wpzm-remote-browser-close"
								class="button button-small"><?php esc_html_e('Close', 'marn-easy-migrate'); ?></button>
						</div>
						<div id="wpzm-remote-files-list" class="wpzm-remote-files-list"></div>
					</div>

					<div class="wpzm-host-limit-notice"
						style="margin-top: 16px; color: #50575e; font-size: 13px; line-height: 1.7;">
						<p style="margin: 0 0 6px 0;">
							<?php
							printf(
								/* translators: 1: maximum upload file size, 2: Unlimited Extension link */
								esc_html__('Your host restricts uploads to %1$s. Our %2$s bypasses this!', 'marn-easy-migrate'),
								'<strong>' . esc_html(size_format(wp_max_upload_size())) . '</strong>',
								'<a href="https://marn-easy-migrate.marnstudio.click/" target="_blank" rel="noopener noreferrer" style="color: #2271b1; text-decoration: underline;">' . esc_html__('Unlimited Extension', 'marn-easy-migrate') . '</a>'
							);
							?>
						</p>
						<p style="margin: 0;">
							<?php
							printf(
								/* translators: %s: guide link */
								esc_html__('If you prefer a manual fix, follow our step-by-step guide on %s.', 'marn-easy-migrate'),
								'<a href="https://wordpress.org/documentation/article/common-wordpress-errors/#upload-file-exceeds-the-upload-max-filesize-directive-in-php-ini" target="_blank" rel="noopener noreferrer" style="color: #2271b1; text-decoration: underline;">' . esc_html__('raising your upload limit', 'marn-easy-migrate') . '</a>'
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
	public function render_backups_page()
	{
		if (!current_user_can(wpzm_required_capability())) {
			wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'marn-easy-migrate'));
		}

		$backups = WPZM_Backup_Manager::get_backups();
		?>
		<div class="wrap wpzm-wrap">
			<?php $this->render_header('backups'); ?>

			<div class="wpzm-card">
				<div class="wpzm-header wpzm-header-flex">
					<div>
						<h2>
							<span class="dashicons dashicons-backup"></span>
							<?php esc_html_e('Server Backup Files', 'marn-easy-migrate'); ?>
							<span class="wpzm-count-badge"><?php echo esc_html(count($backups)); ?></span>
						</h2>
						<p class="wpzm-header-subtext">
							<?php esc_html_e('All backup files stored on your hosting server. You can download, restore, or delete them anytime.', 'marn-easy-migrate'); ?>
						</p>
					</div>
					<button type="button" id="wpzm-create-backup-btn" class="button wpzm-btn-primary">
						<span class="dashicons dashicons-plus-alt2"></span>
						<?php esc_html_e('Create New Backup', 'marn-easy-migrate'); ?>
					</button>
				</div>

				<div class="wpzm-body wpzm-body-table">
					<table class="wp-list-table widefat fixed striped wpzm-backup-table">
						<thead>
							<tr>
								<th class="manage-column"><?php esc_html_e('Backup File (.ZIP)', 'marn-easy-migrate'); ?></th>
								<th class="manage-column" style="width: 170px;">
									<?php esc_html_e('Date Created', 'marn-easy-migrate'); ?></th>
								<th class="manage-column" style="width: 120px;">
									<?php esc_html_e('Size', 'marn-easy-migrate'); ?></th>
								<th class="manage-column" style="width: 160px; text-align: right;">
									<?php esc_html_e('Actions', 'marn-easy-migrate'); ?></th>
							</tr>
						</thead>
						<tbody id="wpzm-backups-tbody">
							<?php if (empty($backups)): ?>
								<tr class="no-items">
									<td colspan="4" class="wpzm-empty-cell">
										<div class="wpzm-empty-state">
											<div class="wpzm-empty-icon">
												<span class="dashicons dashicons-backup"></span>
											</div>
											<h4><?php esc_html_e('No backup files found yet', 'marn-easy-migrate'); ?></h4>
											<p><?php esc_html_e('Click the button below to create your website\'s first backup.', 'marn-easy-migrate'); ?>
											</p>
											<button type="button" class="button wpzm-btn-primary wpzm-create-first-backup-btn">
												<span class="dashicons dashicons-plus-alt2"></span>
												<?php esc_html_e('Create First Backup', 'marn-easy-migrate'); ?>
											</button>
										</div>
									</td>
								</tr>
							<?php else: ?>
								<?php foreach ($backups as $b): ?>
									<tr data-file="<?php echo esc_attr($b['filename']); ?>">
										<td class="wpzm-col-name">
											<div class="wpzm-file-badge">
												<span class="dashicons dashicons-media-archive"></span>
											</div>
											<div class="wpzm-file-info">
												<strong class="wpzm-filename-text"><?php echo esc_html($b['filename']); ?></strong>
												<span class="wpzm-badge-pill">ZIP Archive</span>
												<?php if (!empty($b['filepath'])): ?>
													<span class="wpzm-file-path" title="<?php echo esc_attr($b['filepath']); ?>"
														style="display:block; font-size:11px; color:#6b7280; font-family:monospace; margin-top:2px;">
														<span class="dashicons dashicons-admin-generic"
															style="font-size:12px; width:12px; height:12px; vertical-align:middle;"></span>
														<?php echo esc_html($b['filepath']); ?>
													</span>
												<?php endif; ?>
											</div>
										</td>
										<td>
											<span class="wpzm-date-text">
												<span class="dashicons dashicons-clock"></span>
												<?php echo esc_html($b['date_formatted']); ?>
											</span>
										</td>
										<td>
											<span class="wpzm-size-badge"><?php echo esc_html($b['filesize']); ?></span>
										</td>
										<td style="text-align: right;">
											<div class="wpzm-action-buttons">
												<?php
												foreach (WPZM_Storage_Manager::get_providers() as $prov_id => $prov_obj):
													if (WPZM_Storage_Manager::is_provider_configured($prov_id)):
														?>
														<button type="button"
															class="button button-small wpzm-action-btn wpzm-btn-upload-remote"
															data-file="<?php echo esc_attr($b['filename']); ?>"
															data-dest="<?php echo esc_attr($prov_id); ?>"
															data-label="<?php echo esc_attr($prov_obj->get_label()); ?>"
															title="<?php echo esc_attr(sprintf( /* translators: %s: remote storage label */ __('Upload to %s', 'marn-easy-migrate'), $prov_obj->get_label())); ?>">
															<span class="dashicons <?php echo esc_attr($prov_obj->get_icon()); ?>"></span>
														</button>
														<?php
													endif;
												endforeach;
												?>
												<a href="<?php echo esc_url($b['download_url']); ?>"
													class="button button-small wpzm-action-btn wpzm-btn-download"
													title="<?php esc_attr_e('Download to Computer', 'marn-easy-migrate'); ?>"
													download="<?php echo esc_attr($b['filename']); ?>">
													<span class="dashicons dashicons-download"></span>
												</a>
												<button type="button" class="button button-small wpzm-action-btn wpzm-btn-restore"
													data-file="<?php echo esc_attr($b['filename']); ?>"
													title="<?php esc_attr_e('Restore Site', 'marn-easy-migrate'); ?>">
													<span class="dashicons dashicons-image-rotate"></span>
												</button>
												<button type="button" class="button button-small wpzm-action-btn wpzm-btn-delete"
													data-file="<?php echo esc_attr($b['filename']); ?>"
													title="<?php esc_attr_e('Delete this file', 'marn-easy-migrate'); ?>">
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
	 * Render Scheduled Backups Page.
	 *
	 * @return void
	 */
	public function render_schedule_page()
	{
		if (!current_user_can(wpzm_required_capability())) {
			wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'marn-easy-migrate'));
		}

		$settings = WPZM_Scheduler::get_settings();
		$next_run = WPZM_Scheduler::get_next_run();
		$logs = WPZM_Scheduler::get_logs();
		$providers = WPZM_Storage_Manager::get_providers();
		$days_label = array(
			0 => __('Sunday', 'marn-easy-migrate'),
			1 => __('Monday', 'marn-easy-migrate'),
			2 => __('Tuesday', 'marn-easy-migrate'),
			3 => __('Wednesday', 'marn-easy-migrate'),
			4 => __('Thursday', 'marn-easy-migrate'),
			5 => __('Friday', 'marn-easy-migrate'),
			6 => __('Saturday', 'marn-easy-migrate'),
		);
		?>
		<div class="wrap wpzm-wrap">
			<?php $this->render_header('schedule'); ?>

			<div class="wpzm-card">
				<div class="wpzm-header wpzm-header-flex">
					<div>
						<h2>
							<span class="dashicons dashicons-calendar-alt"></span>
							<?php esc_html_e('Scheduled Backups (Auto Backup)', 'marn-easy-migrate'); ?>
						</h2>
						<p class="wpzm-header-subtext">
							<?php esc_html_e('Automatically create full site backups on a schedule via WP-Cron with automatic cleanup and optional remote offload.', 'marn-easy-migrate'); ?>
						</p>
					</div>
					<button type="button" id="wpzm-run-schedule-now-btn" class="button wpzm-btn-primary">
						<span class="dashicons dashicons-controls-play"></span>
						<?php esc_html_e('Run Scheduled Backup Now', 'marn-easy-migrate'); ?>
					</button>
				</div>

				<div class="wpzm-body">
					<div class="wpzm-schedule-status-banner <?php echo $next_run ? 'is-active' : ''; ?>"
						id="wpzm-schedule-status-banner">
						<span class="dashicons <?php echo $next_run ? 'dashicons-yes-alt' : 'dashicons-clock'; ?>"></span>
						<div>
							<?php if ($next_run): ?>
								<strong><?php esc_html_e('Scheduled Backup is Active', 'marn-easy-migrate'); ?></strong>
								<span id="wpzm-next-run-text">
									<?php
									printf(
										/* translators: %s: formatted date and time of next run */
										esc_html__('Next scheduled run: %s', 'marn-easy-migrate'),
										esc_html(wp_date('Y-m-d H:i:s (T)', $next_run))
									);
									?>
								</span>
							<?php else: ?>
								<strong><?php esc_html_e('Scheduled Backup is Disabled', 'marn-easy-migrate'); ?></strong>
								<span
									id="wpzm-next-run-text"><?php esc_html_e('Enable the schedule below and click Save Settings to activate automatic backups.', 'marn-easy-migrate'); ?></span>
							<?php endif; ?>
						</div>
					</div>

					<form id="wpzm-schedule-form" class="wpzm-settings-form">
						<div class="wpzm-form-grid">
							<div class="wpzm-form-field wpzm-field-full">
								<label class="wpzm-toggle-label">
									<input type="checkbox" name="enabled" id="wpzm_sched_enabled" value="1" <?php checked(!empty($settings['enabled'])); ?> />
									<strong><?php esc_html_e('Enable Automatic Scheduled Backups', 'marn-easy-migrate'); ?></strong>
								</label>
							</div>

							<div class="wpzm-form-field">
								<label
									for="wpzm_sched_frequency"><?php esc_html_e('Frequency', 'marn-easy-migrate'); ?></label>
								<select name="frequency" id="wpzm_sched_frequency">
									<option value="daily" <?php selected($settings['frequency'], 'daily'); ?>>
										<?php esc_html_e('Daily', 'marn-easy-migrate'); ?></option>
									<option value="wpzm_weekly" <?php selected($settings['frequency'], 'wpzm_weekly'); ?>>
										<?php esc_html_e('Weekly', 'marn-easy-migrate'); ?></option>
									<option value="wpzm_monthly" <?php selected($settings['frequency'], 'wpzm_monthly'); ?>>
										<?php esc_html_e('Monthly (Every 30 Days)', 'marn-easy-migrate'); ?></option>
								</select>
							</div>

							<div class="wpzm-form-field" id="wpzm_sched_day_wrap"
								style="<?php echo 'wpzm_weekly' === $settings['frequency'] ? '' : 'display:none;'; ?>">
								<label for="wpzm_sched_day"><?php esc_html_e('Day of Week', 'marn-easy-migrate'); ?></label>
								<select name="day_of_week" id="wpzm_sched_day">
									<?php foreach ($days_label as $d_idx => $d_name): ?>
										<option value="<?php echo esc_attr($d_idx); ?>" <?php selected((int) $settings['day_of_week'], $d_idx); ?>><?php echo esc_html($d_name); ?></option>
									<?php endforeach; ?>
								</select>
							</div>

							<div class="wpzm-form-field">
								<label
									for="wpzm_sched_time"><?php esc_html_e('Time of Day (Site Timezone)', 'marn-easy-migrate'); ?></label>
								<input type="time" name="time" id="wpzm_sched_time"
									value="<?php echo esc_attr($settings['time']); ?>" />
							</div>

							<div class="wpzm-form-field">
								<label
									for="wpzm_sched_retention"><?php esc_html_e('Retention Policy (Keep Latest Auto Backups)', 'marn-easy-migrate'); ?></label>
								<input type="number" name="retention" id="wpzm_sched_retention" min="0" max="100"
									value="<?php echo esc_attr((int) $settings['retention']); ?>" />
								<span
									class="wpzm-field-hint"><?php esc_html_e('Older automatic backups (auto-*.zip) are deleted automatically. Set 0 to keep all.', 'marn-easy-migrate'); ?></span>
							</div>

							<div class="wpzm-form-field">
								<label
									for="wpzm_sched_destination"><?php esc_html_e('Backup Destination', 'marn-easy-migrate'); ?></label>
								<select name="destination" id="wpzm_sched_destination">
									<option value="local" <?php selected($settings['destination'], 'local'); ?>>
										<?php esc_html_e('Local Server Backups Only', 'marn-easy-migrate'); ?></option>
									<?php
									foreach ($providers as $pid => $prov):
										$ready = WPZM_Storage_Manager::is_provider_configured($pid);
										?>
										<option value="<?php echo esc_attr($pid); ?>" <?php selected($settings['destination'], $pid); ?> 			<?php disabled(!$ready); ?>>
											<?php echo esc_html($prov->get_label() . ($ready ? '' : ' (' . __('Not Configured', 'marn-easy-migrate') . ')')); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</div>

							<div class="wpzm-form-field" id="wpzm_sched_delete_local_wrap"
								style="<?php echo 'local' !== $settings['destination'] ? '' : 'display:none;'; ?>">
								<label class="wpzm-toggle-label" style="margin-top:24px;">
									<input type="checkbox" name="delete_local_after" value="1" <?php checked(!empty($settings['delete_local_after'])); ?> />
									<span><?php esc_html_e('Delete local copy after remote upload succeeds', 'marn-easy-migrate'); ?></span>
								</label>
							</div>

							<div class="wpzm-form-field">
								<label
									for="wpzm_sched_notify_mode"><?php esc_html_e('Email Notifications', 'marn-easy-migrate'); ?></label>
								<select name="notify_mode" id="wpzm_sched_notify_mode">
									<option value="off" <?php selected($settings['notify_mode'], 'off'); ?>>
										<?php esc_html_e('Disabled', 'marn-easy-migrate'); ?></option>
									<option value="error" <?php selected($settings['notify_mode'], 'error'); ?>>
										<?php esc_html_e('Notify on Failure Only', 'marn-easy-migrate'); ?></option>
									<option value="always" <?php selected($settings['notify_mode'], 'always'); ?>>
										<?php esc_html_e('Notify on Every Run', 'marn-easy-migrate'); ?></option>
								</select>
							</div>

							<div class="wpzm-form-field">
								<label
									for="wpzm_sched_notify_email"><?php esc_html_e('Notification Email Address', 'marn-easy-migrate'); ?></label>
								<input type="email" name="notify_email" id="wpzm_sched_notify_email"
									value="<?php echo esc_attr($settings['notify_email']); ?>" />
							</div>
						</div>

						<div class="wpzm-section-title" style="margin-top:24px;">
							<span class="dashicons dashicons-filter"></span>
							<div>
								<strong><?php esc_html_e('Exclusion Rules for Scheduled Backups', 'marn-easy-migrate'); ?></strong>
								<span
									class="wpzm-section-hint"><?php esc_html_e('Select data to exclude from automated backup archives.', 'marn-easy-migrate'); ?></span>
							</div>
						</div>

						<div class="wpzm-options-grid wpzm-options-grid-2col">
							<label class="wpzm-checkbox-card">
								<input type="checkbox" name="exclude_spam" value="1" <?php checked(!empty($settings['exclude_spam'])); ?> />
								<div class="wpzm-checkbox-info">
									<strong><?php esc_html_e('Exclude spam & trashed comments', 'marn-easy-migrate'); ?></strong>
								</div>
							</label>
							<label class="wpzm-checkbox-card">
								<input type="checkbox" name="exclude_revisions" value="1" <?php checked(!empty($settings['exclude_revisions'])); ?> />
								<div class="wpzm-checkbox-info">
									<strong><?php esc_html_e('Exclude post revisions', 'marn-easy-migrate'); ?></strong></div>
							</label>
							<label class="wpzm-checkbox-card">
								<input type="checkbox" name="exclude_media" value="1" <?php checked(!empty($settings['exclude_media'])); ?> />
								<div class="wpzm-checkbox-info">
									<strong><?php esc_html_e('Exclude media files (Uploads)', 'marn-easy-migrate'); ?></strong>
								</div>
							</label>
							<label class="wpzm-checkbox-card">
								<input type="checkbox" name="exclude_themes" value="1" <?php checked(!empty($settings['exclude_themes'])); ?> />
								<div class="wpzm-checkbox-info">
									<strong><?php esc_html_e('Exclude themes', 'marn-easy-migrate'); ?></strong></div>
							</label>
							<label class="wpzm-checkbox-card">
								<input type="checkbox" name="exclude_plugins" value="1" <?php checked(!empty($settings['exclude_plugins'])); ?> />
								<div class="wpzm-checkbox-info">
									<strong><?php esc_html_e('Exclude plugins', 'marn-easy-migrate'); ?></strong></div>
							</label>
						</div>

						<div class="wpzm-form-actions">
							<button type="submit" class="button wpzm-btn-primary" id="wpzm-save-schedule-btn">
								<span class="dashicons dashicons-saved"></span>
								<?php esc_html_e('Save Schedule Settings', 'marn-easy-migrate'); ?>
							</button>
							<span id="wpzm-schedule-save-msg" class="wpzm-inline-msg"></span>
						</div>
					</form>
				</div>
			</div>

			<!-- Recent Scheduled Backup Logs -->
			<div class="wpzm-card">
				<div class="wpzm-header">
					<h2>
						<span class="dashicons dashicons-list-view"></span>
						<?php esc_html_e('Recent Scheduled Backup History', 'marn-easy-migrate'); ?>
					</h2>
				</div>
				<div class="wpzm-body wpzm-body-table">
					<table class="wp-list-table widefat fixed striped wpzm-backup-table">
						<thead>
							<tr>
								<th style="width:160px;"><?php esc_html_e('Date / Time', 'marn-easy-migrate'); ?></th>
								<th style="width:100px;"><?php esc_html_e('Status', 'marn-easy-migrate'); ?></th>
								<th style="width:140px;"><?php esc_html_e('Destination', 'marn-easy-migrate'); ?></th>
								<th><?php esc_html_e('Details', 'marn-easy-migrate'); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php if (empty($logs)): ?>
								<tr>
									<td colspan="4" style="text-align:center; padding:24px; color:#64748b;">
										<?php esc_html_e('No scheduled backup runs recorded yet.', 'marn-easy-migrate'); ?>
									</td>
								</tr>
							<?php else: ?>
								<?php foreach ($logs as $log): ?>
									<tr>
										<td><?php echo esc_html(!empty($log['timestamp']) ? wp_date('Y-m-d H:i:s', (int) $log['timestamp']) : '-'); ?>
										</td>
										<td>
											<?php if (!empty($log['success'])): ?>
												<span
													class="wpzm-badge-stored"><?php esc_html_e('Success', 'marn-easy-migrate'); ?></span>
											<?php else: ?>
												<span class="wpzm-badge-error"><?php esc_html_e('Failed', 'marn-easy-migrate'); ?></span>
											<?php endif; ?>
										</td>
										<td><?php echo esc_html($log['destination'] ?? '-'); ?></td>
										<td>
											<?php if (!empty($log['filename'])): ?>
												<strong><?php echo esc_html($log['filename']); ?></strong>
												(<?php echo esc_html($log['filesize'] ?? '-'); ?>)<br />
											<?php endif; ?>
											<span
												style="color:#64748b; font-size:12px;"><?php echo esc_html($log['message'] ?? ''); ?></span>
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
	 * Render Remote Storage Configuration Page.
	 *
	 * @return void
	 */
	public function render_storage_page()
	{
		if (!current_user_can(wpzm_required_capability())) {
			wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'marn-easy-migrate'));
		}

		$ftp_cfg = WPZM_Storage_Manager::get_provider_config('ftp');
		$s3_cfg = WPZM_Storage_Manager::get_provider_config('s3');
		$webdav_cfg = WPZM_Storage_Manager::get_provider_config('webdav');
		?>
		<div class="wrap wpzm-wrap">
			<?php $this->render_header('storage'); ?>

			<div class="wpzm-alert-card wpzm-alert-tip">
				<span class="dashicons dashicons-lock"></span>
				<div>
					<strong><?php esc_html_e('Encrypted Credentials:', 'marn-easy-migrate'); ?></strong>
					<span><?php esc_html_e('All passwords and secret keys are encrypted with AES-256 using your site salt before being saved. Leave password fields blank when updating other settings to keep existing secrets.', 'marn-easy-migrate'); ?></span>
				</div>
			</div>

			<!-- FTP / FTPS Card -->
			<div class="wpzm-card">
				<div class="wpzm-header wpzm-header-flex">
					<div>
						<h2>
							<span class="dashicons dashicons-networking"></span>
							<?php esc_html_e('FTP / FTPS', 'marn-easy-migrate'); ?>
							<?php if (WPZM_Storage_Manager::is_provider_configured('ftp')): ?>
								<span class="wpzm-badge-stored"><?php esc_html_e('Configured', 'marn-easy-migrate'); ?></span>
							<?php endif; ?>
						</h2>
						<p class="wpzm-header-subtext">
							<?php esc_html_e('Export and import backups directly with any standard FTP or FTPS (SSL/TLS) server.', 'marn-easy-migrate'); ?>
						</p>
					</div>
				</div>
				<div class="wpzm-body">
					<form class="wpzm-storage-form" data-provider="ftp">
						<div class="wpzm-form-grid">
							<div class="wpzm-form-field">
								<label><?php esc_html_e('FTP Host', 'marn-easy-migrate'); ?></label>
								<input type="text" name="host" value="<?php echo esc_attr($ftp_cfg['host'] ?? ''); ?>"
									placeholder="ftp.example.com" />
							</div>
							<div class="wpzm-form-field">
								<label><?php esc_html_e('Port', 'marn-easy-migrate'); ?></label>
								<input type="number" name="port"
									value="<?php echo esc_attr(!empty($ftp_cfg['port']) ? (int) $ftp_cfg['port'] : 21); ?>" />
							</div>
							<div class="wpzm-form-field">
								<label><?php esc_html_e('Username', 'marn-easy-migrate'); ?></label>
								<input type="text" name="username" value="<?php echo esc_attr($ftp_cfg['username'] ?? ''); ?>"
									autocomplete="off" />
							</div>
							<div class="wpzm-form-field">
								<label><?php esc_html_e('Password', 'marn-easy-migrate'); ?></label>
								<input type="password" name="password" value=""
									placeholder="<?php echo !empty($ftp_cfg['password']) ? esc_attr__('•••••••• (saved — leave blank to keep)', 'marn-easy-migrate') : ''; ?>"
									autocomplete="new-password" />
							</div>
							<div class="wpzm-form-field">
								<label><?php esc_html_e('Remote Directory', 'marn-easy-migrate'); ?></label>
								<input type="text" name="remote_path"
									value="<?php echo esc_attr($ftp_cfg['remote_path'] ?? '/backups'); ?>"
									placeholder="/backups" />
							</div>
							<div class="wpzm-form-field" style="display:flex; gap:18px; align-items:center; padding-top:22px;">
								<label class="wpzm-toggle-label">
									<input type="checkbox" name="use_ssl" value="1" <?php checked(!empty($ftp_cfg['use_ssl'])); ?> />
									<span><?php esc_html_e('Use FTPS (SSL)', 'marn-easy-migrate'); ?></span>
								</label>
								<label class="wpzm-toggle-label">
									<input type="checkbox" name="passive" value="1" <?php checked(!isset($ftp_cfg['passive']) || !empty($ftp_cfg['passive'])); ?> />
									<span><?php esc_html_e('Passive Mode', 'marn-easy-migrate'); ?></span>
								</label>
							</div>
						</div>
						<div class="wpzm-form-actions">
							<button type="submit"
								class="button wpzm-btn-primary"><?php esc_html_e('Save FTP Settings', 'marn-easy-migrate'); ?></button>
							<button type="button" class="button wpzm-btn-outline wpzm-test-storage-btn"
								data-provider="ftp"><?php esc_html_e('Test Connection', 'marn-easy-migrate'); ?></button>
							<span class="wpzm-inline-msg"></span>
						</div>
					</form>
				</div>
			</div>

			<!-- S3-Compatible Storage Card -->
			<div class="wpzm-card">
				<div class="wpzm-header wpzm-header-flex">
					<div>
						<h2>
							<span class="dashicons dashicons-cloud"></span>
							<?php esc_html_e('S3-Compatible Storage', 'marn-easy-migrate'); ?>
							<?php if (WPZM_Storage_Manager::is_provider_configured('s3')): ?>
								<span class="wpzm-badge-stored"><?php esc_html_e('Configured', 'marn-easy-migrate'); ?></span>
							<?php endif; ?>
						</h2>
						<p class="wpzm-header-subtext">
							<?php esc_html_e('Supports Amazon S3, Cloudflare R2, DigitalOcean Spaces, Backblaze B2 (S3 API), Wasabi, and MinIO.', 'marn-easy-migrate'); ?>
						</p>
					</div>
				</div>
				<div class="wpzm-body">
					<form class="wpzm-storage-form" data-provider="s3">
						<div class="wpzm-form-grid">
							<div class="wpzm-form-field">
								<label><?php esc_html_e('Endpoint URL (Leave blank for AWS S3)', 'marn-easy-migrate'); ?></label>
								<input type="url" name="endpoint" value="<?php echo esc_attr($s3_cfg['endpoint'] ?? ''); ?>"
									placeholder="https://s3.us-east-1.amazonaws.com or https://<id>.r2.cloudflarestorage.com" />
							</div>
							<div class="wpzm-form-field">
								<label><?php esc_html_e('Region', 'marn-easy-migrate'); ?></label>
								<input type="text" name="region"
									value="<?php echo esc_attr($s3_cfg['region'] ?? 'us-east-1'); ?>"
									placeholder="us-east-1 (or auto for R2)" />
							</div>
							<div class="wpzm-form-field">
								<label><?php esc_html_e('Bucket Name', 'marn-easy-migrate'); ?></label>
								<input type="text" name="bucket" value="<?php echo esc_attr($s3_cfg['bucket'] ?? ''); ?>"
									placeholder="my-wp-backups" />
							</div>
							<div class="wpzm-form-field">
								<label><?php esc_html_e('Folder Prefix (Optional)', 'marn-easy-migrate'); ?></label>
								<input type="text" name="prefix" value="<?php echo esc_attr($s3_cfg['prefix'] ?? ''); ?>"
									placeholder="wordpress-backups" />
							</div>
							<div class="wpzm-form-field">
								<label><?php esc_html_e('Access Key ID', 'marn-easy-migrate'); ?></label>
								<input type="text" name="access_key"
									value="<?php echo esc_attr($s3_cfg['access_key'] ?? ''); ?>" autocomplete="off" />
							</div>
							<div class="wpzm-form-field">
								<label><?php esc_html_e('Secret Access Key', 'marn-easy-migrate'); ?></label>
								<input type="password" name="secret_key" value=""
									placeholder="<?php echo !empty($s3_cfg['secret_key']) ? esc_attr__('•••••••• (saved — leave blank to keep)', 'marn-easy-migrate') : ''; ?>"
									autocomplete="new-password" />
							</div>
						</div>
						<div class="wpzm-form-actions">
							<button type="submit"
								class="button wpzm-btn-primary"><?php esc_html_e('Save S3 Settings', 'marn-easy-migrate'); ?></button>
							<button type="button" class="button wpzm-btn-outline wpzm-test-storage-btn"
								data-provider="s3"><?php esc_html_e('Test Connection', 'marn-easy-migrate'); ?></button>
							<span class="wpzm-inline-msg"></span>
						</div>
					</form>
				</div>
			</div>

			<!-- WebDAV Storage Card -->
			<div class="wpzm-card">
				<div class="wpzm-header wpzm-header-flex">
					<div>
						<h2>
							<span class="dashicons dashicons-admin-links"></span>
							<?php esc_html_e('WebDAV', 'marn-easy-migrate'); ?>
							<?php if (WPZM_Storage_Manager::is_provider_configured('webdav')): ?>
								<span class="wpzm-badge-stored"><?php esc_html_e('Configured', 'marn-easy-migrate'); ?></span>
							<?php endif; ?>
						</h2>
						<p class="wpzm-header-subtext">
							<?php esc_html_e('Connect to Nextcloud, OwnCloud, pCloud WebDAV, Box WebDAV, or Synology NAS.', 'marn-easy-migrate'); ?>
						</p>
					</div>
				</div>
				<div class="wpzm-body">
					<form class="wpzm-storage-form" data-provider="webdav">
						<div class="wpzm-form-grid">
							<div class="wpzm-form-field wpzm-field-full">
								<label><?php esc_html_e('WebDAV Directory URL', 'marn-easy-migrate'); ?></label>
								<input type="url" name="url" value="<?php echo esc_attr($webdav_cfg['url'] ?? ''); ?>"
									placeholder="https://cloud.example.com/remote.php/dav/files/user/Backups/" />
							</div>
							<div class="wpzm-form-field">
								<label><?php esc_html_e('Username', 'marn-easy-migrate'); ?></label>
								<input type="text" name="username"
									value="<?php echo esc_attr($webdav_cfg['username'] ?? ''); ?>" autocomplete="off" />
							</div>
							<div class="wpzm-form-field">
								<label><?php esc_html_e('Password / App Password', 'marn-easy-migrate'); ?></label>
								<input type="password" name="password" value=""
									placeholder="<?php echo !empty($webdav_cfg['password']) ? esc_attr__('•••••••• (saved — leave blank to keep)', 'marn-easy-migrate') : ''; ?>"
									autocomplete="new-password" />
							</div>
						</div>
						<div class="wpzm-form-actions">
							<button type="submit"
								class="button wpzm-btn-primary"><?php esc_html_e('Save WebDAV Settings', 'marn-easy-migrate'); ?></button>
							<button type="button" class="button wpzm-btn-outline wpzm-test-storage-btn"
								data-provider="webdav"><?php esc_html_e('Test Connection', 'marn-easy-migrate'); ?></button>
							<span class="wpzm-inline-msg"></span>
						</div>
					</form>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Common Progress / Status / Success Modal.
	 *
	 * @return void
	 */
	private function render_modal()
	{
		?>
		<div id="wpzm-modal" class="wpzm-modal-backdrop" style="display:none;">
			<div class="wpzm-modal-dialog">
				<div class="wpzm-modal-header">
					<h3 id="wpzm-modal-title"><?php esc_html_e('In Progress...', 'marn-easy-migrate'); ?></h3>
				</div>
				<div class="wpzm-modal-body">
					<!-- Progress Mode -->
					<div id="wpzm-modal-progress-section">
						<div class="wpzm-progress-bar-container" id="wpzm-progress-bar-container">
							<div id="wpzm-progress-bar" class="wpzm-progress-bar" style="width: 0%;"></div>
						</div>
						<p id="wpzm-modal-status" class="wpzm-modal-status">
							<?php esc_html_e('Processing...', 'marn-easy-migrate'); ?></p>
						<p id="wpzm-modal-substatus" class="wpzm-modal-substatus">
							<?php esc_html_e('Please do not close this window until the process completes.', 'marn-easy-migrate'); ?>
						</p>
					</div>

					<!-- Success Box for Server-Stored Export -->
					<div id="wpzm-modal-success-box" class="wpzm-success-box" style="display:none;">
						<div class="wpzm-success-icon-wrap">
							<span class="dashicons dashicons-yes-alt"></span>
						</div>
						<h4 id="wpzm-success-heading" class="wpzm-success-title">
							<?php esc_html_e('Backup created successfully!', 'marn-easy-migrate'); ?></h4>
						<p class="wpzm-success-subtitle">
							<?php esc_html_e('File has been saved to server backups (no auto download).', 'marn-easy-migrate'); ?>
						</p>

						<div class="wpzm-success-details">
							<div class="wpzm-detail-row">
								<span class="wpzm-detail-label"><?php esc_html_e('File Name:', 'marn-easy-migrate'); ?></span>
								<strong id="wpzm-success-filename" class="wpzm-detail-val">...</strong>
							</div>
							<div class="wpzm-detail-row">
								<span class="wpzm-detail-label"><?php esc_html_e('Size:', 'marn-easy-migrate'); ?></span>
								<span id="wpzm-success-filesize" class="wpzm-size-badge">...</span>
							</div>
							<div class="wpzm-detail-row">
								<span class="wpzm-detail-label"><?php esc_html_e('Status:', 'marn-easy-migrate'); ?></span>
								<span class="wpzm-badge-stored">
									<span class="dashicons dashicons-yes"></span>
									<?php esc_html_e('Saved in Server Backups', 'marn-easy-migrate'); ?>
								</span>
							</div>
						</div>
					</div>

					<!-- Success Box for Restore / Import -->
					<div id="wpzm-modal-restore-success-box" class="wpzm-success-box" style="display:none;">
						<div class="wpzm-success-icon-wrap" style="background:#ecfdf5; border-color:#6ee7b7; color:#059669;">
							<span class="dashicons dashicons-yes-alt"></span>
						</div>
						<h4 id="wpzm-restore-success-heading" class="wpzm-success-title">
							<?php esc_html_e('Data restored successfully!', 'marn-easy-migrate'); ?></h4>
						<p id="wpzm-restore-success-subtitle" class="wpzm-success-subtitle" style="margin-bottom:18px;">
							<?php esc_html_e('Your website files and database have been restored 100% successfully.', 'marn-easy-migrate'); ?>
						</p>

						<div class="wpzm-alert-card wpzm-alert-tip"
							style="text-align:left; margin-bottom:10px; padding:12px 14px; font-size:12.5px;">
							<span class="dashicons dashicons-info" style="font-size:18px; width:18px; height:18px;"></span>
							<div>
								<strong><?php esc_html_e('Recommendations after restore:', 'marn-easy-migrate'); ?></strong>
								<span><?php esc_html_e('URLs updated and caches cleared. If prompted to log in again, please use the administrator username and password from the original source site.', 'marn-easy-migrate'); ?></span>
							</div>
						</div>
					</div>

					<!-- Host Upload Limit Notice Modal -->
					<div id="wpzm-modal-limit-section" style="display:none; text-align:center; padding: 15px 12px 10px;">
						<div
							style="margin: 0 auto 16px; width: 48px; height: 48px; border-radius: 50%; border: 3px solid #ef4444; color: #ef4444; font-size: 28px; font-weight: 700; display: flex; align-items: center; justify-content: center; line-height: 1; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;">
							!
						</div>
						<div id="wpzm-modal-limit-body"
							style="font-size: 13.5px; line-height: 1.8; color: #334155; text-align: left; margin-bottom: 24px;">
							<?php
							$guide_url = 'https://wordpress.org/documentation/article/common-wordpress-errors/#upload-file-exceeds-the-upload-max-filesize-directive-in-php-ini';
							printf(
								/* translators: %s: maximum upload file size */
								esc_html__('Your file is larger than %s, the maximum upload size defined by your host.', 'marn-easy-migrate'),
								esc_html(size_format(wp_max_upload_size()))
							);
							echo '<br>';
							printf(
								/* translators: %s: Unlimited Extension link */
								esc_html__('%s can bypass this maximum!', 'marn-easy-migrate'),
								'<a href="https://marn-easy-migrate.marnstudio.click/" target="_blank" rel="noopener noreferrer" style="color:#2563eb;text-decoration:underline;">' . esc_html__('Unlimited Extension', 'marn-easy-migrate') . '</a>'
							);
							echo '<br>';
							printf(
								/* translators: %s: guide link */
								esc_html__('If you prefer a manual fix, follow our step-by-step guide on %s.', 'marn-easy-migrate'),
								'<a href="' . esc_url($guide_url) . '" target="_blank" rel="noopener noreferrer" style="color:#2563eb;text-decoration:underline;">' . esc_html__('raising your upload limit', 'marn-easy-migrate') . '</a>'
							);
							?>
						</div>
						<div style="text-align: center;">
							<button type="button" class="button wpzm-btn-modal-close wpzm-btn-modal-alert-close">
								<?php esc_html_e('Close', 'marn-easy-migrate'); ?>
							</button>
						</div>
					</div>
				</div>

				<div class="wpzm-modal-footer" id="wpzm-modal-footer" style="display:none;">
					<a href="#" id="wpzm-modal-download-btn" class="button wpzm-btn-modal-download" style="display:none;"
						download>
						<span class="dashicons dashicons-download"></span>
						<span><?php esc_html_e('Download to Computer', 'marn-easy-migrate'); ?></span>
					</a>
					<a href="<?php echo esc_url(admin_url('admin.php?page=marn-easy-migrate-backups')); ?>"
						id="wpzm-modal-backups-btn" class="button wpzm-btn-modal-secondary" style="display:none;">
						<span class="dashicons dashicons-backup"></span>
						<span><?php esc_html_e('Go to Backups List', 'marn-easy-migrate'); ?></span>
					</a>
					<button type="button" id="wpzm-modal-reload-btn" class="button wpzm-btn-primary"
						style="display:none; font-weight:700; padding:6px 18px;">
						<span class="dashicons dashicons-update"></span>
						<span><?php esc_html_e('Done / Refresh Page to Apply', 'marn-easy-migrate'); ?></span>
					</button>
					<button type="button" id="wpzm-modal-close-btn" class="button wpzm-btn-modal-close">
						<?php esc_html_e('Close Window', 'marn-easy-migrate'); ?>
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
	public function ajax_export()
	{
		check_ajax_referer('wpzm_admin_nonce', 'nonce');

		if (!current_user_can(wpzm_required_capability())) {
			self::send_clean_json(false, array('message' => __('Permission denied.', 'marn-easy-migrate')));
		}

		// Surface exact PHP fatal error message to authenticated admins instead of generic WP error page.
		add_filter(
			'wp_php_error_message',
			static function ($message, $error) {
				if (is_array($error) && !empty($error['message'])) {
					$file = !empty($error['file']) ? basename((string) $error['file']) : '';
					$line = isset($error['line']) ? (int) $error['line'] : 0;
					return sprintf(
						/* translators: 1: PHP error message, 2: file basename, 3: line number */
						__('Server PHP Error during export: %1$s (%2$s:%3$d)', 'marn-easy-migrate'),
						wp_strip_all_tags((string) $error['message']),
						$file,
						$line
					);
				}
				return $message;
			},
			999,
			2
		);

		$search_replace = array();
		if (isset($_POST['search_replace']) && is_array($_POST['search_replace'])) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each scalar field is checked with wp_check_invalid_utf8() inside the loop to preserve valid search/replace strings.
			$raw_pairs = wp_unslash($_POST['search_replace']);
			foreach ($raw_pairs as $row) {
				if (is_array($row) && isset($row['search'], $row['replace']) && is_scalar($row['search']) && is_scalar($row['replace'])) {
					$search_replace[] = array(
						'search' => wp_check_invalid_utf8((string) $row['search']),
						'replace' => wp_check_invalid_utf8((string) $row['replace']),
					);
				}
			}
		}

		$options = array(
			'search_replace' => $search_replace,
			'exclude_spam_comments' => !empty($_POST['exclude_spam']),
			'exclude_post_revisions' => !empty($_POST['exclude_revisions']),
			'exclude_media' => !empty($_POST['exclude_media']),
			'exclude_themes' => !empty($_POST['exclude_themes']),
			'exclude_plugins' => !empty($_POST['exclude_plugins']),
		);

		$exporter = new WPZM_Exporter();
		$result = $exporter->export($options);

		if (!empty($result['success'])) {
			self::send_clean_json(true, $result);
		} else {
			self::send_clean_json(false, $result);
		}
	}

	/**
	 * AJAX handler for uploading an existing local backup archive to a configured remote storage.
	 *
	 * Runs as a separate request after wpzm_export so remote transfers get a fresh PHP execution timeout.
	 *
	 * @return void
	 */
	public function ajax_upload_remote()
	{
		if (function_exists('ignore_user_abort')) {
			@ignore_user_abort(true);
		}
		if (function_exists('set_time_limit')) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
			@set_time_limit(0);
		}
		if (function_exists('wp_raise_memory_limit')) {
			wp_raise_memory_limit('admin');
		}
		if (function_exists('session_status') && PHP_SESSION_ACTIVE === session_status()) {
			@session_write_close();
		}

		check_ajax_referer('wpzm_admin_nonce', 'nonce');

		if (!current_user_can(wpzm_required_capability())) {
			self::send_clean_json(false, array('message' => __('Permission denied.', 'marn-easy-migrate')));
		}

		$destination = (isset($_POST['destination']) && is_scalar($_POST['destination'])) ? sanitize_key(wp_unslash($_POST['destination'])) : '';
		$filename = (isset($_POST['file']) && is_scalar($_POST['file'])) ? sanitize_file_name(wp_unslash($_POST['file'])) : '';

		if ('' === $destination || '' === $filename || !str_ends_with(strtolower($filename), '.zip')) {
			self::send_clean_json(false, array('message' => __('Invalid remote upload parameters.', 'marn-easy-migrate')));
		}

		$backup_dir = wpzm_get_backup_dir();
		$target = trailingslashit($backup_dir) . $filename;
		$real_backup_dir = realpath($backup_dir);
		$real_target = realpath($target);

		if (
			!$real_backup_dir ||
			!$real_target ||
			0 !== strpos(wp_normalize_path($real_target), trailingslashit(wp_normalize_path($real_backup_dir))) ||
			!is_file($real_target) ||
			is_link($target)
		) {
			self::send_clean_json(false, array('message' => __('Local backup file does not exist.', 'marn-easy-migrate')));
		}

		$provider = WPZM_Storage_Manager::get_provider($destination);
		$config = WPZM_Storage_Manager::get_provider_config($destination);
		if (!$provider || !$provider->is_configured($config)) {
			self::send_clean_json(false, array('message' => __('Backup saved locally, but the selected remote storage is not configured.', 'marn-easy-migrate')));
		}

		// Surface exact PHP fatal error message to authenticated admins instead of generic WP error page.
		add_filter(
			'wp_php_error_message',
			static function ($message, $error) {
				if (is_array($error) && !empty($error['message'])) {
					return sprintf(
						/* translators: 1: PHP error message, 2: line number */
						__('Server PHP Error during remote upload: %1$s (line %2$d)', 'marn-easy-migrate'),
						wp_strip_all_tags((string) $error['message']),
						isset($error['line']) ? (int) $error['line'] : 0
					);
				}
				return $message;
			},
			999,
			2
		);

		$offset = (isset($_POST['offset']) && is_numeric($_POST['offset'])) ? max(0, (int) $_POST['offset']) : 0;

		try {
			if (method_exists($provider, 'upload_chunk')) {
				$upload_res = $provider->upload_chunk($real_target, $filename, $offset, 8 * 1024 * 1024, $config);
			} else {
				$upload_res = $provider->upload($real_target, $filename, $config);
				if (!empty($upload_res['success'])) {
					$upload_res['done'] = true;
				}
			}
		} catch (Throwable $e) {
			self::send_clean_json(
				false,
				array(
					'message' => sprintf(
						/* translators: %s: error message */
						__('Backup saved locally, but remote upload encountered an error: %s', 'marn-easy-migrate'),
						$e->getMessage()
					),
				)
			);
		}

		if (empty($upload_res['success'])) {
			self::send_clean_json(
				false,
				array(
					'message' => sprintf(
						/* translators: %s: remote upload error message */
						__('Backup saved locally, but remote upload failed: %s', 'marn-easy-migrate'),
						!empty($upload_res['message']) ? $upload_res['message'] : __('Unknown error', 'marn-easy-migrate')
					),
				)
			);
		}

		$is_done = !isset($upload_res['done']) || !empty($upload_res['done']);
		self::send_clean_json(
			true,
			array(
				'done'               => $is_done,
				'next_offset'        => isset($upload_res['next_offset']) ? (int) $upload_res['next_offset'] : 0,
				'total_size'         => isset($upload_res['total_size']) ? (int) $upload_res['total_size'] : 0,
				'percent'            => isset($upload_res['percent']) ? (int) $upload_res['percent'] : 100,
				'uploaded_formatted' => isset($upload_res['uploaded_formatted']) ? (string) $upload_res['uploaded_formatted'] : '',
				'total_formatted'    => isset($upload_res['total_formatted']) ? (string) $upload_res['total_formatted'] : '',
				'remote_uploaded'    => $is_done,
				'remote_label'       => $provider->get_label(),
				'remote_message'     => isset($upload_res['message']) ? (string) $upload_res['message'] : '',
			)
		);
	}

	/**
	 * AJAX handler to check if a background export is actively running or recently completed.
	 *
	 * @return void
	 */
	public function ajax_check_export_status()
	{
		check_ajax_referer('wpzm_admin_nonce', 'nonce');

		if (!current_user_can(wpzm_required_capability())) {
			self::send_clean_json(false, array('message' => __('Permission denied.', 'marn-easy-migrate')));
		}

		$backup_dir = wpzm_get_backup_dir();
		if (!is_dir($backup_dir)) {
			self::send_clean_json(true, array('status' => 'idle'));
		}

		$files = @scandir($backup_dir);
		if (false === $files) {
			self::send_clean_json(true, array('status' => 'idle'));
		}

		$has_active_tmp = false;
		$tmp_size = 0;
		$latest_zip = null;
		$latest_mtime = 0;
		$locked_filename = null;
		$has_active_lock = false;

		$lock_data = get_option('wpzm_export_active');
		if (is_array($lock_data) && !empty($lock_data['started_at']) && ((time() - (int) $lock_data['started_at']) < 1800)) {
			$has_active_lock = true;
			if (!empty($lock_data['filename']) && is_string($lock_data['filename'])) {
				$locked_filename = sanitize_file_name($lock_data['filename']);
			}
		}

		foreach ($files as $f) {
			if ('.' === $f || '..' === $f) {
				continue;
			}
			$path = $backup_dir . '/' . $f;
			if (!is_file($path)) {
				continue;
			}

			$f_lower = strtolower($f);
			if (0 === strpos($f_lower, 'pclzip-') || str_ends_with($f_lower, '.tmp')) {
				$mtime = filemtime($path);
				if ((time() - $mtime) < 300) {
					$has_active_tmp = true;
					$tmp_size += (int) filesize($path);
				}
			}

			if (str_ends_with($f_lower, '.zip')) {
				$mtime = filemtime($path);
				if ($mtime > $latest_mtime) {
					$latest_mtime = $mtime;
					$latest_zip = $f;
				}
			}
		}

		$has_export_dir = false;
		foreach ($files as $f) {
			if (0 === strpos($f, 'tmp_export_')) {
				$path = $backup_dir . '/' . $f;
				if (is_dir($path) && ((time() - filemtime($path)) < 600)) {
					$has_export_dir = true;
					break;
				}
			}
		}

		if ($has_active_lock || $has_active_tmp || $has_export_dir) {
			$target_zip = ($locked_filename && file_exists($backup_dir . '/' . $locked_filename)) ? $locked_filename : $latest_zip;
			$zip_size = 0;
			if ($target_zip && file_exists($backup_dir . '/' . $target_zip)) {
				clearstatcache(true, $backup_dir . '/' . $target_zip);
				$zip_size = (int) filesize($backup_dir . '/' . $target_zip);
			}
			$total_current = max($tmp_size, $zip_size);

			self::send_clean_json(
				true,
				array(
					'status' => 'running',
					'filename' => $target_zip,
					'filesize' => size_format($total_current, 2),
					'filesize_raw' => $total_current,
				)
			);
		}

		if ($latest_zip && ((time() - $latest_mtime) < 900)) {
			clearstatcache(true, $backup_dir . '/' . $latest_zip);
			$filesize = (int) filesize($backup_dir . '/' . $latest_zip);
			self::send_clean_json(
				true,
				array(
					'status' => 'done',
					'filename' => $latest_zip,
					'filesize' => size_format($filesize, 2),
					'filesize_raw' => $filesize,
					'download_url' => WPZM_Backup_Manager::get_backup_url($latest_zip),
				)
			);
		}

		self::send_clean_json(true, array('status' => 'idle'));
	}

	/**
	 * AJAX handler for uploading and importing a ZIP backup.
	 *
	 * @return void
	 */
	public function ajax_upload_import()
	{
		if (function_exists('wp_raise_memory_limit')) {
			wp_raise_memory_limit('admin');
		}

		check_ajax_referer('wpzm_admin_nonce', 'nonce');

		if (!current_user_can(wpzm_required_capability())) {
			self::send_clean_json(false, array('message' => __('Permission denied.', 'marn-easy-migrate')));
		}

		if (!wpzm_can_import()) {
			self::send_clean_json(false, array('message' => __('Import is disabled because DISALLOW_FILE_MODS is enabled on this site.', 'marn-easy-migrate')));
		}

		if (empty($_FILES['backup_file']) || !is_array($_FILES['backup_file']) || empty($_FILES['backup_file']['tmp_name']) || !isset($_FILES['backup_file']['name']) || !is_scalar($_FILES['backup_file']['name'])) {
			self::send_clean_json(false, array('message' => __('No file was uploaded.', 'marn-easy-migrate')));
		}

		$file = $_FILES['backup_file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if (!empty($file['error'])) {
			self::send_clean_json(false, array('message' => __('File upload error occurred.', 'marn-easy-migrate')));
		}

		$filename = sanitize_file_name(wp_unslash((string) $file['name']));
		if (!str_ends_with(strtolower($filename), '.zip')) {
			self::send_clean_json(false, array('message' => __('Only standard .ZIP backup archives are accepted.', 'marn-easy-migrate')));
		}

		// Verify ZIP signature ("PK\x03\x04") instead of trusting the extension.
		$magic = '';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fh = @fopen($file['tmp_name'], 'rb');
		if ($fh) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$magic = fread($fh, 4);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose($fh);
		}
		if ("PK\x03\x04" !== $magic) {
			self::send_clean_json(false, array('message' => __('Only standard .ZIP backup archives are accepted.', 'marn-easy-migrate')));
		}

		// Pre-flight check: verify this ZIP contains WordPress backup contents (database.sql or package.json).
		$is_valid_backup = false;
		if (class_exists('ZipArchive')) {
			$zip = new ZipArchive();
			if (true === $zip->open($file['tmp_name'])) {
				if (false !== $zip->locateName('database.sql') || false !== $zip->locateName('package.json')) {
					$is_valid_backup = true;
				}
				$zip->close();
			}
		} elseif (class_exists('WPZM_Zip_Reader')) {
			$reader = new WPZM_Zip_Reader($file['tmp_name']);
			if ($reader->open()) {
				$entries = $reader->get_entries();
				if (isset($entries['database.sql']) || isset($entries['package.json'])) {
					$is_valid_backup = true;
				}
				$reader->close();
			}
		} else {
			$is_valid_backup = true;
		}

		if (!$is_valid_backup) {
			self::send_clean_json(
				false,
				array(
					'message' => __("Selected file is not a valid website backup (database.sql or package.json not found inside the .zip).\n\nIf you want to install or update a plugin, please go to Plugins -> Add New in WordPress admin.", 'marn-easy-migrate'),
				)
			);
		}

		// Move to backups folder under an unguessable name.
		$backup_dir = wpzm_get_backup_dir();
		$filename = substr($filename, 0, -4) . '-' . strtolower(wp_generate_password(12, false)) . '.zip';
		$target = trailingslashit($backup_dir) . $filename;

		if (!function_exists('WP_Filesystem')) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		WP_Filesystem();
		global $wp_filesystem;
		$moved = false;
		if ($wp_filesystem) {
			$moved = $wp_filesystem->move($file['tmp_name'], $target, true);
		}
		if (!$moved) {
			if (@copy($file['tmp_name'], $target)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
				wp_delete_file($file['tmp_name']);
				$moved = true;
			}
		}

		if (!$moved) {
			self::send_clean_json(false, array('message' => __('Failed to save uploaded backup file.', 'marn-easy-migrate')));
		}

		// Execute import.
		WPZM_Importer::clear_progress();
		$importer = new WPZM_Importer();
		$res = $importer->import($target);

		if (!empty($res['success'])) {
			self::send_clean_json(true, $res);
		} else {
			self::send_clean_json(false, $res);
		}
	}

	/**
	 * AJAX handler for restoring an existing backup file.
	 *
	 * @return void
	 */
	public function ajax_restore_backup()
	{
		if (function_exists('wp_raise_memory_limit')) {
			wp_raise_memory_limit('admin');
		}

		check_ajax_referer('wpzm_admin_nonce', 'nonce');

		if (!current_user_can(wpzm_required_capability())) {
			self::send_clean_json(false, array('message' => __('Permission denied.', 'marn-easy-migrate')));
		}

		if (!wpzm_can_import()) {
			self::send_clean_json(false, array('message' => __('Import is disabled because DISALLOW_FILE_MODS is enabled on this site.', 'marn-easy-migrate')));
		}

		$filename = (isset($_POST['file']) && is_scalar($_POST['file'])) ? sanitize_file_name(wp_unslash($_POST['file'])) : '';
		if (empty($filename) || !str_ends_with(strtolower($filename), '.zip')) {
			self::send_clean_json(false, array('message' => __('Invalid backup filename.', 'marn-easy-migrate')));
		}

		$backup_dir = wpzm_get_backup_dir();
		$target = trailingslashit($backup_dir) . $filename;
		$real_backup_dir = realpath($backup_dir);
		$real_target = realpath($target);

		if (
			!$real_backup_dir ||
			!$real_target ||
			0 !== strpos(wp_normalize_path($real_target), trailingslashit(wp_normalize_path($real_backup_dir))) ||
			!is_file($real_target) ||
			is_link($target)
		) {
			self::send_clean_json(false, array('message' => __('Backup file does not exist.', 'marn-easy-migrate')));
		}

		// Verify ZIP signature ("PK\x03\x04").
		$magic = '';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fh = @fopen($real_target, 'rb');
		if ($fh) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$magic = fread($fh, 4);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose($fh);
		}
		if ("PK\x03\x04" !== $magic) {
			self::send_clean_json(false, array('message' => __('Only standard .ZIP backup archives are accepted.', 'marn-easy-migrate')));
		}

		// Pre-flight check: verify this ZIP contains WordPress backup contents (database.sql or package.json).
		$is_valid_backup = false;
		if (class_exists('ZipArchive')) {
			$zip = new ZipArchive();
			if (true === $zip->open($real_target)) {
				if (false !== $zip->locateName('database.sql') || false !== $zip->locateName('package.json')) {
					$is_valid_backup = true;
				}
				$zip->close();
			}
		} elseif (class_exists('WPZM_Zip_Reader')) {
			$reader = new WPZM_Zip_Reader($real_target);
			if ($reader->open()) {
				$entries = $reader->get_entries();
				if (isset($entries['database.sql']) || isset($entries['package.json'])) {
					$is_valid_backup = true;
				}
				$reader->close();
			}
		} else {
			$is_valid_backup = true;
		}

		if (!$is_valid_backup) {
			self::send_clean_json(
				false,
				array(
					'message' => __("Selected file is not a valid website backup (database.sql or package.json not found inside the .zip).\n\nIf you want to install or update a plugin, please go to Plugins -> Add New in WordPress admin.", 'marn-easy-migrate'),
				)
			);
		}

		WPZM_Importer::clear_progress();
		$importer = new WPZM_Importer();
		$res = $importer->import($real_target);

		if (!empty($res['success'])) {
			self::send_clean_json(true, $res);
		} else {
			self::send_clean_json(false, $res);
		}
	}

	/**
	 * AJAX handler to delete a backup file.
	 *
	 * @return void
	 */
	public function ajax_delete_backup()
	{
		check_ajax_referer('wpzm_admin_nonce', 'nonce');

		if (!current_user_can(wpzm_required_capability())) {
			self::send_clean_json(false, array('message' => __('Permission denied.', 'marn-easy-migrate')));
		}

		$filename = (isset($_POST['file']) && is_scalar($_POST['file'])) ? sanitize_file_name(wp_unslash($_POST['file'])) : '';
		if (empty($filename)) {
			self::send_clean_json(false, array('message' => __('Invalid file name.', 'marn-easy-migrate')));
		}

		$deleted = WPZM_Backup_Manager::delete_backup($filename);
		if ($deleted) {
			self::send_clean_json(true, array('message' => __('Backup deleted successfully.', 'marn-easy-migrate')));
		} else {
			self::send_clean_json(false, array('message' => __('Could not delete backup file.', 'marn-easy-migrate')));
		}
	}

	/**
	 * AJAX handler to fetch current list of backups.
	 *
	 * @return void
	 */
	public function ajax_get_backups()
	{
		check_ajax_referer('wpzm_admin_nonce', 'nonce');

		if (!current_user_can(wpzm_required_capability())) {
			self::send_clean_json(false, array('message' => __('Permission denied.', 'marn-easy-migrate')));
		}

		$backups = WPZM_Backup_Manager::get_backups();
		self::send_clean_json(true, array('backups' => $backups));
	}

	/**
	 * Handle streaming download for a backup.
	 *
	 * @return void
	 */
	public function handle_download_backup()
	{
		if (!current_user_can(wpzm_required_capability())) {
			wp_die(esc_html__('Unauthorized.', 'marn-easy-migrate'));
		}

		$filename = (isset($_GET['file']) && is_scalar($_GET['file'])) ? sanitize_file_name(wp_unslash($_GET['file'])) : '';
		check_admin_referer('wpzm_download_' . $filename);

		WPZM_Backup_Manager::stream_download($filename);
	}

	/**
	 * AJAX handler for polling live import progress.
	 *
	 * @return void
	 */
	public function ajax_import_progress()
	{
		check_ajax_referer('wpzm_admin_nonce', 'nonce');

		if (!current_user_can(wpzm_required_capability())) {
			self::send_clean_json(false, array('message' => __('Permission denied.', 'marn-easy-migrate')));
		}

		$progress = WPZM_Importer::get_progress();
		self::send_clean_json(true, $progress);
	}

	/**
	 * Sanitize incoming storage provider settings from POST.
	 *
	 * @param string $provider_id Provider slug.
	 * @return array
	 */
	private function read_storage_post_config($provider_id)
	{
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by caller via check_ajax_referer().
		$get_text = static function ($key) {
			return (isset($_POST[$key]) && is_scalar($_POST[$key])) ? sanitize_text_field(wp_unslash((string) $_POST[$key])) : '';
		};
		$get_raw = static function ($key) {
			return (isset($_POST[$key]) && is_scalar($_POST[$key])) ? wp_unslash((string) $_POST[$key]) : '';
		};

		if ('ftp' === $provider_id) {
			return array(
				'host' => $get_text('host'),
				'port' => !empty($_POST['port']) ? (int) $_POST['port'] : 21,
				'username' => $get_text('username'),
				'password' => $get_raw('password'),
				'remote_path' => $get_text('remote_path'),
				'use_ssl' => !empty($_POST['use_ssl']) ? 1 : 0,
				'passive' => !empty($_POST['passive']) ? 1 : 0,
			);
		}

		if ('s3' === $provider_id) {
			$raw_ep = trim($get_text('endpoint'));
			if ('' !== $raw_ep && 0 !== stripos($raw_ep, 'http://') && 0 !== stripos($raw_ep, 'https://')) {
				$raw_ep = 'https://' . $raw_ep;
			}
			return array(
				'endpoint' => '' !== $raw_ep ? esc_url_raw($raw_ep) : '',
				'region' => $get_text('region'),
				'bucket' => $get_text('bucket'),
				'prefix' => $get_text('prefix'),
				'access_key' => $get_text('access_key'),
				'secret_key' => $get_raw('secret_key'),
			);
		}

		if ('webdav' === $provider_id) {
			return array(
				'url' => esc_url_raw($get_text('url')),
				'username' => $get_text('username'),
				'password' => $get_raw('password'),
			);
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return array();
	}

	/**
	 * AJAX handler to save remote storage settings.
	 *
	 * @return void
	 */
	public function ajax_save_storage()
	{
		check_ajax_referer('wpzm_admin_nonce', 'nonce');

		if (!current_user_can(wpzm_required_capability())) {
			self::send_clean_json(false, array('message' => __('Permission denied.', 'marn-easy-migrate')));
		}

		$provider_id = (isset($_POST['provider']) && is_scalar($_POST['provider'])) ? sanitize_key(wp_unslash($_POST['provider'])) : '';
		$provider = WPZM_Storage_Manager::get_provider($provider_id);
		if (!$provider) {
			self::send_clean_json(false, array('message' => __('Invalid storage provider.', 'marn-easy-migrate')));
		}

		$config = $this->read_storage_post_config($provider_id);
		WPZM_Storage_Manager::save_provider_config($provider_id, $config);

		self::send_clean_json(true, array('message' => __('Storage settings saved successfully.', 'marn-easy-migrate')));
	}

	/**
	 * AJAX handler to test remote storage connection.
	 *
	 * @return void
	 */
	public function ajax_test_storage()
	{
		check_ajax_referer('wpzm_admin_nonce', 'nonce');

		if (!current_user_can(wpzm_required_capability())) {
			self::send_clean_json(false, array('message' => __('Permission denied.', 'marn-easy-migrate')));
		}

		$provider_id = (isset($_POST['provider']) && is_scalar($_POST['provider'])) ? sanitize_key(wp_unslash($_POST['provider'])) : '';
		$provider = WPZM_Storage_Manager::get_provider($provider_id);
		if (!$provider) {
			self::send_clean_json(false, array('message' => __('Invalid storage provider.', 'marn-easy-migrate')));
		}

		$saved = WPZM_Storage_Manager::get_provider_config($provider_id);
		$posted = $this->read_storage_post_config($provider_id);
		foreach (array('password', 'secret_key') as $secret_key) {
			if (isset($posted[$secret_key]) && '' === $posted[$secret_key] && !empty($saved[$secret_key])) {
				$posted[$secret_key] = $saved[$secret_key];
			}
		}

		$res = $provider->test_connection($posted);
		self::send_clean_json(!empty($res['success']), $res);
	}

	/**
	 * AJAX handler to list .zip files from a configured remote storage provider.
	 *
	 * @return void
	 */
	public function ajax_storage_list_files()
	{
		check_ajax_referer('wpzm_admin_nonce', 'nonce');

		if (!current_user_can(wpzm_required_capability())) {
			self::send_clean_json(false, array('message' => __('Permission denied.', 'marn-easy-migrate')));
		}

		$provider_id = (isset($_POST['provider']) && is_scalar($_POST['provider'])) ? sanitize_key(wp_unslash($_POST['provider'])) : '';
		$provider = WPZM_Storage_Manager::get_provider($provider_id);
		if (!$provider) {
			self::send_clean_json(false, array('message' => __('Invalid storage provider.', 'marn-easy-migrate')));
		}

		$config = WPZM_Storage_Manager::get_provider_config($provider_id);
		if (!$provider->is_configured($config)) {
			self::send_clean_json(false, array('message' => __('Please configure this storage provider in the Storage tab first.', 'marn-easy-migrate')));
		}

		$res = $provider->list_files($config);
		self::send_clean_json(!empty($res['success']), $res);
	}

	/**
	 * AJAX handler to download a remote backup file and restore it.
	 *
	 * @return void
	 */
	public function ajax_storage_import()
	{
		if (function_exists('wp_raise_memory_limit')) {
			wp_raise_memory_limit('admin');
		}

		check_ajax_referer('wpzm_admin_nonce', 'nonce');

		if (!current_user_can(wpzm_required_capability())) {
			self::send_clean_json(false, array('message' => __('Permission denied.', 'marn-easy-migrate')));
		}

		if (!wpzm_can_import()) {
			self::send_clean_json(false, array('message' => __('Import is disabled because DISALLOW_FILE_MODS is enabled on this site.', 'marn-easy-migrate')));
		}

		$provider_id = (isset($_POST['provider']) && is_scalar($_POST['provider'])) ? sanitize_key(wp_unslash($_POST['provider'])) : '';
		$remote_file = (isset($_POST['remote_file']) && is_scalar($_POST['remote_file'])) ? sanitize_text_field(wp_unslash($_POST['remote_file'])) : '';

		$provider = WPZM_Storage_Manager::get_provider($provider_id);
		if (
			!$provider ||
			'' === $remote_file ||
			false !== strpos($remote_file, "\0") ||
			in_array('..', explode('/', str_replace('\\', '/', $remote_file)), true) ||
			!str_ends_with(strtolower($remote_file), '.zip')
		) {
			self::send_clean_json(false, array('message' => __('Invalid remote backup selection.', 'marn-easy-migrate')));
		}

		$config = WPZM_Storage_Manager::get_provider_config($provider_id);
		if (!$provider->is_configured($config)) {
			self::send_clean_json(false, array('message' => __('Storage provider is not configured.', 'marn-easy-migrate')));
		}

		$backup_dir = wpzm_get_backup_dir();
		$base_name = sanitize_file_name(basename($remote_file));
		$local_name = substr($base_name, 0, -4) . '-' . strtolower(wp_generate_password(12, false)) . '.zip';
		$local_path = trailingslashit($backup_dir) . $local_name;

		WPZM_Importer::clear_progress();
		WPZM_Importer::update_progress('downloading', 10, __('Downloading backup from remote storage...', 'marn-easy-migrate'));

		$dl = $provider->download($remote_file, $local_path, $config);
		if (empty($dl['success']) || !file_exists($local_path)) {
			WPZM_Importer::update_progress('error', 0, $dl['message'] ?? __('Download failed.', 'marn-easy-migrate'));
			self::send_clean_json(false, array('message' => $dl['message'] ?? __('Download failed.', 'marn-easy-migrate')));
		}

		$this->verify_and_run_import($local_path);
	}

	/**
	 * AJAX handler to download a .zip backup from a direct HTTP/HTTPS URL and restore it.
	 *
	 * @return void
	 */
	public function ajax_import_url()
	{
		if (function_exists('wp_raise_memory_limit')) {
			wp_raise_memory_limit('admin');
		}

		check_ajax_referer('wpzm_admin_nonce', 'nonce');

		if (!current_user_can(wpzm_required_capability())) {
			self::send_clean_json(false, array('message' => __('Permission denied.', 'marn-easy-migrate')));
		}

		if (!wpzm_can_import()) {
			self::send_clean_json(false, array('message' => __('Import is disabled because DISALLOW_FILE_MODS is enabled on this site.', 'marn-easy-migrate')));
		}

		$url = (isset($_POST['url']) && is_scalar($_POST['url'])) ? esc_url_raw(trim(wp_unslash((string) $_POST['url']))) : '';
		if ('' === $url || !wp_http_validate_url($url)) {
			self::send_clean_json(false, array('message' => __('Please enter a valid, publicly accessible HTTP/HTTPS URL.', 'marn-easy-migrate')));
		}

		$backup_dir = wpzm_get_backup_dir();
		$local_name = 'url-import-' . gmdate('Ymd-His') . '-' . strtolower(wp_generate_password(12, false)) . '.zip';
		$local_path = trailingslashit($backup_dir) . $local_name;

		WPZM_Importer::clear_progress();
		WPZM_Importer::update_progress('downloading', 10, __('Downloading backup archive from URL...', 'marn-easy-migrate'));

		$res = wp_safe_remote_get(
			$url,
			array(
				'stream' => true,
				'filename' => $local_path,
				'timeout' => 300,
			)
		);

		if (is_wp_error($res)) {
			if (file_exists($local_path)) {
				wp_delete_file($local_path);
			}
			WPZM_Importer::update_progress('error', 0, $res->get_error_message());
			self::send_clean_json(false, array('message' => $res->get_error_message()));
		}

		$code = (int) wp_remote_retrieve_response_code($res);
		if ($code < 200 || $code >= 300 || !file_exists($local_path) || filesize($local_path) <= 0) {
			if (file_exists($local_path)) {
				wp_delete_file($local_path);
			}
			$msg = sprintf(
				/* translators: %d: HTTP status code */
				__('Failed to download backup from URL (HTTP %d).', 'marn-easy-migrate'),
				$code
			);
			WPZM_Importer::update_progress('error', 0, $msg);
			self::send_clean_json(false, array('message' => $msg));
		}

		$this->verify_and_run_import($local_path);
	}

	/**
	 * Verify ZIP magic bytes and contents, then execute WPZM_Importer.
	 *
	 * @param string $local_path Path to downloaded .zip archive.
	 * @return void
	 */
	private function verify_and_run_import($local_path)
	{
		$magic = '';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fh = @fopen($local_path, 'rb');
		if ($fh) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$magic = fread($fh, 4);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose($fh);
		}

		if ("PK\x03\x04" !== $magic) {
			wp_delete_file($local_path);
			$msg = __('Downloaded file is not a valid .ZIP backup archive.', 'marn-easy-migrate');
			WPZM_Importer::update_progress('error', 0, $msg);
			self::send_clean_json(false, array('message' => $msg));
		}

		// Pre-flight check: verify this ZIP contains WordPress backup contents (database.sql or package.json).
		$is_valid_backup = false;
		if (class_exists('ZipArchive')) {
			$zip = new ZipArchive();
			if (true === $zip->open($local_path)) {
				if (false !== $zip->locateName('database.sql') || false !== $zip->locateName('package.json')) {
					$is_valid_backup = true;
				}
				$zip->close();
			}
		} elseif (class_exists('WPZM_Zip_Reader')) {
			$reader = new WPZM_Zip_Reader($local_path);
			if ($reader->open()) {
				$entries = $reader->get_entries();
				if (isset($entries['database.sql']) || isset($entries['package.json'])) {
					$is_valid_backup = true;
				}
				$reader->close();
			}
		} else {
			$is_valid_backup = true;
		}

		if (!$is_valid_backup) {
			wp_delete_file($local_path);
			$msg = __('Downloaded archive is not a valid website backup (database.sql or package.json not found inside the .zip).', 'marn-easy-migrate');
			WPZM_Importer::update_progress('error', 0, $msg);
			self::send_clean_json(false, array('message' => $msg));
		}

		$importer = new WPZM_Importer();
		$res = $importer->import($local_path);

		if (!empty($res['success'])) {
			self::send_clean_json(true, $res);
		} else {
			self::send_clean_json(false, $res);
		}
	}

	/**
	 * AJAX handler to save scheduled backup settings.
	 *
	 * @return void
	 */
	public function ajax_save_schedule()
	{
		check_ajax_referer('wpzm_admin_nonce', 'nonce');

		if (!current_user_can(wpzm_required_capability())) {
			self::send_clean_json(false, array('message' => __('Permission denied.', 'marn-easy-migrate')));
		}

		$raw = array(
			'enabled' => !empty($_POST['enabled']),
			'frequency' => isset($_POST['frequency']) && is_scalar($_POST['frequency']) ? sanitize_key(wp_unslash($_POST['frequency'])) : 'daily',
			'day_of_week' => isset($_POST['day_of_week']) ? (int) $_POST['day_of_week'] : 0,
			'time' => isset($_POST['time']) && is_scalar($_POST['time']) ? sanitize_text_field(wp_unslash($_POST['time'])) : '03:00',
			'retention' => isset($_POST['retention']) ? (int) $_POST['retention'] : 5,
			'destination' => isset($_POST['destination']) && is_scalar($_POST['destination']) ? sanitize_key(wp_unslash($_POST['destination'])) : 'local',
			'delete_local_after' => !empty($_POST['delete_local_after']),
			'exclude_spam' => !empty($_POST['exclude_spam']),
			'exclude_revisions' => !empty($_POST['exclude_revisions']),
			'exclude_media' => !empty($_POST['exclude_media']),
			'exclude_themes' => !empty($_POST['exclude_themes']),
			'exclude_plugins' => !empty($_POST['exclude_plugins']),
			'notify_mode' => isset($_POST['notify_mode']) && is_scalar($_POST['notify_mode']) ? sanitize_key(wp_unslash($_POST['notify_mode'])) : 'error',
			'notify_email' => isset($_POST['notify_email']) && is_scalar($_POST['notify_email']) ? sanitize_email(wp_unslash($_POST['notify_email'])) : '',
		);

		WPZM_Scheduler::save_settings($raw);
		$next_run = WPZM_Scheduler::get_next_run();

		self::send_clean_json(
			true,
			array(
				'message' => __('Schedule settings saved.', 'marn-easy-migrate'),
				'next_run' => $next_run ? wp_date('Y-m-d H:i:s (T)', $next_run) : '',
				'enabled' => (bool) $next_run,
			)
		);
	}

	/**
	 * AJAX handler to manually trigger a scheduled backup run immediately.
	 *
	 * @return void
	 */
	public function ajax_run_schedule_now()
	{
		check_ajax_referer('wpzm_admin_nonce', 'nonce');

		if (!current_user_can(wpzm_required_capability())) {
			self::send_clean_json(false, array('message' => __('Permission denied.', 'marn-easy-migrate')));
		}

		$res = WPZM_Scheduler::run_scheduled_backup();
		self::send_clean_json(!empty($res['success']), $res);
	}
}
