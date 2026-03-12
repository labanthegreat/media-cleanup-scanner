<?php
/**
 * WP-CLI commands for Media Cleanup Scanner.
 *
 * @package Jestart\MediaCleanup
 * @since   2.0.0
 */

namespace Jestart\MediaCleanup;

defined( 'ABSPATH' ) || exit;

/**
 * Manage media cleanup operations from the command line.
 *
 * ## EXAMPLES
 *
 *     wp media-cleanup scan
 *     wp media-cleanup delete --unused --dry-run
 *     wp media-cleanup duplicates
 *     wp media-cleanup optimize --quality=balanced
 *     wp media-cleanup stats
 *     wp media-cleanup unregistered
 *
 * @since   2.0.0
 * @package Jestart\MediaCleanup
 */
class MCS_CLI {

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
	 * Image optimizer instance.
	 *
	 * @since 2.0.0
	 * @var   Image_Optimizer
	 */
	private Image_Optimizer $optimizer;

	/**
	 * Constructor.
	 *
	 * @since 2.0.0
	 *
	 * @param Media_Scanner    $scanner    Scanner instance.
	 * @param Cleanup_Handler  $cleanup    Cleanup handler.
	 * @param Duplicate_Finder $duplicates Duplicate finder.
	 * @param Image_Optimizer  $optimizer  Image optimizer.
	 */
	public function __construct(
		Media_Scanner $scanner,
		Cleanup_Handler $cleanup,
		Duplicate_Finder $duplicates,
		Image_Optimizer $optimizer
	) {
		$this->scanner    = $scanner;
		$this->cleanup    = $cleanup;
		$this->duplicates = $duplicates;
		$this->optimizer  = $optimizer;
	}

	/**
	 * Run a full scan of the media library for unused attachments.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - count
	 * ---
	 *
	 * [--limit=<number>]
	 * : Maximum number of results to display.
	 * ---
	 * default: 0
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp media-cleanup scan
	 *     wp media-cleanup scan --format=csv
	 *
	 * @since 2.0.0
	 *
	 * @param list<string> $args       Positional arguments.
	 * @param array        $assoc_args Named arguments.
	 * @return void
	 */
	public function scan( array $args, array $assoc_args ): void {
		$format = $assoc_args['format'] ?? 'table';
		$limit  = (int) ( $assoc_args['limit'] ?? 0 );

		\WP_CLI::log( 'Scanning media library for unused attachments...' );

		$all_unused = $this->collect_all_unused();

		if ( empty( $all_unused ) ) {
			\WP_CLI::success( 'No unused media found. Your library is clean!' );
			return;
		}

		if ( $limit > 0 ) {
			$all_unused = array_slice( $all_unused, 0, $limit );
		}

		$total_size = array_sum( array_column( $all_unused, 'filesize' ) );

		\WP_CLI::log( '' );
		\WP_CLI::log( sprintf( 'Found %d unused attachments (%s recoverable).', count( $all_unused ), size_format( $total_size ) ) );

		if ( 'count' === $format ) {
			\WP_CLI::log( (string) count( $all_unused ) );
			return;
		}

		$table_data = array_map( static function ( array $item ): array {
			return [
				'ID'       => $item['id'],
				'Filename' => $item['filename'],
				'Size'     => size_format( $item['filesize'] ),
				'Type'     => $item['mime'],
				'Date'     => substr( $item['date'], 0, 10 ),
			];
		}, $all_unused );

		\WP_CLI\Utils\format_items( $format, $table_data, [ 'ID', 'Filename', 'Size', 'Type', 'Date' ] );
	}

	/**
	 * Delete unused media attachments.
	 *
	 * ## OPTIONS
	 *
	 * [--unused]
	 * : Target unused attachments.
	 *
	 * [--dry-run]
	 * : Show what would be deleted without actually deleting.
	 *
	 * [--force]
	 * : Permanently delete instead of trashing.
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp media-cleanup delete --unused --dry-run
	 *     wp media-cleanup delete --unused --force --yes
	 *
	 * @since 2.0.0
	 *
	 * @param list<string> $args       Positional arguments.
	 * @param array        $assoc_args Named arguments.
	 * @return void
	 */
	public function delete( array $args, array $assoc_args ): void {
		if ( ! isset( $assoc_args['unused'] ) ) {
			\WP_CLI::error( 'Please specify --unused to target unused attachments.' );
		}

		$dry_run = isset( $assoc_args['dry-run'] );
		$force   = isset( $assoc_args['force'] );

		\WP_CLI::log( 'Scanning for unused attachments...' );

		$all_unused = $this->collect_all_unused();

		if ( empty( $all_unused ) ) {
			\WP_CLI::success( 'No unused media found.' );
			return;
		}

		$ids        = array_column( $all_unused, 'id' );
		$total_size = array_sum( array_column( $all_unused, 'filesize' ) );
		$action     = $force ? 'permanently delete' : 'trash';

		\WP_CLI::log( sprintf(
			'Found %d unused attachments (%s). Will %s them.',
			count( $ids ),
			size_format( $total_size ),
			$action
		) );

		if ( $dry_run ) {
			\WP_CLI::success( sprintf( '[DRY RUN] Would %s %d attachments, recovering %s.', $action, count( $ids ), size_format( $total_size ) ) );
			return;
		}

		if ( ! isset( $assoc_args['yes'] ) ) {
			\WP_CLI::confirm( sprintf( 'Are you sure you want to %s %d attachments?', $action, count( $ids ) ) );
		}

		$this->cleanup->set_dry_run( false );
		$this->cleanup->set_safe_mode( false );

		$progress = \WP_CLI\Utils\make_progress_bar( ucfirst( $action ) . ' attachments', count( $ids ) );
		$deleted  = 0;
		$failed   = 0;

		$batch_size = 50;
		$batches    = array_chunk( $ids, $batch_size );

		foreach ( $batches as $batch ) {
			if ( $force ) {
				$result = $this->cleanup->delete_attachments( $batch );
				$deleted += $result['deleted'];
			} else {
				$result = $this->cleanup->trash_attachments( $batch );
				$deleted += $result['trashed'];
			}
			$failed += $result['failed'];

			for ( $i = 0, $c = count( $batch ); $i < $c; $i++ ) {
				$progress->tick();
			}
		}

		$progress->finish();

		\WP_CLI::success( sprintf(
			'%s %d attachments. %d failed. Space recovered: %s.',
			$force ? 'Deleted' : 'Trashed',
			$deleted,
			$failed,
			size_format( $this->cleanup->get_space_recovered() )
		) );
	}

	/**
	 * List duplicate media files.
	 *
	 * ## OPTIONS
	 *
	 * [--method=<method>]
	 * : Detection method.
	 * ---
	 * default: all
	 * options:
	 *   - hash
	 *   - size
	 *   - filename
	 *   - visual
	 *   - all
	 * ---
	 *
	 * [--threshold=<threshold>]
	 * : Similarity threshold for filename matching (0.0-1.0).
	 * ---
	 * default: 0.85
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp media-cleanup duplicates
	 *     wp media-cleanup duplicates --method=hash
	 *     wp media-cleanup duplicates --method=visual --threshold=0.90
	 *
	 * @since 2.0.0
	 *
	 * @param list<string> $args       Positional arguments.
	 * @param array        $assoc_args Named arguments.
	 * @return void
	 */
	public function duplicates( array $args, array $assoc_args ): void {
		$method    = $assoc_args['method'] ?? 'all';
		$threshold = (float) ( $assoc_args['threshold'] ?? 0.85 );
		$format    = $assoc_args['format'] ?? 'table';

		$this->duplicates->set_similarity_threshold( $threshold );

		\WP_CLI::log( sprintf( 'Scanning for duplicate media (method: %s)...', $method ) );

		$groups = $this->duplicates->find_duplicates( $method );

		if ( empty( $groups ) ) {
			\WP_CLI::success( 'No duplicates found.' );
			return;
		}

		$total_wasted = 0;
		$table_data   = [];

		foreach ( $groups as $group ) {
			$table_data[] = [
				'Group'    => $group['group_id'],
				'Role'     => 'ORIGINAL',
				'ID'       => $group['original']['id'],
				'Filename' => $group['original']['filename'],
				'Size'     => size_format( $group['original']['filesize'] ),
				'Match'    => $group['match_type'],
			];

			foreach ( $group['duplicates'] as $dup ) {
				$total_wasted += $dup['filesize'];
				$table_data[] = [
					'Group'    => $group['group_id'],
					'Role'     => 'DUPLICATE',
					'ID'       => $dup['id'],
					'Filename' => $dup['filename'],
					'Size'     => size_format( $dup['filesize'] ),
					'Match'    => $group['match_type'],
				];
			}
		}

		\WP_CLI::log( sprintf(
			'Found %d duplicate groups. Potential space savings: %s.',
			count( $groups ),
			size_format( $total_wasted )
		) );

		\WP_CLI\Utils\format_items( $format, $table_data, [ 'Group', 'Role', 'ID', 'Filename', 'Size', 'Match' ] );
	}

	/**
	 * Bulk optimize images in the media library.
	 *
	 * ## OPTIONS
	 *
	 * [--quality=<quality>]
	 * : Quality preset.
	 * ---
	 * default: balanced
	 * options:
	 *   - lossless
	 *   - balanced
	 *   - aggressive
	 * ---
	 *
	 * [--max-width=<pixels>]
	 * : Maximum image width.
	 * ---
	 * default: 2560
	 * ---
	 *
	 * [--max-height=<pixels>]
	 * : Maximum image height.
	 * ---
	 * default: 2560
	 * ---
	 *
	 * [--webp]
	 * : Convert images to WebP format.
	 *
	 * [--strip-exif]
	 * : Strip EXIF data from images.
	 *
	 * [--limit=<number>]
	 * : Limit number of images to optimize.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--dry-run]
	 * : Show what would be optimized without making changes.
	 *
	 * ## EXAMPLES
	 *
	 *     wp media-cleanup optimize
	 *     wp media-cleanup optimize --quality=aggressive --webp
	 *     wp media-cleanup optimize --quality=lossless --strip-exif
	 *
	 * @since 2.0.0
	 *
	 * @param list<string> $args       Positional arguments.
	 * @param array        $assoc_args Named arguments.
	 * @return void
	 */
	public function optimize( array $args, array $assoc_args ): void {
		$quality    = $assoc_args['quality'] ?? 'balanced';
		$max_width  = (int) ( $assoc_args['max-width'] ?? 2560 );
		$max_height = (int) ( $assoc_args['max-height'] ?? 2560 );
		$webp       = isset( $assoc_args['webp'] );
		$strip_exif = isset( $assoc_args['strip-exif'] );
		$limit      = (int) ( $assoc_args['limit'] ?? 0 );
		$dry_run    = isset( $assoc_args['dry-run'] );

		$this->optimizer->set_quality( $quality );
		$this->optimizer->set_max_dimensions( $max_width, $max_height );
		$this->optimizer->set_convert_to_webp( $webp );
		$this->optimizer->set_strip_exif( $strip_exif );

		$ids = $this->optimizer->get_optimizable_attachments();

		if ( $limit > 0 ) {
			$ids = array_slice( $ids, 0, $limit );
		}

		if ( empty( $ids ) ) {
			\WP_CLI::success( 'No optimizable images found.' );
			return;
		}

		\WP_CLI::log( sprintf(
			'Optimizing %d images (quality: %s, max: %dx%d%s%s)...',
			count( $ids ),
			$quality,
			$max_width,
			$max_height,
			$webp ? ', WebP' : '',
			$strip_exif ? ', strip EXIF' : ''
		) );

		if ( $dry_run ) {
			\WP_CLI::success( sprintf( '[DRY RUN] Would optimize %d images.', count( $ids ) ) );
			return;
		}

		$progress    = \WP_CLI\Utils\make_progress_bar( 'Optimizing images', count( $ids ) );
		$total_saved = 0;
		$optimized   = 0;
		$skipped     = 0;

		foreach ( $ids as $id ) {
			$result = $this->optimizer->optimize_attachment( $id );

			if ( $result['success'] && $result['saved'] > 0 ) {
				++$optimized;
				$total_saved += $result['saved'];
			} else {
				++$skipped;
			}

			$progress->tick();
		}

		$progress->finish();

		\WP_CLI::success( sprintf(
			'Optimized %d images, skipped %d. Total space saved: %s.',
			$optimized,
			$skipped,
			size_format( $total_saved )
		) );
	}

	/**
	 * Show media library statistics.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp media-cleanup stats
	 *     wp media-cleanup stats --format=json
	 *
	 * @since 2.0.0
	 *
	 * @param list<string> $args       Positional arguments.
	 * @param array        $assoc_args Named arguments.
	 * @return void
	 */
	public function stats( array $args, array $assoc_args ): void {
		$format = $assoc_args['format'] ?? 'table';

		$stats     = $this->scanner->get_stats();
		$opt_stats = $this->optimizer->get_optimization_stats();

		$rows = [
			[ 'Metric' => 'Total Attachments', 'Value' => number_format( $stats['total_attachments'] ) ],
			[ 'Metric' => 'Total Disk Usage', 'Value' => size_format( $stats['total_disk_usage'] ) ],
			[ 'Metric' => 'Images Optimized', 'Value' => number_format( $opt_stats['total_optimized'] ) ],
			[ 'Metric' => 'Space Saved by Optimization', 'Value' => size_format( $opt_stats['total_saved'] ) ],
		];

		\WP_CLI::log( "\n=== Media Library Statistics ===\n" );
		\WP_CLI\Utils\format_items( $format, $rows, [ 'Metric', 'Value' ] );

		if ( ! empty( $stats['type_breakdown'] ) && 'table' === $format ) {
			\WP_CLI::log( "\n=== Media Type Breakdown ===\n" );

			$type_rows = [];
			foreach ( $stats['type_breakdown'] as $mime => $count ) {
				$type_rows[] = [
					'MIME Type' => $mime,
					'Count'     => number_format( $count ),
				];
			}

			\WP_CLI\Utils\format_items( 'table', $type_rows, [ 'MIME Type', 'Count' ] );
		}
	}

	/**
	 * List unregistered (orphan) files in the uploads directory.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - count
	 * ---
	 *
	 * [--delete]
	 * : Delete the unregistered files.
	 *
	 * [--dry-run]
	 * : Show what would happen without making changes.
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp media-cleanup unregistered
	 *     wp media-cleanup unregistered --delete --dry-run
	 *
	 * @since 2.0.0
	 *
	 * @param list<string> $args       Positional arguments.
	 * @param array        $assoc_args Named arguments.
	 * @return void
	 */
	public function unregistered( array $args, array $assoc_args ): void {
		$format  = $assoc_args['format'] ?? 'table';
		$delete  = isset( $assoc_args['delete'] );
		$dry_run = isset( $assoc_args['dry-run'] );

		\WP_CLI::log( 'Scanning uploads directory for unregistered files...' );

		$files = $this->scanner->scan_unregistered();

		if ( empty( $files ) ) {
			\WP_CLI::success( 'No unregistered files found.' );
			return;
		}

		$total_size = array_sum( array_column( $files, 'filesize' ) );

		\WP_CLI::log( sprintf(
			'Found %d unregistered files (%s).',
			count( $files ),
			size_format( $total_size )
		) );

		if ( 'count' === $format && ! $delete ) {
			\WP_CLI::log( (string) count( $files ) );
			return;
		}

		if ( ! $delete ) {
			$table_data = array_map( static function ( array $item ): array {
				return [
					'Filename' => $item['filename'],
					'Size'     => size_format( $item['filesize'] ),
					'Modified' => $item['modified'],
					'Path'     => $item['path'],
				];
			}, $files );

			\WP_CLI\Utils\format_items( $format, $table_data, [ 'Filename', 'Size', 'Modified', 'Path' ] );
			return;
		}

		if ( $dry_run ) {
			\WP_CLI::success( sprintf(
				'[DRY RUN] Would delete %d unregistered files, recovering %s.',
				count( $files ),
				size_format( $total_size )
			) );
			return;
		}

		if ( ! isset( $assoc_args['yes'] ) ) {
			\WP_CLI::confirm( sprintf(
				'Are you sure you want to permanently delete %d unregistered files?',
				count( $files )
			) );
		}

		$paths    = array_column( $files, 'path' );
		$progress = \WP_CLI\Utils\make_progress_bar( 'Deleting files', count( $paths ) );

		$deleted = 0;
		$failed  = 0;

		$batch_size = 50;
		$batches    = array_chunk( $paths, $batch_size );

		foreach ( $batches as $batch ) {
			$result = $this->cleanup->delete_unregistered_files( $batch );
			$deleted += $result['deleted'];
			$failed  += $result['failed'];

			for ( $i = 0, $c = count( $batch ); $i < $c; $i++ ) {
				$progress->tick();
			}
		}

		$progress->finish();

		\WP_CLI::success( sprintf( 'Deleted %d files. %d failed.', $deleted, $failed ) );
	}

	/**
	 * Collect all unused attachments across all batches.
	 *
	 * @since 2.0.0
	 *
	 * @return list<array> All unused attachment items.
	 */
	private function collect_all_unused(): array {
		$all_unused = [];
		$offset     = 0;
		$batch_size = 500;

		do {
			$batch      = $this->scanner->scan_unused( $offset, $batch_size );
			$all_unused = array_merge( $all_unused, $batch['items'] );
			$offset     = $batch['scanned'];
		} while ( ! $batch['done'] );

		return $all_unused;
	}
}
