<?php
/**
 * Main plugin class.
 *
 * @package Jestart\MediaCleanup
 * @since   3.0.0
 */

namespace Jestart\MediaCleanup;

use Jestart\MediaCleanup\Admin\Scanner_Page;
use Jestart\MediaCleanup\Traits\Singleton;

/**
 * Plugin entry point — bootstraps all services and hooks.
 *
 * @since 3.0.0
 */
class Plugin {

	use Singleton;

	/**
	 * Scanner instance.
	 *
	 * @since 3.0.0
	 * @var   Media_Scanner|null
	 */
	private ?Media_Scanner $scanner = null;

	/**
	 * Cleanup handler instance.
	 *
	 * @since 3.0.0
	 * @var   Cleanup_Handler|null
	 */
	private ?Cleanup_Handler $cleanup = null;

	/**
	 * Duplicate finder instance.
	 *
	 * @since 3.0.0
	 * @var   Duplicate_Finder|null
	 */
	private ?Duplicate_Finder $duplicates = null;

	/**
	 * Image optimizer instance.
	 *
	 * @since 3.0.0
	 * @var   Image_Optimizer|null
	 */
	private ?Image_Optimizer $optimizer = null;

	/**
	 * Scheduled scan instance.
	 *
	 * @since 3.0.0
	 * @var   Scheduled_Scan|null
	 */
	private ?Scheduled_Scan $scheduled = null;

	/**
	 * Initialize the plugin.
	 *
	 * Creates service instances, wires hooks, and registers CLI commands.
	 *
	 * @since 3.0.0
	 *
	 * @return void
	 */
	public function init(): void {
		$this->scanner    = new Media_Scanner();
		$this->cleanup    = new Cleanup_Handler();
		$this->duplicates = new Duplicate_Finder();
		$this->optimizer  = new Image_Optimizer();
		$this->scheduled  = new Scheduled_Scan( $this->scanner, $this->cleanup, $this->duplicates );

		// Apply saved similarity threshold.
		$threshold = (float) get_option( 'mcs_similarity_threshold', 0.85 );
		$this->duplicates->set_similarity_threshold( $threshold );

		// Invalidate stats cache when attachments change.
		add_action( 'add_attachment', array( $this, 'invalidate_stats_cache' ) );
		add_action( 'delete_attachment', array( $this, 'invalidate_stats_cache' ) );
		add_action( 'wp_trash_post', array( $this, 'invalidate_stats_cache_on_trash' ) );

		// Initialize scheduled scan hooks.
		$this->scheduled->init();

		// Initialize admin page.
		$admin_page = new Scanner_Page( $this->scanner, $this->cleanup, $this->duplicates, $this->optimizer, $this->scheduled );
		$admin_page->init();

		// Initialize AJAX handler.
		$ajax_handler = new Ajax_Handler( $this->scanner, $this->cleanup, $this->duplicates, $this->optimizer, $this->scheduled );
		$ajax_handler->init();

		// Register WP-CLI commands if available.
		if ( defined( 'WP_CLI' ) && \WP_CLI ) {
			$cli = new MCS_CLI( $this->scanner, $this->cleanup, $this->duplicates, $this->optimizer );
			\WP_CLI::add_command( 'media-cleanup', $cli );
		}
	}

	/**
	 * Get the scanner instance.
	 *
	 * @since 3.0.0
	 *
	 * @return Media_Scanner|null
	 */
	public function get_scanner(): ?Media_Scanner {
		return $this->scanner;
	}

	/**
	 * Get the cleanup handler instance.
	 *
	 * @since 3.0.0
	 *
	 * @return Cleanup_Handler|null
	 */
	public function get_cleanup(): ?Cleanup_Handler {
		return $this->cleanup;
	}

	/**
	 * Get the duplicate finder instance.
	 *
	 * @since 3.0.0
	 *
	 * @return Duplicate_Finder|null
	 */
	public function get_duplicates(): ?Duplicate_Finder {
		return $this->duplicates;
	}

	/**
	 * Get the image optimizer instance.
	 *
	 * @since 3.0.0
	 *
	 * @return Image_Optimizer|null
	 */
	public function get_optimizer(): ?Image_Optimizer {
		return $this->optimizer;
	}

	/**
	 * Get the scheduled scan instance.
	 *
	 * @since 3.0.0
	 *
	 * @return Scheduled_Scan|null
	 */
	public function get_scheduled(): ?Scheduled_Scan {
		return $this->scheduled;
	}

	/**
	 * Invalidate the cached media stats transient.
	 *
	 * @since 3.1.0
	 *
	 * @return void
	 */
	public function invalidate_stats_cache(): void {
		delete_transient( 'mcs_media_stats' );
	}

	/**
	 * Invalidate stats cache only when trashing an attachment.
	 *
	 * @since 3.1.0
	 *
	 * @param int $post_id Post ID being trashed.
	 * @return void
	 */
	public function invalidate_stats_cache_on_trash( int $post_id ): void {
		if ( 'attachment' === get_post_type( $post_id ) ) {
			$this->invalidate_stats_cache();
		}
	}
}
