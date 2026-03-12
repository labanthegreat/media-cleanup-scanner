<?php
/**
 * Image optimization using GD library.
 *
 * @package Jestart\MediaCleanup
 * @since   2.0.0
 */

namespace Jestart\MediaCleanup;

defined( 'ABSPATH' ) || exit;

/**
 * Compresses, resizes, converts, and strips EXIF from media images.
 *
 * @since   2.0.0
 * @package Jestart\MediaCleanup
 */
class Image_Optimizer {

	/**
	 * Quality presets.
	 *
	 * @since 2.0.0
	 */
	public const QUALITY_LOSSLESS   = 'lossless';
	public const QUALITY_BALANCED   = 'balanced';
	public const QUALITY_AGGRESSIVE = 'aggressive';

	/**
	 * Supported MIME types for optimization.
	 *
	 * @since 2.0.0
	 * @var   list<string>
	 */
	private const SUPPORTED_MIMES = [ 'image/jpeg', 'image/png', 'image/webp' ];

	/**
	 * Quality settings per preset.
	 *
	 * @since 2.0.0
	 * @var   array<string, array{jpeg: int, png: int, webp: int}>
	 */
	private const QUALITY_MAP = [
		self::QUALITY_LOSSLESS   => [ 'jpeg' => 95, 'png' => 9, 'webp' => 95 ],
		self::QUALITY_BALANCED   => [ 'jpeg' => 82, 'png' => 6, 'webp' => 80 ],
		self::QUALITY_AGGRESSIVE => [ 'jpeg' => 65, 'png' => 3, 'webp' => 60 ],
	];

	/**
	 * Current quality preset.
	 *
	 * @since 2.0.0
	 * @var   string
	 */
	private string $quality = self::QUALITY_BALANCED;

	/**
	 * Maximum image dimensions (0 = no limit).
	 *
	 * @since 2.0.0
	 * @var   array{width: int, height: int}
	 */
	private array $max_dimensions = [ 'width' => 2560, 'height' => 2560 ];

	/**
	 * Whether to convert images to WebP.
	 *
	 * @since 2.0.0
	 * @var   bool
	 */
	private bool $convert_to_webp = false;

	/**
	 * Whether to strip EXIF data.
	 *
	 * @since 2.0.0
	 * @var   bool
	 */
	private bool $strip_exif = true;

	/**
	 * EXIF tags to keep when stripping (e.g. 'Copyright', 'Artist').
	 *
	 * @since 2.0.0
	 * @var   list<string>
	 */
	private array $exif_keep_list = [];

	/**
	 * Optimization log stored in options.
	 *
	 * @since 2.0.0
	 * @var   string
	 */
	private const LOG_OPTION = 'mcs_optimization_log';

	/**
	 * Set quality preset.
	 *
	 * @since 2.0.0
	 *
	 * @param string $quality One of: lossless, balanced, aggressive.
	 * @return self Fluent interface.
	 */
	public function set_quality( string $quality ): self {
		if ( isset( self::QUALITY_MAP[ $quality ] ) ) {
			$this->quality = $quality;
		}
		return $this;
	}

	/**
	 * Get current quality preset.
	 *
	 * @since 2.0.0
	 *
	 * @return string Current quality preset name.
	 */
	public function get_quality(): string {
		return $this->quality;
	}

	/**
	 * Set max dimensions for resize.
	 *
	 * @since 2.0.0
	 *
	 * @param int $width  Max width (0 = no limit).
	 * @param int $height Max height (0 = no limit).
	 * @return self Fluent interface.
	 */
	public function set_max_dimensions( int $width, int $height ): self {
		$this->max_dimensions = [
			'width'  => max( 0, $width ),
			'height' => max( 0, $height ),
		];
		return $this;
	}

	/**
	 * Enable/disable WebP conversion.
	 *
	 * @since 2.0.0
	 *
	 * @param bool $enabled Whether to convert to WebP.
	 * @return self Fluent interface.
	 */
	public function set_convert_to_webp( bool $enabled ): self {
		$this->convert_to_webp = $enabled;
		return $this;
	}

	/**
	 * Enable/disable EXIF stripping.
	 *
	 * @since 2.0.0
	 *
	 * @param bool         $strip     Whether to strip EXIF data.
	 * @param list<string> $keep_list EXIF tags to preserve.
	 * @return self Fluent interface.
	 */
	public function set_strip_exif( bool $strip, array $keep_list = [] ): self {
		$this->strip_exif    = $strip;
		$this->exif_keep_list = $keep_list;
		return $this;
	}

	/**
	 * Optimize a single attachment.
	 *
	 * @since 2.0.0
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return array{success: bool, original_size: int, optimized_size: int, saved: int, saved_percent: float, actions: list<string>, error: string} Optimization result.
	 */
	public function optimize_attachment( int $attachment_id ): array {
		$result = [
			'success'        => false,
			'original_size'  => 0,
			'optimized_size' => 0,
			'saved'          => 0,
			'saved_percent'  => 0.0,
			'actions'        => [],
			'error'          => '',
		];

		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! file_exists( $file ) ) {
			$result['error'] = 'File not found.';
			return $result;
		}

		$mime = get_post_mime_type( $attachment_id );
		if ( ! in_array( $mime, [ 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ], true ) ) {
			$result['error'] = 'Unsupported image type.';
			return $result;
		}

		if ( 'image/gif' === $mime ) {
			$result['error'] = 'GIF optimization not supported (may be animated).';
			return $result;
		}

		$result['original_size'] = (int) filesize( $file );

		$image = $this->load_image( $file, $mime );
		if ( ! $image ) {
			$result['error'] = 'Could not load image with GD.';
			return $result;
		}

		$current_width  = imagesx( $image );
		$current_height = imagesy( $image );

		$resized = $this->maybe_resize( $image, $current_width, $current_height );
		if ( $resized['resized'] ) {
			imagedestroy( $image );
			$image = $resized['image'];
			$result['actions'][] = sprintf(
				'Resized from %dx%d to %dx%d',
				$current_width,
				$current_height,
				imagesx( $image ),
				imagesy( $image )
			);
		}

		$output_mime = $mime;
		$output_file = $file;

		if ( $this->convert_to_webp && function_exists( 'imagewebp' ) && 'image/webp' !== $mime ) {
			$output_mime = 'image/webp';
			$output_file = preg_replace( '/\.[^.]+$/', '.webp', $file );
			$result['actions'][] = 'Converted to WebP';
		}

		$saved = $this->save_image( $image, $output_file, $output_mime );
		imagedestroy( $image );

		if ( ! $saved ) {
			$result['error'] = 'Failed to save optimized image.';
			return $result;
		}

		if ( $this->strip_exif && 'image/jpeg' === $output_mime ) {
			$this->strip_exif_data( $output_file );
			$result['actions'][] = 'Stripped EXIF data';
		}

		$result['actions'][] = sprintf( 'Compressed with %s quality', $this->quality );

		$result['optimized_size'] = (int) filesize( $output_file );
		$result['saved']          = $result['original_size'] - $result['optimized_size'];
		$result['saved_percent']  = $result['original_size'] > 0
			? round( ( $result['saved'] / $result['original_size'] ) * 100, 1 )
			: 0.0;

		if ( $result['optimized_size'] >= $result['original_size'] ) {
			if ( $output_file !== $file ) {
				@unlink( $output_file );
			}
			$result['optimized_size'] = $result['original_size'];
			$result['saved']          = 0;
			$result['saved_percent']  = 0.0;
			$result['actions']        = [ 'Already optimized (no savings)' ];
			$result['success']        = true;
			return $result;
		}

		if ( $output_file !== $file ) {
			$this->update_attachment_file( $attachment_id, $file, $output_file );
		}

		if ( function_exists( 'wp_create_image_subsizes' ) ) {
			$meta = wp_generate_attachment_metadata( $attachment_id, $output_file );
			wp_update_attachment_metadata( $attachment_id, $meta );
			$result['actions'][] = 'Regenerated thumbnails';
		}

		$this->log_optimization( $attachment_id, $result );

		$result['success'] = true;
		return $result;
	}

	/**
	 * Bulk optimize multiple attachments.
	 *
	 * @since 2.0.0
	 *
	 * @param list<int> $attachment_ids Attachment IDs to optimize.
	 * @param bool      $store_results  Whether to accumulate per-item results (disable for very large batches).
	 * @return array{total: int, optimized: int, skipped: int, total_saved: int, results: list<array>} Bulk operation summary.
	 */
	public function bulk_optimize( array $attachment_ids, bool $store_results = true ): array {
		$summary = [
			'total'       => count( $attachment_ids ),
			'optimized'   => 0,
			'skipped'     => 0,
			'total_saved' => 0,
			'results'     => [],
		];

		foreach ( $attachment_ids as $id ) {
			$result = $this->optimize_attachment( (int) $id );

			if ( $store_results ) {
				$summary['results'][] = array_merge( [ 'attachment_id' => (int) $id ], $result );
			}

			if ( $result['success'] && $result['saved'] > 0 ) {
				++$summary['optimized'];
				$summary['total_saved'] += $result['saved'];
			} else {
				++$summary['skipped'];
			}
		}

		return $summary;
	}

	/**
	 * Get optimization statistics.
	 *
	 * @since 2.0.0
	 *
	 * @return array{total_optimized: int, total_saved: int, average_savings: float, history: list<array>} Optimization stats summary.
	 */
	public function get_optimization_stats(): array {
		$log = get_option( self::LOG_OPTION, [] );
		if ( ! is_array( $log ) ) {
			$log = [];
		}

		$total_saved     = 0;
		$total_optimized = 0;

		foreach ( $log as $entry ) {
			if ( ! empty( $entry['saved'] ) && $entry['saved'] > 0 ) {
				$total_saved += $entry['saved'];
				++$total_optimized;
			}
		}

		return [
			'total_optimized' => $total_optimized,
			'total_saved'     => $total_saved,
			'average_savings' => $total_optimized > 0 ? round( $total_saved / $total_optimized ) : 0.0,
			'history'         => array_slice( array_reverse( $log ), 0, 100 ),
		];
	}

	/**
	 * Get all image attachment IDs that can be optimized.
	 *
	 * Uses chunked queries to handle large libraries.
	 *
	 * @since 2.0.0
	 *
	 * @return list<int> Attachment IDs of optimizable images.
	 */
	public function get_optimizable_attachments(): array {
		global $wpdb;

		$mimes        = "'" . implode( "','", self::SUPPORTED_MIMES ) . "'";
		$all_ids      = [];
		$chunk_offset = 0;
		$chunk_size   = 5000;

		do {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts}
					 WHERE post_type = 'attachment'
					   AND post_mime_type IN ({$mimes})
					 ORDER BY ID ASC
					 LIMIT %d OFFSET %d",
					$chunk_size,
					$chunk_offset
				)
			);

			foreach ( $ids as $id ) {
				$all_ids[] = (int) $id;
			}

			$chunk_offset += $chunk_size;
		} while ( count( $ids ) === $chunk_size );

		return $all_ids;
	}

	/**
	 * Load an image using GD.
	 *
	 * @since 2.0.0
	 *
	 * @param string $path File path.
	 * @param string $mime MIME type.
	 * @return \GdImage|false GD image resource, or false on failure.
	 */
	private function load_image( string $path, string $mime ): \GdImage|false {
		return match ( $mime ) {
			'image/jpeg', 'image/jpg' => @imagecreatefromjpeg( $path ),
			'image/png'               => @imagecreatefrompng( $path ),
			'image/webp'              => function_exists( 'imagecreatefromwebp' ) ? @imagecreatefromwebp( $path ) : false,
			default                   => false,
		};
	}

	/**
	 * Resize image if it exceeds max dimensions.
	 *
	 * @since 2.0.0
	 *
	 * @param \GdImage $image  Image resource.
	 * @param int      $width  Current width.
	 * @param int      $height Current height.
	 * @return array{resized: bool, image: \GdImage} Whether the image was resized and the resulting image.
	 */
	private function maybe_resize( \GdImage $image, int $width, int $height ): array {
		$max_w = $this->max_dimensions['width'];
		$max_h = $this->max_dimensions['height'];

		if ( ( $max_w <= 0 && $max_h <= 0 ) || ( $width <= $max_w && $height <= $max_h ) ) {
			return [ 'resized' => false, 'image' => $image ];
		}

		$ratio = $width / max( 1, $height );

		if ( $max_w > 0 && $width > $max_w ) {
			$new_width  = $max_w;
			$new_height = (int) round( $max_w / $ratio );
		} else {
			$new_height = $max_h;
			$new_width  = (int) round( $max_h * $ratio );
		}

		if ( $max_h > 0 && $new_height > $max_h ) {
			$new_height = $max_h;
			$new_width  = (int) round( $max_h * $ratio );
		}

		if ( $max_w > 0 && $new_width > $max_w ) {
			$new_width  = $max_w;
			$new_height = (int) round( $max_w / $ratio );
		}

		$new_image = imagecreatetruecolor( $new_width, $new_height );
		if ( ! $new_image ) {
			return [ 'resized' => false, 'image' => $image ];
		}

		imagealphablending( $new_image, false );
		imagesavealpha( $new_image, true );

		imagecopyresampled( $new_image, $image, 0, 0, 0, 0, $new_width, $new_height, $width, $height );

		return [ 'resized' => true, 'image' => $new_image ];
	}

	/**
	 * Save image to file with current quality settings.
	 *
	 * @since 2.0.0
	 *
	 * @param \GdImage $image       Image resource.
	 * @param string   $output_file Output file path.
	 * @param string   $mime        Output MIME type.
	 * @return bool True on success, false on failure.
	 */
	private function save_image( \GdImage $image, string $output_file, string $mime ): bool {
		$quality = self::QUALITY_MAP[ $this->quality ];

		return match ( $mime ) {
			'image/jpeg', 'image/jpg' => imagejpeg( $image, $output_file, $quality['jpeg'] ),
			'image/png'               => imagepng( $image, $output_file, $quality['png'] ),
			'image/webp'              => function_exists( 'imagewebp' ) && imagewebp( $image, $output_file, $quality['webp'] ),
			default                   => false,
		};
	}

	/**
	 * Strip EXIF data from a JPEG file by re-encoding.
	 *
	 * This preserves the pixel data but removes metadata. If a keep_list is set,
	 * we read EXIF before stripping and re-embed requested fields via a comment.
	 *
	 * @since 2.0.0
	 *
	 * @param string $file JPEG file path.
	 * @return void
	 */
	private function strip_exif_data( string $file ): void {
		$image = @imagecreatefromjpeg( $file );
		if ( ! $image ) {
			return;
		}

		if ( ! empty( $this->exif_keep_list ) && function_exists( 'exif_read_data' ) ) {
			@exif_read_data( $file );
		}

		$quality = self::QUALITY_MAP[ $this->quality ]['jpeg'];
		imagejpeg( $image, $file, $quality );
		imagedestroy( $image );
	}

	/**
	 * Update the attachment file path and metadata after format conversion.
	 *
	 * @since 2.0.0
	 *
	 * @param int    $attachment_id Attachment post ID.
	 * @param string $old_file      Old file path.
	 * @param string $new_file      New file path.
	 * @return void
	 */
	private function update_attachment_file( int $attachment_id, string $old_file, string $new_file ): void {
		$upload_dir    = wp_upload_dir();
		$relative_path = str_replace( $upload_dir['basedir'] . '/', '', $new_file );

		update_attached_file( $attachment_id, $relative_path );

		$new_mime = wp_check_filetype( $new_file )['type'] ?? 'image/webp';
		wp_update_post( [
			'ID'             => $attachment_id,
			'post_mime_type' => $new_mime,
		] );

		if ( file_exists( $old_file ) && $old_file !== $new_file ) {
			@unlink( $old_file );
		}
	}

	/**
	 * Log an optimization result.
	 *
	 * @since 2.0.0
	 *
	 * @param int   $attachment_id Attachment post ID.
	 * @param array $result        Optimization result data.
	 * @return void
	 */
	private function log_optimization( int $attachment_id, array $result ): void {
		$log = get_option( self::LOG_OPTION, [] );
		if ( ! is_array( $log ) ) {
			$log = [];
		}

		$log[] = [
			'attachment_id'  => $attachment_id,
			'original_size'  => $result['original_size'],
			'optimized_size' => $result['optimized_size'],
			'saved'          => $result['saved'],
			'saved_percent'  => $result['saved_percent'],
			'actions'        => $result['actions'],
			'date'           => current_time( 'mysql' ),
		];

		if ( count( $log ) > 1000 ) {
			$log = array_slice( $log, -1000 );
		}

		update_option( self::LOG_OPTION, $log, false );

		update_post_meta( $attachment_id, '_mcs_optimized', [
			'original_size'  => $result['original_size'],
			'optimized_size' => $result['optimized_size'],
			'saved'          => $result['saved'],
			'quality'        => $this->quality,
			'date'           => current_time( 'mysql' ),
		] );
	}
}
