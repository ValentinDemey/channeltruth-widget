<?php
/**
 * Central orchestration: wires up all other classes and owns the
 * site-registration / connection-status logic.
 *
 * @package ASWC
 */

namespace ASWC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin singleton. Boots the front-end renderer, admin screens, REST
 * proxy and cron, and handles zero-friction API site registration.
 */
class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Transient key used to rate-limit automatic registration retries.
	 *
	 * @var string
	 */
	const REGISTRATION_LOCK_TRANSIENT = 'aswc_registration_attempted';

	/**
	 * Returns the singleton instance, creating it on first call.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wires up hooks and sub-components.
	 */
	private function __construct() {
		add_action( 'admin_init', array( $this, 'maybe_register_site' ) );
		add_action( 'admin_notices', array( $this, 'connection_notice' ) );
		add_action( 'admin_post_aswc_retry_connection', array( $this, 'handle_retry_connection' ) );

		add_action( 'admin_init', array( $this, 'maybe_sync_pending_plan' ) );

		( new Survey_Renderer() )->hooks();
		( new Admin() )->hooks();
		( new Rest_Proxy() )->hooks();
		( new Cron() )->hooks();
	}

	/**
	 * Returns the plugin's survey settings, merged with defaults so
	 * every key is always present regardless of stored option state.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$stored = get_option( 'aswc_settings', array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return wp_parse_args( $stored, self::default_settings() );
	}

	/**
	 * Default survey settings used before the merchant configures anything.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'enabled'       => true,
			'question'      => __( 'How did you hear about us?', 'attribution-survey-for-wc' ),
			'options'       => array(
				array(
					'slug'  => 'google',
					'label' => __( 'Google', 'attribution-survey-for-wc' ),
				),
				array(
					'slug'  => 'facebook_instagram',
					'label' => __( 'Facebook / Instagram', 'attribution-survey-for-wc' ),
				),
				array(
					'slug'  => 'tiktok',
					'label' => __( 'TikTok', 'attribution-survey-for-wc' ),
				),
				array(
					'slug'  => 'friend_family',
					'label' => __( 'Friend / Family', 'attribution-survey-for-wc' ),
				),
				array(
					'slug'  => 'podcast',
					'label' => __( 'Podcast', 'attribution-survey-for-wc' ),
				),
			),
			'other_enabled' => true,
			'position'      => 'hook',
		);
	}

	/**
	 * Whether this site currently holds valid API credentials.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return (bool) get_option( 'aswc_site_id' ) && (bool) get_option( 'aswc_api_key' ) && (bool) get_option( 'aswc_hmac_secret' );
	}

	/**
	 * Whether this site currently has access to Pro features.
	 *
	 * Uses can_use_premium_code() rather than is_paying() on purpose:
	 * it also returns true during an active trial, which is exactly
	 * when a merchant should see Pro features unlocked.
	 *
	 * @return bool
	 */
	public static function is_pro() {
		return function_exists( __NAMESPACE__ . '\\aswc_fs' ) && aswc_fs()->can_use_premium_code();
	}

	/**
	 * Pushes the current Freemius plan (free/pro) to the attribution API.
	 *
	 * Silently no-ops if the site isn't connected yet — the next
	 * successful registration call syncs the plan on its own (see
	 * attempt_registration()).
	 */
	public function sync_plan_to_api() {
		if ( ! self::is_connected() ) {
			return;
		}

		$client = new Api_Client();
		$client->update_plan( self::is_pro() ? 'pro' : 'free' );
	}

	/**
	 * Runs the deferred plan sync flagged by aswc_flag_plan_sync().
	 *
	 * Freemius can fire `after_license_change` very early in the request
	 * (before our own plugins_loaded bootstrap has registered anything),
	 * so instead of reacting to that action directly we just flip an
	 * option flag as early as possible (see the main plugin file) and
	 * process it here on the next admin_init, once the full plugin
	 * (including Api_Client) is safely loaded.
	 */
	public function maybe_sync_pending_plan() {
		if ( ! get_option( 'aswc_plan_sync_pending' ) ) {
			return;
		}

		delete_option( 'aswc_plan_sync_pending' );
		$this->sync_plan_to_api();
	}

	/**
	 * Registers the site with the external API if not already connected.
	 *
	 * Runs on admin_init rather than plugin activation so it has full
	 * plugin context, and is rate-limited via a transient so a down API
	 * doesn't cause a registration attempt on every admin page load.
	 */
	public function maybe_register_site() {
		if ( self::is_connected() ) {
			return;
		}

		if ( get_transient( self::REGISTRATION_LOCK_TRANSIENT ) ) {
			return;
		}

		$this->attempt_registration();
	}

	/**
	 * Performs the actual registration call and stores the result.
	 *
	 * @return bool True on success.
	 */
	private function attempt_registration() {
		set_transient( self::REGISTRATION_LOCK_TRANSIENT, 1, HOUR_IN_SECONDS );

		$client = new Api_Client();
		$result = $client->register_site( home_url( '/' ), get_option( 'admin_email' ) );

		if ( is_wp_error( $result ) || empty( $result['site_id'] ) || empty( $result['api_key'] ) || empty( $result['hmac_secret'] ) ) {
			update_option( 'aswc_connection_status', 'error', false );
			return false;
		}

		update_option( 'aswc_site_id', sanitize_text_field( $result['site_id'] ), false );
		update_option( 'aswc_api_key', sanitize_text_field( $result['api_key'] ), false );
		update_option( 'aswc_hmac_secret', sanitize_text_field( $result['hmac_secret'] ), false );
		update_option( 'aswc_connection_status', 'connected', false );
		delete_transient( self::REGISTRATION_LOCK_TRANSIENT );

		$this->sync_plan_to_api();

		return true;
	}

	/**
	 * Shows an admin notice with a retry action when the site isn't
	 * connected to the API yet.
	 */
	public function connection_notice() {
		if ( self::is_connected() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$retry_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=aswc_retry_connection' ),
			'aswc_retry_connection'
		);

		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s" class="button button-secondary">%s</a></p></div>',
			esc_html__( 'ChannelTruth could not connect to the ChannelTruth API, so the survey is not shown to customers yet.', 'attribution-survey-for-wc' ),
			esc_url( $retry_url ),
			esc_html__( 'Retry connection', 'attribution-survey-for-wc' )
		);
	}

	/**
	 * Handles the "Retry connection" admin-post action.
	 */
	public function handle_retry_connection() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'attribution-survey-for-wc' ) );
		}

		check_admin_referer( 'aswc_retry_connection' );

		delete_transient( self::REGISTRATION_LOCK_TRANSIENT );
		$this->attempt_registration();

		$redirect = wp_get_referer();
		if ( ! $redirect ) {
			$redirect = admin_url();
		}
		wp_safe_redirect( $redirect );
		exit;
	}
}
