<?php
/**
 * AJAX handler for Media Cleanup Scanner.
 *
 * @package Jestart\MediaCleanup
 * @since   3.0.0
 */

namespace Jestart\MediaCleanup;

/**
 * Registers and handles all AJAX endpoints.
 *
 * @since 3.0.0
 */
class Ajax_Handler {

	/**
	 * Scanner instance.
	 *
	 * @since 3.0.0
	 * @var   Media_Scanner
	 */
	private Media_Scanner $scanner;

	/**
	 * Cleanup handler instance.
	 *
	 * @since 3.0.0
	 * @var   Cleanup_Handler
	 */
	private Cleanup_Handler $cleanup;

	/**
	 * Duplicate finder instance.
	 *
	 * @since 3.0.0
	 * @var   Duplicate_Finder|null
	 */
	private ?Duplicate_Finder $duplicates;

	/**
	 * Image optimizer instance.
	 *
	 * @since 3.0.0
	 * @var   Image_Optimizer|null
	 */
	private ?Image_Optimizer $optimizer;

	/**
	 * Scheduled scan instance.
	 *
	 * @since 3.0.0
	 * @var   Scheduled_Scan|null
	 */
	private ?Scheduled_Scan $scheduled;

	/**
	 * Constructor.
	 *
	 * @since 3.0.0
	 *
	 * @param Media_Scanner         $scanner    Scanner instance.
	 * @param Cleanup_Handler       $cleanup    Cleanup handler instance.
	 * @param Duplicate_Finder|null $duplicates Duplicate finder instance.
	 * @param Image_Optimizer|null  $optimizer  Image optimizer instance.
	 * @param Scheduled_Scan|null   $scheduled  Scheduled scan instance.
	 */
	public function __construct(
		Media_Scanner $scanner,
		Cleanup_Handler $cleanup,
		?Duplicate_Finder $duplicates = null,
		?Image_Optimizer $optimizer = null,
		?Scheduled_Scan $scheduled = null
	) {
		$this->scanner    = $scanner;
		$this->cleanup    = $cleanup;
		$this->duplicates = $duplicates;
		$this->optimizer  = $optimizer;
		$this->scheduled  = $scheduled;
	}

	/**
	 * Register AJAX hooks.
	 *
	 * @since 3.0.0
	 *
	 * @return void
	 */
	public function init(): void {
		// Core.
		add_action( 'wp_ajax_mcs_scan_unused', [ $this, 'ajax_scan_unused' ] );
		add_action( 'wp_ajax_mcs_scan_unregistered', [ $this, 'ajax_scan_unregistered' ] );
		add_action( 'wp_ajax_mcs_get_usage', [ $this, 'ajax_get_usage' ] );
		add_action( 'wp_ajax_mcs_trash_attachments', [ $this, 'ajax_trash_attachments' ] );
		add_action( 'wp_ajax_mcs_delete_attachments', [ $this, 'ajax_delete_attachments' ] );
		add_action( 'wp_ajax_mcs_delete_unregistered', [ $this, 'ajax_delete_unregistered' ] );
		add_action( 'wp_ajax_mcs_get_stats', [ $this, 'ajax_get_stats' ] );

		// Duplicates.
		add_action( 'wp_ajax_mcs_scan_duplicates', [ $this, 'ajax_scan_duplicates' ] );
		add_action( 'wp_ajax_mcs_merge_duplicates', [ $this, 'ajax_merge_duplicates' ] );

		// Optimizer.
		add_action( 'wp_ajax_mcs_optimize_single', [ $this, 'ajax_optimize_single' ] );
		add_action( 'wp_ajax_mcs_optimize_bulk', [ $this, 'ajax_optimize_bulk' ] );
		add_action( 'wp_ajax_mcs_get_optimization_stats', [ $this, 'ajax_get_optimization_stats' ] );

		// Whitelist & undo.
		add_action( 'wp_ajax_mcs_add_to_whitelist', [ $this, 'ajax_add_to_whitelist' ] );
		add_action( 'wp_ajax_mcs_remove_from_whitelist', [ $this, 'ajax_remove_from_whitelist' ] );
		add_action( 'wp_ajax_mcs_undo_last_action', [ $this, 'ajax_undo_last_action' ] );
		add_action( 'wp_ajax_mcs_export_unused', [ $this, 'ajax_export_unused' ] );

		// Settings.
		add_action( 'wp_ajax_mcs_save_settings', [ $this, 'ajax_save_settings' ] );
		add_action( 'wp_ajax_mcs_get_settings', [ $this, 'ajax_get_settings' ] );
	}

	// ==================================================================
	// AJAX Handlers -- Core
	// ==================================================================

	/**
	 * AJAX: Scan for unused attachments (batched).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_scan_unused(): void {
		$this->verify_ajax_request();

		$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		$limit  = isset( $_POST['limit'] ) ? absint( $_POST['limit'] ) : 500;

		$result = $this->scanner->scan_unused( $offset, $limit );

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Scan for unregistered files.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_scan_unregistered(): void {
		$this->verify_ajax_request();

		$files = $this->scanner->scan_unregistered();

		wp_send_json_success( [
			'items' => $files,
			'total' => count( $files ),
		] );
	}

	/**
	 * AJAX: Get usage info for a specific attachment.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_get_usage(): void {
		$this->verify_ajax_request();

		$attachment_id = isset( $_POST['attachment_id'] ) ? absint( $_POST['attachment_id'] ) : 0;

		if ( ! $attachment_id ) {
			wp_send_json_error( [ 'message' => 'Invalid attachment ID.' ] );
		}

		$usages = $this->scanner->get_attachment_usage( $attachment_id );

		wp_send_json_success( [
			'attachment_id' => $attachment_id,
			'usages'        => $usages,
			'count'         => count( $usages ),
		] );
	}

	/**
	 * AJAX: Trash selected attachments.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_trash_attachments(): void {
		$this->verify_ajax_request();

		$ids     = isset( $_POST['ids'] ) ? array_map( 'absint', (array) $_POST['ids'] ) : [];
		$dry_run = ! empty( $_POST['dry_run'] );

		if ( empty( $ids ) ) {
			wp_send_json_error( [ 'message' => 'No attachments specified.' ] );
		}

		$this->cleanup->set_dry_run( $dry_run );
		$this->cleanup->set_safe_mode( false );
		$result = $this->cleanup->trash_attachments( $ids );

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Permanently delete selected attachments.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_delete_attachments(): void {
		$this->verify_ajax_request();

		$ids     = isset( $_POST['ids'] ) ? array_map( 'absint', (array) $_POST['ids'] ) : [];
		$dry_run = ! empty( $_POST['dry_run'] );

		if ( empty( $ids ) ) {
			wp_send_json_error( [ 'message' => 'No attachments specified.' ] );
		}

		$this->cleanup->set_dry_run( $dry_run );
		$this->cleanup->set_safe_mode( false );
		$result = $this->cleanup->delete_attachments( $ids );

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Delete unregistered files.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_delete_unregistered(): void {
		$this->verify_ajax_request();

		$paths   = isset( $_POST['paths'] ) ? array_map( 'sanitize_text_field', (array) $_POST['paths'] ) : [];
		$dry_run = ! empty( $_POST['dry_run'] );

		if ( empty( $paths ) ) {
			wp_send_json_error( [ 'message' => 'No files specified.' ] );
		}

		$this->cleanup->set_dry_run( $dry_run );
		$result = $this->cleanup->delete_unregistered_files( $paths );

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Get media library stats.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function ajax_get_stats(): void {
		$this->verify_ajax_request();

		$stats = $this->scanner->get_stats();

		$opt_stats = null;
		if ( $this->optimizer ) {
			$opt_stats = $this->optimizer->get_optimization_stats();
		}

		wp_send_json_success( array_merge( $stats, [
			'optimization' => $opt_stats,
		] ) );
	}

	// ==================================================================
	// AJAX Handlers -- Duplicates
	// ==================================================================

	/**
	 * AJAX: Scan for duplicates.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function ajax_scan_duplicates(): void {
		$this->verify_ajax_request();

		if ( ! $this->duplicates ) {
			wp_send_json_error( [ 'message' => 'Duplicate finder not available.' ] );
		}

		$method = isset( $_POST['method'] ) ? sanitize_text_field( $_POST['method'] ) : 'all';
		$groups = $this->duplicates->find_duplicates( $method );

		wp_send_json_success( [
			'groups' => $groups,
			'total'  => count( $groups ),
		] );
	}

	/**
	 * AJAX: Merge duplicates into original.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function ajax_merge_duplicates(): void {
		$this->verify_ajax_request();

		if ( ! $this->duplicates ) {
			wp_send_json_error( [ 'message' => 'Duplicate finder not available.' ] );
		}

		$original_id  = isset( $_POST['original_id'] ) ? absint( $_POST['original_id'] ) : 0;
		$duplicate_ids = isset( $_POST['duplicate_ids'] ) ? array_map( 'absint', (array) $_POST['duplicate_ids'] ) : [];
		$delete_dupes  = ! empty( $_POST['delete_dupes'] );

		if ( ! $original_id || empty( $duplicate_ids ) ) {
			wp_send_json_error( [ 'message' => 'Invalid parameters.' ] );
		}

		$result = $this->duplicates->smart_merge( $original_id, $duplicate_ids, $delete_dupes );

		wp_send_json_success( $result );
	}

	// ==================================================================
	// AJAX Handlers -- Optimizer
	// ==================================================================

	/**
	 * AJAX: Optimize a single attachment.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function ajax_optimize_single(): void {
		$this->verify_ajax_request();

		if ( ! $this->optimizer ) {
			wp_send_json_error( [ 'message' => 'Optimizer not available.' ] );
		}

		$attachment_id = isset( $_POST['attachment_id'] ) ? absint( $_POST['attachment_id'] ) : 0;

		if ( ! $attachment_id ) {
			wp_send_json_error( [ 'message' => 'Invalid attachment ID.' ] );
		}

		$this->configure_optimizer();
		$result = $this->optimizer->optimize_attachment( $attachment_id );

		wp_send_json_success( array_merge( [ 'attachment_id' => $attachment_id ], $result ) );
	}

	/**
	 * AJAX: Bulk optimize (single batch step).
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function ajax_optimize_bulk(): void {
		$this->verify_ajax_request();

		if ( ! $this->optimizer ) {
			wp_send_json_error( [ 'message' => 'Optimizer not available.' ] );
		}

		$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		$limit  = isset( $_POST['limit'] ) ? absint( $_POST['limit'] ) : 5;

		$this->configure_optimizer();

		$all_ids   = $this->optimizer->get_optimizable_attachments();
		$total     = count( $all_ids );
		$batch_ids = array_slice( $all_ids, $offset, $limit );

		$results     = [];
		$batch_saved = 0;

		foreach ( $batch_ids as $id ) {
			$result    = $this->optimizer->optimize_attachment( $id );
			$results[] = array_merge( [ 'attachment_id' => $id ], $result );
			if ( $result['saved'] > 0 ) {
				$batch_saved += $result['saved'];
			}
		}

		$new_offset = $offset + count( $batch_ids );

		wp_send_json_success( [
			'results'     => $results,
			'total'       => $total,
			'processed'   => $new_offset,
			'batch_saved' => $batch_saved,
			'done'        => $new_offset >= $total,
		] );
	}

	/**
	 * AJAX: Get optimization statistics.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function ajax_get_optimization_stats(): void {
		$this->verify_ajax_request();

		if ( ! $this->optimizer ) {
			wp_send_json_error( [ 'message' => 'Optimizer not available.' ] );
		}

		$stats = $this->optimizer->get_optimization_stats();
		wp_send_json_success( $stats );
	}

	// ==================================================================
	// AJAX Handlers -- Whitelist, Undo, Export
	// ==================================================================

	/**
	 * AJAX: Add attachments to whitelist.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function ajax_add_to_whitelist(): void {
		$this->verify_ajax_request();

		$ids = isset( $_POST['ids'] ) ? array_map( 'absint', (array) $_POST['ids'] ) : [];

		if ( empty( $ids ) ) {
			wp_send_json_error( [ 'message' => 'No IDs specified.' ] );
		}

		$this->cleanup->add_to_whitelist( $ids );
		wp_send_json_success( [ 'whitelisted' => count( $ids ) ] );
	}

	/**
	 * AJAX: Remove attachments from whitelist.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function ajax_remove_from_whitelist(): void {
		$this->verify_ajax_request();

		$ids = isset( $_POST['ids'] ) ? array_map( 'absint', (array) $_POST['ids'] ) : [];

		if ( empty( $ids ) ) {
			wp_send_json_error( [ 'message' => 'No IDs specified.' ] );
		}

		$this->cleanup->remove_from_whitelist( $ids );
		wp_send_json_success( [ 'removed' => count( $ids ) ] );
	}

	/**
	 * AJAX: Undo last action.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function ajax_undo_last_action(): void {
		$this->verify_ajax_request();

		$result = $this->cleanup->undo_last_action();
		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Export unused media list as CSV.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function ajax_export_unused(): void {
		$this->verify_ajax_request();

		$items = isset( $_POST['items'] ) ? json_decode( wp_unslash( $_POST['items'] ), true ) : [];

		if ( empty( $items ) || ! is_array( $items ) ) {
			wp_send_json_error( [ 'message' => 'No items to export.' ] );
		}

		$csv = $this->cleanup->export_unused_csv( $items );
		wp_send_json_success( [ 'csv' => $csv ] );
	}

	// ==================================================================
	// AJAX Handlers -- Settings
	// ==================================================================

	/**
	 * AJAX: Save settings.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function ajax_save_settings(): void {
		$this->verify_ajax_request();

		if ( $this->scheduled ) {
			$this->scheduled->update_settings( [
				'enabled'         => ! empty( $_POST['scheduled_enabled'] ),
				'frequency'       => sanitize_text_field( $_POST['scheduled_frequency'] ?? 'mcs_weekly' ),
				'email_report'    => ! empty( $_POST['email_report'] ),
				'email_address'   => sanitize_email( $_POST['email_address'] ?? '' ),
				'auto_trash'      => ! empty( $_POST['auto_trash'] ),
				'auto_trash_days' => absint( $_POST['auto_trash_days'] ?? 60 ),
				'safe_mode'       => ! empty( $_POST['safe_mode'] ),
			] );
		}

		if ( isset( $_POST['similarity_threshold'] ) ) {
			update_option( 'mcs_similarity_threshold', (float) $_POST['similarity_threshold'], false );
		}

		wp_send_json_success( [ 'saved' => true ] );
	}

	/**
	 * AJAX: Get settings.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	public function ajax_get_settings(): void {
		$this->verify_ajax_request();

		$settings  = $this->scheduled ? $this->scheduled->get_settings() : [];
		$history   = $this->scheduled ? $this->scheduled->get_scan_history( 20 ) : [];
		$threshold = (float) get_option( 'mcs_similarity_threshold', 0.85 );

		wp_send_json_success( [
			'settings'  => $settings,
			'history'   => $history,
			'threshold' => $threshold,
		] );
	}

	// ==================================================================
	// Private helpers
	// ==================================================================

	/**
	 * Configure optimizer from POST data.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	private function configure_optimizer(): void {
		if ( ! $this->optimizer ) {
			return;
		}

		$quality    = isset( $_POST['quality'] ) ? sanitize_text_field( $_POST['quality'] ) : 'balanced';
		$max_width  = isset( $_POST['max_width'] ) ? absint( $_POST['max_width'] ) : 2560;
		$max_height = isset( $_POST['max_height'] ) ? absint( $_POST['max_height'] ) : 2560;
		$webp       = ! empty( $_POST['webp'] );
		$strip_exif = ! empty( $_POST['strip_exif'] );

		$this->optimizer->set_quality( $quality );
		$this->optimizer->set_max_dimensions( $max_width, $max_height );
		$this->optimizer->set_convert_to_webp( $webp );
		$this->optimizer->set_strip_exif( $strip_exif );
	}

	/**
	 * Verify AJAX request nonce and capability.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function verify_ajax_request(): void {
		if ( ! check_ajax_referer( 'mcs_ajax_nonce', 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => 'Security check failed.' ], 403 );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Permission denied.' ], 403 );
		}
	}
}
