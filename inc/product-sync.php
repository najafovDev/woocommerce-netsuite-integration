<?php

/**
 * NetSuite product sync and image URL helpers.
 *
 * - Fetches products via SuiteQL
 * - Maps NetSuite fields to WooCommerce
 * - Downloads product images
 * - Caches NetSuite media hash (h param)
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option key for cached NetSuite media hash.
 */
if ( ! defined( 'TMWNI_OPTION_MEDIA_HASH' ) ) {
	define( 'TMWNI_OPTION_MEDIA_HASH', 'tmwni_netsuite_media_hash' );
}

/* -------------------------------------------------------------------------- */
/* Product Sync Class                                                          */
/* -------------------------------------------------------------------------- */

class TMWNI_Product_Sync {

	/** Set once NetSuite reports that this account has no itemtranslation table. */
	const OPTION_NO_ITEMTRANSLATION = 'tmwni_ns_no_itemtranslation';

	protected $settings = array();
	protected $mapping  = array();
	public $product_sync_process;

	/**
	 * Loads product mapping, registers crons, and wires background workers when available.
	 */
	public function __construct() {
		if ( class_exists( 'WP_Background_Process', false ) ) {
			tmwni_require_wp_background_fallbacks();
			$this->product_sync_process = new TMWNI_Product_Sync_Process();
		} else {
			$this->product_sync_process = null;
		}

		add_action( 'init', array( $this, 'register_cron' ) );
		// Cron: Action Scheduler when available; else WooCommerce WP_Background_Process.
		add_action( 'tm_ns_fetch_product', array( $this, 'schedule_products_sync' ) );

		$this->load_settings();

	}

	/**
	 * Schedule a product sync run via Action Scheduler (deduped).
	 */
	public function schedule_products_sync() {
		if ( class_exists( 'TMWNI_Action_Scheduler' ) && TMWNI_Action_Scheduler::is_available() ) {
			TMWNI_Action_Scheduler::maybe_schedule_product_sync();
			return;
		}
		if ( $this->product_sync_process ) {
			$this->sync_products_to_woo( array() );
			return;
		}
		// Last resort: synchronous full import (may timeout on large catalogs).
		$this->sync_products_to_woo( array( 'manual' => true ) );
	}
	

	

	protected function load_settings() {
		$product_opts  = TMWNI_Settings::getTabSettings( 'product_import_settings' );
		$this->mapping = ! empty( $product_opts['product_mapping_fields'] )
			? (array) $product_opts['product_mapping_fields']
			: array();
	}

	

	/**
	 * Schedule or unschedule product sync cron based on Product Import settings.
	 * When enabled with no frequency set, defaults to daily. Uses staggered daily time when frequency is daily.
	 */
	public function register_cron() {
		global $TMWNI_OPTIONS;
		$enabled   = ! empty( $TMWNI_OPTIONS['enableProductSync'] ) && TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['enableProductSync'] );
		$frequency = ! empty( $TMWNI_OPTIONS['productSyncFrequency'] ) ? strtolower( sanitize_text_field( $TMWNI_OPTIONS['productSyncFrequency'] ) ) : 'daily';
	

		if ( ! $enabled ) {
			wp_clear_scheduled_hook( 'tm_ns_fetch_product' );

			// Only re-sync Action Scheduler on the enabled → disabled transition —
			// NOT on every page load (see the matching guard in inventory.php /
			// customer_import.php). Unconditional invalidation deleted the shared
			// schedule hash on every request, which reset ALL recurring catalog
			// jobs' next-run to "1 minute from now" each page view, so they never
			// actually fired on an active site.
			if ( false !== get_option( 'tmwni_product_sync_cron_frequency', false ) ) {
				delete_option( 'tmwni_product_sync_cron_frequency' );
				if ( class_exists( 'TMWNI_Action_Scheduler', false ) ) {
					TMWNI_Action_Scheduler::invalidate_recurring_catalog_schedule();
					if ( TMWNI_Action_Scheduler::uses_action_scheduler_for_catalog_cron() && TMWNI_Action_Scheduler::is_action_scheduler_initialized() ) {
						TMWNI_Action_Scheduler::sync_recurring_catalog_crons();
					}
				}
			}
			return;
		}

		// MYOB-style: recurring Action Scheduler handles the timer when available; no WP-Cron for this hook.
		if ( class_exists( 'TMWNI_Action_Scheduler', false ) && TMWNI_Action_Scheduler::uses_action_scheduler_for_catalog_cron() ) {
			wp_clear_scheduled_hook( 'tm_ns_fetch_product' );
			update_option( 'tmwni_product_sync_cron_frequency', $frequency, false );
		} else {
			if ( 'daily' === $frequency ) {
				$first_run = tmwni_get_staggered_daily_timestamp( 'tm_ns_fetch_product', 2 );
			} else {
				$first_run = time();
			}
			$cron_schedule = tmwni_map_stored_frequency_to_schedule_slug( $frequency );
			tmwni_schedule_plugin_cron( 'tm_ns_fetch_product', $cron_schedule, $first_run );
			update_option( 'tmwni_product_sync_cron_frequency', $frequency, false );
		}

		// Legacy URL trigger — require admin + nonce (prevents unauthenticated catalog import).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- this only decides whether to enter the handler; the nonce is verified just below before anything runs.
		if ( isset( $_GET['product_sync'] ) && 1 === (int) $_GET['product_sync'] ) {
			if ( ! is_admin() || ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'You are not allowed to run product sync from this URL.', 'netsuite-integration-for-woocommerce' ), '', array( 'response' => 403 ) );
			}
			if ( empty( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'tmwni_product_sync' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'netsuite-integration-for-woocommerce' ), '', array( 'response' => 403 ) );
			}
			$this->sync_products_to_woo();
			die( 'done' );
		}
	}

	/**
	 * Process one batch of products from NetSuite into WooCommerce.
	 * Used by the background process; does not recurse or push to queue.
	 *
	 * @param array $args 'limit', 'offset', and optionally 'manual' (true = direct process, no queue).
	 * @return array { 'imported' => int, 'has_more' => bool }
	 */
	public function sync_products_to_woo( $args = array() ) {
		global $TMWNI_OPTIONS;

		$manual = ! empty( $args['manual'] );
		$force  = ! empty( $args['force'] );

		// Ensure options are loaded when not from background (e.g. REST-triggered sync).
		if ( empty( $TMWNI_OPTIONS ) || ! is_array( $TMWNI_OPTIONS ) ) {
			$TMWNI_OPTIONS            = TMWNI_Settings::getTabSettings();
			$GLOBALS['TMWNI_OPTIONS'] = $TMWNI_OPTIONS;
		}

		// Allow manual import even when auto-sync is disabled.
		if ( ! $manual  && ( ! isset( $TMWNI_OPTIONS['enableProductSync'] ) || empty( $TMWNI_OPTIONS['enableProductSync'] ) ) ) {
			return array( 'imported' => 0, 'has_more' => false );
		}

		$limit    = ! empty( $args['limit'] ) ? (int) $args['limit'] : 500;
		$offset   = ! empty( $args['offset'] ) ? (int) $args['offset'] : 0;
		$imported = 0;
		$created  = 0;
		$updated  = 0;

		// Manual import: trigger Node.js push-sync (Node.js fetches all NS pages, pushes each
		// batch to the WP REST receiver which writes products). Blocks until complete.
		if ( $manual ) {
			static::capture_import_run_watermark();
			$ok = static::trigger_push_sync( array( 'limit' => $limit ) );
			if ( $ok && static::is_import_only_modified_enabled() ) {
				static::update_last_sync_timestamp();
			}
			return array( 'imported' => 0, 'created' => 0, 'updated' => 0, 'has_more' => false );
		}

		// Automatic / cron path: schedule Action Scheduler jobs and return quickly.
		if ( class_exists( 'TMWNI_Action_Scheduler' ) && TMWNI_Action_Scheduler::is_available() ) {
			TMWNI_Action_Scheduler::maybe_schedule_product_sync(
				array(
					'limit'  => $limit,
					'offset' => $offset,
				)
			);
			return array( 'imported' => 0, 'has_more' => true );
		}

		// Fallback: push-sync (same path as manual, just without the return-counts expectation).
		static::capture_import_run_watermark();
		$ok = static::trigger_push_sync( array( 'limit' => $limit ) );
		if ( $ok && static::is_import_only_modified_enabled() ) {
			static::update_last_sync_timestamp();
		}
		return array( 'imported' => 0, 'has_more' => false );
	}

	public function dispatch_product_sync_process( $items ) {
		global $TMWNI_OPTIONS;

		if ( empty( $TMWNI_OPTIONS ) || ! is_array( $TMWNI_OPTIONS ) ) {
			$TMWNI_OPTIONS            = TMWNI_Settings::getTabSettings();
			$GLOBALS['TMWNI_OPTIONS'] = $TMWNI_OPTIONS;
		}

		$sku_field = ! empty( $TMWNI_OPTIONS['sku_mapping_field'] ) ? $TMWNI_OPTIONS['sku_mapping_field'] : '';
		if (
			isset( $TMWNI_OPTIONS['sku_mapping_field'] ) &&
			'customFieldList' === $TMWNI_OPTIONS['sku_mapping_field'] &&
			! empty( $TMWNI_OPTIONS['sku_mapping_custom_field'] )
		) {
			$sku_field = $TMWNI_OPTIONS['sku_mapping_custom_field'];
		}
		$imported = 0;
		$created  = 0;
		$updated  = 0;
		$items    = is_array( $items ) ? $items : array();

		$skipped = 0;

		// Only "Both parent and variations" can build a real variable product:
		// it is the one mode where the parent and its children both arrive. In
		// the other modes matrix rows import as plain products, as before.
		$build_variable  = 'all' === self::matrix_import_mode();
		$touched_parents = array();
		$is_create       = false;
		$parent_id       = 0;

		// Items dropped for having no SKU, named rather than counted. A silent
		// ++$skipped is how a NetSuite group that carries an itemid but no UPC
		// code vanished from an import without a word: the merchant had mapped
		// SKU to a field that item type does not fill in. Capped so a
		// misconfigured mapping cannot write a line per item.
		$no_sku_examples = array();

		foreach ( $items as $item ) {
			$sku = $this->get_item_value( $item, $sku_field );
			if ( empty( $sku ) ) {
				++$skipped;

				if ( count( $no_sku_examples ) < 10 ) {
					$ns_id             = $this->get_item_value( $item, 'id' );
					$name              = $this->get_item_value( $item, 'itemid' );
					$no_sku_examples[] = sprintf(
						'%s%s',
						'' !== (string) $ns_id ? 'NetSuite ID ' . $ns_id : 'unknown item',
						'' !== (string) $name ? ' (' . $name . ')' : ''
					);
				}

				continue;
			}

			// Never let one bad row abort the whole batch — log and move on.
			try {
				$matrix = ( $build_variable && isset( $item['_matrix'] ) && is_array( $item['_matrix'] ) ) ? $item['_matrix'] : null;

				if ( $matrix && 'PARENT' === ( $matrix['type'] ?? '' ) ) {
					$product_id = $this->import_matrix_parent( $sku, $item, $matrix, $is_create );
					if ( $product_id ) {
						$touched_parents[ $product_id ] = true;
					}
				} elseif ( $matrix && 'CHILD' === ( $matrix['type'] ?? '' ) ) {
					$product_id = $this->import_matrix_child( $sku, $item, $matrix, $is_create, $parent_id );
					if ( $product_id && $parent_id ) {
						$touched_parents[ $parent_id ] = true;
					}
				} else {
					$product_id = $this->get_product_id_by_sku( $sku );
					$is_create  = empty( $product_id );

					if ( $is_create ) {
						$product_id = $this->create_woo_product( $sku );
					}
				}

				if ( ! $product_id ) {
					++$skipped;
					self::log_sync_error( sprintf( 'Could not resolve/create product for SKU "%s".', $sku ), array( 'sku' => $sku ) );
					continue;
				}

				// For updates: only apply mapping when NetSuite data differs from WooCommerce (skip no-op updates).
				$do_update = $is_create || ! $this->product_matches_netsuite( $product_id, $item );
				if ( $do_update ) {
					/**
					 * Adjust the NetSuite row before it is written to the product.
					 *
					 * Runs for simple, matrix parent and matrix child products
					 * alike, so an add-on does not have to know which kind it is
					 * looking at.
					 *
					 * @since 2.6.1
					 * @param array $item       NetSuite row as received.
					 * @param int   $product_id WooCommerce product being written.
					 * @param bool  $is_create  Whether the product was just created.
					 */
					$item = apply_filters( 'tm_ns_before_product_sync', $item, $product_id, $is_create );

					$this->apply_mapping_to_product( $product_id, $item, $is_create );
				}

				$ns_id = $this->get_item_value( $item, 'id' );
				if ( ! empty( $ns_id ) ) {
					update_post_meta( $product_id, TMWNI_Settings::$ns_product_id, $ns_id );
				}

				/**
				 * A product has finished importing from NetSuite.
				 *
				 * Fired after the NetSuite internal ID has been stored, not
				 * straight after the mapping: a handler that reads
				 * ns_product_id on a newly created product would otherwise find
				 * it empty. Fires for every imported product, including matrix
				 * parents and their variations, and whether or not the mapping
				 * had anything to change.
				 *
				 * @since 2.6.1
				 * @param int   $product_id WooCommerce product ID.
				 * @param array $item       NetSuite row the product was built from.
				 * @param bool  $is_create  True when this run created the product.
				 */
				do_action( 'tm_ns_after_product_sync', $product_id, $item, $is_create );
				++$imported;
				if ( $is_create ) {
					++$created;
				} elseif ( $do_update ) {
					++$updated;
				}
			} catch ( \Throwable $e ) {
				++$skipped;
				self::log_sync_error(
					sprintf( 'Product import failed for SKU "%s": %s', $sku, $e->getMessage() ),
					array( 'sku' => $sku )
				);
				continue;
			}
		}

		// Variations changed under these parents: recompute the parent's price
		// range, stock status and "has children" flags once per parent, not once
		// per variation.
		foreach ( array_keys( $touched_parents ) as $parent ) {
			if ( class_exists( 'WC_Product_Variable' ) ) {
				WC_Product_Variable::sync( (int) $parent );
			}
		}

		if ( ! empty( $no_sku_examples ) ) {
			self::log_sync_error(
				sprintf(
					'%d item(s) in this batch had no value in the SKU field "%s" and were skipped: %s. Change the SKU mapping field under Product Settings if these items should import — not every NetSuite item type fills every field.',
					$skipped,
					'' !== $sku_field ? $sku_field : 'itemid',
					implode( ', ', $no_sku_examples )
				)
			);
		}

		// Group items become grouped products, which can only be assembled once
		// the batch's products exist — a grouped product is nothing but links to
		// other products.
		$this->link_group_children( $items, $sku_field );

		return array(
			'imported' => $imported,
			'created'  => $created,
			'updated'  => $updated,
			'skipped'  => $skipped,
		);
	}


	/**
	 * Turn imported NetSuite group items into WooCommerce grouped products.
	 *
	 * A NetSuite group is a container: on a transaction it explodes into its
	 * member items, and it carries no stock or price of its own. That is what a
	 * WooCommerce grouped product is, so the two map directly — the members
	 * become the children, and WooCommerce derives the price range and stock
	 * status from them.
	 *
	 * Runs after the batch rather than per item, for two reasons. A grouped
	 * product is nothing but links to other products, so its members have to
	 * exist first; and one query answers the whole batch instead of one per
	 * group.
	 *
	 * Which rows are groups is decided by NetSuite, not by the payload: the
	 * query joins back to the parent item and filters on itemtype. That matters
	 * because kits also have rows in itemmember and must keep importing as
	 * simple products — a kit sells as a single unit at its own price, which a
	 * grouped product cannot represent.
	 *
	 * @param array  $items     The batch just imported.
	 * @param string $sku_field NetSuite field holding the SKU.
	 * @return void
	 */
	protected function link_group_children( array $items, string $sku_field ): void {
		if ( ! in_array( 'Group', static::selected_item_types(), true ) ) {
			return;
		}

		if ( ! class_exists( 'WC_Product_Grouped' ) ) {
			return;
		}

		$ns_ids = array();
		foreach ( $items as $item ) {
			$ns_id = (int) $this->get_item_value( $item, 'id' );
			if ( $ns_id > 0 ) {
				$ns_ids[ $ns_id ] = true;
			}
		}

		if ( empty( $ns_ids ) ) {
			return;
		}

		$members = $this->fetch_group_members( array_keys( $ns_ids ), $sku_field );

		foreach ( $members as $parent_ns_id => $member_skus ) {
			$this->apply_group_children( (int) $parent_ns_id, $member_skus );
		}
	}

	/**
	 * Member SKUs for each group in a set of NetSuite item IDs.
	 *
	 * @param int[]  $ns_ids    NetSuite item IDs from this batch.
	 * @param string $sku_field NetSuite field holding the SKU.
	 * @return array<int, string[]> Parent NetSuite ID => member SKUs, in NetSuite's order.
	 */
	protected function fetch_group_members( array $ns_ids, string $sku_field ): array {
		$sku_field = strtolower( trim( $sku_field ) );
		$sku_field = preg_replace( '/^item\./i', '', (string) $sku_field );
		$sku_field = preg_replace( '/[^a-z0-9_]/', '', (string) $sku_field );

		if ( '' === $sku_field ) {
			$sku_field = 'itemid';
		}

		$ids = implode( ',', array_map( 'absint', $ns_ids ) );

		// The join to p is what separates groups from kits: both have rows in
		// itemmember, and only groups may become grouped products.
		$query = "SELECT m.parentitem AS parentitem, i.{$sku_field} AS member_sku"
			. ' FROM itemmember m'
			. ' JOIN item i ON i.id = m.item'
			. ' JOIN item p ON p.id = m.parentitem'
			. " WHERE p.itemtype = 'Group' AND m.parentitem IN ({$ids})";

		$rows = $this->run_suiteql( $query );

		$out = array();
		foreach ( $rows as $row ) {
			$parent = (int) ( $row['parentitem'] ?? 0 );
			$sku    = trim( (string) ( $row['member_sku'] ?? '' ) );

			if ( $parent > 0 && '' !== $sku ) {
				$out[ $parent ][] = $sku;
			}
		}

		return $out;
	}

	/**
	 * Make one product a grouped product holding these members.
	 *
	 * @param int      $parent_ns_id NetSuite internal ID of the group.
	 * @param string[] $member_skus  Member SKUs, in NetSuite's order.
	 * @return void
	 */
	protected function apply_group_children( int $parent_ns_id, array $member_skus ): void {
		$parent_id = $this->product_id_by_ns_id( $parent_ns_id );

		if ( ! $parent_id ) {
			return;
		}

		$children = array();
		$missing  = array();

		foreach ( $member_skus as $sku ) {
			$child_id = $this->get_product_id_by_sku( $sku );

			if ( $child_id ) {
				$children[] = (int) $child_id;
			} else {
				$missing[] = $sku;
			}
		}

		if ( ! empty( $missing ) ) {
			// Named rather than counted, because the fix is to import those
			// SKUs. Not an error: a member outside the imported item types, or
			// not yet reached, is linked by the next sync once it exists.
			self::log_sync_error(
				sprintf(
					'Group product (NetSuite ID %d) is missing %d member(s) in WooCommerce: %s. They will be linked once those products are imported.',
					$parent_ns_id,
					count( $missing ),
					implode( ', ', array_slice( $missing, 0, 20 ) )
				),
				array( 'ns_id' => $parent_ns_id )
			);
		}

		// Switch the type before loading the object: WC_Product_Grouped::save()
		// on a product WooCommerce still believes is simple does not persist
		// children, because the children property belongs to the grouped type.
		$product = wc_get_product( $parent_id );

		if ( ! $product || ! $product->is_type( 'grouped' ) ) {
			wp_set_object_terms( $parent_id, 'grouped', 'product_type' );

			// WooCommerce caches a product's type per id, so without this
			// wc_get_product() hands back the simple product it already built,
			// the instanceof check below fails, and the group silently stays
			// simple with no children — which is exactly how this looked: the
			// member lookup worked, the type change was written, and nothing
			// appeared to happen. The matrix import has always done this for
			// the same reason.
			self::forget_product_type_cache( $parent_id );

			$product = wc_get_product( $parent_id );
		}

		if ( ! $product instanceof WC_Product_Grouped ) {
			return;
		}

		// An empty member list would otherwise clear a group that is only
		// temporarily unresolvable — better to leave the previous children in
		// place than to empty the product on a bad sync.
		if ( empty( $children ) ) {
			return;
		}

		$existing = array_map( 'intval', (array) $product->get_children() );

		if ( $existing === $children ) {
			return;
		}

		$product->set_children( $children );
		$product->save();
	}

	/**
	 * Find a product by the NetSuite internal ID stored on it.
	 *
	 * @param int $ns_id NetSuite internal ID.
	 * @return int Product ID, 0 when none.
	 */
	protected function product_id_by_ns_id( int $ns_id ): int {
		global $wpdb;

		if ( $ns_id <= 0 ) {
			return 0;
		}

		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
				TMWNI_Settings::$ns_product_id,
				(string) $ns_id
			)
		);

		return (int) $id;
	}

	/**
	 * Run a SuiteQL query in whichever mode the plugin is in.
	 *
	 * REST mode has no NetSuite credentials locally — they live on the
	 * connector — so the query goes through it. SOAP mode talks to NetSuite
	 * directly, as the rest of the import does.
	 *
	 * @param string $query SuiteQL.
	 * @return array<int, array<string, mixed>> Result rows, empty on failure.
	 */
	protected function run_suiteql( string $query ): array {
		try {
			if ( TMWNI_Settings::is_soap_mode() ) {
				require_once TMWNI_DIR . 'inc/NS_Restlet/netsuiteRestAPI.php';

				$client   = new NetsuiteRESTAPI();
				$response = $client->nsRESTRequest( 'post', '/suiteql?limit=1000', true, array( 'q' => $query ) );
			} else {
				$client   = new TMWNI_API_Client();
				$response = $client->suiteql( $query, 1000 );
			}
		} catch ( \Throwable $e ) {
			self::log_sync_error( sprintf( 'Group member lookup failed: %s', $e->getMessage() ), array() );
			return array();
		}

		if ( ! is_array( $response ) || empty( $response['items'] ) || ! is_array( $response['items'] ) ) {
			return array();
		}

		return $response['items'];
	}

	/**
	 * Whether "Import Only Modified Products" is enabled (default true).
	 * Public for {@see TMWNI_Action_Scheduler} parent sync completion.
	 *
	 * @return bool
	 */
	public static function is_import_only_modified_enabled() {
		global $TMWNI_OPTIONS;
		if ( isset( $TMWNI_OPTIONS['product_import_only_modified'] ) && !empty( $TMWNI_OPTIONS['product_import_only_modified'] ) ) {
			return TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['product_import_only_modified'] );
		}
		return false;
	}
	

	/**
	 * Get last product sync timestamp (for "Import Only Modified" filter). Stored in UTC.
	 *
	 * @return string Empty string if never synced.
	 */
	protected static function get_last_sync_timestamp() {
		$ts = get_option( 'tmwni_product_last_sync', '' );
		return is_string( $ts ) ? trim( $ts ) : '';
	}

	/**
	 * Record import-run start time for the modified-products watermark (call at offset 0).
	 *
	 * The watermark is committed on successful completion via {@see update_last_sync_timestamp()}.
	 * Using run-start (not run-end) avoids missing NetSuite rows modified during a long import.
	 *
	 * @param string $run_id Optional Action Scheduler run id.
	 */
	public static function capture_import_run_watermark( string $run_id = '' ): void {
		if ( ! static::is_import_only_modified_enabled() ) {
			return;
		}

		$ts = current_time( 'Y-m-d H:i:s', true );

		if ( '' !== $run_id ) {
			set_transient(
				'tmwni_product_watermark_' . sanitize_key( $run_id ),
				$ts,
				DAY_IN_SECONDS
			);
			return;
		}

		update_option( 'tmwni_product_pending_watermark', $ts, false );
	}

	/**
	 * Commit last-sync watermark after a successful full import (import-only-modified).
	 *
	 * Uses the timestamp captured at run start when available; otherwise current UTC time.
	 *
	 * @param string $run_id Optional Action Scheduler run id.
	 */
	public static function update_last_sync_timestamp( string $run_id = '' ): void {
		$ts = static::take_pending_import_watermark( $run_id );
		if ( '' === $ts ) {
			$ts = current_time( 'Y-m-d H:i:s', true );
		}

		update_option( 'tmwni_product_last_sync', $ts, false );
	}

	/**
	 * Reads and clears the pending import watermark (per-run transient or global option).
	 *
	 * @param string $run_id Optional Action Scheduler run id.
	 * @return string Pending watermark timestamp or empty.
	 */
	protected static function take_pending_import_watermark( string $run_id = '' ): string {
		if ( '' !== $run_id ) {
			$key = 'tmwni_product_watermark_' . sanitize_key( $run_id );
			$ts  = get_transient( $key );
			delete_transient( $key );
		} else {
			$ts = get_option( 'tmwni_product_pending_watermark', '' );
			delete_option( 'tmwni_product_pending_watermark' );
		}

		return is_string( $ts ) ? trim( $ts ) : '';
	}

	/**
	 * Whether items marked inactive in NetSuite should be skipped.
	 *
	 * Always yes. An item deactivated in NetSuite should stop maintaining its
	 * product on the website, and there is no case for the opposite that is worth
	 * a setting — so this is behaviour, not configuration.
	 *
	 * The filter remains as an escape hatch for a site with a genuine reason to
	 * import inactive items, but nothing in the UI switches it off.
	 *
	 * @since 2.5.8
	 * @param bool $exclude Whether to skip inactive items.
	 */
	protected static function exclude_inactive_items(): bool {
		return (bool) apply_filters( 'tmwni_product_import_exclude_inactive', true );
	}

	/**
	 * The NetSuite item types to import, from the "Item types to sync" chips.
	 *
	 * "Matrix" appears in the same chip row for the merchant's convenience, but
	 * it is not a NetSuite item type — matrix is a property of an inventory or
	 * assembly item, not a type of its own. It is filtered out here so it can
	 * never reach `itemtype IN (...)`, where it would match nothing and silently
	 * empty the import.
	 *
	 * @return string[]
	 */
	protected static function selected_item_types(): array {
		global $TMWNI_OPTIONS;

		$raw = isset( $TMWNI_OPTIONS['ns_sync_item_types'] ) ? $TMWNI_OPTIONS['ns_sync_item_types'] : array();
		if ( ! is_array( $raw ) ) {
			$raw = is_string( $raw ) && '' !== $raw ? array_map( 'trim', explode( ',', $raw ) ) : array();
		}

		// Kit items carry no stock of their own (NetSuite holds that on the
		// components), so inventory sync will not cover them — price sync and
		// order sync both work normally.
		//
		// Group items are the same in that respect and go further: a NetSuite
		// group is a container that explodes into its members on a transaction,
		// which is what a WooCommerce grouped product is. They import as
		// grouped products and their members become the children; see
		// link_group_children().
		$allowed = array( 'InvtPart', 'Assembly', 'Kit', 'Group' );
		$types   = array_values( array_filter( $raw, static fn( $v ) => is_string( $v ) && in_array( $v, $allowed, true ) ) );

		if ( ! empty( $types ) ) {
			return $types;
		}

		// Matrix ticked on its own means "matrix items only" — return no plain
		// types rather than falling back to Inventory, which quietly imported
		// every plain inventory item alongside the matrix items asked for.
		if ( in_array( 'Matrix', array_map( 'strval', $raw ), true ) ) {
			return array();
		}

		// Nothing selected at all: the long-standing default.
		return array( 'InvtPart' );
	}

	/**
	 * Whether the merchant asked for matrix items at all.
	 *
	 * @return bool
	 */
	protected static function matrix_items_selected(): bool {
		global $TMWNI_OPTIONS;

		$raw = isset( $TMWNI_OPTIONS['ns_sync_item_types'] ) ? $TMWNI_OPTIONS['ns_sync_item_types'] : array();
		if ( ! is_array( $raw ) ) {
			$raw = is_string( $raw ) && '' !== $raw ? array_map( 'trim', explode( ',', $raw ) ) : array();
		}

		return in_array( 'Matrix', array_map( 'strval', $raw ), true );
	}

	/**
	 * Which half of a matrix (variation) set to import.
	 *
	 * 'parents'  — the matrix parent only, which becomes a variable product.
	 *              The long-standing default; unchanged for existing sites.
	 * 'children' — each variation as its own standalone product, for merchants
	 *              who sell the variations individually.
	 * 'all'      — both.
	 *
	 * @since 2.5.8
	 * @param string $mode One of 'parents', 'children', 'all'.
	 */
	protected static function matrix_import_mode(): string {
		global $TMWNI_OPTIONS;

		// A site that has never saved the Product Import screen since upgrading
		// has no matrix setting stored, and no Matrix chip selected either —
		// because neither existed when it was last configured. Reading the chip
		// there would mean "no matrix items", silently dropping the matrix
		// parents that site has always imported. So until the merchant saves the
		// screen and states an intention, keep doing what earlier versions did.
		if ( ! isset( $TMWNI_OPTIONS['ns_import_matrix_mode'] ) ) {
			$stored = 'parents';
		} else {
			// Matrix chip off means "no matrix items at all" — a state the
			// dropdown alone could not express, and one no previous version
			// offered.
			$stored = self::matrix_items_selected()
				? (string) $TMWNI_OPTIONS['ns_import_matrix_mode']
				: 'none';
		}

		$mode = (string) apply_filters( 'tmwni_product_import_matrix_mode', $stored );

		return in_array( $mode, array( 'parents', 'children', 'all', 'none' ), true ) ? $mode : 'parents';
	}

	/**
	 * Trigger the Node.js push-sync for products: Node.js fetches all NetSuite pages and
	 * POSTs each batch to the WP REST push endpoint, which writes products into WooCommerce.
	 * Blocks until Node.js finishes (uses SYNC_TIMEOUT).
	 *
	 * @param array $args Optional: limit, run_id (for progress watermarks).
	 * @return bool True when Node.js returned 200; false on error.
	 */
	public static function trigger_push_sync( array $args = array() ): bool {
		global $TMWNI_OPTIONS;

		if ( TMWNI_Settings::is_soap_mode() ) {
			return static::trigger_soap_sync( $args );
		}

		if ( ! class_exists( 'TMWNI_Sync_Receiver' ) ) {
			require_once TMWNI_DIR . 'inc/class-tmwni-sync-receiver.php';
		}

		$limit     = isset( $args['limit'] ) ? (int) $args['limit'] : 500;
		$run_id    = isset( $args['run_id'] ) ? sanitize_text_field( (string) $args['run_id'] ) : '';
		$sku_field = ! empty( $TMWNI_OPTIONS['sku_mapping_field'] ) ? $TMWNI_OPTIONS['sku_mapping_field'] : '';
		if ( 'customFieldList' === ( $TMWNI_OPTIONS['sku_mapping_field'] ?? '' ) && ! empty( $TMWNI_OPTIONS['sku_mapping_custom_field'] ) ) {
			$sku_field = $TMWNI_OPTIONS['sku_mapping_custom_field'];
		}
		$sku_field = strtolower( trim( $sku_field ) );

		// Raw mapping sent to Node.js; Node.js builds the SELECT column list.
		$mapping_fields = isset( $TMWNI_OPTIONS['product_mapping_fields'] ) && is_array( $TMWNI_OPTIONS['product_mapping_fields'] )
			? $TMWNI_OPTIONS['product_mapping_fields']
			: array();
		if ( empty( $mapping_fields ) ) {
			$product_opts   = TMWNI_Settings::getTabSettings( 'product_import_settings' );
			$mapping_fields = isset( $product_opts['product_mapping_fields'] ) && is_array( $product_opts['product_mapping_fields'] )
				? $product_opts['product_mapping_fields']
				: array();
		}

		$item_types = static::selected_item_types();

		$since_date = null;
		if ( static::is_import_only_modified_enabled() ) {
			$last_sync = static::get_last_sync_timestamp();
			if ( '' !== $last_sync ) {
				$since_date = $last_sync;
			}
		}

		$options = array(
			'limit'          => $limit,
			'run_id'         => $run_id,
			'mapping_fields' => $mapping_fields,
			'sku_field'      => $sku_field,
			'filters'        => array(
				'item_types'        => $item_types,
				'since_date'        => $since_date,
				'ns_woo_identifier' => ! empty( $TMWNI_OPTIONS['ns_woo_identifier'] ) ? $TMWNI_OPTIONS['ns_woo_identifier'] : null,
				// Kept for connectors that predate matrix_mode; 'parents' and 'all'
				// are the two states it was able to express.
				'exclude_matrix'    => 'all' !== static::matrix_import_mode(),
				'matrix_mode'       => static::matrix_import_mode(),
				'exclude_inactive'  => static::exclude_inactive_items(),
			),
		);

		/**
		 * Fetch the products ourselves instead of having the connector post them
		 * in. The push path needs an inbound request to reach WordPress, which is
		 * exactly what a staging-site password prompt, a WAF or a CDN challenge
		 * blocks — the import then fails with "blocked by a firewall or CDN"
		 * through no fault of the merchant's settings. Pulling is entirely
		 * outbound, so none of that applies.
		 *
		 * @since 2.5.8
		 * @param bool $use_pull Filter to false to restore the legacy push path.
		 */
		if ( apply_filters( 'tmwni_use_pull_sync', true, 'products' ) ) {
			if ( static::trigger_pull_sync( $options ) ) {
				return true;
			}

			// See the tmwni_allow_push_fallback docblock in inc/inventory.php.
			$pull_reason = '' !== static::$last_pull_error ? ' (' . static::$last_pull_error . ')' : '';

			if ( ! apply_filters( 'tmwni_allow_push_fallback', true, 'products' ) ) {
				self::log_sync_error( sprintf( 'Direct product fetch failed%s and the callback retry is disabled on this site, so this run was stopped.', $pull_reason ) );
				return false;
			}

			self::log_sync_error( sprintf( 'Direct product fetch was unavailable%s; retrying via the callback method. If this site is behind a firewall, CDN or password protection, that method may be blocked.', $pull_reason ) );
		}

		$secret = TMWNI_Sync_Receiver::generate_secret( 'products' );
		$result = ( new TMWNI_API_Client() )->sync_post( '/api/sync/start', array(
			'type'            => 'products',
			'callback_url'    => apply_filters( 'tmwni_push_callback_url', get_rest_url( null, 'tmwni/v1/push/products' ), 'products' ),
			'callback_secret' => $secret,
			'options'         => $options,
		) );
		TMWNI_Sync_Receiver::revoke_secret( 'products' );

		return false !== $result;
	}

	/**
	 * Why the last direct (pull) fetch failed, so the push fallback's log entry
	 * can name the cause instead of pointing at an entry that was never written.
	 *
	 * @var string
	 */
	protected static $last_pull_error = '';

	/**
	 * REST mode: page through NetSuite by asking the connector for one page at a
	 * time and writing each page into WooCommerce here, exactly as the push
	 * receiver does. Same rows, same processing — only the direction differs.
	 *
	 * @param array $options The options block /api/sync/start would have received.
	 * @return bool True when the whole catalogue was fetched and imported; false
	 *              if the connector could not serve the pull endpoint at all, so
	 *              the caller can fall back to the push path.
	 */
	/**
	 * True when the last trigger_pull_sync() handed its remaining pages to a
	 * follow-up action instead of finishing. The caller must then NOT mark the
	 * run complete or move the "only modified" watermark: the import is still
	 * in flight, and a watermark committed here would make the next run skip
	 * everything the unfinished pages had not yet written.
	 *
	 * @var bool
	 */
	protected static $pull_deferred = false;

	/**
	 * Continue a pull run that ran out of time, from the offset it stopped at.
	 *
	 * Public because the Action Scheduler worker lives in another class;
	 * trigger_pull_sync() itself stays protected.
	 *
	 * @param array $options Options the run started with.
	 * @param int   $offset  Offset to resume from.
	 * @return bool False when the connector could not be reached.
	 */
	public static function resume_pull_sync( array $options, int $offset ): bool {
		return static::trigger_pull_sync( $options, $offset );
	}

	/**
	 * Whether the last pull deferred its remaining pages.
	 */
	public static function pull_was_deferred(): bool {
		return (bool) static::$pull_deferred;
	}

	/**
	 * Seconds a single pull action may spend importing before it hands the rest
	 * to a follow-up action.
	 *
	 * Action Scheduler treats an action still running after 300 seconds as
	 * stuck and marks it failed, so the budget leaves room for the page that is
	 * already in flight when the deadline passes — the deadline is only checked
	 * between pages, never inside one.
	 *
	 * Measured on the development catalogue: a 500-item page costs about 1.7s
	 * when the products already exist and the writes are no-ops, and about 36s
	 * when every item is new (roughly 14 creations a second). A 60s budget plus
	 * a worst-case page therefore lands near 96s, comfortably inside the 300s
	 * threshold even on a host several times slower than this one.
	 *
	 * Where PHP's own limit is lower than the budget we take 60% of it.
	 */
	protected static function pull_time_budget(): int {
		$ceiling = 60;
		$php_cap = (int) ini_get( 'max_execution_time' );

		if ( $php_cap > 0 ) {
			return max( 20, min( $ceiling, (int) floor( $php_cap * 0.6 ) ) );
		}

		return $ceiling;
	}

	/**
	 * Queue the rest of a pull run as its own action.
	 *
	 * @param array $options Same options the run started with.
	 * @param int   $offset  Offset the next page starts at.
	 * @return bool False when Action Scheduler cannot take it.
	 */
	protected static function schedule_pull_continuation( array $options, int $offset ): bool {
		if ( ! class_exists( 'TMWNI_Action_Scheduler' ) || ! TMWNI_Action_Scheduler::is_available() ) {
			return false;
		}

		TMWNI_Settings::write_log_to_db(
			'1',
			0,
			'product-sync',
			sprintf(
				'Product import reached its time budget after %1$d products; the remaining pages continue in a follow-up background task (run %2$s).',
				$offset,
				(string) ( $options['run_id'] ?? '' )
			)
		);

		return TMWNI_Action_Scheduler::schedule_product_pull_page( $options, $offset );
	}

	protected static function trigger_pull_sync( array $options, int $start_offset = 0 ): bool {
		$run_id = (string) ( $options['run_id'] ?? '' );
		$offset = max( 0, $start_offset );
		$sync   = new self();
		$client = new TMWNI_API_Client();

		static::$pull_deferred = false;

		// Guards against a malformed hasMore/next_offset ever looping forever;
		// 2000 pages is far beyond any real catalogue at these page sizes.
		$max_pages = 2000;

		$deadline = microtime( true ) + static::pull_time_budget();

		for ( $page_num = 0; $page_num < $max_pages; $page_num++ ) {
			$response = $client->sync_post(
				'/api/sync/pull',
				array(
					'type'    => 'products',
					'offset'  => $offset,
					'options' => $options,
				)
			);

			// Transport failure or an older connector without this endpoint. On
			// the first page fall back to push; once pages have already been
			// imported, stop and report failure rather than re-importing
			// everything through the other path.
			if ( false === $response || ! is_array( $response ) ) {
				// Keep the reason so the push fallback's log entry can name it.
				// Without this a direct fetch that failed for its own reason was
				// indistinguishable from one that was merely unavailable.
				static::$last_pull_error = $client->last_error ? $client->last_error : '';
				return false;
			}

			// request() already unwraps a { success, data } envelope; accept the
			// wrapped shape too so a change on the connector can't silently turn
			// a full import into "0 imported".
			$data  = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : $response;
			$items = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array();

			if ( ! empty( $items ) ) {
				$result = $sync->dispatch_product_sync_process( $items );

				if ( '' !== $run_id && class_exists( 'TMWNI_Action_Scheduler', false ) ) {
					TMWNI_Action_Scheduler::increment_product_import_progress(
						$run_id,
						(int) ( $result['created'] ?? 0 ),
						(int) ( $result['updated'] ?? 0 )
					);
				}
			}

			if ( empty( $data['hasMore'] ) ) {
				return true;
			}

			$next = isset( $data['next_offset'] ) ? (int) $data['next_offset'] : 0;
			if ( $next <= $offset ) {
				// No forward progress — stop rather than request the same page forever.
				return true;
			}
			$offset = $next;

			// Out of time: hand the remaining pages to a fresh scheduled action
			// rather than run until PHP kills the process. A 3,741-product
			// catalogue took over 1,200 seconds in one action and died with
			// "Maximum execution time exceeded", having already been flagged as
			// stuck at 300s — and on a typical shared host, where the limit is
			// 60 to 300 seconds, the import could never finish at all: every
			// attempt died partway and the retry started again from offset 0.
			if ( microtime( true ) >= $deadline ) {
				if ( static::schedule_pull_continuation( $options, $offset ) ) {
					static::$pull_deferred = true;
					return true;
				}
				// Nothing to continue with (Action Scheduler unavailable) — carry
				// on in this request and accept the old behaviour.
				$deadline = microtime( true ) + static::pull_time_budget();
			}
		}

		self::log_sync_error( 'Product import stopped after ' . $max_pages . ' pages — the connector kept reporting more results.' );

		return true;
	}

	/**
	 * SOAP mode: paginate NetSuite directly via SuiteQL (inc/NS_Restlet) —
	 * no Node connector server — feeding pages into the same
	 * dispatch_product_sync_process() the REST/Node.js receiver uses.
	 *
	 * @param array $args Optional: limit, run_id (for progress watermarks).
	 * @return bool True when the full paginated fetch completed without error.
	 */
	private static function trigger_soap_sync( array $args = array() ): bool {
		$limit  = isset( $args['limit'] ) ? (int) $args['limit'] : 500;
		$run_id = isset( $args['run_id'] ) ? sanitize_text_field( (string) $args['run_id'] ) : '';
		$offset = 0;
		$sync   = new self();

		try {
			while ( true ) {
				$response = static::fetch_products_from_netsuite( $limit, $offset );
				if ( empty( $response['items'] ) || ! is_array( $response['items'] ) ) {
					return true;
				}

				$result = $sync->dispatch_product_sync_process( $response['items'] );

				if ( '' !== $run_id && class_exists( 'TMWNI_Action_Scheduler', false ) ) {
					TMWNI_Action_Scheduler::increment_product_import_progress(
						$run_id,
						(int) ( $result['created'] ?? 0 ),
						(int) ( $result['updated'] ?? 0 )
					);
				}

				if ( empty( $response['hasMore'] ) ) {
					return true;
				}

				$count  = isset( $response['count'] ) ? (int) $response['count'] : $limit;
				$offset = isset( $response['offset'] ) ? (int) $response['offset'] + $count : $offset + $count;
			}
		} catch ( \Throwable $e ) {
			self::log_sync_error( 'SOAP product sync failed: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * SOAP mode: SuiteQL fetch for one page of items, direct to NetSuite (no
	 * Node connector server).
	 *
	 * Sales Description is normally read from NetSuite's translation table so a
	 * multi-language account gets translated text. That table only exists when
	 * the Multi-Language feature is enabled — on every other account the join
	 * fails the whole query with "Record 'itemtranslation' was not found", and
	 * the entire product import with it. So: try the join, and if NetSuite says
	 * the table isn't there, remember that for this site and read the
	 * description from the item record instead. The REST connector does the
	 * same.
	 *
	 * @param int $limit  Page size.
	 * @param int $offset SuiteQL offset.
	 * @return array<string, mixed> Decoded API response (items list shape) or empty on failure.
	 */
	public static function fetch_products_from_netsuite( $limit, $offset ) {
		require_once TMWNI_DIR . 'inc/NS_Restlet/netsuiteRestAPI.php';

		$col_set  = static::get_suiteql_column_set();
		$use_join = ! empty( $col_set['salesdescription'] )
			&& ! get_option( self::OPTION_NO_ITEMTRANSLATION, false );

		$endpoint = "/suiteql?limit={$limit}&offset={$offset}";
		$client   = new NetsuiteRESTAPI();
		$response = $client->nsRESTRequest( 'post', $endpoint, true, array( 'q' => static::build_product_suiteql( $use_join ) ) );

		if ( $use_join && static::is_missing_itemtranslation( $response ) ) {
			update_option( self::OPTION_NO_ITEMTRANSLATION, 1, false );
			$response = $client->nsRESTRequest( 'post', $endpoint, true, array( 'q' => static::build_product_suiteql( false ) ) );
		}

		return is_array( $response ) ? $response : array();
	}

	/**
	 * Whether a SuiteQL response is NetSuite saying the translation table does
	 * not exist on this account.
	 *
	 * Matched on the message rather than a field path because the SOAP-mode
	 * REST client returns NetSuite's error body in more than one shape.
	 *
	 * @param mixed $response Decoded response from nsRESTRequest().
	 */
	protected static function is_missing_itemtranslation( $response ): bool {
		$text = is_string( $response ) ? $response : wp_json_encode( $response );

		return is_string( $text ) && false !== stripos( $text, "itemtranslation' was not found" );
	}

	/**
	 * SOAP mode: the product SuiteQL, with or without the translation join.
	 *
	 * @param bool $use_join Whether to read Sales Description from itemtranslation.
	 * @return string
	 */
	protected static function build_product_suiteql( bool $use_join ): string {
		global $TMWNI_OPTIONS;

		$sku_field = ! empty( $TMWNI_OPTIONS['sku_mapping_field'] ) ? $TMWNI_OPTIONS['sku_mapping_field'] : '';
		if (
			isset( $TMWNI_OPTIONS['sku_mapping_field'] ) &&
			'customFieldList' === $TMWNI_OPTIONS['sku_mapping_field'] &&
			! empty( $TMWNI_OPTIONS['sku_mapping_custom_field'] )
		) {
			$sku_field = $TMWNI_OPTIONS['sku_mapping_custom_field'];
		}
		// NetSuite's UI presents a custom field as "Field ID: custitem_x" and
		// merchants paste it that way. item.php and inventory.php already strip
		// the prefix; this path did not, so the label itself was emitted as part
		// of the column name.
		$sku_field = str_replace( 'Field ID: ', '', (string) $sku_field );
		$sku_field = strtolower( trim( $sku_field ) );

		$item_types = static::selected_item_types();

		$table_alias = $use_join ? 'i' : 'item';

		// Plain items and matrix items are separate groups, joined with OR — the
		// same scope as the REST connector's buildItemScopeClause(), so both
		// modes import the same catalogue from the same NetSuite account.
		$matrix_mode = static::matrix_import_mode();
		$groups      = array();

		if ( ! empty( $item_types ) ) {
			$list     = "'" . implode( "','", array_map( 'esc_sql', $item_types ) ) . "'";
			// IS NULL OR NOT IN, not IS NULL alone: NetSuite may return a plain
			// item's matrixtype as NULL or as an empty string (see the connector's
			// buildItemScopeClause()).
			$groups[] = "({$table_alias}.itemtype IN ({$list}) AND ({$table_alias}.matrixtype IS NULL OR {$table_alias}.matrixtype NOT IN ('PARENT','CHILD')))";
		}

		if ( 'none' !== $matrix_mode ) {
			$which    = 'parents' === $matrix_mode ? "= 'PARENT'"
				: ( 'children' === $matrix_mode ? "= 'CHILD'" : "IN ('PARENT','CHILD')" );
			$groups[] = "({$table_alias}.itemtype IN ('InvtPart','Assembly') AND {$table_alias}.matrixtype {$which})";
		}

		if ( empty( $groups ) ) {
			$groups[] = "({$table_alias}.itemtype IN ('InvtPart') AND ({$table_alias}.matrixtype IS NULL OR {$table_alias}.matrixtype NOT IN ('PARENT','CHILD')))";
		}

		$where_parts = array( '(' . implode( ' OR ', $groups ) . ')' );

		if ( static::exclude_inactive_items() ) {
			$where_parts[] = "({$table_alias}.isinactive='F' OR {$table_alias}.isinactive IS NULL)";
		}

		// When "Import Only Modified Products" is on and we have a last_sync, filter by lastmodifieddate.
		$import_only_modified = static::is_import_only_modified_enabled();
		$last_sync            = static::get_last_sync_timestamp();
		if ( $import_only_modified && '' !== $last_sync ) {
			$safe_ts       = esc_sql( $last_sync );
			$where_parts[] = "{$table_alias}.lastmodifieddate >= TO_TIMESTAMP('" . $safe_ts . "', 'YYYY-MM-DD HH24:MI:SS')";
		}

		// "Filter by NetSuite field": only import items whose checkbox field is
		// ticked. The field was added to the SELECT list (see
		// get_suiteql_column_set()) but never to the WHERE clause, so SOAP mode
		// silently imported every item regardless of the setting — REST mode has
		// always applied it. NetSuite returns checkbox columns as 'T'/'F' in
		// SuiteQL, so match REST's `= 'T'` exactly.
		if ( ! empty( $TMWNI_OPTIONS['ns_woo_identifier'] ) ) {
			$filter_field = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $TMWNI_OPTIONS['ns_woo_identifier'] );
			if ( '' !== $filter_field ) {
				$where_parts[] = "{$table_alias}.{$filter_field} = 'T'";
			}
		}

		$where = implode( ' AND ', $where_parts );
		$cols  = implode( ', ', static::get_suiteql_select_columns( $use_join, $sku_field ) );

		if ( $use_join ) {
			$from = "FROM item i\nLEFT JOIN itemtranslation it ON it.item = i.id";
		} else {
			$from = 'FROM item';
		}

		return "SELECT {$cols} {$from} WHERE {$where}";
	}

	/**
	 * SOAP mode: set of NetSuite field names to select (from mapping). Used
	 * to decide the itemtranslation JOIN and SELECT list.
	 *
	 * @return array Associative array of field name => true.
	 */
	protected static function get_suiteql_column_set() {
		global $TMWNI_OPTIONS;
		$standard_ns_keys = array(
			'ns_field_title',
			'ns_field_description',
			'ns_field_short_description',
			'ns_field_tags',
			'ns_field_weight',
			'ns_field_height',
			'ns_field_length',
			'ns_field_width',
			'ns_field_product_image',
			'ns_field_product_gallery_images',
		);

		$col_set = array();

		$col_set['id']               = true;
		$col_set['lastmodifieddate'] = true;
		if ( ! empty( $TMWNI_OPTIONS['ns_woo_identifier'] ) ) {
			$ident             = preg_replace( '/[^a-zA-Z0-9_]/', '', $TMWNI_OPTIONS['ns_woo_identifier'] );
			$col_set[ $ident ] = true;
		}

		$mapping_fields = isset( $TMWNI_OPTIONS['product_mapping_fields'] ) && is_array( $TMWNI_OPTIONS['product_mapping_fields'] )
			? $TMWNI_OPTIONS['product_mapping_fields']
			: array();
		if ( empty( $mapping_fields ) ) {
			$product_opts   = TMWNI_Settings::getTabSettings( 'product_import_settings' );
			$mapping_fields = isset( $product_opts['product_mapping_fields'] ) && is_array( $product_opts['product_mapping_fields'] )
				? $product_opts['product_mapping_fields']
				: array();
		}
		foreach ( $mapping_fields as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			foreach ( $standard_ns_keys as $key ) {
				if ( ! empty( $row[ $key ] ) && is_string( $row[ $key ] ) ) {
					$f = trim( $row[ $key ] );
					$f = preg_replace( '/^item\./i', '', $f );
					$f = preg_replace( '/[^a-zA-Z0-9_.-]/', '', $f );
					if ( '' !== $f ) {
						$col_set[ $f ] = true;
					}
				}
			}
			if ( ! empty( $row['ns_field'] ) && is_string( $row['ns_field'] ) ) {
				$f = trim( $row['ns_field'] );
				$f = preg_replace( '/^item\./i', '', $f );
				$f = preg_replace( '/[^a-zA-Z0-9_.-]/', '', $f );
				if ( '' !== $f ) {
					$col_set[ $f ] = true;
				}
			}
		}

		return $col_set;
	}

	/**
	 * SOAP mode: build SuiteQL SELECT column list from mapping. When
	 * salesdescription is requested, use itemtranslation JOIN and select
	 * it.salesdescription (see fetch_products_from_netsuite).
	 *
	 * @param bool  $use_itemtranslation_join When true, use alias i for item and it.salesdescription for salesdescription.
	 * @param array $required_fields          Extra item fields that must be included in SELECT.
	 * @return array List of column expressions.
	 */
	protected static function get_suiteql_select_columns( $use_itemtranslation_join = false, $required_fields = '' ) {
		$col_set = static::get_suiteql_column_set();

		// A NetSuite column name, and nothing else.
		//
		// This value reaches here from the SKU mapping setting, which any Shop
		// Manager can save, and it is interpolated straight into the SELECT list
		// of a query sent to the merchant's own NetSuite account. Anything
		// outside an identifier is SuiteQL the merchant never wrote: a stored
		// "id FROM customer WHERE rownum=1 --" turned the item query into a
		// customer query. The same rule ns_woo_identifier and
		// fetch_group_members are already held to.
		$required_fields = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $required_fields );
		if ( '' !== $required_fields ) {
			$col_set[ $required_fields ] = true;
		}
		$cols = array();

		foreach ( array_keys( $col_set ) as $field ) {
			if ( $use_itemtranslation_join ) {
				if ( 'salesdescription' === $field ) {
					$cols[] = 'it.salesdescription AS salesdescription';
				} else {
					$cols[] = 'i.' . $field;
				}
			} else {
				// Reached with salesdescription mapped only on accounts that have
				// no translation table (see fetch_products_from_netsuite()). The
				// item record carries salesdescription itself, which is the right
				// source for a single-language account.
				$cols[] = 'item.' . $field;
			}
		}

		return $cols;
	}

	protected static function get_item_value( $item, $field ) {
		$field = strtolower( trim( $field ) );
		$keys  = array( "item_{$field}", $field );

		foreach ( $keys as $key ) {
			if ( isset( $item[ $key ] ) ) {
				return is_array( $item[ $key ] ) && isset( $item[ $key ]['value'] )
					? $item[ $key ]['value']
					: $item[ $key ];
			}
		}
		return null;
	}

	protected static function get_product_id_by_sku( $sku ) {
		$sku = (string) $sku;
		if ( '' === $sku ) {
			return 0;
		}

		// Prefer WooCommerce's lookup — it ignores trashed products and uses the
		// product meta lookup table (HPOS-safe).
		$product_id = function_exists( 'wc_get_product_id_by_sku' ) ? (int) wc_get_product_id_by_sku( $sku ) : 0;

		// Fall back to the meta table when the lookup finds nothing. A miss here
		// is not proof the product is absent: wc_product_meta_lookup is a
		// derived table, and a product written moments earlier in the same run
		// may not be in it yet. Treating that miss as "does not exist" is how an
		// import creates a second product with a SKU it already imported, so the
		// authoritative table is consulted before anything is created.
		if ( $product_id <= 0 ) {
			global $wpdb;
			$product_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT p.ID
					 FROM {$wpdb->posts} AS p
					 INNER JOIN {$wpdb->postmeta} AS pm ON p.ID = pm.post_id
					 WHERE pm.meta_key = '_sku'
					   AND pm.meta_value = %s
					   AND p.post_type IN ( 'product', 'product_variation' )
					   AND p.post_status NOT IN ( 'trash', 'auto-draft' )
					 ORDER BY p.ID ASC
					 LIMIT 1",
					$sku
				)
			);
		}

		if ( $product_id <= 0 ) {
			return 0;
		}

		// Guard against stale lookup-table rows pointing at deleted/trashed posts.
		$status = get_post_status( $product_id );
		if ( false === $status || 'trash' === $status || 'auto-draft' === $status ) {
			return 0;
		}

		return $product_id;
	}

	/**
	 * Create an empty product for a SKU, in the configured import status.
	 *
	 * @param string $sku  SKU.
	 * @param string $type 'simple' (default), 'variable' or 'grouped'.
	 * @return int Product id, 0 on failure.
	 */
	protected static function create_woo_product( $sku, $type = 'simple' ) {
		global $TMWNI_OPTIONS;

		if ( empty( $TMWNI_OPTIONS['ns_product_autosync_status'] ) ) {
			return 0;
		}

		$status = sanitize_key( (string) $TMWNI_OPTIONS['ns_product_autosync_status'] );
		if ( '' === $status ) {
			return 0;
		}

		try {
			switch ( $type ) {
				case 'variable':
					$product = new WC_Product_Variable();
					break;
				case 'grouped':
					$product = new WC_Product_Grouped();
					break;
				default:
					$product = new WC_Product_Simple();
			}
			$product->set_sku( $sku );
			$product->set_name( $sku );
			$product->set_status( $status );
			$product_id = $product->save();
		} catch ( \WC_Data_Exception $e ) {
			// Most common cause: SKU already used by another (possibly trashed) product.
			self::log_sync_error(
				sprintf( 'Failed to create product for SKU "%s": %s', $sku, $e->getMessage() ),
				array( 'sku' => $sku )
			);
			return 0;
		} catch ( \Throwable $e ) {
			self::log_sync_error(
				sprintf( 'Unexpected error creating product for SKU "%s": %s', $sku, $e->getMessage() ),
				array( 'sku' => $sku )
			);
			return 0;
		}

		if ( empty( $product_id ) ) {
			self::log_sync_error(
				sprintf( 'WC_Product::save() returned no ID for SKU "%s".', $sku ),
				array( 'sku' => $sku )
			);
			return 0;
		}

		return (int) $product_id;
	}

	/* -----------------------------------------------------------
	 * Matrix items → WooCommerce variable products
	 *
	 * The connector attaches `_matrix` to every matrix row:
	 *   type          PARENT | CHILD
	 *   parent        NetSuite internal id of the parent (children only)
	 *   name_template e.g. "{itemid}-{custitemmatrixsize}"
	 *   options[]     { field, label, value_ids[], values[] }
	 * A parent lists every value it allows; a child carries exactly one value
	 * per option. Option fields are learned per account by the connector, so
	 * nothing here knows or cares what the attributes are called.
	 * --------------------------------------------------------- */

	/**
	 * Create or update the variable product for a matrix parent.
	 *
	 * @param string $sku       SKU.
	 * @param array  $item      NetSuite row.
	 * @param array  $matrix    The `_matrix` block.
	 * @param bool   $is_create Set to whether the product was created.
	 * @return int Product id, 0 on failure.
	 */
	protected function import_matrix_parent( $sku, array $item, array $matrix, &$is_create ) {
		$product_id = $this->get_product_id_by_sku( $sku );
		$is_create  = empty( $product_id );

		if ( $is_create ) {
			$product_id = $this->create_woo_product( $sku, 'variable' );
			if ( ! $product_id ) {
				return 0;
			}
		} else {
			$existing = wc_get_product( $product_id );
			if ( ! $existing ) {
				return 0;
			}
			// A parent imported by an earlier version arrived as a simple
			// product. Convert it in place so its id, URL and any manual edits
			// survive.
			if ( $existing instanceof WC_Product_Variation ) {
				self::log_sync_error( sprintf( 'Matrix parent SKU "%s" already exists as a variation of another product — skipped.', $sku ), array( 'sku' => $sku ) );
				return 0;
			}
			if ( ! $existing->is_type( 'variable' ) ) {
				wp_set_object_terms( $product_id, 'variable', 'product_type' );
				self::forget_product_type_cache( $product_id );
			}
		}

		$product = wc_get_product( $product_id );
		if ( ! $product || ! $product->is_type( 'variable' ) ) {
			self::log_sync_error( sprintf( 'Could not load SKU "%s" as a variable product.', $sku ), array( 'sku' => $sku ) );
			return 0;
		}

		$attributes = array();
		foreach ( (array) ( $matrix['options'] ?? array() ) as $option ) {
			$taxonomy = self::ensure_global_attribute( (string) ( $option['label'] ?? $option['field'] ?? '' ) );
			if ( '' === $taxonomy ) {
				continue;
			}
			$term_ids = array();
			foreach ( (array) ( $option['values'] ?? array() ) as $value ) {
				$term_id = self::ensure_attribute_term( $taxonomy, (string) $value );
				if ( $term_id ) {
					$term_ids[] = $term_id;
				}
			}
			if ( empty( $term_ids ) ) {
				continue;
			}

			$attribute = new WC_Product_Attribute();
			$attribute->set_id( (int) wc_attribute_taxonomy_id_by_name( $taxonomy ) );
			$attribute->set_name( $taxonomy );
			$attribute->set_options( $term_ids );
			$attribute->set_position( count( $attributes ) );
			$attribute->set_visible( true );
			$attribute->set_variation( true );
			$attributes[ $taxonomy ] = $attribute;
		}

		if ( $attributes ) {
			// Keep any attribute the merchant added by hand that NetSuite does
			// not drive; only the matrix ones are ours to overwrite.
			$current = $product->get_attributes();
			foreach ( $attributes as $taxonomy => $attribute ) {
				$current[ $taxonomy ] = $attribute;
			}
			$product->set_attributes( $current );
			$product->save();
		}

		return (int) $product_id;
	}

	/**
	 * Create or update the variation for a matrix child under its parent.
	 *
	 * If the parent has not been imported the child is imported as a plain
	 * product instead, and the reason is logged — a variation cannot exist
	 * without a parent, and dropping the item would lose its stock and price.
	 *
	 * @param string $sku       SKU.
	 * @param array  $item      NetSuite row.
	 * @param array  $matrix    The `_matrix` block.
	 * @param bool   $is_create Set to whether the variation was created.
	 * @param int    $parent_id Set to the WooCommerce parent id (0 if none).
	 * @return int Variation id, 0 on failure.
	 */
	protected function import_matrix_child( $sku, array $item, array $matrix, &$is_create, &$parent_id ) {
		$parent_id = self::get_product_id_by_ns_id( (string) ( $matrix['parent'] ?? '' ) );

		if ( ! $parent_id ) {
			self::log_sync_error(
				sprintf( 'Matrix variation SKU "%s": parent NetSuite item %s is not imported yet — created as a standalone product. It will attach on the next import once the parent exists.', $sku, (string) ( $matrix['parent'] ?? '?' ) ),
				array( 'sku' => $sku )
			);
			$product_id = $this->get_product_id_by_sku( $sku );
			$is_create  = empty( $product_id );
			return $is_create ? $this->create_woo_product( $sku ) : $product_id;
		}

		$parent = wc_get_product( $parent_id );
		if ( ! $parent || ! $parent->is_type( 'variable' ) ) {
			// Parent exists but was imported before variable support (or the
			// merchant is on a mode that leaves parents simple). Promote it.
			wp_set_object_terms( $parent_id, 'variable', 'product_type' );
			self::forget_product_type_cache( $parent_id );
			$parent = wc_get_product( $parent_id );
		}
		if ( ! $parent ) {
			return 0;
		}

		// Attribute values for this child: one term per option field. Make sure
		// each term is in the parent's attribute list too — a value NetSuite
		// added to the matrix after the parent was last saved would otherwise
		// never appear as a selectable option.
		$variation_attributes = array();
		$parent_attributes    = $parent->get_attributes();
		$parent_dirty         = false;
		foreach ( (array) ( $matrix['options'] ?? array() ) as $option ) {
			$taxonomy = self::ensure_global_attribute( (string) ( $option['label'] ?? $option['field'] ?? '' ) );
			$value    = (string) ( ( $option['values'] ?? array() )[0] ?? '' );
			if ( '' === $taxonomy || '' === $value ) {
				continue;
			}
			$term_id = self::ensure_attribute_term( $taxonomy, $value );
			if ( ! $term_id ) {
				continue;
			}
			$term = get_term( $term_id, $taxonomy );
			if ( ! $term || is_wp_error( $term ) ) {
				continue;
			}
			$variation_attributes[ $taxonomy ] = $term->slug;

			if ( ! isset( $parent_attributes[ $taxonomy ] ) ) {
				$attribute = new WC_Product_Attribute();
				$attribute->set_id( (int) wc_attribute_taxonomy_id_by_name( $taxonomy ) );
				$attribute->set_name( $taxonomy );
				$attribute->set_options( array( $term_id ) );
				$attribute->set_position( count( $parent_attributes ) );
				$attribute->set_visible( true );
				$attribute->set_variation( true );
				$parent_attributes[ $taxonomy ] = $attribute;
				$parent_dirty                   = true;
			} elseif ( ! in_array( $term_id, array_map( 'intval', $parent_attributes[ $taxonomy ]->get_options() ), true ) ) {
				$options   = $parent_attributes[ $taxonomy ]->get_options();
				$options[] = $term_id;
				$parent_attributes[ $taxonomy ]->set_options( $options );
				$parent_attributes[ $taxonomy ]->set_variation( true );
				$parent_dirty = true;
			}
		}
		if ( $parent_dirty ) {
			$parent->set_attributes( $parent_attributes );
			$parent->save();
		}

		$product_id = $this->get_product_id_by_sku( $sku );
		$is_create  = empty( $product_id );

		if ( $is_create ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $parent_id );
			$variation->set_sku( $sku );
			$variation->set_status( 'publish' );
		} else {
			// Already imported as a plain product by an earlier version? Re-home
			// the same post under the parent, keeping its id and meta.
			if ( 'product_variation' !== get_post_type( $product_id ) ) {
				wp_update_post( array( 'ID' => $product_id, 'post_type' => 'product_variation', 'post_parent' => $parent_id ) );
				wp_delete_object_term_relationships( $product_id, array( 'product_type', 'product_cat', 'product_tag' ) );
				self::forget_product_type_cache( $product_id );
			}
			$variation = wc_get_product( $product_id );
			if ( ! $variation instanceof WC_Product_Variation ) {
				self::log_sync_error( sprintf( 'Could not load SKU "%s" as a variation.', $sku ), array( 'sku' => $sku ) );
				return 0;
			}
			if ( (int) $variation->get_parent_id() !== (int) $parent_id ) {
				$variation->set_parent_id( $parent_id );
			}
		}

		if ( $variation_attributes ) {
			$variation->set_attributes( $variation_attributes );
		}

		try {
			$product_id = $variation->save();
		} catch ( \WC_Data_Exception $e ) {
			self::log_sync_error( sprintf( 'Failed to save variation for SKU "%s": %s', $sku, $e->getMessage() ), array( 'sku' => $sku ) );
			return 0;
		}

		return (int) $product_id;
	}

	/**
	 * Forget everything WooCommerce cached about a product whose type or post
	 * type was just changed underneath it. WooCommerce caches the product type
	 * per id, so without this wc_get_product() keeps returning the old class —
	 * and a post re-typed to product_variation then fails to load at all.
	 *
	 * @param int $product_id Product id.
	 */
	protected static function forget_product_type_cache( $product_id ) {
		$product_id = (int) $product_id;
		clean_post_cache( $product_id );
		if ( class_exists( 'WC_Cache_Helper' ) && method_exists( 'WC_Cache_Helper', 'invalidate_cache_group' ) ) {
			WC_Cache_Helper::invalidate_cache_group( 'product_' . $product_id );
		}
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $product_id );
		}
	}

	/**
	 * WooCommerce product id holding this NetSuite internal id, or 0.
	 *
	 * @param string $ns_id NetSuite internal id.
	 * @return int
	 */
	protected static function get_product_id_by_ns_id( $ns_id ) {
		static $cache = array();

		$ns_id = trim( (string) $ns_id );
		if ( '' === $ns_id ) {
			return 0;
		}
		if ( isset( $cache[ $ns_id ] ) ) {
			return $cache[ $ns_id ];
		}

		global $wpdb;
		$product_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT pm.post_id
				 FROM {$wpdb->postmeta} AS pm
				 INNER JOIN {$wpdb->posts} AS p ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s
				   AND pm.meta_value = %s
				   AND p.post_type = 'product'
				   AND p.post_status NOT IN ( 'trash', 'auto-draft' )
				 ORDER BY p.ID ASC
				 LIMIT 1",
				TMWNI_Settings::$ns_product_id,
				$ns_id
			)
		);

		$cache[ $ns_id ] = $product_id;
		return $product_id;
	}

	/**
	 * Return the taxonomy name (pa_xxx) of a global attribute, creating it if
	 * needed. Created in-request taxonomies are registered immediately so terms
	 * can be inserted without waiting for the next page load.
	 *
	 * @param string $label Attribute label, e.g. "Size".
	 * @return string Taxonomy name, or '' if it could not be created.
	 */
	protected static function ensure_global_attribute( $label ) {
		static $cache = array();

		$label = trim( wp_strip_all_tags( $label ) );
		if ( '' === $label ) {
			return '';
		}
		if ( isset( $cache[ $label ] ) ) {
			return $cache[ $label ];
		}

		// WooCommerce caps attribute slugs at 28 characters (taxonomy names at 32
		// including the pa_ prefix).
		$slug = substr( wc_sanitize_taxonomy_name( $label ), 0, 28 );
		if ( '' === $slug ) {
			$slug = substr( 'attr-' . md5( $label ), 0, 28 );
		}

		if ( ! wc_attribute_taxonomy_id_by_name( $slug ) ) {
			$result = wc_create_attribute(
				array(
					'name'         => $label,
					'slug'         => $slug,
					'type'         => 'select',
					'order_by'     => 'menu_order',
					'has_archives' => false,
				)
			);
			if ( is_wp_error( $result ) ) {
				self::log_sync_error( sprintf( 'Could not create attribute "%s": %s', $label, $result->get_error_message() ) );
				$cache[ $label ] = '';
				return '';
			}
		}

		$taxonomy = wc_attribute_taxonomy_name( $slug );

		if ( ! taxonomy_exists( $taxonomy ) ) {
			register_taxonomy(
				$taxonomy,
				apply_filters( 'woocommerce_taxonomy_objects_' . $taxonomy, array( 'product' ) ),
				apply_filters(
					'woocommerce_taxonomy_args_' . $taxonomy,
					array(
						'hierarchical' => false,
						'show_ui'      => false,
						'query_var'    => true,
						'rewrite'      => false,
					)
				)
			);
		}

		$cache[ $label ] = $taxonomy;
		return $taxonomy;
	}

	/**
	 * Return the term id for an attribute value, creating the term if needed.
	 *
	 * @param string $taxonomy pa_xxx taxonomy.
	 * @param string $value    Term name, e.g. "1X Large".
	 * @return int Term id, 0 on failure.
	 */
	protected static function ensure_attribute_term( $taxonomy, $value ) {
		static $cache = array();

		$value = trim( wp_strip_all_tags( $value ) );
		if ( '' === $value ) {
			return 0;
		}
		$key = $taxonomy . '|' . $value;
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}

		$term = get_term_by( 'name', $value, $taxonomy );
		if ( $term && ! is_wp_error( $term ) ) {
			$cache[ $key ] = (int) $term->term_id;
			return $cache[ $key ];
		}

		$created = wp_insert_term( $value, $taxonomy );
		if ( is_wp_error( $created ) ) {
			// Slug collision with a differently-named term, most often.
			$existing = $created->get_error_data( 'term_exists' );
			if ( $existing ) {
				$cache[ $key ] = (int) $existing;
				return $cache[ $key ];
			}
			self::log_sync_error( sprintf( 'Could not create term "%s" in %s: %s', $value, $taxonomy, $created->get_error_message() ) );
			$cache[ $key ] = 0;
			return $cache[ $key ];
		}

		$cache[ $key ] = (int) $created['term_id'];
		return $cache[ $key ];
	}

	/**
	 * Log a product-sync error through the Action Scheduler logger when available,
	 * falling back to error_log so failures are never swallowed silently.
	 *
	 * @param string $message Human-readable error.
	 * @param array  $context Extra context (sku, etc.).
	 */
	protected static function log_sync_error( $message, array $context = array() ) {
		if ( class_exists( 'TMWNI_Action_Scheduler' ) ) {
			TMWNI_Action_Scheduler::log( 'error', '[TMWNI] ' . $message, $context );
			return;
		}
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- WP_DEBUG-gated fallback only, used when Action Scheduler logging isn't available.
			error_log( '[TMWNI] ' . $message . ' ' . wp_json_encode( $context ) );
		}
	}

	/**
	 * Map field key to create/update toggle keys (matches ProductSettings React).
	 * Standard rows use create_title/update_title, etc.; custom rows use create/update.
	 */
	protected static function get_create_update_keys( $field_key ) {
		$standard = array(
			'title'                    => array( 'create_title', 'update_title' ),
			'description'              => array( 'create_description', 'update_description' ),
			'short_description'        => array( 'create_short_description', 'update_short_description' ),
			'tags'                     => array( 'create_tags', 'update_tags' ),
			'weight'                   => array( 'create_weight', 'update_weight' ),
			'height'                   => array( 'create_height', 'update_height' ),
			'length'                   => array( 'create_length', 'update_length' ),
			'width'                    => array( 'create_width', 'update_width' ),
			'product_image'            => array( 'create_product_image', 'update_product_image' ),
			'product_gallery_images'   => array( 'create_product_gallery_images', 'update_product_gallery_images' ),
		);
		if ( isset( $standard[ $field_key ] ) ) {
			return $standard[ $field_key ];
		}
		// Custom rows (custom_field_1, custom_field_2, ...)
		return array( 'create', 'update' );
	}

	/**
	 * Get NetSuite field name from a mapping row (standard ns_field_* or custom ns_field).
	 */
	protected static function get_ns_field_from_row( $field_key, $row ) {
		$standard_ns = array(
			'title' => 'ns_field_title', 'description' => 'ns_field_description',
			'short_description' => 'ns_field_short_description', 'tags' => 'ns_field_tags',
			'weight' => 'ns_field_weight', 'height' => 'ns_field_height',
			'length' => 'ns_field_length', 'width' => 'ns_field_width',
			'product_image' => 'ns_field_product_image', 'product_gallery_images' => 'ns_field_product_gallery_images',
		);
		if ( isset( $standard_ns[ $field_key ] ) && ! empty( $row[ $standard_ns[ $field_key ] ] ) ) {
			return trim( (string) $row[ $standard_ns[ $field_key ] ] );
		}
		return ! empty( $row['ns_field'] ) ? trim( (string) $row['ns_field'] ) : '';
	}

	/**
	 * Normalize NetSuite gallery field value to a list of image IDs.
	 * Handles: single ID, comma/semicolon-separated string, array of IDs, array of refs with 'value'.
	 *
	 * @param mixed $value Raw value from get_item_value for gallery field.
	 * @return int[] List of positive integer IDs.
	 */
	protected function normalize_gallery_value( $value ) {
		if ( null === $value || '' === $value ) {
			return array();
		}
		// Single number (int or string).
		if ( is_numeric( $value ) ) {
			$id = (int) $value;
			return $id > 0 ? array( $id ) : array();
		}
		// String: comma or semicolon separated IDs.
		if ( is_string( $value ) ) {
			$parts = preg_split( '/\s*[,;]\s*/', $value, -1, PREG_SPLIT_NO_EMPTY );
			$out   = array();
			foreach ( $parts as $p ) {
				$id = (int) $p;
				if ( $id > 0 ) {
					$out[] = $id;
				}
			}
			return $out;
		}
		// Array: list of IDs or list of NetSuite refs { value: id }.
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $item ) {
			if ( is_numeric( $item ) ) {
				$id = (int) $item;
				if ( $id > 0 ) {
					$out[] = $id;
				}
			} elseif ( is_array( $item ) && isset( $item['value'] ) ) {
				$id = (int) $item['value'];
				if ( $id > 0 ) {
					$out[] = $id;
				}
			} elseif ( is_object( $item ) && isset( $item->value ) ) {
				$id = (int) $item->value;
				if ( $id > 0 ) {
					$out[] = $id;
				}
			}
		}
		return $out;
	}

	/**
	 * Get current WooCommerce value for a mapped field (for comparison with NetSuite).
	 *
	 * @param int    $product_id WooCommerce product ID.
	 * @param string $field_key  Mapping field key (e.g. title, description, product_image).
	 * @param array  $row        Mapping row.
	 * @return mixed Normalized value for comparison, or null if not applicable.
	 */
	protected function get_woo_value_for_field( $product_id, $field_key, $row ) {
		$product = wc_get_product( $product_id );
		if ( ! $product && ! in_array( $field_key, array( 'description', 'short_description', 'tags' ), true ) ) {
			return null;
		}
		$post = get_post( $product_id );
		switch ( $field_key ) {
			case 'title':
				return $product ? trim( (string) $product->get_name() ) : ( $post ? trim( (string) $post->post_title ) : '' );
			case 'description':
				return $post ? trim( (string) $post->post_content ) : '';
			case 'short_description':
				return $post ? trim( (string) $post->post_excerpt ) : '';
			case 'tags':
				$terms = wp_get_object_terms( $product_id, 'product_tag' );
				$names = is_wp_error( $terms ) ? array() : array_map( function ( $t ) { return $t->name;
				}, $terms );
				sort( $names );
				return $names;
			case 'weight':
				return $product ? (string) $product->get_weight() : '';
			case 'height':
				return $product ? (string) $product->get_height() : '';
			case 'length':
				return $product ? (string) $product->get_length() : '';
			case 'width':
				return $product ? (string) $product->get_width() : '';
			case 'product_image':
				// Our tracking meta only records what we last synced — it doesn't
				// get cleared if the merchant later removes the featured image by
				// hand in wp-admin. Trust it only while a real featured image is
				// still actually set; otherwise report "no image" so a manual
				// removal is correctly detected as a change and re-synced.
				if ( empty( tm_ns_get_post_meta( $product_id, '_thumbnail_id', true ) ) ) {
					return '';
				}
				return (string) tm_ns_get_post_meta( $product_id, '_thumbnail_ns_internal_id', true );
			case 'product_gallery_images':
				// Same staleness risk as product_image above.
				if ( empty( tm_ns_get_post_meta( $product_id, '_product_image_gallery', true ) ) ) {
					return '';
				}
				$stored = tm_ns_get_post_meta( $product_id, '_product_image_gallery_ns_ids', true );
				$ids    = '' === $stored ? array() : array_map( 'intval', preg_split( '/\s*,\s*/', (string) $stored, -1, PREG_SPLIT_NO_EMPTY ) );
				sort( $ids );
				return implode( ',', $ids );
			default:
				if ( ! empty( $row['woo_field'] ) ) {
					$v = get_post_meta( $product_id, sanitize_key( $row['woo_field'] ), true );
					return is_string( $v ) ? trim( $v ) : $v;
				}
				return null;
		}
	}

	/**
	 * Compare NetSuite value and Woo value for sync-equality (skip update when equal).
	 *
	 * @param mixed  $ns_value   Value from NetSuite.
	 * @param mixed  $woo_value Current WooCommerce value.
	 * @param string $field_key  Field key (tags, product_gallery_images need special handling).
	 * @return bool True if values are considered equal.
	 */
	protected function sync_values_equal( $ns_value, $woo_value, $field_key ) {
		if ( 'tags' === $field_key ) {
			$ns_arr = is_array( $ns_value ) ? $ns_value : array_map( 'trim', explode( ',', (string) $ns_value ) );
			$ns_arr = array_values( array_filter( $ns_arr ) );
			sort( $ns_arr );
			$woo_arr = is_array( $woo_value ) ? $woo_value : array();
			return $ns_arr === $woo_arr;
		}
		if ( 'product_gallery_images' === $field_key ) {
			$ns_ids = $this->normalize_gallery_value( $ns_value );
			sort( $ns_ids );
			$ns_str  = implode( ',', $ns_ids );
			$woo_str = is_string( $woo_value ) ? $woo_value : ( is_array( $woo_value ) ? implode( ',', $woo_value ) : '' );
			return $ns_str === $woo_str;
		}
		// Strings and numbers: normalize to string for comparison.
		$ns_str  = ( null === $ns_value || '' === $ns_value ) ? '' : trim( (string) $ns_value );
		$woo_str = ( null === $woo_value || '' === $woo_value ) ? '' : trim( (string) $woo_value );
		return $ns_str === $woo_str;
	}

	/**
	 * Whether the WooCommerce product already matches NetSuite for all update-enabled mapping fields.
	 * When true, we skip the update to avoid unnecessary writes.
	 *
	 * @param int   $product_id WooCommerce product ID.
	 * @param array $item       NetSuite item row.
	 * @return bool True if no update needed (data is the same).
	 */
	protected function product_matches_netsuite( $product_id, $item ) {
		foreach ( $this->mapping as $field_key => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$update_key     = self::get_create_update_keys( $field_key )[1];
			$update_enabled = TMWNI_Settings::is_enabled( isset( $row[ $update_key ] ) ? $row[ $update_key ] : '' );
			if ( ! $update_enabled ) {
				continue;
			}
			$ns_field = self::get_ns_field_from_row( $field_key, $row );
			if ( '' === $ns_field ) {
				continue;
			}
			$ns_value  = self::get_item_value( $item, $ns_field );
			$woo_value = $this->get_woo_value_for_field( $product_id, $field_key, $row );
			if ( ! $this->sync_values_equal( $ns_value, $woo_value, $field_key ) ) {
				return false;
			}
		}
		return true;
	}

	protected function apply_mapping_to_product( $product_id, $item, $is_create ) {
		foreach ( $this->mapping as $field_key => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			list( $create_key, $update_key ) = self::get_create_update_keys( $field_key );
			$create_enabled                  = TMWNI_Settings::is_enabled( isset( $row[ $create_key ] ) ? $row[ $create_key ] : '' );
			$update_enabled                  = TMWNI_Settings::is_enabled( isset( $row[ $update_key ] ) ? $row[ $update_key ] : '' );

			// Respect Create/Update toggles: apply only when this operation is enabled.
			if ( $is_create && ! $create_enabled ) {
				continue;
			}
			if ( ! $is_create && ! $update_enabled ) {
				continue;
			}

			$ns_field = self::get_ns_field_from_row( $field_key, $row );
			if ( '' === $ns_field ) {
				continue;
			}

			$value = self::get_item_value( $item, $ns_field );
			if ( null === $value ) {
				continue;
			}

			// Custom rows: save to woo_field meta.
			if ( ! empty( $row['woo_field'] ) ) {
				update_post_meta( $product_id, sanitize_key( $row['woo_field'] ), $value );
				continue;
			}

			// Standard rows: map to WooCommerce product fields (no woo_field in saved row).
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				continue;
			}
			switch ( $field_key ) {
				case 'title':
					$product->set_name( is_string( $value ) ? $value : (string) $value );
					$product->save();
					break;
				case 'description':
					wp_update_post( array( 'ID' => $product_id, 'post_content' => $value ) );
					break;
				case 'short_description':
					wp_update_post( array( 'ID' => $product_id, 'post_excerpt' => $value ) );
					break;
				case 'tags':
					$tags = is_array( $value ) ? $value : array_map( 'trim', explode( ',', (string) $value ) );
					wp_set_object_terms( $product_id, array_filter( $tags ), 'product_tag' );
					break;
				case 'weight':
					$product->set_weight( $value );
					$product->save();
					break;
				case 'height':
					$product->set_height( $value );
					$product->save();
					break;
				case 'length':
					$product->set_length( $value );
					$product->save();
					break;
				case 'width':
					$product->set_width( $value );
					$product->save();
					break;
				case 'product_image':
					$ns_image_id = (int) $value;
					if ( $ns_image_id > 0 ) {
						$stored_ns_id = (int) tm_ns_get_post_meta( $product_id, '_thumbnail_ns_internal_id', true );
						// Only trust the tracking meta while a real featured image is
						// still actually set — a manual removal in wp-admin clears
						// _thumbnail_id but leaves this tracking meta stale, which
						// would otherwise make a genuinely missing image look "already
						// synced" and skip re-attaching it.
						$has_real_thumb = ! empty( tm_ns_get_post_meta( $product_id, '_thumbnail_id', true ) );
						if ( $has_real_thumb && $stored_ns_id === $ns_image_id ) {
							break;
						}

						// Preserve existing featured images: only set the NetSuite image when
						// the product has NO featured image yet (new image created). This stops
						// a re-uploaded/renamed image in NetSuite from overwriting a good local
						// image (whether set manually or previously synced).
						$existing_thumb_id = (int) tm_ns_get_post_meta( $product_id, '_thumbnail_id', true );

						/**
						 * Allow overwriting an existing featured image during sync.
						 *
						 * Default false = never replace an existing image, only fill in
						 * products that have none. Return true to restore the old behaviour
						 * of replacing the image whenever the NetSuite image ID changes.
						 *
						 * @param bool $overwrite        Whether to replace an existing image.
						 * @param int  $product_id        WooCommerce product ID.
						 * @param int  $ns_image_id       Incoming NetSuite file internal ID.
						 * @param int  $existing_thumb_id Current featured image attachment ID (0 if none).
						 */
						$overwrite = apply_filters( 'tm_ns_overwrite_existing_product_image', false, $product_id, $ns_image_id, $existing_thumb_id );

						if ( $existing_thumb_id > 0 && ! $overwrite ) {
							break;
						}

						// Queued, not downloaded here: fetching + sideloading NetSuite media
						// can take real time per image, and this runs inside the connector's
						// synchronous push request — with many products that adds up past the
						// connector's own timeout, leaving the sync looking permanently "in
						// progress" even though the product data itself already saved fine.
						//
						// Not using Action Scheduler's own $unique=true flag: with the real
						// queue depth this plugin generates it produced false-positive
						// "already scheduled" results (silently returning 0, no action ever
						// created) even for a product's very first image job. This hook's own
						// worker (process_queued_product_image) is idempotent — reusing an
						// existing attachment for the same ns_image_id — so redundant
						// scheduling here is harmless.
						if ( function_exists( 'as_schedule_single_action' ) ) {
							as_schedule_single_action(
								time(),
								TMWNI_Action_Scheduler::HOOK_PROCESS_PRODUCT_IMAGE,
								array( array(
									'field_key'   => 'product_image',
									'product_id'  => $product_id,
									'ns_image_id' => $ns_image_id,
								) ),
								TMWNI_Action_Scheduler::GROUP,
								false
							);
						}
					}
					break;
				case 'product_gallery_images':
					$ids               = self::normalize_gallery_value( $value );
					$ids               = array_filter( array_map( 'intval', $ids ) );
					$ids               = array_values( array_filter( $ids, function ( $id ) { return $id > 0;
					} ) );
					$gallery_ns_key    = implode( ',', $ids );
					$stored_gallery_ns = tm_ns_get_post_meta( $product_id, '_product_image_gallery_ns_ids', true );
					// Same staleness risk as product_image: only trust the tracking
					// meta while a real gallery is still actually set.
					$has_real_gallery = ! empty( tm_ns_get_post_meta( $product_id, '_product_image_gallery', true ) );
					if ( ( $has_real_gallery && $stored_gallery_ns === $gallery_ns_key ) || empty( $ids ) ) {
						break;
					}

					// Same reasoning as product_image above: queue the downloads instead
					// of blocking the connector's synchronous push on N image fetches, and
					// skip $unique=true for the same false-positive-dedup reason.
					if ( function_exists( 'as_schedule_single_action' ) ) {
						as_schedule_single_action(
							time(),
							TMWNI_Action_Scheduler::HOOK_PROCESS_PRODUCT_IMAGE,
							array( array(
								'field_key'      => 'product_gallery_images',
								'product_id'     => $product_id,
								'ns_image_ids'   => $ids,
								'gallery_ns_key' => $gallery_ns_key,
							) ),
							TMWNI_Action_Scheduler::GROUP,
							false
						);
					}
					break;
			}
		}
	}

	/**
	 * Background worker: download + attach one product's featured image or
	 * gallery images. Split out of the main field-sync loop so image
	 * downloads never block the connector's synchronous push request.
	 *
	 * @param array $args See call sites above for shape per field_key.
	 */
	public static function process_queued_product_image( array $args ): void {
		$product_id = isset( $args['product_id'] ) ? (int) $args['product_id'] : 0;
		if ( $product_id <= 0 || ! get_post( $product_id ) ) {
			return;
		}

		if ( 'product_gallery_images' === ( $args['field_key'] ?? '' ) ) {
			$ids = array_values( array_filter( array_map( 'intval', (array) ( $args['ns_image_ids'] ?? array() ) ) ) );

			$gallery = array();
			foreach ( $ids as $id ) {
				$url = self::tmwni_get_netsuite_media_url( $id );
				if ( '' !== $url ) {
					$att_id = self::download_and_attach_image( $url, $product_id, $id );
					if ( $att_id ) {
						$gallery[] = $att_id;
					}
				}
			}
			if ( ! empty( $gallery ) ) {
				tm_ns_update_post_meta( $product_id, '_product_image_gallery', implode( ',', $gallery ) );
				tm_ns_update_post_meta( $product_id, '_product_image_gallery_ns_ids', (string) ( $args['gallery_ns_key'] ?? implode( ',', $ids ) ) );
			}
			return;
		}

		$ns_image_id = isset( $args['ns_image_id'] ) ? (int) $args['ns_image_id'] : 0;
		if ( $ns_image_id <= 0 ) {
			return;
		}

		$url = self::tmwni_get_netsuite_media_url( $ns_image_id );
		if ( '' === $url ) {
			return;
		}
		$att_id = self::download_and_attach_image( $url, $product_id, $ns_image_id );
		if ( $att_id ) {
			tm_ns_update_post_meta( $product_id, '_thumbnail_id', $att_id );
			tm_ns_update_post_meta( $product_id, '_thumbnail_ns_internal_id', $ns_image_id );
		}
	}

	/**
	 * Download image from URL and attach to product.
	 *
	 * @param string $url         Image URL.
	 * @param int    $product_id Post ID (parent).
	 * @return int|false Attachment ID or false.
	 */
	protected static function download_and_attach_image( $url, $product_id, $ns_image_id = 0 ) {
		// Reuse an already-downloaded copy of this exact NetSuite file instead of
		// uploading a fresh duplicate every time this product (or another one
		// sharing the same image) gets synced — without this, repeated syncs
		// pile up "netsuite-1674", "netsuite-1674-1", "netsuite-1674-2"... in
		// the Media Library for what's really the same picture.
		if ( $ns_image_id > 0 ) {
			$existing = get_posts( array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'meta_key'       => '_tmwni_ns_file_id',
				'meta_value'     => $ns_image_id,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			) );
			if ( ! empty( $existing[0] ) ) {
				return (int) $existing[0];
			}
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = download_url( $url, 30 );
		if ( is_wp_error( $tmp ) ) {
			return false;
		}

		// NetSuite media URLs have no extension (e.g. media.nl?id=1602&...). WordPress rejects
		// uploads without an allowed extension, so use a .jpg filename for the sideload.
		$parsed = wp_parse_url( $url );
		$path   = isset( $parsed['path'] ) ? $parsed['path'] : '';
		$name   = '' !== $path ? basename( $path ) : 'netsuite.jpg';
		if ( ! preg_match( '/\.(jpe?g|png|gif|webp|bmp|ico)$/i', $name ) ) {
			$id_from_url = '';
			$query       = isset( $parsed['query'] ) ? $parsed['query'] : '';
			if ( '' !== $query ) {
				parse_str( $query, $params );
				$id_from_url = ! empty( $params['id'] ) ? sanitize_file_name( $params['id'] ) : '';
			}
			$name = 'netsuite-' . ( '' !== $id_from_url ? $id_from_url : uniqid() ) . '.jpg';
		}

		$file_array = array(
			'name'     => $name,
			'tmp_name' => $tmp,
		);

		$att_id = media_handle_sideload( $file_array, $product_id );
		if ( is_wp_error( $att_id ) ) {
			wp_delete_file( $tmp );
			return false;
		}
		if ( $ns_image_id > 0 ) {
			update_post_meta( $att_id, '_tmwni_ns_file_id', $ns_image_id );
		}
		return $att_id;
	}

	/**
 * Get NetSuite account base domain.
 *
 * @return string
 */
	public static function tmwni_get_ns_base_domain() {
		global $TMWNI_OPTIONS;

		if ( empty( $TMWNI_OPTIONS['ns_account'] ) ) {
			return '';
		}

		return str_replace( '_', '-', $TMWNI_OPTIONS['ns_account'] ) . '.app.netsuite.com';
	}



/**
 * Get NetSuite media URL (cached hash first).
 *
 * @param int $internal_id
 * @return string
 */
	public static function tmwni_get_netsuite_media_url( $internal_id ) {
		$internal_id = (int) $internal_id;
		if ( $internal_id <= 0 ) {
			return '';
		}

		if ( TMWNI_Settings::is_soap_mode() ) {
			return self::tmwni_fetch_media_url_from_netsuite_soap( $internal_id );
		}

		return self::tmwni_fetch_media_url_from_netsuite( $internal_id );
	}

/**
 * Fetch media URL via SOAP get() — SuiteQL is a REST/SuiteTalk-only feature,
 * not part of the legacy web services API, so SOAP mode needs its own path.
 *
 * @param int $file_id
 * @return string
 */
	public static function tmwni_fetch_media_url_from_netsuite_soap( $file_id ) {
		if ( ! class_exists( 'SOAPClient', false ) ) {
			return '';
		}

		try {
			require_once TMWNI_DIR . 'inc/NS_Toolkit/src/NetSuiteService.php';
			$service = new \NetSuite\NetSuiteService( null, array( 'exceptions' => true ) );

			$request                      = new \NetSuite\Classes\GetRequest();
			$request->baseRef             = new \NetSuite\Classes\RecordRef();
			$request->baseRef->internalId = (string) $file_id;
			$request->baseRef->type       = 'file';

			$response = $service->get( $request );
			if ( empty( $response->readResponse->status->isSuccess ) || empty( $response->readResponse->record->url ) ) {
				return '';
			}

			$url = (string) $response->readResponse->record->url;

			// The SOAP File record's `url` is already a complete absolute URL
			// (unlike SuiteQL's `file.url` column, which is only a relative path
			// — that's the REST-mode branch below). Only prepend the domain if
			// NetSuite ever returns a bare relative path here instead.
			if ( 0 === strpos( $url, 'http://' ) || 0 === strpos( $url, 'https://' ) ) {
				return $url;
			}

			$base = self::tmwni_get_ns_base_domain();
			if ( '' === $base ) {
				return '';
			}

			return 'https://' . $base . $url;
		} catch ( \Throwable $e ) {
			return '';
		}
	}

/**
 * Fetch media URL via the connector server (REST mode). The connector
 * returns the complete, absolute URL directly — it holds ns_account_id
 * server-side, which REST mode deliberately never stores in WordPress, so
 * WordPress can't build the NetSuite domain itself here.
 *
 * @param int $file_id
 * @return string
 */
	public static function tmwni_fetch_media_url_from_netsuite( $file_id ) {
		$file_id = (int) $file_id;
		if ( $file_id <= 0 ) {
			return '';
		}

		$api_client = new TMWNI_API_Client();
		$response   = $api_client->get( '/api/netsuite/media-url/' . $file_id );

		return is_array( $response ) && ! empty( $response['url'] ) ? (string) $response['url'] : '';
	}
}

new TMWNI_Product_Sync();
