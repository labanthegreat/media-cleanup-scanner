<?php
/**
 * Broken media detector.
 *
 * @package Jestart\MediaCleanup
 * @since   2.1.0
 */

namespace Jestart\MediaCleanup;

defined( 'ABSPATH' ) || exit;

/**
 * Detects broken, missing, and corrupt media files in the WordPress media library.
 *
 * Checks for attachments whose physical files are missing from disk, thumbnails
 * that were never generated, zero-byte files, and broken image URLs in post content.
 *
 * @since   2.1.0
 * @package Jestart\MediaCleanup
 */
class Broken_Media_Detector {

	/**
	 * Batch size for database queries.
	 *
	 * @since 2.1.0
	 * @var   int
	 */
	private int $batch_size = 100;

	/**
	 * Collected broken media items from the last scan.
	 *
	 * @since 2.1.0
	 * @var   list<array{attachment_id: int, file_path: string, issue_type: string, details: string}>
	 */
	private array $results = [];

	/**
	 * Run the full broken media scan.
	 *
	 * Executes all individual scan methods and returns a combined list of
	 * broken media items found across every check.
	 *
	 * @since 2.1.0
	 *
	 * @return list<array{attachment_id: int, file_path: string, issue_type: string, details: string}>
	 */
	public function scan(): array {
		$this->results = [];

		$this->results = array_merge(
			$this->scan_missing_files(),
			$this->scan_missing_thumbnails(),
			$this->scan_zero_byte_files(),
			$this->scan_broken_content_urls()
		);

		return $this->results;
	}

	/**
	 * Scan for attachments whose physical files do not exist on disk.
	 *
	 * Checks the `_wp_attached_file` meta value for every attachment and
	 * verifies the corresponding file exists in the uploads directory.
	 *
	 * @since 2.1.0
	 *
	 * @return list<array{attachment_id: int, file_path: string, issue_type: string, details: string}>
	 */
	public function scan_missing_files(): array {
		global $wpdb;

		$upload_dir = wp_get_upload_dir();
		$base_dir   = $upload_dir['basedir'];
		$missing    = [];
		$offset     = 0;

		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, pm.meta_value AS file_path
					 FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attached_file'
					 WHERE p.post_type = 'attachment'
					 ORDER BY p.ID ASC
					 LIMIT %d OFFSET %d",
					$this->batch_size,
					$offset
				)
			);

			foreach ( $rows as $row ) {
				if ( empty( $row->file_path ) ) {
					continue;
				}

				$full_path = $base_dir . '/' . $row->file_path;

				if ( ! file_exists( $full_path ) ) {
					$missing[] = [
						'attachment_id' => (int) $row->ID,
						'file_path'     => $full_path,
						'issue_type'    => 'missing_file',
						'details'       => sprintf( 'File does not exist: %s', $row->file_path ),
					];
				}
			}

			$offset += $this->batch_size;
		} while ( count( $rows ) === $this->batch_size );

		return $missing;
	}

	/**
	 * Scan for attachments with missing thumbnail sizes.
	 *
	 * Compares the registered intermediate image sizes against the sizes
	 * stored in `_wp_attachment_metadata` and verifies the thumbnail files
	 * exist on disk.
	 *
	 * @since 2.1.0
	 *
	 * @return list<array{attachment_id: int, file_path: string, issue_type: string, details: string}>
	 */
	public function scan_missing_thumbnails(): array {
		global $wpdb;

		$upload_dir       = wp_get_upload_dir();
		$base_dir         = $upload_dir['basedir'];
		$registered_sizes = wp_get_registered_image_subsizes();
		$missing          = [];
		$offset           = 0;

		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, pm.meta_value AS file_path, pmd.meta_value AS metadata
					 FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attached_file'
					 LEFT JOIN {$wpdb->postmeta} pmd ON pmd.post_id = p.ID AND pmd.meta_key = '_wp_attachment_metadata'
					 WHERE p.post_type = 'attachment'
					   AND p.post_mime_type LIKE 'image/%%'
					 ORDER BY p.ID ASC
					 LIMIT %d OFFSET %d",
					$this->batch_size,
					$offset
				)
			);

			foreach ( $rows as $row ) {
				if ( empty( $row->metadata ) ) {
					continue;
				}

				$meta = maybe_unserialize( $row->metadata );
				if ( ! is_array( $meta ) || empty( $meta['file'] ) ) {
					continue;
				}

				$dir_prefix = dirname( $meta['file'] );
				$dir_prefix = '.' === $dir_prefix ? '' : $dir_prefix . '/';
				$sizes      = $meta['sizes'] ?? [];

				// Check each registered size that should exist.
				foreach ( $registered_sizes as $size_name => $size_data ) {
					if ( ! isset( $sizes[ $size_name ] ) ) {
						$missing[] = [
							'attachment_id' => (int) $row->ID,
							'file_path'     => $base_dir . '/' . $meta['file'],
							'issue_type'    => 'missing_thumb',
							'details'       => sprintf( 'Missing thumbnail size: %s (%dx%d)', $size_name, $size_data['width'], $size_data['height'] ),
						];
						continue;
					}

					// Size is registered in metadata — verify the file exists on disk.
					$thumb_path = $base_dir . '/' . $dir_prefix . $sizes[ $size_name ]['file'];

					if ( ! file_exists( $thumb_path ) ) {
						$missing[] = [
							'attachment_id' => (int) $row->ID,
							'file_path'     => $thumb_path,
							'issue_type'    => 'missing_thumb',
							'details'       => sprintf( 'Thumbnail file missing on disk: %s (%s)', $size_name, $sizes[ $size_name ]['file'] ),
						];
					}
				}
			}

			$offset += $this->batch_size;
		} while ( count( $rows ) === $this->batch_size );

		return $missing;
	}

	/**
	 * Scan for attachments with zero-byte (corrupt) files.
	 *
	 * Finds attachment files that exist on disk but have a size of 0 bytes,
	 * indicating corruption or incomplete uploads.
	 *
	 * @since 2.1.0
	 *
	 * @return list<array{attachment_id: int, file_path: string, issue_type: string, details: string}>
	 */
	public function scan_zero_byte_files(): array {
		global $wpdb;

		$upload_dir = wp_get_upload_dir();
		$base_dir   = $upload_dir['basedir'];
		$zero_byte  = [];
		$offset     = 0;

		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, pm.meta_value AS file_path
					 FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attached_file'
					 WHERE p.post_type = 'attachment'
					 ORDER BY p.ID ASC
					 LIMIT %d OFFSET %d",
					$this->batch_size,
					$offset
				)
			);

			foreach ( $rows as $row ) {
				if ( empty( $row->file_path ) ) {
					continue;
				}

				$full_path = $base_dir . '/' . $row->file_path;

				if ( file_exists( $full_path ) && 0 === (int) filesize( $full_path ) ) {
					$zero_byte[] = [
						'attachment_id' => (int) $row->ID,
						'file_path'     => $full_path,
						'issue_type'    => 'zero_byte',
						'details'       => sprintf( 'File is 0 bytes: %s', $row->file_path ),
					];
				}
			}

			$offset += $this->batch_size;
		} while ( count( $rows ) === $this->batch_size );

		return $zero_byte;
	}

	/**
	 * Scan post content for broken image and link URLs pointing to uploads.
	 *
	 * Parses `<img>` and `<a>` tags in post_content, extracts URLs that point
	 * to the uploads directory, and checks whether the referenced files exist
	 * on disk.
	 *
	 * @since 2.1.0
	 *
	 * @return list<array{attachment_id: int, file_path: string, issue_type: string, details: string}>
	 */
	public function scan_broken_content_urls(): array {
		global $wpdb;

		$upload_dir = wp_get_upload_dir();
		$base_dir   = $upload_dir['basedir'];
		$base_url   = $upload_dir['baseurl'];
		$broken     = [];
		$checked    = [];
		$offset     = 0;

		do {
			$posts = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_content FROM {$wpdb->posts}
					 WHERE post_content LIKE '%%/uploads/%%'
					   AND post_type != 'attachment'
					   AND post_status NOT IN ('auto-draft', 'trash')
					 ORDER BY ID ASC
					 LIMIT %d OFFSET %d",
					$this->batch_size,
					$offset
				)
			);

			$escaped_base = preg_quote( $base_url, '#' );

			foreach ( $posts as $post ) {
				// Match img src and a href attributes pointing to uploads.
				if ( ! preg_match_all( '#<(?:img|a)[^>]+(?:src|href)=["\'](' . $escaped_base . '/[^"\']+)["\']#i', $post->post_content, $matches ) ) {
					continue;
				}

				foreach ( $matches[1] as $url ) {
					// Avoid checking the same URL twice.
					if ( isset( $checked[ $url ] ) ) {
						if ( $checked[ $url ] ) {
							$broken[] = [
								'attachment_id' => (int) $post->ID,
								'file_path'     => $url,
								'issue_type'    => 'broken_url',
								'details'       => sprintf( 'Broken URL in post %d: %s', $post->ID, $url ),
							];
						}
						continue;
					}

					$relative_path = str_replace( $base_url . '/', '', $url );
					$full_path     = $base_dir . '/' . $relative_path;

					if ( ! file_exists( $full_path ) ) {
						$checked[ $url ] = true;
						$broken[]        = [
							'attachment_id' => (int) $post->ID,
							'file_path'     => $url,
							'issue_type'    => 'broken_url',
							'details'       => sprintf( 'Broken URL in post %d: %s', $post->ID, $url ),
						];
					} else {
						$checked[ $url ] = false;
					}
				}
			}

			$offset += $this->batch_size;
		} while ( count( $posts ) === $this->batch_size );

		return $broken;
	}

	/**
	 * Regenerate thumbnails for a specific attachment.
	 *
	 * Uses `wp_create_image_subsizes()` to regenerate all registered
	 * intermediate image sizes for the given attachment.
	 *
	 * @since 2.1.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return bool True on success, false on failure.
	 */
	public function fix_missing_thumbnails( int $attachment_id ): bool {
		$file_path = get_attached_file( $attachment_id );

		if ( ! $file_path || ! file_exists( $file_path ) ) {
			return false;
		}

		$mime = get_post_mime_type( $attachment_id );
		if ( ! $mime || ! str_starts_with( $mime, 'image/' ) ) {
			return false;
		}

		// Require the image editor functions.
		if ( ! function_exists( 'wp_create_image_subsizes' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$metadata = wp_create_image_subsizes( $file_path, $attachment_id );

		if ( is_wp_error( $metadata ) || empty( $metadata ) ) {
			return false;
		}

		wp_update_attachment_metadata( $attachment_id, $metadata );

		return true;
	}

	/**
	 * Get a summary of broken media counts grouped by issue type.
	 *
	 * Returns counts from the last `scan()` call, or runs a fresh scan
	 * if no results are cached.
	 *
	 * @since 2.1.0
	 *
	 * @return array{missing_file: int, missing_thumb: int, zero_byte: int, broken_url: int, total: int}
	 */
	public function get_summary(): array {
		if ( empty( $this->results ) ) {
			$this->scan();
		}

		$summary = [
			'missing_file'  => 0,
			'missing_thumb' => 0,
			'zero_byte'     => 0,
			'broken_url'    => 0,
			'total'         => 0,
		];

		foreach ( $this->results as $item ) {
			if ( isset( $summary[ $item['issue_type'] ] ) ) {
				++$summary[ $item['issue_type'] ];
			}
		}

		$summary['total'] = count( $this->results );

		return $summary;
	}
}
