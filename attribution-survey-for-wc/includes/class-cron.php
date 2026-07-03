<?php
/**
 * Daily WP-Cron job that sends yesterday's order rollup (count + revenue)
 * to the external attribution API.
 *
 * @package ASWC
 */

namespace ASWC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Computes and sends the `aswc_daily_rollup` event.
 *
 * Orders are read exclusively through `wc_get_orders()` so this works
 * identically whether the store uses legacy post-based order storage or
 * High-Performance Order Storage (HPOS) — the plugin never queries the
 * posts/order tables directly.
 *
 * Known MVP limitation (documented in the developer README): stores
 * using a multi-currency plugin will have order totals summed as-is
 * regardless of each order's individual currency; the rollup is
 * reported under the store's base currency. Fine for the common
 * single-currency store, not accurate for true multi-currency setups.
 */
class Cron {

	/**
	 * Registers the cron hook. Scheduling itself happens on plugin
	 * activation (see attribution-survey-for-wc.php).
	 */
	public function hooks() {
		add_action( 'aswc_daily_rollup', array( $this, 'run' ) );
	}

	/**
	 * Runs the rollup for "yesterday" in the site's configured timezone.
	 */
	public function run() {
		if ( ! Plugin::is_connected() ) {
			return;
		}

		$timezone = wp_timezone();
		$today    = new \DateTimeImmutable( 'today', $timezone );
		$start    = $today->modify( '-1 day' );
		$end      = $today; // Exclusive upper bound (today's midnight).

		$orders = wc_get_orders(
			array(
				'status'       => wc_get_is_paid_statuses(),
				'date_created' => $start->getTimestamp() . '...' . ( $end->getTimestamp() - 1 ),
				'limit'        => -1,
				'return'       => 'objects',
			)
		);

		$orders_count = 0;
		$revenue      = 0.0;

		foreach ( $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			++$orders_count;
			$revenue += (float) $order->get_total();
		}

		$client = new Api_Client();
		$result = $client->send_rollup(
			$start->format( 'Y-m-d' ),
			$orders_count,
			number_format( $revenue, 2, '.', '' ),
			get_woocommerce_currency()
		);

		update_option(
			'aswc_last_rollup_status',
			array(
				'date'    => $start->format( 'Y-m-d' ),
				'success' => ! is_wp_error( $result ),
				'message' => is_wp_error( $result ) ? $result->get_error_message() : '',
				'run_at'  => time(),
			),
			false
		);
	}
}
