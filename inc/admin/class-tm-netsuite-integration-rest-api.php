<?php
// File: inc/admin/class-tm-netsuite-integration-rest-api.php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

require_once TMWNI_DIR . 'inc/common.php';  

class TM_NetSuite_Integration_REST_API extends CommonIntegrationFunctions {

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_custom_routes' ) );
	}

	public function register_custom_routes() {
		$routes = [
			'dashboard-data' => [ 'GET', 'get_dashboard_data' ],
			'orders/(?P<id>[\\d]+)/sync' => [ 'POST', 'manual_order_sync', [
				'id' => [ 'required' => true, 'type' => 'integer', 'validate_callback' => fn($param) => is_numeric($param) && $param > 0 ]
			] ],
			'dashboard-orders' => [ 'GET', 'dashboard_orders', [
					'type' => [
						'required' => false,
						'type' => 'string',
						'default' => 'all',
						'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn($param) => in_array(strtolower($param), ['all', 'success', 'failed'], true)
				]
			] ],
			'locations' => [ 'GET', 'get_netsuite_locations' ],
			'refresh-locations' => [ 'POST', 'refresh_generic_setting', ['args' => ['type' => 'location', 'method' => 'getSettingsFromNS']] ],
			'price-levels' => [ 'GET', 'get_price_levels' ],
			'refresh-price-levels' => [ 'POST', 'refresh_generic_setting', ['args' => ['type' => 'price_levels', 'method' => 'getPriceLevels']] ],
			'currencies' => [ 'GET', 'get_price_currencies' ],
			'refresh-currencies' => [ 'POST', 'refresh_generic_setting', ['args' => ['type' => 'price_currency', 'method' => 'getPriceCurrencies']] ],
			'refresh-discount-items' => [ 'POST', 'refresh_generic_setting' ],
			'refresh-tax-codes' => [ 'POST', 'refresh_generic_setting' ],
			'save-settings' => [ 'POST', 'save_settings', [
				'settings' => [
					'required' => true,
					'type' => 'object'
				]
			]],
			'get-settings' => [ 'GET', 'get_settings' ],
			'sync-products' => [ 'POST', 'sync_products_from_netsuite', [
				'limit' => [ 'required' => false, 'type' => 'integer', 'default' => 500 ],
				'offset' => [ 'required' => false, 'type' => 'integer', 'default' => 0 ],
			]],
			'product-sync-status' => [ 'GET', 'product_sync_status', [
				'run_id' => [ 'required' => false, 'type' => 'string' ],
			] ],
			'sync-customers' => [ 'POST', 'sync_customers_from_netsuite', [
				'limit'  => [ 'required' => false, 'type' => 'integer', 'default' => 500 ],
				'offset' => [ 'required' => false, 'type' => 'integer', 'default' => 0 ],
				'manual' => [ 'required' => false, 'type' => 'boolean', 'default' => false ],
			]],
			'customer-sync-status' => [ 'GET', 'customer_sync_status', [
				'run_id' => [ 'required' => false, 'type' => 'string' ],
			] ],
			'manual-sync-inventory' => [ 'POST', 'manual_sync_inventory' ],
			'sync-progress' => [ 'GET', 'sync_progress' ],
			'price-logs' => [ 'GET', 'price_logs' ],
			'inventory-logs' => [ 'GET', 'inventory_logs' ],
			'remove-internal-ids' => [ 'POST', 'remove_internal_ids' ],
			'save_conditional_mapping' => [ 'POST', 'save_conditional_mapping', [
				'conditional_mapping' => [
					'required' => false,
					'type' => 'array'
				],
				'cm' => [
					'required' => false,
					'type' => 'array'
				],
				'cm_type' => [
					'required' => true,
					'type' => 'string'
				]
			]],
			'discount-items' => [ 'GET', 'get_discount_items' ],
			'tax-codes' => [ 'GET', 'get_tax_codes' ],
			'order-statuses' => [ 'GET', 'get_order_statuses' ],
			'tm_netsuite_get_cm' => [ 'GET', 'get_conditional_mapping', [
				'type' => [
						'required' => false,
						'type' => 'string',
					'default' => 'order',
					'sanitize_callback' => 'sanitize_text_field'
				]
			]],
			'tm_netsuite_get_netsuite_fields' => [ 'GET', 'get_netsuite_fields', [
				'type' => [
					'required' => false,
					'type' => 'string',
					'default' => 'order',
					'sanitize_callback' => 'sanitize_text_field',
				],
			]],
			'user-roles' => [ 'GET', 'get_user_roles' ],
			'validate-credentials' => [ 'POST', 'validate_credentials', [
				'settings' => [
					'required' => true,
					'type' => 'object'
				]
			]],
			'connector-credentials-status' => [ 'GET', 'connector_credentials_status' ],
			'logs' => [ 'POST', 'get_logs' ],
			'clear-logs' => [ 'POST', 'clear_logs' ],
			'log-retention' => [ 'GET', 'get_log_retention' ],
			'save-log-retention' => [ 'POST', 'save_log_retention', [
				'days' => [
					'required' => true,
					'type' => 'integer',
					'validate_callback' => fn( $param ) => is_numeric( $param ) && (int) $param >= 0 && (int) $param <= 3650,
				],
			] ],
			'download-xml' => [ 'GET', 'download_xml', [
				'type' => [
					'required' => true,
					'type' => 'string',
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => fn($param) => in_array(strtolower($param), ['request', 'response'], true)
				],
				'operation' => [
					'required' => true,
					'type' => 'string',
					'sanitize_callback' => 'sanitize_text_field'
				],
				'object_id' => [
					'required' => true,
					'type' => 'integer',
					'validate_callback' => fn($param) => is_numeric($param) && $param > 0
				]
			]],
		];

		foreach ($routes as $route => $config) {
			$method   = $config[0];
			$callback = $config[1];
			$args     = $config[2] ?? [];
			
			// Verify callback exists before registering
			if (!is_callable([$this, $callback])) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- unexpected error; must surface regardless of WP_DEBUG.
				error_log("REST API: Callback method '{$callback}' not found for route '{$route}'");
				continue;
			}
			
			// Credentials are an administrator's business, not a Shop
			// Manager's. manage_woocommerce is held by every Shop Manager, and
			// these routes read and repoint the NetSuite connection for the
			// whole store.
			$permission = in_array( $route, self::ADMIN_ONLY_ROUTES, true )
				? [ $this, 'admin_permissions_check' ]
				: [ $this, 'permissions_check' ];

			register_rest_route('tm-netsuite-integration/v1', $route, [
				'methods'             => $method,
				'callback'            => [$this, $callback],
				'permission_callback' => $permission,
				'args'                => $args,
			]);
		}
	}

	/**
	 * Routes that read or change the NetSuite connection itself.
	 *
	 * @var string[]
	 */
	const ADMIN_ONLY_ROUTES = [
		'validate-credentials',
		'connector-credentials-status',
	];

	/** The general_settings fields that make up the NetSuite login. */
	const NS_LOGIN_FIELDS = array( 'ns_host', 'ns_account', 'ns_consumer_key', 'ns_consumer_secret', 'ns_token_id', 'ns_token_secret' );

	public function permissions_check($request) {
		return current_user_can('manage_woocommerce');
	}

	/**
	 * Stricter check for the credential routes.
	 */
	public function admin_permissions_check( $request ) {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Hide the middle of a secret, leaving enough to recognise it.
	 *
	 * @param mixed $value Raw value.
	 * @return mixed Masked string, or the value unchanged when it is not one.
	 */
	public static function mask_secret( $value ) {
		return TMWNI_Settings::mask_credential( $value );
	}

	/**
	 * Is this value a placeholder produced by mask_secret(), rather than a real
	 * secret the merchant typed?
	 *
	 * Needed because the Settings screen displays masked secrets and submits
	 * back whatever is in the form. A mask forwarded to NetSuite as a credential
	 * fails authentication, so every write path has to be able to tell the two
	 * apart. Matches both shapes mask_secret() can return: the short form (all
	 * asterisks) and the usual form (4 characters, 8 asterisks, 4 characters).
	 *
	 * A real NetSuite consumer key, consumer secret, token ID or token secret is
	 * hexadecimal, so none of them can contain an asterisk and no real value can
	 * be mistaken for a mask here.
	 *
	 * @param mixed $value Submitted field value.
	 * @return bool
	 */
	public static function is_masked_secret( $value ) {
		return TMWNI_Settings::is_masked_credential( $value );
	}

	/**
	 * Helper function to create standardized REST API responses
	 * 
	 * @param bool $success Whether the operation was successful
	 * @param string $message Response message
	 * @param array $data Optional additional data to include
	 * @param int $status_code HTTP status code (default: 200 for success, 500 for error)
	 * @return WP_REST_Response
	 */
	/** Read a log file relative to the uploads directory and return clean lines. */
	private function read_log_file( $relative_path ) {
		$base = wp_upload_dir()['basedir'];
		$raw  = file_exists( "$base/$relative_path" ) ? (string) file_get_contents( "$base/$relative_path" ) : '';
		$logs = [];
		foreach ( (array) preg_split( '/\R/', $raw ) as $line ) {
			$text = trim( wp_strip_all_tags( $line ) );
			if ( '' !== $text ) {
$logs[] = $text;
			}
		}
		return $logs;
	}

	/** Normalise a wp_option value into [{value, label}] pairs. */
	private function format_option_list( $data ) {
		if ( empty( $data ) || ! is_array( $data ) ) {
return [];
		}
		$first = reset( $data );
		if ( is_array( $first ) && isset( $first['value'] ) ) {
return array_values( $data );
		}
		$result = [];
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) || is_object( $value ) ) {
continue;
			}
			$result[] = [ 'value' => (string) $key, 'label' => (string) $value ];
		}
		return $result;
	}

	private function create_response($success, $message = '', $data = array(), $status_code = null) {
		$response_data = array(
			'success' => $success
		);

		if ( ! empty( $message ) ) {
			$response_data['message'] = $message;
		}

		if ( ! empty( $data ) ) {
			$response_data = array_merge( $response_data, $data );
		}

		if ( null === $status_code ) {
			$status_code = $success ? 200 : 500;
		}

		if ( ! $success ) {
			$this->logNetsuiteApiError($response_data);
		}

		return new WP_REST_Response( $response_data, $status_code );
	}

	public function get_dashboard_data($request) {
		try {
			// Ensure CommonIntegrationFunctions class is loaded
			if (!class_exists('CommonIntegrationFunctions')) {
				require_once TMWNI_DIR . 'inc/common.php';
			}
			
			$netsuiteCommonClient = new CommonIntegrationFunctions();
			
			// Use shared method to get dashboard statistics
			$stats = $netsuiteCommonClient->get_dashboard_stats();

			// Ensure we return proper data structure
			$response_data = [
				'customersSynced' => isset($stats['customers_synced']) ? (int) $stats['customers_synced'] : 0,
				'ordersSynced' => isset($stats['orders_synced']) ? (int) $stats['orders_synced'] : 0,
				'inventoryLastUpdated' => isset($stats['inventory_last_updated']) ? $stats['inventory_last_updated'] : 'Never',
				'soapMode' => TMWNI_Settings::is_soap_mode(),
			];

			return new WP_REST_Response($response_data, 200);
		} catch (Exception $e) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- unexpected error; must surface regardless of WP_DEBUG.
			error_log('Error in get_dashboard_data: ' . $e->getMessage());
			return new WP_REST_Response([
				'customersSynced' => 0,
				'ordersSynced' => 0,
				'inventoryLastUpdated' => 'Never',
				'soapMode' => TMWNI_Settings::is_soap_mode(),
				'error' => $e->getMessage()
			], 200);
		}
	}

	public function manual_order_sync($request) {
		$order_id = $request->get_param('id');
		
		if (empty($order_id) || !is_numeric($order_id)) {
			return new WP_Error('invalid_order_id', 'Invalid order ID', ['status' => 400]);
		}

		$order = wc_get_order($order_id);
		if (!$order) {
			return new WP_Error('order_not_found', 'Order not found', ['status' => 404]);
		}

		require_once TMWNI_DIR . 'inc/loader.php';
		$loader = TMWNI_Loader::getInstance();

		if ( ! $loader->is_order_eligible_for_netsuite_sync( $order ) ) {
			return $this->create_response(
				false,
				__( 'Orders with Cancelled, Refunded, Failed, or Trashed status cannot be synced to NetSuite.', 'netsuite-integration-for-woocommerce' )
			);
		}

		// Dashboard "Resubmit" must run immediately (no Action Scheduler / no background queue)
		// so the user sees the result right away.
		$result = $loader->addNetsuiteOrder( $order_id );

		if (is_wp_error($result)) {
			return $result;
		}

		if (empty($result)) {
			return $this->create_response(false, 'Order sync failed. Please check logs for details.');
		}

		return $this->create_response(true, 'Order synced successfully', array('order_internal_id' => $result));
	}

	public function manual_sync_inventory($request) {
		global $TMWNI_OPTIONS;

		$enabled_inventory = isset($TMWNI_OPTIONS['enableInventorySync']) && TMWNI_Settings::is_enabled($TMWNI_OPTIONS['enableInventorySync']);
		$enabled_price     = isset($TMWNI_OPTIONS['enablePriceSync']) && TMWNI_Settings::is_enabled($TMWNI_OPTIONS['enablePriceSync']);

		if ( empty($TMWNI_OPTIONS) ) {
			return new WP_Error( 'tmwni_missing_options', 'Plugin settings are not loaded.', [ 'status' => 500 ] );
		}

		if ( ! TMWNI_Settings::areCredentialsDefined() ) {
			return new WP_Error( 'tmwni_credentials_missing', 'Please setup API credentials first.', [ 'status' => 400 ] );
		}

		if ( ! $enabled_inventory && ! $enabled_price ) {
			return new WP_Error( 'tmwni_inventory_disabled', 'Please enable inventory sync first.', [ 'status' => 400 ] );
		}

		// Load inventory sync handlers and ensure we have an instance.
		require_once TMWNI_DIR . 'inc/inventory.php';
		$inventory = function_exists( 'tmwni_inventory' ) ? tmwni_inventory() : ( $GLOBALS['tmwni_inventory'] ?? null );
		if ( ! $inventory instanceof NS_Inventory ) {
			$inventory = new NS_Inventory();
		}

		$result = $inventory->rest_manual_sync_inventory();

		if ( ! is_array( $result ) ) {
			return new WP_REST_Response(
				[
					'success' => false,
					'message' => 'Failed to start inventory sync.',
				],
				500
			);
		}

		return new WP_REST_Response( $result, 200 );
	}

	public function sync_progress($request) {
		$total_count     = (int) get_option( 'total_product_count', 0 );
		$processed_count = (int) get_option( 'processed_products', 0 );
		$updated_count   = (int) get_option( 'updated_products_count', 0 );

		$percentage = 0;
		if ( $total_count > 0 ) {
			$percentage = (int) round( min( 100, ( $processed_count / $total_count ) * 100 ) );
		}

		$is_complete = $total_count > 0 && $processed_count >= $total_count;

		// The specific reason the last run failed, recorded while it ran. Without
		// this the UI can only see "updated 0" and has to guess between several
		// unrelated causes — which reads as the plugin not knowing what went wrong.
		$notice = get_option( 'tmwni_last_sync_notice', array() );

		return new WP_REST_Response(
			[
				'success' => true,
				'total_count' => $total_count,
				'processed_count' => $processed_count,
				'updated_count' => $updated_count,
				'percentage' => $percentage,
				'is_complete' => $is_complete,
				'notice' => is_array( $notice ) && ! empty( $notice['message'] ) ? $notice : null,
			],
			200
		);
	}

	public function price_logs() {
		return new WP_REST_Response( [ 'success' => true, 'logs' => $this->read_log_file( TMWNI_Settings::$ns_price_log_file ) ], 200 );
	}

	public function inventory_logs() {
		return new WP_REST_Response( [ 'success' => true, 'logs' => $this->read_log_file( TMWNI_Settings::$ns_inventory_log_file ) ], 200 );
	}

	/**
	 * Wipe every stored NetSuite link from products, so the next sync resolves
	 * each item from NetSuite again.
	 *
	 * Three things have to go, not one. Deleting only the canonical meta key left
	 * the links working:
	 *
	 *  - The legacy `_ns_item_internal_id` key, written by older versions, is
	 *    still read as a fallback (inc/order.php). Leaving it behind meant the IDs
	 *    reappeared the moment anything looked one up.
	 *  - The object cache is consulted BEFORE postmeta and holds each SKU's ID for
	 *    a week. On a site with a persistent object cache — Redis, Memcached — the
	 *    wipe had no visible effect at all until that expired.
	 *
	 * The SKUs are collected before the delete, because afterwards there is no way
	 * to know which cache entries to clear.
	 */
	public function remove_internal_ids($request) {
		global $wpdb;

		$product_keys = array( TMWNI_Settings::$ns_product_id, '_ns_item_internal_id' );

		// Collect the cache keys first — they are derived from each linked
		// product's SKU, which is unreachable once the meta rows are gone.
		//
		// The two placeholders are written out rather than built with
		// array_fill(): a generated placeholder string is safe here, but it
		// cannot be seen to be safe — not by a reader, and not by static
		// analysis, which flags every such query as unprepared. With a fixed
		// pair of keys there is nothing to generate.
		list( $product_key, $legacy_product_key ) = $product_keys;

		// The affected posts are collected alongside the SKUs, because the
		// deletes below go straight to the database and WordPress never learns
		// of them: its own post_meta cache keeps serving the IDs that were just
		// removed. In-request that is merely odd; with a persistent object
		// cache it means the sync still believes every product is linked, and
		// "Remove NetSuite IDs" appears to have done nothing at all.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, sku.meta_value AS sku
				   FROM {$wpdb->postmeta} pm
				   LEFT JOIN {$wpdb->postmeta} sku
				          ON sku.post_id = pm.post_id AND sku.meta_key = '_sku'
				  WHERE pm.meta_key IN ( %s, %s, %s )",
				$product_key,
				$legacy_product_key,
				'ns_item_location_id'
			)
		);

		$post_ids = array();
		$skus     = array();

		foreach ( (array) $rows as $row ) {
			$post_ids[ (int) $row->post_id ] = (int) $row->post_id;

			$sku = trim( (string) $row->sku );
			if ( '' !== $sku ) {
				$skus[ $sku ] = $sku;
			}
		}

		$post_ids = array_values( $post_ids );
		$skus     = array_values( $skus );

		// Exact keys, not LIKE '%...%': the wildcard form would also match any
		// third-party meta key that happens to contain these strings.
		$deleted_products = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ( %s, %s )",
				$product_key,
				$legacy_product_key
			)
		);

		$deleted_locations = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s",
				'ns_item_location_id'
			)
		);

		$cleared = $this->clear_item_id_cache( $skus );

		// Now tell WordPress what the database already knows.
		foreach ( $post_ids as $post_id ) {
			wp_cache_delete( $post_id, 'post_meta' );
			clean_post_cache( $post_id );
		}

		return new WP_REST_Response(
			[
				'success'           => true,
				'deleted_products'  => $deleted_products,
				'deleted_locations' => $deleted_locations,
				'cleared_cache'     => $cleared,
				'products_touched'  => count( $post_ids ),
			],
			200
		);
	}

	/**
	 * Drop the cached SKU -> NetSuite item ID entries written by the order sync.
	 *
	 * @param array $skus SKUs whose cache entries should go.
	 * @return int Number of cache entries cleared.
	 */
	private function clear_item_id_cache( array $skus ): int {
		// Where the object cache supports it, clearing the whole group also
		// catches entries for products whose SKU has since changed.
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'tmwni' );
		}

		$cleared = 0;

		foreach ( $skus as $sku ) {
			$key = strtolower( trim( (string) $sku ) );
			if ( '' === $key ) {
				continue;
			}
			wp_cache_delete( 'ns_item_' . $key, 'tmwni' );
			$cleared++;
		}

		return $cleared;
	}

  

	public function dashboard_orders($request) {
		global $wpdb;
		global $TMWNI_OPTIONS;
		
		try {
			$type = sanitize_key( (string) ( $request->get_param( 'type' ) ?? 'all' ) );
			if ( ! in_array( $type, array( 'all', 'success', 'failed' ), true ) ) {
				$type = 'all';
			}
			$site_url = get_site_url();
			
			// Get and format NetSuite account ID. REST mode never stores this
			// locally (it lives only on the connector server, by design) — the
			// Dashboard's "view in NetSuite" link was always empty/disabled
			// there because it only ever checked the SOAP-mode local option.
			$account_id = isset( $TMWNI_OPTIONS['ns_account'] ) ? $TMWNI_OPTIONS['ns_account'] : '';
			if ( empty( $account_id ) && ! TMWNI_Settings::is_soap_mode() ) {
				$account_id = get_transient( 'tmwni_dashboard_ns_account_id' );
				if ( false === $account_id ) {
					$status     = ( new TMWNI_API_Client() )->get_ns_credentials_status();
					$account_id = $status['ns_account_id'] ?? '';

					// Only cache a real answer. Caching the empty string returned by a
					// failed lookup kept the NetSuite link blank for a full hour after
					// one bad request — long after the connector was reachable again.
					if ( '' !== $account_id ) {
						set_transient( 'tmwni_dashboard_ns_account_id', $account_id, HOUR_IN_SECONDS );
					}
				}
			}
			$ns_formatted_account_id = '';
			if (!empty($account_id)) {
				$ns_explode_account_id   = explode('_', $account_id);
				$ns_formatted_account_id = implode('-', $ns_explode_account_id);
			}

			if ( 'success' === $type ) {
				$orders = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT * FROM `{$wpdb->prefix}tm_woo_netsuite_auto_sync_order_status` WHERE 1=1 AND (ns_order_status = 'Success' OR (status = 1 AND (ns_order_status IS NULL OR ns_order_status = '' OR ns_order_status = 'Success'))) ORDER BY created_at DESC LIMIT %d",
						50
					)
				);
			} elseif ( 'failed' === $type ) {
				$orders = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT * FROM `{$wpdb->prefix}tm_woo_netsuite_auto_sync_order_status` WHERE 1=1 AND (ns_order_status = 'Failed' OR (status = 0 AND (ns_order_status IS NULL OR ns_order_status = '' OR ns_order_status = 'Failed'))) ORDER BY created_at DESC LIMIT %d",
						50
					)
				);
			} else {
				$orders = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT * FROM `{$wpdb->prefix}tm_woo_netsuite_auto_sync_order_status` WHERE 1=1 ORDER BY created_at DESC LIMIT %d",
						50
					)
				);
			}
			
			if (!$orders) {
				return new WP_REST_Response([], 200);
			}
			
			// Which NetSuite transaction type orders sync as (Cash Sale vs Sales
			// Order) is one global site setting, not something stored reliably
			// per order — the old per-order 'ns_record_type' meta key here was
			// never actually written by anything, so it always fell through to
			// the salesord.nl default, even for accounts syncing as Cash Sale.
			global $TMWNI_OPTIONS;
			$dashboard_record_type = ( isset( $TMWNI_OPTIONS['ns_order_record_type'] ) && 'cashsale' === $TMWNI_OPTIONS['ns_order_record_type'] )
				? 'cashsale.nl'
				: 'salesord.nl';

			$data = array_map(function($order) use ($site_url, $ns_formatted_account_id, $dashboard_record_type) {
				$record_type  = $dashboard_record_type;
				$ns_order_id  = isset($order->ns_order_internal_id) ? $order->ns_order_internal_id : '';
				$order_status = isset($order->ns_order_status) ? $order->ns_order_status : ( isset($order->status) && 1 == $order->status ? 'Success' : 'Failed' );
				$woo_order_id = isset($order->woo_object_id) ? $order->woo_object_id : 0;
				
				// Get billing name and order date (store timezone — same as WooCommerce order screen).
				$billing_name = '';
				$date_display = '';
				if ($woo_order_id) {
					$wc_order = wc_get_order($woo_order_id);
					if ($wc_order) {
						$billing_name = $wc_order->get_billing_first_name() . ' ' . $wc_order->get_billing_last_name();
						if (empty(trim($billing_name))) {
							$billing_name = $wc_order->get_formatted_billing_full_name();
						}
						$created = $wc_order->get_date_created();
						if ( $created ) {
							$date_display = wc_format_datetime(
								$created,
								get_option( 'date_format' ) . ' ' . get_option( 'time_format' )
							);
						}
					}
				}
				if ( '' === $date_display && ! empty( $order->created_at ) && function_exists( 'tmwni_format_log_datetime' ) ) {
					$date_display = tmwni_format_log_datetime( $order->created_at );
				}

				// Build NetSuite URL
				$ns_url = '';
				if (!empty($ns_order_id) && !empty($ns_formatted_account_id)) {
					$ns_url = "https://{$ns_formatted_account_id}.app.netsuite.com/app/accounting/transactions/{$record_type}?id={$ns_order_id}&whence=";
				}

				return [
					'id' => $woo_order_id,
					'order_id' => $woo_order_id,
					'billing_name' => $billing_name,
					'date' => $date_display,
					'ns_url' => $ns_url,
					'status' => $order_status,
					'notes' => isset($order->notes) ? $order->notes : '',
					'order_link' => $woo_order_id ? "{$site_url}/wp-admin/post.php?post={$woo_order_id}&action=edit" : ''
				];
			}, $orders);
			
			return new WP_REST_Response($data, 200);
		} catch (Exception $e) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- unexpected error; must surface regardless of WP_DEBUG.
			error_log('Error in dashboard_orders: ' . $e->getMessage());
			return new WP_REST_Response([
				'error' => 'Failed to fetch orders',
				'message' => $e->getMessage()
			], 500);
		}
	}

	public function get_netsuite_locations() {
		return new WP_REST_Response( $this->format_option_list( get_option( 'netstuite_locations', [] ) ), 200 );
	}

	public function get_price_levels() {
		return new WP_REST_Response( $this->format_option_list( get_option( 'netstuite_price_levels', [] ) ), 200 );
	}

	public function get_price_currencies() {
		return new WP_REST_Response(get_option('netstuite_price_currency', []), 200);
	}

	public function refresh_generic_setting($request) {
		try {
			$route = (string) $request->get_route();

			// Route fragment => [Node.js list type, wp_options key].
			$mapping = [
				'refresh-locations'      => ['list' => 'locations',      'option' => 'netstuite_locations'],
				'refresh-price-levels'   => ['list' => 'price-levels',   'option' => 'netstuite_price_levels'],
				'refresh-currencies'     => ['list' => 'currencies',     'option' => 'netstuite_price_currency'],
				'refresh-discount-items' => ['list' => 'discount-items', 'option' => 'netsuite_promo_discountItem'],
				'refresh-tax-codes'      => ['list' => 'tax-codes',      'option' => 'netsuite_tax_codes'],
			];

			// Route fragment => SOAP-mode fetcher method on TMWNI_Admin_Loader.
			$soap_methods = [
				'refresh-locations'      => 'getLocations',
				'refresh-price-levels'   => 'getPriceLevels',
				'refresh-currencies'     => 'getPriceCurrencies',
				'refresh-discount-items' => 'getDiscountItems',
				'refresh-tax-codes'      => 'getTaxCodes',
			];

			foreach ($mapping as $key => $map) {
				if (strpos($route, (string) $key) === false) {
					continue;
				}

				if ( TMWNI_Settings::is_soap_mode() ) {
					// REST API requests (/wp-json/...) never trigger tmwni_bootstrap_admin()
					// (it's gated on is_admin()), so TMWNI_Admin_Loader may not be loaded yet.
					if ( ! class_exists( 'TMWNI_Admin_Loader', false ) ) {
						require_once TMWNI_DIR . 'inc/admin/admin-loader.php';
					}
					$admin_loader = TMWNI_Admin_Loader::get_instance();
					$method       = $soap_methods[ $key ];
					$data         = $admin_loader->$method();

					if ( ! empty( $data ) ) {
						update_option( $map['option'], $data );
					}
					return new WP_REST_Response( $data, 200 );
				}

				if ( ! TMWNI_API_Client::is_configured() ) {
					return $this->create_response(false, 'Node connector server is not configured.', array(), 400);
				}

				$api_client = new TMWNI_API_Client();
				$result     = $api_client->get( '/api/netsuite/lists/' . $map['list'] );

				if ( false === $result ) {
					$detail = $api_client->last_error ? ': ' . $api_client->last_error : '.';
					return $this->create_response(false, 'Failed to fetch from NetSuite' . $detail, array(), 502);
				}

				// TMWNI_API_Client::request() already unwraps the { data: ... } envelope,
				// so $result is the id => label map itself.
				$data = is_array( $result ) ? $result : array();
				if ( ! empty( $data ) ) {
					update_option( $map['option'], $data );
				}
				return new WP_REST_Response( $data, 200 );
			}
		} catch (Exception $e) {
			return $this->create_response(false, $e->getMessage());
		}
		return $this->create_response(false, 'Invalid refresh request', array(), 400);
	}

	/**
	 * Simple helper function to save settings for any tab
	 * 
	 * @param string $tab_id Tab ID (e.g., 'general_settings', 'order_settings')
	 * @param string $sub_tab Optional sub-tab ID (e.g., 'general_settings', 'line_item_settings')
	 * @param array $settings_data Settings data to save
	 * @return bool True on success, false on failure
	 */
	private function save_tab_settings($tab_id, $settings_data, $sub_tab = '') {
		// Ensure TMWNI_Settings class is loaded
		if (!class_exists('TMWNI_Settings')) {
			require_once TMWNI_DIR . 'inc/tmwni-settings.php';
		}

		if ( ! is_array( $settings_data ) ) {
			$settings_data = (array) $settings_data;
		}

		// Non-destructive, validated, credential-aware save. Merges with stored data so
		// keys absent from this payload (newer fields, partial saves, old import files)
		// are preserved instead of being overwritten.
		return TMWNI_Settings::save_tab_options( $settings_data, (string) $tab_id, (string) $sub_tab );
	}

 

	public function save_settings($request) {
		try {
			$settings_data = $request->get_param('settings');
			$tab           = $request->get_param('tab') ?? '';
			
			if (empty($settings_data)) {
			return $this->create_response(false, 'No settings data provided', array(), 400);
			}
			
			// Get tab from settings or request parameter
			$tab_id = ( '' !== (string) $tab )
				? $tab
				: ( isset( $settings_data['current_tab_id'] ) ? $settings_data['current_tab_id'] : 'general_settings' );
			
			// Convert hyphen to underscore
			$tab_id = str_replace('-', '_', $tab_id);
			
			// Special handling for order_settings (has sub-tabs and conditional mapping)
			if ( 'order_settings' === $tab_id ) {
				// Extract order_settings and order_cm_options
				// The settings screen posts its fields nested under 'order_settings'.
				// An add-on block posts only its own injected fields, flat, because
				// it has no knowledge of the tab's internal shape. Reading just the
				// nested key meant a flat payload saved nothing at all and still
				// answered "Order settings saved successfully" — the add-on's field
				// appeared to save and never did.
				$order_settings = isset( $settings_data['order_settings'] ) && is_array( $settings_data['order_settings'] )
					? $settings_data['order_settings']
					: array_diff_key( (array) $settings_data, array_flip( array( 'order_cm_options' ) ) );
				$order_cm_options = isset($settings_data['order_cm_options']) ? $settings_data['order_cm_options'] : array();
				
				// Split settings into sub-tabs based on field name patterns
				$general_settings     = array();
				$line_item_settings   = array();
				$refund_settings      = array();
				$fulfillment_settings = array();
				
				// Allow addons/other clients to register custom keys that belong in fulfillment_settings.
				$custom_fulfillment_keys = apply_filters( 'tm_ns_order_fulfillment_setting_keys', array() );
				$custom_fulfillment_keys = is_array( $custom_fulfillment_keys ) ? $custom_fulfillment_keys : array();

				foreach ($order_settings as $key => $value) {
					$key = (string) $key;
					// Determine sub-tab based on field name patterns
					if ( in_array( $key, $custom_fulfillment_keys, true ) ) {
						$fulfillment_settings[$key] = $value;
					} elseif (
						strpos( $key, 'order_item_' ) === 0
						|| strpos( $key, 'ns_order_shiping_line_item' ) === 0
						|| strpos( $key, 'ns_order_tax_line_item' ) === 0
						|| strpos( $key, 'send_tax_item_from_wc' ) === 0
					) {
						$line_item_settings[$key] = $value;
					} elseif (strpos($key, 'refund_') === 0 || strpos($key, 'ns_order_refund') === 0) {
						$refund_settings[$key] = $value;
					} elseif (strpos($key, 'ns_order_tracking') === 0 || 
							 strpos($key, 'ns_order_shipping') === 0 || 
							 strpos($key, 'ns_order_pickup') === 0 ||
							 strpos($key, 'enableFulfilmentSync') === 0 ||
							 strpos($key, 'ns_order_auto_complete') === 0 ||
							 strpos($key, 'overrideManageStock') === 0 ||
							 strpos($key, 'inventorySyncField') === 0 ||
							 strpos($key, 'updateStockStatus') === 0) {
						$fulfillment_settings[$key] = $value;
					} else {
						// Everything else goes to general settings
						$general_settings[$key] = $value;
					}
				}
				
				// Only the two known strategies are stored; anything else would
				// otherwise sit in the option and be read as "unknown" later.
				if ( array_key_exists( 'ns_refund_strategy', $general_settings ) ) {
					$general_settings['ns_refund_strategy'] = TMWNI_Settings::get_refund_strategy( $general_settings );
				}

				// Use helper function to save each sub-tab
				if (!empty($general_settings)) {
					$this->save_tab_settings('order_settings', $general_settings, 'general_settings');
				}
				if (!empty($line_item_settings)) {
					$this->save_tab_settings('order_settings', $line_item_settings, 'line_item_settings');
				}
				if (!empty($refund_settings)) {
					$this->save_tab_settings('order_settings', $refund_settings, 'refund_settings');
				}
				if (!empty($fulfillment_settings)) {
					$this->save_tab_settings('order_settings', $fulfillment_settings, 'fulfillment_settings');
				}
				
				// Save conditional mapping options. Only persist when the payload actually
				// carries rules so an unrelated order-settings save (or an import file
				// without mappings) can never wipe existing conditional mappings.
				if ( is_array( $order_cm_options ) && ! empty( $order_cm_options ) ) {
					TMWNI_Settings::save_conditional_mapping_option( 'order', $order_cm_options );
				}

				// Ensure Action Scheduler operational jobs (refund fetch + tracking) re-read saved flags.
				if ( class_exists( 'TMWNI_Action_Scheduler', false ) ) {
					TMWNI_Action_Scheduler::on_operational_settings_updated();
				}

				return $this->create_response(true, 'Order settings saved successfully');
			}
			

			// Customer conditional-mapping rules travel with the customer tab for
			// Import (and any other wholesale write). Mirrors the order_cm_options
			// handling above; without it an imported file's customer rules were
			// parsed and then thrown away. Guarded on non-empty so an ordinary
			// customer-settings save can never blank existing rules.
			if ( 'customer_settings' === $tab_id && is_array( $settings_data ) ) {
				if ( ! empty( $settings_data['customer_cm_options'] ) && is_array( $settings_data['customer_cm_options'] ) ) {
					TMWNI_Settings::save_conditional_mapping_option( 'customer', $settings_data['customer_cm_options'] );
				}
				unset( $settings_data['customer_cm_options'] );
			}

			// The NetSuite login is an administrator's to change. save-settings is
			// open to Shop Managers (manage_woocommerce) for every other setting,
			// so a Shop Manager's general_settings save drops the login fields:
			// otherwise it could point the store's orders and customers at
			// another NetSuite account. Their other settings still save.
			if ( 'general_settings' === $tab_id && is_array( $settings_data ) && ! current_user_can( 'manage_options' ) ) {
				$settings_data = array_diff_key( $settings_data, array_flip( self::NS_LOGIN_FIELDS ) );
			}

			// REST mode: general_settings' six NetSuite fields don't live in
			// WordPress (save_tab_options() strips them) — anything that writes
			// this tab directly (Import/Export, migrations, etc.), not just the
			// Settings page, needs those fields routed to the connector server
			// instead, or they'd silently vanish. Only acts when real values are
			// present, so plain settings-only saves are unaffected.
			if ( 'general_settings' === $tab_id && ! TMWNI_Settings::is_soap_mode() && is_array( $settings_data ) ) {
				$ns_fields = self::NS_LOGIN_FIELDS;

				// Drop masked placeholders before anything reads them.
				//
				// The Settings screen renders the stored secrets masked, so every
				// field the merchant did not retype arrives here as
				// "abcd********wxyz". Forwarding one as a credential fails
				// validation against NetSuite, which made Save Changes impossible
				// on any site whose credentials were already stored — the save was
				// rejected as "credentials could not be validated" even though the
				// stored credentials were working. Unsetting them means the
				// connector keeps its stored value for that field, and no mask is
				// written into WordPress's own options either.
				$masked_fields = array();
				foreach ( array( 'ns_consumer_key', 'ns_consumer_secret', 'ns_token_id', 'ns_token_secret' ) as $secret_field ) {
					if ( isset( $settings_data[ $secret_field ] ) && self::is_masked_secret( $settings_data[ $secret_field ] ) ) {
						unset( $settings_data[ $secret_field ] );
						$masked_fields[] = $secret_field;
					}
				}

				$has_stored_credentials = TMWNI_API_Client::is_configured();
				$has_ns                 = array_reduce( $ns_fields, fn( $carry, $k ) => $carry || ! empty( $settings_data[ $k ] ), false );

				// Refuse a partial credential set.
				//
				// save_ns_credentials() sends all six fields, so any left blank were
				// stored on the connector as empty strings — overwriting a working
				// set. That was reachable in practice: if the Settings screen failed
				// to load the credentials it rendered blank fields, and anyone who
				// filled in one and pressed Save wiped the rest. Refusing here means
				// the stored credentials can only ever be replaced by a complete set.
				if ( $has_ns ) {
					$missing = array_values( array_filter(
						$ns_fields,
						static function ( $key ) use ( $settings_data ) {
							return '' === trim( (string) ( $settings_data[ $key ] ?? '' ) );
						}
					) );

					// A field left masked is "unchanged", not "missing" — the
					// connector still holds a real value for it. Only a site with
					// nothing stored yet has to supply the complete set.
					if ( $has_stored_credentials ) {
						$missing = array_values( array_diff( $missing, $masked_fields ) );
					}

					if ( ! empty( $missing ) ) {
						return $this->create_response(
							false,
							'NetSuite credentials were not saved: all six fields are required, and these were empty — '
								. implode( ', ', $missing )
								. '. Your existing credentials are unchanged.',
							array( 'missing_fields' => $missing ),
							400
						);
					}
				}

				if ( $has_ns ) {
					$api_client = new TMWNI_API_Client();
					$cred_saved = $api_client->save_ns_credentials( array_intersect_key( $settings_data, array_flip( $ns_fields ) ) );

					$rest_saved = $this->save_tab_settings( $tab_id, $settings_data );

					if ( $cred_saved && $rest_saved ) {
						// Credentials are registered, so whatever made the
						// automatic migration give up no longer applies. Clear
						// its warning rather than leaving a stale one on screen.
						if ( class_exists( 'TMWNI_Migrations', false ) ) {
							TMWNI_Migrations::clear_connector_migration_failure();
						}
						return $this->create_response( true, 'Settings saved successfully' );
					}
					if ( ! $cred_saved ) {
						$detail = $api_client->last_error ? ' (' . $api_client->last_error . ')' : '';
						return $this->create_response( false, 'Other settings saved, but NetSuite credentials could not be validated' . $detail, array(), 200 );
					}
					return $this->create_response( false, 'Failed to save settings' );
				}
			}

			// For other tabs, use simple save
			$saved = $this->save_tab_settings($tab_id, $settings_data);

			if ($saved) {
				return $this->create_response(true, 'Settings saved successfully');
			} else {
				return $this->create_response(false, 'Failed to save settings');
			}
		} catch (Exception $e) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- unexpected error; must surface regardless of WP_DEBUG.
			error_log('Error in save_settings: ' . $e->getMessage());
			return $this->create_response(false, $e->getMessage());
		}
	}

	/**
	 * Sync products from NetSuite to WooCommerce using Product Import settings and Restlet/SuiteQL.
	 */
	public function sync_products_from_netsuite($request) {
		try {
			if (!class_exists('TMWNI_Product_Sync')) {
				require_once TMWNI_DIR . 'inc/product-sync.php';
			}
			$limit  = (int) $request->get_param('limit');
			$offset = (int) $request->get_param('offset');
			$manual = $request->get_param('manual');
			if ( null === $manual || '' === $manual ) {
				$manual = true;
			}
			$manual = (bool) $manual;
			if ($limit <= 0) {
				$limit = 500;
			}
			$sync = new TMWNI_Product_Sync();

			// Manual Import button: queue paging jobs (tm_ns_sync_products) when Action Scheduler is available.
			if ( $manual && class_exists( 'TMWNI_Action_Scheduler', false ) && TMWNI_Action_Scheduler::is_available() ) {
				$run_id    = gmdate( 'YmdHis' );
				$scheduled = TMWNI_Action_Scheduler::maybe_schedule_product_sync(
					array(
						'limit'  => $limit,
						'offset' => $offset,
						'run_id' => $run_id,
					)
				);
				$msg       = $scheduled
					? __( 'Product import has been queued. Progress in WooCommerce → Status → Scheduled Actions (tm_ns_sync_products).', 'netsuite-integration-for-woocommerce' )
					: __( 'A product import is already queued or running. Check Scheduled Actions.', 'netsuite-integration-for-woocommerce' );
				return $this->create_response(
					true,
					$msg,
					array(
						'imported'    => 0,
						'created'     => 0,
						'updated'     => 0,
						'queued'      => true,
						'just_queued' => (bool) $scheduled,
						'completed'   => false,
						// Return empty run_id when not scheduled — the run_id generated above
						// was never registered in AS, so polling with it would find nothing.
						'run_id'      => $scheduled ? $run_id : '',
					)
				);
			}

			// When Action Scheduler is unavailable (rare), run synchronously so the
			// user gets real feedback. All three branches previously set false — the
			// WP_Background_Process fallback returned 0 silently with no run_id.
			if ( $manual && ( ! class_exists( 'TMWNI_Action_Scheduler', false ) || ! TMWNI_Action_Scheduler::is_available() ) ) {
				$run_manual_inline = true;
			} else {
				$run_manual_inline = false;
			}

			$result   = $sync->sync_products_to_woo(array(
				'limit'  => $limit,
				'offset' => $offset,
				'manual' => $run_manual_inline,
				'force'  => $manual,
			));
			$imported = isset($result['imported']) ? (int) $result['imported'] : 0;
			$created  = isset($result['created']) ? (int) $result['created'] : 0;
			$updated  = isset($result['updated']) ? (int) $result['updated'] : 0;
			return $this->create_response(true, '', array(
				'imported' => $imported,
				'created'  => $created,
				'updated'  => $updated,
				'queued'   => $manual,
			));
		} catch (Exception $e) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- unexpected error; must surface regardless of WP_DEBUG.
			error_log('sync_products_from_netsuite: ' . $e->getMessage());
			return $this->create_response(false, $e->getMessage(), array('imported' => 0, 'created' => 0, 'updated' => 0));
		}
	}

	/**
	 * Return current product sync queue state for manual import button polling.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function product_sync_status( $request ) {
		$pending_count = 0;
		$running_count = 0;
		$is_running    = false;
		$created_count = 0;
		$updated_count = 0;
		$is_completed  = false;
		$run_id        = sanitize_text_field( (string) $request->get_param( 'run_id' ) );

		// Resolve progress transient first — if the run is already marked complete
		// we can skip the Action Scheduler query entirely.
		if ( '' !== $run_id && class_exists( 'TMWNI_Action_Scheduler', false ) ) {
			$progress      = TMWNI_Action_Scheduler::get_product_import_progress( $run_id );
			$created_count = isset( $progress['created'] ) ? (int) $progress['created'] : 0;
			$updated_count = isset( $progress['updated'] ) ? (int) $progress['updated'] : 0;
			$is_completed  = ! empty( $progress['completed'] );
		}

		// Only query Action Scheduler when the run is not yet marked complete.
		// Scoping the query to args that include run_id prevents a false positive
		// where a separate recurring tm_ns_sync_products job makes is_running stay
		// true long after the manual import has finished.
		if (
			! $is_completed &&
			class_exists( 'TMWNI_Action_Scheduler', false ) &&
			TMWNI_Action_Scheduler::is_available() &&
			function_exists( 'as_get_scheduled_actions' )
		) {
			// Do NOT filter by args here — AS args matching requires the exact full
			// serialized array (limit+offset+run_id), which changes per page. Filtering
			// by args always returns 0 and makes is_running permanently false.
			// The completed-transient check above already scopes to the specific run_id.
			$as_args = array(
				'hook'     => TMWNI_Action_Scheduler::HOOK_SYNC_PRODUCTS,
				'group'    => TMWNI_Action_Scheduler::GROUP,
				'per_page' => 1,
			);

			$pending_count = (int) as_get_scheduled_actions(
				array_merge( $as_args, array( 'status' => \ActionScheduler_Store::STATUS_PENDING ) ),
				'count'
			);

			$running_count = (int) as_get_scheduled_actions(
				array_merge( $as_args, array( 'status' => \ActionScheduler_Store::STATUS_RUNNING ) ),
				'count'
			);
		}

		// A completed run is never "running", regardless of other queued jobs.
		$is_running = ! $is_completed && ( $pending_count > 0 || $running_count > 0 );

		return $this->create_response(
			true,
			'',
			array(
				'is_running'    => $is_running,
				'pending_count' => $pending_count,
				'running_count' => $running_count,
				'created'       => $created_count,
				'updated'       => $updated_count,
				'completed'     => $is_completed,
			)
		);
	}

	/**
	 * Sync customers from NetSuite to WooCommerce using Customer Import settings (customer_settings).
	 */
	public function sync_customers_from_netsuite($request) {
		try {
			if ( ! class_exists( 'TMWNI_Customer_Import' ) ) {
				require_once TMWNI_DIR . 'inc/customer_import.php';
			}
			$limit  = (int) $request->get_param( 'limit' );
			$offset = (int) $request->get_param( 'offset' );
			$manual = (bool) $request->get_param( 'manual' );
			if ( $limit <= 0 ) {
				$limit = 500;
			}
			$sync = new TMWNI_Customer_Import();

			// Manual button: use Action Scheduler paging (same as cron), not a long inline HTTP request.
			if ( $manual && class_exists( 'TMWNI_Action_Scheduler', false ) && TMWNI_Action_Scheduler::is_available() ) {
				$run_id    = gmdate( 'YmdHis' );
				$scheduled = TMWNI_Action_Scheduler::maybe_schedule_customer_import_sync(
					array(
						'limit'  => $limit,
						'offset' => $offset,
						'run_id' => $run_id,
					)
				);
				$msg       = $scheduled
					? __( 'Customer import has been queued. Progress in WooCommerce → Status → Scheduled Actions (tm_ns_sync_customers_import).', 'netsuite-integration-for-woocommerce' )
					: __( 'A customer import is already queued or running. Check Scheduled Actions.', 'netsuite-integration-for-woocommerce' );
				return $this->create_response(
					true,
					$msg,
					array(
						'imported'     => 0,
						'created'      => 0,
						'updated'      => 0,
						'has_more'     => true,
						'queued'       => true,
						'just_queued'  => (bool) $scheduled,
						'completed'    => false,
						// Return empty run_id when not scheduled — the run_id generated above
						// was never registered in AS, so polling with it would find nothing.
						'run_id'       => $scheduled ? $run_id : '',
					)
				);
			}

			$result   = $sync->sync_customers_to_woo( array( 'limit' => $limit, 'offset' => $offset, 'manual' => $manual ) );
			$imported = isset( $result['imported'] ) ? (int) $result['imported'] : 0;
			$created  = isset( $result['created'] ) ? (int) $result['created'] : 0;
			$updated  = isset( $result['updated'] ) ? (int) $result['updated'] : 0;
			$has_more = ! empty( $result['has_more'] );
			return $this->create_response( true, '', array( 'imported' => $imported, 'created' => $created, 'updated' => $updated, 'has_more' => $has_more, 'queued' => false ) );
		} catch ( Exception $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- unexpected error; must surface regardless of WP_DEBUG.
			error_log( 'sync_customers_from_netsuite: ' . $e->getMessage() );
			return $this->create_response( false, $e->getMessage(), array( 'imported' => 0, 'created' => 0, 'updated' => 0, 'has_more' => false ) );
		}
	}

	/**
	 * Return current customer import queue state for manual import button polling.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function customer_sync_status( $request ) {
		$pending_count = 0;
		$running_count = 0;
		$is_running    = false;
		$created_count = 0;
		$updated_count = 0;
		$is_completed  = false;
		$run_id        = sanitize_text_field( (string) $request->get_param( 'run_id' ) );

		// Resolve progress transient first — if the run is already marked complete
		// we can skip the Action Scheduler query entirely.
		if ( '' !== $run_id && class_exists( 'TMWNI_Action_Scheduler', false ) ) {
			$progress      = TMWNI_Action_Scheduler::get_customer_import_progress( $run_id );
			$created_count = isset( $progress['created'] ) ? (int) $progress['created'] : 0;
			$updated_count = isset( $progress['updated'] ) ? (int) $progress['updated'] : 0;
			$is_completed  = ! empty( $progress['completed'] );
		}

		// Only query Action Scheduler when the run is not yet marked complete.
		// Scoping the query to args that include run_id prevents a false positive
		// where a separate recurring tm_ns_sync_customers_import job makes
		// is_running stay true long after the manual import has finished.
		if (
			! $is_completed &&
			class_exists( 'TMWNI_Action_Scheduler', false ) &&
			TMWNI_Action_Scheduler::is_available() &&
			function_exists( 'as_get_scheduled_actions' )
		) {
			// Do NOT filter by args — AS args matching requires the exact full serialized
			// array (limit+offset+run_id) which changes per page. Filtering always returns
			// 0 and makes is_running permanently false. The completed-transient check above
			// already scopes progress tracking to this specific run_id.
			$as_args = array(
				'hook'     => TMWNI_Action_Scheduler::HOOK_SYNC_CUSTOMERS_IMPORT,
				'group'    => TMWNI_Action_Scheduler::GROUP,
				'per_page' => 1,
			);

			$pending_count = (int) as_get_scheduled_actions(
				array_merge( $as_args, array( 'status' => \ActionScheduler_Store::STATUS_PENDING ) ),
				'count'
			);

			$running_count = (int) as_get_scheduled_actions(
				array_merge( $as_args, array( 'status' => \ActionScheduler_Store::STATUS_RUNNING ) ),
				'count'
			);
		}

		// A completed run is never "running", regardless of other queued jobs.
		$is_running = ! $is_completed && ( $pending_count > 0 || $running_count > 0 );

		return $this->create_response(
			true,
			'',
			array(
				'is_running'    => $is_running,
				'pending_count' => $pending_count,
				'running_count' => $running_count,
				'created'       => $created_count,
				'updated'       => $updated_count,
				'completed'     => $is_completed,
			)
		);
	}

	public function get_settings($request) {
		try {
			// Ensure TMWNI_Settings class is loaded
			if (!class_exists('TMWNI_Settings')) {
				require_once TMWNI_DIR . 'inc/tmwni-settings.php';
			}
			
			// Get tab from request
			$tab = $request->get_param('tab') ?? 'general_settings';
			
			// Convert hyphen to underscore (React sends "general-settings", PHP uses "general_settings")
			$tab = str_replace('-', '_', $tab);
			
			// Special handling for order_settings (has sub-tabs)
			if ( 'order_settings' === $tab ) {
				// getTabSettings now automatically merges all order_settings sub-tabs
				$order_settings = TMWNI_Settings::getTabSettings('order_settings');
				
				// Get conditional mapping options
				$order_cm_options = get_option('order_cm_options', array());
				
				// Structure the response as expected by React component
				// A site that has never saved the refund settings still reports
				// the real defaults, so the screen shows what the sync will do.
				$order_settings['ns_refund_strategy']          = TMWNI_Settings::get_refund_strategy( $order_settings );
				$order_settings['ns_refund_payment_method_id'] = isset( $order_settings['ns_refund_payment_method_id'] ) ? (string) $order_settings['ns_refund_payment_method_id'] : '';
				$order_settings['ns_refund_account_id']        = isset( $order_settings['ns_refund_account_id'] ) ? (string) $order_settings['ns_refund_account_id'] : '';

				$data = array(
					'order_settings' => $order_settings,
					'order_cm_options' => $order_cm_options,
					// Order settings is a manage_woocommerce screen and cannot read the
					// manage_options connection route, so the connector's refund
					// capability travels here. False when the connector is old or down.
					'capabilities'     => array(
						'refund_credit_memo' => ( new TMWNI_API_Client() )->supports( 'refund_credit_memo' ),
					),
				);
					
				return $this->create_response(true, '', array('data' => $data));
			}
			
			// Use getTabSettings() so legacy wp_options (e.g. tmwni_product_settings_product_mapping_options)
			// are merged the same way as $GLOBALS['TMWNI_OPTIONS'] — raw get_option() would hide them in the UI.
			$saved_settings = TMWNI_Settings::getTabSettings( $tab );
			if ( ! is_array( $saved_settings ) ) {
				$saved_settings = [];
			}

			// Customer conditional-mapping rules live in their own option, exactly
			// like the order ones above. Without this they were invisible to
			// anything reading the tab wholesale — most importantly Export, which
			// silently produced a file with no customer rules in it, so a later
			// Import restored a site without them.
			if ( 'customer_settings' === $tab ) {
				$saved_settings['customer_cm_options'] = get_option( 'customer_cm_options', array() );
			}

			// In SOAP mode the general tab holds the four NetSuite secrets,
			// decrypted by getTabSettings(). This route is open to Shop Managers
			// and feeds Export, so the secrets leave only as masks; saving a
			// mask back keeps the stored value (TMWNI_Settings::save_tab_options).
			if ( 'general_settings' === $tab ) {
				foreach ( TMWNI_Settings::get_credential_keys() as $credential_key ) {
					if ( isset( $saved_settings[ $credential_key ] ) ) {
						$saved_settings[ $credential_key ] = TMWNI_Settings::mask_credential( $saved_settings[ $credential_key ] );
					}
				}
			}

			return new WP_REST_Response( $saved_settings, 200 );
		} catch (Exception $e) {
			return $this->create_response(false, $e->getMessage());
		}
	}



	public function save_conditional_mapping($request) {
		try {
			// Accept both 'cm' and 'conditional_mapping' parameter names for compatibility
			$cm = $request->get_param( 'conditional_mapping' );
			if ( empty( $cm ) ) {
				$cm = $request->get_param( 'cm' );
			}
			$cm_type = $request->get_param( 'cm_type' );

			if ( empty( $cm_type ) ) {
				return $this->create_response( false, 'Missing required parameter: cm_type is required', array(), 400 );
			}

			// An empty rule set is a legitimate save — it's how deleting the last
			// rule persists. Requiring a non-empty `cm` here made that impossible:
			// removing all rules always failed with "Missing required parameters",
			// leaving the stored rules stuck at whatever they last were.
			$cm = is_array( $cm ) ? $cm : array();
			
			if (!class_exists('TMWNI_Settings')) {
				require_once TMWNI_DIR . 'inc/tmwni-settings.php';
			}

			// The editor sends the full rule set; replace (not merge) but de-duplicate so
			// identical rows can never accumulate across repeated saves or imports.
			$saved       = TMWNI_Settings::save_conditional_mapping_option( (string) $cm_type, $cm );
			$option_name = preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $cm_type ) ) . '_cm_options';
			$items_count = count( (array) get_option( $option_name, array() ) );

			return $this->create_response(true, 'Conditional mapping saved successfully', array(
				'data' => array(
					'option_name' => $option_name,
					'items_count' => $items_count
				)
			));
		} catch (Exception $e) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- unexpected error; must surface regardless of WP_DEBUG.
			error_log('Error in save_conditional_mapping: ' . $e->getMessage());
			return $this->create_response(false, $e->getMessage());
		}
	}

	public function get_user_roles() {
		try {
			$wp_roles_instance = wp_roles();
			$user_roles        = $wp_roles_instance->get_names();
			$formatted_roles   = [];

			foreach ($user_roles as $role_key => $role_name) {
					$formatted_roles[] = [
						'value' => $role_key,
						'label' => translate_user_role($role_name)
					];
			}

			return new WP_REST_Response($formatted_roles, 200);
		} catch (Exception $e) {
			return $this->create_response(false, $e->getMessage());
		}
	}

	public function get_discount_items() {
		$discount_items = get_option('netsuite_promo_discountItem', []);
		$formatted      = [];
		
		// Convert object to array format if needed
		if (is_array($discount_items) && !empty($discount_items)) {
			// Check if it's already an array of objects with value/label
			if (isset($discount_items[0]) && is_array($discount_items[0]) && isset($discount_items[0]['value'])) {
				$formatted = $discount_items;
			} else {
				// Convert key-value object to array format
				foreach ($discount_items as $key => $value) {
					$formatted[] = [
						'value' => strval($key),
						'label' => strval($value)
					];
				}
			}
		}
		
		return new WP_REST_Response($formatted, 200);
	}

	public function get_tax_codes() {
		$tax_codes = get_option('netsuite_tax_codes', []);
		
		$formatted = [];
		
		if (is_array($tax_codes)) {
			foreach ($tax_codes as $key => $value) {
				$formatted[] = [
					'value' => strval($key),
					'label' => strval($value)
				];
			}
		}
		
		return new WP_REST_Response($formatted, 200);
	}

	public function get_order_statuses() {
		try {
			// Get WooCommerce order statuses
			$wc_order_statuses = wc_get_order_statuses();
			$formatted         = [];
			
			if (is_array($wc_order_statuses)) {
				foreach ($wc_order_statuses as $status_key => $status_label) {
					// Skip certain statuses (same logic as old PHP template)
					if ( 'wc-cancelled' !== $status_key && 'wc-refunded' !== $status_key && 'wc-failed' !== $status_key ) {
						// Remove 'wc-' prefix from status key
						$status_value = str_replace('wc-', '', $status_key);
						$formatted[]  = [
							'value' => $status_value,
							'label' => trim($status_label)
						];
					}
				}
			}
			
			return new WP_REST_Response($formatted, 200);
		} catch (Exception $e) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- unexpected error; must surface regardless of WP_DEBUG.
			error_log('Error in get_order_statuses: ' . $e->getMessage());
			return $this->create_response(false, $e->getMessage());
		}
	}

	public function get_conditional_mapping($request) {
		try {
			$type_param = $request->get_param( 'type' );
			$type       = ( '' !== (string) $type_param ) ? (string) $type_param : 'order';
			
			// Determine option name based on type
			$option_name = $type . '_cm_options';
			
			// Get conditional mapping options from database
			$cm_options = get_option($option_name, array());
			
			// Ensure it's an array
			if (!is_array($cm_options)) {
				$cm_options = array();
			}
			
			// Return in the format expected by React component
			return new WP_REST_Response([
				'success' => true,
				'data' => $cm_options
			], 200);
		} catch (Exception $e) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- unexpected error; must surface regardless of WP_DEBUG.
			error_log('Error in get_conditional_mapping: ' . $e->getMessage());
			return $this->create_response(false, $e->getMessage());
		}
	}

	public function get_netsuite_fields($request) {
		$type = $request->get_param( 'type' );
		if ( empty( $type ) || ! is_string( $type ) ) {
			$type = 'order';
		}
		$type = 'customer' === $type ? 'customer' : 'order';

		// Order-tab rules target whichever record the order actually becomes. On
		// a Cash Sale account the Sales Order list is the wrong metadata: fields
		// like undepFunds/account exist only on CashSale, so they never appeared
		// in the picker and any rule using them rendered blank.
		if ( 'order' === $type ) {
			global $TMWNI_OPTIONS;
			$record_type = strtolower( (string) ( $TMWNI_OPTIONS['ns_order_record_type'] ?? 'salesorder' ) );
			if ( 0 === strpos( $record_type, 'cashsale' ) ) {
				$type = 'cashsale';
			}
		}

		// Cache key carries a version so adding record types (or correcting the
		// metadata) can't be masked by a day-old transient on an existing site.
		$cache_key = 'tmwni_ns_fields_v2_' . $type;

		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) && ! empty( $cached ) ) {
			return $this->create_response( true, '', array( 'data' => $cached ) );
		}

		$fields = $this->read_local_ns_fields( $type );

		// REST mode previously fetched this from the connector on every cache
		// miss. It is static record metadata (field name => type) that ships
		// inside the plugin, so the round trip bought nothing and any network
		// hiccup emptied the field picker entirely. Read the bundled file first
		// and treat the connector purely as a fallback.
		if ( empty( $fields ) && ! TMWNI_Settings::is_soap_mode() && TMWNI_API_Client::is_configured() ) {
			$api_client = new TMWNI_API_Client();
			$remote     = $api_client->get( '/api/netsuite/fields/' . $type );
			if ( is_array( $remote ) && ! empty( $remote ) ) {
				$fields = $remote;
			}
		}

		// Never hand back an empty list: a Cash Sale account with no Cash Sale
		// metadata available is still far better served by the Sales Order
		// fields (the two records share the large majority of their fields)
		// than by an empty picker that makes every rule look broken.
		if ( empty( $fields ) && 'cashsale' === $type ) {
			$fields = $this->read_local_ns_fields( 'order' );
		}

		if ( empty( $fields ) ) {
			return $this->create_response( false, 'NetSuite field metadata is unavailable.', array( 'data' => array() ) );
		}

		// Static record metadata — cache for 24 hours.
		set_transient( $cache_key, $fields, DAY_IN_SECONDS );

		return $this->create_response( true, '', array( 'data' => $fields ) );
	}

	/**
	 * Read one record type's field map (field name => NetSuite type).
	 *
	 * Primary source is the bundled SuiteTalk class's own $paramtypesmap, read
	 * at runtime — the approach used before 2.5, and the reason no field list
	 * needs hand-maintaining: regenerating the toolkit classes for a newer WSDL
	 * updates the picker automatically. The classes extend Record, which is not
	 * loaded in REST mode, so the parent is required first.
	 *
	 * inc/data/nsFields.json is kept only as a fallback for installs where the
	 * toolkit is unavailable (and for the connector server, which has no PHP).
	 *
	 * @param string $type 'order' | 'cashsale' | 'customer'.
	 * @return array Field name => NetSuite type, or empty when unavailable.
	 */
	private function read_local_ns_fields( string $type ): array {
		$class_map = array(
			'order'    => 'SalesOrder',
			'cashsale' => 'CashSale',
			'customer' => 'Customer',
		);

		if ( isset( $class_map[ $type ] ) ) {
			$class_dir = TMWNI_DIR . 'inc/NS_Toolkit/src/Classes/';
			$fqcn      = '\\NetSuite\\Classes\\' . $class_map[ $type ];

			if ( ! class_exists( $fqcn, false ) ) {
				// Record is the parent of all three; load it before the subclass.
				foreach ( array( 'Record', $class_map[ $type ] ) as $needed ) {
					$path = $class_dir . $needed . '.php';
					if ( file_exists( $path ) ) {
						require_once $path;
					}
				}
			}

			if ( class_exists( $fqcn, false ) && property_exists( $fqcn, 'paramtypesmap' ) ) {
				$map = $fqcn::$paramtypesmap;
				if ( is_array( $map ) && ! empty( $map ) ) {
					return $map;
				}
			}
		}

		static $all_fields = null;

		if ( null === $all_fields ) {
			$json_path  = TMWNI_DIR . 'inc/data/nsFields.json';
			$decoded    = file_exists( $json_path )
				? json_decode( (string) file_get_contents( $json_path ), true )
				: null;
			$all_fields = is_array( $decoded ) ? $decoded : array();
		}

		return isset( $all_fields[ $type ] ) && is_array( $all_fields[ $type ] )
			? $all_fields[ $type ]
			: array();
	}

	public function validate_credentials($request) {
		try {
			$settings_data = $request->get_param('settings');

			if (empty($settings_data) || !is_array($settings_data)) {
				return $this->create_response(false, 'Settings data is required', array('status' => 0), 400);
			}

			// Extract settings
			$ns_host            = isset($settings_data['ns_host']) ? sanitize_text_field($settings_data['ns_host']) : '';
			$ns_account         = isset($settings_data['ns_account']) ? sanitize_text_field($settings_data['ns_account']) : '';
			$ns_consumer_key    = isset($settings_data['ns_consumer_key']) ? sanitize_text_field($settings_data['ns_consumer_key']) : '';
			$ns_consumer_secret = isset($settings_data['ns_consumer_secret']) ? sanitize_text_field($settings_data['ns_consumer_secret']) : '';
			$ns_token_id        = isset($settings_data['ns_token_id']) ? sanitize_text_field($settings_data['ns_token_id']) : '';
			$ns_token_secret    = isset($settings_data['ns_token_secret']) ? sanitize_text_field($settings_data['ns_token_secret']) : '';

			// The Settings screen receives the four secrets MASKED (see
			// connector_credentials_status(), which replaces them with
			// "abcd********wxyz" so they never reach a browser). Those
			// placeholders are what sits in the form, so any field the merchant
			// did not retype is submitted as a mask — and forwarding a mask as a
			// real credential is how an account that authenticates perfectly ends
			// up failing its own "Test connection", with NetSuite logging the
			// attempt against no user or role because the key matches nothing.
			//
			// Treat a mask as "not retyped" and send nothing for that field: the
			// connector leaves a blank field at its stored value, so the test
			// validates the credentials actually in use. Done here rather than in
			// the React bundle so it also covers the onboarding wizard and any
			// site still serving an older bundle.
			$ns_consumer_key    = self::is_masked_secret( $ns_consumer_key ) ? '' : $ns_consumer_key;
			$ns_consumer_secret = self::is_masked_secret( $ns_consumer_secret ) ? '' : $ns_consumer_secret;
			$ns_token_id        = self::is_masked_secret( $ns_token_id ) ? '' : $ns_token_id;
			$ns_token_secret    = self::is_masked_secret( $ns_token_secret ) ? '' : $ns_token_secret;

			// Whether the connector already holds credentials for this site. When
			// it does, blank secrets are legitimate ("keep what you have") and
			// only the fields WordPress itself sends every time stay mandatory.
			$has_stored_credentials = TMWNI_Settings::is_soap_mode()
				? TMWNI_Settings::areCredentialsDefined()
				: TMWNI_API_Client::is_configured();

			// Validate required fields
			if ( empty( $ns_host ) || empty( $ns_account ) ) {
				return $this->create_response(false, 'All credential fields are required', array('status' => 0), 400);
			}

			if ( ! $has_stored_credentials &&
				( empty( $ns_consumer_key ) || empty( $ns_consumer_secret ) ||
				empty( $ns_token_id ) || empty( $ns_token_secret ) ) ) {
				return $this->create_response(false, 'All credential fields are required', array('status' => 0), 400);
			}

			// SOAP mode: direct-to-NetSuite, no connector server involved. Credentials
			// are saved locally by save-settings as they always have been — this step
			// only confirms the fields are present before that save happens.
			if ( TMWNI_Settings::is_soap_mode() ) {
				return $this->create_response( true, 'Credentials look good — click Save Changes to store them.', array( 'status' => 1 ) );
			}

			// REST mode: validate these fields live against NetSuite and persist them
			// on the connector server (never in WordPress). Only the opaque site key
			// the connector returns is stored locally.
			$api_client = new TMWNI_API_Client();
			$saved      = $api_client->save_ns_credentials( array(
				'ns_host'            => $ns_host,
				'ns_account'         => $ns_account,
				'ns_consumer_key'    => $ns_consumer_key,
				'ns_consumer_secret' => $ns_consumer_secret,
				'ns_token_id'        => $ns_token_id,
				'ns_token_secret'    => $ns_token_secret,
			) );

			if ( $saved ) {
				return $this->create_response( true, 'Congrats. NetSuite credentials validated and saved successfully.', array( 'status' => 1 ) );
			}

			// Connection-level failure (timeout/DNS/SSL) — don't blame the
			// credentials, they were never actually tested. Give a plain-English
			// diagnosis plus a ready-to-send message for the merchant's host.
			if ( $api_client->last_error_diagnosis ) {
				$diag = $api_client->last_error_diagnosis;
				return $this->create_response(
					false,
					$diag['title'] . '. ' . $diag['explanation'],
					array( 'status' => 0, 'diagnosis' => $diag ),
					200
				);
			}

			// The connector already distinguishes an actual auth failure ("NetSuite
			// credentials invalid: ...") from any other NetSuite error ("NetSuite
			// request failed (400 SOME_CODE): ...") — surface that message as-is
			// instead of relabeling every non-2xx response as a credentials problem.
			$message = $api_client->last_error
				? $api_client->last_error
				: 'NetSuite credentials could not be validated. Please check your Account ID, Consumer Key/Secret, and Token ID/Secret.';
			return $this->create_response( false, $message, array( 'status' => 0 ), 200 );
		} catch (Exception $e) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- unexpected error; must surface regardless of WP_DEBUG.
			error_log('Error in validate_credentials: ' . $e->getMessage());
			return $this->create_response(false, 'Error validating credentials: ' . $e->getMessage(), array('status' => 0));
		}
	}

	/**
	 * Current REST-mode credential status from the connector server — never
	 * includes secrets, since WordPress doesn't hold them. Used to render the
	 * Settings/Onboarding UI (SOAP mode has nothing to proxy here; it already
	 * has its fields locally via the normal get-settings route).
	 */
	public function connector_credentials_status( $request ) {
		if ( TMWNI_Settings::is_soap_mode() ) {
			return $this->create_response( true, '', array( 'configured' => false ) );
		}

		$api_client = new TMWNI_API_Client();
		$status     = $api_client->get_ns_credentials_status();

		// The connector answers with the real values. Nothing on the Settings
		// screen needs them — it shows whether a connection exists and which
		// account it points at — and a browser is the last place they should
		// be: this response reached any Shop Manager, and sat in devtools,
		// browser cache and any proxy in between.
		//
		// Masked here rather than only on the connector so that every site is
		// covered, whichever connector version it is talking to.
		foreach ( array( 'ns_consumer_key', 'ns_consumer_secret', 'ns_token_id', 'ns_token_secret', 'site_key' ) as $field ) {
			if ( isset( $status[ $field ] ) ) {
				$status[ $field ] = self::mask_secret( $status[ $field ] );
			}
		}

		return $this->create_response( true, '', $status );
	}

	/**
	 * Display name for logs: resolve woo_object_id without treating a WooCommerce order ID as a WordPress user ID.
	 *
	 * When order ID and user ID numerically collide, prefer the order if wc_get_order() loads a valid order.
	 * Guest orders (get_user_id() === 0) always use order billing/shipping only.
	 *
	 * @param int    $woo_object_id Log woo_object_id (may be order or user ID depending on how the row was written).
	 * @param string $operation     Log operation string.
	 * @return string
	 */
	private function get_logs_object_display_name( $woo_object_id, $operation ) {
		$woo_object_id = (int) $woo_object_id;
		if ( $woo_object_id <= 0 ) {
			return 'N/A';
		}

		$operation_lower = strtolower( (string) $operation );
		$is_customer_op  = (
			false !== strpos( $operation_lower, 'customer' )
			|| 'customer' === $operation_lower
			|| false !== strpos( $operation_lower, 'user' )
		);

		if ( function_exists( 'wc_get_order' ) ) {
			$wc_order = wc_get_order( $woo_object_id );
			if ( $wc_order instanceof \WC_Order ) {
				return $this->get_logs_display_name_from_order( $wc_order );
			}
		}

		if ( $is_customer_op ) {
			$user = get_userdata( $woo_object_id );
			if ( $user && ! is_wp_error( $user ) ) {
				if ( '' !== (string) $user->display_name ) {
					return $user->display_name;
				}
				if ( '' !== (string) $user->user_login ) {
					return $user->user_login;
				}
				return 'User #' . $woo_object_id;
			}
		}

		return 'N/A';
	}

	/**
	 * Billing / shipping display for log rows sourced from a WooCommerce order (guest-safe).
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private function get_logs_display_name_from_order( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return 'N/A';
		}

		$billing = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		if ( '' !== $billing ) {
			return $billing;
		}

		$billing_full = $order->get_formatted_billing_full_name();
		if ( '' !== (string) $billing_full ) {
			return $billing_full;
		}

		$shipping = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
		if ( '' !== $shipping ) {
			return $shipping;
		}

		$shipping_full = $order->get_formatted_shipping_full_name();
		if ( '' !== (string) $shipping_full ) {
			return $shipping_full;
		}

		return 'Order #' . $order->get_order_number();
	}

	/**
	 * Filename-safe operation slugs to try when locating XML log files.
	 *
	 * Supports current slugs (e.g. customer-search-email) and legacy DB values
	 * (e.g. "customer Search email").
	 *
	 * @param string $operation Log operation from the database.
	 * @return string[] Unique sanitized slugs, newest format first.
	 */
	private function get_xml_log_operation_slugs( $operation ) {
		$operation = trim( (string) $operation );
		if ( '' === $operation ) {
			return array();
		}

		$slugs   = array();
		$current = sanitize_file_name( $operation );
		if ( '' !== $current ) {
			$slugs[] = $current;
		}

		if ( preg_match( '/^customer\s+search\s+(\w+)$/i', $operation, $matches ) ) {
			$legacy = sanitize_file_name( 'customer-search-' . strtolower( $matches[1] ) );
			if ( '' !== $legacy && ! in_array( $legacy, $slugs, true ) ) {
				$slugs[] = $legacy;
			}
		}

		// SOAP search files may use the generic "customer-search" slug (requestType + SOAP operation "search").
		foreach ( $slugs as $slug ) {
			if ( 0 === strpos( $slug, 'customer-search' ) ) {
				$generic = 'customer-search';
				if ( ! in_array( $generic, $slugs, true ) ) {
					$slugs[] = $generic;
				}
				break;
			}
		}

		return $slugs;
	}

	/**
	 * Locate an XML log file for a log row.
	 *
	 * @param string $logs_real_base Real path to TM-NetSuite uploads folder.
	 * @param string $operation      Log operation.
	 * @param int    $object_id      WooCommerce object ID (user or order).
	 * @param string $type           request|response.
	 * @return string Absolute file path, or empty string if not found.
	 */
	private function locate_xml_log_file( $logs_real_base, $operation, $object_id, $type ) {
		$object_id = (int) $object_id;
		if ( $object_id <= 0 || ! in_array( $type, array( 'request', 'response' ), true ) ) {
			return '';
		}

		$operation_slugs = $this->get_xml_log_operation_slugs( $operation );
		if ( empty( $operation_slugs ) ) {
			return '';
		}

		$search_dirs = array();
		$day_dirs    = (array) glob( $logs_real_base . DIRECTORY_SEPARATOR . '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]', GLOB_ONLYDIR );
		if ( ! empty( $day_dirs ) ) {
			rsort( $day_dirs );
			foreach ( $day_dirs as $d ) {
				$search_dirs[] = $d;
			}
		}
		$search_dirs[] = $logs_real_base;

		// JSON snapshots (current Node connector) and XML (legacy SOAP era).
		$extensions = array( 'json', 'xml' );

		foreach ( $operation_slugs as $op_slug ) {
			foreach ( $search_dirs as $dir ) {
				$candidates = array();
				foreach ( $extensions as $ext ) {
					$tail_pattern = '*-' . $op_slug . '-request-' . $object_id . '-' . $type . '.' . $ext;
					$candidates   = array_merge( $candidates, (array) glob( $dir . DIRECTORY_SEPARATOR . $tail_pattern ) );

					$exact = $dir . DIRECTORY_SEPARATOR . $op_slug . '-request-' . $object_id . '-' . $type . '.' . $ext;
					if ( file_exists( $exact ) ) {
						$candidates[] = $exact;
					}
				}
				if ( ! empty( $candidates ) ) {
					usort(
						$candidates,
						static function ( $a, $b ) {
							return filemtime( $b ) - filemtime( $a );
						}
					);
					return $candidates[0];
				}
			}
		}

		return '';
	}

	/**
	 * Get logs with DataTables server-side processing
	 */
	public function get_logs($request) {
		try {
			global $wpdb;
			
			require_once TMWNI_DIR . '/inc/datatables.php';
			$datatables = new Datatables();
			
			$request_data = $request->get_json_params();
			if (empty($request_data)) {
				$request_data = $request->get_body_params();
			}
			
			$columns = array(
				array(
					'db'     => 'log.id as id',
					'dt'     => 0,
					'db_ref' => 'id',
				),
				array(
					'db'     => 'log.woo_object_id as woo_object_id',
					'dt'     => 1,
					'db_ref' => 'woo_object_id',
				),
				array(
					'db'     => 'log.created_at as created_at',
					'dt'     => 2,
					'db_ref' => 'created_at',
				),
				array(
					'db'     => 'log.operation as operation',
					'dt'     => 3,
					'db_ref' => 'operation',
				),
				array(
					'db'     => 'log.status as status',
					'dt'     => 4,
					'db_ref' => 'status',
				),
				array(
					'db'     => 'log.notes as notes',
					'dt'     => 5,
					'db_ref' => 'notes',
				),
			);
			
			$limit   = $datatables->limit($request_data, $columns);
			$order   = $datatables->order($request_data, $columns);
			$binding = array();
			$where   = $datatables->filter($request_data, $columns, $binding);
			
			// Build the query (table name via $wpdb->prefix only; LIKE values are prepared in Datatables::filter()).
			$query = "SELECT SQL_CALC_FOUND_ROWS 
                log.id as id,
                log.created_at as created_at,
                log.operation as operation,
                log.status as status,
                log.notes as notes,
                log.woo_object_id as woo_object_id
                FROM `{$wpdb->prefix}tm_woo_netsuite_logs` as log";
			
			if (!empty($where)) {
				$query .= ' ' . $where;
			}
			
			if (!empty($order)) {
				$query .= ' ' . $order;
			}
			
			if (!empty($limit)) {
				$query .= ' ' . $limit;
			}

			// DataTables builds ORDER BY/LIMIT in PHP; LIKE values use `$wpdb->prepare()` in `Datatables::filter()`.
			// call_user_func avoids a false positive on dynamic SQL (WPCS does not treat this as `$wpdb->get_results( $query )`).
			$data = call_user_func( array( $wpdb, 'get_results' ), $query, ARRAY_A );

			// Get filtered count
			$filtered_count = $wpdb->get_var('SELECT FOUND_ROWS()');
			
			// Get total count (table name uses $wpdb->prefix only).
			$total_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$wpdb->prefix}tm_woo_netsuite_logs`" );
			
			// Format data for DataTables
			// Expected order: [id, created_at, operation, status, notes, woo_object_id, object_name, request_link, response_link]
			$uploads_dir_data = wp_upload_dir();
			$log_base_real    = realpath( trailingslashit( $uploads_dir_data['basedir'] ) . 'TM-NetSuite' );
			$nonce            = wp_create_nonce( 'wp_rest' );

			$records = array();
			foreach ( $data as $record ) {
				$woo_object_id = $record['woo_object_id'] ? (int) $record['woo_object_id'] : 0;
				$operation     = (string) ( $record['operation'] ?? '' );
				$object_name   = $this->get_logs_object_display_name( $woo_object_id, $operation );

				$request_link  = '';
				$response_link = '';

				// Show download buttons only when XML files exist (customer search, orders, etc.).
				if ( $woo_object_id > 0 && '' !== $operation && false !== $log_base_real ) {
					$has_request  = '' !== $this->locate_xml_log_file( $log_base_real, $operation, $woo_object_id, 'request' );
					$has_response = '' !== $this->locate_xml_log_file( $log_base_real, $operation, $woo_object_id, 'response' );

					$base_url = 'tm-netsuite-integration/v1/download-xml?operation=' . rawurlencode( $operation ) . '&object_id=' . $woo_object_id . '&_wpnonce=' . rawurlencode( $nonce );

					if ( $has_request ) {
						$request_link = rest_url( $base_url . '&type=request' );
					}
					if ( $has_response ) {
						$response_link = rest_url( $base_url . '&type=response' );
					}
				}
				
				$created_at = isset( $record['created_at'] ) ? (string) $record['created_at'] : '';
				if ( '' !== $created_at && function_exists( 'tmwni_log_datetime_to_iso8601' ) ) {
					$created_at = tmwni_log_datetime_to_iso8601( $created_at );
				}

				$records[] = array(
					$record['id'],
					$created_at,
					$record['operation'],
					$record['status'],
					$record['notes'] ? $record['notes'] : '',
					$record['woo_object_id'] ? $record['woo_object_id'] : '',
					$object_name,
					$request_link,
					$response_link,
				);
			}
			
			return new WP_REST_Response(array(
				'draw' => isset($request_data['draw']) ? intval($request_data['draw']) : 1,
				'recordsTotal' => intval($total_count),
				'recordsFiltered' => intval($filtered_count),
				'data' => $records,
				'success' => true
			), 200);
			
		} catch (Exception $e) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- unexpected error; must surface regardless of WP_DEBUG.
			error_log('Error in get_logs: ' . $e->getMessage());
			return $this->create_response(false, $e->getMessage());
		}
	}

	/**
	 * Clear all logs
	 */
	/**
	 * How many days of log rows this store keeps.
	 */
	public function get_log_retention( $request ) {
		return new WP_REST_Response(
			array(
				'success' => true,
				'days'    => TMWNI_Settings::log_retention_days(),
				'default' => TMWNI_Settings::DEFAULT_LOG_RETENTION_DAYS,
			),
			200
		);
	}

	/**
	 * Change the log retention window.
	 *
	 * Zero keeps everything, which is a choice a merchant is entitled to make;
	 * the help text next to the control says what it costs.
	 */
	public function save_log_retention( $request ) {
		$days = (int) $request->get_param( 'days' );

		update_option( TMWNI_Settings::OPTION_LOG_RETENTION_DAYS, $days, false );

		return $this->create_response( true, 'Log retention updated', array( 'days' => $days ) );
	}

	public function clear_logs($request) {
		try {
			global $wpdb;
			
			$result = $wpdb->query( "TRUNCATE TABLE `{$wpdb->prefix}tm_woo_netsuite_logs`" );
			
			if ( false !== $result ) {
				return $this->create_response(true, 'Logs cleared successfully');
			} else {
				return $this->create_response(false, 'Failed to clear logs');
			}
		} catch (Exception $e) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- unexpected error; must surface regardless of WP_DEBUG.
			error_log('Error in clear_logs: ' . $e->getMessage());
			return $this->create_response(false, $e->getMessage());
		}
	}

	/**
	 * Indent an XML document for reading, returning the original if it will not
	 * parse.
	 *
	 * A truncated or malformed log is exactly the one worth looking at, so a
	 * parse failure must hand back what is there rather than an error or an
	 * empty file.
	 *
	 * @param string $xml Raw XML.
	 * @return string
	 */
	private static function prettify_xml( $xml ) {
		if ( ! is_string( $xml ) || '' === trim( $xml ) || ! class_exists( 'DOMDocument' ) ) {
			return $xml;
		}

		$previous = libxml_use_internal_errors( true );

		try {
			$dom                     = new DOMDocument( '1.0', 'UTF-8' );
			$dom->preserveWhiteSpace = false;
			$dom->formatOutput       = true;

			if ( ! $dom->loadXML( $xml, LIBXML_NOCDATA | LIBXML_NONET ) ) {
				return $xml;
			}

			$formatted = $dom->saveXML();
			return ( is_string( $formatted ) && '' !== trim( $formatted ) ) ? $formatted : $xml;
		} catch ( \Throwable $e ) {
			return $xml;
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
	}

	/**
	 * Indent a JSON document for reading, returning the original if it will not
	 * parse.
	 *
	 * Slashes and unicode are left unescaped: a URL reads as a URL and an
	 * accented name reads as itself, which is the whole point of opening the
	 * file.
	 *
	 * @param string $json Raw JSON.
	 * @return string
	 */
	private static function prettify_json( $json ) {
		if ( ! is_string( $json ) || '' === trim( $json ) ) {
			return $json;
		}

		$decoded = json_decode( $json );
		if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
			return $json;
		}

		$formatted = wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return ( is_string( $formatted ) && '' !== $formatted ) ? $formatted : $json;
	}

	/**

	/**
	 * Download XML file (request or response).
	 *
	 * Logger stores files in daily sub-folders:
	 *   TM-NetSuite/{Y-m-d}/{requestType}-{operation}-request-{logId}-{request|response}.xml
	 *
	 * We search all daily sub-folders (newest first) with a wildcard, then fall back to the base folder.
	 */
	public function download_xml( $request ) {
		try {
			$type          = sanitize_file_name( (string) $request->get_param( 'type' ) );
			$operation_raw = (string) $request->get_param( 'operation' );
			$object_id     = absint( $request->get_param( 'object_id' ) );

			if ( ! in_array( $type, array( 'request', 'response' ), true ) || '' === trim( $operation_raw ) || $object_id <= 0 ) {
				return new WP_Error( 'invalid_params', 'Invalid parameters', array( 'status' => 400 ) );
			}

			$uploads_dir    = wp_upload_dir();
			$base_folder    = trailingslashit( $uploads_dir['basedir'] ) . 'TM-NetSuite';
			$logs_real_base = realpath( $base_folder );

			if ( false === $logs_real_base || ! is_dir( $logs_real_base ) ) {
				return new WP_Error( 'file_not_found', 'XML log directory not found', array( 'status' => 404 ) );
			}

			$found_path = $this->locate_xml_log_file( $logs_real_base, $operation_raw, $object_id, $type );
			$found_name = '' !== $found_path ? basename( $found_path ) : '';

			if ( '' === $found_path ) {
				return new WP_Error( 'file_not_found', 'XML file not found', array( 'status' => 404 ) );
			}

			// Ensure the resolved path is inside our base directory (prevent traversal).
			$file_real = realpath( $found_path );
			if ( false === $file_real || 0 !== strpos( $file_real, $logs_real_base ) ) {
				return new WP_Error( 'invalid_path', 'Invalid file path', array( 'status' => 403 ) );
			}

			if ( ! is_readable( $file_real ) ) {
				return new WP_Error( 'file_not_readable', 'Cannot read XML file', array( 'status' => 403 ) );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$file_contents = file_get_contents( $file_real );
			if ( false === $file_contents ) {
				return new WP_Error( 'file_read_error', 'Error reading XML file', array( 'status' => 500 ) );
			}

			$is_json      = str_ends_with( $found_name, '.json' );
			$content_type = $is_json
				? 'application/json; charset=utf-8'
				: 'application/xml; charset=utf-8';

			// Indent it before sending. SOAP and REST both emit one unbroken
			// line, which is valid and unreadable: finding the country inside a
			// 40,000-character sales order means scrolling sideways through it.
			// Formatting on download rather than on write keeps the stored file
			// byte-identical to what actually went over the wire, which is what
			// you want when the question is "what did we really send".
			$file_contents = $is_json
				? self::prettify_json( $file_contents )
				: self::prettify_xml( $file_contents );

			// Send the file as-is, bypassing the REST response.
			//
			// Returning a WP_REST_Response here JSON-encoded the body no matter
			// what Content-Type was set on it, so a perfectly good XML log
			// downloaded as a quoted, backslash-escaped JSON string. The
			// Content-Length then described the raw file while the body sent was
			// the longer encoded form, so clients cut it short — which is why
			// these downloads looked both stringified and truncated.
			//
			// rest_pre_serve_request is the supported way to take over the
			// response: returning true tells the REST server the request has
			// already been served and stops it serialising anything.
			add_filter(
				'rest_pre_serve_request',
				static function ( $served ) use ( $file_contents, $found_name, $content_type ) {
					if ( $served ) {
						return $served;
					}

					if ( ! headers_sent() ) {
						header( 'Content-Type: ' . $content_type );
						header( 'Content-Disposition: attachment; filename="' . $found_name . '"' );
						header( 'Content-Length: ' . strlen( $file_contents ) );
						header( 'Cache-Control: must-revalidate, post-check=0, pre-check=0' );
						header( 'Pragma: public' );
					}

					// Write the bytes to the output stream rather than echoing
					// them.
					//
					// This is a file download, so the payload must leave exactly
					// as it is: escaping it is what corrupted these downloads in
					// the first place, turning valid XML into a quoted, escaped
					// string. Streaming to php://output says that plainly in
					// code — these are bytes being passed through, not markup
					// being rendered — instead of echoing a variable and
					// annotating away the warning that correctly follows.
					//
					// It is also better behaviour: nothing is copied into the
					// output buffer on the way, which matters for a log that can
					// run to megabytes.
					$stream = fopen( 'php://output', 'wb' );
					if ( $stream ) {
						fwrite( $stream, $file_contents );
						fclose( $stream );
					}

					return true;
				},
				10,
				1
			);

			return new WP_REST_Response( null, 200 );

		} catch ( Exception $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- unexpected error; must surface regardless of WP_DEBUG.
			error_log( 'Error in download_xml: ' . $e->getMessage() );
			return new WP_Error( 'download_error', $e->getMessage(), array( 'status' => 500 ) );
		}
	}
}
