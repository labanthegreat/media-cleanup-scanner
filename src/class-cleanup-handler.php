<?php
/**
 * Cleanup handler for deleting unused media.
 *
 * @package Jestart\MediaCleanup
 * @since   1.0.0
 */

namespace Jestart\MediaCleanup;

defined( 'ABSPATH' ) || exit;

/**
 * Handles deletion, trash, bulk cleanup, reference updates, export, and undo operations.
 *
 * @since   1.0.0
 * @package Jestart\MediaCleanup
 */
class Cleanup_Handler {

	/**
	 * Whether to perform a dry run (no actual deletions).
	 *
	 * @since 1.0.0
	 * @var   bool
	 */
	private bool $dry_run = false;

	/**
	 * Safe mode: only suggest, never auto-delete.
	 *
	 * @since 1.0.0
	 * @var   bool
	 */
	private bool $safe_mode = true;

	/**
	 * Safe delete mode: trash attachments instead of permanently deleting.
	 *
	 * @since 2.1.0
	 * @var   bool
	 */
	private bool $safe_delete = false;

	/**
	 * Running total of bytes recovered in this session.
	 *
	 * @since 1.0.0
	 * @var   int
	 */
	private int $space_recovered = 0;

	/**
	 * Option key for whitelist/ignore list.
	 *
	 * @since 2.0.0
	 * @var   string
	 */
	private const WHITELIST_OPTION = 'mcs_whitelist';

	/**
	 * Option key for last action (undo support).
	 *
	 * @since 2.0.0
	 * @var   string
	 */
	private const LAST_ACTION_OPTION = 'mcs_last_action';

	/**
	 * Option key for retention policy settings.
	 *
	 * @since 2.0.0
	 * @var   string
	 */
	private const RETENTION_OPTION = 'mcs_retention_policy';

	/**
	 * Set dry-run mode.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $enabled Whether dry-run is enabled.
	 * @return self Fluent interface.
	 */
	public function set_dry_run( bool $enabled ): self {
		$this->dry_run = $enabled;
		return $this;
	}

	/**
	 * Whether dry-run mode is active.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if dry-run mode is enabled.
	 */
	public function is_dry_run(): bool {
		return $this->dry_run;
	}

	/**
	 * Set safe mode.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $enabled Whether safe mode is enabled.
	 * @return self Fluent interface.
	 */
	public function set_safe_mode( bool $enabled ): self {
		$this->safe_mode = $enabled;
		return $this;
	}

	/**
	 * Whether safe mode is active.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if safe mode is enabled.
	 */
	public function is_safe_mode(): bool {
		return $this->safe_mode;
	}

	/**
	 * Set safe delete mode (trash instead of permanent delete).
	 *
	 * @since 2.1.0
	 *
	 * @param bool $enabled Whether safe delete is enabled.
	 * @return self Fluent interface.
	 */
	public function set_safe_delete( bool $enabled ): self {
		$this->safe_delete = $enabled;
		return $this;
	}

	/**
	 * Whether safe delete mode is active.
	 *
	 * @since 2.1.0
	 *
	 * @return bool True if safe delete mode is enabled.
	 */
	public function is_safe_delete(): bool {
		return $this->safe_delete;
	}

	/**
	 * Get total space recovered in bytes during this session.
	 *
	 * @since 1.0.0
	 *
	 * @return int Total bytes recovered.
	 */
	public function get_space_recovered(): int {
		return $this->space_recovered;
	}

	/**
	 * Move selected attachments to trash.
	 *
	 * @since 1.0.0
	 *
	 * @param list<int> $attachment_ids List of attachment IDs to trash.
	 * @return array{trashed: int, failed: int, space: int, errors: list<string>, dry_run: bool} Operation result.
	 */
	public function trash_attachments( array $attachment_ids ): array {
		return $this->process_attachments( $attachment_ids, 'trash' );
	}

	/**
	 * Permanently delete selected attachments.
	 *
	 * When safe_delete mode is enabled, attachments are moved to trash
	 * instead of being permanently deleted.
	 *
	 * @since 1.0.0
	 *
	 * @param list<int> $attachment_ids List of attachment IDs to delete permanently.
	 * @return array{deleted?: int, trashed?: int, failed: int, space: int, errors: list<string>, dry_run: bool} Operation result.
	 */
	public function delete_attachments( array $attachment_ids ): array {
		if ( $this->safe_delete ) {
			return $this->process_attachments( $attachment_ids, 'trash' );
		}

		return $this->process_attachments( $attachment_ids, 'delete' );
	}

	/**
	 * Process attachments for either trashing or permanent deletion.
	 *
	 * @since 2.0.0
	 *
	 * @param list<int> $attachment_ids List of attachment IDs.
	 * @param string    $action         Either 'trash' or 'delete'.
	 * @return array{trashed?: int, deleted?: int, failed: int, space: int, errors: list<string>, dry_run: bool}
	 */
	private function process_attachments( array $attachment_ids, string $action ): array {
		$count_key = 'trash' === $action ? 'trashed' : 'deleted';

		$result = [
			$count_key => 0,
			'failed'   => 0,
			'space'    => 0,
			'errors'   => [],
			'dry_run'  => $this->dry_run,
		];

		$whitelist      = $this->get_whitelist();
		$attachment_ids = array_filter(
			$attachment_ids,
			static fn( int $id ) => ! in_array( $id, $whitelist, true )
		);

		$affected_ids = [];

		foreach ( $attachment_ids as $id ) {
			$id = (int) $id;

			if ( ! $id || 'attachment' !== get_post_type( $id ) ) {
				$result['errors'][] = sprintf( 'ID %d is not a valid attachment.', $id );
				++$result['failed'];
				continue;
			}

			$filesize = $this->get_attachment_total_size( $id );

			if ( $this->dry_run ) {
				$result['space'] += $filesize;
				++$result[ $count_key ];
				continue;
			}

			if ( $this->safe_mode ) {
				$label = 'trash' === $action ? 'trashed' : 'permanently deleted';
				$result['errors'][] = sprintf( 'Safe mode enabled: ID %d would be %s.', $id, $label );
				$result['space']   += $filesize;
				++$result[ $count_key ];
				continue;
			}

			$success = $this->execute_attachment_action( $id, $action );

			if ( $success ) {
				$result['space'] += $filesize;
				$this->space_recovered += $filesize;
				++$result[ $count_key ];
				$affected_ids[] = $id;
			} else {
				$verb = 'trash' === $action ? 'trash' : 'permanently delete';
				$result['errors'][] = sprintf( 'Failed to %s attachment ID %d.', $verb, $id );
				++$result['failed'];
			}
		}

		if ( 'trash' === $action && ! empty( $affected_ids ) && ! $this->dry_run && ! $this->safe_mode ) {
			$this->store_last_action( 'trash', $affected_ids );
		}

		return $result;
	}

	/**
	 * Execute the actual trash or delete operation on a single attachment.
	 *
	 * @since 2.0.0
	 *
	 * @param int    $attachment_id Attachment post ID.
	 * @param string $action        Either 'trash' or 'delete'.
	 * @return bool True on success.
	 */
	private function execute_attachment_action( int $attachment_id, string $action ): bool {
		if ( 'delete' === $action ) {
			$this->remove_references( $attachment_id );
			return (bool) wp_delete_attachment( $attachment_id, true );
		}

		return (bool) wp_trash_post( $attachment_id );
	}

	/**
	 * Calculate total disk space of an attachment including its thumbnails.
	 *
	 * @since 2.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return int Total size in bytes.
	 */
	private function get_attachment_total_size( int $attachment_id ): int {
		$file     = get_attached_file( $attachment_id );
		$filesize = $file && file_exists( $file ) ? (int) filesize( $file ) : 0;

		return $filesize + $this->get_thumbnails_size( $attachment_id );
	}

	/**
	 * Delete unregistered files (files with no attachment post).
	 *
	 * @since 1.0.0
	 *
	 * @param list<string> $file_paths Absolute file paths to delete.
	 * @return array{deleted: int, failed: int, space: int, errors: list<string>, dry_run: bool} Operation result.
	 */
	public function delete_unregistered_files( array $file_paths ): array {
		$result = [
			'deleted' => 0,
			'failed'  => 0,
			'space'   => 0,
			'errors'  => [],
			'dry_run' => $this->dry_run,
		];

		$upload_dir = wp_upload_dir();
		$base_dir   = wp_normalize_path( $upload_dir['basedir'] );

		foreach ( $file_paths as $path ) {
			$normalized = wp_normalize_path( $path );

			if ( ! str_starts_with( $normalized, $base_dir ) ) {
				$result['errors'][] = sprintf( 'Path outside uploads directory: %s', $path );
				++$result['failed'];
				continue;
			}

			if ( ! file_exists( $path ) ) {
				$result['errors'][] = sprintf( 'File not found: %s', $path );
				++$result['failed'];
				continue;
			}

			$filesize = (int) filesize( $path );

			if ( $this->dry_run ) {
				$result['space'] += $filesize;
				++$result['deleted'];
				continue;
			}

			if ( wp_delete_file_from_directory( $path, $base_dir ) ) {
				$result['space'] += $filesize;
				$this->space_recovered += $filesize;
				++$result['deleted'];
			} else {
				$result['errors'][] = sprintf( 'Could not delete file: %s', $path );
				++$result['failed'];
			}
		}

		return $result;
	}

	/**
	 * Bulk-trash all unused attachments identified by the scanner.
	 *
	 * @since 1.0.0
	 *
	 * @param Media_Scanner $scanner Scanner instance.
	 * @return array{trashed: int, failed: int, space: int, errors: list<string>, dry_run: bool} Operation result.
	 */
	public function trash_all_unused( Media_Scanner $scanner ): array {
		$all_ids = [];
		$offset  = 0;
		$limit   = 500;

		do {
			$batch = $scanner->scan_unused( $offset, $limit );
			foreach ( $batch['items'] as $item ) {
				$all_ids[] = $item['id'];
			}
			$offset = $batch['scanned'];
		} while ( ! $batch['done'] );

		return $this->trash_attachments( $all_ids );
	}

	/**
	 * Remove broken references from post content, postmeta, etc. before deletion.
	 *
	 * @since 2.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return int Number of references removed.
	 */
	public function remove_references( int $attachment_id ): int {
		$url = wp_get_attachment_url( $attachment_id );
		if ( ! $url ) {
			return 0;
		}

		$removed  = 0;
		$removed += $this->remove_content_references( $attachment_id, $url );
		$removed += $this->remove_thumbnail_references( $attachment_id );
		$removed += $this->remove_woo_gallery_references( $attachment_id );

		return $removed;
	}

	/**
	 * Remove references to an attachment from post_content.
	 *
	 * @since 2.0.0
	 *
	 * @param int    $attachment_id Attachment post ID.
	 * @param string $url           Attachment URL.
	 * @return int Number of posts updated.
	 */
	private function remove_content_references( int $attachment_id, string $url ): int {
		global $wpdb;

		$posts_with_ref = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM {$wpdb->posts}
				 WHERE post_content LIKE %s
				   AND post_type != 'attachment'",
				'%' . $wpdb->esc_like( $url ) . '%'
			)
		);

		$removed = 0;

		foreach ( $posts_with_ref as $post ) {
			$new_content = $post->post_content;

			$new_content = preg_replace(
				'/<img[^>]*src=["\']' . preg_quote( $url, '/' ) . '["\'][^>]*\/?>/i',
				'',
				$new_content
			);

			$new_content = preg_replace( '/<figure[^>]*>\s*<\/figure>/', '', $new_content );

			$new_content = preg_replace(
				'/<!-- wp:image \{"id":' . $attachment_id . '[^}]*\} -->.+?<!-- \/wp:image -->/s',
				'',
				$new_content
			);

			if ( $new_content !== $post->post_content ) {
				$wpdb->update(
					$wpdb->posts,
					[ 'post_content' => $new_content ],
					[ 'ID' => $post->ID ],
					[ '%s' ],
					[ '%d' ]
				);
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * Remove _thumbnail_id references pointing to an attachment.
	 *
	 * @since 2.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return int Number of rows deleted.
	 */
	private function remove_thumbnail_references( int $attachment_id ): int {
		global $wpdb;

		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta}
				 WHERE meta_key = '_thumbnail_id' AND meta_value = %s",
				(string) $attachment_id
			)
		);

		return max( 0, (int) $deleted );
	}

	/**
	 * Remove an attachment ID from WooCommerce product gallery meta values.
	 *
	 * @since 2.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return int Number of galleries updated.
	 */
	private function remove_woo_gallery_references( int $attachment_id ): int {
		global $wpdb;

		$galleries = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, meta_value FROM {$wpdb->postmeta}
				 WHERE meta_key = '_product_image_gallery'
				   AND FIND_IN_SET(%s, meta_value)",
				(string) $attachment_id
			)
		);

		$removed = 0;

		foreach ( $galleries as $gallery ) {
			$ids     = array_filter( explode( ',', $gallery->meta_value ) );
			$new_ids = array_filter( $ids, static fn( string $id ) => (int) $id !== $attachment_id );
			$wpdb->update(
				$wpdb->postmeta,
				[ 'meta_value' => implode( ',', $new_ids ) ],
				[ 'meta_id' => $gallery->meta_id ],
				[ '%s' ],
				[ '%d' ]
			);
			++$removed;
		}

		return $removed;
	}

	/**
	 * Export unused media list as CSV data.
	 *
	 * @since 2.0.0
	 *
	 * @param list<array{id: int, filename: string, filesize: int, mime: string, date: string, url: string}> $items Unused items.
	 * @return string CSV string.
	 */
	public function export_unused_csv( array $items ): string {
		$output = fopen( 'php://temp', 'r+' );
		if ( ! $output ) {
			return '';
		}

		fputcsv( $output, [ 'ID', 'Filename', 'Size (bytes)', 'MIME Type', 'Date', 'URL' ] );

		foreach ( $items as $item ) {
			fputcsv( $output, [
				$item['id'],
				$item['filename'],
				$item['filesize'],
				$item['mime'],
				$item['date'],
				$item['url'],
			] );
		}

		rewind( $output );
		$csv = stream_get_contents( $output );
		fclose( $output );

		return $csv ?: '';
	}

	/**
	 * Get the whitelist of attachment IDs to ignore.
	 *
	 * @since 2.0.0
	 *
	 * @return list<int> Whitelisted attachment IDs.
	 */
	public function get_whitelist(): array {
		$whitelist = get_option( self::WHITELIST_OPTION, [] );
		return is_array( $whitelist ) ? array_map( 'intval', $whitelist ) : [];
	}

	/**
	 * Add attachment IDs to the whitelist.
	 *
	 * @since 2.0.0
	 *
	 * @param list<int> $ids Attachment IDs to whitelist.
	 * @return void
	 */
	public function add_to_whitelist( array $ids ): void {
		$whitelist = $this->get_whitelist();
		$whitelist = array_unique( array_merge( $whitelist, array_map( 'intval', $ids ) ) );
		update_option( self::WHITELIST_OPTION, $whitelist, false );
	}

	/**
	 * Remove attachment IDs from the whitelist.
	 *
	 * @since 2.0.0
	 *
	 * @param list<int> $ids Attachment IDs to remove from whitelist.
	 * @return void
	 */
	public function remove_from_whitelist( array $ids ): void {
		$whitelist = $this->get_whitelist();
		$ids_int   = array_map( 'intval', $ids );
		$whitelist = array_values( array_filter(
			$whitelist,
			static fn( int $id ) => ! in_array( $id, $ids_int, true )
		) );
		update_option( self::WHITELIST_OPTION, $whitelist, false );
	}

	/**
	 * Undo the last trash action (restore from trash).
	 *
	 * @since 2.0.0
	 *
	 * @return array{restored: int, failed: int, errors: list<string>} Undo operation result.
	 */
	public function undo_last_action(): array {
		$result = [
			'restored' => 0,
			'failed'   => 0,
			'errors'   => [],
		];

		$last_action = get_option( self::LAST_ACTION_OPTION, null );
		if ( ! $last_action || ! is_array( $last_action ) ) {
			$result['errors'][] = 'No action to undo.';
			return $result;
		}

		if ( 'trash' !== ( $last_action['type'] ?? '' ) ) {
			$result['errors'][] = 'Only trash actions can be undone.';
			return $result;
		}

		foreach ( $last_action['ids'] as $id ) {
			$restored = wp_untrash_post( (int) $id );
			if ( $restored ) {
				++$result['restored'];
			} else {
				$result['errors'][] = sprintf( 'Failed to restore attachment ID %d.', $id );
				++$result['failed'];
			}
		}

		delete_option( self::LAST_ACTION_OPTION );

		return $result;
	}

	/**
	 * Get last action data for undo display.
	 *
	 * @since 2.0.0
	 *
	 * @return array{type: string, ids: list<int>, date: string}|null Last action data, or null if none.
	 */
	public function get_last_action(): ?array {
		$action = get_option( self::LAST_ACTION_OPTION, null );
		return is_array( $action ) ? $action : null;
	}

	/**
	 * Get retention policy settings.
	 *
	 * @since 2.0.0
	 *
	 * @return array{enabled: bool, days: int, action: string} Retention policy configuration.
	 */
	public function get_retention_policy(): array {
		$defaults = [
			'enabled' => false,
			'days'    => 60,
			'action'  => 'trash',
		];

		$policy = get_option( self::RETENTION_OPTION, [] );
		return is_array( $policy ) ? array_merge( $defaults, $policy ) : $defaults;
	}

	/**
	 * Update retention policy settings.
	 *
	 * @since 2.0.0
	 *
	 * @param array $policy Policy settings to merge with current values.
	 * @return void
	 */
	public function update_retention_policy( array $policy ): void {
		$current = $this->get_retention_policy();
		update_option( self::RETENTION_OPTION, array_merge( $current, $policy ), false );
	}

	/**
	 * Store last action for undo support.
	 *
	 * @since 2.0.0
	 *
	 * @param string    $type Action type: 'trash' or 'delete'.
	 * @param list<int> $ids  Attachment IDs affected.
	 * @return void
	 */
	private function store_last_action( string $type, array $ids ): void {
		update_option( self::LAST_ACTION_OPTION, [
			'type' => $type,
			'ids'  => $ids,
			'date' => current_time( 'mysql' ),
		], false );
	}

	/**
	 * Calculate total disk space of generated thumbnails for an attachment.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return int Size in bytes.
	 */
	private function get_thumbnails_size( int $attachment_id ): int {
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $meta ) || empty( $meta['sizes'] ) ) {
			return 0;
		}

		$file = get_attached_file( $attachment_id );
		if ( ! $file ) {
			return 0;
		}

		$dir  = dirname( $file );
		$size = 0;

		foreach ( $meta['sizes'] as $thumb_data ) {
			if ( ! empty( $thumb_data['file'] ) ) {
				$thumb_path = $dir . '/' . $thumb_data['file'];
				if ( file_exists( $thumb_path ) ) {
					$size += (int) filesize( $thumb_path );
				}
			}
		}

		return $size;
	}
}
