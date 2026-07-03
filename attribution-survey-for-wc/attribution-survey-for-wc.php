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
// Freemius SDK.
// ---------------------------------------------------------------------
//
// Wrapped in the function_exists()/else pattern Freemius requires so that
// when both the Free and Premium plugin packages happen to be active at
// once, only the "active" copy runs the plugin bootstrap below, and the
// SDK can auto-deactivate the redundant Free copy. Function names are
// namespace-qualified because this whole file lives in namespace ASWC
// (function_exists( 'aswc_fs' ) would otherwise always be false — the
// function is really registered as ASWC\aswc_fs).

if ( function_exists( __NAMESPACE__ . '\\aswc_fs' ) ) {
	aswc_fs()->set_basename( true, __FILE__ );
} else {
	/**
	 * DO NOT REMOVE THIS IF, IT IS ESSENTIAL FOR THE
	 * `function_exists` CALL ABOVE TO PROPERLY WORK.
	 */
	if ( ! function_exists( __NAMESPACE__ . '\\aswc_fs' ) ) {
		// Create a helper function for easy SDK access.
		function aswc_fs() {
			global $aswc_fs;

			if ( ! isset( $aswc_fs ) ) {
				// Include Freemius SDK.
				require_once dirname( __FILE__ ) . '/vendor/freemius/start.php';

				$aswc_fs = fs_dynamic_init(
					array(
						'id'                  => '33448',
						'slug'                => 'channel-truth-pluging',
						'premium_slug'        => 'attribution-survey-for-wc-premium',
						'type'                => 'plugin',
						'public_key'          => 'pk_f4ee48983105b10ecd717a9823c10',
						'is_premium'          => true,
						'premium_suffix'      => 'Pro',
						// If your plugin is a serviceware, set this option to false.
						'has_premium_version' => true,
						'has_addons'          => false,
						'has_paid_plans'      => true,
						'is_org_compliant'    => true,
						// Automatically removed in the free version. If you're not using the
						// auto-generated free version, delete this line before uploading to wp.org.
						'wp_org_gatekeeper'   => 'OA7#BoRiBNqdf52FvzEf!!074aRLPs8fspif$7K1#4u4Csys1fQlCecVcUTOs2mcpeVHi#C2j9d09fOTvbC0HloPT7fFee5WdS3G',
						'menu'                => array(
							'slug'    => 'aswc-attribution-survey',
							'parent'  => array(
								'slug' => 'woocommerce',
							),
							'support' => false,
						),
					)
				);
			}

			return $aswc_fs;
		}

		// Init Freemius.
		aswc_fs();
		// Signal that SDK was initiated.
		do_action( 'aswc_fs_loaded' );

		/**
		 * Flags a pending plan sync as early as possible.
		 *
		 * Freemius can fire `after_license_change` before the rest of this
		 * plugin (autoloader, Plugin class) is bootstrapped on
		 * plugins_loaded, so this callback must not depend on anything
		 * beyond WordPress core. It only flips an option; the actual sync
		 * to the attribution API happens later, on admin_init, once
		 * everything is safely loaded — see Plugin::maybe_sync_pending_plan().
		 */
		aswc_fs()->add_action(
			'after_license_change',
			function () {
				update_option( 'aswc_plan_sync_pending', 1, false );
			}
		);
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
}
