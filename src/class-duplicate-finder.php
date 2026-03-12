<?php
/**
 * Duplicate media detection.
 *
 * @package Jestart\MediaCleanup
 * @since   2.0.0
 */

namespace Jestart\MediaCleanup;

defined( 'ABSPATH' ) || exit;

/**
 * Finds duplicate media files by hash, size, filename similarity, and visual similarity.
 *
 * @since   2.0.0
 * @package Jestart\MediaCleanup
 */
class Duplicate_Finder {

	/**
	 * Similarity threshold for filename matching (0.0 - 1.0).
	 *
	 * @since 2.0.0
	 * @var   float
	 */
	private float $similarity_threshold = 0.85;

	/**
	 * Visual similarity threshold for image comparison (0.0 - 1.0).
	 *
	 * @since 2.0.0
	 * @var   float
	 */
	private float $visual_threshold = 0.90;

	/**
	 * Cached attachment data to avoid repeated DB queries.
	 *
	 * @since 2.0.0
	 * @var   list<array>|null
	 */
	private ?array $cached_attachments = null;

	/**
	 * Set filename similarity threshold.
	 *
	 * @since 2.0.0
	 *
	 * @param float $threshold Value between 0.0 and 1.0.
	 * @return self Fluent interface.
	 */
	public function set_similarity_threshold( float $threshold ): self {
		$this->similarity_threshold = max( 0.0, min( 1.0, $threshold ) );
		return $this;
	}

	/**
	 * Set visual similarity threshold.
	 *
	 * @since 2.0.0
	 *
	 * @param float $threshold Value between 0.0 and 1.0.
	 * @return self Fluent interface.
	 */
	public function set_visual_threshold( float $threshold ): self {
		$this->visual_threshold = max( 0.0, min( 1.0, $threshold ) );
		return $this;
	}

	/**
	 * Get current similarity threshold.
	 *
	 * @since 2.0.0
	 *
	 * @return float Current threshold value between 0.0 and 1.0.
	 */
	public function get_similarity_threshold(): float {
		return $this->similarity_threshold;
	}

	/**
	 * Get current visual threshold.
	 *
	 * @since 2.0.0
	 *
	 * @return float Current visual threshold value between 0.0 and 1.0.
	 */
	public function get_visual_threshold(): float {
		return $this->visual_threshold;
	}

	/**
	 * Find all duplicate groups across the media library.
	 *
	 * @since 2.0.0
	 *
	 * @param string $method Detection method: 'hash', 'size', 'filename', 'visual', 'all'.
	 * @return list<array{group_id: int, original: array, duplicates: list<array>, match_type: string}> Deduplicated groups.
	 */
	public function find_duplicates( string $method = 'all' ): array {
		$this->cached_attachments = null;
		$groups = [];

		$methods = [
			'hash'     => 'find_by_hash',
			'size'     => 'find_by_size',
			'filename' => 'find_by_filename',
			'visual'   => 'find_visually_similar',
		];

		if ( 'all' === $method ) {
			foreach ( $methods as $find_method ) {
				array_push( $groups, ...$this->{$find_method}() );
			}
		} elseif ( isset( $methods[ $method ] ) ) {
			$groups = $this->{$methods[ $method ]}();
		}

		$this->cached_attachments = null;

		return $this->deduplicate_groups( $groups );
	}

	/**
	 * Find duplicates by exact MD5 hash.
	 *
	 * @since 2.0.0
	 *
	 * @return list<array{group_id: int, original: array, duplicates: list<array>, match_type: string}> Groups of exact-match duplicates.
	 */
	public function find_by_hash(): array {
		$hash_map = [];

		foreach ( $this->get_all_attachments_with_files() as $attachment ) {
			if ( ! file_exists( $attachment['path'] ) ) {
				continue;
			}

			$hash = md5_file( $attachment['path'] );
			if ( false === $hash ) {
				continue;
			}

			$hash_map[ $hash ][] = $attachment;
		}

		return $this->build_groups( $hash_map, 'exact_hash' );
	}

	/**
	 * Find duplicates by file size (exact match), verified with partial hash.
	 *
	 * @since 2.0.0
	 *
	 * @return list<array{group_id: int, original: array, duplicates: list<array>, match_type: string}> Groups of size-matched duplicates.
	 */
	public function find_by_size(): array {
		$size_map = [];

		foreach ( $this->get_all_attachments_with_files() as $attachment ) {
			if ( $attachment['filesize'] <= 0 ) {
				continue;
			}

			$size_map[ $attachment['filesize'] ][] = $attachment;
		}

		$verified_map = [];
		foreach ( $size_map as $size => $items ) {
			if ( count( $items ) < 2 ) {
				continue;
			}

			$sub_map = [];
			foreach ( $items as $item ) {
				$partial_hash = $this->partial_hash( $item['path'], 8192 );
				if ( ! $partial_hash ) {
					continue;
				}
				$sub_key = $size . ':' . $partial_hash;
				$sub_map[ $sub_key ][] = $item;
			}

			foreach ( $sub_map as $key => $sub_items ) {
				if ( count( $sub_items ) >= 2 ) {
					$verified_map[ $key ] = $sub_items;
				}
			}
		}

		return $this->build_groups( $verified_map, 'size_match' );
	}

	/**
	 * Find duplicates by filename similarity.
	 *
	 * @since 2.0.0
	 *
	 * @return list<array{group_id: int, original: array, duplicates: list<array>, match_type: string}> Groups of filename-similar duplicates.
	 */
	public function find_by_filename(): array {
		$attachments = $this->get_all_attachments_with_files();

		$normalize = static function ( string $filename ): string {
			$name = pathinfo( $filename, PATHINFO_FILENAME );
			$name = preg_replace( '/-\d+$/', '', $name );
			$name = preg_replace( '/[-_]?(copy|duplicate|\(\d+\))$/i', '', $name );
			$name = preg_replace( '/-scaled$/', '', $name );
			return strtolower( trim( $name ) );
		};

		$name_map = [];
		foreach ( $attachments as $attachment ) {
			$ext  = strtolower( pathinfo( $attachment['filename'], PATHINFO_EXTENSION ) );
			$base = $normalize( $attachment['filename'] );
			$key  = $base . '.' . $ext;
			$name_map[ $key ][] = $attachment;
		}

		$groups    = [];
		$ungrouped = [];

		foreach ( $name_map as $items ) {
			if ( count( $items ) >= 2 ) {
				$groups[] = $items;
			} else {
				$ungrouped[] = $items[0];
			}
		}

		if ( count( $ungrouped ) <= 2000 ) {
			$this->find_fuzzy_filename_groups( $ungrouped, $groups );
		}

		return $this->build_groups( $groups, 'filename_similar' );
	}

	/**
	 * Find fuzzy filename matches among ungrouped attachments.
	 *
	 * @since 2.0.0
	 *
	 * @param list<array>  $ungrouped Ungrouped attachments.
	 * @param list<list<array>> &$groups   Groups array to append to.
	 * @return void
	 */
	private function find_fuzzy_filename_groups( array $ungrouped, array &$groups ): void {
		$count   = count( $ungrouped );
		$matched = [];

		for ( $i = 0; $i < $count; $i++ ) {
			if ( isset( $matched[ $i ] ) ) {
				continue;
			}

			$ext_i  = strtolower( pathinfo( $ungrouped[ $i ]['filename'], PATHINFO_EXTENSION ) );
			$name_i = strtolower( pathinfo( $ungrouped[ $i ]['filename'], PATHINFO_FILENAME ) );
			$group  = [ $ungrouped[ $i ] ];

			for ( $j = $i + 1; $j < $count; $j++ ) {
				if ( isset( $matched[ $j ] ) ) {
					continue;
				}

				$ext_j = strtolower( pathinfo( $ungrouped[ $j ]['filename'], PATHINFO_EXTENSION ) );
				if ( $ext_i !== $ext_j ) {
					continue;
				}

				$name_j = strtolower( pathinfo( $ungrouped[ $j ]['filename'], PATHINFO_FILENAME ) );
				similar_text( $name_i, $name_j, $percent );

				if ( $percent / 100 >= $this->similarity_threshold ) {
					$group[]       = $ungrouped[ $j ];
					$matched[ $j ] = true;
				}
			}

			if ( count( $group ) >= 2 ) {
				$matched[ $i ] = true;
				$groups[]      = $group;
			}
		}
	}

	/**
	 * Find visually similar images by comparing dimensions and partial pixel hash.
	 *
	 * @since 2.0.0
	 *
	 * @return list<array{group_id: int, original: array, duplicates: list<array>, match_type: string}> Groups of visually similar images.
	 */
	public function find_visually_similar(): array {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			return [];
		}

		$images = $this->build_image_list_with_dimensions();

		$ratio_groups = [];
		foreach ( $images as $image ) {
			$ratio_groups[ (string) $image['ratio'] ][] = $image;
		}

		$visual_groups = [];

		foreach ( $ratio_groups as $items ) {
			if ( count( $items ) < 2 ) {
				continue;
			}

			$hashed_items = [];
			foreach ( $items as $item ) {
				$phash = $this->compute_perceptual_hash( $item['path'], $item['mime'] );
				if ( null !== $phash ) {
					$item['phash']  = $phash;
					$hashed_items[] = $item;
				}
			}

			$this->find_hash_similarity_groups( $hashed_items, $visual_groups );
		}

		return $this->build_groups( $visual_groups, 'visual_similar' );
	}

	/**
	 * Build a list of image attachments with dimension metadata.
	 *
	 * @since 2.0.0
	 *
	 * @return list<array> Image attachments with width, height, and ratio.
	 */
	private function build_image_list_with_dimensions(): array {
		$images = [];

		foreach ( $this->get_all_attachments_with_files() as $attachment ) {
			if ( ! str_starts_with( $attachment['mime'], 'image/' ) || ! file_exists( $attachment['path'] ) ) {
				continue;
			}

			$meta = wp_get_attachment_metadata( $attachment['id'] );
			if ( ! is_array( $meta ) || empty( $meta['width'] ) || empty( $meta['height'] ) ) {
				continue;
			}

			$attachment['width']  = (int) $meta['width'];
			$attachment['height'] = (int) $meta['height'];
			$attachment['ratio']  = $attachment['height'] > 0
				? round( $attachment['width'] / $attachment['height'], 2 )
				: 0;

			$images[] = $attachment;
		}

		return $images;
	}

	/**
	 * Find groups of perceptually similar images from hashed items.
	 *
	 * @since 2.0.0
	 *
	 * @param list<array>       $hashed_items Items with 'phash' key.
	 * @param list<list<array>> &$groups      Groups array to append to.
	 * @return void
	 */
	private function find_hash_similarity_groups( array $hashed_items, array &$groups ): void {
		$count   = count( $hashed_items );
		$matched = [];

		for ( $i = 0; $i < $count; $i++ ) {
			if ( isset( $matched[ $i ] ) ) {
				continue;
			}

			$group = [ $hashed_items[ $i ] ];

			for ( $j = $i + 1; $j < $count; $j++ ) {
				if ( isset( $matched[ $j ] ) ) {
					continue;
				}

				$similarity = $this->hash_similarity(
					$hashed_items[ $i ]['phash'],
					$hashed_items[ $j ]['phash']
				);

				if ( $similarity >= $this->visual_threshold ) {
					$group[]       = $hashed_items[ $j ];
					$matched[ $j ] = true;
				}
			}

			if ( count( $group ) >= 2 ) {
				$matched[ $i ] = true;
				$groups[]      = $group;
			}
		}
	}

	/**
	 * Smart merge: replace all references to duplicates with the original.
	 *
	 * @since 2.0.0
	 *
	 * @param int       $original_id   The attachment to keep.
	 * @param list<int> $duplicate_ids Attachments to merge into the original.
	 * @param bool      $delete_dupes  Whether to delete duplicates after merging.
	 * @return array{merged: int, references_updated: int, errors: list<string>} Merge operation result.
	 */
	public function smart_merge( int $original_id, array $duplicate_ids, bool $delete_dupes = false ): array {
		$result = [
			'merged'             => 0,
			'references_updated' => 0,
			'errors'             => [],
		];

		$original_url = wp_get_attachment_url( $original_id );
		if ( ! $original_url ) {
			$result['errors'][] = 'Could not get URL for original attachment.';
			return $result;
		}

		foreach ( $duplicate_ids as $dup_id ) {
			$dup_id  = (int) $dup_id;
			$dup_url = wp_get_attachment_url( $dup_id );

			if ( ! $dup_url ) {
				$result['errors'][] = sprintf( 'Could not get URL for duplicate ID %d.', $dup_id );
				continue;
			}

			$result['references_updated'] += $this->replace_url_references( $dup_url, $original_url );
			$this->replace_id_references( $dup_id, $original_id );

			++$result['merged'];

			if ( $delete_dupes ) {
				wp_delete_attachment( $dup_id, true );
			}
		}

		if ( $result['merged'] > 0 ) {
			wp_cache_flush();
		}

		return $result;
	}

	/**
	 * Replace URL references across all content tables.
	 *
	 * @since 2.0.0
	 *
	 * @param string $old_url URL to find.
	 * @param string $new_url URL to replace with.
	 * @return int Number of rows updated.
	 */
	private function replace_url_references( string $old_url, string $new_url ): int {
		global $wpdb;

		$updated = 0;
		$like    = '%' . $wpdb->esc_like( $old_url ) . '%';

		$tables_columns = [
			$wpdb->posts    => 'post_content',
			$wpdb->postmeta => 'meta_value',
			$wpdb->options  => 'option_value',
			$wpdb->termmeta => 'meta_value',
		];

		foreach ( $tables_columns as $table => $column ) {
			$count = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table}
					 SET {$column} = REPLACE({$column}, %s, %s)
					 WHERE {$column} LIKE %s",
					$old_url,
					$new_url,
					$like
				)
			);
			$updated += max( 0, (int) $count );
		}

		return $updated;
	}

	/**
	 * Replace ID-based references (featured images, WooCommerce galleries).
	 *
	 * @since 2.0.0
	 *
	 * @param int $old_id Old attachment ID.
	 * @param int $new_id New attachment ID.
	 * @return void
	 */
	private function replace_id_references( int $old_id, int $new_id ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta}
				 SET meta_value = %s
				 WHERE meta_key = '_thumbnail_id' AND meta_value = %s",
				(string) $new_id,
				(string) $old_id
			)
		);

		$galleries = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, meta_value FROM {$wpdb->postmeta}
				 WHERE meta_key = '_product_image_gallery'
				   AND FIND_IN_SET(%s, meta_value)",
				(string) $old_id
			)
		);

		foreach ( $galleries as $gallery ) {
			$ids     = explode( ',', $gallery->meta_value );
			$new_ids = array_map(
				static fn( string $id ) => ( (int) $id === $old_id ) ? (string) $new_id : $id,
				$ids
			);
			$wpdb->update(
				$wpdb->postmeta,
				[ 'meta_value' => implode( ',', array_unique( $new_ids ) ) ],
				[ 'meta_id' => $gallery->meta_id ],
				[ '%s' ],
				[ '%d' ]
			);
		}
	}

	/**
	 * Get all attachments with file info, using a cache for repeated calls.
	 *
	 * Uses chunked queries to handle large media libraries.
	 *
	 * @since 2.0.0
	 *
	 * @return list<array{id: int, title: string, filename: string, path: string, filesize: int, mime: string, date: string, url: string, thumbnail: string}> All attachment data.
	 */
	private function get_all_attachments_with_files(): array {
		if ( null !== $this->cached_attachments ) {
			return $this->cached_attachments;
		}

		global $wpdb;

		$results     = [];
		$upload_dir  = wp_upload_dir();
		$base_dir    = $upload_dir['basedir'];
		$base_url    = $upload_dir['baseurl'];

		$chunk_offset = 0;
		$chunk_size   = 5000;

		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, p.post_title, p.post_mime_type, p.post_date, pm.meta_value AS file_path
					 FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attached_file'
					 WHERE p.post_type = 'attachment'
					 ORDER BY p.ID ASC
					 LIMIT %d OFFSET %d",
					$chunk_size,
					$chunk_offset
				)
			);

			foreach ( $rows as $row ) {
				$full_path = $base_dir . '/' . $row->file_path;
				$filesize  = file_exists( $full_path ) ? (int) filesize( $full_path ) : 0;

				$results[] = [
					'id'        => (int) $row->ID,
					'title'     => $row->post_title,
					'filename'  => basename( $row->file_path ),
					'path'      => $full_path,
					'filesize'  => $filesize,
					'mime'      => $row->post_mime_type,
					'date'      => $row->post_date,
					'url'       => $base_url . '/' . $row->file_path,
					'thumbnail' => '',
				];
			}

			$chunk_offset += $chunk_size;
		} while ( count( $rows ) === $chunk_size );

		$this->cached_attachments = $results;
		return $results;
	}

	/**
	 * Get partial file hash (first N bytes).
	 *
	 * @since 2.0.0
	 *
	 * @param string $path       File path.
	 * @param int    $byte_count Number of bytes to hash.
	 * @return string|null MD5 hash of partial content, or null on failure.
	 */
	private function partial_hash( string $path, int $byte_count = 8192 ): ?string {
		if ( ! file_exists( $path ) || ! is_readable( $path ) ) {
			return null;
		}

		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) {
			return null;
		}

		$data = fread( $handle, $byte_count );
		fclose( $handle );

		return $data ? md5( $data ) : null;
	}

	/**
	 * Compute a simple perceptual hash for an image.
	 *
	 * Resizes image to 8x8, converts to grayscale, and creates a binary hash
	 * based on whether each pixel is above or below the mean.
	 *
	 * @since 2.0.0
	 *
	 * @param string $path Image file path.
	 * @param string $mime MIME type.
	 * @return string|null 64-character binary string, or null on failure.
	 */
	private function compute_perceptual_hash( string $path, string $mime ): ?string {
		$source = match ( $mime ) {
			'image/jpeg', 'image/jpg' => @imagecreatefromjpeg( $path ),
			'image/png'               => @imagecreatefrompng( $path ),
			'image/gif'               => @imagecreatefromgif( $path ),
			'image/webp'              => function_exists( 'imagecreatefromwebp' ) ? @imagecreatefromwebp( $path ) : false,
			default                   => false,
		};

		if ( ! $source ) {
			return null;
		}

		$small = imagecreatetruecolor( 8, 8 );
		if ( ! $small ) {
			imagedestroy( $source );
			return null;
		}

		imagecopyresampled( $small, $source, 0, 0, 0, 0, 8, 8, imagesx( $source ), imagesy( $source ) );
		imagedestroy( $source );

		$pixels = [];
		for ( $y = 0; $y < 8; $y++ ) {
			for ( $x = 0; $x < 8; $x++ ) {
				$rgb       = imagecolorat( $small, $x, $y );
				$r         = ( $rgb >> 16 ) & 0xFF;
				$g         = ( $rgb >> 8 ) & 0xFF;
				$b         = $rgb & 0xFF;
				$pixels[]  = (int) round( 0.299 * $r + 0.587 * $g + 0.114 * $b );
			}
		}

		imagedestroy( $small );

		$mean = array_sum( $pixels ) / count( $pixels );

		$hash = '';
		foreach ( $pixels as $val ) {
			$hash .= $val >= $mean ? '1' : '0';
		}

		return $hash;
	}

	/**
	 * Calculate similarity between two perceptual hashes.
	 *
	 * @since 2.0.0
	 *
	 * @param string $hash_a 64-char binary string.
	 * @param string $hash_b 64-char binary string.
	 * @return float Similarity ratio (0.0 - 1.0).
	 */
	private function hash_similarity( string $hash_a, string $hash_b ): float {
		if ( strlen( $hash_a ) !== strlen( $hash_b ) ) {
			return 0.0;
		}

		$length = strlen( $hash_a );
		$diff   = 0;

		for ( $i = 0; $i < $length; $i++ ) {
			if ( $hash_a[ $i ] !== $hash_b[ $i ] ) {
				++$diff;
			}
		}

		return 1.0 - ( $diff / $length );
	}

	/**
	 * Build duplicate groups from a map or list of item arrays.
	 *
	 * Accepts either an associative map (key => items) or a numeric list of item groups.
	 *
	 * @since 2.0.0
	 *
	 * @param array  $items_collection Map or list of item groups.
	 * @param string $match_type       Type of match.
	 * @return list<array{group_id: int, original: array, duplicates: list<array>, match_type: string}> Built groups.
	 */
	private function build_groups( array $items_collection, string $match_type ): array {
		$groups   = [];
		$group_id = 0;

		foreach ( $items_collection as $items ) {
			if ( ! is_array( $items ) || count( $items ) < 2 ) {
				continue;
			}

			usort( $items, static fn( array $a, array $b ) => $a['id'] <=> $b['id'] );

			$original = array_shift( $items );
			$groups[] = [
				'group_id'   => ++$group_id,
				'original'   => $original,
				'duplicates' => $items,
				'match_type' => $match_type,
			];
		}

		return $groups;
	}

	/**
	 * Deduplicate groups that contain the same attachment pairs.
	 *
	 * @since 2.0.0
	 *
	 * @param list<array> $groups All groups from multiple methods.
	 * @return list<array> Unique groups with highest-priority match types.
	 */
	private function deduplicate_groups( array $groups ): array {
		$priority = [
			'exact_hash'       => 4,
			'size_match'       => 3,
			'visual_similar'   => 2,
			'filename_similar' => 1,
		];

		$seen     = [];
		$unique   = [];
		$group_id = 0;

		foreach ( $groups as $group ) {
			$all_ids = [ $group['original']['id'] ];
			foreach ( $group['duplicates'] as $dup ) {
				$all_ids[] = $dup['id'];
			}
			sort( $all_ids );
			$key = implode( ',', $all_ids );

			if ( isset( $seen[ $key ] ) ) {
				$existing_priority = $priority[ $unique[ $seen[ $key ] ]['match_type'] ] ?? 0;
				$new_priority      = $priority[ $group['match_type'] ] ?? 0;

				if ( $new_priority > $existing_priority ) {
					$unique[ $seen[ $key ] ]['match_type'] = $group['match_type'];
				}
				continue;
			}

			$group['group_id'] = ++$group_id;
			$seen[ $key ]      = count( $unique );
			$unique[]          = $group;
		}

		return $unique;
	}
}
