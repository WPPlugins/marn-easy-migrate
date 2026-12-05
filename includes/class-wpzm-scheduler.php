<?php
/**
 * Scheduled Backups (WP-Cron) with Retention Policy and Remote Storage Offload.
 *
 * @package Marn_Easy_Migrate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class WPZM_Scheduler
 */
class WPZM_Scheduler {

	/**
	 * WP-Cron hook name.
	 */
	const CRON_HOOK = 'wpzm_scheduled_backup_event';

	/**
	 * Option name for schedule settings.
	 */
	const OPTION_SETTINGS = 'wpzm_schedule_settings';

	/**
	 * Option name for schedule execution logs.
	 */
	const OPTION_LOGS = 'wpzm_schedule_logs';

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'register_cron_schedules' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_scheduled_backup' ) );
	}

	/**
	 * Register custom weekly and monthly cron intervals.
	 *
	 * @param array $schedules Existing WP-Cron schedules.
	 * @return array
	 */
	public static function register_cron_schedules( $schedules ) {
		if ( ! isset( $schedules['wpzm_weekly'] ) ) {
			$schedules['wpzm_weekly'] = array(
				'interval' => WEEK_IN_SECONDS,
				'display'  => __( 'Once Weekly (Marn Easy Migrate)', 'marn-easy-migrate' ),
			);
		}
		if ( ! isset( $schedules['wpzm_monthly'] ) ) {
			$schedules['wpzm_monthly'] = array(
				'interval' => 30 * DAY_IN_SECONDS,
				'display'  => __( 'Once Monthly (Marn Easy Migrate)', 'marn-easy-migrate' ),
			);
		}
		return $schedules;
	}

	/**
	 * Get default schedule settings merged with saved option.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$defaults = array(
			'enabled'            => false,
			'frequency'          => 'daily', // daily, wpzm_weekly, wpzm_monthly.
			'day_of_week'        => 0,       // 0 = Sunday .. 6 = Saturday.
			'time'               => '03:00', // HH:MM in site timezone.
			'retention'          => 5,       // Number of auto-* backups to keep (0 = unlimited).
			'destination'        => 'local', // local, ftp, s3, webdav.
			'delete_local_after' => false,
			'exclude_spam'       => true,
			'exclude_revisions'  => false,
			'exclude_media'      => false,
			'exclude_themes'     => false,
			'exclude_plugins'    => false,
			'notify_mode'        => 'error', // off, error, always.
			'notify_email'       => get_option( 'admin_email', '' ),
		);

		$saved = get_option( self::OPTION_SETTINGS, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		return wp_parse_args( $saved, $defaults );
	}

	/**
	 * Save schedule settings and reschedule WP-Cron event.
	 *
	 * @param array $raw Raw settings input.
	 * @return array Saved sanitized settings.
	 */
	public static function save_settings( array $raw ) {
		$allowed_freq = array( 'daily', 'wpzm_weekly', 'wpzm_monthly' );
		$frequency    = isset( $raw['frequency'] ) && in_array( $raw['frequency'], $allowed_freq, true ) ? $raw['frequency'] : 'daily';

		$day_of_week = isset( $raw['day_of_week'] ) ? max( 0, min( 6, (int) $raw['day_of_week'] ) ) : 0;

		$time = isset( $raw['time'] ) && preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', (string) $raw['time'] ) ? (string) $raw['time'] : '03:00';

		$retention = isset( $raw['retention'] ) ? max( 0, min( 100, (int) $raw['retention'] ) ) : 5;

		$destination = isset( $raw['destination'] ) ? sanitize_key( (string) $raw['destination'] ) : 'local';
		if ( 'local' !== $destination && ! WPZM_Storage_Manager::get_provider( $destination ) ) {
			$destination = 'local';
		}

		$allowed_notify = array( 'off', 'error', 'always' );
		$notify_mode    = isset( $raw['notify_mode'] ) && in_array( $raw['notify_mode'], $allowed_notify, true ) ? $raw['notify_mode'] : 'error';
		$notify_email   = isset( $raw['notify_email'] ) ? sanitize_email( (string) $raw['notify_email'] ) : '';
		if ( '' === $notify_email ) {
			$notify_email = get_option( 'admin_email', '' );
		}

		$settings = array(
			'enabled'            => ! empty( $raw['enabled'] ),
			'frequency'          => $frequency,
			'day_of_week'        => $day_of_week,
			'time'               => $time,
			'retention'          => $retention,
			'destination'        => $destination,
			'delete_local_after' => ! empty( $raw['delete_local_after'] ),
			'exclude_spam'       => ! empty( $raw['exclude_spam'] ),
			'exclude_revisions'  => ! empty( $raw['exclude_revisions'] ),
			'exclude_media'      => ! empty( $raw['exclude_media'] ),
			'exclude_themes'     => ! empty( $raw['exclude_themes'] ),
			'exclude_plugins'    => ! empty( $raw['exclude_plugins'] ),
			'notify_mode'        => $notify_mode,
			'notify_email'       => $notify_email,
		);

		update_option( self::OPTION_SETTINGS, $settings, false );
		self::reschedule( $settings );

		return $settings;
	}

	/**
	 * Clear existing WP-Cron event and schedule next run if enabled.
	 *
	 * @param array|null $settings Optional settings array.
	 * @return int|false Next run UTC timestamp or false if disabled.
	 */
	public static function reschedule( $settings = null ) {
		wp_clear_scheduled_hook( self::CRON_HOOK );

		if ( null === $settings ) {
			$settings = self::get_settings();
		}

		if ( empty( $settings['enabled'] ) ) {
			return false;
		}

		$next_ts = self::calculate_first_run_timestamp( $settings );
		wp_schedule_event( $next_ts, $settings['frequency'], self::CRON_HOOK );

		return $next_ts;
	}

	/**
	 * Calculate the next future UTC timestamp for the configured time & weekday in site timezone.
	 *
	 * @param array $settings Schedule settings.
	 * @return int UTC Unix timestamp.
	 */
	private static function calculate_first_run_timestamp( array $settings ) {
		$tz   = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		$now  = new DateTimeImmutable( 'now', $tz );
		$time = explode( ':', (string) $settings['time'] );
		$hour = isset( $time[0] ) ? (int) $time[0] : 3;
		$min  = isset( $time[1] ) ? (int) $time[1] : 0;

		$target = $now->setTime( $hour, $min, 0 );

		if ( 'wpzm_weekly' === $settings['frequency'] ) {
			$target_dow = (int) $settings['day_of_week']; // 0=Sun..6=Sat.
			$cur_dow    = (int) $target->format( 'w' );
			$diff_days  = ( $target_dow - $cur_dow + 7 ) % 7;
			if ( 0 === $diff_days && $target->getTimestamp() <= $now->getTimestamp() + 60 ) {
				$diff_days = 7;
			}
			$target = $target->modify( '+' . $diff_days . ' days' );
		} elseif ( $target->getTimestamp() <= $now->getTimestamp() + 60 ) {
			$target = $target->modify( '+1 day' );
		}

		return $target->getTimestamp();
	}

	/**
	 * Get next scheduled run timestamp.
	 *
	 * @return int|false
	 */
	public static function get_next_run() {
		return wp_next_scheduled( self::CRON_HOOK );
	}

	/**
	 * Get recent execution logs (newest first).
	 *
	 * @return array
	 */
	public static function get_logs() {
		$logs = get_option( self::OPTION_LOGS, array() );
		return is_array( $logs ) ? $logs : array();
	}

	/**
	 * Append a log entry (capped at 15 entries).
	 *
	 * @param array $entry Log data.
	 * @return void
	 */
	private static function append_log( array $entry ) {
		$logs = self::get_logs();
		array_unshift( $logs, $entry );
		$logs = array_slice( $logs, 0, 15 );
		update_option( self::OPTION_LOGS, $logs, false );
	}

	/**
	 * Execute a scheduled backup (invoked by WP-Cron or manual "Run Now" button).
	 *
	 * @return array Result payload.
	 */
	public static function run_scheduled_backup() {
		// Prevent overlapping cron runs.
		if ( get_transient( 'wpzm_schedule_running' ) ) {
			return array(
				'success' => false,
				'message' => __( 'A scheduled backup is already running.', 'marn-easy-migrate' ),
			);
		}
		set_transient( 'wpzm_schedule_running', time(), 1800 );

		try {
			$settings = self::get_settings();
			$options  = array(
				'filename_prefix'        => 'auto',
				'exclude_spam_comments'  => ! empty( $settings['exclude_spam'] ),
				'exclude_post_revisions' => ! empty( $settings['exclude_revisions'] ),
				'exclude_media'          => ! empty( $settings['exclude_media'] ),
				'exclude_themes'         => ! empty( $settings['exclude_themes'] ),
				'exclude_plugins'        => ! empty( $settings['exclude_plugins'] ),
			);

			$exporter = new WPZM_Exporter();
			$result   = $exporter->export( $options );

			$destination    = isset( $settings['destination'] ) ? (string) $settings['destination'] : 'local';
			$dest_label     = __( 'Local Server', 'marn-easy-migrate' );
			$overall_ok     = ! empty( $result['success'] );
			$status_message = isset( $result['message'] ) ? (string) $result['message'] : '';
			$filename       = isset( $result['filename'] ) ? (string) $result['filename'] : '';
			$filesize       = isset( $result['filesize'] ) ? (string) $result['filesize'] : '-';

			// Upload to remote storage if configured.
			if ( $overall_ok && 'local' !== $destination && ! empty( $result['filepath'] ) ) {
				$provider = WPZM_Storage_Manager::get_provider( $destination );
				$config   = WPZM_Storage_Manager::get_provider_config( $destination );

				if ( $provider && $provider->is_configured( $config ) ) {
					$dest_label = $provider->get_label();
					$upload_res = $provider->upload( $result['filepath'], $filename, $config );

					if ( ! empty( $upload_res['success'] ) ) {
						$status_message = $upload_res['message'];
						if ( ! empty( $settings['delete_local_after'] ) && file_exists( $result['filepath'] ) ) {
							wp_delete_file( $result['filepath'] );
						}
					} else {
						$overall_ok     = false;
						$status_message = ! empty( $upload_res['message'] ) ? $upload_res['message'] : __( 'Remote upload failed.', 'marn-easy-migrate' );
					}
				} else {
					$overall_ok     = false;
					$status_message = __( 'Selected remote storage is not configured.', 'marn-easy-migrate' );
				}
			} elseif ( $overall_ok ) {
				$status_message = __( 'Backup created and stored on server.', 'marn-easy-migrate' );
			}

			// Apply retention policy on local auto-* backups.
			$retention = isset( $settings['retention'] ) ? (int) $settings['retention'] : 5;
			if ( $overall_ok && $retention > 0 ) {
				self::enforce_local_retention( $retention );
			}

			self::append_log(
				array(
					'timestamp'   => time(),
					'success'     => $overall_ok,
					'filename'    => $filename,
					'filesize'    => $filesize,
					'destination' => $dest_label,
					'message'     => $status_message,
				)
			);

			self::maybe_send_notification( $settings, $overall_ok, $filename, $filesize, $dest_label, $status_message );

			return array(
				'success'  => $overall_ok,
				'filename' => $filename,
				'filesize' => $filesize,
				'message'  => $status_message,
			);
		} finally {
			delete_transient( 'wpzm_schedule_running' );
		}
	}

	/**
	 * Keep only the newest N scheduled backups (files prefixed with auto-) in local backup directory.
	 *
	 * @param int $keep Number of files to retain.
	 * @return void
	 */
	private static function enforce_local_retention( $keep ) {
		$backups      = WPZM_Backup_Manager::get_backups();
		$auto_backups = array();

		foreach ( $backups as $b ) {
			if ( isset( $b['filename'] ) && 0 === strpos( $b['filename'], 'auto-' ) ) {
				$auto_backups[] = $b;
			}
		}

		if ( count( $auto_backups ) <= $keep ) {
			return;
		}

		$to_delete = array_slice( $auto_backups, $keep );
		foreach ( $to_delete as $old ) {
			if ( ! empty( $old['filename'] ) ) {
				WPZM_Backup_Manager::delete_backup( $old['filename'] );
			}
		}
	}

	/**
	 * Send email notification based on user preference.
	 *
	 * @param array  $settings    Schedule settings.
	 * @param bool   $success     Whether backup succeeded.
	 * @param string $filename    Backup filename.
	 * @param string $filesize    Formatted size.
	 * @param string $destination Destination label.
	 * @param string $message     Status message.
	 * @return void
	 */
	private static function maybe_send_notification( array $settings, $success, $filename, $filesize, $destination, $message ) {
		$mode  = isset( $settings['notify_mode'] ) ? (string) $settings['notify_mode'] : 'off';
		$email = isset( $settings['notify_email'] ) ? sanitize_email( (string) $settings['notify_email'] ) : '';

		if ( 'off' === $mode || '' === $email ) {
			return;
		}
		if ( 'error' === $mode && $success ) {
			return;
		}

		$site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject   = $success
			/* translators: %s: site name */
			? sprintf( __( '[%s] Scheduled Backup Completed', 'marn-easy-migrate' ), $site_name )
			/* translators: %s: site name */
			: sprintf( __( '[%s] Scheduled Backup Failed', 'marn-easy-migrate' ), $site_name );

		$body_lines = array(
			sprintf( 'Site: %s (%s)', $site_name, home_url() ),
			sprintf( 'Status: %s', $success ? 'Success' : 'Failed' ),
			sprintf( 'Destination: %s', $destination ),
		);
		if ( '' !== $filename ) {
			$body_lines[] = sprintf( 'File: %s (%s)', $filename, $filesize );
		}
		if ( '' !== $message ) {
			$body_lines[] = sprintf( 'Details: %s', $message );
		}

		wp_mail( $email, $subject, implode( "\n", $body_lines ) );
	}
}
