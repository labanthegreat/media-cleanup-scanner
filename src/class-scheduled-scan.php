<?php
/**
 * Automated scheduled scanning via WP Cron.
 *
 * @package Jestart\MediaCleanup
 * @since   2.0.0
 */

namespace Jestart\MediaCleanup;

defined( 'ABSPATH' ) || exit;

/**
 * Schedules weekly scans, sends email reports, and auto-trashes old unused items.
 *
 * @since   2.0.0
 * @package Jestart\MediaCleanup
 */
class Scheduled_Scan {

	/**
	 * Cron hook name.
	 *
	 * @since 2.0.0
	 * @var   string
	 */
	public const CRON_HOOK = 'mcs_scheduled_scan';

	/**
	 * Scan history option key.
	 *
	 * @since 2.0.0
	 * @var   string
	 */
	private const HISTORY_OPTION = 'mcs_scan_history';

	/**
	 * Settings option key.
	 *
	 * @since 2.0.0
	 * @var   string
	 */
	private const SETTINGS_OPTION = 'mcs_scheduled_settings';

	/**
	 * Maximum number of history entries to keep.
	 *
	 * @since 2.0.0
	 * @var   int
	 */
	private const MAX_HISTORY_ENTRIES = 50;

	/**
	 * Scanner instance.
	 *
	 * @since 2.0.0
	 * @var   Media_Scanner
	 */
	private Media_Scanner $scanner;

	/**
	 * Cleanup handler instance.
	 *
	 * @since 2.0.0
	 * @var   Cleanup_Handler
	 */
	private Cleanup_Handler $cleanup;

	/**
	 * Duplicate finder instance.
	 *
	 * @since 2.0.0
	 * @var   Duplicate_Finder
	 */
	private Duplicate_Finder $duplicates;

	/**
	 * Constructor.
	 *
	 * @since 2.0.0
	 *
	 * @param Media_Scanner    $scanner    Scanner instance.
	 * @param Cleanup_Handler  $cleanup    Cleanup handler.
	 * @param Duplicate_Finder $duplicates Duplicate finder.
	 */
	public function __construct(
		Media_Scanner $scanner,
		Cleanup_Handler $cleanup,
		Duplicate_Finder $duplicates
	) {
		$this->scanner    = $scanner;
		$this->cleanup    = $cleanup;
		$this->duplicates = $duplicates;
	}

	/**
	 * Initialize hooks.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( self::CRON_HOOK, [ $this, 'run_scheduled_scan' ] );
		add_filter( 'cron_schedules', [ $this, 'add_cron_schedules' ] );
	}

	/**
	 * Add custom cron schedules.
	 *
	 * @since 2.0.0
	 *
	 * @param array $schedules Existing schedules.
	 * @return array Modified schedules with custom intervals.
	 */
	public function add_cron_schedules( array $schedules ): array {
		$schedules['mcs_weekly'] = [
			'interval' => WEEK_IN_SECONDS,
			'display'  => __( 'Once Weekly (Media Cleanup)', 'media-cleanup-scanner' ),
		];

		$schedules['mcs_daily'] = [
			'interval' => DAY_IN_SECONDS,
			'display'  => __( 'Once Daily (Media Cleanup)', 'media-cleanup-scanner' ),
		];

		return $schedules;
	}

	/**
	 * Schedule the scan event.
	 *
	 * @since 2.0.0
	 *
	 * @param string $frequency Cron recurrence: 'mcs_weekly' or 'mcs_daily'.
	 * @return void
	 */
	public function schedule( string $frequency = 'mcs_weekly' ): void {
		$this->unschedule();

		if ( ! in_array( $frequency, [ 'mcs_weekly', 'mcs_daily' ], true ) ) {
			$frequency = 'mcs_weekly';
		}

		wp_schedule_event( time() + HOUR_IN_SECONDS, $frequency, self::CRON_HOOK );
	}

	/**
	 * Unschedule the scan event.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function unschedule(): void {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
	}

	/**
	 * Check if a scan is currently scheduled.
	 *
	 * @since 2.0.0
	 *
	 * @return bool True if a scan is scheduled.
	 */
	public function is_scheduled(): bool {
		return (bool) wp_next_scheduled( self::CRON_HOOK );
	}

	/**
	 * Get the next scheduled run time.
	 *
	 * @since 2.0.0
	 *
	 * @return int|false Unix timestamp of next run, or false if not scheduled.
	 */
	public function get_next_run(): int|false {
		return wp_next_scheduled( self::CRON_HOOK );
	}

	/**
	 * Get scheduled scan settings.
	 *
	 * @since 2.0.0
	 *
	 * @return array{enabled: bool, frequency: string, email_report: bool, email_address: string, auto_trash: bool, auto_trash_days: int, safe_mode: bool} Scheduled scan settings.
	 */
	public function get_settings(): array {
		$defaults = [
			'enabled'         => false,
			'frequency'       => 'mcs_weekly',
			'email_report'    => true,
			'email_address'   => get_option( 'admin_email', '' ),
			'auto_trash'      => false,
			'auto_trash_days' => 60,
			'safe_mode'       => true,
		];

		$settings = get_option( self::SETTINGS_OPTION, [] );
		if ( ! is_array( $settings ) ) {
			$settings = [];
		}

		return array_merge( $defaults, $settings );
	}

	/**
	 * Update scheduled scan settings.
	 *
	 * @since 2.0.0
	 *
	 * @param array $settings Settings to update (merged with current values).
	 * @return void
	 */
	public function update_settings( array $settings ): void {
		$current = $this->get_settings();
		$updated = array_merge( $current, $settings );

		update_option( self::SETTINGS_OPTION, $updated, false );

		if ( $updated['enabled'] ) {
			$this->schedule( $updated['frequency'] );
		} else {
			$this->unschedule();
		}
	}

	/**
	 * Run the scheduled scan.
	 *
	 * Performs a full scan for unused media, duplicates, and unregistered files.
	 * Optionally auto-trashes old unused items and sends an email report.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function run_scheduled_scan(): void {
		$settings = $this->get_settings();

		$report = [
			'date'              => current_time( 'mysql' ),
			'unused_count'      => 0,
			'unused_size'       => 0,
			'duplicate_groups'  => 0,
			'duplicate_size'    => 0,
			'unregistered'      => 0,
			'unregistered_size' => 0,
			'auto_trashed'      => 0,
			'errors'            => [],
		];

		$all_unused = $this->collect_unused_items( $report );
		$this->collect_duplicate_stats( $report );
		$this->collect_unregistered_stats( $report );
		$this->maybe_auto_trash( $settings, $all_unused, $report );

		$this->save_scan_report( $report );

		if ( $settings['email_report'] && ! empty( $settings['email_address'] ) ) {
			$this->send_email_report( $report, sanitize_email( $settings['email_address'] ) );
		}
	}

	/**
	 * Collect all unused items and populate report stats.
	 *
	 * @since 2.0.0
	 *
	 * @param array &$report Report array to populate.
	 * @return list<array> All unused items.
	 */
	private function collect_unused_items( array &$report ): array {
		$all_unused = [];
		$offset     = 0;

		do {
			$batch      = $this->scanner->scan_unused( $offset, 500 );
			$all_unused = array_merge( $all_unused, $batch['items'] );
			$offset     = $batch['scanned'];
		} while ( ! $batch['done'] );

		$report['unused_count'] = count( $all_unused );
		$report['unused_size']  = array_sum( array_column( $all_unused, 'filesize' ) );

		return $all_unused;
	}

	/**
	 * Collect duplicate file statistics.
	 *
	 * @since 2.0.0
	 *
	 * @param array &$report Report array to populate.
	 * @return void
	 */
	private function collect_duplicate_stats( array &$report ): void {
		$dup_groups = $this->duplicates->find_by_hash();

		$report['duplicate_groups'] = count( $dup_groups );
		foreach ( $dup_groups as $group ) {
			foreach ( $group['duplicates'] as $dup ) {
				$report['duplicate_size'] += $dup['filesize'];
			}
		}
	}

	/**
	 * Collect unregistered file statistics.
	 *
	 * @since 2.0.0
	 *
	 * @param array &$report Report array to populate.
	 * @return void
	 */
	private function collect_unregistered_stats( array &$report ): void {
		$unregistered = $this->scanner->scan_unregistered();

		$report['unregistered']      = count( $unregistered );
		$report['unregistered_size'] = array_sum( array_column( $unregistered, 'filesize' ) );
	}

	/**
	 * Auto-trash unused items older than the configured threshold.
	 *
	 * @since 2.0.0
	 *
	 * @param array      $settings   Scheduled scan settings.
	 * @param list<array> $all_unused All unused items.
	 * @param array      &$report    Report array to populate.
	 * @return void
	 */
	private function maybe_auto_trash( array $settings, array $all_unused, array &$report ): void {
		if ( ! $settings['auto_trash'] || $settings['safe_mode'] ) {
			return;
		}

		$days           = max( 1, (int) $settings['auto_trash_days'] );
		$threshold_date = gmdate( 'Y-m-d H:i:s', strtotime( '-' . $days . ' days' ) );

		$auto_trash_ids = [];
		foreach ( $all_unused as $item ) {
			if ( $item['date'] < $threshold_date ) {
				$auto_trash_ids[] = $item['id'];
			}
		}

		if ( empty( $auto_trash_ids ) ) {
			return;
		}

		$this->cleanup->set_safe_mode( false );
		$result = $this->cleanup->trash_attachments( $auto_trash_ids );
		$this->cleanup->set_safe_mode( true );

		$report['auto_trashed'] = $result['trashed'];
		if ( ! empty( $result['errors'] ) ) {
			array_push( $report['errors'], ...$result['errors'] );
		}
	}

	/**
	 * Get scan history.
	 *
	 * @since 2.0.0
	 *
	 * @param int $limit Number of entries to return.
	 * @return list<array> Recent scan history entries, newest first.
	 */
	public function get_scan_history( int $limit = 20 ): array {
		$history = get_option( self::HISTORY_OPTION, [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}

		return array_slice( array_reverse( $history ), 0, $limit );
	}

	/**
	 * Save a scan report to history.
	 *
	 * @since 2.0.0
	 *
	 * @param array $report Scan report data.
	 * @return void
	 */
	private function save_scan_report( array $report ): void {
		$history = get_option( self::HISTORY_OPTION, [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}

		$history[] = $report;

		if ( count( $history ) > self::MAX_HISTORY_ENTRIES ) {
			$history = array_slice( $history, -self::MAX_HISTORY_ENTRIES );
		}

		update_option( self::HISTORY_OPTION, $history, false );
	}

	/**
	 * Send email report.
	 *
	 * @since 2.0.0
	 *
	 * @param array  $report Scan report data.
	 * @param string $to     Email recipient address.
	 * @return void
	 */
	private function send_email_report( array $report, string $to ): void {
		if ( ! is_email( $to ) ) {
			return;
		}

		$site_name = get_bloginfo( 'name' );
		$subject   = sprintf(
			/* translators: %s: site name */
			__( '[%s] Media Cleanup Scanner Report', 'media-cleanup-scanner' ),
			$site_name
		);

		$body = $this->build_email_body( $report, $site_name );

		wp_mail( $to, $subject, $body );
	}

	/**
	 * Build the email report body text.
	 *
	 * @since 2.0.0
	 *
	 * @param array  $report    Scan report data.
	 * @param string $site_name Site name.
	 * @return string Formatted email body.
	 */
	private function build_email_body( array $report, string $site_name ): string {
		$body = sprintf(
			/* translators: %s: site name */
			__( "Media Cleanup Scanner Weekly Report\n=====================================\nSite: %s\nDate: %s\n\n", 'media-cleanup-scanner' ),
			$site_name,
			$report['date']
		);

		$body .= sprintf(
			__( "Unused Media\n-----------\nItems found: %d\nRecoverable space: %s\n\n", 'media-cleanup-scanner' ),
			$report['unused_count'],
			size_format( $report['unused_size'] )
		);

		$body .= sprintf(
			__( "Duplicate Files\n--------------\nDuplicate groups: %d\nWasted space: %s\n\n", 'media-cleanup-scanner' ),
			$report['duplicate_groups'],
			size_format( $report['duplicate_size'] )
		);

		$body .= sprintf(
			__( "Unregistered Files\n-----------------\nOrphan files: %d\nDisk usage: %s\n\n", 'media-cleanup-scanner' ),
			$report['unregistered'],
			size_format( $report['unregistered_size'] )
		);

		if ( $report['auto_trashed'] > 0 ) {
			$body .= sprintf(
				__( "Auto-Cleanup\n-----------\nItems auto-trashed: %d\n\n", 'media-cleanup-scanner' ),
				$report['auto_trashed']
			);
		}

		if ( ! empty( $report['errors'] ) ) {
			$body .= __( "Errors\n------\n", 'media-cleanup-scanner' );
			foreach ( $report['errors'] as $error ) {
				$body .= '- ' . $error . "\n";
			}
			$body .= "\n";
		}

		$admin_url = admin_url( 'admin.php?page=media-cleanup-scanner' );
		$body     .= sprintf(
			__( "View details: %s\n", 'media-cleanup-scanner' ),
			$admin_url
		);

		return $body;
	}
}
