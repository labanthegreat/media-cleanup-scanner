<?php
/**
 * Core media scanner.
 *
 * @package Jestart\MediaCleanup
 * @since   1.0.0
 */

namespace Jestart\MediaCleanup;

defined( 'ABSPATH' ) || exit;

/**
 * Scans the database and uploads directory to find unused and unregistered media.
 *
 * Enhanced with deep scanning for page builders, WooCommerce, ACF, customizer,
 * shortcodes, and background CSS images.
 *
 * @since   1.0.0
 * @package Jestart\MediaCleanup
 */
class Media_Scanner {

	/**
	 * Batch size for database queries.
	 *
	 * @since 1.0.0
	 * @var   int
	 */
	private int $batch_size = 500;

	/**
	 * Cached set of referenced attachment URLs / filenames.
	 *
	 * @since 1.0.0
	 * @var   array<string, true>|null
	 */
	private ?array $reference_index = null;

	/**
	 * Cached set of referenced attachment IDs.
	 *
	 * @since 2.0.0
	 * @var   array<int, true>|null
	 */
	private ?array $id_reference_index = null;

	/**
	 * Cached set of attachment IDs used as featured images.
	 *
	 * @since 2.0.0
	 * @var   array<int, true>|null
	 */
	private ?array $thumbnail_index = null;

	/**
	 * Cached set of attachment IDs in WooCommerce product galleries.
	 *
	 * @since 2.0.0
	 * @var   array<int, true>|null
	 */
	private ?array $woo_gallery_index = null;

	/**
	 * Cached set of attachment IDs used in ACF fields.
	 *
	 * @since 2.0.0
	 * @var   array<int, true>|null
	 */
	private ?array $acf_index = null;

	/**
	 * Cached site identity attachment IDs (site icon, custom logo).
	 *
	 * @since 2.0.0
	 * @var   array<int, true>|null
	 */
	private ?array $site_identity_ids = null;

	/**
	 * Scan for attachment posts that are not referenced anywhere.
	 *
	 * @since 1.0.0
	 *
	 * @param int $offset Pagination offset.
	 * @param int $limit  Number of attachments to check per batch.
	 * @return array{
	 *     items: list<array{id: int, url: string, path: string, filename: string, filesize: int, date: string, mime: string, thumbnail: string}>,
	 *     total: int,
	 *     scanned: int,
	 *     done: bool,
	 * }
	 */
	public function scan_unused( int $offset = 0, int $limit = 0 ): array {
		global $wpdb;

		if ( $limit <= 0 ) {
			$limit = $this->batch_size;
		}

		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" );

		$attachments = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_mime_type, p.post_date, p.post_parent,
				        pm.meta_value AS file_path
				 FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attached_file'
				 WHERE p.post_type = 'attachment'
				 ORDER BY p.ID ASC
				 LIMIT %d OFFSET %d",
				$limit,
				$offset
			)
		);

		$this->build_reference_index();

		$upload_dir = wp_upload_dir();
		$base_dir   = $upload_dir['basedir'];
		$base_url   = $upload_dir['baseurl'];
		$unused     = [];

		foreach ( $attachments as $attachment ) {
			$aid = (int) $attachment->ID;

			if ( $this->is_attachment_used_batch( $aid, (int) $attachment->post_parent, $attachment->file_path, $base_url ) ) {
				continue;
			}

			$full_path = $attachment->file_path ? $base_dir . '/' . $attachment->file_path : '';
			$filesize  = $full_path && file_exists( $full_path ) ? (int) filesize( $full_path ) : 0;
			$url       = $attachment->file_path ? $base_url . '/' . $attachment->file_path : '';
			$thumb     = wp_get_attachment_image_url( $aid, 'thumbnail' );

			$unused[] = [
				'id'        => $aid,
				'title'     => $attachment->post_title,
				'url'       => $url,
				'path'      => $full_path,
				'filename'  => $attachment->file_path ? basename( $attachment->file_path ) : '',
				'filesize'  => $filesize,
				'date'      => $attachment->post_date,
				'mime'      => $attachment->post_mime_type,
				'thumbnail' => $thumb ?: '',
			];
		}

		return [
			'items'   => $unused,
			'total'   => $total,
			'scanned' => $offset + count( $attachments ),
			'done'    => ( $offset + count( $attachments ) ) >= $total,
		];
	}

	/**
	 * Find files in the uploads directory that have no corresponding attachment post.
	 *
	 * @since 1.0.0
	 *
	 * @return list<array{path: string, url: string, filename: string, filesize: int, modified: string}>
	 */
	public function scan_unregistered(): array {
		$upload_dir = wp_upload_dir();
		$base_dir   = $upload_dir['basedir'];
		$base_url   = $upload_dir['baseurl'];

		if ( ! is_dir( $base_dir ) ) {
			return [];
		}

		$known_files = $this->build_known_files_index();

		$unregistered = [];
		$iterator     = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $base_dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::LEAVES_ONLY
		);

		$skip_basenames = [ '.htaccess' => true, 'index.php' => true, 'index.html' => true ];
		$memory_limit   = $this->get_memory_limit_bytes();
		$max_files      = 50000; // Safety limit to prevent runaway scans.
		$file_count     = 0;

		foreach ( $iterator as $file_info ) {
			// Stop if approaching memory limit or file count limit.
			if ( ++$file_count > $max_files || memory_get_usage( true ) > $memory_limit * 0.8 ) {
				break;
			}
			/** @var \SplFileInfo $file_info */
			if ( ! $file_info->isFile() ) {
				continue;
			}

			$basename = $file_info->getBasename();
			if ( isset( $skip_basenames[ $basename ] ) ) {
				continue;
			}

			$full_path     = $file_info->getPathname();
			$relative_path = ltrim( str_replace( $base_dir, '', $full_path ), '/' );

			if ( isset( $known_files[ $relative_path ] ) ) {
				continue;
			}

			$unregistered[] = [
				'path'     => $full_path,
				'url'      => $base_url . '/' . $relative_path,
				'filename' => $basename,
				'filesize' => (int) $file_info->getSize(),
				'modified' => gmdate( 'Y-m-d H:i:s', $file_info->getMTime() ),
			];
		}

		return $unregistered;
	}

	/**
	 * Get usage details for a specific attachment.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return list<array{source: string, object_id: int, context: string}>
	 */
	public function get_attachment_usage( int $attachment_id ): array {
		$usages = [];

		$checks = [
			'check_post_content',
			'check_post_meta',
			'check_term_meta',
			'check_options',
			'check_widgets',
			'check_featured_image',
			'check_site_identity',
			'check_page_builders',
			'check_woocommerce',
			'check_acf_fields',
			'check_customizer',
		];

		foreach ( $checks as $method ) {
			array_push( $usages, ...$this->{$method}( $attachment_id ) );
		}

		return $usages;
	}

	/**
	 * Determine whether a given attachment is referenced anywhere using batch indexes.
	 *
	 * Avoids per-attachment DB queries by relying on indexes built once per scan.
	 *
	 * @since 2.0.0
	 *
	 * @param int         $attachment_id Attachment post ID.
	 * @param int         $parent_id    Post parent ID.
	 * @param string|null $file_path    Relative file path from _wp_attached_file.
	 * @param string      $base_url     Uploads base URL.
	 * @return bool True if the attachment is used somewhere, false otherwise.
	 */
	private function is_attachment_used_batch( int $attachment_id, int $parent_id, ?string $file_path, string $base_url ): bool {
		if ( $parent_id > 0 && 'trash' !== get_post_status( $parent_id ) ) {
			return true;
		}

		if ( isset( $this->id_reference_index[ $attachment_id ] ) ) {
			return true;
		}

		if ( isset( $this->thumbnail_index[ $attachment_id ] ) ) {
			return true;
		}

		if ( isset( $this->woo_gallery_index[ $attachment_id ] ) ) {
			return true;
		}

		if ( isset( $this->acf_index[ $attachment_id ] ) ) {
			return true;
		}

		if ( isset( $this->site_identity_ids[ $attachment_id ] ) ) {
			return true;
		}

		if ( $file_path ) {
			$url = $base_url . '/' . $file_path;
			if ( $this->is_url_referenced( $url ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Determine whether a given attachment is referenced anywhere.
	 *
	 * Uses batch SQL queries via the reference index for performance.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return bool True if the attachment is used somewhere, false otherwise.
	 */
	public function is_attachment_used( int $attachment_id ): bool {
		$this->build_reference_index();

		$parent_id = (int) get_post_field( 'post_parent', $attachment_id );
		$file_path = get_post_meta( $attachment_id, '_wp_attached_file', true );
		$base_url  = wp_upload_dir()['baseurl'];

		return $this->is_attachment_used_batch( $attachment_id, $parent_id, $file_path ?: null, $base_url );
	}

	/**
	 * Get summary statistics for the media library.
	 *
	 * @since 1.0.0
	 *
	 * @return array{total_attachments: int, total_disk_usage: int, type_breakdown: array<string, int>, monthly_uploads: array<string, int>}
	 */
	public function get_stats(): array {
		$cached = get_transient( 'mcs_media_stats' );
		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		$total = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'"
		);

		$upload_dir = wp_upload_dir();
		$base_dir   = $upload_dir['basedir'];

		$total_size = 0;
		$chunk_offset = 0;
		$chunk_size   = 2000;

		do {
			$meta_rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT pm.meta_value
					 FROM {$wpdb->postmeta} pm
					 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					 WHERE p.post_type = 'attachment'
					   AND pm.meta_key = '_wp_attached_file'
					 ORDER BY pm.meta_id ASC
					 LIMIT %d OFFSET %d",
					$chunk_size,
					$chunk_offset
				)
			);

			foreach ( $meta_rows as $relative_path ) {
				$full_path = $base_dir . '/' . $relative_path;
				if ( file_exists( $full_path ) ) {
					$total_size += (int) filesize( $full_path );
				}
			}

			$chunk_offset += $chunk_size;
		} while ( count( $meta_rows ) === $chunk_size );

		$type_rows = $wpdb->get_results(
			"SELECT post_mime_type AS mime, COUNT(*) AS count
			 FROM {$wpdb->posts}
			 WHERE post_type = 'attachment'
			 GROUP BY post_mime_type
			 ORDER BY count DESC"
		);

		$type_breakdown = [];
		foreach ( $type_rows as $row ) {
			$type_breakdown[ $row->mime ] = (int) $row->count;
		}

		$monthly_rows = $wpdb->get_results(
			"SELECT DATE_FORMAT(post_date, '%Y-%m') AS month, COUNT(*) AS count
			 FROM {$wpdb->posts}
			 WHERE post_type = 'attachment'
			   AND post_date >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
			 GROUP BY month
			 ORDER BY month ASC"
		);

		$monthly_uploads = [];
		foreach ( $monthly_rows as $row ) {
			$monthly_uploads[ $row->month ] = (int) $row->count;
		}

		$stats = [
			'total_attachments' => $total,
			'total_disk_usage'  => $total_size,
			'type_breakdown'    => $type_breakdown,
			'monthly_uploads'   => $monthly_uploads,
		];

		// Cache for 1 hour; invalidated on attachment changes.
		set_transient( 'mcs_media_stats', $stats, HOUR_IN_SECONDS );

		return $stats;
	}

	/**
	 * Build a set of all known attachment file paths for unregistered file detection.
	 *
	 * Uses chunked queries to avoid memory issues on large sites.
	 *
	 * @since 2.0.0
	 *
	 * @return array<string, true> Map of relative paths to true.
	 */
	private function build_known_files_index(): array {
		global $wpdb;

		$known_files  = [];
		$chunk_offset = 0;
		$chunk_size   = 5000;

		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT pm.meta_value AS file_path, pmd.meta_value AS metadata
					 FROM {$wpdb->postmeta} pm
					 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					 LEFT JOIN {$wpdb->postmeta} pmd ON pmd.post_id = p.ID AND pmd.meta_key = '_wp_attachment_metadata'
					 WHERE p.post_type = 'attachment'
					   AND pm.meta_key = '_wp_attached_file'
					 ORDER BY pm.meta_id ASC
					 LIMIT %d OFFSET %d",
					$chunk_size,
					$chunk_offset
				)
			);

			foreach ( $rows as $row ) {
				$known_files[ $row->file_path ] = true;

				if ( ! $row->metadata ) {
					continue;
				}

				$meta = maybe_unserialize( $row->metadata );
				if ( ! is_array( $meta ) || empty( $meta['sizes'] ) || ! is_array( $meta['sizes'] ) ) {
					continue;
				}

				$dir_prefix = '';
				if ( ! empty( $meta['file'] ) ) {
					$dir_prefix = dirname( $meta['file'] );
					$dir_prefix = '.' === $dir_prefix ? '' : $dir_prefix . '/';
				}

				foreach ( $meta['sizes'] as $size ) {
					if ( ! empty( $size['file'] ) ) {
						$known_files[ $dir_prefix . $size['file'] ] = true;
					}
				}
			}

			$chunk_offset += $chunk_size;
		} while ( count( $rows ) === $chunk_size );

		return $known_files;
	}

	/**
	 * Build a reference index of all URLs and IDs mentioned across content and meta.
	 *
	 * Uses chunked SQL queries for performance on large sites.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function build_reference_index(): void {
		if ( null !== $this->reference_index ) {
			return;
		}

		global $wpdb;
		$this->reference_index    = [];
		$this->id_reference_index = [];

		$upload_dir = wp_upload_dir();
		$base_url   = $upload_dir['baseurl'];

		$this->index_post_content_urls( $base_url );
		$this->index_meta_urls( $wpdb->postmeta, 'meta_id', $base_url );
		$this->index_meta_urls( $wpdb->termmeta, 'meta_id', $base_url );
		$this->index_option_urls( $base_url );
		$this->build_id_reference_index();
		$this->build_thumbnail_index();
		$this->build_woo_gallery_index();
		$this->build_acf_index();
		$this->build_site_identity_index();
		$this->scan_theme_css_references( $base_url );
	}

	/**
	 * Index upload URLs from post_content in chunks.
	 *
	 * @since 2.0.0
	 *
	 * @param string $base_url Uploads base URL.
	 * @return void
	 */
	private function index_post_content_urls( string $base_url ): void {
		global $wpdb;

		$chunk_offset = 0;
		$chunk_size   = 1000;

		do {
			$contents = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_content FROM {$wpdb->posts}
					 WHERE post_content LIKE '%%/uploads/%%'
					   AND post_type != 'attachment'
					   AND post_status NOT IN ('auto-draft')
					 ORDER BY ID ASC
					 LIMIT %d OFFSET %d",
					$chunk_size,
					$chunk_offset
				)
			);

			foreach ( $contents as $content ) {
				$this->extract_urls_to_index( $content, $base_url );
			}

			$chunk_offset += $chunk_size;
		} while ( count( $contents ) === $chunk_size );
	}

	/**
	 * Index upload URLs from a meta table in chunks.
	 *
	 * @since 2.0.0
	 *
	 * @param string $table    Table name.
	 * @param string $id_col   Primary key column for ordering.
	 * @param string $base_url Uploads base URL.
	 * @return void
	 */
	private function index_meta_urls( string $table, string $id_col, string $base_url ): void {
		global $wpdb;

		$chunk_offset = 0;
		$chunk_size   = 5000;

		do {
			$values = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT meta_value FROM {$table}
					 WHERE meta_value LIKE '%%/uploads/%%'
					 ORDER BY {$id_col} ASC
					 LIMIT %d OFFSET %d",
					$chunk_size,
					$chunk_offset
				)
			);

			foreach ( $values as $val ) {
				$this->extract_urls_to_index( $val, $base_url );
			}

			$chunk_offset += $chunk_size;
		} while ( count( $values ) === $chunk_size );
	}

	/**
	 * Index upload URLs from the options table in chunks.
	 *
	 * @since 2.0.0
	 *
	 * @param string $base_url Uploads base URL.
	 * @return void
	 */
	private function index_option_urls( string $base_url ): void {
		global $wpdb;

		$option_values = $wpdb->get_col(
			"SELECT option_value FROM {$wpdb->options}
			 WHERE option_value LIKE '%/uploads/%'
			 LIMIT 5000"
		);

		foreach ( $option_values as $val ) {
			$this->extract_urls_to_index( $val, $base_url );
		}
	}

	/**
	 * Build a batch index of all attachment IDs used as featured images.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	private function build_thumbnail_index(): void {
		global $wpdb;
		$this->thumbnail_index = [];

		$chunk_offset = 0;
		$chunk_size   = 5000;

		do {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT meta_value FROM {$wpdb->postmeta}
					 WHERE meta_key = '_thumbnail_id'
					   AND meta_value != ''
					   AND meta_value != '0'
					 ORDER BY meta_id ASC
					 LIMIT %d OFFSET %d",
					$chunk_size,
					$chunk_offset
				)
			);

			foreach ( $ids as $id ) {
				$this->thumbnail_index[ (int) $id ] = true;
			}

			$chunk_offset += $chunk_size;
		} while ( count( $ids ) === $chunk_size );
	}

	/**
	 * Build a batch index of all attachment IDs in WooCommerce product galleries.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	private function build_woo_gallery_index(): void {
		global $wpdb;
		$this->woo_gallery_index = [];

		$galleries = $wpdb->get_col(
			"SELECT meta_value FROM {$wpdb->postmeta}
			 WHERE meta_key = '_product_image_gallery'
			   AND meta_value != ''"
		);

		foreach ( $galleries as $gallery_value ) {
			$ids = array_filter( array_map( 'intval', explode( ',', $gallery_value ) ) );
			foreach ( $ids as $id ) {
				if ( $id > 0 ) {
					$this->woo_gallery_index[ $id ] = true;
				}
			}
		}
	}

	/**
	 * Build a batch index of attachment IDs stored in ACF-style fields.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	private function build_acf_index(): void {
		global $wpdb;
		$this->acf_index = [];

		$chunk_offset = 0;
		$chunk_size   = 5000;

		do {
			$rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT meta_value FROM {$wpdb->postmeta}
					 WHERE meta_value REGEXP '^[0-9]+$'
					   AND meta_key NOT LIKE '\\_%%'
					   AND CAST(meta_value AS UNSIGNED) > 0
					 ORDER BY meta_id ASC
					 LIMIT %d OFFSET %d",
					$chunk_size,
					$chunk_offset
				)
			);

			foreach ( $rows as $val ) {
				$id = (int) $val;
				if ( $id > 0 ) {
					$this->acf_index[ $id ] = true;
				}
			}

			$chunk_offset += $chunk_size;
		} while ( count( $rows ) === $chunk_size );
	}

	/**
	 * Build a small index of site identity images (site icon, custom logo).
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	private function build_site_identity_index(): void {
		$this->site_identity_ids = [];

		$site_icon = (int) get_option( 'site_icon' );
		if ( $site_icon > 0 ) {
			$this->site_identity_ids[ $site_icon ] = true;
		}

		$custom_logo = (int) get_theme_mod( 'custom_logo' );
		if ( $custom_logo > 0 ) {
			$this->site_identity_ids[ $custom_logo ] = true;
		}
	}

	/**
	 * Build index of attachment IDs referenced in shortcodes, page builders, etc.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	private function build_id_reference_index(): void {
		$this->index_gallery_shortcodes();
		$this->index_elementor_data();
		$this->index_beaver_builder_data();
		$this->index_divi_data();
		$this->index_acf_gallery_fields();
		$this->index_customizer_values();
	}

	/**
	 * Index attachment IDs from gallery shortcodes.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	private function index_gallery_shortcodes(): void {
		global $wpdb;

		$chunk_offset = 0;
		$chunk_size   = 1000;

		do {
			$contents = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_content FROM {$wpdb->posts}
					 WHERE post_content LIKE '%%[gallery%%'
					   AND post_type != 'attachment'
					   AND post_status NOT IN ('auto-draft', 'trash')
					 ORDER BY ID ASC
					 LIMIT %d OFFSET %d",
					$chunk_size,
					$chunk_offset
				)
			);

			foreach ( $contents as $content ) {
				if ( preg_match_all( '/\[gallery[^\]]*ids=["\']?([\d,\s]+)["\']?/i', $content, $matches ) ) {
					foreach ( $matches[1] as $ids_string ) {
						foreach ( array_filter( array_map( 'intval', explode( ',', $ids_string ) ) ) as $id ) {
							if ( $id > 0 ) {
								$this->id_reference_index[ $id ] = true;
							}
						}
					}
				}

				if ( preg_match_all( '/\[\w+[^\]]*(?:id|image_id|attachment_id)=["\']?(\d+)["\']?/i', $content, $matches ) ) {
					foreach ( $matches[1] as $id ) {
						$id = (int) $id;
						if ( $id > 0 ) {
							$this->id_reference_index[ $id ] = true;
						}
					}
				}
			}

			$chunk_offset += $chunk_size;
		} while ( count( $contents ) === $chunk_size );
	}

	/**
	 * Index attachment IDs and URLs from Elementor data.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	private function index_elementor_data(): void {
		global $wpdb;

		$chunk_offset = 0;
		$chunk_size   = 500;

		do {
			$data_rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT meta_value FROM {$wpdb->postmeta}
					 WHERE meta_key = '_elementor_data'
					   AND meta_value LIKE '%%\"id\"%%'
					 ORDER BY meta_id ASC
					 LIMIT %d OFFSET %d",
					$chunk_size,
					$chunk_offset
				)
			);

			foreach ( $data_rows as $data ) {
				$this->extract_ids_from_json( $data );
			}

			$chunk_offset += $chunk_size;
		} while ( count( $data_rows ) === $chunk_size );
	}

	/**
	 * Index attachment IDs and URLs from Beaver Builder data.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	private function index_beaver_builder_data(): void {
		global $wpdb;

		$bb_data = $wpdb->get_col(
			"SELECT meta_value FROM {$wpdb->postmeta}
			 WHERE meta_key = '_fl_builder_data'
			   AND meta_value != ''
			 LIMIT 2000"
		);

		foreach ( $bb_data as $data ) {
			$unserialized = maybe_unserialize( $data );
			if ( is_array( $unserialized ) || is_object( $unserialized ) ) {
				$json = wp_json_encode( $unserialized );
				if ( $json ) {
					$this->extract_ids_from_json( $json );
				}
			}
		}
	}

	/**
	 * Index attachment URLs from Divi Builder content.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	private function index_divi_data(): void {
		global $wpdb;

		$chunk_offset = 0;
		$chunk_size   = 1000;

		do {
			$contents = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_content FROM {$wpdb->posts}
					 WHERE post_content LIKE '%%et_pb_%%'
					   AND post_type != 'attachment'
					   AND post_status NOT IN ('auto-draft', 'trash')
					 ORDER BY ID ASC
					 LIMIT %d OFFSET %d",
					$chunk_size,
					$chunk_offset
				)
			);

			foreach ( $contents as $content ) {
				if ( preg_match_all( '/(?:src|image|logo|background_image|url)=["\']([^"\']+\/uploads\/[^"\']+)["\']/', $content, $matches ) ) {
					foreach ( $matches[1] as $url ) {
						$this->reference_index[ $url ] = true;
					}
				}
			}

			$chunk_offset += $chunk_size;
		} while ( count( $contents ) === $chunk_size );
	}

	/**
	 * Index attachment IDs from ACF gallery fields (serialized arrays).
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	private function index_acf_gallery_fields(): void {
		global $wpdb;

		$chunk_offset = 0;
		$chunk_size   = 5000;

		do {
			$rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT meta_value FROM {$wpdb->postmeta}
					 WHERE meta_key NOT LIKE '\\_%%'
					   AND meta_value REGEXP '^a:[0-9]+:\\{'
					 ORDER BY meta_id ASC
					 LIMIT %d OFFSET %d",
					$chunk_size,
					$chunk_offset
				)
			);

			foreach ( $rows as $value ) {
				$unserialized = maybe_unserialize( $value );
				if ( is_array( $unserialized ) ) {
					foreach ( $unserialized as $val ) {
						if ( is_numeric( $val ) && (int) $val > 0 ) {
							$this->id_reference_index[ (int) $val ] = true;
						}
					}
				}
			}

			$chunk_offset += $chunk_size;
		} while ( count( $rows ) === $chunk_size );
	}

	/**
	 * Index attachment IDs and URLs from customizer/theme mod values.
	 *
	 * @since 2.0.0
	 *
	 * @return void
	 */
	private function index_customizer_values(): void {
		$theme_mods = get_theme_mods();
		if ( ! is_array( $theme_mods ) ) {
			return;
		}

		foreach ( $theme_mods as $value ) {
			if ( is_numeric( $value ) && (int) $value > 0 ) {
				$this->id_reference_index[ (int) $value ] = true;
			} elseif ( is_string( $value ) && str_contains( $value, '/uploads/' ) ) {
				$this->reference_index[ $value ] = true;
			}
		}
	}

	/**
	 * Extract attachment IDs from JSON data (Elementor, etc.).
	 *
	 * @since 2.0.0
	 *
	 * @param string $json JSON string.
	 * @return void
	 */
	private function extract_ids_from_json( string $json ): void {
		if ( preg_match_all( '/"(?:id|image_id|attachment_id)":\s*"?(\d+)"?/', $json, $matches ) ) {
			foreach ( $matches[1] as $id ) {
				$id = (int) $id;
				if ( $id > 0 ) {
					$this->id_reference_index[ $id ] = true;
				}
			}
		}

		if ( preg_match_all( '/"(?:url|image|src|background_image)":\s*"([^"]*\/uploads\/[^"]*)"/', $json, $matches ) ) {
			foreach ( $matches[1] as $url ) {
				$url                          = str_replace( '\\/', '/', $url );
				$this->reference_index[ $url ] = true;
			}
		}
	}

	/**
	 * Scan theme CSS files for background-image URL references.
	 *
	 * @since 2.0.0
	 *
	 * @param string $base_url Uploads base URL.
	 * @return void
	 */
	private function scan_theme_css_references( string $base_url ): void {
		$theme_dir = get_stylesheet_directory();
		if ( ! is_dir( $theme_dir ) ) {
			return;
		}

		$css_files = glob( $theme_dir . '/*.css' ) ?: [];

		$parent_dir = get_template_directory();
		if ( $parent_dir !== $theme_dir && is_dir( $parent_dir ) ) {
			$parent_css = glob( $parent_dir . '/*.css' );
			if ( $parent_css ) {
				$css_files = array_merge( $css_files, $parent_css );
			}
		}

		$escaped_base = preg_quote( $base_url, '#' );

		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! $wp_filesystem ) {
			WP_Filesystem();
		}

		foreach ( $css_files as $file ) {
			if ( ! is_readable( $file ) || filesize( $file ) > 512 * 1024 ) {
				continue;
			}

			$content = $wp_filesystem ? $wp_filesystem->get_contents( $file ) : false;
			if ( ! $content ) {
				continue;
			}

			if ( preg_match_all( '#url\(["\']?(' . $escaped_base . '/[^"\')\s]+)["\']?\)#', $content, $matches ) ) {
				foreach ( $matches[1] as $url ) {
					$this->reference_index[ $url ] = true;
				}
			}
		}
	}

	/**
	 * Extract upload URLs from a string and add them to the index.
	 *
	 * @since 1.0.0
	 *
	 * @param string $text     Text to search.
	 * @param string $base_url Uploads base URL.
	 * @return void
	 */
	private function extract_urls_to_index( string $text, string $base_url ): void {
		$unserialized = maybe_unserialize( $text );
		if ( is_array( $unserialized ) || is_object( $unserialized ) ) {
			$text = wp_json_encode( $unserialized ) ?: '';
		}

		$escaped_base = preg_quote( $base_url, '#' );

		if ( preg_match_all( '#' . $escaped_base . '/([^\s"\'<>\)\]\\\\]+)#', $text, $matches ) ) {
			foreach ( $matches[0] as $url ) {
				$this->reference_index[ $url ] = true;

				$without_size = preg_replace( '/-\d+x\d+(\.\w+)$/', '$1', $url );
				if ( $without_size !== $url ) {
					$this->reference_index[ $without_size ] = true;
				}
			}
		}

		if ( preg_match_all( '/wp:image\s+\{"id":(\d+)/', $text, $id_matches ) ) {
			foreach ( $id_matches[1] as $id ) {
				$this->id_reference_index[ (int) $id ] = true;
			}
		}

		if ( preg_match_all( '/wp-image-(\d+)/', $text, $class_matches ) ) {
			foreach ( $class_matches[1] as $id ) {
				$this->id_reference_index[ (int) $id ] = true;
			}
		}

		if ( preg_match_all( '/wp:(?:media-text|cover|gallery)[^}]*"(?:id|mediaId)":\s*(\d+)/', $text, $block_matches ) ) {
			foreach ( $block_matches[1] as $id ) {
				$this->id_reference_index[ (int) $id ] = true;
			}
		}
	}

	/**
	 * Parse PHP memory_limit into bytes.
	 *
	 * @since 3.1.0
	 *
	 * @return int Memory limit in bytes.
	 */
	private function get_memory_limit_bytes(): int {
		$limit = ini_get( 'memory_limit' );
		if ( '-1' === $limit ) {
			return PHP_INT_MAX;
		}

		$value = (int) $limit;
		$unit  = strtolower( substr( $limit, -1 ) );

		return match ( $unit ) {
			'g'     => $value * 1024 * 1024 * 1024,
			'm'     => $value * 1024 * 1024,
			'k'     => $value * 1024,
			default => $value,
		};
	}

	/**
	 * Check if a URL is in the reference index.
	 *
	 * @since 1.0.0
	 *
	 * @param string $url Attachment URL.
	 * @return bool True if the URL appears in the reference index.
	 */
	private function is_url_referenced( string $url ): bool {
		if ( isset( $this->reference_index[ $url ] ) ) {
			return true;
		}

		$without_size = preg_replace( '/-\d+x\d+(\.\w+)$/', '$1', $url );
		if ( $without_size !== $url && isset( $this->reference_index[ $without_size ] ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Check post_content references for an attachment.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return list<array{source: string, object_id: int, context: string}> Usage entries found.
	 */
	private function check_post_content( int $attachment_id ): array {
		global $wpdb;
		$url = wp_get_attachment_url( $attachment_id );

		if ( ! $url ) {
			return [];
		}

		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_type FROM {$wpdb->posts}
				 WHERE post_content LIKE %s
				   AND post_type != 'attachment'
				   AND post_status NOT IN ('auto-draft')
				 LIMIT 50",
				'%' . $wpdb->esc_like( $url ) . '%'
			)
		);

		$usages = [];
		foreach ( $posts as $post ) {
			$usages[] = [
				'source'    => 'post_content',
				'object_id' => (int) $post->ID,
				'context'   => sprintf( '%s: %s', $post->post_type, $post->post_title ),
			];
		}

		return $usages;
	}

	/**
	 * Check post_meta references for an attachment.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return list<array{source: string, object_id: int, context: string}> Usage entries found.
	 */
	private function check_post_meta( int $attachment_id ): array {
		global $wpdb;
		$usages = [];
		$url    = wp_get_attachment_url( $attachment_id );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, meta_key FROM {$wpdb->postmeta}
				 WHERE meta_value = %s
				 LIMIT 50",
				(string) $attachment_id
			)
		);

		foreach ( $rows as $row ) {
			$usages[] = [
				'source'    => 'post_meta',
				'object_id' => (int) $row->post_id,
				'context'   => sprintf( 'meta_key: %s', $row->meta_key ),
			];
		}

		if ( $url ) {
			$url_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, meta_key FROM {$wpdb->postmeta}
					 WHERE meta_value LIKE %s
					 LIMIT 50",
					'%' . $wpdb->esc_like( $url ) . '%'
				)
			);

			foreach ( $url_rows as $row ) {
				$usages[] = [
					'source'    => 'post_meta',
					'object_id' => (int) $row->post_id,
					'context'   => sprintf( 'meta_key: %s (URL)', $row->meta_key ),
				];
			}
		}

		return $usages;
	}

	/**
	 * Check term_meta references for an attachment.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return list<array{source: string, object_id: int, context: string}> Usage entries found.
	 */
	private function check_term_meta( int $attachment_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT term_id, meta_key FROM {$wpdb->termmeta}
				 WHERE meta_value = %s
				 LIMIT 50",
				(string) $attachment_id
			)
		);

		$usages = [];
		foreach ( $rows as $row ) {
			$usages[] = [
				'source'    => 'term_meta',
				'object_id' => (int) $row->term_id,
				'context'   => sprintf( 'meta_key: %s', $row->meta_key ),
			];
		}

		return $usages;
	}

	/**
	 * Check options table for attachment references.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return list<array{source: string, object_id: int, context: string}> Usage entries found.
	 */
	private function check_options( int $attachment_id ): array {
		global $wpdb;
		$url = wp_get_attachment_url( $attachment_id );

		if ( ! $url ) {
			return [];
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options}
				 WHERE option_value LIKE %s
				 LIMIT 20",
				'%' . $wpdb->esc_like( $url ) . '%'
			)
		);

		$usages = [];
		foreach ( $rows as $row ) {
			$usages[] = [
				'source'    => 'option',
				'object_id' => 0,
				'context'   => sprintf( 'option: %s', $row->option_name ),
			];
		}

		return $usages;
	}

	/**
	 * Check widget content for attachment references.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return list<array{source: string, object_id: int, context: string}> Usage entries found.
	 */
	private function check_widgets( int $attachment_id ): array {
		global $wpdb;
		$url = wp_get_attachment_url( $attachment_id );

		if ( ! $url ) {
			return [];
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options}
				 WHERE option_name LIKE %s
				   AND option_value LIKE %s
				 LIMIT 20",
				'widget_%',
				'%' . $wpdb->esc_like( $url ) . '%'
			)
		);

		$usages = [];
		foreach ( $rows as $row ) {
			$usages[] = [
				'source'    => 'widget',
				'object_id' => 0,
				'context'   => $row->option_name,
			];
		}

		$id_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options}
				 WHERE option_name LIKE %s
				   AND option_value LIKE %s
				 LIMIT 20",
				'widget_%',
				'%' . $wpdb->esc_like( '"attachment_id";i:' . $attachment_id ) . '%'
			)
		);

		foreach ( $id_rows as $row ) {
			$usages[] = [
				'source'    => 'widget',
				'object_id' => 0,
				'context'   => $row->option_name . ' (by ID)',
			];
		}

		return $usages;
	}

	/**
	 * Check if attachment is used as a featured image.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return list<array{source: string, object_id: int, context: string}> Usage entries found.
	 */
	private function check_featured_image( int $attachment_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, p.post_title, p.post_type
				 FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = '_thumbnail_id'
				   AND pm.meta_value = %s
				 LIMIT 50",
				(string) $attachment_id
			)
		);

		$usages = [];
		foreach ( $rows as $row ) {
			$usages[] = [
				'source'    => 'featured_image',
				'object_id' => (int) $row->post_id,
				'context'   => sprintf( '%s: %s', $row->post_type, $row->post_title ),
			];
		}

		return $usages;
	}

	/**
	 * Check if attachment is used as site icon or custom logo.
	 *
	 * @since 1.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return list<array{source: string, object_id: int, context: string}> Usage entries found.
	 */
	private function check_site_identity( int $attachment_id ): array {
		$usages = [];

		if ( (int) get_option( 'site_icon' ) === $attachment_id ) {
			$usages[] = [
				'source'    => 'site_icon',
				'object_id' => 0,
				'context'   => 'Site Icon (favicon)',
			];
		}

		if ( (int) get_theme_mod( 'custom_logo' ) === $attachment_id ) {
			$usages[] = [
				'source'    => 'custom_logo',
				'object_id' => 0,
				'context'   => 'Custom Logo',
			];
		}

		return $usages;
	}

	/**
	 * Check page builder data for attachment references (Elementor, Beaver Builder, Divi).
	 *
	 * @since 2.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return list<array{source: string, object_id: int, context: string}> Usage entries found.
	 */
	private function check_page_builders( int $attachment_id ): array {
		global $wpdb;
		$usages = [];
		$url    = wp_get_attachment_url( $attachment_id );
		$id_str = (string) $attachment_id;

		$elementor_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, p.post_title FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = '_elementor_data'
				   AND (pm.meta_value LIKE %s OR pm.meta_value LIKE %s)
				 LIMIT 20",
				'%"id":' . $id_str . '%',
				$url ? '%' . $wpdb->esc_like( $url ) . '%' : '%impossible_match%'
			)
		);

		foreach ( $elementor_rows as $row ) {
			$usages[] = [
				'source'    => 'elementor',
				'object_id' => (int) $row->post_id,
				'context'   => sprintf( 'Elementor: %s', $row->post_title ),
			];
		}

		$bb_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, p.post_title FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = '_fl_builder_data'
				   AND (pm.meta_value LIKE %s OR pm.meta_value LIKE %s)
				 LIMIT 20",
				'%' . $wpdb->esc_like( $id_str ) . '%',
				$url ? '%' . $wpdb->esc_like( $url ) . '%' : '%impossible_match%'
			)
		);

		foreach ( $bb_rows as $row ) {
			$usages[] = [
				'source'    => 'beaver_builder',
				'object_id' => (int) $row->post_id,
				'context'   => sprintf( 'Beaver Builder: %s', $row->post_title ),
			];
		}

		return $usages;
	}

	/**
	 * Check WooCommerce product galleries and variation images.
	 *
	 * @since 2.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return list<array{source: string, object_id: int, context: string}> Usage entries found.
	 */
	private function check_woocommerce( int $attachment_id ): array {
		global $wpdb;
		$usages = [];

		$galleries = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, p.post_title FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = '_product_image_gallery'
				   AND FIND_IN_SET(%s, pm.meta_value)
				 LIMIT 20",
				(string) $attachment_id
			)
		);

		foreach ( $galleries as $row ) {
			$usages[] = [
				'source'    => 'woo_gallery',
				'object_id' => (int) $row->post_id,
				'context'   => sprintf( 'WooCommerce Product Gallery: %s', $row->post_title ),
			];
		}

		$variations = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, p.post_parent FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE p.post_type = 'product_variation'
				   AND pm.meta_key = '_thumbnail_id'
				   AND pm.meta_value = %s
				 LIMIT 20",
				(string) $attachment_id
			)
		);

		foreach ( $variations as $row ) {
			$parent_title = get_the_title( $row->post_parent );
			$usages[]     = [
				'source'    => 'woo_variation',
				'object_id' => (int) $row->post_id,
				'context'   => sprintf( 'WooCommerce Variation of: %s', $parent_title ),
			];
		}

		return $usages;
	}

	/**
	 * Check ACF image and gallery fields.
	 *
	 * @since 2.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return list<array{source: string, object_id: int, context: string}> Usage entries found.
	 */
	private function check_acf_fields( int $attachment_id ): array {
		global $wpdb;
		$usages = [];

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, meta_key FROM {$wpdb->postmeta}
				 WHERE meta_value = %s
				   AND meta_key NOT LIKE '\\_%%'
				 LIMIT 20",
				(string) $attachment_id
			)
		);

		foreach ( $rows as $row ) {
			$usages[] = [
				'source'    => 'acf_field',
				'object_id' => (int) $row->post_id,
				'context'   => sprintf( 'ACF Field: %s', $row->meta_key ),
			];
		}

		$gallery_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
				 WHERE meta_key NOT LIKE '\\_%%'
				   AND meta_value LIKE %s
				 LIMIT 50",
				'%i:' . $attachment_id . ';%'
			)
		);

		foreach ( $gallery_rows as $row ) {
			$values = maybe_unserialize( $row->meta_value );
			if ( is_array( $values ) && in_array( $attachment_id, array_map( 'intval', $values ), true ) ) {
				$usages[] = [
					'source'    => 'acf_gallery',
					'object_id' => (int) $row->post_id,
					'context'   => sprintf( 'ACF Gallery: %s', $row->meta_key ),
				];
			}
		}

		return $usages;
	}

	/**
	 * Check customizer settings for attachment references.
	 *
	 * @since 2.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return list<array{source: string, object_id: int, context: string}> Usage entries found.
	 */
	private function check_customizer( int $attachment_id ): array {
		$usages = [];
		$url    = wp_get_attachment_url( $attachment_id );

		$theme_mods = get_theme_mods();
		if ( ! is_array( $theme_mods ) ) {
			return $usages;
		}

		foreach ( $theme_mods as $key => $value ) {
			if ( is_numeric( $value ) && (int) $value === $attachment_id ) {
				$usages[] = [
					'source'    => 'customizer',
					'object_id' => 0,
					'context'   => sprintf( 'Theme Mod: %s', $key ),
				];
			} elseif ( is_string( $value ) && $url && str_contains( $value, $url ) ) {
				$usages[] = [
					'source'    => 'customizer',
					'object_id' => 0,
					'context'   => sprintf( 'Theme Mod: %s (URL)', $key ),
				];
			}
		}

		return $usages;
	}
}
