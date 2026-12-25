<?php

defined( 'ABSPATH' ) || exit;



/**
 * Plugin bootstrap: hooks, NetSuite clients, Action Scheduler + WP_Background_Process fallbacks.
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

require_once TMWNI_DIR . 'inc/orderRefund.php';
require_once TMWNI_DIR . 'inc/class-tmwni-api-client.php';

use Automattic\WooCommerce\Utilities\OrderUtil;

class TMWNI_Loader {

	private static $instance                       = null;
	private static $customer_sync_running          = array();
	private static $order_sync_queued_request      = array();
	private static $order_tracking_fetch_lock_held = false;

	/** Order meta: sync in progress (prevents duplicate addOrder before NS id is saved). */
	private const ORDER_SYNC_IN_PROGRESS_META = '_tm_ns_order_sync_in_progress';

	/** MySQL advisory lock name for fulfilment/tracking cron (cross-process). */
	private const ORDER_TRACKING_MYSQL_LOCK_NAME = 'tmwni_order_tracking_fetch';

	/** Option fallback when GET_LOCK is unavailable; must exceed longest expected poll runtime. */
	private const ORDER_TRACKING_OPTION_LOCK = 'tmwni_order_tracking_fetch_lock_v2';

	public static function getInstance() {
		if (null === self::$instance) {
			self::$instance = new TMWNI_Loader();
		}
		return self::$instance;
	}

	public $add_netsuite_order = null;

	public $add_netsuite_customer = null;

	private ?TMWNI_API_Client $api_client = null;

	/** Why the last process_credit_memo_refund() call failed, for the queue's failed-sync record. */
	public string $last_credit_memo_error = '';

	// SOAP mode only (NetSuite Addon for WooCommerce active) — legacy direct-to-NetSuite clients.
	public $netsuiteOrderClient                                   = null;
	public $netsuiteService                                       = null;
	private ?TMWNI_Customer_Sync_Handler $customer_sync_handler   = null;
	private ?TMWNI_Guest_Customer_Handler $guest_customer_handler = null;

	/**
	 * Prevent duplicate customer sync in same request.
	 *
	 * @param int $customer_id Customer ID.
	 * @return bool
	 */
	private function is_customer_sync_running( $customer_id ) {

		$customer_id = (int) $customer_id;

		if ( isset( self::$customer_sync_running[ $customer_id ] ) ) {
			return true;
		}

		self::$customer_sync_running[ $customer_id ] = true;

		return false;
	}

	/**
	 * Clear runtime customer sync lock.
	 *
	 * @param int $customer_id Customer ID.
	 * @return void
	 */
	private function clear_customer_sync_running( $customer_id ) {

		$customer_id = (int) $customer_id;

		if ( isset( self::$customer_sync_running[ $customer_id ] ) ) {
			unset( self::$customer_sync_running[ $customer_id ] );
		}
	}

	/**
	 * Skip standalone customer sync during checkout when order sync will handle it.
	 *
	 * Avoids customer-add on account creation followed by customer-update on order sync.
	 *
	 * @return bool
	 */
	private function should_defer_customer_sync_during_checkout() {
		global $TMWNI_OPTIONS;

		if ( empty( $TMWNI_OPTIONS['enableOrderSync'] ) || ! TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['enableOrderSync'] ) ) {
			return false;
		}

		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return true;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only context detection (are we in WooCommerce's checkout AJAX flow?), not a state-changing action.
		if ( ! empty( $_GET['wc-ajax'] ) && 'checkout' === $_GET['wc-ajax'] ) {
			return true;
		}

		if ( doing_action( 'woocommerce_checkout_order_processed' ) ) {
			return true;
		}

		if ( function_exists( 'doing_action' ) && doing_action( 'woocommerce_store_api_checkout_order_processed' ) ) {
			return true;
		}

		return false;
	}

	/**
	 * WooCommerce created_customer hook: sync unless deferred to order flow.
	 *
	 * @param int $customer_id User ID.
	 * @return int|false NetSuite internal ID or false.
	 */
	public function on_woocommerce_created_customer( $customer_id ) {
		if ( $this->should_defer_customer_sync_during_checkout() ) {
			return false;
		}

		$this->defer_customer_sync_to_shutdown( (int) $customer_id );

		return false;
	}

	/**
	 * Whether this WooCommerce order already has a NetSuite internal id.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	private function order_has_netsuite_id( $order_id ) {
		return ! empty( $this->getOrderInternalIdFromDB( $order_id ) );
	}

	/**
	 * WooCommerce order statuses that must never sync to NetSuite.
	 *
	 * @return string[] Status slugs without the wc- prefix.
	 */
	public function get_netsuite_blocked_order_statuses() {
		$statuses = array( 'cancelled', 'refunded', 'failed', 'trash' );

		/**
		 * Filter blocked WooCommerce order statuses for NetSuite sync.
		 *
		 * @param string[] $statuses Status slugs without wc- prefix.
		 */
		return apply_filters( 'tm_netsuite_blocked_order_statuses', $statuses );
	}

	/**
	 * Whether a WooCommerce order may be synced to NetSuite (auto, queue, or manual).
	 *
	 * @param int|\WC_Order $order Order ID or object.
	 * @return bool
	 */
	public function is_order_eligible_for_netsuite_sync( $order ) {
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( (int) $order );
		}

		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		$status = $order->get_status();
		if ( in_array( $status, $this->get_netsuite_blocked_order_statuses(), true ) ) {
			return false;
		}

		// Registered-user orders honor the Customer Sync tab's role allow-list — a
		// customer whose role isn't selected there was never synced to NetSuite, so
		// their orders would otherwise fail trying to reference a NetSuite customer
		// that doesn't exist.
		$user_id = $order->get_user_id();
		if ( $user_id && ! $this->is_customer_role_allowed( $user_id ) ) {
			return false;
		}

		/**
		 * Final gate before any order is queued or sent to NetSuite.
		 *
		 * @param bool     $eligible True when the order may sync.
		 * @param WC_Order $order    WooCommerce order.
		 */
		return (bool) apply_filters( 'tm_netsuite_should_sync_order', true, $order );
	}

	/**
	 * "Sync these user roles" (Customer Settings) — whether this user's role is
	 * in the allow-list. Only restricts once the admin has actually configured
	 * specific roles; an empty/untouched setting allows everyone. Mirrors
	 * TMWNI_Customer_Sync_Handler::should_sync_role() (the SOAP-mode check).
	 *
	 * @param int $user_id WP user ID.
	 * @return bool True when the user may sync to NetSuite.
	 */
	public function is_customer_role_allowed( $user_id ) {
		global $TMWNI_OPTIONS;

		$allowed_roles = isset( $TMWNI_OPTIONS['customer_roles'] ) && is_array( $TMWNI_OPTIONS['customer_roles'] )
			? array_map( 'strtolower', $TMWNI_OPTIONS['customer_roles'] )
			: array();

		if ( empty( $allowed_roles ) ) {
			return true;
		}

		$user_data = get_userdata( (int) $user_id );
		if ( ! $user_data ) {
			return true;
		}

		$user_roles = array_map( 'strtolower', (array) $user_data->roles );
		return ! empty( array_intersect( $user_roles, $allowed_roles ) );
	}

	/**
	 * Idempotency lock: one queue/sync request per order per HTTP request + short transient.
	 *
	 * @param int $order_id Order ID.
	 * @return bool True when the caller may proceed; false if already queued/syncing.
	 */
	private function acquire_order_sync_queue_lock( $order_id ) {
		$order_id = (int) $order_id;
		if ( ! $order_id ) {
			return false;
		}

		if ( isset( self::$order_sync_queued_request[ $order_id ] ) ) {
			return false;
		}

		$transient_key = 'tm_ns_order_queued_' . $order_id;
		if ( get_transient( $transient_key ) ) {
			return false;
		}

		self::$order_sync_queued_request[ $order_id ] = true;
		set_transient( $transient_key, 1, 15 * MINUTE_IN_SECONDS );

		return true;
	}

	/**
	 * Clear in-request and transient flags after an order sync was queued.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	private function release_order_sync_queue_lock( $order_id ) {
		$order_id = (int) $order_id;
		unset( self::$order_sync_queued_request[ $order_id ] );
		delete_transient( 'tm_ns_order_queued_' . $order_id );
	}

	/**
	 * Max age (seconds) of an in-progress marker before it is treated as stale.
	 *
	 * A sync killed by a PHP fatal error, timeout or OOM never runs its cleanup
	 * (the `finally` block), so the marker would otherwise stay set forever and
	 * permanently block that order from ever syncing again.
	 */
	const ORDER_SYNC_IN_PROGRESS_TTL = 600;

	/**
	 * Whether a NetSuite order sync is marked in progress for this order.
	 *
	 * Markers older than ORDER_SYNC_IN_PROGRESS_TTL are considered stale (the
	 * previous attempt crashed before clearing it) and reported as not in
	 * progress so the order can be retried.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	private function is_order_sync_in_progress( $order_id ) {
		$started = (int) tm_ns_get_post_meta( (int) $order_id, self::ORDER_SYNC_IN_PROGRESS_META, true );
		if ( $started <= 0 ) {
			return false;
		}

		if ( ( time() - $started ) > self::ORDER_SYNC_IN_PROGRESS_TTL ) {
			// Stale marker from a crashed/timed-out sync; clear and allow retry.
			tm_ns_delete_post_meta( (int) $order_id, self::ORDER_SYNC_IN_PROGRESS_META );
			return false;
		}

		return true;
	}

	/**
	 * Set or clear the in-progress marker for order sync (HPOS-safe meta).
	 *
	 * @param int  $order_id Order ID.
	 * @param bool $in_progress Whether sync is active.
	 * @return void
	 */
	private function set_order_sync_in_progress( $order_id, $in_progress ) {
		$order_id = (int) $order_id;
		if ( $in_progress ) {
			tm_ns_update_post_meta( $order_id, self::ORDER_SYNC_IN_PROGRESS_META, time() );
		} else {
			tm_ns_delete_post_meta( $order_id, self::ORDER_SYNC_IN_PROGRESS_META );
		}
	}



	/**
	 * Release an in-flight sync lock.
	 *
	 * @param string $lock_key Lock key suffix (e.g. customer_123).
	 * @return void
	 */
	private function release_sync_lock( string $lock_key ): void {
		delete_transient( 'tmwni_sync_lock_' . $lock_key );
	}

	/**
	 * True while NetSuite -> Woo customer import is actively writing users.
	 *
	 * @return bool
	 */
	private function is_customer_import_context_active(): bool {
		if ( ! empty( $GLOBALS['tmwni_customer_import_context'] ) ) {
			return true;
		}
		return false !== get_transient( 'tmwni_customer_import_context' );
	}

	/**
	 * Re-queue a customer whose sync landed inside a NetSuite -> Woo import.
	 *
	 * While the customer import runs, Woo -> NetSuite pushes are suppressed so a
	 * record just written by the import is not immediately sent back. Until
	 * 2.6.2 that suppression simply returned false: the sync was dropped with no
	 * log row and no retry, so a registration that happened to land inside the
	 * window vanished. On a site importing hourly that is a real loss, and it is
	 * indistinguishable from the sync never having been triggered at all.
	 *
	 * The guard transient lives for 300 seconds, so the retry is scheduled just
	 * past it. One retry per customer per 30 minutes: if an import is running so
	 * continuously that the retry lands inside another window, the customer is
	 * still picked up by the next profile save or order rather than looping.
	 *
	 * @since 2.6.2
	 *
	 * @param int $customer_id WordPress user ID.
	 * @param int $order_id    Optional originating order ID.
	 * @return void
	 */
	private function requeue_customer_after_import( $customer_id, $order_id = 0 ) {
		$customer_id = absint( $customer_id );
		$order_id    = absint( $order_id );
		if ( ! $customer_id ) {
			return;
		}

		$retry_key   = 'tmwni_cust_import_retry_' . $customer_id;
		$retry_armed = false;

		if ( ! get_transient( $retry_key ) && class_exists( 'TMWNI_Action_Scheduler' ) && TMWNI_Action_Scheduler::is_available() ) {
			set_transient( $retry_key, 1, 30 * MINUTE_IN_SECONDS );

			$args = array(
				'customer_id' => $customer_id,
				'order_id'    => $order_id,
				'attempt'     => 0,
			);

			as_schedule_single_action(
				time() + 310,
				TMWNI_Action_Scheduler::HOOK_PROCESS_SINGLE_CUSTOMER,
				array( $args ),
				TMWNI_Action_Scheduler::GROUP,
				false
			);

			$retry_armed = true;
		}

		TMWNI_Settings::write_log_to_db(
			'0',
			$customer_id,
			'customer-add',
			sprintf(
				'Customer sync for WooCommerce Customer ID = %d was postponed because a NetSuite customer import was running. %s',
				$customer_id,
				$retry_armed
					? 'It has been re-queued and will run again in about five minutes.'
					: 'It will be retried the next time the customer is saved or places an order.'
			)
		);
	}
	
	/**
	 * Construct
	 *
	 */
	public function __construct() {
		$this->load_dependencies();
		global $TMWNI_OPTIONS;

		// NetSuite credentials must be configured before the loader does anything.
		if ( ! TMWNI_Settings::areCredentialsDefined() ) {
			add_action( 'admin_notices', [ $this, 'server_not_configured_notice' ] );
			return;
		}



		// Queue AJAX handlers only; SOAP clients load on first sync (init_clients).
		$this->init_background_queue_handlers();
		$this->register_customer_hooks( $TMWNI_OPTIONS );
		$this->register_order_hooks( $TMWNI_OPTIONS );
		$this->register_fulfillment_hooks( $TMWNI_OPTIONS );
		$this->register_refund_hooks( $TMWNI_OPTIONS );
		
		
	}

	

	/**
	 * Load required files
	 */
	private function load_dependencies() {
		require_once TMWNI_DIR . 'inc/inventory.php';
		require_once TMWNI_DIR . 'inc/orderRefund.php';
		require_once TMWNI_DIR . 'inc/common.php';
		require_once TMWNI_DIR . 'inc/product-sync.php';
		require_once TMWNI_DIR . 'inc/customer_import.php';
		require_once TMWNI_DIR . 'inc/customer_handlers/class-address-builder.php';
		require_once TMWNI_DIR . 'inc/class-tmwni-sync-receiver.php';

		// SOAP mode only — legacy direct-to-NetSuite order/customer/tracking clients.
		if ( TMWNI_Settings::is_soap_mode() ) {
			require_once TMWNI_DIR . 'inc/customer.php';
			require_once TMWNI_DIR . 'inc/order.php';
			require_once TMWNI_DIR . 'inc/orderTracking.php';
		}

		add_action( 'rest_api_init', static function () {
			( new TMWNI_Sync_Receiver() )->register_routes();
		} );
	}

	/**
	 * Register WP_Background_Process workers (no SOAP; safe on every request).
	 *
	 * @return void
	 */
	private function init_background_queue_handlers() {
		if ( ! class_exists( 'WP_Background_Process', false ) ) {
			return;
		}

		tmwni_require_wp_background_fallbacks();

		if ( empty( $this->add_netsuite_order ) ) {
			$this->add_netsuite_order = new Add_Netsuite_Order();
		}

		if ( empty( $this->add_netsuite_customer ) ) {
			$this->add_netsuite_customer = new Add_Netsuite_Customer();
		}
	}

	/**
	 * Initialize the API client (lazy initialization).
	 */
	private function init_clients() {
		if ( TMWNI_Settings::is_soap_mode() ) {
			if ( class_exists( 'SOAPClient', false ) ) {
				if ( empty( $this->netsuiteOrderClient ) || ! is_object( $this->netsuiteOrderClient ) ) {
					$this->netsuiteOrderClient = new OrderClient();
				}
				if ( empty( $this->netsuiteService ) || ! is_object( $this->netsuiteService ) ) {
					require_once TMWNI_DIR . 'inc/NS_Toolkit/src/NetSuiteService.php';
					$this->netsuiteService = new \NetSuite\NetSuiteService( null, [ 'exceptions' => true ] );
				}
			}
			$this->init_handlers();
		} elseif ( null === $this->api_client ) {
			$this->api_client = new TMWNI_API_Client();
		}
		$this->init_background_queue_handlers();
	}

	/**
	 * Initialize SOAP-mode customer sync handlers (lazy initialization).
	 */
	private function init_handlers() {
		if ( empty( $this->customer_sync_handler ) ) {
			require_once TMWNI_DIR . 'inc/customer_handlers/class-customer-sync-handler.php';
			$this->customer_sync_handler = new TMWNI_Customer_Sync_Handler();
		}

		if ( empty( $this->guest_customer_handler ) ) {
			require_once TMWNI_DIR . 'inc/customer_handlers/class-guest-customer-handler.php';
			$this->guest_customer_handler = new TMWNI_Guest_Customer_Handler();
		}
	}

		/**
	 * Customer sync hooks
	 */
	private function register_customer_hooks( array $options ) {

		if (
			empty( $options['enableCustomerSync'] ) ||
			! TMWNI_Settings::is_enabled( $options['enableCustomerSync'] )
		) {
			return;
		}

		/**
		 * WooCommerce customer creation.
		 */
		add_action(
			'woocommerce_created_customer',
			array( $this, 'on_woocommerce_created_customer' ),
			999
		);

		/**
		 * Profile updates.
		 */
		add_action(
			'profile_update',
			array( $this, 'profileUpdateNetSuiteUser' ),
			999
		);

		/**
		 * Optional:
		 * Only sync admin-created users.
		 */
		add_action(
			'user_register',
			array( $this, 'on_admin_user_register' ),
			999
		);
	}

	/**
	 * Any newly registered user: queue NetSuite sync on shutdown (non-blocking).
	 *
	 * This used to return early unless is_admin(), so only users created inside
	 * wp-admin were ever queued. That guard protected nothing — checkout is
	 * already excluded by should_defer_customer_sync_during_checkout(), and an
	 * ordinary WooCommerce registration arrives on woocommerce_created_customer
	 * — while silently discarding every user created any other way: B2B
	 * sub-account plugins, membership plugins, CSV imports, WP-CLI and the REST
	 * API all call wp_insert_user() directly from a front-end or CLI context.
	 * Those customers were never queued and never logged, so the Logs tab showed
	 * nothing at all and the omission looked like the sync being broken.
	 *
	 * Queueing is still deferred to shutdown, which matters here: a plugin that
	 * assigns the customer's role after wp_insert_user() returns has done so by
	 * the time the job is created, so the "Sync these user roles" check in
	 * addUpdateNetsuiteCustomer() sees the final role rather than the default
	 * one. Roles that are not selected are skipped there, with a log row, so
	 * widening this hook costs one row per newly created user and never more.
	 *
	 * Two things the is_admin() guard was silently doing have to be kept, and are
	 * now done explicitly:
	 *
	 * - Checkout. is_admin() is false during checkout, so this hook never fired
	 *   there. on_woocommerce_created_customer() has always deferred to the order
	 *   sync in that case; without the same check here, a buyer who creates an
	 *   account at checkout would get a standalone customer-add racing the order
	 *   sync's own customer lookup — the duplicate-customer bug fixed in 2.6.1.
	 *
	 * - The customer import's own users. TMWNI_Customer_Import::create_woo_user()
	 *   calls wp_insert_user(), so this hook fires for customers just pulled DOWN
	 *   from NetSuite. Action Scheduler's async runner goes through admin-ajax,
	 *   where is_admin() is true, so those were already being queued and were
	 *   only discarded later by the import-context guard in the worker. Now that
	 *   that guard retries instead of dropping, they would be sent back up to
	 *   NetSuite. The request-scoped global is the right test, not the transient:
	 *   it is set only in the request actually running the import, so a genuine
	 *   registration that merely overlaps an import is still queued (and the
	 *   worker's own guard postpones it correctly).
	 *
	 * @since 2.6.2 Fires for every registration, not only admin-created users.
	 *
	 * @param int $customer_id WordPress user ID.
	 * @return void
	 */
	public function on_admin_user_register( $customer_id ) {
		if ( $this->should_defer_customer_sync_during_checkout() ) {
			return;
		}

		if ( ! empty( $GLOBALS['tmwni_customer_import_context'] ) ) {
			return;
		}

		$this->defer_customer_sync_to_shutdown( (int) $customer_id );
	}
	

	/**
	 * Run Action Scheduler work once its data store is ready.
	 *
	 * The loader is constructed on plugins_loaded, but Action Scheduler does not
	 * initialise its data store until init. Calling as_unschedule_all_actions()
	 * (or anything else that writes) before then makes Action Scheduler emit a
	 * _doing_it_wrong() notice — which is not merely cosmetic: with Query Monitor
	 * or a logging handler active, capturing that backtrace on every request cost
	 * one merchant roughly 3.5 seconds at checkout.
	 *
	 * So: run immediately when the store is already up (a later request, or a
	 * call from a runtime hook), and otherwise wait for it.
	 *
	 * @param callable $work Work that touches Action Scheduler.
	 * @return void
	 */
	protected function when_action_scheduler_ready( callable $work ) {
		if ( class_exists( 'TMWNI_Action_Scheduler', false )
			&& TMWNI_Action_Scheduler::is_action_scheduler_initialized() ) {
			$work();
			return;
		}

		// action_scheduler_init fires the moment the store is up. The init
		// fallback covers Action Scheduler versions that predate that hook;
		// whichever runs first wins, and the guard above makes the second a
		// no-op rather than duplicate work.
		$done = false;
		$run  = static function () use ( $work, &$done ) {
			if ( $done ) {
				return;
			}
			$done = true;
			$work();
		};

		add_action( 'action_scheduler_init', $run, 30 );
		add_action( 'init', $run, 101 );
	}

	/**
	 * Order sync hooks.
	 */
	private function register_order_hooks( array $options ) {

		if ( empty( $options['enableOrderSync'] ) || ! TMWNI_Settings::is_enabled( $options['enableOrderSync'] ) ) {
			return;
		}

		// Registered as a filter (it is one) and at the very end of the chain.
		// At the default priority our entry was lost on any site whose own
		// customisation rebuilds the actions array rather than appending to it —
		// a common pattern when a theme or plugin adds its own order emails. The
		// merchant then has no way to re-sync an order by hand, with nothing to
		// explain where the option went.
		add_filter( 'woocommerce_order_actions', [ $this, 'sync_to_netsuite_action' ], PHP_INT_MAX );
		add_action( 'woocommerce_order_action_sync_to_netsuite', [ $this, 'sync_to_netsuite' ] );

		$this->register_order_delete_hook( $options );
		$this->register_order_autosync_hook( $options );

		add_action( 'tm_ns_process_order_queue', [ $this, 'addNetsuiteOrder' ], 10, 1 );
	}

	/**
	 * Handle order delete (HPOS-safe)
	 */
	private function register_order_delete_hook( array $options ) {

		if ( empty( $options['syncDeletedOrders'] ) || ! TMWNI_Settings::is_enabled( $options['syncDeletedOrders'] ) ) {
			return;
		}

		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			add_action( 'woocommerce_trash_order', [ $this, 'deleteNetsuiteOrder' ] );
			// Trash was the only path handled, so deleting an order outright —
			// "Delete permanently", Empty Trash, or deleting one already in the
			// trash — left the NetSuite record behind with nothing logged.
			add_action( 'woocommerce_before_delete_order', [ $this, 'deleteNetsuiteOrder' ] );
		} else {
			add_action( 'wp_trash_post', [ $this, 'deleteNetsuiteOrder' ] );
			// before_delete_post still fires for orders on non-HPOS sites; the
			// shop_order guard inside deleteNetsuiteOrder() ignores everything else.
			add_action( 'before_delete_post', [ $this, 'deleteNetsuiteOrder' ] );
		}
	}

	/**
	 * Auto-sync orders based on status.
	 */
	private function register_order_autosync_hook( array $options ) {

		$status = $options['ns_order_autosync_status'] ?? 'processing';

		// Single hook only: pending = checkout; any other status = status transition (avoids double-queue).
		if ( 'pending' === $status ) {
			add_action( 'woocommerce_checkout_order_processed', [ $this, 'syncNetSuiteOrder' ], 10, 1 );
		} else {
			add_action( "woocommerce_order_status_{$status}", [ $this, 'syncNetSuiteOrder' ], 10, 1 );
		}

		if ( ! empty( $options['ns_auto_invoice_sync'] ) && ! empty( $options['ns_auto_invoice_status'] ) ) {
			add_action(
				"woocommerce_order_status_{$options['ns_auto_invoice_status']}",
				[ $this, 'syncSOInvoice' ]
			);
		}

		// "Also auto-sync on these status changes": re-send the order to NetSuite on the
		// selected WooCommerce status transitions (e.g. Processing -> Completed). A single
		// status-changed listener handles every configured transition; the handler matches
		// the exact from->to pair so unrelated transitions are ignored.
		if ( ! empty( $this->get_autosync_status_transitions() ) ) {
			add_action( 'woocommerce_order_status_changed', [ $this, 'maybe_resync_order_on_status_change' ], 20, 4 );
		}
	}

	/**
	 * Configured status-change transitions from the Order Settings tab.
	 *
	 * Stored as tokens like "on-hold_to_processing" / "processing_to_completed"
	 * (front <-> back are kept in this exact format; see AUTOSYNC_STATUS_CHANGE_OPTIONS
	 * in the React OrderSettings component). Accepts a legacy comma-separated string too.
	 *
	 * @return string[] Transition tokens.
	 */
	public function get_autosync_status_transitions() {
		global $TMWNI_OPTIONS;

		$options = is_array( $TMWNI_OPTIONS ) ? $TMWNI_OPTIONS : array();
		if ( empty( $options ) && function_exists( 'tmwni_options' ) ) {
			$options = tmwni_options();
		}

		$raw = $options['ns_autosync_on_order_status_changes'] ?? array();
		if ( is_string( $raw ) ) {
			$raw = array_map( 'trim', explode( ',', $raw ) );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$tokens = array();
		foreach ( $raw as $token ) {
			$token = sanitize_text_field( (string) $token );
			if ( '' !== $token ) {
				$tokens[] = $token;
			}
		}

		return array_values( array_unique( $tokens ) );
	}

	/**
	 * Re-send an order to NetSuite when its status transition matches a configured
	 * "Also auto-sync on these status changes" selection.
	 *
	 * WooCommerce passes statuses WITHOUT the wc- prefix, matching the token format
	 * used by the settings UI ("<from>_to_<to>"). The push is deferred to shutdown so
	 * the status change is fully committed first, and forced so addNetsuiteOrder()
	 * updates the existing NetSuite record (or creates it if it was never synced).
	 *
	 * @param int       $order_id    Order ID.
	 * @param string    $from_status Previous status slug (no wc- prefix).
	 * @param string    $to_status   New status slug (no wc- prefix).
	 * @param \WC_Order $order       Order object (unused; signature matches the hook).
	 * @return void
	 */
	public function maybe_resync_order_on_status_change( $order_id, $from_status, $to_status, $order = null ) {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return;
		}

		$transitions = $this->get_autosync_status_transitions();
		if ( empty( $transitions ) ) {
			return;
		}

		$token = sanitize_key( (string) $from_status ) . '_to_' . sanitize_key( (string) $to_status );
		if ( ! in_array( $token, $transitions, true ) ) {
			return;
		}

		if ( ! $this->is_order_eligible_for_netsuite_sync( $order_id ) ) {
			return;
		}

		// Only sync orders that have NOT already synced to NetSuite. If the order
		// already has a NetSuite internal ID, this transition is a no-op — we do
		// not want to update/re-send an order that is already in NetSuite.
		if ( $this->order_has_netsuite_id( $order_id ) ) {
			return;
		}

		/**
		 * Allow short-circuiting a transition-triggered sync.
		 *
		 * @param bool   $should_resync Whether to sync the order.
		 * @param int    $order_id      Order ID.
		 * @param string $token         Transition token (from_to_to).
		 */
		if ( ! apply_filters( 'tm_netsuite_order_resync_on_transition', true, $order_id, $token ) ) {
			return;
		}

		// Defer to shutdown (same pattern as syncNetSuiteOrder). Do NOT force, so the
		// queue's own already-synced guard still applies as a safety net.
		add_action(
			'shutdown',
			function () use ( $order_id ) {
				$this->push_orders_to_queue( $order_id, false );
			},
			5
		);
	}

	/**
	 * Fulfillment & tracking hooks.
	 */
	private function register_fulfillment_hooks( array $options ) {

		if (
			empty( $options['enableFulfilmentSync'] ) &&
			empty( $options['ns_order_tracking_email'] ) &&
			empty( $options['ns_order_auto_complete'] )
		) {
			// Disabled: tear down any previously scheduled tracking cron (WP-Cron and Action Scheduler).
			wp_clear_scheduled_hook( 'tm_ns_fetch_order_tracking_info' );
			if ( class_exists( 'TMWNI_Action_Scheduler', false ) ) {
				$this->when_action_scheduler_ready(
					static function () {
						TMWNI_Action_Scheduler::sync_recurring_operational_crons();
					}
				);
			}
			return;
		}

		$use_as_recurring = class_exists( 'TMWNI_Action_Scheduler', false ) && TMWNI_Action_Scheduler::uses_action_scheduler_for_catalog_cron();
		if ( $use_as_recurring ) {
			// Clear the old WP-Cron entry.
			wp_clear_scheduled_hook( 'tm_ns_fetch_order_tracking_info' );
			// Also clear any orphaned Action Scheduler entries for the old hook name.
			// When AS became available the plugin stopped registering a callback for this hook
			// (moved to tmwni_recurring_order_tracking) but old AS entries were never removed,
			// causing hourly "no callbacks registered" failures.
			$this->when_action_scheduler_ready(
				static function () {
					if ( function_exists( 'as_unschedule_all_actions' ) ) {
						as_unschedule_all_actions( 'tm_ns_fetch_order_tracking_info', array(), 'tmwni' );
						as_unschedule_all_actions( 'tm_ns_fetch_order_tracking_info', null, '' );
					}
					TMWNI_Action_Scheduler::sync_recurring_operational_crons();
				}
			);
		} else {
			if ( ! wp_next_scheduled( 'tm_ns_fetch_order_tracking_info' ) ) {
				wp_schedule_event( time(), 'hourly', 'tm_ns_fetch_order_tracking_info' );
			}
			add_action( 'tm_ns_fetch_order_tracking_info', [ $this, 'fetchOrderTrackingInfo' ] );
		}
		add_filter( 'woocommerce_email_classes', [ $this, 'ns_order_tracking_woocommerce_email' ] );

		// Display order tracking number in my account
		if ( ! empty( $options['enableDisplayOrderTrackingNumber'] ) && TMWNI_Settings::is_enabled( $options['enableDisplayOrderTrackingNumber'] ) ) {
			add_filter( 'woocommerce_my_account_my_orders_columns', [ $this, 'tm_ns_add_my_account_orders_column' ], 10, 1 );
			add_action( 'woocommerce_my_account_my_orders_column_tracking-number', [ $this, 'tm_ns_my_orders_tracking_number' ] );
		}
	}

	/**
	 * Refund hooks
	 */
	private function register_refund_hooks( array $options ) {


		if ( TMWNI_Settings::is_enabled( $options['refund_order_ns_to_woo'] ?? null ) ) {

			$use_as_recurring = class_exists( 'TMWNI_Action_Scheduler', false ) && TMWNI_Action_Scheduler::uses_action_scheduler_for_catalog_cron();
			if ( $use_as_recurring ) {
				wp_clear_scheduled_hook( 'tm_ns_fetch_refund_order' );
				$this->when_action_scheduler_ready(
					static function () {
						TMWNI_Action_Scheduler::sync_recurring_operational_crons();
					}
				);
			} else {
				if ( ! wp_next_scheduled( 'tm_ns_fetch_refund_order' ) ) {
					wp_schedule_event( time(), 'hourly', 'tm_ns_fetch_refund_order' );
				}
				add_action( 'tm_ns_fetch_refund_order', [ $this, 'fetchNSRefundOrder' ] );
			}
		} else {
			// Disabled: tear down any previously scheduled refund-fetch cron (WP-Cron and Action Scheduler).
			wp_clear_scheduled_hook( 'tm_ns_fetch_refund_order' );
			if ( class_exists( 'TMWNI_Action_Scheduler', false ) ) {
				$this->when_action_scheduler_ready(
					static function () {
						TMWNI_Action_Scheduler::sync_recurring_operational_crons();
					}
				);
			}
		}

		if ( ! empty( $options['refund_order_woo_to_ns'] ) && TMWNI_Settings::is_enabled( $options['refund_order_woo_to_ns'] ) ) {
			add_action( 'woocommerce_order_refunded', [ $this, 'create_netsuite_refund' ], 10, 2 );
			
		}

		// Legacy URL trigger — require admin + nonce (prevents unauthenticated NetSuite refund fetch).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- this only decides whether to enter the handler; the nonce is verified just below before anything runs.
		if ( isset( $_GET['refund_order'] ) && 1 === (int) $_GET['refund_order'] ) {
			if ( ! is_admin() || ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'You are not allowed to run refund fetch from this URL.', 'netsuite-integration-for-woocommerce' ), '', array( 'response' => 403 ) );
			}
			if ( empty( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'tmwni_refund_fetch' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'netsuite-integration-for-woocommerce' ), '', array( 'response' => 403 ) );
			}
			$this->fetchNSRefundOrder();
		}



		// Must not call wc_get_orders() here: loader runs on plugins_loaded; HPOS store is ready only after woocommerce_init.
		
	}

	public function server_not_configured_notice() {
		?>
		<div class="notice notice-warning is-dismissible">
			<p><strong>NetSuite Integration:</strong> NetSuite credentials are not configured.
			Go to <a href="<?php echo esc_url( admin_url( 'admin.php?page=tmwni&tab=general_settings' ) ); ?>">General Settings</a> to add them.</p>
		</div>
		<?php
	}

	public function profileUpdateNetSuiteUser( $customer_id ) {

		// Skip checkout profile updates.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only context detection (are we in WooCommerce's checkout AJAX flow?), not a state-changing action.
		if ( ! empty( $_GET['wc-ajax'] ) && 'checkout' === $_GET['wc-ajax'] ) {
			return false;
		}

		// The import writes users with wp_update_user(), so this hook fires for
		// customers being pulled DOWN from NetSuite; those must not be pushed
		// back up, and the request-scoped global identifies them exactly.
		if ( ! empty( $GLOBALS['tmwni_customer_import_context'] ) ) {
			return false;
		}

		// A merchant saving a profile in wp-admin while an import happens to be
		// running in some other request is a different case. The guard transient
		// lives for 300 seconds, so on a site importing every few minutes a real
		// profile save had a good chance of landing inside the window — and until
		// 2.6.2 it was dropped here with no log row and no retry, which is exactly
		// the "I updated the customer and nothing happened" report. Postpone it
		// instead, and say so in the Logs tab.
		//
		// @since 2.6.2
		if ( $this->is_customer_import_context_active() ) {
			$this->requeue_customer_after_import( (int) $customer_id );
			return false;
		}

		// Deliberately no is_customer_sync_running() check here — that guard's
		// job is de-duplicating the deferred push_customers_to_queue() calls
		// against EACH OTHER (both woocommerce_created_customer and this hook
		// fire during customer creation, each deferring to shutdown). Checking
		// it here too was a bug: is_customer_sync_running() marks itself true
		// as a side effect of merely being called, so this premature check —
		// which runs synchronously, before shutdown — poisoned the flag before
		// either deferred call got a chance to run, silently dropping every
		// customer sync triggered by registration or profile updates.
		$this->defer_customer_sync_to_shutdown( (int) $customer_id );

		return false;
	}

	/**
	 * Store the NetSuite item internal IDs the connector resolved by SKU.
	 *
	 * REST mode used to read this link but never write it, so a product that had
	 * never been through Product Import was looked up in NetSuite on every single
	 * order — and its NetSuite ID never appeared in WooCommerce at all. SOAP mode
	 * has always saved the link (order.php::persist_order_item_search_meta); this
	 * brings REST to the same behaviour.
	 *
	 * @param array $resolved_items List of { product_id, variation_id, ns_item_id }.
	 * @return void
	 */
	protected function persist_resolved_item_ids( $resolved_items ) {
		if ( empty( $resolved_items ) || ! is_array( $resolved_items ) ) {
			return;
		}

		foreach ( $resolved_items as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$ns_item_id = isset( $entry['ns_item_id'] ) ? (int) $entry['ns_item_id'] : 0;
			if ( $ns_item_id <= 0 ) {
				continue;
			}

			// Variations own their own link, exactly as the SOAP path does.
			$post_id = ! empty( $entry['variation_id'] ) ? (int) $entry['variation_id'] : (int) ( $entry['product_id'] ?? 0 );
			if ( $post_id <= 0 ) {
				continue;
			}

			// Never overwrite a link that already exists — a merchant may have set
			// it deliberately, and the SKU match is only a best guess by comparison.
			$existing = (int) get_post_meta( $post_id, TMWNI_Settings::$ns_product_id, true );
			if ( $existing > 0 ) {
				continue;
			}

			update_post_meta( $post_id, TMWNI_Settings::$ns_product_id, $ns_item_id );
		}
	}

	/**
	 * Create the NetSuite invoice for an order that already has a sales order.
	 *
	 * Every exit that produces no invoice says why, under 'invoice-add', the
	 * same operation the request itself logs under. This method used to return
	 * silently from four places, and a caller that retries — the Order Rules
	 * add-on retries on a timer — then had nothing to report but the fact that
	 * it had given up. Ten orders on one store were retried to exhaustion over
	 * three days and the connector was never called once; nothing in the log
	 * said so, because no code that could say it ever ran.
	 *
	 * This hook fires only when "Auto-generate invoice" is on, and only on the
	 * one status transition configured for it, so a row here is one deliberate
	 * attempt rather than chatter on every order.
	 *
	 * Status '1' marks a deliberate skip — the order is out of scope, or
	 * something asked for it to be skipped. Status '0' marks an attempt that
	 * should have worked and could not.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return void
	 */
	public function syncSOInvoice( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return;
		}

		if ( ! $this->is_order_eligible_for_netsuite_sync( $order_id ) ) {
			TMWNI_Settings::write_log_to_db(
				'1',
				$order_id,
				'invoice-add',
				sprintf( 'No invoice was created for WooCommerce Order ID = %d: the order is not eligible for NetSuite sync.', $order_id )
			);
			return;
		}

		$status = apply_filters( 'tm_netsuite_order_autosync_invoice', true, $order_id );
		if ( true != $status ) {
			TMWNI_Settings::write_log_to_db(
				'1',
				$order_id,
				'invoice-add',
				sprintf( 'No invoice was created for WooCommerce Order ID = %d: the tm_netsuite_order_autosync_invoice filter stopped it.', $order_id )
			);
			return;
		}

		$order_internal_id   = tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_order_id, true );
		$invoice_internal_id = tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_invoice_id, true );

		// Already invoiced. Nothing went wrong and nothing is logged: this is
		// the ordinary result of the status being set again.
		if ( ! empty( $invoice_internal_id ) ) {
			return;
		}

		if ( empty( $order_internal_id ) ) {
			TMWNI_Settings::write_log_to_db(
				'0',
				$order_id,
				'invoice-add',
				sprintf( 'No invoice could be created for WooCommerce Order ID = %d: the order has no NetSuite sales order to invoice. Sync the order to NetSuite first.', $order_id )
			);
			return;
		}

		$this->init_clients();

		if ( TMWNI_Settings::is_soap_mode() ) {
			// init_clients() only ever sets up $this->api_client in REST mode —
			// it's null here, so this whole feature fatal-errored on every SOAP
			// site. A SOAP invoice-creation method already exists on
			// OrderClient; it just wasn't wired up to this trigger.
			$customer_internal_id = tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_customer_id, true );
			if ( empty( $customer_internal_id ) ) {
				$customer_internal_id = tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_guest_customer_id, true );
			}
			if ( empty( $customer_internal_id ) ) {
				TMWNI_Settings::write_log_to_db(
					'0',
					$order_id,
					'invoice-add',
					sprintf( 'No invoice could be created for WooCommerce Order ID = %d: the order has no NetSuite customer, and a SOAP invoice cannot be raised without one.', $order_id )
				);
				return;
			}
			// createSOInvoice() persists ns_invoice_id itself on success.
			$this->netsuiteOrderClient->createSOInvoice( $order_id, $customer_internal_id, $order_internal_id );
			return;
		}

		$this->api_client->set_log_context( 'invoice-add', $order_id );
		$result = $this->api_client->post( '/api/orders/' . rawurlencode( $order_internal_id ) . '/invoice', [
			'order_id'    => $order_id,
			'ns_order_id' => $order_internal_id,
		] );

		if ( ! empty( $result['ns_invoice_id'] ) ) {
			tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_invoice_id, $result['ns_invoice_id'] );
			TMWNI_Settings::write_log_to_db(
				'1',
				$order_id,
				'invoice-add',
				sprintf( "'Invoice Add' operation successful for WooCommerce Order ID = %d. NetSuite Invoice Internal ID: %d.", $order_id, $result['ns_invoice_id'] )
			);
		} else {
			TMWNI_Settings::write_log_to_db(
				'0',
				$order_id,
				'invoice-add',
				sprintf( "'Invoice Add' operation failed for WooCommerce Order ID = %d. Error: %s", $order_id, $this->api_client->last_error ? $this->api_client->last_error : 'Unknown error.' )
			);
		}
	}

	public function syncNetSuiteOrder( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id || $this->order_has_netsuite_id( $order_id ) ) {
			return;
		}

		if ( ! $this->is_order_eligible_for_netsuite_sync( $order_id ) ) {
			return;
		}

		$status = true;
		/** 
			*Order Add status hook.
		
			* @since 1.0.0
 
			**/
			$status = apply_filters('tm_netsuite_order_autosync_status', $status, $order_id);
		if ( true != $status ) {
			return;
		}

		add_action(
			'shutdown',
			function () use ( $order_id ) {
				$this->push_orders_to_queue( $order_id );
			},
			5
		);
	}

	/**
	 * Transient key marking "a sync is already queued and still pending for this
	 * customer". Cleared by addUpdateNetsuiteCustomer() the moment that queued
	 * sync actually starts running — see the note there.
	 *
	 * @param int $customer_id WordPress user ID.
	 * @return string
	 */
	private function customer_queued_transient_key( $customer_id ) {
		return 'tmwni_customer_queued_' . (int) $customer_id;
	}

	/**
	 * Queue customer sync for background/AS processing (non-blocking).
	 *
	 * @param int $customer_id WordPress user ID.
	 * @param int $order_id    Optional order ID for order-scoped sync.
	 * @return bool
	 */
	public function push_customers_to_queue( $customer_id, $order_id = 0 ) {
		$customer_id = absint( $customer_id );
		$order_id    = absint( $order_id );
		if ( ! $customer_id ) {
			return false;
		}

		if ( $this->is_customer_sync_running( $customer_id ) ) {
			return false;
		}

		// Dedupe only against a sync that is queued but hasn't run yet — both
		// woocommerce_created_customer and profile_update fire during
		// registration, each deferring to shutdown, and a pending job re-reads
		// the user when it runs so a second push would add nothing.
		//
		// This marker is cleared as soon as that queued sync starts (see
		// addUpdateNetsuiteCustomer()); the TTL is only a stale-guard for the
		// case where the job never runs at all. It used to be 15 minutes with
		// no clear at all, which meant every profile update within 15 minutes
		// of the previous sync was silently dropped here and never reached
		// NetSuite — customers created fine, then never updated.
		$transient_key = $this->customer_queued_transient_key( $customer_id );
		if ( get_transient( $transient_key ) ) {
			return false;
		}

		set_transient( $transient_key, 1, 2 * MINUTE_IN_SECONDS );

		$this->init_background_queue_handlers();

		if ( class_exists( 'TMWNI_Action_Scheduler' ) && TMWNI_Action_Scheduler::is_available() ) {
			$args = array(
				'customer_id' => $customer_id,
				'order_id'    => $order_id,
				'attempt'     => 0,
			);
			if ( ! as_next_scheduled_action( TMWNI_Action_Scheduler::HOOK_PROCESS_SINGLE_CUSTOMER, array( $args ), TMWNI_Action_Scheduler::GROUP ) ) {
				as_schedule_single_action( time(), TMWNI_Action_Scheduler::HOOK_PROCESS_SINGLE_CUSTOMER, array( $args ), TMWNI_Action_Scheduler::GROUP, true );
			}
		} elseif ( ! empty( $this->add_netsuite_customer ) ) {
			$this->add_netsuite_customer->push_to_queue( $customer_id );
			$this->add_netsuite_customer->save()->dispatch();
		} else {
			add_action(
				'shutdown',
				function () use ( $customer_id, $order_id ) {
					$this->addUpdateNetsuiteCustomer( $customer_id, $order_id );
				},
				20
			);
		}

		return false;
	}

	/**
	 * Defer customer queue push until after the current HTTP response.
	 *
	 * @param int $customer_id WordPress user ID.
	 * @param int $order_id    Optional order ID.
	 * @return void
	 */
	private function defer_customer_sync_to_shutdown( $customer_id, $order_id = 0 ) {
		$customer_id = absint( $customer_id );
		$order_id    = absint( $order_id );
		if ( ! $customer_id ) {
			return;
		}

		add_action(
			'shutdown',
			function () use ( $customer_id, $order_id ) {
				$this->push_customers_to_queue( $customer_id, $order_id );
			},
			5
		);
	}

	/**
	 * Resolve the customer deposit for a REST-mode order payload.
	 *
	 * SOAP mode has fired tm_ns_customer_deposit_sync_status_check and
	 * tm_customer_deposit_data since 1.0.0, inside
	 * OrderClient::createCustomerDeposite(). REST mode had no equivalent: the
	 * connector created the deposit from a single on/off setting, so an add-on
	 * that skipped deposits for pay-on-account orders, or wrote a gateway
	 * reference into the memo, silently stopped doing either the moment a site
	 * moved to the connector.
	 *
	 * The skip filter keeps its name and its four arguments, so an add-on that
	 * reaches the order through $order_data['order_id'] — the only key the SOAP
	 * array and the REST payload are guaranteed to share — needs no change.
	 * Two argument values are unavoidably weaker here than under SOAP:
	 *
	 * - $order_internal_id is 0 while an order is being created, because the
	 *   connector assigns it. It is real on a re-sync of an order that already
	 *   has a NetSuite ID.
	 * - $customer_internal_id is only what WordPress already knows (user meta,
	 *   guest-order meta, or the local e-mail match). It is 0 for a customer
	 *   the connector is about to create.
	 *
	 * The deposit record itself is filtered by tm_customer_deposit_data, which
	 * runs through a shim object, so an add-on written for SOAP keeps working
	 * here without a second branch -- see apply_legacy_deposit_data_filter().
	 *
	 * The result travels as payload['deposit']. A connector that predates that
	 * key ignores it and falls back to the enableCustomerDeposit setting, so an
	 * older server still creates the plain deposit it always did. That is why a
	 * skip decision also clears the setting for this one order rather than
	 * relying on the new key alone.
	 *
	 * @param array    $payload        Order payload, after tm_netsuite_order_data.
	 * @param WC_Order $order          The order being synced.
	 * @param int      $existing_ns_id NetSuite transaction ID, 0 when creating.
	 * @return array The payload, with a 'deposit' block when one applies.
	 */
	private function apply_customer_deposit_filters( array $payload, WC_Order $order, int $existing_ns_id ): array {
		$options = isset( $payload['meta']['woo_options'] ) && is_array( $payload['meta']['woo_options'] )
			? $payload['meta']['woo_options']
			: array();

		// A deposit is a Sales Order concept; a Cash Sale is already paid.
		if ( 'salesorder' !== ( $options['ns_order_record_type'] ?? '' ) ) {
			return $payload;
		}

		if ( ! $this->is_setting_on( $options['enableCustomerDeposit'] ?? '' ) ) {
			return $payload;
		}

		$order_id             = $order->get_id();
		$customer_internal_id = (int) ( $payload['ns_customer_id'] ?? 0 );
		if ( ! $customer_internal_id ) {
			$customer_internal_id = (int) ( $payload['ns_guest_customer_id'] ?? 0 );
		}

		/** This filter is documented in inc/order.php */
		$deposit_sync = apply_filters(
			'tm_ns_customer_deposit_sync_status_check',
			true,
			$payload,
			$customer_internal_id,
			$existing_ns_id
		);

		if ( true !== $deposit_sync ) {
			$payload['deposit'] = array( 'enabled' => false );

			$payload['meta']['woo_options']['enableCustomerDeposit'] = '';

			TMWNI_Settings::write_log_to_db(
				'1',
				$order_id,
				'deposit-skip',
				sprintf(
					'Customer deposit skipped for WooCommerce Order ID = %d by tm_ns_customer_deposit_sync_status_check.',
					$order_id
				)
			);

			return $payload;
		}

		$deposit = array(
			'enabled' => true,
			'payment' => (float) $order->get_total(),
		);

		$payload['deposit'] = $this->apply_legacy_deposit_data_filter( $deposit, $payload, $customer_internal_id, $existing_ns_id );

		return $payload;
	}

	/**
	 * Whether a saved on/off setting is on, matching the connector's own test.
	 *
	 * @param mixed $value Saved setting value.
	 * @return bool
	 */
	private function is_setting_on( $value ): bool {
		return in_array( $value, array( true, 1, '1', 'on', 'yes' ), true );
	}

	/**
	 * Run an add-on's SOAP-era tm_customer_deposit_data callback in REST mode.
	 *
	 * That filter passes a NS_Toolkit CustomerDeposit and add-ons modify it by
	 * assigning properties — `$deposit->memo = ...`. REST mode has no toolkit,
	 * and the connector wants a plain array, so the two cannot share a filter
	 * directly: handing an array to that callback throws the moment it assigns.
	 *
	 * Rather than make every add-on carry two branches, the array is presented
	 * as an object with the same property names, the filter runs against that,
	 * and the result is mapped back. Plain assignment — which is what memo and
	 * custom-field callbacks do — therefore works in both modes from one copy
	 * of the code.
	 *
	 * What does not carry over is `new RecordRef()`: those classes exist only
	 * in SOAP mode. A callback that constructs one throws, which is why this is
	 * wrapped — an add-on written for the other transport must not be able to
	 * fail an order sync. The throw is logged against the order so it is not
	 * silent, and the unfiltered deposit is used. `account` accepts either a
	 * bare internal ID or an object carrying ->internalId.
	 *
	 * @param array $deposit              Deposit instructions so far.
	 * @param array $payload              The full order payload.
	 * @param int   $customer_internal_id Known NetSuite customer ID, 0 if unknown.
	 * @param int   $existing_ns_id       NetSuite transaction ID, 0 when creating.
	 * @return array The deposit instructions, with the filter's changes applied.
	 */
	private function apply_legacy_deposit_data_filter( array $deposit, array $payload, int $customer_internal_id, int $existing_ns_id ): array {
		if ( ! has_filter( 'tm_customer_deposit_data' ) ) {
			return $deposit;
		}

		$order_id = (int) ( $payload['order_id'] ?? 0 );

		$shim                         = new stdClass();
		$shim->customer               = new stdClass();
		$shim->customer->internalId   = $customer_internal_id ? $customer_internal_id : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- NetSuite's own field name, as the SOAP object has it.
		$shim->salesOrder             = new stdClass(); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- NetSuite's own field name.
		$shim->salesOrder->internalId = $existing_ns_id ? $existing_ns_id : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- NetSuite's own field name.
		$shim->payment                = $deposit['payment'] ?? 0;
		$shim->memo                   = (string) ( $deposit['memo'] ?? '' );

		try {
			$filtered = apply_filters( 'tm_customer_deposit_data', $shim, $payload, $customer_internal_id, $existing_ns_id );
		} catch ( \Throwable $e ) {
			TMWNI_Settings::write_log_to_db(
				'0',
				$order_id,
				'deposit-add',
				sprintf(
					'A tm_customer_deposit_data callback failed in REST mode for WooCommerce Order ID = %d, so the deposit was sent unmodified. Callbacks that build NS_Toolkit objects (new RecordRef) only work in SOAP mode; set the value on the shim object directly instead. Error: %s',
					$order_id,
					$e->getMessage()
				)
			);

			return $deposit;
		}

		if ( ! is_object( $filtered ) ) {
			return $deposit;
		}

		// Set by the connector from the order it just created, so whatever the
		// callback put here cannot be honoured and must not reach the payload.
		$connector_owned = array( 'customer', 'salesOrder' );

		foreach ( get_object_vars( $filtered ) as $property => $value ) {
			if ( in_array( $property, $connector_owned, true ) || null === $value ) {
				continue;
			}

			if ( 'payment' === $property ) {
				$deposit['payment'] = (float) $value;
				continue;
			}

			if ( 'memo' === $property ) {
				$memo = trim( (string) $value );
				if ( '' !== $memo ) {
					$deposit['memo'] = $memo;
				}
				continue;
			}

			// account may arrive as an internal ID or as a RecordRef-shaped object.
			if ( 'account' === $property ) {
				$account_id = is_object( $value ) ? ( $value->internalId ?? 0 ) : $value; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- NetSuite's own field name.
				if ( (int) $account_id > 0 ) {
					$deposit['account_id'] = (int) $account_id;
				}
				continue;
			}

			if ( 'undepFunds' === $property ) {
				$deposit['undeposited'] = (bool) $value;
				continue;
			}

			// Anything else the callback set — a custbody_* field, typically.
			if ( is_scalar( $value ) ) {
				$deposit['ns_fields'][ $property ] = $value;
			}
		}

		return $deposit;
	}

	/**
	 * Sync an order to NetSuite (REST connector or SOAP toolkit, by mode).
	 *
	 * @param int $order_id Order ID.
	 */
	public function addNetsuiteOrder( $order_id ) {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return 0;
		}

		if ( TMWNI_Settings::is_soap_mode() ) {
			return $this->addNetsuiteOrder_soap( $order_id );
		}

		$this->init_clients();
		global $TMWNI_OPTIONS;

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			$this->release_order_sync_queue_lock( $order_id );
			return 0;
		}

		if ( ! $this->is_order_eligible_for_netsuite_sync( $order ) ) {
			$this->release_order_sync_queue_lock( $order_id );
			return 0;
		}

		if ( $this->is_order_sync_in_progress( $order_id ) ) {
			return 0;
		}

		$this->set_order_sync_in_progress( $order_id, true );
		$order_netsuite_internal_id = 0;
		$existing_ns_id             = $this->getOrderInternalIdFromDB( $order_id );

		try {
			$payload = TMWNI_API_Client::build_order_payload( $order, ! empty( $existing_ns_id ) );

			/**
			 * Order data hook — allows third-party plugins to modify the payload.
			 *
			 * @since 2.1.0
			 */
			$payload = apply_filters( 'tm_netsuite_order_data', $payload, $order_id );

			$payload = $this->apply_customer_deposit_filters( $payload, $order, (int) $existing_ns_id );

			// Pre-send hooks, kept at parity with OrderClient::addOrder() and
			// updateOrder(). $customer_internal_id is only what WordPress already
			// knows: in REST mode the connector resolves or creates the customer
			// as part of the same call, so it is 0 for a buyer NetSuite has not
			// seen yet.
			$known_customer_id = (int) ( $payload['ns_customer_id'] ?? 0 );

			if ( empty( $existing_ns_id ) ) {
				/** This action is documented in inc/order.php */
				do_action( 'before_add_netsuite_order', $payload, $known_customer_id );

				/** This filter is documented in inc/order.php */
				$order_sync_status = apply_filters( 'tm_netsuite_order_sync_status', true, $payload );
			} else {
				/** This action is documented in inc/order.php */
				do_action( 'before_update_netsuite_order', $payload, $known_customer_id, (int) $existing_ns_id );

				/** This filter is documented in inc/order.php */
				$order_sync_status = apply_filters( 'tm_netsuite_order_update_status', true, $payload, true );
			}

			// Falsy rather than strictly false: the SOAP path tests
			// `false != $status`, which also stops on 0 and '', so a callback
			// returning either behaves the same way in both modes.
			if ( ! $order_sync_status ) {
				TMWNI_Settings::write_log_to_db(
					'1',
					$order_id,
					empty( $existing_ns_id ) ? 'order-add' : 'order-update',
					sprintf(
						'Order sync skipped for WooCommerce Order ID = %d by %s.',
						$order_id,
						empty( $existing_ns_id ) ? 'tm_netsuite_order_sync_status' : 'tm_netsuite_order_update_status'
					)
				);

				return 0;
			}

			$order_operation = empty( $existing_ns_id ) ? 'order-add' : 'order-update';
			$operation_label = 'order-add' === $order_operation ? 'Order Add' : 'Order Update';

			$this->api_client->set_log_context( $order_operation, $order_id );

			if ( empty( $existing_ns_id ) ) {
				$result = $this->api_client->post( '/api/orders', $payload, TMWNI_API_Client::ORDER_TIMEOUT );
			} else {
				$result = $this->api_client->patch( '/api/orders/' . rawurlencode( $existing_ns_id ), $payload, TMWNI_API_Client::ORDER_TIMEOUT );
			}

			if ( ! empty( $result['ns_internal_id'] ) ) {
				$order_netsuite_internal_id = $result['ns_internal_id'];
				$this->updateOrderInternalIdDB( $order_id, $order_netsuite_internal_id );

				// Some order lines had no matching NetSuite item and were left off the
				// order. The sync succeeded, so this must not be logged as a failure —
				// but the NetSuite total will not match WooCommerce, so it has to be
				// recorded against the order rather than passing silently.
				// Items the connector had to find by SKU because no NetSuite link was
				// stored on the product. Save the link now so every later order —
				// and refunds, and the REST payload — resolves it locally instead
				// of searching NetSuite again. This is how a product created by
				// hand in NetSuite, never imported, gets linked.
				$this->persist_resolved_item_ids( $result['resolved_items'] ?? array() );

				$skipped_lines = isset( $result['skipped_lines'] ) && is_array( $result['skipped_lines'] )
					? array_filter( array_map( 'strval', $result['skipped_lines'] ) )
					: array();

				if ( ! empty( $skipped_lines ) ) {
					TMWNI_Settings::write_log_to_db(
						'0',
						$order_id,
						$order_operation,
						sprintf(
							'WooCommerce Order ID = %d synced, but %d line item(s) were skipped because they have no matching NetSuite item: %s. The NetSuite order total will not match the WooCommerce order total until these products are linked and the order is re-synced.',
							$order_id,
							count( $skipped_lines ),
							implode( ', ', $skipped_lines )
						)
					);
				}

				// Log how the NetSuite customer was resolved (mirrors legacy log entries).
				$matched_by       = (string) ( $result['customer_matched_by'] ?? '' );
				$ns_customer_id   = (int) ( $result['ns_customer_id'] ?? 0 );
				$customer_updated = ! empty( $result['customer_updated'] );
				$ns_contact_id    = (int) ( $result['ns_contact_id'] ?? 0 );

				if ( 'email' === $matched_by || 'company' === $matched_by ) {
					TMWNI_Settings::write_log_to_db(
						'1',
						$order_id,
						'customer-search',
						sprintf( "'Customer Search' operation successful (matched by %s) for WooCommerce Order ID = %d. NetSuite Customer Internal ID: %d.", $matched_by, $order_id, $ns_customer_id )
					);
				} elseif ( 'created' === $matched_by ) {
					TMWNI_Settings::write_log_to_db(
						'1',
						$order_id,
						'customer-add',
						sprintf( "'Customer Add' operation successful for WooCommerce Order ID = %d. NetSuite Customer Internal ID: %d.", $order_id, $ns_customer_id )
					);
				}

				// Separate payload files for the customer operation inside this order sync,
				// so the customer-add / customer-update log rows get their own downloads.
				if ( ! empty( $result['ns_customer_request'] ) ) {
					$this->api_client->write_snapshot_files(
						'created' === $matched_by ? 'customer-add' : 'customer-update',
						$order_id,
						[
							'timestamp'        => gmdate( 'c' ),
							'netsuite_request' => $result['ns_customer_request'],
						],
						[
							'timestamp'         => gmdate( 'c' ),
							'netsuite_response' => [ 'record_type' => 'customer', 'ns_internal_id' => $ns_customer_id ],
						]
					);
				}

				// Existing customer refreshed with the order's data ("Create + update" mode).
				if ( $customer_updated ) {
					TMWNI_Settings::write_log_to_db(
						'1',
						$order_id,
						'customer-update',
						sprintf( "'Customer Update' operation successful for WooCommerce Order ID = %d. NetSuite Customer Internal ID: %d.", $order_id, $ns_customer_id )
					);
				}

				// Contact record created under a company customer (log only genuine creates).
				if ( $ns_contact_id && ! empty( $result['contact_created'] ) ) {
					TMWNI_Settings::write_log_to_db(
						'1',
						$order_id,
						'contact-add',
						sprintf( "'Contact Add' operation successful for WooCommerce Order ID = %d. NetSuite Contact Internal ID: %d.", $order_id, $ns_contact_id )
					);
				}

				// Persist the contact ID so future syncs reuse it without a lookup.
				if ( $ns_contact_id ) {
					$user_id = $order->get_user_id();
					if ( $user_id ) {
						update_user_meta( $user_id, TMWNI_Settings::$ns_contact_id, $ns_contact_id );
					} else {
						tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_contact_id, $ns_contact_id );
					}
				}

				// Persist the NetSuite record type so trash/void can target it later.
				if ( ! empty( $result['ns_record_type'] ) ) {
					tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_rec_type_order, 'cashSale' === $result['ns_record_type'] ? 'cashsale.nl' : 'salesorder' );
				}

				// Customer deposit created alongside the sales order.
				if ( ! empty( $result['ns_deposit_id'] ) ) {
					tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_customer_deposit_id, (int) $result['ns_deposit_id'] );

					TMWNI_Settings::write_log_to_db(
						'1',
						$order_id,
						'deposit-add',
						sprintf( "'Customer Deposit' created for WooCommerce Order ID = %d. NetSuite Deposit Internal ID: %d.", $order_id, (int) $result['ns_deposit_id'] )
					);
				} elseif ( ! empty( $result['deposit_error'] ) ) {
					// The connector logged this on its own side and returned the
					// order as a success, so for two months a deposit that
					// NetSuite refused -- a role without the
					// 'Transactions -> Customer Deposit' permission being the
					// common cause -- was invisible to the merchant. Record it
					// against the order instead.
					TMWNI_Settings::write_log_to_db(
						'0',
						$order_id,
						'deposit-add',
						sprintf(
							"'Customer Deposit' failed for WooCommerce Order ID = %d. The sales order synced. NetSuite said: %s",
							$order_id,
							(string) $result['deposit_error']
						)
					);
				}

				TMWNI_Settings::write_log_to_db(
					'1',
					$order_id,
					$order_operation,
					sprintf( "'%s' operation successful for WooCommerce Order ID = %d. NetSuite Internal ID: %d.", $operation_label, $order_id, (int) $order_netsuite_internal_id )
				);

				/**
				 * An order reached NetSuite and its internal ID is known.
				 *
				 * The SOAP path has fired tm_netsuite_after_order_add /
				 * _update for years; REST mode had no equivalent, so an add-on
				 * that needs to act on the new NetSuite record — to reconcile a
				 * payment against it, say — had nothing to hook. This is that
				 * hook, and it carries what such work actually needs: which
				 * WooCommerce order, which NetSuite record, of what type, and
				 * the connector's full response.
				 *
				 * @param int    $order_id    WooCommerce order ID.
				 * @param int    $ns_id       NetSuite transaction internal ID.
				 * @param string $record_type 'salesOrder', 'invoice' or 'cashSale'.
				 * @param array  $result      Decoded connector response.
				 * @param bool   $is_update   False when the record was just created.
				 */
				do_action(
					'tmwni_after_order_sync',
					(int) $order_id,
					(int) $order_netsuite_internal_id,
					(string) ( $result['ns_record_type'] ?? 'salesOrder' ),
					is_array( $result ) ? $result : array(),
					! empty( $existing_ns_id )
				);

				// Kept at parity with the SOAP path. The fourth argument of
				// tm_netsuite_after_order_update is the saved SOAP record, which
				// has no REST equivalent, so the connector's decoded response
				// takes its place.
				if ( empty( $existing_ns_id ) ) {
					/** This action is documented in inc/order.php */
					do_action( 'tm_netsuite_after_order_add', $payload, $known_customer_id, (int) $order_netsuite_internal_id );
				} else {
					/** This action is documented in inc/order.php */
					do_action( 'tm_netsuite_after_order_update', $payload, $known_customer_id, (int) $order_netsuite_internal_id, is_array( $result ) ? $result : array() );
				}

				// Feed the Dashboard's Recent Activity list and Orders synced / Failed KPI tiles.
				( new CommonIntegrationFunctions() )->netsuiteAutoSyncOrderStatus(
					1,
					$order_id,
					$order_operation,
					'',
					'Success',
					(int) $order_netsuite_internal_id
				);

				// Store returned customer IDs so future syncs skip the lookup.
				if ( ! empty( $result['ns_customer_id'] ) ) {
					$user_id = $order->get_user_id();
					if ( $user_id ) {
						update_user_meta( $user_id, TMWNI_Settings::$ns_customer_id, $result['ns_customer_id'] );
					} else {
						tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_guest_customer_id, $result['ns_customer_id'] );
					}
				}
			} else {
				$error_message = $this->api_client->last_error ? $this->api_client->last_error : 'Unknown error — check the Node connector logs.';

				// Capture the failure's context NOW, before anything else uses the
				// API client.
				//
				// request() clears last_error_stage and last_error_customer at the
				// top of every call, and the externalId recovery lookup below is
				// itself a call. So by the time the stage was read further down it
				// was always empty, and a customer-stage failure — "this entity
				// already exists", say — was reported to the merchant as an order
				// failure, with the real cause nowhere in the log. That is exactly
				// how long a support thread gets spent looking at the wrong record.
				$failed_stage    = (string) $this->api_client->last_error_stage;
				$failed_customer = $this->api_client->last_error_customer;
				$failed_details  = $this->api_client->last_error_details;

				// The request failed, but that does not mean NetSuite failed.
				//
				// When WordPress gives up waiting (cURL 28, or any transport-level
				// error), the connector often carried on and NetSuite committed the
				// order — the reply simply arrived after nobody was listening. The
				// merchant then sees "Order Add failed" for an order that is sitting
				// in NetSuite, goes looking for a problem that does not exist, and
				// risks creating a duplicate by hand.
				//
				// Orders carry a deterministic externalId (WC-{order_id}), so ask
				// NetSuite directly before calling it a failure.
				$recovered_ns_id = null;
				if ( empty( $existing_ns_id ) ) {
					global $TMWNI_OPTIONS;
					$recovered_ns_id = $this->api_client->find_order_by_external_id(
						$order_id,
						(string) ( $TMWNI_OPTIONS['ns_order_record_type'] ?? 'salesorder' )
					);
				}

				if ( $recovered_ns_id ) {
					$order_netsuite_internal_id = $recovered_ns_id;
					$this->updateOrderInternalIdDB( $order_id, $recovered_ns_id );

					TMWNI_Settings::write_log_to_db(
						'1',
						$order_id,
						$order_operation,
						sprintf(
							"'%s' operation succeeded for WooCommerce Order ID = %d. NetSuite Internal ID: %d. The connection dropped before NetSuite's reply arrived (%s), so the order was confirmed by looking it up afterwards — no action needed.",
							$operation_label,
							$order_id,
							$recovered_ns_id,
							$error_message
						)
					);

					( new CommonIntegrationFunctions() )->netsuiteAutoSyncOrderStatus(
						$recovered_ns_id,
						$order_id,
						$order_operation,
						'Success',
						'Success',
						1
					);

					// The enclosing finally{} releases the in-progress marker and the
					// queue lock, so returning here is safe without doing it twice.
					return $recovered_ns_id;
				}

				// When the customer step failed, log it under customer-add so the
				// Logs tab shows the real cause, then record the order as blocked by it.
				if ( 'customer' === $failed_stage ) {
					// Which NetSuite call failed and how the customer was searched for,
					// when the connector reports it — so the row says more than "customer".
					$customer_details = TMWNI_API_Client::describe_error_details( $failed_details );
					TMWNI_Settings::write_log_to_db(
						'0',
						$order_id,
						'customer-add',
						trim( sprintf( "'Customer Add' operation failed during order sync for WooCommerce Order ID = %d. Error Message: %s %s", $order_id, $error_message, $customer_details ) )
					);

					// Give the customer-add row its own download: the record the
					// connector sent to NetSuite and NetSuite's answer. The order-add
					// files only hold the order request WordPress made.
					if ( is_array( $failed_details ) ) {
						$this->api_client->write_snapshot_files(
							'customer-add',
							$order_id,
							[
								'timestamp'        => gmdate( 'c' ),
								'netsuite_call'    => $failed_details['ns_call'] ?? null,
								'netsuite_request' => $failed_details['ns_request'] ?? null,
								'customer_steps'   => $failed_details['customer_steps'] ?? null,
							],
							[
								'timestamp'           => gmdate( 'c' ),
								'http_status'         => $failed_details['ns_status'] ?? null,
								'netsuite_error_code' => $failed_details['ns_error_code'] ?? null,
								'error'               => $error_message,
							]
						);
					}
					TMWNI_Settings::write_log_to_db(
						'0',
						$order_id,
						$order_operation,
						sprintf( "'%s' operation skipped for WooCommerce Order ID = %d — the customer could not be created/found in NetSuite (see customer-add log above).", $operation_label, $order_id )
					);
				} elseif ( 'order' === $failed_stage && is_array( $failed_customer ) ) {
					// The customer WAS successfully resolved/created/updated in NetSuite —
					// only the order record itself failed afterward. Log the real customer
					// outcome (it happened) separately from the order failure below, or a
					// genuine NetSuite customer mutation would go completely unlogged.
					$cust_info      = $failed_customer;
					$cust_matched   = (string) ( $cust_info['customer_matched_by'] ?? '' );
					$cust_ns_id     = (int) ( $cust_info['ns_customer_id'] ?? 0 );
					$cust_updated   = ! empty( $cust_info['customer_updated'] );
					$cust_contact   = (int) ( $cust_info['ns_contact_id'] ?? 0 );
					$cust_contact_c = ! empty( $cust_info['contact_created'] );

					if ( 'email' === $cust_matched || 'company' === $cust_matched ) {
						TMWNI_Settings::write_log_to_db(
							'1',
							$order_id,
							'customer-search',
							sprintf( "'Customer Search' operation successful (matched by %s) for WooCommerce Order ID = %d. NetSuite Customer Internal ID: %d.", $cust_matched, $order_id, $cust_ns_id )
						);
					} elseif ( 'created' === $cust_matched ) {
						TMWNI_Settings::write_log_to_db(
							'1',
							$order_id,
							'customer-add',
							sprintf( "'Customer Add' operation successful for WooCommerce Order ID = %d. NetSuite Customer Internal ID: %d.", $order_id, $cust_ns_id )
						);
					}
					if ( $cust_updated ) {
						TMWNI_Settings::write_log_to_db(
							'1',
							$order_id,
							'customer-update',
							sprintf( "'Customer Update' operation successful for WooCommerce Order ID = %d. NetSuite Customer Internal ID: %d.", $order_id, $cust_ns_id )
						);
					}
					if ( $cust_contact && $cust_contact_c ) {
						TMWNI_Settings::write_log_to_db(
							'1',
							$order_id,
							'contact-add',
							sprintf( "'Contact Add' operation successful for WooCommerce Order ID = %d. NetSuite Contact Internal ID: %d.", $order_id, $cust_contact )
						);
					}

					// Persist the resolved customer/contact even though the order itself
					// failed — otherwise every retry re-searches from scratch (the
					// connector has no memory between requests), which can miss the
					// same customer on a later attempt and fall through to a create.
					$user_id = $order->get_user_id();
					if ( $cust_ns_id ) {
						if ( $user_id ) {
							update_user_meta( $user_id, TMWNI_Settings::$ns_customer_id, $cust_ns_id );
						} else {
							tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_guest_customer_id, $cust_ns_id );
						}
					}
					if ( $cust_contact ) {
						if ( $user_id ) {
							update_user_meta( $user_id, TMWNI_Settings::$ns_contact_id, $cust_contact );
						} else {
							tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_contact_id, $cust_contact );
						}
					}

					TMWNI_Settings::write_log_to_db(
						'0',
						$order_id,
						$order_operation,
						sprintf( "'%s' operation failed for WooCommerce Order ID = %d (customer synced fine, see log above). Error Message: %s", $operation_label, $order_id, $error_message )
					);
				} else {
					TMWNI_Settings::write_log_to_db(
						'0',
						$order_id,
						$order_operation,
						sprintf( "'%s' operation failed for WooCommerce Order ID = %d. Error Message: %s", $operation_label, $order_id, $error_message )
					);
				}

				/**
				 * This action is documented in inc/order.php
				 *
				 * The first argument is the SOAP add response there; here it is
				 * the connector's decoded response, or null when the request
				 * never got one (timeout, DNS, TLS).
				 */
				do_action( 'tm_woocommerce_netsuite_order_failed', is_array( $result ) ? $result : null, $payload, $order_id, $payload['items'] ?? array() );

				// Feed the Dashboard's Recent Activity list and Orders synced / Failed KPI tiles.
				( new CommonIntegrationFunctions() )->netsuiteAutoSyncOrderStatus(
					0,
					$order_id,
					$order_operation,
					$error_message,
					'Failed',
					0
				);

				// "Email admin on sync failure".
				global $TMWNI_OPTIONS;
				if ( ! empty( $TMWNI_OPTIONS['ns_order_send_email_to_admin_enable'] )
					&& TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['ns_order_send_email_to_admin_enable'] )
					&& ! empty( $TMWNI_OPTIONS['ns_order_admin_email'] ) ) {
					wp_mail(
						sanitize_email( $TMWNI_OPTIONS['ns_order_admin_email'] ),
						sprintf( 'Order %d failed to sync to NetSuite', $order_id ),
						sprintf( "WooCommerce order #%d failed to sync to NetSuite.\n\nReason: %s\n\nCheck the plugin Logs tab for details.", $order_id, $error_message ),
						[ 'Content-Type: text/plain; charset=UTF-8' ]
					);
				}
			}
		} catch ( Exception $e ) {
			$fallback_operation = isset( $order_operation ) ? $order_operation : 'order-add';
			TMWNI_Settings::write_log_to_db(
				'0',
				$order_id,
				$fallback_operation,
				sprintf( 'Order sync failed for WooCommerce Order ID = %d. Error Message: %s', $order_id, $e->getMessage() )
			);
			( new CommonIntegrationFunctions() )->netsuiteAutoSyncOrderStatus(
				0,
				$order_id,
				$fallback_operation,
				$e->getMessage(),
				'Failed',
				0
			);
			throw $e;
		} finally {
			$this->set_order_sync_in_progress( $order_id, false );
			$this->release_order_sync_queue_lock( $order_id );
		}

		return $order_netsuite_internal_id;
	}

	/**
	 * SOAP mode: sync an order to NetSuite via the legacy direct-to-NetSuite
	 * OrderClient (classic SOAP SuiteTalk). Restored verbatim from the
	 * pre-Node-connector implementation — OrderClient/CustomerClient log to
	 * wp_tm_woo_netsuite_logs and the dashboard status table internally
	 * (via CommonIntegrationFunctions::handleAPIAddResponse()), so no
	 * additional logging is needed here.
	 */
	private function addNetsuiteOrder_soap( $order_id ) {
		$this->init_clients();
		global $TMWNI_OPTIONS;
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			$this->release_order_sync_queue_lock( $order_id );
			return 0;
		}

		if ( ! $this->is_order_eligible_for_netsuite_sync( $order ) ) {
			$this->release_order_sync_queue_lock( $order_id );
			return 0;
		}

		$user_id = $order->get_user_id();

		$check_if_sent              = $this->getOrderInternalIdFromDB( $order_id );
		$order_netsuite_internal_id = 0;

		if ( empty( $check_if_sent ) ) {
			if ( $this->is_order_sync_in_progress( $order_id ) ) {
				return 0;
			}

			$this->set_order_sync_in_progress( $order_id, true );

			try {
				if ( 0 == $user_id ) {
					$customer_internal_id = $this->addUpdateNetsuiteGuestCustomer( $order );
					if ( ! empty( $customer_internal_id ) ) {
						tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_guest_customer_id, $customer_internal_id );
					}
				} else {
					$customer_internal_id = $this->addUpdateNetsuiteCustomer( $user_id, $order_id );
				}

				$customer_internal_id = apply_filters( 'tm_netsuite_order_customer_internal_id', $customer_internal_id, $order_id, $order, $user_id );

				$order_data = $this->getOrderData( $order_id, TMWNI_Settings::$ns_rec_type_order );
				$order_data = apply_filters( 'tm_netsuite_order_data', $order_data, $order_id );

				$this->netsuiteOrderClient->order_id = $order_id;

				if ( 0 != $customer_internal_id ) {
					tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_customer_id, $customer_internal_id );

					$order_netsuite_internal_id = $this->netsuiteOrderClient->addOrder( $order_data, $customer_internal_id );

					if ( ! empty( $order_netsuite_internal_id ) && 0 != $order_netsuite_internal_id ) {
						$this->updateOrderInternalIdDB( $order_id, $order_netsuite_internal_id );
					}
				}
			} finally {
				$this->set_order_sync_in_progress( $order_id, false );
				$this->release_order_sync_queue_lock( $order_id );
			}

			return $order_netsuite_internal_id;
		}

		if ( 0 == $user_id ) {
			$customer_internal_id = $this->addUpdateNetsuiteGuestCustomer( $order );
		} else {
			$customer_internal_id = $this->addUpdateNetsuiteCustomer( $user_id, $order_id );
		}

		$customer_internal_id = apply_filters( 'tm_netsuite_order_customer_internal_id', $customer_internal_id, $order_id, $order, $user_id );

		$order_data = $this->getOrderData( $order_id, TMWNI_Settings::$ns_rec_type_order );
		$order_data = apply_filters( 'tm_netsuite_order_data', $order_data, $order_id );

		$order_netsuite_internal_id = $this->netsuiteOrderClient->updateOrder( $order_data, $customer_internal_id, $check_if_sent );

		// Forced re-sends (status-change transitions) acquire the queue lock in
		// push_orders_to_queue(); release it here so a later transition can re-send.
		$this->release_order_sync_queue_lock( $order_id );

		return $order_netsuite_internal_id;
	}

	/**
	 * SOAP mode: sync a registered customer via the legacy TMWNI_Customer_Sync_Handler.
	 */
	private function addUpdateNetsuiteCustomer_soap( $customer_id, $order_id = 0 ) {
		if ( $this->is_customer_sync_running( $customer_id ) ) {
			return false;
		}

		$lock_key = 'tmwni_customer_sync_' . $customer_id;
		if ( get_transient( $lock_key ) ) {
			return false;
		}
		set_transient( $lock_key, 1, 30 );

		if ( $this->is_customer_import_context_active() ) {
			delete_transient( $lock_key );
			$this->clear_customer_sync_running( $customer_id );
			$this->requeue_customer_after_import( $customer_id, $order_id );
			return false;
		}

		try {
			$this->init_clients();
			return $this->customer_sync_handler->sync_customer( $customer_id, $order_id );
		} finally {
			delete_transient( $lock_key );
			$this->release_sync_lock( 'customer_' . $customer_id );
			$this->clear_customer_sync_running( $customer_id );
		}
	}

	/**
	 * SOAP mode: assemble the raw order data struct OrderClient expects
	 * (item lookups against NetSuite via OrderClient's own cache/search).
	 */
	public function getOrderData( $order_id, $rec_type ) {
		global $TMWNI_OPTIONS;
		$data             = array();
		$order            = new WC_Order( $order_id );
		$data['order_id'] = $order_id;
		$data['order']    = $order;
		$user_id          = $order->get_user_id();
		if ( ! $user_id ) {
			$data['customer_email'] = $order->get_billing_email();
		} else {
			$user_data              = get_userdata( $user_id );
			$data['customer_email'] = $user_data->data->user_email;
		}
		$data['order_status']   = $order->get_status();
		$data['order_currency'] = $order->get_currency();
		$data['total_shipping'] = $order->get_total_shipping();
		$data['total_tax']      = $order->get_total_tax();

		// The country stays as WooCommerce's ISO-2 code here. build_address() in
		// inc/order.php converts it, and converting here as well meant the second
		// conversion received "_unitedKingdom" instead of "GB", missed the
		// ISO-keyed map, and sent an empty country on every SOAP order — which
		// NetSuite then resolved to one fixed country for the whole account.
		//
		// Raw codes are also what every other consumer expects: the customer
		// handlers pass get_order_address()/get_user_address() output straight
		// into convert_country_code(), and the failure-notification table reads
		// this array to show the merchant an address they can recognise.
		$address_builder          = new TMWNI_Address_Builder();
		$data['billing_address']  = $address_builder->get_order_address( 'billing', $order );
		$data['shipping_address'] = $address_builder->get_order_address( 'shipping', $order );
		$order_payment_method_id       = $order->get_payment_method();
		$data['order_payment_method']  = $order_payment_method_id;
		$shipping_method               = array_values( $order->get_shipping_methods() );
		$data['order_shipping_method'] = $shipping_method;
		$order_items                   = array_values( $order->get_items() );
		$data['items']                 = $this->checkOrderItems( $order_items, $order_id, $rec_type );
		return $data;
	}

	/**
	 * SOAP mode: resolve each order line's NetSuite internal item ID,
	 * prefetching unknown SKUs in one batch via OrderClient's cache.
	 */
	public function checkOrderItems( $order_items, $order_id, $rec_type ) {
		$items       = array();
		$line_rows   = array();
		$lookups     = array();
		$needs_fetch = ( TMWNI_Settings::$ns_rec_type_order == $rec_type );

		if ( $needs_fetch && is_object( $this->netsuiteOrderClient ) ) {
			$this->netsuiteOrderClient->reset_order_item_lookup_cache();
		}

		foreach ( $order_items as $key => $order_item ) {
			$product       = new WC_Product( $order_item['product_id'] );
			$order_item_id = $order_item->get_id();
			$product_sku   = $product->get_sku();
			$variation_id  = 0;

			if ( isset( $order_item['variation_id'] ) && ! empty( $order_item['variation_id'] ) ) {
				$variation_id  = (int) $order_item['variation_id'];
				$variation_obj = new WC_Product_Variation( $variation_id );
				if ( $variation_obj->variation_has_sku ) {
					$product_sku = $variation_obj->get_sku();
				}
				$unit_price           = $variation_obj->get_price();
				$netsuite_internal_id = get_post_meta( $variation_id, TMWNI_Settings::$ns_product_id, true );
			} else {
				$unit_price           = $product->get_price();
				$netsuite_internal_id = get_post_meta( $order_item['product_id'], TMWNI_Settings::$ns_product_id, true );
			}

			if ( empty( $product_sku ) ) {
				continue;
			}

			if ( empty( $netsuite_internal_id ) && $needs_fetch ) {
				$lookups[] = array(
					'sku'          => $product_sku,
					'product_id'   => (int) $order_item['product_id'],
					'variation_id' => $variation_id,
				);
			}

			$line_rows[ $key ] = array(
				'product_sku'          => $product_sku,
				'variation_id'         => $variation_id,
				'product_id'           => (int) $order_item['product_id'],
				'netsuite_internal_id' => $netsuite_internal_id,
				'unit_price'           => $unit_price,
				'order_item'           => $order_item,
				'order_item_id'        => $order_item_id,
			);
		}

		if ( $needs_fetch && ! empty( $lookups ) && is_object( $this->netsuiteOrderClient ) ) {
			$this->netsuiteOrderClient->prefetch_order_items( $lookups );
		}

		foreach ( $line_rows as $key => $line ) {
			$netsuite_internal_id = $line['netsuite_internal_id'];
			if ( empty( $netsuite_internal_id ) && $needs_fetch ) {
				$netsuite_internal_id = $this->netsuiteOrderClient->searchItem(
					$line['product_sku'],
					$line['product_id'],
					$line['variation_id']
				);
			}

			if ( empty( $netsuite_internal_id ) || 0 == $netsuite_internal_id ) {
				continue;
			}

			if ( ! empty( $line['variation_id'] ) ) {
				$location_id = get_post_meta( $line['variation_id'], 'ns_item_location_id', true );
			} else {
				$location_id = get_post_meta( $line['product_id'], 'ns_item_location_id', true );
			}

			$order_item                     = $line['order_item'];
			$items[ $key ]['internalId']    = $netsuite_internal_id;
			$items[ $key ]['total']         = $order_item['total'];
			$items[ $key ]['unit_price']    = $line['unit_price'];
			$items[ $key ]['qty']           = $order_item['qty'];
			$items[ $key ]['total_tax']     = $order_item['total_tax'];
			$items[ $key ]['locationId']    = $location_id;
			$items[ $key ]['productId']     = $line['product_id'];
			$items[ $key ]['subtotal']      = $order_item['subtotal'];
			$items[ $key ]['order_item_id'] = $line['order_item_id'];
		}

		return array_reverse( $items );
	}

	/**
	 * Order Tracking Woo email
	 *
	 */
	public function ns_order_tracking_woocommerce_email( $email_classes ) {
		$email_classes['WC_NetSuite_Order_Tracking_No'] = require TMWNI_DIR . 'inc/woo-email-class/class-wc-netsuite-order-tracking-email.php';
		return $email_classes;
	}
	/**
	 * Sync to NS
	 *
	 */
	public function sync_to_netsuite_action( $actions ) {
		// Another callback may have handed us something other than an array —
		// returning it unchanged would break the dropdown for everyone.
		if ( ! is_array( $actions ) ) {
			$actions = array();
		}

		$actions['sync_to_netsuite'] = __( 'Sync to NetSuite', 'netsuite-integration-for-woocommerce' );

		/**
		 * The order actions list after the NetSuite entry has been added.
		 *
		 * Runs at the end of the chain, so this is the last chance to reorder or
		 * remove the entry — useful on sites that curate the dropdown.
		 *
		 * @since 2.5.8
		 * @param array $actions Order actions, keyed by action id.
		 */
		return apply_filters( 'tmwni_order_actions', $actions );
	}

	
	/**
	 * Sync Order to Netsuite
	 *
	 */
	public function sync_to_netsuite( $order ) {
		$status = true;
		$status = apply_filters('tm_add_netsuite_order', $status, $order);
		if (true == $status) {
			$order_id = $order->get_id();
			$this->addNetsuiteOrder($order_id);
		}
		return;
	}

	public function addUpdateNetsuiteCustomer( $customer_id, $order_id = 0 ) {

		$customer_id = (int) $customer_id;

		if ( empty( $customer_id ) ) {
			return false;
		}

		// The queued sync is now running, so it no longer blocks a later one:
		// release the "already queued" marker before doing anything else, so
		// every exit path below (including SOAP mode and the early returns)
		// leaves a subsequent profile update free to queue. Same-request
		// double-fires are still deduped by is_customer_sync_running() and the
		// short tmwni_customer_sync_ lock further down.
		delete_transient( $this->customer_queued_transient_key( $customer_id ) );

		if ( TMWNI_Settings::is_soap_mode() ) {
			return $this->addUpdateNetsuiteCustomer_soap( $customer_id, $order_id );
		}

		/**
		 * Whether this customer should be sent to NetSuite at all.
		 *
		 * Mode parity: SOAP mode has always applied this inside
		 * TMWNI_Customer_Sync_Handler::sync_customer(), so an add-on that
		 * suppresses customer sync worked there and was ignored in REST mode.
		 * Sites that map every WooCommerce buyer onto one NetSuite customer
		 * rely on it — without it, registration and profile updates keep
		 * creating the per-buyer customers the add-on exists to prevent.
		 *
		 * Defaults to true, so a site with no add-on is unaffected.
		 *
		 * @since 2.6.0
		 *
		 * @param bool $customer_sync Whether to sync.
		 * @param int  $customer_id   WordPress user ID.
		 */
		if ( ! apply_filters( 'tm_ns_customer_sync_status_check', true, $customer_id ) ) {
			return false;
		}

		// "Sync these user roles" (Customer Settings) — only users with a selected
		// role are sent to NetSuite. SOAP mode enforces this inside
		// TMWNI_Customer_Sync_Handler::sync_customer(); REST mode never did, so
		// registration/profile/order-triggered syncs ignored the setting entirely.
		if ( ! $this->is_customer_role_allowed( $customer_id ) ) {
			$user_data  = get_userdata( $customer_id );
			$first_role = $user_data && ! empty( $user_data->roles ) ? reset( $user_data->roles ) : '';
			TMWNI_Settings::write_log_to_db(
				'0',
				$customer_id,
				'customer-add',
				sprintf(
					"Customer sync skipped for WooCommerce Customer ID = %d — the user's role%s is not selected in Customer Settings > Sync these user roles.",
					$customer_id,
					$first_role ? " ('" . $first_role . "')" : ''
				)
			);
			return false;
		}

		if ( $this->is_customer_sync_running( $customer_id ) ) {
			return false;
		}

		$lock_key = 'tmwni_customer_sync_' . $customer_id;
		if ( get_transient( $lock_key ) ) {
			return false;
		}
		set_transient( $lock_key, 1, 30 );

		if ( $this->is_customer_import_context_active() ) {
			delete_transient( $lock_key );
			$this->clear_customer_sync_running( $customer_id );
			$this->requeue_customer_after_import( $customer_id, $order_id );
			return false;
		}

		try {
			$this->init_clients();

			$payload = TMWNI_API_Client::build_customer_payload( $customer_id, $order_id );
			if ( empty( $payload ) ) {
				TMWNI_Settings::write_log_to_db(
					'0',
					$customer_id,
					'customer-add',
					sprintf( 'Customer sync skipped for WooCommerce Customer ID = %d — could not build a NetSuite customer payload (missing/invalid customer data).', $customer_id )
				);
				return false;
			}

			$ns_id           = (int) get_user_meta( $customer_id, TMWNI_Settings::$ns_customer_id, true );
			$operation       = $ns_id ? 'customer-update' : 'customer-add';
			$operation_label = $ns_id ? 'Customer Update' : 'Customer Add';

			// Kept at parity with CustomerClient. Those filters receive a
			// NS_Toolkit Customer object in SOAP mode; here they receive the
			// array the connector is sent, which is the only form the REST path
			// has. Until now there was no filter on a built customer payload at
			// all, so an add-on could change a customer on its way to NetSuite
			// in SOAP mode and had no way to do it over REST.
			/** This filter is documented in inc/customer.php */
			$payload = $ns_id
				? apply_filters( 'tm_update_request_customer_data', $payload, $customer_id, $order_id )
				: apply_filters( 'tm_add_request_customer_data', $payload, $customer_id, $order_id );

			$this->api_client->set_log_context( $operation, $customer_id );

			$result = $ns_id
				? $this->api_client->patch( '/api/customers/' . $ns_id, $payload )
				: $this->api_client->post( '/api/customers', $payload );

			if ( ! empty( $result['ns_internal_id'] ) ) {
				// A "create" that matched an existing NetSuite customer by email or
				// company is really an update — log the search outcome either way,
				// not just for email matches.
				$customer_matched_by = (string) ( $result['customer_matched_by'] ?? '' );
				if ( 'email' === $customer_matched_by || 'company' === $customer_matched_by ) {
					TMWNI_Settings::write_log_to_db(
						'1',
						$customer_id,
						'customer-search',
						sprintf( "'Customer Search' operation successful (matched by %s) for WooCommerce Customer ID = %d. NetSuite Customer Internal ID: %d.", $customer_matched_by, $customer_id, (int) $result['ns_internal_id'] )
					);
				}
				// Kept at parity with CustomerClient. The SOAP signatures carry a
				// write response and the SOAP request list; here the connector's
				// decoded response stands in for the first, and the second has no
				// REST equivalent and is null.
				if ( $ns_id ) {
					/** This action is documented in inc/customer.php */
					do_action( 'tm_netsuite_after_customer_update', $payload, null, $order_id );
				} else {
					/** This action is documented in inc/customer.php */
					do_action( 'tm_netsuite_after_customer_add', is_array( $result ) ? $result : array(), $payload, null, $order_id );
				}

				TMWNI_Settings::write_log_to_db(
					'1',
					$customer_id,
					$operation,
					sprintf( "'%s' operation successful for WooCommerce Customer ID = %d. NetSuite Internal ID: %d.", $operation_label, $customer_id, (int) $result['ns_internal_id'] )
				);
				global $TMWNI_OPTIONS;
				$contact_create_enabled = TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['enableContactCreate'] ?? null );

				if ( ! empty( $result['ns_contact_id'] ) ) {
					// The connector always searches by email before creating a
					// contact — surface that search's outcome here too, not just
					// the eventual add, so "contact search" is visible in the
					// logs whether it found a match or came back empty.
					TMWNI_Settings::write_log_to_db(
						'1',
						$customer_id,
						'contact-search',
						empty( $result['contact_created'] )
							? sprintf( "'Contact Search' operation successful for WooCommerce Customer ID = %d. Found existing NetSuite Contact Internal ID: %d.", $customer_id, (int) $result['ns_contact_id'] )
							: sprintf( "'Contact Search' operation successful for WooCommerce Customer ID = %d. No existing contact found.", $customer_id )
					);
					if ( ! empty( $result['contact_created'] ) ) {
						TMWNI_Settings::write_log_to_db(
							'1',
							$customer_id,
							'contact-add',
							sprintf( "'Contact Add' operation successful for WooCommerce Customer ID = %d. NetSuite Contact Internal ID: %d.", $customer_id, (int) $result['ns_contact_id'] )
						);
					}
					update_user_meta( $customer_id, TMWNI_Settings::$ns_contact_id, (int) $result['ns_contact_id'] );
				} elseif ( $contact_create_enabled && empty( $result['contact_skipped'] ) ) {
					// Setting is on but no contact resulted — the search (and any
					// create attempt after it) failed; make that visible too.
					// 'contact_skipped' means a contact was never applicable in the
					// first place (NetSuite contacts hang off company customers, so
					// a person record has none), which is not a failure worth
					// logging as one.
					TMWNI_Settings::write_log_to_db(
						'0',
						$customer_id,
						'contact-search',
						sprintf( "'Contact Search' operation failed for WooCommerce Customer ID = %d. No contact was found or created — check the Node connector logs.", $customer_id )
					);
				}
				update_user_meta( $customer_id, TMWNI_Settings::$ns_customer_id, $result['ns_internal_id'] );
				return $result['ns_internal_id'];
			}

			TMWNI_Settings::write_log_to_db(
				'0',
				$customer_id,
				$operation,
				trim(
					sprintf(
						"'%s' operation failed for WooCommerce Customer ID = %d. Error Message: %s %s",
						$operation_label,
						$customer_id,
						$this->api_client->last_error ? $this->api_client->last_error : 'Unknown error — check the Node connector logs.',
						TMWNI_API_Client::describe_error_details( $this->api_client->last_error_details )
					)
				)
			);

			return false;

		} catch ( Exception $e ) {
			// Thrown before set_log_context()/the API call ever armed (e.g. while
			// building the payload) — no REQ/RES snapshot would otherwise exist for
			// this log row. Write one directly so the Logs tab always has something
			// to download, even for failures that never reached the connector.
			$this->api_client->write_snapshot_files(
				'customer-add',
				$customer_id,
				[ 'timestamp' => gmdate( 'c' ), 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString() ],
				[ 'timestamp' => gmdate( 'c' ), 'note' => 'Failed before any request was sent to the connector.' ]
			);
			TMWNI_Settings::write_log_to_db(
				'0',
				$customer_id,
				'customer-add',
				sprintf( 'Customer sync failed for WooCommerce Customer ID = %d. Error Message: %s', $customer_id, $e->getMessage() )
			);
			return false;
		} finally {
			delete_transient( $lock_key );
			$this->release_sync_lock( 'customer_' . $customer_id );
			$this->clear_customer_sync_running( $customer_id );
		}
	}

	

	/**
	 * Load billing/shipping addresses for a registered customer.
	 *
	 * @param string[] $address_type Address types to load ('billing', 'shipping').
	 * @param int      $customer_id  WP user ID.
	 * @return array
	 */
	public function getRegisterUserAddress( $address_type, $customer_id ) {
		$address_builder = new TMWNI_Address_Builder();
		$addresses       = array();
		foreach ( $address_type as $single_address ) {
			$addresses[ $single_address ] = $address_builder->get_user_address( $single_address, $customer_id );
		}
		return $addresses;
	}

	public function addUpdateNetsuiteGuestCustomer( $order ) {
		if ( TMWNI_Settings::is_soap_mode() ) {
			$this->init_clients();
			return $this->guest_customer_handler->sync_guest_customer( $order );
		}

		$this->init_clients();

		$payload = TMWNI_API_Client::build_guest_customer_payload( $order );
		$ns_id   = (int) tm_ns_get_post_meta( $order->get_id(), TMWNI_Settings::$ns_guest_customer_id, true );

		$operation       = $ns_id ? 'customer-update' : 'customer-add';
		$operation_label = $ns_id ? 'Customer Update' : 'Customer Add';

		// Guest buyers have no WordPress user, so the customer ID argument these
		// filters carry is 0 -- the same value the SOAP guest path passes.
		/** This filter is documented in inc/customer.php */
		$payload = $ns_id
			? apply_filters( 'tm_update_request_customer_data', $payload, 0, $order->get_id() )
			: apply_filters( 'tm_add_request_customer_data', $payload, 0, $order->get_id() );

		$this->api_client->set_log_context( $operation, $order->get_id() );

		$result = $ns_id
			? $this->api_client->patch( '/api/customers/' . $ns_id, $payload )
			: $this->api_client->post( '/api/customers', $payload );

		if ( ! empty( $result['ns_internal_id'] ) ) {
			TMWNI_Settings::write_log_to_db(
				'1',
				$order->get_id(),
				$operation,
				sprintf( "'%s' (guest) operation successful for WooCommerce Order ID = %d. NetSuite Internal ID: %d.", $operation_label, $order->get_id(), (int) $result['ns_internal_id'] )
			);
			tm_ns_update_post_meta( $order->get_id(), TMWNI_Settings::$ns_guest_customer_id, $result['ns_internal_id'] );

			if ( $ns_id ) {
				/** This action is documented in inc/customer.php */
				do_action( 'tm_netsuite_after_customer_update', $payload, null, $order->get_id() );
			} else {
				/** This action is documented in inc/customer.php */
				do_action( 'tm_netsuite_after_customer_add', is_array( $result ) ? $result : array(), $payload, null, $order->get_id() );
			}

			return $result['ns_internal_id'];
		}

		TMWNI_Settings::write_log_to_db(
			'0',
			$order->get_id(),
			$operation,
			sprintf(
				"'%s' (guest) operation failed for WooCommerce Order ID = %d. Error Message: %s",
				$operation_label,
				$order->get_id(),
				$this->api_client->last_error ? $this->api_client->last_error : 'Unknown error — check the Node connector logs.'
			)
		);

		return false;
	}

	/**
	 * Legacy: sync guest checkout customer to NetSuite.
	 *
	 * @deprecated Use TMWNI_Guest_Customer_Handler::sync_guest_customer() instead





	 */
	public function syncNetSuiteGuestCustomerData( $order ) {
		return $this->addUpdateNetsuiteGuestCustomer( $order );
	}
	/**
	 * Acquire cross-process lock for order tracking / fulfilment poll.
	 *
	 * Uses MySQL GET_LOCK when available (held until release, not TTL-based).
	 * Falls back to option + in-request guard when GET_LOCK is unavailable.
	 *
	 * @return bool True when this runner may proceed.
	 */
	private function acquire_order_tracking_fetch_lock() {
		if ( self::$order_tracking_fetch_lock_held ) {
			return false;
		}

		$mysql_lock = $this->try_acquire_mysql_named_lock( self::ORDER_TRACKING_MYSQL_LOCK_NAME );
		if ( true === $mysql_lock ) {
			self::$order_tracking_fetch_lock_held = true;
			return true;
		}
		if ( false === $mysql_lock ) {
			return false;
		}

		if ( $this->try_acquire_order_tracking_option_lock() ) {
			self::$order_tracking_fetch_lock_held = true;
			return true;
		}

		return false;
	}

	/**
	 * Release MySQL and option/transient locks used by the tracking fetch job.
	 *
	 * @return void
	 */
	private function release_order_tracking_fetch_lock() {
		if ( ! self::$order_tracking_fetch_lock_held ) {
			return;
		}

		$this->release_mysql_named_lock( self::ORDER_TRACKING_MYSQL_LOCK_NAME );
		delete_option( self::ORDER_TRACKING_OPTION_LOCK );
		delete_transient( 'tmwni_order_tracking_fetch_lock' );
		self::$order_tracking_fetch_lock_held = false;
	}

	/**
	 * Try to acquire a MySQL advisory lock (GET_LOCK).
	 *
	 * @param string $lock_name Lock identifier.
	 * @return bool|null True if acquired, false if held by another session, null if unsupported.
	 */
	private function try_acquire_mysql_named_lock( $lock_name ) {
		global $wpdb;

		$lock_name = sanitize_key( (string) $lock_name );
		if ( '' === $lock_name ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );

		if ( '1' === (string) $result ) {
			return true;
		}
		if ( '0' === (string) $result ) {
			return false;
		}

		return null;
	}

	/**
	 * Release a MySQL advisory lock (RELEASE_LOCK).
	 *
	 * @param string $lock_name Lock identifier.
	 * @return void
	 */
	private function release_mysql_named_lock( $lock_name ) {
		global $wpdb;

		$lock_name = sanitize_key( (string) $lock_name );
		if ( '' === $lock_name ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
	}

	/**
	 * Non-MySQL fallback: option lock with expiry (best-effort; prefer GET_LOCK).
	 *
	 * @return bool
	 */
	private function try_acquire_order_tracking_option_lock() {
		$now    = time();
		$ttl    = 15 * MINUTE_IN_SECONDS;
		$option = self::ORDER_TRACKING_OPTION_LOCK;

		$existing = get_option( $option, false );
		if ( is_array( $existing ) && ! empty( $existing['expires'] ) && (int) $existing['expires'] > $now ) {
			return false;
		}

		$payload = array(
			'expires' => $now + $ttl,
			'started' => $now,
		);

		if ( false === $existing ) {
			return (bool) add_option( $option, $payload, '', 'no' );
		}

		update_option( $option, $payload, false );

		return true;
	}

	/**
	 * Fetch order tracking info from NetSuite via the Node.js connector server.
	 */
	public function fetchOrderTrackingInfo() {
		if ( ! $this->acquire_order_tracking_fetch_lock() ) {
			return;
		}

		try {
			global $TMWNI_OPTIONS;

			$should_fetch = (
				( isset( $TMWNI_OPTIONS['enableFulfilmentSync'] ) && TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['enableFulfilmentSync'] ) )
				|| ( isset( $TMWNI_OPTIONS['ns_order_tracking_email'] ) && TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['ns_order_tracking_email'] ) )
				|| ( isset( $TMWNI_OPTIONS['ns_order_auto_complete'] ) && TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['ns_order_auto_complete'] ) )
			);

			if ( ! $should_fetch ) {
				return;
			}

			if ( TMWNI_Settings::is_soap_mode() ) {
				if ( ! class_exists( 'SOAPClient', false ) ) {
					return;
				}
				require_once TMWNI_DIR . 'inc/orderTracking.php';
				( new OrdertrackingClient() )->getProcessingOrders();
				return;
			}

			// Build NS order ID → WC order ID map for orders that are pending fulfillment.
			$statuses  = apply_filters( 'tm_netsuite_tracking_order_statuses', array( 'processing' ) );
			$order_ids = wc_get_orders( array(
				'type'       => 'shop_order',
				'status'     => $statuses,
				'limit'      => 500,
				'return'     => 'ids',
				'meta_query' => array(
					'relation' => 'OR',
					array( 'key' => TMWNI_Settings::$ns_order_id, 'compare' => 'EXISTS' ),
					array( 'key' => TMWNI_Settings::$ns_cash_sale_id, 'compare' => 'EXISTS' ),
				),
			) );

			if ( empty( $order_ids ) ) {
				return;
			}

			$ns_to_wc = array();
			foreach ( (array) $order_ids as $order_id ) {
				$ns_id = $this->getOrderInternalIdFromDB( $order_id );
				if ( $ns_id ) {
					$ns_to_wc[ (string) $ns_id ] = (int) $order_id;
				}
			}

			if ( empty( $ns_to_wc ) ) {
				return;
			}

			$this->init_clients();
			$result = $this->api_client->get( '/api/orders/tracking', array(
				'ns_order_ids' => implode( ',', array_keys( $ns_to_wc ) ),
			) );

			if ( empty( $result['orders'] ) || ! is_array( $result['orders'] ) ) {
				return;
			}

			foreach ( $result['orders'] as $tracking ) {
				$ns_order_id      = (string) ( $tracking['ns_order_id'] ?? '' );
				$tracking_number  = sanitize_text_field( $tracking['tracking_number'] ?? '' );
				$fulfilled        = ! empty( $tracking['fulfilled'] );
				$shipping_courier = sanitize_text_field( $tracking['shipping_courier'] ?? '' );
				$pickup_date      = sanitize_text_field( $tracking['pickup_date'] ?? '' );

				if ( ! $ns_order_id || ! isset( $ns_to_wc[ $ns_order_id ] ) ) {
					continue;
				}

				$order_id = $ns_to_wc[ $ns_order_id ];

				/**
				 * This action is documented in inc/orderTracking.php
				 *
				 * The first argument is the SOAP item-fulfilment record there;
				 * here it is the connector's tracking row for this order, which
				 * carries the same fields the plugin itself reads.
				 */
				do_action( 'tm_ns_order_tracking', $tracking, wc_get_order( $order_id ), $order_id );

				if ( $tracking_number ) {
					tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_tracking_code, $tracking_number );
					tm_ns_update_post_meta( $order_id, 'ywot_picked_up', 'on' );

					// Mirrors the SOAP-mode tracking email trigger (inc/orderTracking.php)
					// — dedupe via 'trackingno_email_sent' so it only fires once.
					if ( empty( tm_ns_get_post_meta( $order_id, 'trackingno_email_sent' ) )
						&& ! empty( $TMWNI_OPTIONS['ns_order_tracking_email'] )
						&& TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['ns_order_tracking_email'] ) ) {
						$wc_emails = WC()->mailer()->get_emails();
						if ( isset( $wc_emails['WC_NetSuite_Order_Tracking_No'] ) ) {
							$wc_emails['WC_NetSuite_Order_Tracking_No']->trigger( $order_id );
							tm_ns_update_post_meta( $order_id, 'trackingno_email_sent', 'sent' );
						}
					}
				}

				if ( $shipping_courier ) {
					$courier_meta_key = ! empty( $TMWNI_OPTIONS['ns_order_shipping_courier'] ) ? $TMWNI_OPTIONS['ns_order_shipping_courier'] : 'ywot_carrier_name';
					tm_ns_update_post_meta( $order_id, $courier_meta_key, $shipping_courier );
				}

				if ( $pickup_date ) {
					$pickup_date_meta_key = ! empty( $TMWNI_OPTIONS['ns_order_pickup_date'] ) ? $TMWNI_OPTIONS['ns_order_pickup_date'] : 'ywot_pick_up_date';
					tm_ns_update_post_meta( $order_id, $pickup_date_meta_key, gmdate( 'Y-m-d', strtotime( $pickup_date ) ) );
				}

				if ( $fulfilled && ! empty( $TMWNI_OPTIONS['ns_order_auto_complete'] ) && TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['ns_order_auto_complete'] ) ) {
					$order = wc_get_order( $order_id );
					if ( $order && 'completed' !== $order->get_status() ) {
						$order->update_status( 'completed', __( 'Order fulfilled via NetSuite.', 'netsuite-integration-for-woocommerce' ) );
					}
				}
			}
		} finally {
			$this->release_order_tracking_fetch_lock();
		}
	}

	public function updateOrderInternalIdDB( $order_id, $order_netsuite_internal_id ) {
		global $TMWNI_OPTIONS;

		if (isset($TMWNI_OPTIONS['ns_order_record_type']) && 'cashsale' == $TMWNI_OPTIONS['ns_order_record_type']) {
			tm_ns_update_post_meta($order_id, TMWNI_Settings::$ns_cash_sale_id, $order_netsuite_internal_id);
		}
		tm_ns_update_post_meta($order_id, TMWNI_Settings::$ns_order_id, $order_netsuite_internal_id);

		/**
		 * An order now has a NetSuite internal ID.
		 *
		 * The only point in the flow where both the WooCommerce order and its
		 * NetSuite record are known, which is what anything reconciling a
		 * payment against the sales order needs. Fires on the REST path, the
		 * SOAP path and the externalId recovery path, for adds and updates
		 * alike, so a listener that must act once has to record that itself.
		 *
		 * Meta is written before this fires, so a listener reading the order
		 * sees the ID already saved.
		 *
		 * @since 2.6.0
		 *
		 * @param int        $order_id                   WooCommerce order ID.
		 * @param int|string $order_netsuite_internal_id NetSuite internal ID.
		 */
		do_action( 'tm_netsuite_after_order_sync', $order_id, $order_netsuite_internal_id );
	}

	public function getOrderInternalIdFromDB( $order_id ) {
		global $TMWNI_OPTIONS;

		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return '';
		}


		// Standard NS id (always written in {@see updateOrderInternalIdDB}).
		$ns_order_internal_id = tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_order_id );
	
		if ( ! empty( $ns_order_internal_id ) ) {
			return $ns_order_internal_id;
		}

		// Cash sale id (written when order type is cash sale; fallback if standard key empty).
		if ( isset( $TMWNI_OPTIONS['ns_order_record_type'] ) && 'cashsale' === $TMWNI_OPTIONS['ns_order_record_type'] ) {
			$cash_sale_id = tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_cash_sale_id );
			if ( ! empty( $cash_sale_id ) ) {
				return $cash_sale_id;
			}
		}

		return '';
	}
	/**
	 * Delete Order
	 *
	 */
	public function deleteNetsuiteOrder( $post_id ) {
		global $wpdb;

		$post_type = tm_ns_get_post_type( $post_id );
		if ( 'shop_order' !== $post_type ) {
			return;
		}

		$ns_order_id = $this->getOrderInternalIdFromDB( $post_id );
		if ( empty( $ns_order_id ) ) {
			return;
		}

		$this->init_clients();

		if ( TMWNI_Settings::is_soap_mode() ) {
			// init_clients() only ever creates $this->api_client in REST mode, so
			// it is null here — calling ->delete() on it threw a fatal on every
			// SOAP site and the order was never removed from NetSuite (nor were
			// the meta rows below cleaned up). OrderClient::deleteOrder() already
			// existed; it was simply never wired to this trigger.
			if ( empty( $this->netsuiteOrderClient ) || ! is_object( $this->netsuiteOrderClient ) ) {
				return;
			}
			$this->netsuiteOrderClient->deleteOrder( $ns_order_id, $post_id );
		} else {
			$this->api_client->delete( '/api/orders/' . rawurlencode( $ns_order_id ) );
		}

		$record_type = tm_ns_get_post_meta( $post_id, TMWNI_Settings::$ns_rec_type_order, true );
		if ( 'cashsale.nl' === $record_type ) {
			tm_ns_delete_post_meta( $post_id, TMWNI_Settings::$ns_cash_sale_id, $ns_order_id );
		}
		tm_ns_delete_post_meta( $post_id, TMWNI_Settings::$ns_order_id, $ns_order_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'tm_woo_netsuite_auto_sync_order_status',
			[ 'ns_order_internal_id' => $ns_order_id ],
			[ '%d' ]
		);
	}
	public function push_orders_to_queue( $order_id, $force = false ) {
		$order_id = absint( $order_id );
		if ( ! $order_id ) {
			return false;
		}

		// Normal (create) path skips orders already in NetSuite. A forced re-send
		// (status-change transition) intentionally proceeds so the worker can UPDATE
		// the existing NetSuite record via addNetsuiteOrder()'s update branch.
		if ( ! $force && $this->order_has_netsuite_id( $order_id ) ) {
			return false;
		}

		if ( ! $this->is_order_eligible_for_netsuite_sync( $order_id ) ) {
			return false;
		}

		// Worker may be mid-SOAP; as_next_scheduled_action only sees pending jobs, not in-flight work.
		if ( $this->is_order_sync_in_progress( $order_id ) ) {
			return false;
		}

		if ( ! $this->acquire_order_sync_queue_lock( $order_id ) ) {
			return false;
		}

		if ( class_exists( 'TMWNI_Action_Scheduler' ) && TMWNI_Action_Scheduler::is_available() ) {
			$args = array( 'order_id' => (int) $order_id, 'attempt' => 0 );
			if ( ! as_next_scheduled_action( TMWNI_Action_Scheduler::HOOK_PROCESS_SINGLE_ORDER, array( $args ), TMWNI_Action_Scheduler::GROUP ) ) {
				as_schedule_single_action( time(), TMWNI_Action_Scheduler::HOOK_PROCESS_SINGLE_ORDER, array( $args ), TMWNI_Action_Scheduler::GROUP, true );
			} else {
				$this->release_order_sync_queue_lock( $order_id );
			}
		} elseif ( ! empty( $this->add_netsuite_order ) ) {
			$this->add_netsuite_order->push_to_queue( $order_id );
			$this->add_netsuite_order->save()->dispatch();
		} else {
			add_action(
				'shutdown',
				function () use ( $order_id ) {
					$this->addNetsuiteOrder( $order_id );
				},
				20
			);
		}

		return false;
	}

	/* -----------------------------------------------------------------------
	 * Order reconciliation (hourly safety net)
	 *
	 * Live hooks (checkout / status change) occasionally miss an order: a PHP
	 * fatal/timeout kills the worker, a transient lock goes stale, the queue
	 * action is dropped, etc. This pass periodically scans for orders that
	 * SHOULD have synced (in a configured status) but still have no NetSuite
	 * internal id, and re-queues them through the normal sync pipeline.
	 * --------------------------------------------------------------------- */

	/**
	 * WooCommerce order statuses that should have synced to NetSuite.
	 *
	 * Derived from the Order Settings tab: the primary auto-sync status
	 * (`ns_order_autosync_status`) plus any extra statuses selected under
	 * "Also auto-sync on these status changes" (`ns_autosync_on_order_status_changes`).
	 * Blocked statuses (cancelled/refunded/failed/trash) are always removed so we
	 * never try to reconcile an order that is intentionally excluded.
	 *
	 * @return string[] Status slugs without the `wc-` prefix.
	 */
	public function get_autosync_order_statuses() {
		global $TMWNI_OPTIONS;

		$options = is_array( $TMWNI_OPTIONS ) ? $TMWNI_OPTIONS : array();
		if ( empty( $options ) && function_exists( 'tmwni_options' ) ) {
			$options = tmwni_options();
		}

		$statuses = array();

		// Primary auto-sync trigger status (single value).
		$primary = isset( $options['ns_order_autosync_status'] ) ? sanitize_key( (string) $options['ns_order_autosync_status'] ) : '';
		if ( '' !== $primary ) {
			$statuses[] = $primary;
		}

		// Additional status-change triggers (array, or legacy comma string). These are
		// stored as transition tokens like "on-hold_to_processing" / "processing_to_completed",
		// NOT plain status slugs. For reconciliation we care about the DESTINATION status
		// (the state the order should be in after the transition), so parse "<from>_to_<to>".
		$extra = $options['ns_autosync_on_order_status_changes'] ?? array();
		if ( is_string( $extra ) ) {
			$extra = array_map( 'trim', explode( ',', $extra ) );
		}
		if ( is_array( $extra ) ) {
			foreach ( $extra as $token ) {
				$token = (string) $token;
				if ( '' === $token ) {
					continue;
				}
				// Take the part after the last "_to_" as the destination status slug.
				if ( false !== strpos( $token, '_to_' ) ) {
					$parts = explode( '_to_', $token );
					$dest  = sanitize_key( (string) end( $parts ) );
				} else {
					// Backwards-compatible: treat a bare token as a plain status slug.
					$dest = sanitize_key( $token );
				}
				if ( '' !== $dest ) {
					$statuses[] = $dest;
				}
			}
		}

		// Invoice-trigger status also implies the order must already exist in NetSuite.
		if ( ! empty( $options['ns_auto_invoice_sync'] ) && ! empty( $options['ns_auto_invoice_status'] ) ) {
			$statuses[] = sanitize_key( (string) $options['ns_auto_invoice_status'] );
		}

		// Fall back to WooCommerce default if nothing is configured.
		if ( empty( $statuses ) ) {
			$statuses[] = 'processing';
		}

		// Never reconcile statuses that are intentionally blocked from syncing.
		$statuses = array_diff( array_unique( $statuses ), $this->get_netsuite_blocked_order_statuses() );

		/**
		 * Filter the order statuses considered by the hourly reconciliation pass.
		 *
		 * @param string[] $statuses Status slugs without the wc- prefix.
		 */
		return array_values( (array) apply_filters( 'tm_netsuite_reconcile_order_statuses', $statuses ) );
	}

	/**
	 * Fetch a page of order IDs that are in a sync-eligible status but have no
	 * NetSuite internal id yet.
	 *
	 * Uses a `NOT EXISTS` meta filter on the standard NS order-id key (always
	 * written by {@see updateOrderInternalIdDB()}) to narrow candidates at the
	 * database level — efficient even on stores with very large order tables —
	 * and `return => ids` so we never hydrate full order objects for the scan.
	 *
	 * @param string[] $statuses      Status slugs to match.
	 * @param int      $limit         Page size.
	 * @param int      $offset        Page offset.
	 * @param int      $max_age_hours Only include orders created within this many hours (0 = no limit).
	 * @return int[] Order IDs.
	 */
	public function get_unsynced_order_ids( array $statuses, $limit, $offset = 0, $max_age_hours = 2 ) {
		if ( empty( $statuses ) || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		// wc_get_orders() expects the wc- prefix for custom statuses.
		$prefixed = array_map(
			static function ( $slug ) {
				return 0 === strpos( $slug, 'wc-' ) ? $slug : 'wc-' . $slug;
			},
			$statuses
		);

		$query_args = array(
			'status'     => $prefixed,
			'limit'      => max( 1, (int) $limit ),
			'offset'     => max( 0, (int) $offset ),
			'orderby'    => 'ID',
			'order'      => 'ASC',
			'return'     => 'ids',
			'type'       => 'shop_order',
			// Candidate filter: no standard NetSuite order-id meta present.
			'meta_query' => array(
				array(
					'key'     => TMWNI_Settings::$ns_order_id,
					'compare' => 'NOT EXISTS',
				),
			),
		);

		$max_age_hours = (int) apply_filters( 'tm_netsuite_reconcile_max_age_hours', $max_age_hours, $statuses );
		if ( $max_age_hours > 0 ) {
			$since_gmt                  = gmdate( 'Y-m-d H:i:s', time() - ( $max_age_hours * HOUR_IN_SECONDS ) );
			$until_gmt                  = gmdate( 'Y-m-d H:i:s', time() );
			$query_args['date_created'] = $since_gmt . '...' . $until_gmt;
		}

		/**
		 * Filter the WC_Order_Query args used to find unsynced orders.
		 *
		 * @param array $query_args wc_get_orders() arguments.
		 */
		$query_args = apply_filters( 'tm_netsuite_reconcile_order_query_args', $query_args );

		$ids = wc_get_orders( $query_args );

		return is_array( $ids ) ? array_map( 'absint', $ids ) : array();
	}

	/**
	 * Scan for orders that should have synced but are missing their NetSuite
	 * internal id, and re-queue each one through the normal sync pipeline.
	 *
	 * Design notes:
	 * - Reuses {@see push_orders_to_queue()} so there is no duplicated sync
	 *   logic: it re-checks the NS id, eligibility, the in-progress marker and
	 *   the per-order queue lock, then schedules the standard worker action.
	 *   The actual SOAP call still happens in the per-order worker, so this pass
	 *   stays lightweight (it only enqueues) and scales to large backlogs.
	 * - Pages through candidates in batches to bound memory/time, capping the
	 *   number queued per run so a large backlog drains over several hourly runs
	 *   instead of flooding Action Scheduler in one go.
	 * - By default only orders **created in the last 2 hours** are considered
	 *   (override via `max_age_hours` arg or `tm_netsuite_reconcile_max_age_hours` filter).
	 * - A run-level transient lock prevents two overlapping reconciliation
	 *   passes from scanning/queuing the same orders simultaneously.
	 *
	 * @param array $args { batch_size?, max_per_run?, max_age_hours? }.
	 * @return array{scanned:int,queued:int,skipped:int} Summary counters.
	 */
	public function reconcile_unsynced_orders( array $args = array() ) {
		$summary = array( 'scanned' => 0, 'queued' => 0, 'skipped' => 0 );

		// Respect the master order-sync toggle: nothing to reconcile if disabled.
		global $TMWNI_OPTIONS;
		$options = is_array( $TMWNI_OPTIONS ) ? $TMWNI_OPTIONS : array();
		if ( empty( $options ) && function_exists( 'tmwni_options' ) ) {
			$options = tmwni_options();
		}
		if ( empty( $options['enableOrderSync'] ) || ! TMWNI_Settings::is_enabled( $options['enableOrderSync'] ) ) {
			return $summary;
		}

		if ( ! TMWNI_Settings::areCredentialsDefined() ) {
			return $summary;
		}

		// Single-flight: one reconciliation run at a time across all processes.
		$lock_key = 'tmwni_order_reconcile_lock';
		if ( get_transient( $lock_key ) ) {
			return $summary;
		}
		set_transient( $lock_key, 1, 10 * MINUTE_IN_SECONDS );

		try {
			$statuses = $this->get_autosync_order_statuses();
			if ( empty( $statuses ) ) {
				return $summary;
			}

			$batch_size    = isset( $args['batch_size'] ) ? max( 1, (int) $args['batch_size'] ) : 50;
			$max_per_run   = isset( $args['max_per_run'] ) ? max( 1, (int) $args['max_per_run'] ) : 200;
			$max_age_hours = isset( $args['max_age_hours'] ) ? (int) $args['max_age_hours'] : 2;
			$offset        = 0;

			// Page through candidates until we hit the per-run cap or run dry.
			while ( $summary['queued'] < $max_per_run ) {
				$order_ids = $this->get_unsynced_order_ids( $statuses, $batch_size, $offset, $max_age_hours );
				if ( empty( $order_ids ) ) {
					break; // No more candidates.
				}

				foreach ( $order_ids as $order_id ) {
					++$summary['scanned'];

					// Authoritative re-check: another process may have synced it
					// since the query ran, or a cash-sale id may exist under a
					// different meta key not covered by the NOT EXISTS filter.
					if ( $this->order_has_netsuite_id( $order_id ) ) {
						++$summary['skipped'];
						continue;
					}

					// push_orders_to_queue() returns false in all paths but only
					// schedules a worker when the order actually passed every gate
					// (eligibility, not-in-progress, lock acquired). Detect a real
					// enqueue by confirming a pending worker action now exists.
					$this->push_orders_to_queue( $order_id );

					$queued = class_exists( 'TMWNI_Action_Scheduler' )
						&& function_exists( 'as_next_scheduled_action' )
						&& as_next_scheduled_action(
							TMWNI_Action_Scheduler::HOOK_PROCESS_SINGLE_ORDER,
							array( array( 'order_id' => (int) $order_id, 'attempt' => 0 ) ),
							TMWNI_Action_Scheduler::GROUP
						);

					if ( $queued ) {
						++$summary['queued'];
						TMWNI_Action_Scheduler::log(
							'info',
							sprintf( '[TMWNI] order reconcile: re-queued order #%d (missing NetSuite id).', (int) $order_id ),
							array( 'order_id' => (int) $order_id )
						);
					} else {
						// Skipped by an internal gate (already queued, locked, ineligible).
						++$summary['skipped'];
					}

					if ( $summary['queued'] >= $max_per_run ) {
						break;
					}
				}

				// Advance the page. If fewer than a full batch came back, we are done.
				if ( count( $order_ids ) < $batch_size ) {
					break;
				}
				$offset += $batch_size;
			}

			// Always log a run summary so reconciliation activity is auditable.
			if ( $summary['scanned'] > 0 ) {
				TMWNI_Action_Scheduler::log(
					'info',
					sprintf(
						'[TMWNI] order reconcile run complete: scanned=%d queued=%d skipped=%d.',
						$summary['scanned'],
						$summary['queued'],
						$summary['skipped']
					),
					$summary
				);
			}
		} finally {
			delete_transient( $lock_key );
		}

		return $summary;
	}

	public function create_netsuite_refund( $order_id, $refund_id ) {
		// A refund this plugin just created from a NetSuite Return
		// Authorization must not be sent straight back as a new RA. Without
		// this the two directions feed each other: one RA became three
		// WooCommerce refunds in three polls, and each one raised another RA.
		//
		// The static flag covers the push that fires inside wc_create_refund(),
		// before the refund can be tagged; the meta covers every later attempt.
		if ( class_exists( 'OrderRefund', false ) && OrderRefund::$importing ) {
			return;
		}

		$order_ns_id = $this->getOrderInternalIdFromDB( $order_id );
		if ( empty( $order_ns_id ) ) {
			// The credit-memo strategy would otherwise drop the refund without
			// a trace; say why. Other paths keep their long-standing silence.
			if ( ! TMWNI_Settings::is_soap_mode() && TMWNI_Settings::REFUND_STRATEGY_CREDIT_MEMO === TMWNI_Settings::get_refund_strategy() ) {
				TMWNI_Settings::write_log_to_db( '0', (int) $order_id, 'refund-add', sprintf( 'Refund %d on WooCommerce Order ID = %d was not sent to NetSuite: the order has not been synced to NetSuite yet, so there is no invoice to credit. Sync the order, then create the Credit Memo in NetSuite by hand.', $refund_id, $order_id ) );
			}
			return;
		}

		$refund = wc_get_order( $refund_id );
		if ( ! $refund ) {
			return;
		}

		if ( $refund->get_meta( TMWNI_Settings::$ns_refund_from_netsuite ) ) {
			return;
		}

		$this->init_clients();

		if ( TMWNI_Settings::is_soap_mode() ) {
			// init_clients() only ever sets up $this->api_client in REST mode —
			// same gap as syncSOInvoice() had. createNetsuiteRefund() transforms
			// the Sales Order/Cash Sale itself directly into a Return
			// Authorization — no Invoice or Credit Memo involved. Goods returns
			// and any invoice/credit accounting are handled entirely on the
			// NetSuite side.
			$customer_internal_id = tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_customer_id, true );
			if ( empty( $customer_internal_id ) ) {
				$customer_internal_id = tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_guest_customer_id, true );
			}
			if ( empty( $customer_internal_id ) ) {
				return;
			}

			$ns_refund_id = $this->netsuiteOrderClient->createNetsuiteRefund( $order_id, $customer_internal_id, $order_ns_id );
			if ( $ns_refund_id ) {
				tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_order_refund_internal_id, $ns_refund_id );

				// So the refund pull recognises this RA as ours and does not
				// import it as a fresh refund on its next run.
				if ( class_exists( 'OrderRefund', false ) ) {
					OrderRefund::remember_ra_id( $order_id, $ns_refund_id );
				}
				TMWNI_Settings::write_log_to_db(
					'1',
					$order_id,
					'refund-add',
					sprintf( "'Refund Add' operation successful for WooCommerce Order ID = %d. NetSuite Return Authorization Internal ID: %d.", $order_id, $ns_refund_id )
				);
			} else {
				TMWNI_Settings::write_log_to_db(
					'0',
					$order_id,
					'refund-add',
					sprintf( "'Refund Add' operation failed for WooCommerce Order ID = %d.", $order_id )
				);
			}
			return;
		}

		// Credit-memo strategy: Invoice -> Credit Memo -> Customer Refund, run as
		// a queued job so a slow NetSuite or a failed second step can be retried.
		// It is used only when the connector says it can: merchants update the
		// plugin and we update the connector on separate schedules, so a
		// connector without `refund_credit_memo` gets the Return Authorization
		// below, exactly as if the setting were not chosen.
		if ( TMWNI_Settings::REFUND_STRATEGY_CREDIT_MEMO === TMWNI_Settings::get_refund_strategy() ) {
			if ( $this->api_client->supports( 'refund_credit_memo' ) ) {
				$this->queue_credit_memo_refund( (int) $order_id, (int) $refund_id );
				return;
			}
			TMWNI_Settings::write_log_to_db(
				'1',
				(int) $order_id,
				'refund-add',
				sprintf( 'Refund %d on WooCommerce Order ID = %d: the Credit Memo refund strategy is selected, but the connector does not support it yet (capability refund_credit_memo is missing). A Return Authorization is being created instead.', $refund_id, $order_id )
			);
		}

		// The connector's /api/orders/refund transforms the order itself
		// (Sales Order or Cash Sale) directly into a Return Authorization —
		// no Invoice or Credit Memo involved. Goods returns and any
		// invoice/credit accounting are handled entirely on the NetSuite
		// side; the plugin's only job here is to raise the RMA.
		global $TMWNI_OPTIONS;
		$is_cash_sale = isset( $TMWNI_OPTIONS['ns_order_record_type'] ) && 'cashsale' === $TMWNI_OPTIONS['ns_order_record_type'];

		// Only what this refund covers goes to NetSuite, so a partial refund
		// produces a Return Authorization for those lines rather than the whole
		// order. The key is sent unconditionally: a connector that predates it
		// ignores it and raises the whole-order RA as before, so there is no
		// capability gate. An empty array (amount-only refund) means the same.
		$unmatchable  = [];
		$refund_lines = TMWNI_API_Client::build_refund_lines( $refund, $unmatchable );

		// Money the record will not cover (fees, unsent shipping). The sync
		// carries on, so this is status '1' like the address drops.
		foreach ( $unmatchable as $left_off ) {
			TMWNI_Settings::write_log_to_db(
				'1',
				(int) $order_id,
				'refund-add',
				sprintf( 'Refund %d on WooCommerce Order ID = %d: %s', $refund_id, $order_id, $left_off['reason'] ?? '' )
			);
		}

		// Every refunded line was one NetSuite never held (fees, shipping not
		// sent as a line item). The connector reads an empty `lines` as "whole
		// order", so sending this would raise a Return Authorization for the
		// entire order off, say, a fee refund. A genuine amount-only refund
		// has an empty $unmatchable too, which is how the two are told apart;
		// that one still goes through as a whole-order RA.
		if ( empty( $refund_lines ) && ! empty( $unmatchable ) ) {
			TMWNI_Settings::write_log_to_db(
				'1',
				(int) $order_id,
				'refund-add',
				sprintf( 'No NetSuite record was created for refund %d on WooCommerce Order ID = %d. Nothing the refund covers exists as a line in NetSuite, and sending it would have raised a Return Authorization for the whole order. Amounts not covered are listed in the rows above.', $refund_id, $order_id )
			);
			return;
		}

		$this->api_client->set_log_context( 'refund-add', $order_id );
		$result = $this->api_client->post( '/api/orders/refund', [
			'order_id'    => $order_id,
			'refund_id'   => $refund_id,
			'source_type' => $is_cash_sale ? 'cashSale' : 'salesOrder',
			'source_id'   => $order_ns_id,
			'amount'      => $refund->get_amount(),
			'reason'      => $refund->get_reason(),
			'lines'       => $refund_lines,
		] );

		if ( ! empty( $result['ns_refund_id'] ) ) {
			tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_order_refund_internal_id, $result['ns_refund_id'] );

			// REST counterpart of the SOAP path above: record the RA so the
			// pull does not import it back as a new WooCommerce refund.
			if ( class_exists( 'OrderRefund', false ) ) {
				OrderRefund::remember_ra_id( $order_id, $result['ns_refund_id'] );
			}
			$line_count = count( $refund_lines );
			TMWNI_Settings::write_log_to_db(
				'1',
				$order_id,
				'refund-add',
				sprintf(
					"'Refund Add' operation successful for WooCommerce Order ID = %d. NetSuite Return Authorization Internal ID: %d. %s",
					$order_id,
					$result['ns_refund_id'],
					$line_count > 0
						? sprintf( 'The Return Authorization covers the %d refunded line(s) sent.', $line_count )
						: 'No refund lines were sent, so the Return Authorization covers the whole order.'
				)
			);
		} elseif ( 'refund_lines_unmatched' === $this->api_client->last_error_code ) {
			// The connector refused because a refunded line could not be matched
			// to a NetSuite item, and it created nothing. This is terminal on
			// purpose. There is no retry on this path (the hook runs once, in
			// the request that created the refund), and a retry could not
			// succeed anyway: the cause is a product with no NetSuite item id,
			// which stays missing until someone syncs the product. So the row
			// says what to fix, and the order carries no refund id.
			//
			// Keyed off the connector's own `code`, never off the 400 alone:
			// NetSuite declines a transform with a 400 too (an unfulfilled
			// order gives "invalid reference"), and attributing that to item
			// matching sends the merchant to re-sync a product that was never
			// the problem.
			TMWNI_Settings::write_log_to_db(
				'0',
				$order_id,
				'refund-add',
				sprintf(
					"'Refund Add' was refused for WooCommerce Order ID = %d and nothing was created in NetSuite, because a refunded line could not be matched to a NetSuite item. Sync the product so it has a NetSuite item id, then create the Return Authorization in NetSuite or refund again. NetSuite said: %s",
					$order_id,
					$this->api_client->last_error ? $this->api_client->last_error : 'Unknown error.'
				)
			);
		} else {
			TMWNI_Settings::write_log_to_db(
				'0',
				$order_id,
				'refund-add',
				sprintf( "'Refund Add' operation failed for WooCommerce Order ID = %d. Error: %s", $order_id, $this->api_client->last_error ? $this->api_client->last_error : 'Unknown error.' )
			);
		}
	}
	/**
	 * Queue the credit-memo chain for one refund (job tm_ns_process_single_refund).
	 *
	 * Without Action Scheduler the chain runs at shutdown instead, so the refund
	 * request is not held up by two NetSuite calls and still gets processed.
	 *
	 * @param int $order_id  WooCommerce order ID.
	 * @param int $refund_id WooCommerce refund ID.
	 */
	private function queue_credit_memo_refund( int $order_id, int $refund_id ): void {
		if ( class_exists( 'TMWNI_Action_Scheduler' ) && TMWNI_Action_Scheduler::is_available() ) {
			$args = [ 'order_id' => $order_id, 'refund_id' => $refund_id, 'attempt' => 0 ];
			// A refund is queued once; a repeat of the same hook must not queue a second chain.
			if ( ! as_next_scheduled_action( TMWNI_Action_Scheduler::HOOK_PROCESS_SINGLE_REFUND, [ $args ], TMWNI_Action_Scheduler::GROUP ) ) {
				$action_id = as_schedule_single_action( time(), TMWNI_Action_Scheduler::HOOK_PROCESS_SINGLE_REFUND, [ $args ], TMWNI_Action_Scheduler::GROUP, true );
				if ( ! $action_id ) {
					TMWNI_Settings::write_log_to_db( '0', $order_id, 'refund-add', sprintf( 'Refund %d on WooCommerce Order ID = %d could not be queued for NetSuite (Action Scheduler refused the job), so nothing was sent.', $refund_id, $order_id ) );
				}
			}
			return;
		}
		add_action(
			'shutdown',
			function () use ( $order_id, $refund_id ) {
				$this->process_credit_memo_refund( $order_id, $refund_id );
			},
			20
		);
	}

	/**
	 * Run the credit-memo chain for one refund and write every log row it returns.
	 *
	 * @param int $order_id  WooCommerce order ID.
	 * @param int $refund_id WooCommerce refund ID.
	 * @param int $attempt   Zero-based attempt number, for the log only.
	 * @return bool True when the failure is transient and the job should be retried.
	 */
	public function process_credit_memo_refund( int $order_id, int $refund_id, int $attempt = 0 ): bool {
		$this->last_credit_memo_error = '';
		try {
			$this->init_clients();
			if ( null === $this->api_client ) {
				TMWNI_Settings::write_log_to_db( '0', $order_id, 'refund-add', sprintf( 'Refund %d on WooCommerce Order ID = %d was not sent to NetSuite: the connector client is not available (SOAP mode does not use the Credit Memo strategy).', $refund_id, $order_id ) );
				$this->last_credit_memo_error = 'The connector client is not available.';
				return false;
			}
			$result = $this->api_client->create_credit_memo_refund( $order_id, $refund_id );
		} catch ( \Throwable $e ) {
			$this->last_credit_memo_error = $e->getMessage();
			TMWNI_Settings::write_log_to_db( '0', $order_id, 'refund-add', sprintf( 'Refund %d on WooCommerce Order ID = %d failed unexpectedly (attempt %d): %s', $refund_id, $order_id, $attempt + 1, $e->getMessage() ) );
			return true;
		}

		if ( empty( $result['log'] ) ) {
			// The chain must always say something; an empty result is a bug, not a success.
			TMWNI_Settings::write_log_to_db( '0', $order_id, 'refund-add', sprintf( 'Refund %d on WooCommerce Order ID = %d finished without reporting what it did.', $refund_id, $order_id ) );
		}
		foreach ( (array) ( $result['log'] ?? [] ) as $row ) {
			TMWNI_Settings::write_log_to_db( (string) $row[0], $order_id, 'refund-add', (string) $row[1] );
		}

		$this->last_credit_memo_error = (string) ( $result['error'] ?? '' );
		return ! empty( $result['error'] ) && ! empty( $result['retryable'] );
	}

	public static function fetchNSRefundOrder() {
		if ( ! class_exists( 'OrderRefund', false ) ) {
			require_once TMWNI_DIR . 'inc/orderRefund.php';
		}
		OrderRefund::fetch_ns_refunds();
	}
	/**
	 * Adds data to the custom "new-data" column in "My Account > Orders".
	 *
	 * WC_Order $order the order object for the row
	 */
	public function tm_ns_my_orders_tracking_number( $order ) {
		$tracking_number = tm_ns_get_post_meta($order->get_id() , TMWNI_Settings::$ns_tracking_code);
		$tracking_number = ( !empty($tracking_number) ) ? $tracking_number : 'N/A';
		echo esc_html($tracking_number);
	}
	public function tm_ns_add_my_account_orders_column( $columns ) {
		$new_columns = array();
		foreach ($columns as $key => $name) {
			$new_columns[$key] = $name;
			if ('order-status' === $key) {
				$new_columns['tracking-number'] = __('Tracking Number', 'netsuite-integration-for-woocommerce');
			}
		}

		return $new_columns;
	}
}