<?php
/**
 * PSR-4 Autoloader for the Media Cleanup Scanner plugin.
 *
 * @package Jestart\MediaCleanup
 * @since   3.0.0
 */

namespace Jestart\MediaCleanup;

/**
 * Custom PSR-4-style autoloader.
 *
 * Maps the `Jestart\MediaCleanup` namespace to the plugin's directory structure.
 *
 * @since 3.0.0
 */
class Autoloader {

	/**
	 * Root namespace prefix.
	 *
	 * @since 3.0.0
	 * @var   string
	 */
	private const NAMESPACE_PREFIX = 'Jestart\\MediaCleanup\\';

	/**
	 * Namespace-to-directory mappings.
	 *
	 * @since 3.0.0
	 * @var   array<string, string>
	 */
	private array $namespace_map = [];

	/**
	 * Constructor.
	 *
	 * @since 3.0.0
	 *
	 * @param string $base_dir Plugin root directory (with trailing slash).
	 */
	public function __construct( string $base_dir ) {
		$this->namespace_map = [
			'Jestart\\MediaCleanup\\Admin\\'  => $base_dir . 'admin/',
			'Jestart\\MediaCleanup\\Traits\\' => $base_dir . 'src/traits/',
			'Jestart\\MediaCleanup\\'         => $base_dir . 'src/',
		];
	}

	/**
	 * Register the autoloader with SPL.
	 *
	 * @since 3.0.0
	 *
	 * @return void
	 */
	public function register(): void {
		spl_autoload_register( [ $this, 'autoload' ] );
	}

	/**
	 * Autoload callback.
	 *
	 * @since 3.0.0
	 *
	 * @param string $class Fully-qualified class name.
	 * @return void
	 */
	public function autoload( string $class ): void {
		// Only handle our namespace.
		if ( ! str_starts_with( $class, self::NAMESPACE_PREFIX ) ) {
			return;
		}

		foreach ( $this->namespace_map as $prefix => $directory ) {
			if ( ! str_starts_with( $class, $prefix ) ) {
				continue;
			}

			$relative_class = substr( $class, strlen( $prefix ) );
			$file           = $directory . $this->class_to_file( $relative_class );

			if ( file_exists( $file ) ) {
				require_once $file;
			}

			return;
		}
	}

	/**
	 * Convert a class name to a WordPress-style file name.
	 *
	 * Example: `Media_Scanner` becomes `class-media-scanner.php`.
	 *
	 * @since 3.0.0
	 *
	 * @param string $class Relative class name (without namespace prefix).
	 * @return string File name.
	 */
	private function class_to_file( string $class ): string {
		$class = str_replace( '\\', DIRECTORY_SEPARATOR, $class );
		$class = strtolower( $class );
		$class = str_replace( '_', '-', $class );

		return 'class-' . $class . '.php';
	}
}
