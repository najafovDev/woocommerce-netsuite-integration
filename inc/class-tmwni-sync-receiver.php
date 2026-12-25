<?php
/**
 * WP REST API endpoints that receive batched sync data pushed by the Node.js connector server.
 *
 * Flow:
 *   WC Action Scheduler → POST /api/sync/start (Node.js)
 *   Node.js fetches NetSuite data → POST /wp-json/tmwni/v1/push/{type} (here)
 *   This class writes each batch directly into WooCommerce.
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

class TMWNI_Sync_Receiver {

	/** Transient TTL – must outlast the longest possible sync. */
	private const SECRET_TTL = 2 * HOUR_IN_SECONDS;

	/** Transient prefix for per-type push secrets. */
	private const SECRET_PREFIX = 'tmwni_push_secret_';

	/**
	 * Generate a one-time push secret for the given sync type, store it, and return it.
	 * Called by PHP trigger methods before handing the secret to Node.js.
	 *
	 * @param string $type 'products' | 'inventory' | 'prices' | 'customers'
	 * @return string Hex secret.
	 */
	public static function generate_secret( string $type ): string {
		$secret = bin2hex( random_bytes( 32 ) );
		set_transient( self::SECRET_PREFIX . $type, $secret, self::SECRET_TTL );
		return $secret;
	}

	/**
	 * Delete the stored push secret once a sync finishes (or fails).
	 *
	 * @param string $type
	 */
	public static function revoke_secret( string $type ): void {
		delete_transient( self::SECRET_PREFIX . $type );
	}

	/**
	 * Register all push receiver REST routes.
	 * Hooked to `rest_api_init`.
	 */
	public function register_routes(): void {
		$types = array( 'products', 'inventory', 'prices', 'customers' );

		foreach ( $types as $type ) {
			register_rest_route(
				'tmwni/v1',
				'/push/' . $type,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'handle_' . $type ),
					'permission_callback' => array( $this, 'verify_push_secret' ),
				)
			);
		}
	}

	/**
	 * Verify the token from Node.js matches the stored per-type secret.
	 *
	 * Sent via X-Tmwni-Callback-Secret rather than Authorization: Bearer —
	 * some hosts put their own auth on the Authorization header (Basic Auth,
	 * Cloudflare Access, staging-site password protection), which would
	 * otherwise collide with ours and reject the request before it even
	 * reaches this check.
	 */
	public function verify_push_secret( WP_REST_Request $request ): bool {
		// Derive type from the route path (/push/products → products).
		preg_match( '#/push/([a-z]+)#', $request->get_route(), $m );
		$type = $m[1] ?? '';

		$stored   = get_transient( self::SECRET_PREFIX . $type );
		$provided = trim( (string) $request->get_header( 'X-Tmwni-Callback-Secret' ) );

		return $stored && hash_equals( $stored, $provided );
	}

	// -------------------------------------------------------------------------
	// Handlers — each receives one batch from Node.js and writes it to WC
	// -------------------------------------------------------------------------

	/**
	 * Receive a batch of NetSuite product rows and import them into WooCommerce.
	 * Node.js calls this once per SuiteQL page.
	 *
	 * Body: { items: [...] }
	 */
	public function handle_products( WP_REST_Request $request ): WP_REST_Response {
		$body   = $request->get_json_params();
		$items  = $body['items'] ?? array();
		$run_id = (string) ( $body['run_id'] ?? '' );

		if ( empty( $items ) || ! is_array( $items ) ) {
			return new WP_REST_Response( array( 'success' => true, 'imported' => 0 ), 200 );
		}

		if ( ! class_exists( 'TMWNI_Product_Sync' ) ) {
			require_once TMWNI_DIR . 'inc/product-sync.php';
		}

		$sync   = new TMWNI_Product_Sync();
		$result = $sync->dispatch_product_sync_process( $items );

		// Feed the manual-import progress bar (polled via run_id).
		if ( '' !== $run_id && class_exists( 'TMWNI_Action_Scheduler', false ) ) {
			TMWNI_Action_Scheduler::increment_product_import_progress(
				$run_id,
				(int) ( $result['created'] ?? 0 ),
				(int) ( $result['updated'] ?? 0 )
			);
		}

		return new WP_REST_Response(
			array( 'success' => true, 'imported' => (int) ( $result['imported'] ?? 0 ) ),
			200
		);
	}

	/**
	 * Receive aggregated inventory quantities and update WooCommerce stock.
	 *
	 * Body: { inventory: { "SKU": qty, ... } }
	 */
	public function handle_inventory( WP_REST_Request $request ): WP_REST_Response {
		$body      = $request->get_json_params();
		$inventory = $body['inventory'] ?? array();
		$queued    = (bool) ( $body['queued'] ?? false );

		if ( empty( $inventory ) || ! is_array( $inventory ) ) {
			return new WP_REST_Response( array( 'success' => true, 'updated' => 0 ), 200 );
		}

		if ( ! class_exists( 'ItemClient' ) ) {
			require_once TMWNI_DIR . 'inc/item.php';
		}

		// Link products that have no NetSuite ID yet — same as the pull path does.
		if ( ! empty( $body['item_ids'] ) && is_array( $body['item_ids'] ) && class_exists( 'NS_Inventory' ) ) {
			NS_Inventory::link_products_to_netsuite_items( $body['item_ids'] );
		}

		( new ItemClient() )->updateWooQuantity( $inventory, $queued );

		return new WP_REST_Response(
			array( 'success' => true, 'updated' => count( $inventory ) ),
			200
		);
	}

	/**
	 * Receive aggregated price map and update WooCommerce product prices.
	 *
	 * Body: { prices: { "SKU": price, ... }, map_field: "itemid" }
	 */
	public function handle_prices( WP_REST_Request $request ): WP_REST_Response {
		$body      = $request->get_json_params();
		$prices    = $body['prices'] ?? array();
		$map_field = (string) ( $body['map_field'] ?? 'itemid' );
		$queued    = (bool) ( $body['queued'] ?? false );

		if ( empty( $prices ) || ! is_array( $prices ) ) {
			return new WP_REST_Response( array( 'success' => true, 'updated' => 0 ), 200 );
		}

		if ( ! class_exists( 'ItemClient' ) ) {
			require_once TMWNI_DIR . 'inc/item.php';
		}

		( new ItemClient() )->updateProductPrice( $prices, $map_field, $queued );

		return new WP_REST_Response(
			array( 'success' => true, 'updated' => count( $prices ) ),
			200
		);
	}

	/**
	 * Receive a batch of raw SuiteQL customer rows from Node.js (one row per customer+address).
	 * Merges address rows into one item per customer before dispatching to WooCommerce.
	 *
	 * Body: { items: [...] }
	 */
	public function handle_customers( WP_REST_Request $request ): WP_REST_Response {
		$body   = $request->get_json_params();
		$items  = $body['items'] ?? array();
		$run_id = (string) ( $body['run_id'] ?? '' );

		if ( empty( $items ) || ! is_array( $items ) ) {
			return new WP_REST_Response( array( 'success' => true, 'imported' => 0 ), 200 );
		}

		if ( ! class_exists( 'TMWNI_Customer_Import' ) ) {
			require_once TMWNI_DIR . 'inc/customer_import.php';
		}

		$import = new TMWNI_Customer_Import();
		$result = $import->dispatch_customer_sync_process( $items );

		// Feed the manual-import progress bar (polled via run_id).
		if ( '' !== $run_id && class_exists( 'TMWNI_Action_Scheduler', false ) ) {
			TMWNI_Action_Scheduler::increment_customer_import_progress(
				$run_id,
				(int) ( $result['created'] ?? 0 ),
				(int) ( $result['updated'] ?? 0 )
			);
		}

		return new WP_REST_Response(
			array( 'success' => true, 'imported' => (int) ( $result['imported'] ?? 0 ) ),
			200
		);
	}
}
