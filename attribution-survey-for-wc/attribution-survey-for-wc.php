<?php
/**
 * Plugin Name:       ChannelTruth
 * Plugin URI:        https://example.com/attribution-survey-for-wc
 * Description:       Attribution Survey (for WooCommerce)
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            ChannelTruth
 * Author URI:        https://example.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       attribution-survey-for-wc
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 *
 * @package ASWC
 */

namespace ASWC;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// ---------------------------------------------------------------------
// Constants.
// ---------------------------------------------------------------------

define( 'ASWC_VERSION', '1.0.0' );
define( 'ASWC_PLUGIN_FILE', __FILE__ );
define( 'ASWC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ASWC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ASWC_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/*
 * Base URL of the external attribution API.
 *
 * Site owners/hosts can override this (e.g. to point at a self-hosted
 * instance) by defining the constant in wp-config.php before this plugin
 * loads. This is the only supported override mechanism; there is no UI
 * setting for it because most merchants will never need to change it.
 */
if ( ! defined( 'ASWC_API_BASE_URL' ) ) {
	define( 'ASWC_API_BASE_URL', 'https://api.example.com' );
}

// ---------------------------------------------------------------------
// Autoloading.
// ---------------------------------------------------------------------

/**
 * Minimal PSR-4-ish autoloader for the ASWC\ namespace.
 *
 * Maps ASWC\Foo_Bar to includes/class-foo-bar.php, following the
 * WordPress file naming convention rather than pulling in Composer for
 * a handful of classes.
 *
 * @param string $class_name Fully qualified class name being loaded.
 */
function aswc_autoload( $class_name ) {
	$prefix = __NAMESPACE__ . '\\';

	if ( 0 !== strpos( $class_name, $prefix ) ) {
		return;
	}

	$relative_class = substr( $class_name, strlen( $prefix ) );
	$file_name      = 'class-' . str_replace( '_', '-', strtolower( $relative_class ) ) . '.php';
	$file_path      = ASWC_PLUGIN_DIR . 'includes/' . $file_name;

	if ( file_exists( $file_path ) ) {
		require_once $file_path;
	}
}
spl_autoload_register( __NAMESPACE__ . '\\aswc_autoload' );

// ---------------------------------------------------------------------
// HPOS (High-Performance Order Storage) compatibility declaration.
// ---------------------------------------------------------------------

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				ASWC_PLUGIN_FILE,
				true
			);
		}
	}
);

// ---------------------------------------------------------------------
// Activation / deactivation.
// ---------------------------------------------------------------------

/**
 * Runs on plugin activation: schedules the daily rollup cron event.
 *
 * Site registration with the external API is intentionally NOT performed
 * here — it happens on `admin_init` (see Plugin::maybe_register_site())
 * so that it runs with full plugin context loaded and can be retried
 * without reactivating the plugin.
 */
function aswc_activate() {
	if ( ! wp_next_scheduled( 'aswc_daily_rollup' ) ) {
		wp_schedule_event( strtotime( 'tomorrow 03:00:00' ), 'daily', 'aswc_daily_rollup' );
	}
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\\aswc_activate' );

/**
 * Runs on plugin deactivation: clears the scheduled cron event.
 *
 * Stored options (site_id, api_key, hmac_secret, settings) are kept so
 * reactivating the plugin doesn't force the merchant through onboarding
 * again. They are only removed on uninstall (see uninstall.php).
 */
function aswc_deactivate() {
	$timestamp = wp_next_scheduled( 'aswc_daily_rollup' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'aswc_daily_rollup' );
	}
}
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\aswc_deactivate' );

// ---------------------------------------------------------------------
// Bootstrap.
// ---------------------------------------------------------------------

/**
 * Boots the plugin once all plugins are loaded, after confirming
 * WooCommerce is active. The plugin stays inert (no hooks beyond this
 * check) if WooCommerce is missing, per WordPress.org guidelines.
 */
function aswc_bootstrap() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action(
			'admin_notices',
			function () {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				printf(
					'<div class="notice notice-error"><p>%s</p></div>',
					esc_html__( 'ChannelTruth requires WooCommerce to be installed and active.', 'attribution-survey-for-wc' )
				);
			}
		);
		return;
	}

	Plugin::instance();
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\aswc_bootstrap' );
