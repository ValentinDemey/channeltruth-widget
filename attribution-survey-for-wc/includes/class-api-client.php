<?php
/**
 * Server-to-server HTTP client for the external attribution API.
 *
 * @package ASWC
 */

namespace ASWC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wraps every wp_remote_* call to the external API in one place, so
 * timeouts, headers and error handling are consistent. Never used
 * directly by the browser — all calls here run on the server and may
 * use the site's api_key/hmac_secret.
 */
class Api_Client {

	/**
	 * Request timeout, in seconds, for standard calls.
	 *
	 * @var int
	 */
	const TIMEOUT = 8;

	/**
	 * Request timeout, in seconds, for the CSV export (can be slower).
	 *
	 * @var int
	 */
	const EXPORT_TIMEOUT = 20;

	/**
	 * Registers this site with the external API.
	 *
	 * Public endpoint, no API key required (none exists yet).
	 *
	 * @param string $site_url    Home URL of this site.
	 * @param string $admin_email Site admin email.
	 * @return array|\WP_Error {site_id, api_key, hmac_secret} on success.
	 */
	public function register_site( $site_url, $admin_email ) {
		return $this->request(
			'POST',
			'/v1/sites/register',
			array(
				'site_url'       => $site_url,
				'admin_email'    => $admin_email,
				'plugin_version' => ASWC_VERSION,
			),
			false
		);
	}

	/**
	 * Sends the previous day's order rollup to the API.
	 *
	 * @param string $date         ISO date (YYYY-MM-DD) the rollup covers.
	 * @param int    $orders_count Number of orders on that date.
	 * @param string $revenue      Total revenue, decimal string.
	 * @param string $currency     ISO currency code.
	 * @return array|\WP_Error
	 */
	public function send_rollup( $date, $orders_count, $revenue, $currency ) {
		return $this->request(
			'POST',
			'/v1/rollups',
			array(
				'date'         => $date,
				'orders_count' => $orders_count,
				'revenue'      => $revenue,
				'currency'     => $currency,
			),
			true
		);
	}

	/**
	 * Fetches the summary stats card data for a date range.
	 *
	 * @param string $from ISO date (YYYY-MM-DD).
	 * @param string $to   ISO date (YYYY-MM-DD).
	 * @return array|\WP_Error
	 */
	public function get_stats_summary( $from, $to ) {
		return $this->request(
			'GET',
			'/v1/stats/summary?' . http_build_query(
				array(
					'from' => $from,
					'to'   => $to,
				)
			),
			array(),
			true
		);
	}

	/**
	 * Fetches per-channel stats for a date range.
	 *
	 * @param string $from ISO date (YYYY-MM-DD).
	 * @param string $to   ISO date (YYYY-MM-DD).
	 * @return array|\WP_Error
	 */
	public function get_stats_channels( $from, $to ) {
		return $this->request(
			'GET',
			'/v1/stats/channels?' . http_build_query(
				array(
					'from' => $from,
					'to'   => $to,
				)
			),
			array(),
			true
		);
	}

	/**
	 * Pushes this site's current plan (free/pro) to the attribution API.
	 *
	 * Called whenever the Freemius license status changes, so quota and
	 * feature enforcement on the API side (CSV export, response quota)
	 * stays in sync with what the merchant actually paid for.
	 *
	 * @param string $plan Either 'free' or 'pro'.
	 * @return array|\WP_Error
	 */
	public function update_plan( $plan ) {
		return $this->request( 'PATCH', '/v1/sites/plan', array( 'plan' => $plan ), true );
	}

	/**
	 * Fetches this site's free-plan monthly response quota usage.
	 *
	 * @return array|\WP_Error {plan, responses_this_month, monthly_limit, quota_reached, resets_at}
	 */
	public function get_quota() {
		return $this->request( 'GET', '/v1/sites/quota', array(), true );
	}

	/**
	 * Streams the CSV export for a date range from the API.
	 *
	 * Unlike the other methods this returns the raw wp_remote_get()
	 * result (not decoded JSON) so the REST proxy can pass the CSV body
	 * and content-type straight through to the browser.
	 *
	 * @param string $from ISO date (YYYY-MM-DD).
	 * @param string $to   ISO date (YYYY-MM-DD).
	 * @return array|\WP_Error
	 */
	public function get_export_csv( $from, $to ) {
		$api_key = get_option( 'aswc_api_key' );

		if ( empty( $api_key ) ) {
			return new \WP_Error( 'aswc_not_connected', __( 'This site is not connected to the attribution API.', 'attribution-survey-for-wc' ) );
		}

		$url = untrailingslashit( ASWC_API_BASE_URL ) . '/v1/export.csv?' . http_build_query(
			array(
				'from' => $from,
				'to'   => $to,
			)
		);

		return wp_remote_get(
			$url,
			array(
				'timeout' => self::EXPORT_TIMEOUT,
				'headers' => array(
					'X-ASWC-Api-Key' => $api_key,
				),
			)
		);
	}

	/**
	 * Requests deletion of all remote data for this site.
	 *
	 * @param string $site_id The site's API-assigned ID.
	 * @return array|\WP_Error
	 */
	public function delete_site_data( $site_id ) {
		return $this->request( 'DELETE', '/v1/sites/' . rawurlencode( $site_id ) . '/data', array(), true );
	}

	/**
	 * Pings the API health endpoint. Used by the "Retry connection" flow.
	 *
	 * @return array|\WP_Error
	 */
	public function health_check() {
		return $this->request( 'GET', '/v1/health', array(), false );
	}

	/**
	 * Performs the actual HTTP request and normalizes the result.
	 *
	 * @param string $method       HTTP method.
	 * @param string $path         Path (and query string) relative to ASWC_API_BASE_URL.
	 * @param array  $body         Request body for POST/DELETE (JSON-encoded).
	 * @param bool   $authenticate Whether to send the X-ASWC-Api-Key header.
	 * @return array|\WP_Error Decoded JSON body on 2xx, WP_Error otherwise.
	 */
	private function request( $method, $path, $body = array(), $authenticate = true ) {
		$url = untrailingslashit( ASWC_API_BASE_URL ) . $path;

		$args = array(
			'method'  => $method,
			'timeout' => self::TIMEOUT,
			'headers' => array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
		);

		if ( $authenticate ) {
			$api_key = get_option( 'aswc_api_key' );
			if ( empty( $api_key ) ) {
				return new \WP_Error( 'aswc_not_connected', __( 'This site is not connected to the attribution API.', 'attribution-survey-for-wc' ) );
			}
			$args['headers']['X-ASWC-Api-Key'] = $api_key;
		}

		if ( in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) && ! empty( $body ) ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$data   = json_decode( $raw, true );

		if ( $status < 200 || $status >= 300 ) {
			$message = ( is_array( $data ) && isset( $data['detail'] ) )
				? (string) $data['detail']
				: sprintf(
					/* translators: %d: HTTP status code returned by the API. */
					__( 'Attribution API returned an unexpected error (HTTP %d).', 'attribution-survey-for-wc' ),
					$status
				);

			return new \WP_Error( 'aswc_api_error', $message, array( 'status' => $status ) );
		}

		return is_array( $data ) ? $data : array();
	}
}
