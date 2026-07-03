<?php
/**
 * Fired when the plugin is uninstalled (deleted from wp-admin).
 *
 * Only removes local WordPress options. It deliberately does NOT delete
 * data already sent to the external attribution API (survey responses,
 * daily rollups) — that requires the site's API key, which is itself
 * being deleted here, and is a destructive, billable-adjacent action
 * that must stay an explicit merchant choice. Use the "Delete all my
 * data" button on the Settings screen before uninstalling if remote
 * data should also be purged.
 *
 * @package ASWC
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$aswc_options = array(
	'aswc_site_id',
	'aswc_api_key',
	'aswc_hmac_secret',
	'aswc_settings',
	'aswc_connection_status',
	'aswc_last_rollup_status',
);

foreach ( $aswc_options as $aswc_option_name ) {
	delete_option( $aswc_option_name );
	delete_site_option( $aswc_option_name );
}

wp_clear_scheduled_hook( 'aswc_daily_rollup' );

// Stats transients are keyed per date-range (aswc_stats_summary_<hash>,
// aswc_stats_channels_<hash>), so a direct options-table cleanup is used
// instead of enumerating every possible range. Direct query, no caching:
// this deletes cache entries themselves, so there is nothing to cache.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_aswc_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_aswc_' ) . '%'
	)
);
