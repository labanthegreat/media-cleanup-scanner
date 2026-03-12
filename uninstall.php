<?php
/**
 * Uninstall handler for Media Cleanup Scanner.
 *
 * Removes all plugin data from the database when the plugin is deleted
 * through the WordPress admin interface.
 *
 * @package Jestart\MediaCleanup
 * @since   3.0.0
 */

// Exit if not called by WordPress.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

/*
 * -------------------------------------------------------------------------
 * 1. Delete plugin options from wp_options.
 * -------------------------------------------------------------------------
 */
$options = array(
	'mcs_scheduled_settings',
	'mcs_similarity_threshold',
	'mcs_whitelist',
	'mcs_last_action',
	'mcs_retention_policy',
	'mcs_optimization_log',
	'mcs_scan_history',
);

foreach ( $options as $option ) {
	delete_option( $option );
}

/*
 * -------------------------------------------------------------------------
 * 2. Delete plugin transients.
 * -------------------------------------------------------------------------
 */
delete_transient( 'mcs_media_stats' );

/*
 * -------------------------------------------------------------------------
 * 3. Delete plugin post meta from wp_postmeta.
 *    Uses a direct query for bulk deletion to avoid loading every post.
 * -------------------------------------------------------------------------
 */
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_mcs_optimized'" );

/*
 * -------------------------------------------------------------------------
 * 4. Clear scheduled cron events.
 * -------------------------------------------------------------------------
 */
$timestamp = wp_next_scheduled( 'mcs_scheduled_scan' );
if ( $timestamp ) {
	wp_unschedule_event( $timestamp, 'mcs_scheduled_scan' );
}

// Clear all instances in case multiple events were scheduled.
wp_unschedule_hook( 'mcs_scheduled_scan' );
