<?php
/**
 * Order sync background queue (WooCommerce → NetSuite).
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pushes a single WooCommerce order to NetSuite on the queue worker.
 */
class Add_Netsuite_Order extends WP_Background_Process {

	protected $action = 'tm_ns_process_orders';

	/**
	 * Push one order from the queue to NetSuite.
	 *
	 * @param int|string $order_id WooCommerce order ID.
	 * @return bool Always false.
	 */
	protected function task( $order_id ) {
		$order_id = (int) $order_id;
		if ( $order_id <= 0 ) {
			return false;
		}
		if ( ! class_exists( 'TMWNI_Loader' ) ) {
			require_once TMWNI_DIR . 'inc/loader.php';
		}
		$loader = TMWNI_Loader::getInstance();
		$loader->addNetsuiteOrder( $order_id );
		return false;
	}
}
