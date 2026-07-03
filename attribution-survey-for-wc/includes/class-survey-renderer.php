<?php
/**
 * Renders the post-purchase attribution survey widget on the order
 * confirmation ("thank you") page, and via the [aswc_survey] shortcode.
 *
 * @package ASWC
 */

namespace ASWC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds and outputs the signed survey payload and markup.
 *
 * Checkout Blocks compatibility note (verified against WooCommerce's
 * blockified Order Confirmation templates): the classic
 * `templates/checkout/thankyou.php` fires BOTH `woocommerce_before_thankyou`
 * and `woocommerce_thankyou` on the same request, in that order. The
 * blockified Order Confirmation page (Cart & Checkout Blocks, the default
 * on block themes since WooCommerce 8.3) only fires
 * `woocommerce_before_thankyou` — it does not call `woocommerce_thankyou`
 * at all. To support both without double-rendering on classic checkout,
 * this class hooks into both actions and uses a per-request guard keyed
 * by order ID so only the first one to fire actually renders the widget.
 */
class Survey_Renderer {

	/**
	 * Order IDs already rendered during this request, to avoid duplicate
	 * output when both thank-you hooks fire on classic checkout.
	 *
	 * @var array<int,bool>
	 */
	private static $rendered = array();

	/**
	 * Registers front-end hooks.
	 */
	public function hooks() {
		add_action( 'woocommerce_before_thankyou', array( $this, 'render_on_thankyou' ) );
		add_action( 'woocommerce_thankyou', array( $this, 'render_on_thankyou' ) );
		add_shortcode( 'aswc_survey', array( $this, 'render_shortcode' ) );
		add_filter( 'script_loader_tag', array( $this, 'defer_widget_script' ), 10, 2 );
	}

	/**
	 * Echoes the widget on the thank-you page, respecting the merchant's
	 * configured "position" setting (some merchants may prefer to place
	 * the [aswc_survey] shortcode manually instead of the automatic hook).
	 *
	 * @param int $order_id Order ID passed by the WooCommerce hook.
	 */
	public function render_on_thankyou( $order_id ) {
		$settings = Plugin::get_settings();

		if ( 'hook' !== $settings['position'] ) {
			return;
		}

		echo $this->render_for_order( absint( $order_id ), $settings ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_for_order() returns pre-escaped markup.
	}

	/**
	 * [aswc_survey order_id=""] shortcode handler.
	 *
	 * A manual fallback for custom thank-you templates, funnel builders,
	 * or merchants who set the "position" setting to "shortcode".
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_shortcode( $atts ) {
		$atts = shortcode_atts( array( 'order_id' => '' ), $atts, 'aswc_survey' );

		$order_id = absint( $atts['order_id'] );
		if ( ! $order_id ) {
			$order_id = absint( get_query_var( 'order-received' ) );
		}

		if ( ! $order_id ) {
			return '';
		}

		return $this->render_for_order( $order_id, Plugin::get_settings() );
	}

	/**
	 * Core rendering logic shared by the hook and the shortcode.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $settings Current survey settings.
	 * @return string Widget markup, or '' if it should not be shown.
	 */
	private function render_for_order( $order_id, $settings ) {
		if ( ! $order_id || isset( self::$rendered[ $order_id ] ) ) {
			return '';
		}

		if ( empty( $settings['enabled'] ) || ! Plugin::is_connected() ) {
			return '';
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return '';
		}

		if ( $order->has_status( array( 'failed', 'cancelled' ) ) ) {
			return '';
		}

		self::$rendered[ $order_id ] = true;

		$this->enqueue_assets( $order, $settings );

		return sprintf(
			'<div id="aswc-survey-widget-%1$d" class="aswc-survey-widget" data-aswc-order="%1$d"></div>',
			absint( $order_id )
		);
	}

	/**
	 * Builds the signed payload, localizes it for the widget script, and
	 * enqueues the widget's CSS/JS. Assets are only enqueued when a
	 * widget is actually about to be shown on this page load.
	 *
	 * @param \WC_Order $order    The order the survey relates to.
	 * @param array     $settings Current survey settings.
	 */
	private function enqueue_assets( \WC_Order $order, $settings ) {
		wp_enqueue_style( 'aswc-widget', ASWC_PLUGIN_URL . 'assets/css/widget.css', array(), ASWC_VERSION );

		wp_register_script( 'aswc-widget', ASWC_PLUGIN_URL . 'assets/js/widget.js', array(), ASWC_VERSION, true );
		wp_enqueue_script( 'aswc-widget' );

		wp_localize_script( 'aswc-widget', 'aswcSurveyConfig', $this->build_widget_config( $order, $settings ) );
	}

	/**
	 * Assembles the data passed to the widget script: the HMAC-signed
	 * order payload plus display config. Nothing secret (the hmac_secret
	 * and api_key) is ever included here.
	 *
	 * @param \WC_Order $order    The order the survey relates to.
	 * @param array     $settings Current survey settings.
	 * @return array
	 */
	private function build_widget_config( \WC_Order $order, $settings ) {
		$hmac_secret = get_option( 'aswc_hmac_secret' );

		$payload = array(
			'order_id'              => (string) $order->get_id(),
			'order_total'           => (float) $order->get_total(),
			'currency'              => $order->get_currency(),
			'items_count'           => $order->get_item_count(),
			'is_returning_customer' => $this->is_returning_customer( $order ),
			'customer_hash'         => $this->hash_customer_email( $order, $hmac_secret ),
			'ts'                    => time(),
		);

		$payload_json = wp_json_encode( $payload );
		$payload_b64  = base64_encode( $payload_json ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- transport encoding for the API contract, not obfuscation.
		$signature    = hash_hmac( 'sha256', $payload_b64, (string) $hmac_secret );

		return array(
			'apiBase'      => untrailingslashit( ASWC_API_BASE_URL ),
			'siteId'       => get_option( 'aswc_site_id' ),
			'orderId'      => $order->get_id(),
			'payloadB64'   => $payload_b64,
			'signature'    => $signature,
			'question'     => $settings['question'],
			'options'      => array_values( $settings['options'] ),
			'otherEnabled' => (bool) $settings['other_enabled'],
			'strings'      => array(
				'other'            => __( 'Other', 'attribution-survey-for-wc' ),
				'otherPlaceholder' => __( 'Tell us more…', 'attribution-survey-for-wc' ),
				'submit'           => __( 'Submit', 'attribution-survey-for-wc' ),
				'thanks'           => __( 'Thanks for letting us know!', 'attribution-survey-for-wc' ),
			),
		);
	}

	/**
	 * Pseudonymizes the customer's billing email. The plugin never sends
	 * an email address to the API — only this irreversible HMAC digest.
	 *
	 * @param \WC_Order   $order       The order.
	 * @param string|bool $hmac_secret The site's HMAC secret.
	 * @return string
	 */
	private function hash_customer_email( \WC_Order $order, $hmac_secret ) {
		$email = strtolower( trim( $order->get_billing_email() ) );

		if ( '' === $email || empty( $hmac_secret ) ) {
			return '';
		}

		return hash_hmac( 'sha256', $email, (string) $hmac_secret );
	}

	/**
	 * Determines whether the customer placing this order has any other
	 * orders on the store, without ever inspecting or exposing their email.
	 *
	 * @param \WC_Order $order The current order.
	 * @return bool
	 */
	private function is_returning_customer( \WC_Order $order ) {
		$customer_id = $order->get_customer_id();
		$email       = $order->get_billing_email();

		if ( ! $customer_id && '' === $email ) {
			return false;
		}

		$args = array(
			'limit'  => 2,
			'return' => 'ids',
			'status' => array_keys( wc_get_order_statuses() ),
		);

		if ( $customer_id ) {
			$args['customer_id'] = $customer_id;
		} else {
			$args['billing_email'] = $email;
		}

		$order_ids   = wc_get_orders( $args );
		$other_order = array_diff( $order_ids, array( $order->get_id() ) );

		return ! empty( $other_order );
	}

	/**
	 * Adds a `defer` attribute to the widget script tag. Uses a filter
	 * instead of the WP 6.3+ `strategy` script-loader arg so deferral
	 * still works on the plugin's minimum-supported WordPress 6.2.
	 *
	 * @param string $tag    The `<script>` tag markup.
	 * @param string $handle Script handle.
	 * @return string
	 */
	public function defer_widget_script( $tag, $handle ) {
		if ( 'aswc-widget' !== $handle || false !== strpos( $tag, ' defer' ) ) {
			return $tag;
		}

		return str_replace( ' src=', ' defer src=', $tag );
	}
}
