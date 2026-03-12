<?php
/**
 * Singleton trait.
 *
 * @package Jestart\MediaCleanup
 * @since   3.0.0
 */

namespace Jestart\MediaCleanup\Traits;

/**
 * Provides a reusable Singleton pattern for classes.
 *
 * @since 3.0.0
 */
trait Singleton {

	/**
	 * Singleton instance.
	 *
	 * @since 3.0.0
	 * @var   static|null
	 */
	private static ?self $instance = null;

	/**
	 * Get the singleton instance.
	 *
	 * @since 3.0.0
	 *
	 * @return static
	 */
	public static function get_instance(): static {
		if ( null === static::$instance ) {
			static::$instance = new static();
		}

		return static::$instance;
	}

	/**
	 * Prevent direct construction.
	 */
	private function __construct() {}

	/**
	 * Prevent cloning.
	 */
	private function __clone() {}

	/**
	 * Prevent unserialization.
	 *
	 * @throws \RuntimeException Always.
	 */
	public function __wakeup(): void {
		throw new \RuntimeException( 'Cannot unserialize a singleton.' );
	}
}
