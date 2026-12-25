<?php
// if uninstall.php is not called by WordPress, die
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	die;
}
global $wpdb;

// ---------------------------------------------------------------------------
// Meta cleanup. Match exact keys instead of '%foo%' wildcards so we don't
// delete unrelated meta from other plugins that happen to contain "ns_" or
// "netsuite" as a substring. Both meta tables are cleaned: see the note below
// the key list.
// ---------------------------------------------------------------------------
$tmwni_post_meta_keys = array(
	'ns_order_internal_id',
	'ns_order_external_id',
	'ns_order_refund_internal_id',
	'ns_order_customer_id',
	'ns_customer_internal_id',
	'ns_guest_customer_internal_id',
	'ns_invoice_internal_id',
	'ns_credit_memo_internal_id',
	'ns_customer_refund_internal_id',
	'ns_credit_memo_applied_amount',
	'ns_cash_sale_internal_id',
	'ns_customer_deposit_internal_id',
	'ns_product_internal_id',
	'ns_item_location_id',
	'ns_tracking_code',
	'ywot_tracking_code',
	'_thumbnail_ns_internal_id',
	'_product_image_gallery_ns_ids',
	'netsuite_promo_customForm',
);
// Order meta does not live in postmeta on a store using High-Performance Order
// Storage: WooCommerce keeps it in its own wc_orders_meta table. Most of the
// keys above are order meta, so deleting from postmeta alone left a NetSuite id
// on every order of every HPOS store. Delete from both tables when the HPOS one
// exists -- a product key simply matches nothing there, and a store that has
// migrated in either direction can still have rows on both sides.
$tmwni_meta_tables = array( $wpdb->postmeta );

$tmwni_orders_meta = $wpdb->prefix . 'wc_orders_meta';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall runs once, with no cache to use.
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tmwni_orders_meta ) ) === $tmwni_orders_meta ) {
	$tmwni_meta_tables[] = $tmwni_orders_meta;
}

foreach ( $tmwni_meta_tables as $tmwni_meta_table ) {
	foreach ( $tmwni_post_meta_keys as $tmwni_meta_key ) {
		$wpdb->delete(
			$tmwni_meta_table,
			array( 'meta_key' => $tmwni_meta_key ),
			array( '%s' )
		);
	}
}

$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM `{$wpdb->usermeta}` WHERE meta_key = %s",
		'ns_customer_internal_id'
	)
);

// ---------------------------------------------------------------------------
// Connector cleanup. Removing the plugin should also remove what the connector
// holds for this store (its registration and any NetSuite login), so nothing
// is left behind on a service the merchant has stopped using. Best effort and
// short: uninstall must not hang on a network call. Runs before the options
// below are deleted, because it needs the site key they hold.
// ---------------------------------------------------------------------------
$tmwni_site_key = (string) get_option( 'tmwni_connector_site_key', '' );
if ( '' !== $tmwni_site_key ) {
	// The connector this site uses: the saved option, then a wp-config
	// override, then the default in the main plugin file (not loaded here).
	$tmwni_connector = rtrim( (string) get_option( 'tmwni_node_server_url', '' ), '/' );
	if ( '' === $tmwni_connector ) {
		$tmwni_connector = defined( 'TMWNI_CONNECTOR_SERVER_URL' )
			? rtrim( (string) TMWNI_CONNECTOR_SERVER_URL, '/' )
			: 'https://woocommerce-netsuite-connector.techmarbles.com';
	}
	$tmwni_headers = array( 'X-Tmwni-Site-Key' => $tmwni_site_key );

	// Delete only a registration made for THIS address. A staging copy of a
	// live store carries the live store's key; uninstalling there must not
	// disconnect the live store.
	$tmwni_status     = wp_remote_get(
		$tmwni_connector . '/api/site/status',
		array(
			'timeout' => 5,
			'headers' => $tmwni_headers,
		)
	);
	$tmwni_registered = is_wp_error( $tmwni_status ) ? array() : json_decode( (string) wp_remote_retrieve_body( $tmwni_status ), true );
	$tmwni_host       = static function ( $url ) {
		return strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
	};
	if ( is_array( $tmwni_registered ) && ! empty( $tmwni_registered['site_url'] )
		&& $tmwni_host( $tmwni_registered['site_url'] ) === $tmwni_host( home_url() ) ) {
		wp_remote_request(
			$tmwni_connector . '/api/site',
			array(
				'method'  => 'DELETE',
				'timeout' => 5,
				'headers' => $tmwni_headers,
			)
		);
	}
}

// ---------------------------------------------------------------------------
// Options cleanup. Anchor LIKE patterns to known prefixes (no leading '%') so
// the wildcard cannot match unrelated plugins. Non-prefixed options are listed
// explicitly.
// ---------------------------------------------------------------------------
$tmwni_option_prefixes = array( 'tmwni_', 'netstuite_', 'netsuite_', 'ns_woo_', '_transient_tmwni_', '_transient_timeout_tmwni_' );
foreach ( $tmwni_option_prefixes as $tmwni_prefix ) {
	$tmwni_like = $wpdb->esc_like( $tmwni_prefix ) . '%';
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM `{$wpdb->options}` WHERE option_name LIKE %s",
			$tmwni_like
		)
	);
}

$tmwni_specific_options = array(
	'customer_cm_options',
	'order_cm_options',
	// Inventory/price manual-sync progress counters written by inc/inventory.php.
	'processed_products',
	'updated_products_count',
	'skipped_count',
	'not_found_skus',
);
foreach ( $tmwni_specific_options as $tmwni_option_name ) {
	$wpdb->delete(
		$wpdb->options,
		array( 'option_name' => $tmwni_option_name ),
		array( '%s' )
	);
}

$wpdb->logs_table           = $wpdb->prefix . 'tm_woo_netsuite_logs';
$wpdb->dashboard_table_name = $wpdb->prefix . 'tm_woo_netsuite_auto_sync_order_status';
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->logs_table}" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->dashboard_table_name}" );

// Legacy WP-Cron hooks.
wp_clear_scheduled_hook( 'tm_ns_process_inventories' );
wp_clear_scheduled_hook( 'tm_ns_fetch_product' );
wp_clear_scheduled_hook( 'tm_ns_fetch_customer' );
wp_clear_scheduled_hook( 'tm_ns_process_customers' );
wp_clear_scheduled_hook( 'tm_ns_process_orders' );
wp_clear_scheduled_hook( 'tm_ns_manual_process_inventories' );
wp_clear_scheduled_hook( 'tm_ns_fetch_refund_order' );
wp_clear_scheduled_hook( 'tm_ns_fetch_order_tracking_info' );

// Action Scheduler cleanup (if available).
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'tm_ns_sync_products', null, 'tmwni' );
	as_unschedule_all_actions( 'tm_ns_sync_products_page', null, 'tmwni' );
	as_unschedule_all_actions( 'tm_ns_process_single_product', null, 'tmwni' );
	as_unschedule_all_actions( 'tm_ns_process_product_image', null, 'tmwni' );
	as_unschedule_all_actions( 'tm_ns_process_single_order', null, 'tmwni' );
	as_unschedule_all_actions( 'tm_ns_process_single_refund', null, 'tmwni' );
	as_unschedule_all_actions( 'tm_ns_process_single_customer', null, 'tmwni' );
	as_unschedule_all_actions( 'tm_ns_sync_customers_import', null, 'tmwni' );
	as_unschedule_all_actions( 'tm_ns_manual_process_single_inventory', null, 'tmwni' );
	as_unschedule_all_actions( 'tmwni_inventory_catalog_sync', null, 'tmwni' );
	as_unschedule_all_actions( 'tmwni_recurring_product_sync', null, 'tmwni' );
	as_unschedule_all_actions( 'tmwni_recurring_customer_import', null, 'tmwni' );
	as_unschedule_all_actions( 'tmwni_recurring_inventory_sync', null, 'tmwni' );
	as_unschedule_all_actions( 'tmwni_recurring_refund_fetch', null, 'tmwni' );
	as_unschedule_all_actions( 'tmwni_recurring_order_tracking', null, 'tmwni' );
	as_unschedule_all_actions( 'tmwni_recurring_order_reconcile', null, 'tmwni' );
	as_unschedule_all_actions( 'tmwni_recurring_log_cleanup', null, 'tmwni' );
}
delete_option( 'tmwni_as_catalog_recurring_hash' );
delete_option( 'tmwni_as_operational_recurring_hash' );

// ---------------------------------------------------------------------------
// Filesystem cleanup. TMWNI_Installer::create_upload_folder() (plugin activation) creates
// wp-content/uploads/TM-NetSuite/ for log files; remove it on uninstall.
// Guarded to refuse anything outside the configured uploads basedir.
// ---------------------------------------------------------------------------
$tmwni_upload_dir = wp_upload_dir();
if ( ! empty( $tmwni_upload_dir['basedir'] ) ) {
	$tmwni_basedir = trailingslashit( $tmwni_upload_dir['basedir'] );
	$tmwni_target  = $tmwni_basedir . 'TM-NetSuite';

	if ( is_dir( $tmwni_target ) && 0 === strpos( $tmwni_target, $tmwni_basedir ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem() ) {
			global $wp_filesystem;
			$wp_filesystem->rmdir( $tmwni_target, true );
		}
	}
}
