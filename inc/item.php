<?php
/**
 * NetSuite Item Client – price & inventory sync via Node.js connector server.
 * All SuiteQL query building, pagination, and aggregation are handled server-side.
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ItemClient extends CommonIntegrationFunctions {

	public function __construct() {
		// Credentials are managed on the Node connector server; nothing to init here.
	}

	/**
	 * Update WooCommerce product prices.
	 * Called by the WP REST push receiver with a { sku => price } map from Node.js.
	 *
	 * @param array  $prices    Associative array { sku => price }.
	 * @param string $map_field NetSuite field used for SKU mapping.
	 * @param bool   $queued    True when running in the background queue.
	 */
	public function updateProductPrice( array $prices, string $map_field, bool $queued ): void {
		global $TMWNI_OPTIONS;
		$log_buffer    = array();
		$updated_count = 0;

		// Grouped products hold no price of their own: WooCommerce derives it
		// from their children. Fetched once for the batch rather than asking
		// per SKU, because a catalogue has few grouped products and many rows.
		$grouped_ids = $this->grouped_product_ids();

		$touched_ids       = array();
		$variation_parents = array();
		$skipped_grouped   = 0;

		foreach ( $prices as $sku => $price ) {
			if ( ! is_numeric( $price ) ) {
				continue;
			}

			$product_id = $this->getProductIdBySku( (string) $sku );
			if ( ! $product_id ) {
				continue;
			}

			// Writing _regular_price onto a grouped product does not change
			// what a shopper sees — WooCommerce recomputes _price from the
			// children and would overwrite it — but it does leave a stale
			// figure in the database that sorting and filtering still read.
			// The group's price follows from its members' prices instead.
			if ( isset( $grouped_ids[ $product_id ] ) ) {
				++$skipped_grouped;
				continue;
			}

			$item           = array( 'unitprice' => $price, $map_field => $sku );
			$update_allowed = apply_filters( 'tm_netsuite_price_update_status', true, $product_id, $item );
			if ( ! $update_allowed ) {
				continue;
			}

			do_action( 'tm_netsuite_price_row_synced', $item, $product_id, (string) $sku, $map_field );

			update_post_meta( $product_id, '_regular_price', $price );

			if ( '' === get_post_meta( $product_id, '_sale_price', true ) ) {
				update_post_meta( $product_id, '_price', $price );
			}

			do_action( 'tm_netsuite_price_updated_for_product', $price, $product_id );

			$touched_ids[ $product_id ] = true;

			// A variation's price does not reach the shop on its own: the
			// parent caches the range it displays and filters on, and until it
			// is resynced the old range is what customers see.
			if ( 'product_variation' === get_post_type( $product_id ) ) {
				$parent = (int) wp_get_post_parent_id( $product_id );
				if ( $parent ) {
					$variation_parents[ $parent ] = true;
				}
			}

			if ( $queued ) {
				$log_buffer[] = '<p>Product SKU ' . esc_html( (string) $sku ) . ' Price updated</p>';
				++$updated_count;
			}
		}

		$this->refresh_price_dependents( $touched_ids, $variation_parents, $grouped_ids );

		if ( $skipped_grouped > 0 && $queued ) {
			$log_buffer[] = sprintf(
				'<p>%d grouped product(s) take their price from their members, so no price was written to them directly.</p>',
				$skipped_grouped
			);
		}

		if ( ! empty( $log_buffer ) ) {
			$this->append_sync_log( implode( "\n", $log_buffer ) . "\n", 'price' );
		}
		if ( ! empty( $updated_count ) ) {
			$this->increment_updated_count( $updated_count );
		}
	}

	/**
	 * Every grouped product on the site, as id => true.
	 *
	 * One query per request. A catalogue has a handful of grouped products and
	 * thousands of priced SKUs, so asking per SKU would be thousands of lookups
	 * to answer the same question.
	 *
	 * @return array<int, true>
	 */
	private function grouped_product_ids(): array {
		static $cache = null;

		if ( null !== $cache ) {
			return $cache;
		}

		global $wpdb;

		$ids = $wpdb->get_col(
			"SELECT tr.object_id
			   FROM {$wpdb->term_relationships} tr
			   JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			   JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
			  WHERE tt.taxonomy = 'product_type' AND t.slug = 'grouped'"
		);

		$cache = array();
		foreach ( (array) $ids as $id ) {
			$cache[ (int) $id ] = true;
		}

		return $cache;
	}

	/**
	 * Make the prices just written actually show in the shop.
	 *
	 * The prices are written as post meta, which is fast and right for the
	 * value itself but is not the whole job. Three things still have to happen,
	 * and none of them did before: WooCommerce caches a product's price lookup
	 * in transients; a variable parent caches the price range it displays and
	 * filters on; and a grouped product's own price is derived from its
	 * children, so a child's new price has to be pushed up to it.
	 *
	 * Without this, a price sync appeared to succeed — the log said updated,
	 * the meta was correct — while the shop kept showing the old figure.
	 *
	 * @param array<int, true> $touched_ids       Products whose price changed.
	 * @param array<int, true> $variation_parents Variable parents to resync.
	 * @param array<int, true> $grouped_ids       Every grouped product on the site.
	 * @return void
	 */
	private function refresh_price_dependents( array $touched_ids, array $variation_parents, array $grouped_ids ): void {
		if ( empty( $touched_ids ) ) {
			return;
		}

		if ( function_exists( 'wc_delete_product_transients' ) ) {
			foreach ( array_keys( $touched_ids ) as $id ) {
				wc_delete_product_transients( (int) $id );
			}
		}

		if ( class_exists( 'WC_Product_Variable' ) ) {
			foreach ( array_keys( $variation_parents ) as $parent ) {
				WC_Product_Variable::sync( (int) $parent );
			}
		}

		$this->refresh_grouped_parents( $touched_ids, $grouped_ids );
	}

	/**
	 * Recompute the price of any grouped product holding one of these children.
	 *
	 * The relationship is stored as a serialised array in the parent's
	 * _children meta, which cannot be searched for a child id without matching
	 * array indices by accident. Loading the grouped products and comparing in
	 * PHP is exact, and there are few enough of them for that to be cheap.
	 *
	 * @param array<int, true> $touched_ids Products whose price changed.
	 * @param array<int, true> $grouped_ids Every grouped product on the site.
	 * @return void
	 */
	private function refresh_grouped_parents( array $touched_ids, array $grouped_ids ): void {
		if ( empty( $grouped_ids ) || ! function_exists( 'wc_get_product' ) ) {
			return;
		}

		foreach ( array_keys( $grouped_ids ) as $grouped_id ) {
			$product = wc_get_product( (int) $grouped_id );

			if ( ! $product instanceof WC_Product_Grouped ) {
				continue;
			}

			$children = array_map( 'intval', (array) $product->get_children() );
			$changed  = false;

			foreach ( $children as $child_id ) {
				if ( isset( $touched_ids[ $child_id ] ) ) {
					$changed = true;
					break;
				}
			}

			if ( ! $changed ) {
				continue;
			}

			// save() runs the grouped data store, which deletes _price and
			// rebuilds it from the children's current prices.
			$product->save();

			if ( function_exists( 'wc_delete_product_transients' ) ) {
				wc_delete_product_transients( (int) $grouped_id );
			}
		}
	}

	/**
	 * Normalize quantity for WooCommerce _stock.
	 *
	 * @param mixed $qty Raw quantity from Node.js aggregation.
	 * @return float|int|string Value safe for update_post_meta( '_stock', ... ).
	 */
	private function normalize_stock_quantity( $qty ) {
		if ( ! is_numeric( $qty ) ) {
			return 0;
		}

		$qty = max( 0, (float) $qty );

		if ( function_exists( 'wc_stock_amount' ) ) {
			return wc_stock_amount( $qty );
		}

		return (int) round( $qty, 0, PHP_ROUND_HALF_DOWN );
	}

	/**
	 * Update stock quantity and status in WooCommerce.
	 *
	 * @param array      $quantities  SKU => quantity.
	 * @param bool       $queued      Whether this run reports progress/logs.
	 * @param array|null $priced_skus SKUs the price sync also updated this run,
	 *                                so each product is counted once. Null means
	 *                                the caller does not know (legacy push path),
	 *                                in which case the previous behaviour applies.
	 */
	public function updateWooQuantity( array $quantities, bool $queued, ?array $priced_skus = null ): void {
		global $TMWNI_OPTIONS;
		$log_buffer      = array();
		$updated_count   = 0;
		$found_count     = 0;
		$not_found_count = 0;

		foreach ( $quantities as $sku => $qty ) {
			$product_id = $this->getProductIdBySku( $sku );
			if ( ! $product_id ) {
				++$not_found_count;
				continue;
			}
			++$found_count;

			$update_allowed = apply_filters( 'tm_netsuite_quantity_update_status', true, $product_id, $qty );
			if ( ! $update_allowed ) {
				continue;
			}

			$qty = apply_filters( 'tm_ns_last_item_quantity', $qty, $product_id );
			$qty = $this->normalize_stock_quantity( $qty );

			if ( $qty > 0 ) {
				update_post_meta( $product_id, '_stock', $qty );
			} elseif ( ! empty( $TMWNI_OPTIONS['updateStockZero'] ) && TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['updateStockZero'] ) ) {
				update_post_meta( $product_id, '_stock', 0 );
			}

			if ( ! empty( $TMWNI_OPTIONS['overrideManageStock'] ) && TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['overrideManageStock'] ) ) {
				update_post_meta( $product_id, '_manage_stock', 'yes' );
			}

			if ( ! empty( $TMWNI_OPTIONS['updateStockStatus'] ) && 'no' !== ( $TMWNI_OPTIONS['updateStockStatus'] ?? '' ) ) {
				$this->updateStockStatus( $product_id, (float) $qty );
			}

			if ( $queued ) {
				$log_buffer[]  = '<p>Product SKU ' . esc_html( $sku ) . ' Inventory updated</p>';
				$price_enabled = ! empty( $TMWNI_OPTIONS['enablePriceSync'] ) && TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['enablePriceSync'] );

				// Count this product unless the price sync is also going to count
				// it, so each product counts once per run.
				//
				// Previously this skipped counting whenever price sync was merely
				// ENABLED — but when the price query returned nothing (wrong price
				// level, no price rows for these items) updateProductPrice() never
				// ran, so nothing counted at all. Stock updated correctly and the
				// merchant saw "Updated 0", which reads as a completely failed sync.
				$priced_here = is_array( $priced_skus ) && isset( $priced_skus[ (string) $sku ] );
				$counted_by_price = is_array( $priced_skus ) ? $priced_here : $price_enabled;

				if ( ! $counted_by_price ) {
					++$updated_count;
				}
			}
		}

		if ( ! empty( $log_buffer ) ) {
			$this->append_sync_log( implode( "\n", $log_buffer ) . "\n", 'inventory' );
		}
		if ( ! empty( $updated_count ) ) {
			$this->increment_updated_count( $updated_count );
		}

		do_action( 'tm_ns_after_update_item_quantity_data', $quantities );
	}

	private function updateStockStatus( int $product_id, float $quantity ): void {
		if ( get_post_meta( $product_id, '_stock_status', true ) === 'onbackorder' ) {
			return;
		}
		$status = $quantity > 0 ? 'instock' : 'outofstock';
		update_post_meta( $product_id, '_stock_status', $status );
	}

	/**
	 * Append buffered sync log lines to the price or inventory log file.
	 *
	 * @param string $content Log HTML/lines to append.
	 * @param string $type    Either 'price' or 'inventory'.
	 */
	private function append_sync_log( string $content, string $type ): void {
		if ( '' === trim( $content ) ) {
			return;
		}

		$upload_dir = wp_upload_dir();
		$file       = $upload_dir['basedir'] . '/' . ( 'price' === $type
			? TMWNI_Settings::$ns_price_log_file
			: TMWNI_Settings::$ns_inventory_log_file );

		file_put_contents( $file, $content, FILE_APPEND );
	}

	/**
	 * Append a single message to the inventory log file.
	 *
	 * @param string $message Message to append.
	 */
	private function append_inventory_log_message( string $message ): void {
		$this->append_sync_log( '<p>' . esc_html( $message ) . '</p>' . PHP_EOL, 'inventory' );
	}

	private function increment_updated_count( int $delta = 1 ): void {
		$delta = max( 0, (int) $delta );
		if ( 0 === $delta ) {
			return;
		}
		$count = (int) get_option( 'updated_products_count', 0 );
		update_option( 'updated_products_count', $count + $delta, false );
	}

	/**
	 * Find WooCommerce product ID by SKU.
	 *
	 * @param string $sku
	 * @return int|null
	 */
	public function getProductIdBySku( string $sku ): ?int {
		// WooCommerce's lookup joins wp_posts, so deleted products can never match.
		if ( function_exists( 'wc_get_product_id_by_sku' ) ) {
			$id = wc_get_product_id_by_sku( $sku );
			return $id ? (int) $id : null;
		}

		global $wpdb;

		// Fallback: join wp_posts so orphaned postmeta from deleted products is ignored.
		$id = $wpdb->get_var( $wpdb->prepare(
			"SELECT pm.post_id FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE pm.meta_key = '_sku' AND pm.meta_value = %s
			   AND p.post_type IN ( 'product', 'product_variation' )
			   AND p.post_status NOT IN ( 'trash', 'auto-draft' )
			 LIMIT 1",
			$sku
		) );

		return $id ? (int) $id : null;
	}

	// --- SOAP mode: legacy direct-to-NetSuite price/inventory fetch (restored from HEAD) ---
	// updateProductPrice()/updateWooQuantity() above are shared with REST mode; these
	// methods only fetch from NetSuite (via inc/NS_Restlet, no Node connector server)
	// and feed the same shared write methods.

	/**
	 * Fetch product prices from NetSuite and update WooCommerce.
	 */
	public function getProductPriceData(
		string $skus_csv,
		string $map_field,
		string $price_level,
		string $currency,
		string $endpoint,
		bool $queued
	): bool {
		$price_level = trim( (string) $price_level );
		$currency    = trim( (string) $currency );

		if ( ! ctype_digit( $price_level ) ) {
			$this->handleLog( 0, 0, 'price_search', 'INVALID_PARAMETER: Price Level must be a numeric NetSuite Internal ID, not a text string. Please update WooCommerce > NetSuite Integration settings.' );
			return false;
		}

		$with_currency = ctype_digit( $currency );

		$query = [
			'q' => $this->build_price_suiteql( $skus_csv, $map_field, $price_level, $currency, $with_currency ),
		];

		$api      = new NetsuiteRestAPI();
		$response = $api->nsRESTRequest( 'post', $endpoint, true, $query );

		if ( ! empty( $response['items'] ) ) {
			update_option( 'tm_rest_web_service_enable', 'yes', false );

			// Aggregate raw SuiteQL rows into the { sku => price } map the shared
			// updateProductPrice() (above) expects — same shape Node.js builds in REST mode.
			$prices   = array();
			$qty_seen = array();
			foreach ( $response['items'] as $row ) {
				$sku   = $row[ $map_field ] ?? null;
				$price = $row['unitprice'] ?? $row['unitPrice'] ?? null;
				if ( null === $sku || null === $price ) {
					continue;
				}
				// Lowest quantity break wins. The query no longer filters on
				// `pricing.priceqty = 1`: accounts that don't use Quantity
				// Pricing store the break as 0, so that filter matched nothing
				// and price sync silently updated no products at all.
				$qty = (float) ( $row['priceqty'] ?? $row['priceQty'] ?? 0 );
				if ( ! isset( $qty_seen[ $sku ] ) || $qty < $qty_seen[ $sku ] ) {
					$qty_seen[ $sku ] = $qty;
					$prices[ $sku ]   = $price;
				}
			}
			$this->updateProductPrice( $prices, $map_field, $queued );
			do_action( 'tm_ns_after_update_price', $response, $skus_csv, $map_field, $endpoint );
		} else {
			$error_code = $this->extract_error_code( $response );
			if ( 'INVALID_LOGIN' === $error_code ) {
				update_option( 'tm_rest_web_service_enable', 'no', false );
			}
			$log_reason = ( '' !== (string) $error_code ) ? $error_code : 'Price fetch failed';
			$this->handleLog( 0, 0, 'price_search', $log_reason );
		}

		if ( ! empty( $response['hasMore'] ) ) {
			$count         = (int) $response['count'];
			$offset        = (int) $response['offset'] + $count;
			$next_endpoint = "/suiteql?limit=$count&offset=$offset";
			return $this->getProductPriceData( $skus_csv, $map_field, $price_level, $currency, $next_endpoint, $queued );
		}

		return true;
	}

	/**
	 * Build the SuiteQL price query, optionally joining/filtering on currency.
	 */
	private function build_price_suiteql( string $skus_csv, string $map_field, string $price_level, string $currency, bool $with_currency ): string {
		if ( $with_currency ) {
			return "SELECT item.$map_field, currency.id AS currency_code, pricing.*
					FROM item
					LEFT JOIN pricing ON pricing.item = item.id
					LEFT JOIN currency ON currency.id = pricing.currency
					WHERE item.$map_field IN ($skus_csv)
					  AND pricing.pricelevel = $price_level
					  AND currency.id = $currency";
		}

		return "SELECT item.$map_field, pricing.*
				FROM item
				LEFT JOIN pricing ON pricing.item = item.id
				WHERE item.$map_field IN ($skus_csv)
				  AND pricing.pricelevel = $price_level";
	}

	/**
	 * Fetch inventory from default item location (inventory + assembly items).
	 */
	public function getDefaultLocationInventory(
		string $skus_csv,
		string $map_field,
		string $endpoint,
		bool $queued
	): bool {
		global $TMWNI_OPTIONS;

		$qty_field = strtolower( $TMWNI_OPTIONS['inventorySyncField'] ?? 'quantityonhand' );

		$query = $this->build_inventory_location_suiteql(
			$skus_csv,
			$map_field,
			$qty_field,
			'inventoryitemlocations.location = item.location',
			'assemblyitemlocations.location = item.location'
		);

		return $this->sync_inventory_from_suiteql( $query, $skus_csv, $map_field, $endpoint, $queued );
	}

	/**
	 * Fetch inventory from selected/all locations (inventory + assembly items).
	 */
	public function getInventoryFromNetsuite(
		string $skus_csv,
		string $map_field,
		string $endpoint,
		bool $queued
	): bool {
		global $TMWNI_OPTIONS;

		$qty_field     = strtolower( $TMWNI_OPTIONS['inventorySyncField'] ?? 'quantityonhand' );
		$mode          = (int) ( $TMWNI_OPTIONS['inventoryDefaultLocation'] ?? 1 );
		$locations     = $this->get_active_inventory_locations( $skus_csv, $map_field, $endpoint );
		$has_locations = ! ( empty( $locations ) || "''" === trim( $locations ) );

		if ( 3 === $mode && ! $has_locations ) {
			$this->append_inventory_log_message(
				__( 'Inventory sync: no location selected. For "Selected locations", choose at least one location in the plugin settings.', 'netsuite-integration-for-woocommerce' )
			);
			return true;
		}

		if ( $has_locations ) {
			$inventory_predicate = "inventoryitemlocations.location IN ($locations)";
			$assembly_predicate  = "assemblyitemlocations.location IN ($locations)";
		} else {
			$inventory_predicate = '';
			$assembly_predicate  = '';
		}

		$query = $this->build_inventory_location_suiteql(
			$skus_csv,
			$map_field,
			$qty_field,
			$inventory_predicate,
			$assembly_predicate
		);

		$query = apply_filters( 'tm_ns_before_update_inventory', $query, $skus_csv, $map_field, $endpoint, $locations );

		return $this->sync_inventory_from_suiteql( $query, $skus_csv, $map_field, $endpoint, $queued );
	}

	/**
	 * Resolve which NetSuite item types to sync stock for.
	 *
	 * @return string[] Subset of ['inventory','assembly'].
	 */
	private function get_selected_inventory_item_types(): array {
		global $TMWNI_OPTIONS;

		$valid = array( 'inventory', 'assembly' );
		$raw   = $TMWNI_OPTIONS['inventorySyncItemTypes'] ?? null;

		if ( null === $raw && isset( $TMWNI_OPTIONS['inventorySyncItemType'] ) ) {
			$legacy = strtolower( trim( (string) $TMWNI_OPTIONS['inventorySyncItemType'] ) );
			$raw    = ( '' === $legacy || 'both' === $legacy ) ? $valid : $legacy;
		}

		if ( is_string( $raw ) ) {
			$raw = array_map( 'trim', explode( ',', strtolower( $raw ) ) );
		}
		if ( ! is_array( $raw ) ) {
			$raw = $valid;
		}

		$selected = array_values( array_intersect( $valid, array_map( 'strtolower', $raw ) ) );

		return empty( $selected ) ? $valid : $selected;
	}

	/**
	 * Build SuiteQL combining inventoryitemlocations and assemblyitemlocations.
	 */
	private function build_inventory_location_suiteql(
		string $skus_csv,
		string $map_field,
		string $qty_field,
		string $inventory_location_predicate,
		string $assembly_location_predicate
	): array {
		global $TMWNI_OPTIONS;

		$enable_units = ! empty( $TMWNI_OPTIONS['enableUnits'] )
			&& TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['enableUnits'] );

		$item_types    = $this->get_selected_inventory_item_types();
		$use_inventory = in_array( 'inventory', $item_types, true );
		$use_assembly  = in_array( 'assembly', $item_types, true );

		$inventory_where = "item.$map_field IN ($skus_csv)";
		if ( '' !== trim( $inventory_location_predicate ) ) {
			$inventory_where .= " AND $inventory_location_predicate";
		}
		$assembly_where = "item.$map_field IN ($skus_csv)";
		if ( '' !== trim( $assembly_location_predicate ) ) {
			$assembly_where .= " AND $assembly_location_predicate";
		}

		if ( $enable_units ) {
			$inventory_select = "item.$map_field, item.itemtype, unitstypeuom.conversionrate, unitstypeuom.baseunit, inventoryitemlocations.location, inventoryitemlocations.$qty_field";
			$inventory_from   = " FROM inventoryitemlocations LEFT JOIN item ON inventoryitemlocations.item = item.id LEFT JOIN unitstypeuom ON item.stockunit = unitstypeuom.internalid WHERE $inventory_where";

			$assembly_select = "item.$map_field, item.itemtype, unitstypeuom.conversionrate, unitstypeuom.baseunit, assemblyitemlocations.location, assemblyitemlocations.$qty_field";
			$assembly_from   = " FROM assemblyitemlocations LEFT JOIN item ON assemblyitemlocations.item = item.id LEFT JOIN unitstypeuom ON item.stockunit = unitstypeuom.internalid WHERE $assembly_where";
		} else {
			$inventory_select = "item.$map_field, item.itemtype, inventoryitemlocations.location, inventoryitemlocations.$qty_field";
			$inventory_from   = " FROM inventoryitemlocations LEFT JOIN item ON inventoryitemlocations.item = item.id WHERE $inventory_where";

			$assembly_select = "item.$map_field, item.itemtype, assemblyitemlocations.location, assemblyitemlocations.$qty_field";
			$assembly_from   = " FROM assemblyitemlocations LEFT JOIN item ON assemblyitemlocations.item = item.id WHERE $assembly_where";
		}

		$parts = array();
		if ( $use_inventory ) {
			$parts[] = 'SELECT ' . $inventory_select . $inventory_from;
		}
		if ( $use_assembly ) {
			$parts[] = 'SELECT ' . $assembly_select . $assembly_from;
		}

		if ( empty( $parts ) ) {
			$parts[] = 'SELECT ' . $inventory_select . $inventory_from;
		}

		return array(
			'q' => implode( ' UNION ALL ', $parts ),
		);
	}

	/**
	 * Paginated SuiteQL inventory fetch: aggregate all pages, write WC stock only if every page succeeded.
	 */
	private function sync_inventory_from_suiteql(
		array $query,
		string $skus_csv,
		string $map_field,
		string $endpoint,
		bool $queued
	): bool {
		$accumulated_items   = array();
		$all_pages_succeeded = true;
		$current_endpoint    = $endpoint;
		$last_response       = null;

		while ( true ) {
			$api           = new NetsuiteRestAPI();
			$response      = $api->nsRESTRequest( 'post', $current_endpoint, true, $query );
			$last_response = $response;

			if ( ! $this->is_suiteql_response_success( $response ) ) {
				$all_pages_succeeded = false;
				$this->log_inventory_fetch_failure( $response );
				break;
			}

			if ( ! empty( $response['items'] ) && is_array( $response['items'] ) ) {
				$accumulated_items = array_merge( $accumulated_items, $response['items'] );
				update_option( 'tm_rest_web_service_enable', 'yes', false );
			}

			if ( empty( $response['hasMore'] ) ) {
				break;
			}

			$count            = (int) ( $response['count'] ?? 0 );
			$offset           = (int) ( $response['offset'] ?? 0 ) + $count;
			$current_endpoint = "/suiteql?limit=$count&offset=$offset";
		}

		if ( $all_pages_succeeded && ! empty( $accumulated_items ) ) {
			$quantities = $this->aggregate_quantities( $accumulated_items, $skus_csv );
			$this->updateWooQuantity( $quantities, $queued );

			$response_for_action          = is_array( $last_response ) ? $last_response : array();
			$response_for_action['items'] = $accumulated_items;
			do_action( 'tm_ns_after_update_inventory', $response_for_action, $skus_csv, $map_field, $endpoint );
		} elseif ( $all_pages_succeeded ) {
			$this->append_inventory_log_message(
				__( 'No inventory data returned from NetSuite for this batch (no rows for these SKUs/locations, or items not stocked at those locations).', 'netsuite-integration-for-woocommerce' )
			);
		}

		return $all_pages_succeeded;
	}

	/**
	 * True when SuiteQL returned a usable result (not an API/transport error).
	 */
	private function is_suiteql_response_success( $response ): bool {
		return is_array( $response ) && empty( $response['o:errorDetails'] );
	}

	/**
	 * Log inventory API failures (invalid login disables REST flag).
	 */
	private function log_inventory_fetch_failure( $response ): void {
		$response   = is_array( $response ) ? $response : array();
		$error_code = $this->extract_error_code( $response );

		if ( 'INVALID_LOGIN' === $error_code ) {
			update_option( 'tm_rest_web_service_enable', 'no', false );
		}

		$log_reason = ( '' !== (string) $error_code ) ? $error_code : 'Inventory fetch failed';
		$this->handleLog( 0, 0, 'inventory_search', $log_reason );
	}

	/**
	 * Aggregate quantity across multiple locations.
	 */
	private function aggregate_quantities( array $location_data, string $all_skus_csv ): array {
		global $TMWNI_OPTIONS;

		$all_skus_csv = str_replace( '\\/', '/', $all_skus_csv );
		$sku_array    = explode( ', ', str_replace( "'", '', $all_skus_csv ) );
		$sku_array    = array_map(
			static fn( $s ) => str_replace( '\\/', '/', is_string( $s ) ? $s : (string) $s ),
			$sku_array
		);
		$qty_field    = strtolower( $TMWNI_OPTIONS['inventorySyncField'] ?? 'quantityonhand' );

		if ( 'customFieldList' === ( $TMWNI_OPTIONS['sku_mapping_field'] ?? '' ) ) {
			$sku_field = str_replace( 'Field ID: ', '', $TMWNI_OPTIONS['sku_mapping_custom_field'] ?? '' );
		} else {
			$sku_field = strtolower( $TMWNI_OPTIONS['sku_mapping_field'] ?? 'itemid' );
		}

		$totals = [];

		$enable_units = ! empty( $TMWNI_OPTIONS['enableUnits'] )
			&& TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['enableUnits'] );

		foreach ( $location_data as $row ) {
			if ( ! array_key_exists( $qty_field, $row ) ) {
				continue;
			}

			$sku = $row[ $sku_field ] ?? '';
			$sku = str_replace( '\\/', '/', is_string( $sku ) ? $sku : (string) $sku );
			if ( ! in_array( $sku, $sku_array, true ) ) {
				continue;
			}

			$qty = (float) ( $row[ $qty_field ] ?? 0 );
			if ( $enable_units && ! empty( $row['conversionrate'] ) ) {
				$conversion = (float) $row['conversionrate'];
				if ( 0 !== $qty && 0.0 !== $conversion ) {
					$qty = $qty / $conversion;
				}
			}

			$totals[ $sku ] = ( $totals[ $sku ] ?? 0 ) + $qty;
		}

		foreach ( $totals as $sku => $qty ) {
			$totals[ $sku ] = $this->normalize_stock_quantity( $qty );
		}

		return $totals;
	}

	/**
	 * Determine which locations to query based on settings.
	 */
	private function get_active_inventory_locations( string $skus_csv, string $map_field, string $endpoint ): string {
		global $TMWNI_OPTIONS;

		$mode = (int) ( $TMWNI_OPTIONS['inventoryDefaultLocation'] ?? 1 );

		if ( 1 === $mode ) {
			return $this->inventoryAllLocations();
		}

		if ( 3 === $mode ) {
			return $this->inventorySelectedLocations();
		}

		return "''";
	}

	private function inventoryAllLocations(): string {
		$locations = get_option( 'netstuite_locations', [] );
		if ( empty( $locations ) ) {
			return "''";
		}

		$ids = array_map( fn( $id ) => "'$id'", array_keys( $locations ) );
		return implode( ', ', $ids );
	}

	private function inventorySelectedLocations(): string {
		global $TMWNI_OPTIONS;
		$selected = $TMWNI_OPTIONS['netstuite_locations'] ?? array();

		if ( ! is_array( $selected ) ) {
			$selected = array( $selected );
		}

		$selected = array_unique( array_filter( $selected ) );
		if ( empty( $selected ) ) {
			return "''";
		}

		return "'" . implode( "', '", array_map( 'esc_sql', $selected ) ) . "'";
	}

	private function extract_error_code( array $response ): string {
		if ( isset( $response['o:errorDetails'][0]['o:errorCode'] ) ) {
			return $response['o:errorDetails'][0]['o:errorCode'];
		}
		if ( empty( $response['items'] ) ) {
			return 'No items found in response';
		}
		return '';
	}
}
