<?php
/**
 * Plugin Name: Media Cleanup Scanner
 * Plugin URI:  https://labanthegreat.com/plugins/media-cleanup-scanner
 * Description: Scan and identify unused media files to reclaim disk space and keep the media library clean.
 * Version:     3.0.0
 * Author:      Laban The Great
 * Author URI:  https://labanthegreat.com
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: media-cleanup-scanner
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * Tested up to: 6.7
 */

defined( 'ABSPATH' ) || exit;

define( 'MCS_VERSION', '3.0.0' );
define( 'MCS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MCS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Load the autoloader (must be loaded manually before any namespaced class).
require_once MCS_PLUGIN_DIR . 'src/class-autoloader.php';

$mcs_autoloader = new \Jestart\MediaCleanup\Autoloader( MCS_PLUGIN_DIR );
$mcs_autoloader->register();

/**
 * Bootstrap the plugin via the singleton entry point.
 *
 * @since 3.0.0
 *
 * @return void
 */
function mcs_init(): void {
	\Jestart\MediaCleanup\Plugin::get_instance()->init();
}
add_action( 'plugins_loaded', 'mcs_init' );

/**
 * Handle plugin activation.
 *
 * Schedules the default weekly media scan if scheduled scanning is enabled
 * in the plugin settings.
 *
 * @since 1.0.0
 *
 * @return void
 */
function mcs_activate(): void {
	$settings = get_option( 'mcs_scheduled_settings', [] );
	if ( ! empty( $settings['enabled'] ) ) {
		if ( ! wp_next_scheduled( 'mcs_scheduled_scan' ) ) {
			$frequency = $settings['frequency'] ?? 'mcs_weekly';
			wp_schedule_event( time() + HOUR_IN_SECONDS, $frequency, 'mcs_scheduled_scan' );
		}
	}
}
register_activation_hook( __FILE__, 'mcs_activate' );

/**
 * Handle plugin deactivation.
 *
 * Removes the scheduled media scan cron event so it does not fire while the
 * plugin is inactive.
 *
 * @since 1.0.0
 *
 * @return void
 */
function mcs_deactivate(): void {
	$timestamp = wp_next_scheduled( 'mcs_scheduled_scan' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'mcs_scheduled_scan' );
	}
}
register_deactivation_hook( __FILE__, 'mcs_deactivate' );
