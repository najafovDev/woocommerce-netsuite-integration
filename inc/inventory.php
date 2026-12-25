<?php
/**
 * Handles inventory and price synchronization between WooCommerce and NetSuite.
 * Manages cron jobs, manual updates via AJAX, progress tracking, and background processing.
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

if (!defined('ABSPATH')) {
	exit;
}

class NS_Inventory {

	private $manual_update_inventory = null;

	/**
	 * Why the last direct (pull) fetch failed, so the push fallback's log entry
	 * can name the cause instead of pointing at an entry that was never written.
	 *
	 * @var string
	 */
	private $last_pull_error = '';

	public function __construct() {
		global $TMWNI_OPTIONS;

		// Initialize background processor if available
		if (class_exists('WP_Background_Process', false)) {
			tmwni_require_wp_background_fallbacks();
			$this->manual_update_inventory = new Manually_Update_Inventory();
		}

		$inventory_enabled = $this->is_feature_enabled('enableInventorySync');
		$price_enabled     = $this->is_feature_enabled('enablePriceSync');

		if (!$inventory_enabled && !$price_enabled) {
			return;
		}

		// Register AJAX endpoints
		add_action('wp_ajax_update_woo_inventory', [$this, 'handle_manual_update_request']);
		add_action('wp_ajax_fetch_price_progress', [$this, 'fetch_price_update_status']);
		add_action('wp_ajax_fetch_inventory_progress', [$this, 'fetch_inventory_update_status']);

		// Register cron
		add_action('init', [$this, 'register_cron_jobs']);
		add_action('tm_ns_process_inventories', [$this, 'process_inventory_update']);

		// Legacy URL trigger — must never run without admin + nonce (QIT / unauthenticated abuse).
		// Generate the URL: wp_nonce_url( admin_url( '?inventory_sync=1' ), 'tmwni_inventory_sync' )
		// Deferred to `init` (priority 20) so it fires AFTER `tm_netsuite_loaded` (init:1).
		// This constructor runs during `plugins_loaded` (loader bootstrap). Running the sync
		// here and die()-ing would end the request before `init`, so any addon that registers
		// hooks on `tm_netsuite_loaded` (e.g. tm_ns_after_update_item_quantity_data) would never
		// be bound and would never see the sync. Deferring guarantees those hooks are registered.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- this only decides whether to defer to the `init` handler below, which verifies the nonce before anything runs.
		if ( isset( $_GET['inventory_sync'] ) && 1 === (int) $_GET['inventory_sync'] ) {
			add_action(
				'init',
				function () {
					if ( ! is_admin() || ! current_user_can( 'manage_woocommerce' ) ) {
						wp_die( esc_html__( 'You are not allowed to run inventory sync from this URL.', 'netsuite-integration-for-woocommerce' ), '', array( 'response' => 403 ) );
					}
					if ( empty( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'tmwni_inventory_sync' ) ) {
						wp_die( esc_html__( 'Security check failed.', 'netsuite-integration-for-woocommerce' ), '', array( 'response' => 403 ) );
					}

					$this->process_inventory_update();
					die( 'done' );
				},
				20
			);
		}
	}

	/**
	 * Check if a sync feature is enabled in settings
	 */
	private function is_feature_enabled(string $option_key): bool {
		global $TMWNI_OPTIONS;
		return !empty($TMWNI_OPTIONS[$option_key]) && TMWNI_Settings::is_enabled($TMWNI_OPTIONS[$option_key]);
	}

	/**
	 * Require manage_woocommerce + valid nonce for inventory admin AJAX.
	 */
	private function verify_inventory_ajax_request(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'netsuite-integration-for-woocommerce' ) ), 403 );
		}

		if ( empty( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'security_nonce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'netsuite-integration-for-woocommerce' ) ), 403 );
		}
	}

	/**
	 * Handle AJAX request for manual inventory/price update
	 */
	public function handle_manual_update_request(): void {
		$this->verify_inventory_ajax_request();

		if (!TMWNI_Settings::areCredentialsDefined()) {
			wp_send_json_error( array( 'message' => __( 'NetSuite credentials are not configured.', 'netsuite-integration-for-woocommerce' ) ) );
		}

		$total_skus = $this->start_manual_update();

		wp_send_json_success([
			'total_count' => $total_skus,
			'price_sync'  => $this->is_feature_enabled('enablePriceSync') ? 'on' : 'off',
		]);
	}

	/**
	 * Start manual sync process (queues or processes SKUs)
	 */
	private function start_manual_update(): int {
		global $TMWNI_OPTIONS;

		$skus = $this->get_all_published_product_skus();
		if ( empty( $skus ) ) {
			return 0;
		}

		$skus       = apply_filters('tm_woo_products_skus', $skus);
		$total_skus = is_array($skus) ? count($skus) : 0;

		// Reset progress so `sync-progress` returns correct totals for this run.
		$this->reset_progress_counters( $total_skus );

		// For *manual* sync from the UI we prefer the background-process queue,
		// because it runs without relying on the Action Scheduler queue runner timing.
		// It also allows us to split the work into small chunks so progress/logs update frequently.
		//
		// Both queue mechanisms start their worker by having the site make an HTTP
		// request to ITSELF (admin-ajax.php / wp-cron.php). On sites behind
		// Cloudflare or a host WAF that request gets challenged, the worker never
		// starts, and the sync sits at "0 of N" forever with nothing logged —
		// there is no failure to log, because nothing ran. Check first, and fall
		// back to processing in this request when the site can't reach itself.
		$can_dispatch = $this->background_dispatch_available();

		if ( $this->manual_update_inventory && $can_dispatch ) {
			$this->queue_skus_with_background_process( $skus, $total_skus );
		} elseif ( $can_dispatch && class_exists( 'TMWNI_Action_Scheduler' ) && TMWNI_Action_Scheduler::is_available() ) {
			$this->queue_skus_with_action_scheduler( $skus );
		} else {
			if ( ! $can_dispatch ) {
				TMWNI_Settings::write_log_to_db(
					'0',
					0,
					'inventory-sync',
					'This site cannot complete a loopback request (WordPress cannot reach itself over HTTP), so background processing is unavailable — usually a firewall or CDN challenging the request. Running the sync in the foreground instead; large catalogues may hit the PHP time limit. See Tools > Site Health for confirmation.'
				);
				$this->set_sync_notice(
					'no_loopback',
					__( 'This site cannot run background tasks — WordPress is unable to send a request to itself, usually because a firewall or CDN is challenging it. The sync ran in the foreground instead, which may stop early on a large catalogue. See Tools → Site Health for confirmation.', 'netsuite-integration-for-woocommerce' )
				);
			}
			$this->process_skus_synchronously( $skus );
		}

		return $total_skus;
	}

	/**
	 * REST handler: start manual inventory sync and return immediate JSON.
	 *
	 * This is used by `/wp-json/tm-netsuite-integration/v1/manual-sync-inventory`.
	 *
	 * @return array{success:bool,total_count:int,price_sync:string}
	 */
	public function rest_manual_sync_inventory(): array {
		$total_skus = $this->start_manual_update();

		return [
			'success' => true,
			'total_count' => $total_skus,
			'price_sync' => $this->is_feature_enabled('enablePriceSync') ? 'on' : 'off',
		];
	}

	private function queue_skus_with_action_scheduler( array $skus ): void {
		if ( ! class_exists( 'TMWNI_Action_Scheduler', false ) || ! TMWNI_Action_Scheduler::is_available() ) {
			$this->process_skus_synchronously( $skus );
			return;
		}

		// One batched job (same as daily recurring), not one Action Scheduler row per SKU.
		$hook  = TMWNI_Action_Scheduler::HOOK_INVENTORY_CATALOG_SYNC;
		$group = TMWNI_Action_Scheduler::GROUP;
		$args  = array( array( 'manual' => true ) );

		if ( function_exists( 'as_next_scheduled_action' ) && as_next_scheduled_action( $hook, $args, $group ) ) {
			return;
		}

		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + 5, $hook, $args, $group, true );
			if ( class_exists( 'TMWNI_Action_Scheduler', false ) ) {
				TMWNI_Action_Scheduler::kick_queue_runner();
			}
		}
	}

	/**
	 * Can this site start a background worker — i.e. can WordPress reach itself?
	 *
	 * Both WP_Background_Process and Action Scheduler kick off their queue runner
	 * with a loopback HTTP request to admin-ajax.php / wp-cron.php. Bot protection
	 * (Cloudflare's "Just a moment…", Sucuri, host WAFs) answers that request with
	 * a challenge page, so the worker silently never starts. Detecting it here lets
	 * the sync fall back to foreground processing instead of hanging at 0%.
	 *
	 * Cached for an hour — this is a property of the hosting, not of a given run,
	 * and the check itself costs a round trip.
	 *
	 * @return bool True when a loopback request succeeds.
	 */
	private function background_dispatch_available(): bool {
		/**
		 * Short-circuit the loopback probe (e.g. a site that knows its worker runs
		 * via a real system cron, or a local environment where the probe is noise).
		 *
		 * @since 2.5.8
		 * @param bool|null $pre True/false to force the result, null to probe.
		 */
		$pre = apply_filters( 'tmwni_background_dispatch_available', null );
		if ( is_bool( $pre ) ) {
			return $pre;
		}

		$cached = get_transient( 'tmwni_loopback_ok' );
		if ( false !== $cached ) {
			return 'yes' === $cached;
		}

		$response = wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'     => 10,
				'blocking'    => true,
				'sslverify'   => false,
				'body'        => array( 'action' => 'tmwni_loopback_probe' ),
				'cookies'     => array(),
			)
		);

		// admin-ajax answers an unknown action with 400 (or 200 and "0") — either
		// proves WordPress itself replied. A challenge page arrives as 403/503, and
		// a WP_Error means the request never completed at all.
		$ok = false;
		if ( ! is_wp_error( $response ) ) {
			$code = (int) wp_remote_retrieve_response_code( $response );
			$ok   = in_array( $code, array( 200, 400 ), true );
		}

		set_transient( 'tmwni_loopback_ok', $ok ? 'yes' : 'no', HOUR_IN_SECONDS );

		return $ok;
	}

	private function queue_skus_with_background_process( array $skus, int $total_skus ): void {
		if ( empty( $skus ) ) {
			return;
		}

		global $TMWNI_OPTIONS;

		// Queue one chunk per task rather than the whole catalogue as a single
		// item. Every queued item is processed start-to-finish inside one PHP
		// request, so pushing all SKUs at once meant the entire sync had to
		// complete before max_execution_time — on a large catalogue (and
		// especially in SOAP mode, where each chunk is its own NetSuite search)
		// the request was killed part-way. The worker had already claimed the
		// item, so nothing re-queued and the sync stopped for good, stranded at
		// whatever percentage it reached.
		//
		// One chunk per task lets the queue checkpoint between chunks and resume
		// in the next request, so progress continues instead of stalling.
		$batch_size = TMWNI_Settings::get_inventory_sku_lot_limit( $TMWNI_OPTIONS );

		foreach ( array_chunk( $skus, $batch_size ) as $chunk ) {
			$this->manual_update_inventory->push_to_queue( array( 'product_sku' => $chunk ) );
		}

		$this->manual_update_inventory->save()->dispatch();
	}

	private function process_skus_synchronously(array $skus): void {
		$this->processedData($skus);
	}

	/**
	 * Record why the current sync run failed, for the admin progress panel.
	 *
	 * The UI can only see "updated 0", which has several unrelated causes — the
	 * SKU mapping field pointing at the wrong NetSuite field, the connector being
	 * unreachable, a firewall blocking the callback. Listing them all and asking
	 * the merchant to guess is a poor substitute for naming the one that happened,
	 * which is known at the point of failure.
	 *
	 * @param string $code    Machine-readable cause, e.g. 'no_match'.
	 * @param string $message Sentence shown to the merchant.
	 */
	private function set_sync_notice( string $code, string $message ): void {
		update_option(
			'tmwni_last_sync_notice',
			array(
				'code'    => $code,
				'message' => $message,
				'time'    => time(),
			),
			false
		);
	}

	private function reset_progress_counters(int $total_count): void {
		// Clear last run's reason so a completed sync can't show a stale failure.
		delete_option('tmwni_last_sync_notice');
		update_option('total_product_count', max(0, $total_count), false);
		update_option('processed_products', 0, false);
		update_option('updated_products_count', 0, false);
		update_option('not_found_skus', [], false);
		update_option('skipped_count', 0, false);

		$upload_dir = wp_upload_dir();
		file_put_contents($upload_dir['basedir'] . '/' . TMWNI_Settings::$ns_price_log_file, '');
		file_put_contents($upload_dir['basedir'] . '/' . TMWNI_Settings::$ns_inventory_log_file, '');
	}

	/**
	 * Register and manage cron schedule
	 */
	public function register_cron_jobs(): void {
		global $TMWNI_OPTIONS;

		$enabled   = $this->is_feature_enabled('enableInventorySync') || $this->is_feature_enabled('enablePriceSync');
		$frequency = !empty($TMWNI_OPTIONS['inventorySyncFrequency'])
			? strtolower(sanitize_text_field($TMWNI_OPTIONS['inventorySyncFrequency']))
			: 'hourly';

		if ( ! $enabled ) {
			wp_clear_scheduled_hook( 'tm_ns_process_inventories' );

			// Only re-sync Action Scheduler when transitioning from enabled → disabled (not every page load).
			if ( false !== get_option( 'tmwni_inventory_sync_cron_frequency', false ) ) {
				delete_option( 'tmwni_inventory_sync_cron_frequency' );
				if ( class_exists( 'TMWNI_Action_Scheduler', false ) ) {
					if ( function_exists( 'as_unschedule_all_actions' ) ) {
						as_unschedule_all_actions( TMWNI_Action_Scheduler::HOOK_INVENTORY_CATALOG_SYNC, null, TMWNI_Action_Scheduler::GROUP );
					}
					TMWNI_Action_Scheduler::invalidate_recurring_catalog_schedule();
					if ( TMWNI_Action_Scheduler::uses_action_scheduler_for_catalog_cron() && TMWNI_Action_Scheduler::is_action_scheduler_initialized() ) {
						TMWNI_Action_Scheduler::sync_recurring_catalog_crons();
					}
				}
			}
			return;
		}

		$prev_frequency = get_option( 'tmwni_inventory_sync_cron_frequency', '' );
		if ( $prev_frequency !== $frequency ) {
			update_option( 'tmwni_inventory_sync_cron_frequency', $frequency, false );
			if ( class_exists( 'TMWNI_Action_Scheduler', false ) ) {
				TMWNI_Action_Scheduler::invalidate_recurring_catalog_schedule();
			}
		}

		if ( class_exists( 'TMWNI_Action_Scheduler', false ) && TMWNI_Action_Scheduler::uses_action_scheduler_for_catalog_cron() ) {
			wp_clear_scheduled_hook( 'tm_ns_process_inventories' );
			if ( TMWNI_Action_Scheduler::is_action_scheduler_initialized() ) {
				TMWNI_Action_Scheduler::sync_recurring_catalog_crons();
			}
			return;
		}

		// Legacy cron scheduling
		$first_run = ( 'daily' === $frequency )
			? tmwni_get_staggered_daily_timestamp('tm_ns_process_inventories', 2)
			: time();

		$schedule = tmwni_map_stored_frequency_to_schedule_slug($frequency);
		tmwni_schedule_plugin_cron('tm_ns_process_inventories', $schedule, $first_run);

		
	}

	/**
	 * Cron / background: process inventory & price update
	 */
	public function process_inventory_update(): void {
		global $TMWNI_OPTIONS;
		
		$skus = $this->get_all_published_product_skus();
		if (empty($skus)) {
			return;
		}

		$skus = apply_filters('tm_woo_products_skus', $skus);
		
		update_option('ns_woo_inventory_update', gmdate('Y-m-d H:i:s a'), false);

		$batch_size = TMWNI_Settings::get_inventory_sku_lot_limit( $TMWNI_OPTIONS );
		$batches    = array_chunk( $skus, $batch_size );

		foreach ($batches as $batch) {
			$this->update_batch(implode(', ', $batch), false);
		}
	}

	private function update_batch(string $sku_list, bool $queued): void {
		global $TMWNI_OPTIONS;

		// Parse SQL-quoted SKU list ("'sku1', 'sku2'") back to plain strings.
		$skus = array_values( array_filter(
			array_map(
				fn( $s ) => trim( str_replace( "'", '', trim( $s ) ) ),
				explode( ',', $sku_list )
			),
			fn( $s ) => '' !== $s
		) );

		if ( empty( $skus ) ) {
			return;
		}

		$map_field         = $this->get_sku_mapping_field( $TMWNI_OPTIONS );
		$price_enabled     = $this->is_feature_enabled( 'enablePriceSync' );
		$inventory_enabled = $this->is_feature_enabled( 'enableInventorySync' );

		if ( ! $price_enabled && ! $inventory_enabled ) {
			return;
		}

		if ( TMWNI_Settings::is_soap_mode() ) {
			$this->update_batch_soap( $sku_list, $map_field, $price_enabled, $inventory_enabled, $queued );
			return;
		}

		/**
		 * Pull rather than push.
		 *
		 * The push path below asks the connector to call BACK into this site at
		 * /wp-json/tmwni/. That inbound request is what Cloudflare, Sucuri and
		 * host-level WAFs challenge by default — the challenge page is returned
		 * instead of the data, and the sync reports as complete having updated
		 * nothing, with no error the merchant can act on.
		 *
		 * Pulling inverts it: WordPress makes one outbound HTTPS call and writes
		 * the response itself, so no traffic ever has to reach the site from
		 * outside. This is the same property that made SOAP mode immune, without
		 * depending on SOAP.
		 *
		 * @since 2.5.8
		 * @param bool $use_pull Filter to false to restore the legacy push path.
		 */
		// If the pull request itself cannot be completed — an older connector that
		// does not yet serve this endpoint, or one that errors on an account
		// lacking a record type — fall through to the push path rather than
		// leaving the batch unsynced. Pull is preferred, not required, so the two
		// sides can be deployed in any order and a connector that predates this
		// release keeps working.
		if ( apply_filters( 'tmwni_use_pull_sync', true ) ) {
			if ( $this->update_batch_pull( $skus, $map_field, $price_enabled, $inventory_enabled, $queued ) ) {
				return;
			}

			/**
			 * Whether to retry through the callback (push) method when the
			 * direct fetch fails.
			 *
			 * On hosts that block inbound connections outright — WP Engine,
			 * Cloudflare in strict mode, a password-protected staging site — the
			 * retry can never succeed, and its failure message ("blocked by a
			 * firewall or CDN") buries the real reason the direct fetch failed.
			 * Return false there to stop after the direct attempt.
			 *
			 * @since 2.5.8
			 * @param bool   $allow Whether the callback retry may run.
			 * @param string $type  Sync type: 'inventory', 'products' or 'customers'.
			 */
			if ( ! apply_filters( 'tmwni_allow_push_fallback', true, 'inventory' ) ) {
				TMWNI_Settings::write_log_to_db(
					'0',
					0,
					'inventory-sync',
					sprintf(
						'Direct inventory fetch failed%s and the callback retry is disabled on this site, so this run was stopped.',
						'' !== $this->last_pull_error ? ' (' . $this->last_pull_error . ')' : ''
					)
				);
				return;
			}

			TMWNI_Settings::write_log_to_db(
				'0',
				0,
				'inventory-sync',
				sprintf(
					'Direct inventory fetch was unavailable%s; retrying via the callback method. If this site is behind a firewall or CDN, that method may be blocked — see the next log entry for the outcome.',
					'' !== $this->last_pull_error ? ' (' . $this->last_pull_error . ')' : ''
				)
			);
		}

		if ( ! class_exists( 'TMWNI_Sync_Receiver' ) ) {
			require_once TMWNI_DIR . 'inc/class-tmwni-sync-receiver.php';
		}

		$api_client = new TMWNI_API_Client();
		$push_base  = get_rest_url( null, 'tmwni/v1/push/' );

		if ( $price_enabled ) {
			$price_level = $TMWNI_OPTIONS['price_level_name'] ?? null;
			$currency    = $TMWNI_OPTIONS['price_currency'] ?? null;

			if ( $price_level && preg_match( '/^\d+$/', (string) $price_level ) ) {
				$secret = TMWNI_Sync_Receiver::generate_secret( 'prices' );
				$result = $api_client->sync_post( '/api/sync/start', array(
					'type'            => 'prices',
					'callback_url'    => apply_filters( 'tmwni_push_callback_url', $push_base . 'prices', 'prices' ),
					'callback_secret' => $secret,
					'options'         => array(
						'skus'        => $skus,
						'sku_field'   => $map_field,
						'price_level' => $price_level,
						'currency'    => $currency ? $currency : null,
						'queued'      => $queued,
					),
				) );
				TMWNI_Sync_Receiver::revoke_secret( 'prices' );

				// Previously never checked — a failed connector call (bad
				// callback route, timeout, NetSuite error) looked identical to
				// "nothing needed updating": Processed reached 100%, Updated
				// stayed 0, with no error visible anywhere.
				if ( false === $result ) {
					TMWNI_Settings::write_log_to_db(
						'0',
						0,
						'price-sync',
						sprintf( "'Price Sync' operation failed: %s", $api_client->last_error ? $api_client->last_error : 'Unknown error — check the Node connector logs.' )
					);
				} elseif ( isset( $result['total'] ) && 0 === (int) $result['total'] ) {
					// The call succeeded but NetSuite matched none of the SKUs —
					// otherwise indistinguishable from "nothing needed updating".
					TMWNI_Settings::write_log_to_db(
						'0',
						0,
						'price-sync',
						sprintf(
							"'Price Sync' matched 0 of %d WooCommerce SKUs against the NetSuite '%s' field. Check that Inventory Settings > SKU mapping field matches where your SKUs actually live in NetSuite.",
							count( $skus ),
							$map_field
						)
					);
				}
			}
		}

		if ( $inventory_enabled ) {
			$location_mode = (int) ( $TMWNI_OPTIONS['inventoryDefaultLocation'] ?? 1 );
			$mode_map      = array( 2 => 'default_location', 3 => 'selected_locations' );
			$mode_str      = $mode_map[ $location_mode ] ?? 'all_locations';
			$location_ids  = array();
			if ( 'selected_locations' === $mode_str ) {
				// The settings UI stores the picked location IDs under `netstuite_locations`
				// (legacy installs used `inventoryLocations`).
				$selected     = $TMWNI_OPTIONS['netstuite_locations'] ?? $TMWNI_OPTIONS['inventoryLocations'] ?? array();
				$location_ids = array_values( array_filter( array_map( 'intval', (array) $selected ) ) );

				// No usable IDs — fall back to all locations rather than silently
				// sending an unfiltered "selected_locations" query.
				if ( empty( $location_ids ) ) {
					$mode_str = 'all_locations';
				}
			}

			$secret = TMWNI_Sync_Receiver::generate_secret( 'inventory' );
			$result = $api_client->sync_post( '/api/sync/start', array(
				'type'            => 'inventory',
				'callback_url'    => apply_filters( 'tmwni_push_callback_url', $push_base . 'inventory', 'inventory' ),
				'callback_secret' => $secret,
				'options'         => array(
					'skus'         => $skus,
					'sku_field'    => $map_field,
					'mode'         => $mode_str,
					'location_ids' => $location_ids,
					'qty_field'    => self::inventory_qty_field( $TMWNI_OPTIONS ),
					'item_types'   => $this->get_selected_inventory_item_types(),
					'enable_units' => ! empty( $TMWNI_OPTIONS['inventoryUnitConversion'] ),
					'queued'       => $queued,
				),
			) );
			TMWNI_Sync_Receiver::revoke_secret( 'inventory' );

			if ( false === $result ) {
				$error = $api_client->last_error ? $api_client->last_error : 'Unknown error — check the Node connector logs.';
				TMWNI_Settings::write_log_to_db(
					'0',
					0,
					'inventory-sync',
					sprintf( "'Inventory Sync' operation failed: %s", $error )
				);

				// A challenge page from a CDN/WAF is the one cause a merchant can
				// act on directly, so name it rather than reporting a generic
				// connection error.
				$blocked = false !== stripos( $error, 'Just a moment' )
					|| false !== stripos( $error, 'cloudflare' )
					|| false !== stripos( $error, '<!doctype' )
					|| false !== stripos( $error, '403' );

				$this->set_sync_notice(
					$blocked ? 'blocked' : 'connector_error',
					$blocked
						? __( 'The sync was blocked before it reached this site. A firewall or CDN (such as Cloudflare) answered with a security check instead of letting the update through. Allow the path /wp-json/tmwni/ in your security service, then run the sync again.', 'netsuite-integration-for-woocommerce' )
						: sprintf(
							/* translators: %s: error message returned by the connector. */
							__( 'The sync could not be completed: %s', 'netsuite-integration-for-woocommerce' ),
							$error
						)
				);
			} elseif ( isset( $result['total'] ) && 0 === (int) $result['total'] ) {
				// The call succeeded but NetSuite matched none of the SKUs —
				// otherwise indistinguishable from "nothing needed updating".
				TMWNI_Settings::write_log_to_db(
					'0',
					0,
					'inventory-sync',
					sprintf(
						"'Inventory Sync' matched 0 of %d WooCommerce SKUs against the NetSuite '%s' field. Check that Inventory Settings > SKU mapping field matches where your SKUs actually live in NetSuite, and that those items have stock records in the selected location(s).",
						count( $skus ),
						$map_field
					)
				);
				$this->set_sync_notice(
					'no_match',
					sprintf(
						/* translators: %s: NetSuite field name the SKUs were compared against. */
						__( 'NetSuite returned no matching items. Your products were compared against the NetSuite "%s" field and none matched. Check Inventory Settings → SKU mapping field, and that the items hold stock in the selected location(s).', 'netsuite-integration-for-woocommerce' ),
						$map_field
					)
				);
			}
		}
	}

	/**
	 * Resolve the configured inventory location filter into connector arguments.
	 *
	 * @return array{0:string,1:int[]} [ mode, location_ids ]
	 */
	private function get_inventory_location_args(): array {
		global $TMWNI_OPTIONS;

		$location_mode = (int) ( $TMWNI_OPTIONS['inventoryDefaultLocation'] ?? 1 );
		$mode_map      = array( 2 => 'default_location', 3 => 'selected_locations' );
		$mode_str      = $mode_map[ $location_mode ] ?? 'all_locations';
		$location_ids  = array();

		if ( 'selected_locations' === $mode_str ) {
			// The settings UI stores the picked location IDs under `netstuite_locations`
			// (legacy installs used `inventoryLocations`).
			$selected     = $TMWNI_OPTIONS['netstuite_locations'] ?? $TMWNI_OPTIONS['inventoryLocations'] ?? array();
			$location_ids = array_values( array_filter( array_map( 'intval', (array) $selected ) ) );

			// No usable IDs — fall back to all locations rather than silently
			// sending an unfiltered "selected_locations" query.
			if ( empty( $location_ids ) ) {
				$mode_str = 'all_locations';
			}
		}

		return array( $mode_str, $location_ids );
	}

	/**
	 * Fetch one batch's quantities/prices from the connector and apply them here.
	 *
	 * One outbound request, one response, applied locally — nothing has to reach
	 * this site from outside, so bot protection and WAF rules can't silently break
	 * the sync. Inventory and prices come back together, replacing the two separate
	 * push calls the legacy path made.
	 *
	 * @param string[] $skus Batch of WooCommerce SKUs.
	 * @return bool True when the connector answered — including when it matched
	 *              nothing, which is a real answer and must not trigger a
	 *              pointless retry. False only when the request could not be
	 *              completed, so the caller can fall back to the push path.
	 */
	/**
	 * Store the NetSuite item internal ID on products that don't have one.
	 *
	 * Inventory and price sync match on SKU alone and never recorded the link, so
	 * a product created directly in NetSuite kept syncing stock without ever
	 * being connected to its NetSuite record. Existing links are left untouched —
	 * a SKU match is a good guess, not better than a value a merchant set
	 * deliberately.
	 *
	 * @param array<string, int|string> $item_ids SKU => NetSuite item internal ID.
	 * @return int Number of products newly linked.
	 */
	public static function link_products_to_netsuite_items( array $item_ids ): int {
		$linked = 0;

		foreach ( $item_ids as $sku => $ns_item_id ) {
			$ns_item_id = (int) $ns_item_id;
			$sku        = (string) $sku;
			if ( $ns_item_id <= 0 || '' === $sku ) {
				continue;
			}

			$product_id = wc_get_product_id_by_sku( $sku );
			if ( ! $product_id ) {
				continue;
			}

			if ( (int) get_post_meta( $product_id, TMWNI_Settings::$ns_product_id, true ) > 0 ) {
				continue;
			}

			update_post_meta( $product_id, TMWNI_Settings::$ns_product_id, $ns_item_id );
			++$linked;
		}

		return $linked;
	}

	private function update_batch_pull( array $skus, string $map_field, bool $price_enabled, bool $inventory_enabled, bool $queued ): bool {
		global $TMWNI_OPTIONS;

		list( $mode_str, $location_ids ) = $this->get_inventory_location_args();

		$price_level = $TMWNI_OPTIONS['price_level_name'] ?? null;
		$currency    = $TMWNI_OPTIONS['price_currency'] ?? null;
		$sync_price  = $price_enabled && $price_level && preg_match( '/^\d+$/', (string) $price_level );

		$api_client = new TMWNI_API_Client();
		$api_client->set_log_context( 'inventory-sync', 0 );

		$result = $api_client->sync_post(
			'/api/products/sync-inventory',
			array(
				'skus'         => $skus,
				'sku_field'    => $map_field,
				'mode'         => $mode_str,
				'location_ids' => $location_ids,
				'qty_field'    => strtolower( $TMWNI_OPTIONS['inventorySyncField'] ?? 'quantityonhand' ),
				'item_types'   => $this->get_selected_inventory_item_types(),
				'enable_units' => ! empty( $TMWNI_OPTIONS['inventoryUnitConversion'] ),
				'sync_price'   => (bool) $sync_price,
				'price_level'  => $sync_price ? $price_level : null,
				'currency'     => $currency ? $currency : null,
			)
		);

		// Don't log a failure here — the caller falls back to the push path, and
		// that attempt reports the real outcome. Logging both would show two
		// failures for one batch even when the fallback succeeded.
		//
		// Keep the reason, though. The caller's message used to say the cause was
		// "logged immediately before this entry" when nothing had been logged at
		// all, so a direct fetch that failed for its own reason — a timeout, a
		// 500 from the connector — looked identical to one that was simply
		// unavailable, and the real error was lost.
		if ( false === $result ) {
			$this->last_pull_error = $api_client->last_error ? $api_client->last_error : '';
			return false;
		}

		$this->last_pull_error = '';

		// request() already unwraps a { success, data } envelope, but accept the
		// wrapped shape too so a change on the connector can't silently yield
		// "0 updated" instead of an error.
		$data      = isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : $result;
		$inventory = isset( $data['inventory'] ) && is_array( $data['inventory'] ) ? $data['inventory'] : array();
		$prices    = isset( $data['prices'] ) && is_array( $data['prices'] ) ? $data['prices'] : array();

		// Link products that have no NetSuite ID stored yet. Stock and price sync
		// match purely on SKU, so a product created by hand in NetSuite would sync
		// its stock forever while still showing no NetSuite ID in WooCommerce —
		// and order sync would have to search for it by SKU every time.
		if ( isset( $data['item_ids'] ) && is_array( $data['item_ids'] ) ) {
			self::link_products_to_netsuite_items( $data['item_ids'] );
		}

		if ( ! class_exists( 'ItemClient' ) ) {
			require_once TMWNI_DIR . 'inc/item.php';
		}

		if ( $inventory_enabled ) {
			if ( ! empty( $inventory ) ) {
				// Pass the SKUs the price sync will also update, so each product is
				// counted once — and, crucially, so stock still counts when the
				// price query returned nothing.
				( new ItemClient() )->updateWooQuantity( $inventory, $queued, $sync_price ? $prices : array() );
			} else {
				// Succeeded but matched nothing — otherwise indistinguishable from
				// "nothing needed updating".
				//
				// Don't blame the SKU mapping field when the price half of this
				// same request matched using that very field: the SKUs are
				// demonstrably fine, and sending someone to re-check that setting
				// wastes their time. This is the mirror of the check the price
				// branch below already makes. Stock has conditions price does not
				// — location, item type, which quantity field — so name those
				// instead, since they are what the merchant has to go and check.
				$prices_matched = ! empty( $prices );

				TMWNI_Settings::write_log_to_db(
					'0',
					0,
					'inventory-sync',
					$prices_matched
						? sprintf(
							"'Inventory Sync' found no stock rows for %d SKU(s), although prices for the same items matched against the NetSuite '%s' field — so the SKU mapping is correct. Queried location(s): %s. Item type(s): %s. Quantity field: '%s'. Check that these items hold stock records in those location(s), and that the item types above are the ones you stock.",
							count( $skus ),
							$map_field,
							empty( $location_ids ) ? 'all' : implode( ', ', (array) $location_ids ),
							implode( ', ', (array) $this->get_selected_inventory_item_types() ),
							strtolower( $TMWNI_OPTIONS['inventorySyncField'] ?? 'quantityonhand' )
						)
						: sprintf(
							"'Inventory Sync' matched 0 of %d WooCommerce SKUs against the NetSuite '%s' field. Check that Inventory Settings > SKU mapping field matches where your SKUs actually live in NetSuite, and that those items have stock records in the selected location(s).",
							count( $skus ),
							$map_field
						)
				);
				$this->set_sync_notice(
					'no_match',
					$prices_matched
						? sprintf(
							/* translators: 1: NetSuite field name the SKUs were compared against. 2: NetSuite location IDs queried, or "all". */
							__( 'NetSuite returned no stock rows, although prices for the same items matched against the "%1$s" field — so your SKU mapping is correct. Check that these items hold stock records in location(s): %2$s, and that the item types selected under Inventory Settings are the ones you stock.', 'netsuite-integration-for-woocommerce' ),
							$map_field,
							empty( $location_ids ) ? __( 'all', 'netsuite-integration-for-woocommerce' ) : implode( ', ', (array) $location_ids )
						)
						: sprintf(
							/* translators: %s: NetSuite field name the SKUs were compared against. */
							__( 'NetSuite returned no matching items. Your products were compared against the NetSuite "%s" field and none matched. Check Inventory Settings → SKU mapping field, and that the items hold stock in the selected location(s).', 'netsuite-integration-for-woocommerce' ),
							$map_field
						)
				);
			}
		}

		if ( $sync_price ) {
			if ( ! empty( $prices ) ) {
				( new ItemClient() )->updateProductPrice( $prices, $map_field, $queued );
			} else {
				// Don't blame the SKU mapping field when the inventory half of this
				// same request matched using that very field — the SKUs are clearly
				// fine, and sending someone to re-check that setting wastes their
				// time. The price query carries extra conditions inventory doesn't
				// (price level, currency, quantity break), so point at those instead.
				$inventory_matched = ! empty( $inventory );

				TMWNI_Settings::write_log_to_db(
					'0',
					0,
					'price-sync',
					$inventory_matched
						? sprintf(
							"'Price Sync' found no prices for %d SKU(s), although stock for the same items matched normally — so the SKU mapping is correct. NetSuite returned no price rows for price level '%s'%s. Check that this price level actually has a price against these items, and that the selected currency matches.",
							count( $skus ),
							(string) ( $price_level ?? '' ),
							$currency ? sprintf( " in currency '%s'", (string) $currency ) : ''
						)
						: sprintf(
							"'Price Sync' matched 0 of %d WooCommerce SKUs against the NetSuite '%s' field. Check that Inventory Settings > SKU mapping field matches where your SKUs actually live in NetSuite.",
							count( $skus ),
							$map_field
						)
				);
			}
		}

		return true;
	}

	/**
	 * Which NetSuite item-location record types to include in the inventory query.
	 * Accounts without the Assembly Items feature have no `assemblyitemlocations`
	 * record, so the merchant can restrict the query via inventorySyncItemTypes.
	 *
	 * @return string[] Subset of ['inventory','assembly'].
	 */
	private function get_selected_inventory_item_types(): array {
		global $TMWNI_OPTIONS;

		$valid = array( 'inventory', 'assembly' );
		$raw   = $TMWNI_OPTIONS['inventorySyncItemTypes'] ?? null;

		// Legacy single-string option.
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
	 * SOAP mode: fetch price/inventory directly from NetSuite via the legacy
	 * ItemClient (inc/NS_Restlet, no Node connector server) and write into
	 * WooCommerce through the same shared updateProductPrice()/updateWooQuantity().
	 *
	 * @param string $sku_list          SQL-quoted SKU list ("'sku1', 'sku2'") — same format ItemClient expects.
	 */
	private function update_batch_soap( string $sku_list, string $map_field, bool $price_enabled, bool $inventory_enabled, bool $queued ): void {
		global $TMWNI_OPTIONS;

		require_once TMWNI_DIR . 'inc/item.php';
		require_once TMWNI_DIR . 'inc/NS_Restlet/netsuiteRestAPI.php';
		$client = new ItemClient();

		if ( $price_enabled ) {
			$client->getProductPriceData(
				$sku_list,
				$map_field,
				$TMWNI_OPTIONS['price_level_name'] ?? '',
				$TMWNI_OPTIONS['price_currency'] ?? '',
				'/suiteql',
				$queued
			);
		}

		if ( $inventory_enabled ) {
			$location_mode = (int) ( $TMWNI_OPTIONS['inventoryDefaultLocation'] ?? 1 );

			if ( 1 === $location_mode || 3 === $location_mode ) {
				$client->getInventoryFromNetsuite( $sku_list, $map_field, '/suiteql', $queued );
			} elseif ( 2 === $location_mode ) {
				$client->getDefaultLocationInventory( $sku_list, $map_field, '/suiteql', $queued );
			}
		}
	}

	private function get_sku_mapping_field(array $options): string {
		if (( $options['sku_mapping_field'] ?? '' ) === 'customFieldList') {
			return strtolower( str_replace('Field ID: ', '', $options['sku_mapping_custom_field'] ?? '') );
		}
		// SuiteQL JSON responses use lowercase column keys — the field must match.
		return strtolower( $options['sku_mapping_field'] ?? 'itemid' );
	}

	/**
	 * Get all published product/variation SKUs
	 */
	/**
	 * Public wrapper for Action Scheduler / helpers (avoids constructing duplicate NS_Inventory instances).
	 *
	 * @return array<int, string>
	 */
	public function get_all_published_product_skus_for_sync(): array {
		return $this->get_all_published_product_skus();
	}

	private function get_all_published_product_skus(): array {
		global $wpdb;

		$results = $wpdb->get_results(
			"SELECT ID FROM {$wpdb->posts}
             WHERE (post_type = 'product' OR post_type = 'product_variation')
             AND post_status = 'publish'"
		);

		$results = apply_filters('tm_netsuite_get_all_woo_product', $results);

		// Deduplicate by raw SKU so variations/products with the same SKU
		// don't cause duplicate queue items and repeated log entries.
		$skus    = [];
		$seen    = [];
		$skipped = 0;

		// Read the SKUs in chunks with the meta cache primed, rather than one
		// query per product. The query above selects only IDs, so nothing has
		// warmed the meta cache and each get_post_meta() was its own round trip:
		// on a 8,000-product catalogue that is 8,000 queries to build one list,
		// every time inventory or price sync runs. update_postmeta_cache() reads
		// a chunk in a single query; the chunk is dropped again afterwards so a
		// large catalogue cannot exhaust memory holding meta it has finished
		// with.
		$ids = array();
		foreach ( $results as $row ) {
			if ( is_object( $row ) && isset( $row->ID ) ) {
				$ids[] = (int) $row->ID;
			} elseif ( is_numeric( $row ) ) {
				// An add-on filtering tm_netsuite_get_all_woo_product may hand
				// back plain ids.
				$ids[] = (int) $row;
			}
		}

		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			update_postmeta_cache( $chunk );

			foreach ( $chunk as $post_id ) {
				$sku = get_post_meta( $post_id, '_sku', true );
				$sku = is_string( $sku ) ? trim( $sku ) : (string) $sku;
				if ( '' !== $sku ) {
					if ( isset( $seen[ $sku ] ) ) {
						continue;
					}
					$seen[ $sku ] = true;

					$skus[] = "'" . esc_sql( $sku ) . "'";
				} else {
					++$skipped;
				}
			}

			foreach ( $chunk as $post_id ) {
				wp_cache_delete( $post_id, 'post_meta' );
			}
		}

		update_option('skipped_count', $skipped, false);

		return $skus;
	}

	private function get_total_published_products(): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts}
             WHERE (post_type = 'product' OR post_type = 'product_variation')
             AND post_status = 'publish'"
		);
	}

	/**
	 * Process SKUs in batches (synchronous fallback)
	 */
	public function processedData(array $skus): bool {
		global $TMWNI_OPTIONS;

		$batch_size = TMWNI_Settings::get_inventory_sku_lot_limit( $TMWNI_OPTIONS );
		$batches    = array_chunk( $skus, $batch_size );

		foreach ($batches as $batch) {
			$count = count($batch);
			$old   = (int) get_option('processed_products', 0);
			update_option('processed_products', $old + $count, false);

			$this->update_batch(implode(', ', $batch), true);
		}

		return true;
	}

	// ── Progress / Status AJAX ──────────────────────────────────────

	public function fetch_price_update_status(): void {
		$this->verify_inventory_ajax_request();
		$this->send_progress_response('price');
	}

	public function fetch_inventory_update_status(): void {
		$this->verify_inventory_ajax_request();
		$this->send_progress_response('inventory');
	}

	private function send_progress_response(string $type): void {

		$processed = (int) get_option('processed_products', 0);
		$updated   = (int) get_option('updated_products_count', 0);
		$skipped   = (int) get_option('skipped_count', 0);
		$not_found = get_option('not_found_skus', []);

		$upload_dir = wp_upload_dir();
		$log_file   = $upload_dir['basedir'] . '/' . ( 'price' === $type
			? TMWNI_Settings::$ns_price_log_file
			: TMWNI_Settings::$ns_inventory_log_file );

		$logs = file_exists($log_file) ? file_get_contents($log_file) : '';

		wp_send_json_success([
			'success'         => true,
			'processed_count' => $processed,
			'updated_count'   => $updated,
			'skipped_count'   => $skipped,
			'skus'            => $not_found,
			'logs'            => $logs,
		]);
	}

	/**
	 * Which NetSuite quantity field to read stock from.
	 *
	 * Falls back to quantityonhand when the setting is empty, which is both the
	 * NetSuite default and what every site had before the setting existed.
	 *
	 * @param array $options Merged TMWNI options.
	 * @return string
	 */
	private static function inventory_qty_field( $options ) {
		$field = strtolower( (string) ( $options['inventorySyncField'] ?? '' ) );

		return '' !== $field ? $field : 'quantityonhand';
	}

}

/**
 * Run catalog inventory/price sync (recurring Action Scheduler or manual batched job).
 *
 * @param bool $manual When true, use processedData() so admin progress counters update.
 */
function tmwni_inventory_run_catalog_sync( bool $manual = false ): void {
	global $tmwni_inventory;

	if ( ! $tmwni_inventory instanceof NS_Inventory ) {
		$tmwni_inventory = new NS_Inventory();
	}

	if ( $manual ) {
		$skus = $tmwni_inventory->get_all_published_product_skus_for_sync();
		if ( ! empty( $skus ) ) {
			$skus = apply_filters( 'tm_woo_products_skus', $skus );
			$tmwni_inventory->processedData( $skus );
		}
		return;
	}

	$tmwni_inventory->process_inventory_update();
}

/**
 * Process a list of SQL-quoted SKUs (legacy per-SKU Action Scheduler worker).
 *
 * @param array<int, string> $quoted_skus SKU strings for SuiteQL IN clause.
 */
function tmwni_inventory_process_quoted_skus( array $quoted_skus ): void {
	global $tmwni_inventory;

	if ( ! $tmwni_inventory instanceof NS_Inventory ) {
		$tmwni_inventory = new NS_Inventory();
	}

	$tmwni_inventory->processedData( $quoted_skus );

}

$GLOBALS['tmwni_inventory'] = new NS_Inventory();
