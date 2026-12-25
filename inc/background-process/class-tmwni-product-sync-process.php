<?php
/**
 * Product import background queue (NetSuite → WooCommerce).
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Processes one queued batch of product rows from NetSuite.
 */
class TMWNI_Product_Sync_Process extends WP_Background_Process {

	protected $action = 'tm_ns_process_product_sync';

	/**
	 * Process one queued product batch.
	 *
	 * @param array $data Queue item: `items` => list of NetSuite product rows.
	 * @return bool Always false (single batch, no re-queue from task).
	 */
	protected function task( $data ) {
		if ( empty( $data['items'] ) || ! is_array( $data['items'] ) ) {
			return false;
		}
		require_once TMWNI_DIR . 'inc/product-sync.php';
		$sync = new TMWNI_Product_Sync();
		$sync->dispatch_product_sync_process( $data['items'] );
		return false;
	}
}
