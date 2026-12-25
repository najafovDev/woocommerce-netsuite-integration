<?php
/**
 * Manual inventory / price update background queue (admin batch).
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs one queued manual inventory/price batch (SKU list).
 */
class Manually_Update_Inventory extends WP_Background_Process {

	protected $action = 'tm_ns_manual_process_inventories';

	/**
	 * Run one manual inventory/price batch from the queue.
	 *
	 * @param array $data Queue item: `product_sku` => string[].
	 * @return bool Always false.
	 */
	protected function task( $data ) {
		if ( empty( $data['product_sku'] ) || ! is_array( $data['product_sku'] ) ) {
			return false;
		}
		require_once TMWNI_DIR . 'inc/inventory.php';
		$inv = new NS_Inventory();
		$inv->processedData( $data['product_sku'] );
		return false;
	}
}
