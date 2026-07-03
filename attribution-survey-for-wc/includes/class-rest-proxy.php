<?php
/**
 * Authenticated REST routes that proxy the wp-admin Dashboard's stats
 * requests to the external attribution API, so the API key never
 * reaches the browser.
 *
 * @package ASWC
 */

namespace ASWC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers `aswc/v1/stats/summary` and `aswc/v1/stats/channels`.
 *
 * Both endpoints require the `manage_woocommerce` capability (checked
 * via WordPress's own cookie/nonce auth for logged-in admin users, the
 * same as any other wp-admin AJAX-style request) and are cached in a
 * transient for 5 minutes to avoid hammering the external API while a
 * merchant has the Dashboard tab open.
 */
class Rest_Proxy {

	/**
	 * How long stats responses are cached, in seconds.
	 *
	 * @var int
	 */
	const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Registers REST hooks.
	 */
	public function hooks() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the aswc/v1/stats/* routes.
	 */
	public function register_routes() {
		$date_args = array(
			'from' => array(
				'required'          => true,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => array( $this, 'validate_date' ),
			),
			'to'   => array(
				'required'          => true,
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => array( $this, 'validate_date' ),
			),
		);

		register_rest_route(
			'aswc/v1',
			'/stats/summary',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_summary' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => $date_args,
			)
		);

		register_rest_route(
			'aswc/v1',
			'/stats/channels',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_channels' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => $date_args,
			)
		);
	}

	/**
	 * Permission callback shared by both routes.
	 *
	 * @return bool
	 */
	public function check_permission() {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Validates a `from`/`to` REST arg as a YYYY-MM-DD date string.
	 *
	 * @param string $value Raw value.
	 * @return bool
	 */
	public function validate_date( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value );
	}

	/**
	 * GET aswc/v1/stats/summary — proxies to {API}/v1/stats/summary.
	 *
	 * @param \WP_REST_Request $request Current request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_summary( \WP_REST_Request $request ) {
		return $this->proxy( 'summary', $request );
	}

	/**
	 * GET aswc/v1/stats/channels — proxies to {API}/v1/stats/channels.
	 *
	 * @param \WP_REST_Request $request Current request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_channels( \WP_REST_Request $request ) {
		return $this->proxy( 'channels', $request );
	}

	/**
	 * Shared cache-then-fetch logic for both stats endpoints.
	 *
	 * @param string           $kind    'summary' or 'channels'.
	 * @param \WP_REST_Request $request Current request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function proxy( $kind, \WP_REST_Request $request ) {
		$from = $request->get_param( 'from' );
		$to   = $request->get_param( 'to' );

		$cache_key = 'aswc_stats_' . $kind . '_' . md5( $from . '|' . $to );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return rest_ensure_response( $cached );
		}

		$client = new Api_Client();
		$data   = ( 'summary' === $kind )
			? $client->get_stats_summary( $from, $to )
			: $client->get_stats_channels( $from, $to );

		if ( is_wp_error( $data ) ) {
			return new \WP_Error(
				'aswc_api_error',
				$data->get_error_message(),
				array( 'status' => 502 )
			);
		}

		set_transient( $cache_key, $data, self::CACHE_TTL );

		return rest_ensure_response( $data );
	}
}
