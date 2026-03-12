<?php
/**
 * Admin page for Media Cleanup Scanner.
 *
 * @package Jestart\MediaCleanup\Admin
 * @since   1.0.0
 */

namespace Jestart\MediaCleanup\Admin;

use Jestart\MediaCleanup\Media_Scanner;
use Jestart\MediaCleanup\Cleanup_Handler;
use Jestart\MediaCleanup\Duplicate_Finder;
use Jestart\MediaCleanup\Image_Optimizer;
use Jestart\MediaCleanup\Scheduled_Scan;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the admin menu page and enqueues assets.
 *
 * Multi-tab interface: Dashboard, Unused Media, Duplicates, Optimizer,
 * Unregistered, Settings.
 *
 * @since   1.0.0
 * @package Jestart\MediaCleanup\Admin
 */
class Scanner_Page {

	/**
	 * Scanner instance.
	 *
	 * @since 1.0.0
	 * @var   Media_Scanner
	 */
	private Media_Scanner $scanner;

	/**
	 * Cleanup handler instance.
	 *
	 * @since 1.0.0
	 * @var   Cleanup_Handler
	 */
	private Cleanup_Handler $cleanup;

	/**
	 * Duplicate finder instance.
	 *
	 * @since 2.0.0
	 * @var   Duplicate_Finder|null
	 */
	private ?Duplicate_Finder $duplicates;

	/**
	 * Image optimizer instance.
	 *
	 * @since 2.0.0
	 * @var   Image_Optimizer|null
	 */
	private ?Image_Optimizer $optimizer;

	/**
	 * Scheduled scan instance.
	 *
	 * @since 2.0.0
	 * @var   Scheduled_Scan|null
	 */
	private ?Scheduled_Scan $scheduled;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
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
	 * Register hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'admin_menu', [ $this, 'register_menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
	}

	/**
	 * Register the top-level admin menu page.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_menu(): void {
		add_menu_page(
			__( 'Media Cleanup', 'media-cleanup-scanner' ),
			__( 'Media Cleanup', 'media-cleanup-scanner' ),
			'manage_options',
			'media-cleanup-scanner',
			[ $this, 'render_page' ],
			'dashicons-trash',
			26
		);
	}

	/**
	 * Enqueue admin assets on plugin page only.
	 *
	 * @since 1.0.0
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( 'toplevel_page_media-cleanup-scanner' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'mcs-admin',
			MCS_PLUGIN_URL . 'assets/css/admin.css',
			[],
			MCS_VERSION
		);

		wp_enqueue_script(
			'mcs-admin',
			MCS_PLUGIN_URL . 'assets/js/admin.js',
			[ 'jquery' ],
			MCS_VERSION,
			true
		);

		$last_action = $this->cleanup->get_last_action();

		wp_localize_script( 'mcs-admin', 'mcsData', [
			'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
			'nonce'      => wp_create_nonce( 'mcs_ajax_nonce' ),
			'lastAction' => $last_action,
			'i18n'       => [
				'scanning'              => __( 'Scanning...', 'media-cleanup-scanner' ),
				'scanComplete'          => __( 'Scan complete.', 'media-cleanup-scanner' ),
				'deleting'              => __( 'Deleting...', 'media-cleanup-scanner' ),
				'deleteConfirm'         => __( 'Are you sure you want to move the selected items to trash?', 'media-cleanup-scanner' ),
				'permDelete'            => __( 'Are you sure you want to permanently delete the selected items? This cannot be undone.', 'media-cleanup-scanner' ),
				'deleteAll'             => __( 'Are you sure you want to move ALL unused media to trash?', 'media-cleanup-scanner' ),
				'noSelection'           => __( 'Please select at least one item.', 'media-cleanup-scanner' ),
				'error'                 => __( 'An error occurred. Please try again.', 'media-cleanup-scanner' ),
				'trashed'               => __( 'items moved to trash.', 'media-cleanup-scanner' ),
				'deleted'               => __( 'items permanently deleted.', 'media-cleanup-scanner' ),
				'spaceRecovered'        => __( 'Space recovered:', 'media-cleanup-scanner' ),
				'optimizing'            => __( 'Optimizing...', 'media-cleanup-scanner' ),
				'optimizeComplete'      => __( 'Optimization complete.', 'media-cleanup-scanner' ),
				'mergeConfirm'          => __( 'Merge duplicates into the original? This will update all references.', 'media-cleanup-scanner' ),
				'undoSuccess'           => __( 'Last action undone successfully.', 'media-cleanup-scanner' ),
				'settingsSaved'         => __( 'Settings saved.', 'media-cleanup-scanner' ),
				'exported'              => __( 'Export ready.', 'media-cleanup-scanner' ),
				'whitelisted'           => __( 'Added to ignore list.', 'media-cleanup-scanner' ),
				'confirmTitle'          => __( 'Confirm Action', 'media-cleanup-scanner' ),
				'confirm'               => __( 'Confirm', 'media-cleanup-scanner' ),
				/* translators: %s: number of minutes */
				'minutesRemaining'      => __( '%s m remaining', 'media-cleanup-scanner' ),
				/* translators: %s: number of seconds */
				'secondsRemaining'      => __( '%s s remaining', 'media-cleanup-scanner' ),
				'noUnusedFound'         => __( 'No unused media found. Your library is clean!', 'media-cleanup-scanner' ),
				'noUnusedFoundShort'    => __( 'No unused media found.', 'media-cleanup-scanner' ),
				/* translators: %s: usage count number */
				'usedCount'             => __( 'Used: %sx', 'media-cleanup-scanner' ),
				'usage'                 => __( 'Usage', 'media-cleanup-scanner' ),
				'ignore'                => __( 'Ignore', 'media-cleanup-scanner' ),
				'scanForUnusedMedia'    => __( 'Scan for Unused Media', 'media-cleanup-scanner' ),
				/* translators: %s: number of unused items */
				'unusedItemsFound'      => __( '%s unused items found.', 'media-cleanup-scanner' ),
				'scanUnregisteredFiles' => __( 'Scan Unregistered Files', 'media-cleanup-scanner' ),
				/* translators: %s: number of unregistered files */
				'unregFilesFound'       => __( '%s unregistered files found.', 'media-cleanup-scanner' ),
				'scanForDuplicates'     => __( 'Scan for Duplicates', 'media-cleanup-scanner' ),
				'findDuplicates'        => __( 'Find Duplicates', 'media-cleanup-scanner' ),
				/* translators: %s: number of duplicate groups */
				'dupGroupsFound'        => __( 'Found %s duplicate groups.', 'media-cleanup-scanner' ),
				'noDuplicatesFound'     => __( 'No duplicates found.', 'media-cleanup-scanner' ),
				'noUnregisteredFound'   => __( 'No unregistered files found.', 'media-cleanup-scanner' ),
				/* translators: %1$s: group ID, %2$s: number of files */
				'groupTitle'            => __( 'Group #%1$s (%2$s files)', 'media-cleanup-scanner' ),
				'original'              => __( 'Original', 'media-cleanup-scanner' ),
				'duplicate'             => __( 'Duplicate', 'media-cleanup-scanner' ),
				'mergeKeepOriginal'     => __( 'Merge & Keep Original', 'media-cleanup-scanner' ),
				'compareSideBySide'     => __( 'Compare Side by Side', 'media-cleanup-scanner' ),
				/* translators: %1$s: processed count, %2$s: total count */
				'processed'             => __( 'Processed: %1$s / %2$s', 'media-cleanup-scanner' ),
				/* translators: %s: formatted byte size */
				'totalSaved'            => __( 'Total Saved: %s', 'media-cleanup-scanner' ),
				'noChange'              => __( 'No change', 'media-cleanup-scanner' ),
				'bulkOptimizeAllImages' => __( 'Bulk Optimize All Images', 'media-cleanup-scanner' ),
				/* translators: %s: formatted byte size */
				'saved'                 => __( 'Saved: %s', 'media-cleanup-scanner' ),
				/* translators: %s: number of items trashed */
				'itemsTrashed'          => __( '%s items trashed.', 'media-cleanup-scanner' ),
				'undo'                  => __( 'Undo', 'media-cleanup-scanner' ),
				/* translators: %s: number of restored items */
				'restored'              => __( 'Restored: %s', 'media-cleanup-scanner' ),
				'noScanHistory'         => __( 'No scan history yet.', 'media-cleanup-scanner' ),
				'historyDate'           => __( 'Date', 'media-cleanup-scanner' ),
				'historyUnused'         => __( 'Unused', 'media-cleanup-scanner' ),
				'historyDuplicates'     => __( 'Duplicates', 'media-cleanup-scanner' ),
				'historyUnregistered'   => __( 'Unregistered', 'media-cleanup-scanner' ),
				'historyAutoTrashed'    => __( 'Auto-Trashed', 'media-cleanup-scanner' ),
				/* translators: %s: attachment ID */
				'noDetectedUsage'       => __( 'This attachment (ID: %s) has no detected usage.', 'media-cleanup-scanner' ),
				/* translators: %1$s: attachment ID, %2$s: number of locations */
				'usedInLocations'       => __( 'Attachment ID %1$s is used in %2$s location(s):', 'media-cleanup-scanner' ),
				'usageDetails'          => __( 'Usage Details', 'media-cleanup-scanner' ),
				'trashItems'            => __( 'Trash Items', 'media-cleanup-scanner' ),
				'moveToTrash'           => __( 'Move to Trash', 'media-cleanup-scanner' ),
				'deletePermanently'     => __( 'Delete Permanently', 'media-cleanup-scanner' ),
				'trashAllUnused'        => __( 'Trash All Unused', 'media-cleanup-scanner' ),
				'trashAll'              => __( 'Trash All', 'media-cleanup-scanner' ),
				'deleteFiles'           => __( 'Delete Files', 'media-cleanup-scanner' ),
				'runScanFirst'          => __( 'Run a scan first to find unused media.', 'media-cleanup-scanner' ),
				'noItemsToExport'       => __( 'No items to export.', 'media-cleanup-scanner' ),
				'reportExported'        => __( 'Report exported successfully.', 'media-cleanup-scanner' ),
				/* translators: %s: number of items */
				'itemsTrashedRecently'  => __( '%s items were trashed recently.', 'media-cleanup-scanner' ),
				'mergeDuplicates'       => __( 'Merge Duplicates', 'media-cleanup-scanner' ),
				/* translators: %1$s: merged count, %2$s: references updated count */
				'mergedDuplicates'      => __( 'Merged %1$s duplicates. References updated: %2$s', 'media-cleanup-scanner' ),
				'identicalSize'         => __( 'Identical size', 'media-cleanup-scanner' ),
				/* translators: %s: formatted byte size */
				'larger'                => __( '%s larger', 'media-cleanup-scanner' ),
				/* translators: %s: formatted byte size */
				'smaller'               => __( '%s smaller', 'media-cleanup-scanner' ),
				'reportTitle'           => __( 'Media Cleanup Scanner Report', 'media-cleanup-scanner' ),
				'reportGenerated'       => __( 'Generated:', 'media-cleanup-scanner' ),
				'reportTotalMedia'      => __( 'Total Media:', 'media-cleanup-scanner' ),
				'reportTotalDisk'       => __( 'Total Disk Usage:', 'media-cleanup-scanner' ),
				'reportUnusedItems'     => __( 'Unused Items:', 'media-cleanup-scanner' ),
				'reportDupGroups'       => __( 'Duplicate Groups:', 'media-cleanup-scanner' ),
				'reportUnregFiles'      => __( 'Unregistered Files:', 'media-cleanup-scanner' ),
				'reportUnusedDetails'   => __( 'Unused Media Details:', 'media-cleanup-scanner' ),
				'dryRunPrefix'          => __( '[DRY RUN]', 'media-cleanup-scanner' ),
				/* translators: %s: number of selected items */
				'nSelected'             => __( '%s selected', 'media-cleanup-scanner' ),
				/* translators: %s: attachment ID */
				'idLabel'               => __( 'ID: %s', 'media-cleanup-scanner' ),
			],
		] );
	}

	/**
	 * Render the admin page.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'media-cleanup-scanner' ) );
		}
		?>
		<div class="wrap mcs-wrap">
			<!-- Page Header with Storage Summary -->
			<div class="mcs-page-header">
				<h1><?php esc_html_e( 'Media Cleanup Scanner', 'media-cleanup-scanner' ); ?></h1>
				<div class="mcs-storage-summary">
					<div class="mcs-storage-item">
						<span class="mcs-storage-value" id="mcs-storage-total">&mdash;</span>
						<span class="mcs-storage-label"><?php esc_html_e( 'Total Size', 'media-cleanup-scanner' ); ?></span>
					</div>
					<div class="mcs-storage-divider"></div>
					<div class="mcs-storage-item">
						<span class="mcs-storage-value" id="mcs-storage-recoverable">&mdash;</span>
						<span class="mcs-storage-label"><?php esc_html_e( 'Recoverable', 'media-cleanup-scanner' ); ?></span>
					</div>
					<div class="mcs-storage-divider"></div>
					<div class="mcs-storage-item">
						<span class="mcs-storage-value" id="mcs-storage-savings">&mdash;</span>
						<span class="mcs-storage-label"><?php esc_html_e( 'Optimized', 'media-cleanup-scanner' ); ?></span>
					</div>
				</div>
			</div>

			<!-- Main Tab Navigation -->
			<nav class="mcs-main-tabs" id="mcs-main-tabs">
				<button type="button" class="mcs-main-tab active" data-main-tab="dashboard">
					<span class="dashicons dashicons-dashboard"></span>
					<?php esc_html_e( 'Dashboard', 'media-cleanup-scanner' ); ?>
				</button>
				<button type="button" class="mcs-main-tab" data-main-tab="unused">
					<span class="dashicons dashicons-no-alt"></span>
					<?php esc_html_e( 'Unused Media', 'media-cleanup-scanner' ); ?>
					<span class="mcs-badge mcs-hidden" id="mcs-badge-unused">0</span>
				</button>
				<button type="button" class="mcs-main-tab" data-main-tab="duplicates">
					<span class="dashicons dashicons-admin-page"></span>
					<?php esc_html_e( 'Duplicates', 'media-cleanup-scanner' ); ?>
					<span class="mcs-badge mcs-hidden" id="mcs-badge-duplicates">0</span>
				</button>
				<button type="button" class="mcs-main-tab" data-main-tab="optimizer">
					<span class="dashicons dashicons-performance"></span>
					<?php esc_html_e( 'Optimizer', 'media-cleanup-scanner' ); ?>
				</button>
				<button type="button" class="mcs-main-tab" data-main-tab="unregistered">
					<span class="dashicons dashicons-warning"></span>
					<?php esc_html_e( 'Unregistered', 'media-cleanup-scanner' ); ?>
					<span class="mcs-badge mcs-hidden" id="mcs-badge-unregistered">0</span>
				</button>
				<button type="button" class="mcs-main-tab" data-main-tab="settings">
					<span class="dashicons dashicons-admin-generic"></span>
					<?php esc_html_e( 'Settings', 'media-cleanup-scanner' ); ?>
				</button>
			</nav>

			<!-- ============================================================
			     Dashboard Tab
			     ============================================================ -->
			<div class="mcs-main-panel active" id="mcs-panel-dashboard">

				<!-- Storage Dashboard Cards -->
				<div class="mcs-storage-dashboard">
					<div class="mcs-storage-card">
						<div class="mcs-storage-card-icon mcs-icon-total">
							<span class="dashicons dashicons-admin-media"></span>
						</div>
						<div class="mcs-storage-card-content">
							<span class="mcs-storage-card-value" id="mcs-dash-total-size">&mdash;</span>
							<span class="mcs-storage-card-label"><?php esc_html_e( 'Total Media Size', 'media-cleanup-scanner' ); ?></span>
						</div>
					</div>
					<div class="mcs-storage-card">
						<div class="mcs-storage-card-icon mcs-icon-unused">
							<span class="dashicons dashicons-no-alt"></span>
						</div>
						<div class="mcs-storage-card-content">
							<span class="mcs-storage-card-value" id="mcs-dash-unused-size">&mdash;</span>
							<span class="mcs-storage-card-label"><?php esc_html_e( 'Unused Size', 'media-cleanup-scanner' ); ?></span>
						</div>
					</div>
					<div class="mcs-storage-card">
						<div class="mcs-storage-card-icon mcs-icon-duplicates">
							<span class="dashicons dashicons-admin-page"></span>
						</div>
						<div class="mcs-storage-card-content">
							<span class="mcs-storage-card-value" id="mcs-dash-duplicates-size">&mdash;</span>
							<span class="mcs-storage-card-label"><?php esc_html_e( 'Duplicates Size', 'media-cleanup-scanner' ); ?></span>
						</div>
					</div>
					<div class="mcs-storage-card">
						<div class="mcs-storage-card-icon mcs-icon-savings">
							<span class="dashicons dashicons-chart-area"></span>
						</div>
						<div class="mcs-storage-card-content">
							<span class="mcs-storage-card-value" id="mcs-dash-savings">&mdash;</span>
							<span class="mcs-storage-card-label"><?php esc_html_e( 'Potential Savings', 'media-cleanup-scanner' ); ?></span>
						</div>
					</div>
				</div>

				<!-- Stats Grid -->
				<div class="mcs-stats-grid" id="mcs-stats">
					<div class="mcs-stat-card">
						<span class="mcs-stat-label"><?php esc_html_e( 'Total Media', 'media-cleanup-scanner' ); ?></span>
						<span class="mcs-stat-value" id="mcs-stat-total">&mdash;</span>
					</div>
					<div class="mcs-stat-card">
						<span class="mcs-stat-label"><?php esc_html_e( 'Unused Media', 'media-cleanup-scanner' ); ?></span>
						<span class="mcs-stat-value" id="mcs-stat-unused">&mdash;</span>
					</div>
					<div class="mcs-stat-card">
						<span class="mcs-stat-label"><?php esc_html_e( 'Disk Usage', 'media-cleanup-scanner' ); ?></span>
						<span class="mcs-stat-value" id="mcs-stat-disk">&mdash;</span>
					</div>
					<div class="mcs-stat-card">
						<span class="mcs-stat-label"><?php esc_html_e( 'Space Recoverable', 'media-cleanup-scanner' ); ?></span>
						<span class="mcs-stat-value" id="mcs-stat-recoverable">&mdash;</span>
					</div>
					<div class="mcs-stat-card">
						<span class="mcs-stat-label"><?php esc_html_e( 'Space Saved (Optimized)', 'media-cleanup-scanner' ); ?></span>
						<span class="mcs-stat-value" id="mcs-stat-optimized">&mdash;</span>
					</div>
					<div class="mcs-stat-card">
						<span class="mcs-stat-label"><?php esc_html_e( 'Duplicate Groups', 'media-cleanup-scanner' ); ?></span>
						<span class="mcs-stat-value" id="mcs-stat-duplicates">&mdash;</span>
					</div>
				</div>

				<!-- Donut Chart: Storage Breakdown by Type -->
				<div class="mcs-donut-container" id="mcs-donut-chart-container">
					<div class="mcs-donut-canvas-wrap">
						<canvas id="mcs-donut-canvas" width="200" height="200"></canvas>
						<div class="mcs-donut-center-text">
							<span class="mcs-donut-value" id="mcs-donut-center-value">&mdash;</span>
							<span class="mcs-donut-label"><?php esc_html_e( 'Total', 'media-cleanup-scanner' ); ?></span>
						</div>
					</div>
					<div class="mcs-donut-legend" id="mcs-donut-legend"></div>
				</div>

				<!-- Charts -->
				<div class="mcs-charts-grid">
					<div class="mcs-chart-card">
						<h3><?php esc_html_e( 'Media Type Breakdown', 'media-cleanup-scanner' ); ?></h3>
						<div class="mcs-chart-wrap">
							<canvas id="mcs-chart-types" width="400" height="300"></canvas>
							<div class="mcs-chart-placeholder" id="mcs-chart-types-placeholder">
								<span class="dashicons dashicons-chart-pie"></span>
								<span><?php esc_html_e( 'Scan to load chart data', 'media-cleanup-scanner' ); ?></span>
							</div>
						</div>
						<div class="mcs-chart-legend" id="mcs-chart-types-legend"></div>
					</div>
					<div class="mcs-chart-card">
						<h3><?php esc_html_e( 'Monthly Upload Trends', 'media-cleanup-scanner' ); ?></h3>
						<div class="mcs-chart-wrap">
							<canvas id="mcs-chart-monthly" width="400" height="300"></canvas>
							<div class="mcs-chart-placeholder" id="mcs-chart-monthly-placeholder">
								<span class="dashicons dashicons-chart-bar"></span>
								<span><?php esc_html_e( 'Scan to load chart data', 'media-cleanup-scanner' ); ?></span>
							</div>
						</div>
					</div>
				</div>

				<!-- Quick Actions -->
				<div class="mcs-quick-actions">
					<h3><?php esc_html_e( 'Quick Actions', 'media-cleanup-scanner' ); ?></h3>
					<div class="mcs-actions">
						<button type="button" class="button button-primary" id="mcs-btn-scan">
							<span class="dashicons dashicons-search"></span>
							<?php esc_html_e( 'Scan for Unused Media', 'media-cleanup-scanner' ); ?>
						</button>
						<button type="button" class="button" id="mcs-btn-scan-duplicates-dash">
							<span class="dashicons dashicons-admin-page"></span>
							<?php esc_html_e( 'Find Duplicates', 'media-cleanup-scanner' ); ?>
						</button>
						<button type="button" class="button" id="mcs-btn-scan-unregistered">
							<span class="dashicons dashicons-warning"></span>
							<?php esc_html_e( 'Scan Unregistered Files', 'media-cleanup-scanner' ); ?>
						</button>
						<span class="mcs-toolbar-divider"></span>
						<button type="button" class="button" id="mcs-btn-full-scan">
							<span class="dashicons dashicons-update"></span>
							<?php esc_html_e( 'Full Scan', 'media-cleanup-scanner' ); ?>
						</button>
						<button type="button" class="button" id="mcs-btn-quick-cleanup">
							<span class="dashicons dashicons-trash"></span>
							<?php esc_html_e( 'Quick Cleanup', 'media-cleanup-scanner' ); ?>
						</button>
						<button type="button" class="button" id="mcs-btn-export-report">
							<span class="dashicons dashicons-download"></span>
							<?php esc_html_e( 'Export Report', 'media-cleanup-scanner' ); ?>
						</button>
						<label class="mcs-dry-run-toggle">
							<input type="checkbox" id="mcs-dry-run" />
							<?php esc_html_e( 'Dry Run', 'media-cleanup-scanner' ); ?>
						</label>
					</div>
				</div>

				<!-- Undo Bar -->
				<div class="mcs-undo-bar mcs-hidden" id="mcs-undo-bar">
					<span id="mcs-undo-message"></span>
					<button type="button" class="button" id="mcs-btn-undo">
						<span class="dashicons dashicons-undo"></span>
						<?php esc_html_e( 'Undo', 'media-cleanup-scanner' ); ?>
					</button>
				</div>

				<!-- Progress Bar -->
				<div class="mcs-progress mcs-hidden" id="mcs-progress">
					<div class="mcs-progress-bar" id="mcs-progress-bar"></div>
					<span class="mcs-progress-text" id="mcs-progress-text"></span>
				</div>
			</div>

			<!-- ============================================================
			     Unused Media Tab
			     ============================================================ -->
			<div class="mcs-main-panel" id="mcs-panel-unused">
				<div class="mcs-panel-header">
					<h2><?php esc_html_e( 'Unused Attachments', 'media-cleanup-scanner' ); ?></h2>
					<div class="mcs-view-toggle">
						<button type="button" class="mcs-view-btn active" data-view="grid" title="<?php esc_attr_e( 'Grid View', 'media-cleanup-scanner' ); ?>">
							<span class="dashicons dashicons-grid-view"></span>
						</button>
						<button type="button" class="mcs-view-btn" data-view="list" title="<?php esc_attr_e( 'List View', 'media-cleanup-scanner' ); ?>">
							<span class="dashicons dashicons-list-view"></span>
						</button>
					</div>
				</div>
				<div class="mcs-bulk-bar">
					<label>
						<input type="checkbox" id="mcs-select-all-unused" />
						<?php esc_html_e( 'Select All', 'media-cleanup-scanner' ); ?>
					</label>
					<span class="mcs-selected-count mcs-hidden" id="mcs-selected-count">0 selected</span>
					<button type="button" class="button" id="mcs-btn-trash-selected">
						<?php esc_html_e( 'Trash Selected', 'media-cleanup-scanner' ); ?>
					</button>
					<button type="button" class="button button-link-delete" id="mcs-btn-delete-selected">
						<?php esc_html_e( 'Delete Selected Permanently', 'media-cleanup-scanner' ); ?>
					</button>
					<button type="button" class="button button-link-delete" id="mcs-btn-trash-all">
						<?php esc_html_e( 'Trash All Unused', 'media-cleanup-scanner' ); ?>
					</button>
					<button type="button" class="button" id="mcs-btn-whitelist-selected">
						<?php esc_html_e( 'Ignore Selected', 'media-cleanup-scanner' ); ?>
					</button>
					<button type="button" class="button" id="mcs-btn-export-unused">
						<span class="dashicons dashicons-download"></span>
						<?php esc_html_e( 'Export CSV', 'media-cleanup-scanner' ); ?>
					</button>
				</div>
				<div class="mcs-media-grid" id="mcs-unused-grid">
					<div class="mcs-empty-state mcs-initial-state" id="mcs-unused-empty">
						<span class="dashicons dashicons-images-alt2"></span>
						<p><?php esc_html_e( 'Click "Scan for Unused Media" to find files not referenced anywhere on your site.', 'media-cleanup-scanner' ); ?></p>
					</div>
				</div>
				<div class="mcs-media-list-view mcs-hidden" id="mcs-unused-list-view"></div>
			</div>

			<!-- ============================================================
			     Duplicates Tab
			     ============================================================ -->
			<div class="mcs-main-panel" id="mcs-panel-duplicates">
				<div class="mcs-panel-header">
					<h2><?php esc_html_e( 'Duplicate Media', 'media-cleanup-scanner' ); ?></h2>
					<div class="mcs-dup-controls">
						<select id="mcs-dup-method">
							<option value="all"><?php esc_html_e( 'All Methods', 'media-cleanup-scanner' ); ?></option>
							<option value="hash"><?php esc_html_e( 'Exact Hash (MD5)', 'media-cleanup-scanner' ); ?></option>
							<option value="size"><?php esc_html_e( 'File Size', 'media-cleanup-scanner' ); ?></option>
							<option value="filename"><?php esc_html_e( 'Filename Similarity', 'media-cleanup-scanner' ); ?></option>
							<option value="visual"><?php esc_html_e( 'Visual Similarity', 'media-cleanup-scanner' ); ?></option>
						</select>
						<button type="button" class="button button-primary" id="mcs-btn-scan-duplicates">
							<?php esc_html_e( 'Scan for Duplicates', 'media-cleanup-scanner' ); ?>
						</button>
					</div>
				</div>
				<div class="mcs-dup-groups" id="mcs-dup-groups">
					<div class="mcs-empty-state mcs-initial-state" id="mcs-dup-empty">
						<span class="dashicons dashicons-admin-page"></span>
						<p><?php esc_html_e( 'Click "Scan for Duplicates" to find duplicate media files in your library.', 'media-cleanup-scanner' ); ?></p>
					</div>
				</div>
			</div>

			<!-- ============================================================
			     Optimizer Tab
			     ============================================================ -->
			<div class="mcs-main-panel" id="mcs-panel-optimizer">
				<div class="mcs-panel-header">
					<h2><?php esc_html_e( 'Image Optimizer', 'media-cleanup-scanner' ); ?></h2>
				</div>
				<div class="mcs-optimizer-controls">
					<div class="mcs-opt-grid">
						<div class="mcs-opt-group">
							<h4><?php esc_html_e( 'Compression', 'media-cleanup-scanner' ); ?></h4>
							<div class="mcs-opt-row">
								<label for="mcs-opt-quality"><?php esc_html_e( 'Quality', 'media-cleanup-scanner' ); ?></label>
								<select id="mcs-opt-quality">
									<option value="lossless"><?php esc_html_e( 'Lossless (95%)', 'media-cleanup-scanner' ); ?></option>
									<option value="balanced" selected><?php esc_html_e( 'Balanced (82%)', 'media-cleanup-scanner' ); ?></option>
									<option value="aggressive"><?php esc_html_e( 'Aggressive (65%)', 'media-cleanup-scanner' ); ?></option>
								</select>
							</div>
						</div>
						<div class="mcs-opt-group">
							<h4><?php esc_html_e( 'Dimensions', 'media-cleanup-scanner' ); ?></h4>
							<div class="mcs-opt-row">
								<label for="mcs-opt-max-width"><?php esc_html_e( 'Max Width', 'media-cleanup-scanner' ); ?></label>
								<input type="number" id="mcs-opt-max-width" value="2560" min="0" step="1" />
							</div>
							<div class="mcs-opt-row">
								<label for="mcs-opt-max-height"><?php esc_html_e( 'Max Height', 'media-cleanup-scanner' ); ?></label>
								<input type="number" id="mcs-opt-max-height" value="2560" min="0" step="1" />
							</div>
						</div>
						<div class="mcs-opt-group">
							<h4><?php esc_html_e( 'Options', 'media-cleanup-scanner' ); ?></h4>
							<div class="mcs-opt-row mcs-opt-checkbox-row">
								<label>
									<input type="checkbox" id="mcs-opt-webp" />
									<?php esc_html_e( 'Convert to WebP', 'media-cleanup-scanner' ); ?>
								</label>
							</div>
							<div class="mcs-opt-row mcs-opt-checkbox-row">
								<label>
									<input type="checkbox" id="mcs-opt-strip-exif" checked />
									<?php esc_html_e( 'Strip EXIF Data', 'media-cleanup-scanner' ); ?>
								</label>
							</div>
						</div>
					</div>
					<div class="mcs-opt-actions">
						<button type="button" class="button button-primary" id="mcs-btn-bulk-optimize">
							<span class="dashicons dashicons-performance"></span>
							<?php esc_html_e( 'Bulk Optimize All Images', 'media-cleanup-scanner' ); ?>
						</button>
					</div>
				</div>

				<div class="mcs-progress mcs-hidden" id="mcs-opt-progress">
					<div class="mcs-progress-bar" id="mcs-opt-progress-bar"></div>
					<span class="mcs-progress-text" id="mcs-opt-progress-text"></span>
				</div>

				<!-- Optimization Results -->
				<div class="mcs-opt-results mcs-hidden" id="mcs-opt-results">
					<h3><?php esc_html_e( 'Optimization Results', 'media-cleanup-scanner' ); ?></h3>
					<div class="mcs-opt-summary" id="mcs-opt-summary"></div>
					<div class="mcs-opt-table-wrap">
						<table class="mcs-opt-table" id="mcs-opt-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'File', 'media-cleanup-scanner' ); ?></th>
									<th><?php esc_html_e( 'Before Size', 'media-cleanup-scanner' ); ?></th>
									<th><?php esc_html_e( 'After Size', 'media-cleanup-scanner' ); ?></th>
									<th><?php esc_html_e( 'Savings', 'media-cleanup-scanner' ); ?></th>
									<th><?php esc_html_e( 'Actions', 'media-cleanup-scanner' ); ?></th>
								</tr>
							</thead>
							<tbody id="mcs-opt-table-body"></tbody>
						</table>
					</div>
				</div>
			</div>

			<!-- ============================================================
			     Unregistered Tab
			     ============================================================ -->
			<div class="mcs-main-panel" id="mcs-panel-unregistered">
				<div class="mcs-panel-header">
					<h2><?php esc_html_e( 'Unregistered Files', 'media-cleanup-scanner' ); ?></h2>
				</div>
				<div class="mcs-bulk-bar">
					<label>
						<input type="checkbox" id="mcs-select-all-unregistered" />
						<?php esc_html_e( 'Select All', 'media-cleanup-scanner' ); ?>
					</label>
					<button type="button" class="button button-link-delete" id="mcs-btn-delete-unregistered">
						<?php esc_html_e( 'Delete Selected Files', 'media-cleanup-scanner' ); ?>
					</button>
				</div>
				<div class="mcs-file-list" id="mcs-unregistered-list">
					<div class="mcs-empty-state mcs-initial-state" id="mcs-unreg-empty">
						<span class="dashicons dashicons-warning"></span>
						<p><?php esc_html_e( 'Use the dashboard "Find Unregistered Files" button to scan for orphaned uploads.', 'media-cleanup-scanner' ); ?></p>
					</div>
				</div>
			</div>

			<!-- ============================================================
			     Settings Tab
			     ============================================================ -->
			<div class="mcs-main-panel" id="mcs-panel-settings">
				<div class="mcs-panel-header">
					<h2><?php esc_html_e( 'Settings', 'media-cleanup-scanner' ); ?></h2>
				</div>
				<form id="mcs-settings-form" class="mcs-settings-form">
					<fieldset>
						<legend><?php esc_html_e( 'Scheduled Scans', 'media-cleanup-scanner' ); ?></legend>
						<label>
							<input type="checkbox" name="scheduled_enabled" id="mcs-sched-enabled" />
							<?php esc_html_e( 'Enable automated scheduled scans', 'media-cleanup-scanner' ); ?>
						</label>
						<div class="mcs-setting-row">
							<label for="mcs-sched-frequency"><?php esc_html_e( 'Frequency:', 'media-cleanup-scanner' ); ?></label>
							<select name="scheduled_frequency" id="mcs-sched-frequency">
								<option value="mcs_daily"><?php esc_html_e( 'Daily', 'media-cleanup-scanner' ); ?></option>
								<option value="mcs_weekly" selected><?php esc_html_e( 'Weekly', 'media-cleanup-scanner' ); ?></option>
							</select>
						</div>
						<label>
							<input type="checkbox" name="email_report" id="mcs-sched-email" checked />
							<?php esc_html_e( 'Send email report after each scan', 'media-cleanup-scanner' ); ?>
						</label>
						<div class="mcs-setting-row">
							<label for="mcs-sched-email-addr"><?php esc_html_e( 'Report Email:', 'media-cleanup-scanner' ); ?></label>
							<input type="email" name="email_address" id="mcs-sched-email-addr"
								   value="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" />
						</div>
					</fieldset>

					<fieldset>
						<legend><?php esc_html_e( 'Auto-Cleanup', 'media-cleanup-scanner' ); ?></legend>
						<label>
							<input type="checkbox" name="auto_trash" id="mcs-sched-auto-trash" />
							<?php esc_html_e( 'Auto-trash items unused for:', 'media-cleanup-scanner' ); ?>
						</label>
						<select name="auto_trash_days" id="mcs-sched-auto-trash-days">
							<option value="30"><?php esc_html_e( '30 days', 'media-cleanup-scanner' ); ?></option>
							<option value="60" selected><?php esc_html_e( '60 days', 'media-cleanup-scanner' ); ?></option>
							<option value="90"><?php esc_html_e( '90 days', 'media-cleanup-scanner' ); ?></option>
						</select>
					</fieldset>

					<fieldset>
						<legend><?php esc_html_e( 'Safety', 'media-cleanup-scanner' ); ?></legend>
						<label>
							<input type="checkbox" name="safe_mode" id="mcs-safe-mode" checked />
							<?php esc_html_e( 'Safe Mode (suggest only, never auto-delete)', 'media-cleanup-scanner' ); ?>
						</label>
					</fieldset>

					<fieldset>
						<legend><?php esc_html_e( 'Duplicate Detection', 'media-cleanup-scanner' ); ?></legend>
						<div class="mcs-setting-row">
							<label for="mcs-dup-threshold"><?php esc_html_e( 'Similarity Threshold:', 'media-cleanup-scanner' ); ?></label>
							<input type="range" name="similarity_threshold" id="mcs-dup-threshold"
								   min="0.5" max="1.0" step="0.05" value="0.85" />
							<span id="mcs-dup-threshold-val">0.85</span>
						</div>
					</fieldset>

					<div class="mcs-setting-actions">
						<button type="submit" class="button button-primary" id="mcs-btn-save-settings">
							<?php esc_html_e( 'Save Settings', 'media-cleanup-scanner' ); ?>
						</button>
					</div>
				</form>

				<!-- Scan History -->
				<div class="mcs-scan-history">
					<h3><?php esc_html_e( 'Scan History', 'media-cleanup-scanner' ); ?></h3>
					<div id="mcs-scan-history-table">
						<div class="mcs-empty-state mcs-initial-state">
							<p><?php esc_html_e( 'No scan history yet. Run your first scan to start tracking results.', 'media-cleanup-scanner' ); ?></p>
						</div>
					</div>
				</div>
			</div>

			<!-- Status / Notices -->
			<div class="mcs-notices" id="mcs-notices"></div>

			<!-- Confirmation Modal -->
			<div class="mcs-modal-overlay mcs-hidden" id="mcs-modal">
				<div class="mcs-modal">
					<div class="mcs-modal-icon mcs-icon-warning">
						<span class="dashicons dashicons-info"></span>
					</div>
					<h2 id="mcs-modal-title"><?php esc_html_e( 'Confirm Action', 'media-cleanup-scanner' ); ?></h2>
					<p id="mcs-modal-message"></p>
					<div class="mcs-modal-actions">
						<button type="button" class="button" id="mcs-modal-cancel">
							<?php esc_html_e( 'Cancel', 'media-cleanup-scanner' ); ?>
						</button>
						<button type="button" class="button button-primary" id="mcs-modal-confirm">
							<?php esc_html_e( 'Confirm', 'media-cleanup-scanner' ); ?>
						</button>
					</div>
				</div>
			</div>

			<!-- Lightbox -->
			<div class="mcs-lightbox-overlay mcs-hidden" id="mcs-lightbox">
				<div class="mcs-lightbox-content">
					<button type="button" class="mcs-lightbox-close" id="mcs-lightbox-close">&times;</button>
					<img id="mcs-lightbox-img" src="" alt="" />
					<div class="mcs-lightbox-info" id="mcs-lightbox-info"></div>
					<div class="mcs-lightbox-zoom-hint"><?php esc_html_e( 'Click image to zoom', 'media-cleanup-scanner' ); ?></div>
				</div>
			</div>

			<!-- Duplicate Comparison Modal -->
			<div class="mcs-modal-overlay mcs-hidden" id="mcs-compare-modal">
				<div class="mcs-modal mcs-modal-wide">
					<h2><?php esc_html_e( 'Compare Duplicates', 'media-cleanup-scanner' ); ?></h2>
					<div class="mcs-compare-view" id="mcs-compare-view"></div>
					<div class="mcs-modal-actions">
						<button type="button" class="button" id="mcs-compare-close">
							<?php esc_html_e( 'Close', 'media-cleanup-scanner' ); ?>
						</button>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

}
