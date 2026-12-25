<?php
/**
 * Action Scheduler integration: named hooks, paging parents, per-entity workers, dedupe, retries.
 *
 * Replaces WP_Background_Process for queues when Action Scheduler is available.
 *
 * Hooks (used across the plugin):
 * - tm_ns_sync_products: parent — pages NetSuite items, processes each page in-batch (same pattern as customer import)
 * - tm_ns_process_single_product: legacy worker — old per-item jobs only (item or ns_id in args)
 * - tm_ns_process_single_order: worker — one order to NetSuite
 * - tm_ns_process_single_refund: worker — one WooCommerce refund to NetSuite as Credit Memo + Customer Refund
 * - tm_ns_process_single_customer: worker — one customer to NetSuite
 * - tm_ns_sync_customers_import: parent — customer import paging
 * - tm_ns_manual_process_single_inventory: worker — one inventory SKU
 *
 * Recurring catalog timers (MYOB-style: as_schedule_recurring_action, interval from saved frequency):
 * - tmwni_recurring_product_sync
 * - tmwni_recurring_customer_import
 * - tmwni_recurring_inventory_sync
 * - tmwni_recurring_refund_fetch (NetSuite → Woo refunds, was WP-Cron hourly)
 * - tmwni_recurring_order_tracking (fulfillment / tracking poll, was WP-Cron hourly)
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers and runs NetSuite sync jobs via WooCommerce Action Scheduler.
 */
class TMWNI_Action_Scheduler {

	/**
	 * Whether hook callbacks were registered.
	 *
	 * @var bool
	 */
	private static $hooks_registered = false;

	/** Action Scheduler group slug (single group for all TMWNI actions). */
	public const GROUP = 'tmwni';

	public const HOOK_SYNC_PRODUCTS                   = 'tm_ns_sync_products';
	public const HOOK_SYNC_PRODUCTS_PAGE              = 'tm_ns_sync_products_page';
	public const HOOK_PROCESS_SINGLE_PRODUCT          = 'tm_ns_process_single_product';
	public const HOOK_PROCESS_SINGLE_ORDER            = 'tm_ns_process_single_order';
	public const HOOK_PROCESS_SINGLE_REFUND           = 'tm_ns_process_single_refund';
	public const HOOK_PROCESS_SINGLE_CUSTOMER         = 'tm_ns_process_single_customer';
	public const HOOK_SYNC_CUSTOMERS_IMPORT           = 'tm_ns_sync_customers_import';
	public const HOOK_MANUAL_PROCESS_SINGLE_INVENTORY = 'tm_ns_manual_process_single_inventory';
	public const HOOK_PROCESS_PRODUCT_IMAGE           = 'tm_ns_process_product_image';

	/** Single batched inventory/price catalog sync (manual UI or fallback; avoids per-SKU queue floods). */
	public const HOOK_INVENTORY_CATALOG_SYNC = 'tmwni_inventory_catalog_sync';

	/** Recurring triggers (replace WP-Cron for catalog sync when Action Scheduler is ready). */
	public const HOOK_RECURRING_PRODUCT_SYNC    = 'tmwni_recurring_product_sync';
	public const HOOK_RECURRING_CUSTOMER_IMPORT = 'tmwni_recurring_customer_import';
	public const HOOK_RECURRING_INVENTORY_SYNC  = 'tmwni_recurring_inventory_sync';
	public const HOOK_RECURRING_REFUND_FETCH    = 'tmwni_recurring_refund_fetch';
	public const HOOK_RECURRING_ORDER_TRACKING  = 'tmwni_recurring_order_tracking';

	/** Recurring safety net: re-queue orders that should have synced but have no NetSuite id. */
	public const HOOK_RECURRING_ORDER_RECONCILE = 'tmwni_recurring_order_reconcile';

	/** Daily housekeeping: drop log rows past the retention window. */
	public const HOOK_RECURRING_LOG_CLEANUP = 'tmwni_recurring_log_cleanup';

	/** Option key: hash of enabled flags + intervals to avoid redundant reschedule. */
	private const OPTION_RECURRING_CATALOG_HASH = 'tmwni_as_catalog_recurring_hash';

	/**
	 * What we last scheduled, per catalog hook, as 'on:<interval>' or 'off'.
	 *
	 * Replaces the single hash over all three hooks. One hash meant any change
	 * rebuilt every timer, and — worse — a hook that could not be scheduled
	 * left the hash saying "done" while the schedule stayed empty, so every
	 * subsequent request tried again.
	 */
	private const OPTION_RECURRING_CATALOG_STATE = 'tmwni_as_catalog_recurring_state';

	/** The same, for the refund, order-tracking and reconciliation timers. */
	private const OPTION_RECURRING_OPERATIONAL_STATE = 'tmwni_as_operational_recurring_state';

	/** Circuit breaker: reschedules allowed per window before pausing. */
	private const MAX_CATALOG_RESCHEDULES_PER_WINDOW = 12;
	private const CATALOG_RESCHEDULE_WINDOW          = 300;
	private const TRANSIENT_CATALOG_RESCHEDULE_COUNT  = 'tmwni_catalog_reschedule_count';
	private const TRANSIENT_CATALOG_RESCHEDULE_NOTICE = 'tmwni_catalog_reschedule_notice';
	private const TRANSIENT_OPERATIONAL_RESCHEDULE_COUNT  = 'tmwni_operational_reschedule_count';
	private const TRANSIENT_OPERATIONAL_RESCHEDULE_NOTICE = 'tmwni_operational_reschedule_notice';

	/** Option key: hash for refund pull + order tracking recurring jobs. */
	private const OPTION_RECURRING_OPERATIONAL_HASH = 'tmwni_as_operational_recurring_hash';

	/**
	 * Whether recurring catalog timers were synced this request.
	 *
	 * @var bool
	 */
	private static $recurring_catalog_sync_done = false;

	/**
	 * Whether recurring operational timers were synced this request.
	 *
	 * @var bool
	 */
	private static $recurring_operational_sync_done = false;

	/**
	 * Default page size for product parent fetch.
	 */
	public const DEFAULT_PRODUCT_PAGE_SIZE = 500;

	/**
	 * How long to keep manual customer import progress in transient.
	 */
	private const CUSTOMER_IMPORT_PROGRESS_TTL = 7200;

	/**
	 * How long to keep manual product import progress in transient.
	 */
	private const PRODUCT_IMPORT_PROGRESS_TTL = 7200;

	/**
	 * Read a transient's CURRENT database value, bypassing WordPress's
	 * per-request object cache.
	 *
	 * The parent import job (this class) sets the progress transient once at
	 * the start, then blocks for up to 300s inside trigger_push_sync() while
	 * Node.js POSTs many batches back to separate PHP-FPM requests, each of
	 * which increments the SAME transient. Those other requests correctly
	 * read/write the database, but this process's own non-persistent object
	 * cache still holds the stale value it cached at the start — so a normal
	 * get_transient() here would read pre-increment data and mark-complete
	 * would clobber all those increments back to zero. Read straight from
	 * $wpdb to see what the other processes actually wrote.
	 *
	 * @param string $key Transient name (without the `_transient_` prefix).
	 * @return array|false Decoded value, or false if missing/expired/malformed.
	 */
	private static function get_transient_fresh( string $key ) {
		global $wpdb;

		wp_cache_delete( '_transient_' . $key, 'options' );
		wp_cache_delete( '_transient_timeout_' . $key, 'options' );

		$timeout = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_timeout_' . $key ) );
		if ( null !== $timeout && (int) $timeout < time() ) {
			return false; // Expired — same contract as get_transient().
		}

		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_' . $key ) );
		if ( null === $raw ) {
			return false;
		}

		$data = maybe_unserialize( $raw );
		return is_array( $data ) ? $data : false;
	}

	/**
	 * Register callbacks (plugin bootstrap). Runs immediately, same as the original implementation
	 * (callbacks are registered even when scheduling is disabled via `tmwni_use_action_scheduler`).
	 */
	public static function register(): void {
		self::init();
	}

	/**
	 * Idempotent hook registration.
	 */
	public static function init(): void {
		if ( self::$hooks_registered ) {
			return;
		}
		self::register_hook_callbacks();
		self::register_recurring_catalog_bootstrap();
		self::$hooks_registered = true;
	}

	/**
	 * Reload plugin settings for this job and sync legacy globals (audit #39).
	 *
	 * @return void
	 */
	private static function bootstrap_job_context(): void {
		if ( function_exists( 'tmwni_bootstrap_async_job' ) ) {
			tmwni_bootstrap_async_job();
			return;
		}

		if ( class_exists( 'TMWNI_Plugin_Context', false ) ) {
			TMWNI_Plugin_Context::instance()->bootstrap_for_async_job();
			return;
		}

		if ( class_exists( 'TMWNI_Settings', false ) ) {
			$GLOBALS['TMWNI_OPTIONS'] = TMWNI_Settings::getTabSettings();
		}
	}

	/**
	 * Attach all Action Scheduler worker/parent callbacks.
	 */
	private static function register_hook_callbacks(): void {
		add_action( self::HOOK_SYNC_PRODUCTS, array( __CLASS__, 'sync_products_parent' ), 10, 1 );
		add_action( self::HOOK_SYNC_PRODUCTS_PAGE, array( __CLASS__, 'sync_products_page' ), 10, 1 );
		add_action( self::HOOK_PROCESS_SINGLE_PRODUCT, array( __CLASS__, 'process_single_product' ), 10, 1 );
		add_action( self::HOOK_PROCESS_PRODUCT_IMAGE, array( __CLASS__, 'process_product_image' ), 10, 1 );
		add_action( self::HOOK_PROCESS_SINGLE_ORDER, array( __CLASS__, 'process_single_order' ), 10, 1 );
		add_action( self::HOOK_PROCESS_SINGLE_REFUND, array( __CLASS__, 'process_single_refund' ), 10, 1 );
		add_action( self::HOOK_PROCESS_SINGLE_CUSTOMER, array( __CLASS__, 'process_single_customer' ), 10, 1 );
		add_action( self::HOOK_SYNC_CUSTOMERS_IMPORT, array( __CLASS__, 'sync_customers_import_parent' ), 10, 1 );
		add_action( self::HOOK_MANUAL_PROCESS_SINGLE_INVENTORY, array( __CLASS__, 'manual_process_single_inventory' ), 10, 1 );
		add_action( self::HOOK_INVENTORY_CATALOG_SYNC, array( __CLASS__, 'run_inventory_catalog_sync' ), 10, 1 );
		add_action( self::HOOK_RECURRING_PRODUCT_SYNC, array( __CLASS__, 'run_recurring_product_sync' ) );
		add_action( self::HOOK_RECURRING_CUSTOMER_IMPORT, array( __CLASS__, 'run_recurring_customer_import' ) );
		add_action( self::HOOK_RECURRING_INVENTORY_SYNC, array( __CLASS__, 'run_recurring_inventory_sync' ) );
		add_action( self::HOOK_RECURRING_REFUND_FETCH, array( __CLASS__, 'run_recurring_refund_fetch' ) );
		add_action( self::HOOK_RECURRING_ORDER_TRACKING, array( __CLASS__, 'run_recurring_order_tracking' ) );
		add_action( self::HOOK_RECURRING_ORDER_RECONCILE, array( __CLASS__, 'run_recurring_order_reconcile' ) );
		add_action( self::HOOK_RECURRING_LOG_CLEANUP, array( __CLASS__, 'run_recurring_log_cleanup' ) );

		// Belt-and-suspenders for kick_queue_runner(): rather than relying on
		// every individual as_schedule_*() call site remembering to kick the
		// runner (easy to add a new scheduling path later and forget — this
		// plugin has multiple: manual imports, recurring catalog timers,
		// operational timers, retries), hook Action Scheduler's own "a new
		// action was just stored" event and kick unconditionally. Cheap to
		// call often — maybe_dispatch() already no-ops when nothing is due.
		add_action( 'action_scheduler_stored_action', array( __CLASS__, 'kick_queue_runner' ) );
	}

	/**
	 * Bootstrap recurring catalog jobs (WooCommerce / Action Scheduler lifecycle), MYOB-style.
	 */
	private static function register_recurring_catalog_bootstrap(): void {
		add_action( 'action_scheduler_init', array( __CLASS__, 'sync_recurring_catalog_crons' ), 25 );
		add_action( 'woocommerce_loaded', array( __CLASS__, 'sync_recurring_catalog_crons' ), 99 );
		add_action( 'init', array( __CLASS__, 'sync_recurring_catalog_crons' ), 99 );

		add_action( 'action_scheduler_init', array( __CLASS__, 'sync_recurring_operational_crons' ), 26 );
		add_action( 'woocommerce_loaded', array( __CLASS__, 'sync_recurring_operational_crons' ), 100 );
		add_action( 'init', array( __CLASS__, 'sync_recurring_operational_crons' ), 100 );
		// After all init hooks (and AS store) are ready: fix missing rows if an earlier sync exited too early.
		add_action( 'init', array( __CLASS__, 'repair_recurring_operational_if_missing' ), 999 );

		// Log housekeeping is scheduled on its own rather than through the
		// operational state machine above: it has no merchant-set interval, so
		// there is nothing for a settings hash to invalidate, and it must keep
		// running on a store whose NetSuite credentials have gone stale -- that
		// is exactly when the log table is growing fastest.
		add_action( 'init', array( __CLASS__, 'ensure_log_cleanup_scheduled' ), 1000 );

		if ( class_exists( 'TMWNI_Settings', false ) ) {
			$tab_keys = array(
				TMWNI_Settings::get_tab_option_key( 'product_import_settings' ),
				TMWNI_Settings::get_tab_option_key( 'customer_settings' ),
				TMWNI_Settings::get_tab_option_key( 'inventory_settings' ),
			);
			foreach ( $tab_keys as $opt_name ) {
				add_action( 'update_option_' . $opt_name, array( __CLASS__, 'on_catalog_settings_updated' ), 10, 0 );
			}

			$order_sub_tabs = array( 'general_settings', 'line_item_settings', 'refund_settings', 'fulfillment_settings' );
			foreach ( $order_sub_tabs as $sub ) {
				$opt_name = TMWNI_Settings::get_tab_option_key( 'order_settings', $sub );
				add_action( 'update_option_' . $opt_name, array( __CLASS__, 'on_operational_settings_updated' ), 10, 0 );
			}
		}
	}

	/**
	 * Invalidate operational recurring hash and re-sync after order settings save.
	 */
	public static function on_operational_settings_updated(): void {
		delete_option( self::OPTION_RECURRING_OPERATIONAL_STATE );
		delete_option( self::OPTION_RECURRING_OPERATIONAL_HASH );

		// A deliberate settings save is not the runaway the breaker guards
		// against, and must not be refused because of earlier churn.
		delete_transient( self::TRANSIENT_OPERATIONAL_RESCHEDULE_COUNT );
		self::$recurring_operational_sync_done = false;
		self::bootstrap_job_context();
		self::sync_recurring_operational_crons();
	}

	/**
	 * Ensure refund fetch + order tracking recurring actions match settings (replaces WP-Cron hourly hooks).
	 */
	public static function sync_recurring_operational_crons(): void {
		if ( self::$recurring_operational_sync_done ) {
			return;
		}

		if ( ! self::uses_action_scheduler_for_catalog_cron() ) {
			return;
		}

		if ( ! self::is_action_scheduler_initialized() ) {
			return;
		}

		self::bootstrap_job_context();
		$TMWNI_OPTIONS = function_exists( 'tmwni_options' ) ? tmwni_options() : TMWNI_Settings::getTabSettings();

		// Settings did not load in this request. Do nothing rather than read
		// every timer as disabled and cancel it — see settings_look_loaded().
		if ( ! self::settings_look_loaded( (array) $TMWNI_OPTIONS ) ) {
			return;
		}

		if ( ! TMWNI_Settings::areCredentialsDefined() ) {
			self::unschedule_all_recurring_operational_actions();
			self::$recurring_operational_sync_done = true;
			return;
		}

		$state = self::build_recurring_operational_state( $TMWNI_OPTIONS );

		// Per hook, exactly as the catalog timers do. A merchant reported these
		// two hooks being created and cancelled within the same second, over and
		// over, with the scheduled time always sixty seconds out — the signature
		// of this function cancelling all three and rebuilding them on every
		// request. The catalog scheduler had the identical fault.
		$applied = (array) get_option( self::OPTION_RECURRING_OPERATIONAL_STATE, array() );

		$work = self::hooks_needing_work( $state, $applied, self::operational_hook_map() );
		if ( empty( $work ) ) {
			self::$recurring_operational_sync_done = true;
			return;
		}

		// See sync_recurring_catalog_crons(): single-flight lock prevents concurrent
		// requests from churning create→cancel pairs in the Action Scheduler log.
		$lock_key = 'tmwni_reschedule_operational_lock';
		if ( get_transient( $lock_key ) ) {
			return;
		}
		set_transient( $lock_key, 1, 30 );

		try {
			if ( ! self::reschedule_allowed( self::TRANSIENT_OPERATIONAL_RESCHEDULE_COUNT, self::TRANSIENT_OPERATIONAL_RESCHEDULE_NOTICE, 'operational' ) ) {
				return;
			}

			$hooks = self::operational_hook_map();
			foreach ( $work as $key => $reason ) {
				self::reconcile_hook( $key, $hooks[ $key ], $state[ $key ], $reason, $applied );
			}

			update_option( self::OPTION_RECURRING_OPERATIONAL_STATE, $applied, false );
			delete_option( self::OPTION_RECURRING_OPERATIONAL_HASH );

			self::$recurring_operational_sync_done = true;
		} finally {
			delete_transient( $lock_key );
		}
	}

	/**
	 * The refund, order-tracking and reconciliation timers.
	 *
	 * @return array<string, string> Hook key => Action Scheduler hook name.
	 */
	private static function operational_hook_map(): array {
		return array(
			'refund'    => self::HOOK_RECURRING_REFUND_FETCH,
			'tracking'  => self::HOOK_RECURRING_ORDER_TRACKING,
			'reconcile' => self::HOOK_RECURRING_ORDER_RECONCILE,
		);
	}

	/**
	 * Whether the settings array we were handed is real.
	 *
	 * This is the guard the reschedule loop needed. Both sync passes derive
	 * "is this timer enabled" from the options array, and an empty or partial
	 * array makes every answer "no" — indistinguishable from a merchant who
	 * genuinely turned everything off. The code then cancels live timers, and
	 * the next request with a fully loaded context recreates them. One cancel
	 * and one create every few minutes, for ever, with nothing obviously wrong
	 * in either request.
	 *
	 * Absence of evidence is not evidence of absence. If none of the keys these
	 * decisions depend on is even present, we cannot tell what the merchant
	 * wants, and the only safe answer is to change nothing.
	 *
	 * A merchant who really has disabled everything still has these keys, set
	 * to a falsy value — saving the settings screen writes them all. So key
	 * presence distinguishes "switched off" from "not loaded", which is exactly
	 * the distinction that was missing.
	 *
	 * @param array<string, mixed> $options Options as handed to the state builders.
	 */
	private static function settings_look_loaded( array $options ): bool {
		if ( empty( $options ) ) {
			return false;
		}

		$expected = array(
			'enableProductSync', 'enable_customer_import', 'enableInventorySync',
			'enablePriceSync', 'enableOrderSync', 'enableFulfilmentSync',
			'refund_order_ns_to_woo', 'ns_order_tracking_email', 'ns_order_auto_complete',
		);

		foreach ( $expected as $key ) {
			if ( array_key_exists( $key, $options ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build enabled flags and intervals for refund pull and order tracking crons.
	 *
	 * @param array<string, mixed> $options Merged TMWNI options.
	 * @return array<string, array{enabled: bool, interval: int}>
	 */
	private static function build_recurring_operational_state( array $options ): array {
		// Do not rely on empty(): booleans and some stored formats must go through is_enabled().
		$refund_enabled = TMWNI_Settings::is_enabled( $options['refund_order_ns_to_woo'] ?? null );

		$tracking_enabled = ( ! empty( $options['enableFulfilmentSync'] ) && TMWNI_Settings::is_enabled( $options['enableFulfilmentSync'] ) )
			|| ( ! empty( $options['ns_order_tracking_email'] ) && TMWNI_Settings::is_enabled( $options['ns_order_tracking_email'] ) )
			|| ( ! empty( $options['ns_order_auto_complete'] ) && TMWNI_Settings::is_enabled( $options['ns_order_auto_complete'] ) );

		// Order reconciliation runs whenever order sync is enabled (Woo -> NetSuite).
		$reconcile_enabled = ! empty( $options['enableOrderSync'] ) && TMWNI_Settings::is_enabled( $options['enableOrderSync'] );

		return array(
			'refund'    => array(
				'enabled'  => $refund_enabled,
				'interval' => (int) HOUR_IN_SECONDS,
			),
			'tracking'  => array(
				'enabled'  => $tracking_enabled,
				'interval' => (int) HOUR_IN_SECONDS,
			),
			'reconcile' => array(
				'enabled'  => $reconcile_enabled,
				'interval' => (int) HOUR_IN_SECONDS,
			),
		);
	}


	/**
	 * Last-chance repair: if refund/tracking are enabled but no AS row exists, reset the operational hash and re-sync.
	 * Catches hook-order issues and arg-mismatch false negatives from earlier in the same request.
	 */
	public static function repair_recurring_operational_if_missing(): void {
		if ( ! self::uses_action_scheduler_for_catalog_cron() || ! self::is_action_scheduler_initialized() ) {
			return;
		}
		if ( ! class_exists( 'TMWNI_Settings', false ) ) {
			return;
		}

		self::bootstrap_job_context();
		$opts = function_exists( 'tmwni_options' ) ? tmwni_options() : TMWNI_Settings::getTabSettings();

		if ( ! TMWNI_Settings::areCredentialsDefined() ) {
			return;
		}

		$state   = self::build_recurring_operational_state( $opts );
		$missing = false;

		if ( ! empty( $state['refund']['enabled'] ) && (int) $state['refund']['interval'] >= 60 ) {
			if ( ! function_exists( 'as_next_scheduled_action' ) || ! as_next_scheduled_action( self::HOOK_RECURRING_REFUND_FETCH, null, self::GROUP ) ) {
				$missing = true;
			}
		}
		if ( ! empty( $state['tracking']['enabled'] ) && (int) $state['tracking']['interval'] >= 60 ) {
			if ( ! function_exists( 'as_next_scheduled_action' ) || ! as_next_scheduled_action( self::HOOK_RECURRING_ORDER_TRACKING, null, self::GROUP ) ) {
				$missing = true;
			}
		}
		if ( ! empty( $state['reconcile']['enabled'] ) && (int) $state['reconcile']['interval'] >= 60 ) {
			if ( ! function_exists( 'as_next_scheduled_action' ) || ! as_next_scheduled_action( self::HOOK_RECURRING_ORDER_RECONCILE, null, self::GROUP ) ) {
				$missing = true;
			}
		}

		if ( ! $missing ) {
			return;
		}

		// Deliberately does NOT clear the stored state. Doing so made every
		// repair rebuild all three hooks, and because this runs on init after
		// the sync pass, the two took turns undoing each other. sync() now sees
		// a missing hook by itself and creates only that one.
		self::$recurring_operational_sync_done = false;
		self::sync_recurring_operational_crons();
	}

	private static function unschedule_all_recurring_operational_actions(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_RECURRING_REFUND_FETCH, null, self::GROUP );
			as_unschedule_all_actions( self::HOOK_RECURRING_ORDER_TRACKING, null, self::GROUP );
			as_unschedule_all_actions( self::HOOK_RECURRING_ORDER_RECONCILE, null, self::GROUP );
		}
		delete_option( self::OPTION_RECURRING_OPERATIONAL_STATE );
		delete_option( self::OPTION_RECURRING_OPERATIONAL_HASH );
	}

	/**
	 * Make sure the daily log sweep is on the schedule.
	 *
	 * Cheap to call on every request: as_next_scheduled_action() is a single
	 * indexed lookup, and nothing is created when a row already exists.
	 */
	public static function ensure_log_cleanup_scheduled(): void {
		if ( ! self::is_action_scheduler_initialized() ) {
			return;
		}
		if ( ! function_exists( 'as_next_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( as_next_scheduled_action( self::HOOK_RECURRING_LOG_CLEANUP, null, self::GROUP ) ) {
			return;
		}

		// First run an hour out, so a bulk activation across many sites does
		// not have every one of them sweeping at the same moment.
		as_schedule_recurring_action(
			time() + HOUR_IN_SECONDS,
			DAY_IN_SECONDS,
			self::HOOK_RECURRING_LOG_CLEANUP,
			array(),
			self::GROUP
		);
	}

	/**
	 * Drop log rows past the retention window.
	 */
	public static function run_recurring_log_cleanup(): void {
		self::bootstrap_job_context();

		if ( ! class_exists( 'TMWNI_Settings', false ) ) {
			return;
		}

		TMWNI_Settings::prune_logs();
	}

	public static function run_recurring_refund_fetch(): void {
		self::bootstrap_job_context();
		if ( ! class_exists( 'TMWNI_Settings', false ) || ! TMWNI_Settings::areCredentialsDefined() ) {
			return;
		}
		if ( ! class_exists( 'OrderRefund', false ) ) {
			if ( ! defined( 'TMWNI_DIR' ) ) {
				return;
			}
			require_once TMWNI_DIR . 'inc/common.php';
			require_once TMWNI_DIR . 'inc/orderRefund.php';
		}
		// fetch_ns_refunds() is fully static and self-contained (it branches on
		// is_soap_mode() internally) — call it directly instead of routing
		// through TMWNI_Loader, which may not be loaded in this request context
		// (e.g. Action Scheduler's async worker) and would silently no-op here.
		OrderRefund::fetch_ns_refunds();
	}

	public static function run_recurring_order_tracking(): void {
		self::bootstrap_job_context();
		if ( ! class_exists( 'TMWNI_Settings', false ) || ! TMWNI_Settings::areCredentialsDefined() ) {
			return;
		}
		if ( ! class_exists( 'CommonIntegrationFunctions', false ) && defined( 'TMWNI_DIR' ) ) {
			require_once TMWNI_DIR . 'inc/common.php';
		}
		if ( ! class_exists( 'TMWNI_Loader', false ) ) {
			return;
		}
		TMWNI_Loader::getInstance()->fetchOrderTrackingInfo();
	}

	/**
	 * Recurring worker: re-queue orders that should have synced to NetSuite but
	 * are still missing their internal id (hourly safety net for missed syncs).
	 *
	 * Delegates entirely to {@see TMWNI_Loader::reconcile_unsynced_orders()} so
	 * the scan/batch/lock/logic lives in the order domain and is reusable.
	 */
	public static function run_recurring_order_reconcile(): void {
		self::bootstrap_job_context();

		if ( ! class_exists( 'TMWNI_Settings', false ) || ! TMWNI_Settings::areCredentialsDefined() ) {
			return;
		}

		$opts = function_exists( 'tmwni_options' ) ? tmwni_options() : TMWNI_Settings::getTabSettings();

		// Disabled: never reconcile, and remove the stale recurring action that fired this.
		if ( empty( $opts['enableOrderSync'] ) || ! TMWNI_Settings::is_enabled( $opts['enableOrderSync'] ) ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::HOOK_RECURRING_ORDER_RECONCILE, null, self::GROUP );
			}
			return;
		}

		if ( ! class_exists( 'TMWNI_Loader', false ) && defined( 'TMWNI_DIR' ) ) {
			require_once TMWNI_DIR . 'inc/loader.php';
		}
		if ( ! class_exists( 'TMWNI_Loader', false ) ) {
			return;
		}

		TMWNI_Loader::getInstance()->reconcile_unsynced_orders();
	}

	/**
	 * True when catalog timers should use Action Scheduler recurring actions (not WP-Cron).
	 */
	public static function uses_action_scheduler_for_catalog_cron(): bool {
		return self::is_available()
			&& function_exists( 'as_schedule_recurring_action' )
			&& function_exists( 'as_unschedule_all_actions' );
	}

	/**
	 * Whether the Action Scheduler store is ready to be written to.
	 *
	 * Deliberately calls ActionScheduler::is_initialized() with NO argument.
	 * Passing a function name makes Action Scheduler emit a _doing_it_wrong()
	 * notice when the store is not yet up — so this guard, whose entire purpose
	 * is to avoid touching Action Scheduler too early, was itself triggering the
	 * notice on every check. On a site with Query Monitor or a logging handler
	 * installed, that notice is expensive: one merchant measured ~3.5s added to
	 * checkout from the resulting backtrace capture.
	 *
	 * Called with no argument the method simply returns the boolean, which is
	 * all a guard ever needed.
	 */
	public static function is_action_scheduler_initialized(): bool {
		if ( ! class_exists( 'ActionScheduler', false ) || ! method_exists( 'ActionScheduler', 'is_initialized' ) ) {
			return true;
		}

		return (bool) ActionScheduler::is_initialized();
	}

	/**
	 * Force the next sync pass to re-evaluate recurring catalog actions (e.g. feature disabled).
	 */
	public static function invalidate_recurring_catalog_schedule(): void {
		delete_option( self::OPTION_RECURRING_CATALOG_STATE );
		delete_option( self::OPTION_RECURRING_CATALOG_HASH );
		self::$recurring_catalog_sync_done = false;
	}

	/**
	 * Invalidate recurring hash and re-sync after settings save.
	 */
	public static function on_catalog_settings_updated(): void {
		delete_option( self::OPTION_RECURRING_CATALOG_STATE );
		delete_option( self::OPTION_RECURRING_CATALOG_HASH );
		self::$recurring_catalog_sync_done = false;

		// A deliberate settings save is not the runaway this guards against,
		// and it must not be refused because of earlier churn.
		delete_transient( self::TRANSIENT_CATALOG_RESCHEDULE_COUNT );
		self::bootstrap_job_context();
		self::sync_recurring_catalog_crons();
	}

	/**
	 * Ensure recurring product / customer / inventory actions match saved frequencies (MYOB-style).
	 */
	public static function sync_recurring_catalog_crons(): void {
		if ( self::$recurring_catalog_sync_done ) {
			return;
		}

		if ( ! self::uses_action_scheduler_for_catalog_cron() ) {
			return;
		}

		if ( ! self::is_action_scheduler_initialized() ) {
			return;
		}

		self::bootstrap_job_context();
		$TMWNI_OPTIONS = function_exists( 'tmwni_options' ) ? tmwni_options() : TMWNI_Settings::getTabSettings();

		// As above: an unloaded settings array must not be read as "all off".
		if ( ! self::settings_look_loaded( (array) $TMWNI_OPTIONS ) ) {
			return;
		}

		if ( ! TMWNI_Settings::areCredentialsDefined() ) {
			self::unschedule_all_recurring_catalog_actions();
			self::$recurring_catalog_sync_done = true;
			return;
		}

		$state = self::build_recurring_catalog_state( $TMWNI_OPTIONS );

		// What we believe we scheduled last time, per hook. Compared one hook at
		// a time so that changing the product frequency does not cancel and
		// recreate the customer and inventory timers along with it.
		$applied = (array) get_option( self::OPTION_RECURRING_CATALOG_STATE, array() );

		$work = self::hooks_needing_work( $state, $applied, self::catalog_hook_map() );
		if ( empty( $work ) ) {
			self::$recurring_catalog_sync_done = true;
			return;
		}

		// Concurrency guard: a settings save fires this on the POST request while
		// admin-ajax/heartbeat and REST status polling can fire it again within the
		// same second. Without a lock, each request would cancel the others' freshly
		// created recurring action and create its own — flooding the Action Scheduler
		// log with create→cancel pairs. Only one request reschedules at a time.
		$lock_key = 'tmwni_reschedule_catalog_lock';
		if ( get_transient( $lock_key ) ) {
			return;
		}
		set_transient( $lock_key, 1, 30 );

		try {
			// Last line of defence. Everything below is written so that a hook
			// which is already correct is left alone, but if some condition we
			// have not thought of makes a hook look permanently wrong, this is
			// what stops it rescheduling on every request for ever. One site
			// generated 115,000 cancelled actions per hook that way, and took
			// its own store down with the database load.
			if ( ! self::reschedule_allowed( self::TRANSIENT_CATALOG_RESCHEDULE_COUNT, self::TRANSIENT_CATALOG_RESCHEDULE_NOTICE, 'catalog' ) ) {
				return;
			}

			foreach ( $work as $key => $reason ) {
				self::reconcile_hook( $key, self::catalog_hook_map()[ $key ], $state[ $key ], $reason, $applied );
			}

			update_option( self::OPTION_RECURRING_CATALOG_STATE, $applied, false );

			// Superseded by the per-hook state above. Removed rather than left
			// to rot, so a future reader is not misled by a stale value.
			delete_option( self::OPTION_RECURRING_CATALOG_HASH );

			self::$recurring_catalog_sync_done = true;
		} finally {
			delete_transient( $lock_key );
		}
	}

	/**
	 * Which catalog hooks are not in the state we want, and why.
	 *
	 * @param array<string, array{enabled: bool, interval: int}> $state   Desired.
	 * @param array<string, mixed>                               $applied What we last applied.
	 * @return array<string, string> hook key => 'changed' | 'missing' | 'unwanted'
	 */
	private static function hooks_needing_work( array $state, array $applied, array $hook_map ): array {
		$work = array();

		foreach ( $hook_map as $key => $hook ) {
			$wanted    = ! empty( $state[ $key ]['enabled'] ) && (int) $state[ $key ]['interval'] >= 60;
			$scheduled = function_exists( 'as_next_scheduled_action' )
				? (bool) as_next_scheduled_action( $hook, null, self::GROUP )
				: false;

			// The settings changed since we last applied them: this hook has to
			// be rebuilt, because Action Scheduler cannot change the interval of
			// an existing recurring action in place.
			$signature = self::hook_signature( $state[ $key ] );
			if ( ( $applied[ $key ] ?? null ) !== $signature ) {
				$work[ $key ] = 'changed';
				continue;
			}

			// Settings unchanged, but reality disagrees — the action was lost
			// (a cleanup, a failed creation, a manual cancellation). Create it
			// without disturbing anything else.
			if ( $wanted && ! $scheduled ) {
				$work[ $key ] = 'missing';
				continue;
			}

			// Settings unchanged and the hook should not be running, but it is.
			if ( ! $wanted && $scheduled ) {
				$work[ $key ] = 'unwanted';
			}
		}

		return $work;
	}

	/**
	 * Bring one catalog hook into line, and record what was applied.
	 *
	 * @param string                                 $key     Hook key.
	 * @param array{enabled: bool, interval: int}    $desired Desired state.
	 * @param string                                 $reason  Why this hook is being touched.
	 * @param array<string, mixed>                   $applied Applied-state map, updated by reference.
	 */
	private static function reconcile_hook( string $key, string $hook, array $desired, string $reason, array &$applied ): void {
		if ( '' === $hook ) {
			return;
		}

		$wanted = ! empty( $desired['enabled'] ) && (int) $desired['interval'] >= 60;

		// Only cancel when the schedule genuinely has to be rebuilt or stopped.
		// 'missing' deliberately does not cancel: there is nothing to cancel,
		// and calling it anyway is what turned a one-off repair into a loop.
		if ( 'changed' === $reason || 'unwanted' === $reason ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, null, self::GROUP );
			}
		}

		if ( ! $wanted ) {
			$applied[ $key ] = self::hook_signature( $desired );
			return;
		}

		// $unique = true (6th arg): Action Scheduler refuses to create a second
		// identical recurring action, so even overlapping requests can't duplicate.
		$action_id = as_schedule_recurring_action(
			time() + 60,
			(int) $desired['interval'],
			$hook,
			array(),
			self::GROUP,
			true
		);

		// Only record success. Saving the signature after a failed creation is
		// the bug that made this loop: the stored state would claim the hook was
		// handled while the schedule stayed empty, so every later request found
		// it missing and tried again.
		if ( $action_id || ( function_exists( 'as_next_scheduled_action' ) && as_next_scheduled_action( $hook, null, self::GROUP ) ) ) {
			$applied[ $key ] = self::hook_signature( $desired );
			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- scheduling failure; must surface regardless of WP_DEBUG.
		error_log(
			sprintf( 'TMWNI: could not schedule recurring action %s (interval %ds).', $hook, (int) $desired['interval'] )
		);
	}

	/**
	 * The product, customer and inventory timers.
	 *
	 * @return array<string, string> Hook key => Action Scheduler hook name.
	 */
	private static function catalog_hook_map(): array {
		return array(
			'product'   => self::HOOK_RECURRING_PRODUCT_SYNC,
			'customer'  => self::HOOK_RECURRING_CUSTOMER_IMPORT,
			'inventory' => self::HOOK_RECURRING_INVENTORY_SYNC,
		);
	}

	/**
	 * A hook's desired state reduced to a comparable string.
	 *
	 * @param array{enabled: bool, interval: int} $desired Desired state.
	 */
	private static function hook_signature( array $desired ): string {
		$enabled  = ! empty( $desired['enabled'] ) && (int) $desired['interval'] >= 60;
		return $enabled ? 'on:' . (int) $desired['interval'] : 'off';
	}

	/**
	 * Whether another reschedule is allowed right now.
	 *
	 * Rescheduling is rare in normal operation: a handful of times when settings
	 * are saved, and once after an action goes missing. A burst means something
	 * is wrong, and the useful response is to stop and say so rather than keep
	 * cancelling and recreating actions as fast as requests arrive.
	 */
	private static function reschedule_allowed( string $count_key, string $notice_key, string $label ): bool {
		$state = get_transient( $count_key );
		$now   = time();

		if ( ! is_array( $state ) || empty( $state['expires'] ) || $state['expires'] <= $now ) {
			$state = array( 'count' => 0, 'expires' => $now + self::CATALOG_RESCHEDULE_WINDOW );
		}

		$count = (int) $state['count'];

		if ( $count >= self::MAX_CATALOG_RESCHEDULES_PER_WINDOW ) {
			if ( ! get_transient( $notice_key ) ) {
				set_transient( $notice_key, 1, HOUR_IN_SECONDS );
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- runaway scheduling; must surface regardless of WP_DEBUG.
				error_log(
					sprintf(
						'TMWNI: recurring %s actions were rescheduled %d times in %d seconds — pausing to avoid a loop. '
						. 'Check the NetSuite credentials and sync frequencies.',
						$label,
						$count,
						self::CATALOG_RESCHEDULE_WINDOW
					)
				);
			}
			return false;
		}

		// Count and expiry live together in the stored value.
		//
		// Reading `_transient_timeout_` from the options table to preserve the
		// expiry returns nothing on any site with a persistent object cache,
		// because transients do not touch the options table there. The window
		// then restarted on every call — on exactly the busy sites this guard
		// exists for.
		++$state['count'];
		set_transient( $count_key, $state, max( 1, $state['expires'] - $now ) );

		return true;
	}


	/**
	 * Build enabled flags and intervals for product, customer, and inventory crons.
	 *
	 * @param array<string, mixed> $options Merged TMWNI options.
	 * @return array<string, array{enabled: bool, interval: int}>
	 */
	private static function build_recurring_catalog_state( array $options ): array {
		$product_enabled = ! empty( $options['enableProductSync'] ) && TMWNI_Settings::is_enabled( $options['enableProductSync'] );
		$product_freq    = ! empty( $options['productSyncFrequency'] ) ? strtolower( sanitize_text_field( (string) $options['productSyncFrequency'] ) ) : 'daily';

		$customer_enabled = ! empty( $options['enable_customer_import'] ) && TMWNI_Settings::is_enabled( $options['enable_customer_import'] );
		$customer_freq    = ! empty( $options['customer_import_frequency'] ) ? strtolower( sanitize_text_field( (string) $options['customer_import_frequency'] ) ) : 'hourly';

		$inventory_enabled = ( ! empty( $options['enableInventorySync'] ) && TMWNI_Settings::is_enabled( $options['enableInventorySync'] ) )
			|| ( ! empty( $options['enablePriceSync'] ) && TMWNI_Settings::is_enabled( $options['enablePriceSync'] ) );
		$inventory_freq    = ! empty( $options['inventorySyncFrequency'] ) ? strtolower( sanitize_text_field( (string) $options['inventorySyncFrequency'] ) ) : 'hourly';

		return array(
			'product'   => array(
				'enabled'  => $product_enabled,
				'interval' => function_exists( 'tmwni_get_interval_seconds_for_stored_frequency' ) ? tmwni_get_interval_seconds_for_stored_frequency( $product_freq ) : HOUR_IN_SECONDS,
			),
			'customer'  => array(
				'enabled'  => $customer_enabled,
				'interval' => function_exists( 'tmwni_get_interval_seconds_for_stored_frequency' ) ? tmwni_get_interval_seconds_for_stored_frequency( $customer_freq ) : HOUR_IN_SECONDS,
			),
			'inventory' => array(
				'enabled'  => $inventory_enabled,
				'interval' => function_exists( 'tmwni_get_interval_seconds_for_stored_frequency' ) ? tmwni_get_interval_seconds_for_stored_frequency( $inventory_freq ) : HOUR_IN_SECONDS,
			),
		);
	}

	private static function unschedule_all_recurring_catalog_actions(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_RECURRING_PRODUCT_SYNC, null, self::GROUP );
			as_unschedule_all_actions( self::HOOK_RECURRING_CUSTOMER_IMPORT, null, self::GROUP );
			as_unschedule_all_actions( self::HOOK_RECURRING_INVENTORY_SYNC, null, self::GROUP );
		}
		delete_option( self::OPTION_RECURRING_CATALOG_STATE );
		delete_option( self::OPTION_RECURRING_CATALOG_HASH );
	}

	public static function run_recurring_product_sync(): void {
		self::bootstrap_job_context();

		// Disabled: never sync, and remove the stale recurring action that fired this.
		$opts = function_exists( 'tmwni_options' ) ? tmwni_options() : TMWNI_Settings::getTabSettings();
		if ( empty( $opts['enableProductSync'] ) || ! TMWNI_Settings::is_enabled( $opts['enableProductSync'] ) ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::HOOK_RECURRING_PRODUCT_SYNC, null, self::GROUP );
			}
			return;
		}

		if ( ! class_exists( 'TMWNI_Product_Sync' ) ) {
			require_once TMWNI_DIR . 'inc/product-sync.php';
		}
		$sync = new TMWNI_Product_Sync();
		$sync->schedule_products_sync();
	}

	public static function run_recurring_customer_import(): void {
		self::bootstrap_job_context();

		// Disabled: never sync, and remove the stale recurring action that fired this.
		$opts = function_exists( 'tmwni_options' ) ? tmwni_options() : TMWNI_Settings::getTabSettings();
		if ( empty( $opts['enable_customer_import'] ) || ! TMWNI_Settings::is_enabled( $opts['enable_customer_import'] ) ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::HOOK_RECURRING_CUSTOMER_IMPORT, null, self::GROUP );
			}
			return;
		}

		if ( ! class_exists( 'TMWNI_Customer_Import' ) ) {
			require_once TMWNI_DIR . 'inc/customer_import.php';
		}
		$import = new TMWNI_Customer_Import();
		$import->schedule_customer_import_sync();
	}

	public static function run_recurring_inventory_sync(): void {
		self::bootstrap_job_context();

		$opts         = function_exists( 'tmwni_options' ) ? tmwni_options() : TMWNI_Settings::getTabSettings();
		$inventory_on = ! empty( $opts['enableInventorySync'] ) && TMWNI_Settings::is_enabled( $opts['enableInventorySync'] );
		$price_on     = ! empty( $opts['enablePriceSync'] ) && TMWNI_Settings::is_enabled( $opts['enablePriceSync'] );

		if ( ! $inventory_on && ! $price_on ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::HOOK_RECURRING_INVENTORY_SYNC, null, self::GROUP );
			}
			return;
		}

		$lock_key = 'tmwni_recurring_inventory_sync_lock';
		if ( get_transient( $lock_key ) ) {
			return;
		}
		set_transient( $lock_key, 1, 2 * HOUR_IN_SECONDS );

		try {
			self::run_inventory_catalog_sync( array( 'manual' => false ) );
		} finally {
			delete_transient( $lock_key );
		}
	}

	/**
	 * Run one full inventory/price catalog sync (batched SuiteQL), used by recurring + manual AS queue.
	 *
	 * @param array{manual?: bool} $args When manual is true, updates progress counters for the admin UI.
	 */
	public static function run_inventory_catalog_sync( array $args = array() ): void {
		self::bootstrap_job_context();

		if ( ! defined( 'TMWNI_DIR' ) ) {
			return;
		}

		require_once TMWNI_DIR . 'inc/inventory.php';

		if ( ! function_exists( 'tmwni_inventory_run_catalog_sync' ) ) {
			return;
		}

		$manual = ! empty( $args['manual'] );
		tmwni_inventory_run_catalog_sync( $manual );
	}

	/**
	 * Whether Action Scheduler should be used for scheduling (functions exist + optional filter).
	 */
	public static function is_available(): bool {
		if ( ! (bool) apply_filters( 'tmwni_use_action_scheduler', true ) ) {
			return false;
		}
		return function_exists( 'as_schedule_single_action' ) && function_exists( 'as_next_scheduled_action' );
	}

	/**
	 * Trigger Action Scheduler's near-instant async queue runner directly,
	 * bypassing its own auto-dispatch gate.
	 *
	 * Action Scheduler normally starts processing a freshly-queued action
	 * within seconds via a background HTTP request fired on the 'shutdown'
	 * hook of an admin page load — but only when `is_admin()` is true at that
	 * point. A REST API request (which is how every "Import now" button in
	 * this plugin's React UI actually queues a job) does not run inside an
	 * admin-page request, so that auto-dispatch never fires, and the job would
	 * otherwise just sit there until some unrelated later wp-admin page load
	 * or the much slower hourly WP-Cron fallback happens to pick it up.
	 * Calling this right after queuing gets the same near-instant behavior
	 * regardless of what triggered the queue.
	 */
	public static function kick_queue_runner(): void {
		if ( ! class_exists( 'ActionScheduler_AsyncRequest_QueueRunner', false ) || ! class_exists( 'ActionScheduler_Store', false ) ) {
			return;
		}
		try {
			( new \ActionScheduler_AsyncRequest_QueueRunner( \ActionScheduler_Store::instance() ) )->maybe_dispatch();
		} catch ( \Throwable $e ) {
			// Best-effort — the WP-Cron fallback still picks this up eventually.
			self::log( 'warning', '[TMWNI] kick_queue_runner failed: ' . $e->getMessage() );
		}
	}

	/**
	 * WooCommerce logger instance when available.
	 *
	 * @return \WC_Logger|null
	 */
	public static function get_logger() {
		return function_exists( 'wc_get_logger' ) ? wc_get_logger() : null;
	}

	/**
	 * Log worker failures: always one PHP `error_log()` (same as before this refactor).
	 * When WooCommerce logger exists, also records the same message there (optional duplicate sink).
	 *
	 * @param string               $level   e.g. 'error'.
	 * @param string               $message Full log line.
	 * @param array<string, mixed> $context Extra fields for WC logger only.
	 */
	public static function log( $level, $message, array $context = array() ) {
		$logger = self::get_logger();
		if ( $logger ) {
			$logger->log( $level, $message, array_merge( array( 'source' => 'tmwni-action-scheduler' ), $context ) );
		}
		error_log( $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound
	}

	/**
	 * Schedule the main product sync action if not already queued.
	 *
	 * @param array $args Optional args (limit/offset/run_id).
	 */
	public static function maybe_schedule_product_sync( array $args = array() ): bool {
		if ( ! self::is_available() ) {
			return false;
		}

		$existing = as_next_scheduled_action( self::HOOK_SYNC_PRODUCTS, null, self::GROUP );
		if ( $existing ) {
			return false;
		}

		$defaults = array(
			'limit'  => self::DEFAULT_PRODUCT_PAGE_SIZE,
			'offset' => 0,
			'run_id' => gmdate( 'YmdHis' ),
		);
		$args     = array_merge( $defaults, $args );

		as_schedule_single_action( time(), self::HOOK_SYNC_PRODUCTS, array( $args ), self::GROUP, true );
		self::kick_queue_runner();
		return true;
	}

	/**
	 * Schedule the main customer import sync action if not already queued.
	 *
	 * @param array $args Optional args (limit/offset/run_id).
	 */
	public static function maybe_schedule_customer_import_sync( array $args = array() ): bool {
		if ( ! self::is_available() ) {
			return false;
		}
		$existing = as_next_scheduled_action( self::HOOK_SYNC_CUSTOMERS_IMPORT, null, self::GROUP );
		if ( $existing ) {
			return false;
		}
		$defaults = array(
			'limit'  => 500,
			'offset' => 0,
			'run_id' => gmdate( 'YmdHis' ),
		);
		$args     = array_merge( $defaults, $args );
		as_schedule_single_action( time(), self::HOOK_SYNC_CUSTOMERS_IMPORT, array( $args ), self::GROUP, true );
		self::kick_queue_runner();
		return true;
	}

	// --- Product sync ---

	/**
	 * Parent action: fetch one SuiteQL page and import all rows in this run (same pattern as {@see self::sync_customers_import_parent}).
	 * Avoids per-product Action Scheduler jobs (8k JSON args limit on large item payloads).
	 *
	 * @param array $args limit/offset/run_id.
	 * @throws \Exception Mark action failed if the batch throws.
	 */
	/** Transient holding the id of the product import that is currently running. */
	private const PRODUCT_IMPORT_LOCK = 'tmwni_product_import_lock';

	/** How long the lock survives without being refreshed. */
	private const PRODUCT_IMPORT_LOCK_TTL = 900;

	/**
	 * Take the product-import lock, or report that another run holds it.
	 *
	 * A full catalogue import takes far longer than the gap between recurring
	 * runs, so without this the hourly job starts on top of the one still
	 * working. Two runs both begin at offset 0 and import the same items at the
	 * same time; neither sees the other's products through
	 * wc_get_product_id_by_sku() in time, and both create one. The result is a
	 * WooCommerce catalogue with duplicate SKUs — observed on the test store,
	 * which grew from 3,741 products to 8,160 with 115 duplicated SKUs, each
	 * pair sharing a NetSuite internal id and created in the same second.
	 *
	 * The lock is per run, not per action, so it keeps covering the run while
	 * its remaining pages are handed from action to action.
	 *
	 * @param string $run_id Run taking the lock.
	 * @return bool False when a different run already holds it.
	 */
	private static function claim_product_import_lock( string $run_id ): bool {
		$holder = get_transient( self::PRODUCT_IMPORT_LOCK );

		if ( is_string( $holder ) && '' !== $holder && $holder !== $run_id ) {
			return false;
		}

		set_transient( self::PRODUCT_IMPORT_LOCK, $run_id, self::PRODUCT_IMPORT_LOCK_TTL );
		return true;
	}

	/**
	 * Push the lock's expiry out while a run is still making progress.
	 *
	 * @param string $run_id Run holding the lock.
	 */
	private static function refresh_product_import_lock( string $run_id ): void {
		set_transient( self::PRODUCT_IMPORT_LOCK, $run_id, self::PRODUCT_IMPORT_LOCK_TTL );
	}

	/**
	 * Release the lock, but only if this run still holds it.
	 *
	 * @param string $run_id Run releasing the lock.
	 */
	private static function release_product_import_lock( string $run_id ): void {
		$holder = get_transient( self::PRODUCT_IMPORT_LOCK );
		if ( ! is_string( $holder ) || $holder === $run_id || '' === $holder ) {
			delete_transient( self::PRODUCT_IMPORT_LOCK );
		}
	}

	public static function sync_products_parent( array $args ): void {
		self::bootstrap_job_context();
		if ( ! class_exists( 'TMWNI_Product_Sync' ) ) {
			require_once TMWNI_DIR . 'inc/product-sync.php';
		}

		$limit  = isset( $args['limit'] ) ? max( 1, (int) $args['limit'] ) : self::DEFAULT_PRODUCT_PAGE_SIZE;
		$run_id = isset( $args['run_id'] ) ? sanitize_text_field( (string) $args['run_id'] ) : gmdate( 'YmdHis' );

		// Another import is already working. Starting a second one duplicates
		// products, so stand down and let the running one finish; the recurring
		// schedule will come round again.
		if ( ! self::claim_product_import_lock( $run_id ) ) {
			TMWNI_Settings::write_log_to_db(
				'1',
				0,
				'product-sync',
				'A product import is already running, so this run was skipped. Running two at once creates duplicate products.'
			);
			return;
		}

		self::init_product_import_progress( $run_id );

		if ( TMWNI_Product_Sync::is_import_only_modified_enabled() ) {
			TMWNI_Product_Sync::capture_import_run_watermark( $run_id );
		}

		// Push architecture: one call triggers Node.js to fetch all NS pages and push
		// each batch directly to the WP REST receiver, which writes products into WooCommerce.
		try {
			$ok = TMWNI_Product_Sync::trigger_push_sync( array( 'limit' => $limit, 'run_id' => $run_id ) );
		} catch ( \Throwable $e ) {
			self::log(
				'error',
				sprintf( '[TMWNI] product push sync failed run_id=%s msg=%s', $run_id, $e->getMessage() ),
				array( 'run_id' => $run_id )
			);
			self::release_product_import_lock( $run_id );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is consumed by Action Scheduler logs, not rendered as HTML; escaped anyway.
			throw new \Exception( esc_html( $e->getMessage() ), (int) $e->getCode() );
		}

		if ( ! $ok ) {
			self::log( 'error', sprintf( '[TMWNI] product push sync returned false run_id=%s', $run_id ), array( 'run_id' => $run_id ) );
			self::release_product_import_lock( $run_id );
			throw new \Exception( 'Product push sync failed — check Node.js connector logs.' );
		}

		// A pull that ran out of time queued its remaining pages. The run is
		// still in flight, so neither the watermark nor the progress bar may be
		// completed here — the follow-up action does both when it finishes. The
		// lock stays held, because the run is not over.
		if ( TMWNI_Product_Sync::pull_was_deferred() ) {
			self::refresh_product_import_lock( $run_id );
			return;
		}

		if ( TMWNI_Product_Sync::is_import_only_modified_enabled() ) {
			TMWNI_Product_Sync::update_last_sync_timestamp( $run_id );
		}
		self::mark_product_import_progress_complete( $run_id );
		self::release_product_import_lock( $run_id );
	}

	/**
	 * Import one stretch of a product pull, then either queue the next stretch
	 * or finish the run.
	 *
	 * @param array $args { options: array, offset: int }.
	 * @return void
	 */
	public static function sync_products_page( array $args ): void {
		self::bootstrap_job_context();
		if ( ! class_exists( 'TMWNI_Product_Sync' ) ) {
			require_once TMWNI_DIR . 'inc/product-sync.php';
		}

		$options = isset( $args['options'] ) && is_array( $args['options'] ) ? $args['options'] : array();
		$offset  = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
		$run_id  = isset( $options['run_id'] ) ? sanitize_text_field( (string) $options['run_id'] ) : '';

		self::refresh_product_import_lock( $run_id );

		$ok = TMWNI_Product_Sync::resume_pull_sync( $options, $offset );

		if ( ! $ok ) {
			// Let Action Scheduler retry this stretch. Retrying one page is the
			// whole point of the split: the earlier pages stay imported.
			self::log(
				'error',
				sprintf( '[TMWNI] product pull page failed run_id=%1$s offset=%2$d', $run_id, $offset ),
				array( 'run_id' => $run_id )
			);
			TMWNI_Settings::write_log_to_db(
				'0',
				0,
				'product-sync',
				sprintf( 'Product import failed while fetching the page starting at %1$d. Earlier pages are already imported; this page will be retried.', $offset )
			);
			self::release_product_import_lock( $run_id );
			throw new \Exception( 'Product pull page failed — check Node.js connector logs.' );
		}

		if ( TMWNI_Product_Sync::pull_was_deferred() ) {
			self::refresh_product_import_lock( $run_id );
			return;
		}

		if ( TMWNI_Product_Sync::is_import_only_modified_enabled() ) {
			TMWNI_Product_Sync::update_last_sync_timestamp( $run_id );
		}
		self::mark_product_import_progress_complete( $run_id );
		self::release_product_import_lock( $run_id );
	}

	/**
	 * Queue one stretch of a product pull.
	 *
	 * @param array $options Options the run started with.
	 * @param int   $offset  Offset the stretch starts at.
	 * @return bool
	 */
	public static function schedule_product_pull_page( array $options, int $offset ): bool {
		if ( ! self::is_available() ) {
			return false;
		}

		as_schedule_single_action(
			time(),
			self::HOOK_SYNC_PRODUCTS_PAGE,
			array(
				array(
					'options' => $options,
					'offset'  => max( 0, $offset ),
				),
			),
			self::GROUP,
			false
		);

		return true;
	}

	/**
	 * Read manual product import progress by run ID.
	 *
	 * @param string $run_id Run identifier.
	 * @return array{created:int,updated:int,completed:bool}
	 */
	public static function get_product_import_progress( string $run_id ): array {
		$run_id = sanitize_text_field( $run_id );
		if ( '' === $run_id ) {
			return array( 'created' => 0, 'updated' => 0, 'completed' => false );
		}
		$data = get_transient( 'tmwni_product_import_progress_' . $run_id );
		if ( ! is_array( $data ) ) {
			return array( 'created' => 0, 'updated' => 0, 'completed' => false );
		}
		return array(
			'created'   => isset( $data['created'] ) ? (int) $data['created'] : 0,
			'updated'   => isset( $data['updated'] ) ? (int) $data['updated'] : 0,
			'completed' => ! empty( $data['completed'] ),
		);
	}

	/**
	 * Initialize run-level product import progress tracker.
	 *
	 * @param string $run_id Run identifier.
	 * @return void
	 */
	private static function init_product_import_progress( string $run_id ): void {
		$run_id = sanitize_text_field( $run_id );
		if ( '' === $run_id ) {
			return;
		}
		$key      = 'tmwni_product_import_progress_' . $run_id;
		$existing = get_transient( $key );
		if ( is_array( $existing ) ) {
			return;
		}

		if ( class_exists( 'TMWNI_Product_Sync', false ) && TMWNI_Product_Sync::is_import_only_modified_enabled() ) {
			TMWNI_Product_Sync::capture_import_run_watermark( $run_id );
		}

		set_transient(
			$key,
			array(
				'created'   => 0,
				'updated'   => 0,
				'completed' => false,
			),
			self::PRODUCT_IMPORT_PROGRESS_TTL
		);
	}

	/**
	 * Increment run-level product import counters.
	 *
	 * @param string $run_id Run identifier.
	 * @param int    $created_delta Number of created products in current batch.
	 * @param int    $updated_delta Number of updated products in current batch.
	 * @return void
	 */
	public static function increment_product_import_progress( string $run_id, int $created_delta, int $updated_delta ): void {
		$run_id = sanitize_text_field( $run_id );
		if ( '' === $run_id ) {
			return;
		}
		$key  = 'tmwni_product_import_progress_' . $run_id;
		$data = get_transient( $key );
		if ( ! is_array( $data ) ) {
			$data = array(
				'created'   => 0,
				'updated'   => 0,
				'completed' => false,
			);
		}
		$data['created']   = max( 0, (int) ( $data['created'] ?? 0 ) + $created_delta );
		$data['updated']   = max( 0, (int) ( $data['updated'] ?? 0 ) + $updated_delta );
		$data['completed'] = false;
		set_transient( $key, $data, self::PRODUCT_IMPORT_PROGRESS_TTL );
	}

	/**
	 * Mark run-level product import progress complete.
	 *
	 * @param string $run_id Run identifier.
	 * @return void
	 */
	private static function mark_product_import_progress_complete( string $run_id ): void {
		$run_id = sanitize_text_field( $run_id );
		if ( '' === $run_id ) {
			return;
		}
		$key = 'tmwni_product_import_progress_' . $run_id;
		// Fresh DB read — other PHP-FPM requests incremented this transient
		// while this process was blocked inside trigger_push_sync().
		$data = self::get_transient_fresh( $key );
		if ( ! is_array( $data ) ) {
			$data = array(
				'created'   => 0,
				'updated'   => 0,
				'completed' => true,
			);
		} else {
			$data['completed'] = true;
		}
		set_transient( $key, $data, self::PRODUCT_IMPORT_PROGRESS_TTL );
	}

	/**
	 * Legacy worker: single product from old queued jobs (full row or ns_id-only). New sync uses batch parent only.
	 *
	 * @param array $args { item?, ns_id?, attempt }.
	 * @throws \Exception On failure after retries exhausted.
	 */
	public static function process_single_product( array $args ): void {
		self::bootstrap_job_context();
		if ( ! class_exists( 'TMWNI_Product_Sync' ) ) {
			require_once TMWNI_DIR . 'inc/product-sync.php';
		}

		$ns_id   = isset( $args['ns_id'] ) ? (string) $args['ns_id'] : '';
		$attempt = isset( $args['attempt'] ) ? (int) $args['attempt'] : 0;

		if ( ! empty( $args['item'] ) && is_array( $args['item'] ) ) {
			$item = $args['item'];
		} else {
			$item = TMWNI_Product_Sync::fetch_product_item_by_ns_id( $ns_id );
		}

		if ( empty( $item ) ) {
			self::log(
				'warning',
				sprintf( '[TMWNI] legacy product job skipped ns_id=%s', $ns_id ),
				array( 'ns_id' => $ns_id )
			);
			return;
		}

		try {
			$sync = new TMWNI_Product_Sync();
			$sync->dispatch_product_sync_process( array( $item ) );
		} catch ( \Throwable $e ) {
			$msg = sprintf( '[TMWNI] product job failed ns_id=%s attempt=%d msg=%s', $ns_id, $attempt, $e->getMessage() );
			self::log( 'error', $msg, array( 'ns_id' => $ns_id, 'attempt' => $attempt ) );

			if ( $attempt < TMWNI_Settings::get_queue_max_retries() && self::is_available() ) {
				$retry_args            = $args;
				$retry_args['attempt'] = $attempt + 1;
				as_schedule_single_action( time() + ( ( $attempt + 1 ) * TMWNI_Settings::get_queue_retry_delay_seconds() ), self::HOOK_PROCESS_SINGLE_PRODUCT, array( $retry_args ), self::GROUP, false );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is consumed by Action Scheduler logs, not rendered as HTML; escaped anyway.
			throw new \Exception( esc_html( $e->getMessage() ), (int) $e->getCode() );
		}
	}

	/**
	 * Download + attach one product image in the background.
	 *
	 * Split out from the main product-field sync so a slow/large NetSuite
	 * media download (up to 30s per image, per NetSuite's own file server)
	 * never runs on the synchronous connector→WordPress push path — with many
	 * products that push could otherwise exceed the connector's own request
	 * timeout, leaving the import progress tracker stuck "in progress" even
	 * though the actual product data had already synced successfully.
	 *
	 * @param array $args { product_id, ns_image_id, field_key: 'product_image'|'product_gallery_images' }.
	 */
	public static function process_product_image( array $args ): void {
		self::bootstrap_job_context();
		if ( ! class_exists( 'TMWNI_Product_Sync' ) ) {
			require_once TMWNI_DIR . 'inc/product-sync.php';
		}
		TMWNI_Product_Sync::process_queued_product_image( $args );
	}

	// --- Order / customer (Woo → NetSuite) ---

	/**
	 * Worker: process one order ID.
	 *
	 * @param array $args { order_id, attempt }.
	 * @throws \Exception
	 */
	public static function process_single_order( array $args ): void {
		self::bootstrap_job_context();
		$order_id = isset( $args['order_id'] ) ? (int) $args['order_id'] : 0;
		$attempt  = isset( $args['attempt'] ) ? (int) $args['attempt'] : 0;
		if ( $order_id <= 0 ) {
			return;
		}

		try {
			require_once TMWNI_DIR . 'inc/loader.php';
			$loader = TMWNI_Loader::getInstance();
			$loader->addNetsuiteOrder( $order_id );
		} catch ( \Throwable $e ) {
			$msg = sprintf( '[TMWNI] order job failed order_id=%d attempt=%d msg=%s', $order_id, $attempt, $e->getMessage() );
			self::log( 'error', $msg, array( 'order_id' => $order_id, 'attempt' => $attempt ) );

			if ( $attempt < TMWNI_Settings::get_queue_max_retries() && self::is_available() ) {
				$retry_args            = $args;
				$retry_args['attempt'] = $attempt + 1;
				as_schedule_single_action( time() + ( ( $attempt + 1 ) * TMWNI_Settings::get_queue_retry_delay_seconds() ), self::HOOK_PROCESS_SINGLE_ORDER, array( $retry_args ), self::GROUP, false );
			} else {
				self::record_failed_sync( 'order', $order_id, $e->getMessage() );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is consumed by Action Scheduler logs, not rendered as HTML; escaped anyway.
			throw new \Exception( esc_html( $e->getMessage() ), (int) $e->getCode() );
		}
	}

	/**
	 * Worker: send one WooCommerce refund to NetSuite as a Credit Memo and,
	 * when money was collected, a Customer Refund (credit-memo strategy).
	 *
	 * The chain logs its own outcome (every exit writes a row). This only
	 * decides whether to try again: a transient failure (timeout, 5xx) is
	 * retried with backoff, and the retry is safe because the connector looks
	 * records up by external id and the Credit Memo id is already saved on the
	 * refund, so the retry resumes where the last attempt stopped. A refusal
	 * (400: missing invoice, payment method, item id) is terminal, because
	 * trying again cannot change it.
	 *
	 * @param array $args { order_id, refund_id, attempt }.
	 */
	public static function process_single_refund( array $args ): void {
		// Fresh options first, so a worker never acts on a stale strategy,
		// payment method or shipping setting.
		tmwni_plugin_context()->bootstrap_for_async_job();

		$order_id  = isset( $args['order_id'] ) ? (int) $args['order_id'] : 0;
		$refund_id = isset( $args['refund_id'] ) ? (int) $args['refund_id'] : 0;
		$attempt   = isset( $args['attempt'] ) ? (int) $args['attempt'] : 0;
		if ( $order_id <= 0 || $refund_id <= 0 ) {
			TMWNI_Settings::write_log_to_db( '0', max( 0, $order_id ), 'refund-add', sprintf( 'The queued refund job had no order or refund id (order %d, refund %d), so nothing was sent to NetSuite.', $order_id, $refund_id ) );
			return;
		}

		require_once TMWNI_DIR . 'inc/loader.php';
		$loader = TMWNI_Loader::getInstance();
		$retry  = $loader->process_credit_memo_refund( $order_id, $refund_id, $attempt );

		if ( $retry ) {
			$max = TMWNI_Settings::get_queue_max_retries();
			if ( $attempt < $max && self::is_available() ) {
				$retry_args            = $args;
				$retry_args['attempt'] = $attempt + 1;
				$delay                 = ( $attempt + 1 ) * TMWNI_Settings::get_queue_retry_delay_seconds();
				as_schedule_single_action( time() + $delay, self::HOOK_PROCESS_SINGLE_REFUND, array( $retry_args ), self::GROUP, false );
				TMWNI_Settings::write_log_to_db( '0', $order_id, 'refund-add', sprintf( 'Refund %d on WooCommerce Order ID = %d will be tried again in %d seconds (retry %d of %d). Any NetSuite record already created is kept and is not created twice.', $refund_id, $order_id, $delay, $attempt + 1, $max ) );
			} else {
				// Keyed by the order id like every other row in this flow, so the Logs tab groups them.
				self::record_failed_sync( 'refund', $order_id, sprintf( 'Refund %d on order %d did not reach NetSuite after %d attempt(s). Last error: %s', $refund_id, $order_id, $attempt + 1, $loader->last_credit_memo_error ) );
			}
		}
	}

	/**
	 * Worker: process one customer ID.
	 *
	 * @param array $args { customer_id, attempt }.
	 * @throws \Exception
	 */
	public static function process_single_customer( array $args ): void {
		self::bootstrap_job_context();
		$customer_id = isset( $args['customer_id'] ) ? (int) $args['customer_id'] : 0;
		$attempt     = isset( $args['attempt'] ) ? (int) $args['attempt'] : 0;
		if ( $customer_id <= 0 ) {
			return;
		}

		try {
			require_once TMWNI_DIR . 'inc/loader.php';
			$loader   = TMWNI_Loader::getInstance();
			$order_id = isset( $args['order_id'] ) ? (int) $args['order_id'] : 0;
			$loader->addUpdateNetsuiteCustomer( $customer_id, $order_id );
		} catch ( \Throwable $e ) {
			$msg = sprintf( '[TMWNI] customer job failed customer_id=%d attempt=%d msg=%s', $customer_id, $attempt, $e->getMessage() );
			self::log( 'error', $msg, array( 'customer_id' => $customer_id, 'attempt' => $attempt ) );

			if ( $attempt < TMWNI_Settings::get_queue_max_retries() && self::is_available() ) {
				$retry_args            = $args;
				$retry_args['attempt'] = $attempt + 1;
				as_schedule_single_action( time() + ( ( $attempt + 1 ) * TMWNI_Settings::get_queue_retry_delay_seconds() ), self::HOOK_PROCESS_SINGLE_CUSTOMER, array( $retry_args ), self::GROUP, false );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is consumed by Action Scheduler logs, not rendered as HTML; escaped anyway.
			throw new \Exception( esc_html( $e->getMessage() ), (int) $e->getCode() );
		}
	}

	// --- Customer import (NetSuite → Woo) ---

	/**
	 * Parent action: import customers from NetSuite to Woo in batches (paging).
	 *
	 * @param array $args limit/offset/run_id.
	 * @throws \Exception
	 */
	public static function sync_customers_import_parent( array $args ): void {
		self::bootstrap_job_context();
		if ( ! class_exists( 'TMWNI_Customer_Import' ) ) {
			require_once TMWNI_DIR . 'inc/customer_import.php';
		}

		$limit  = isset( $args['limit'] ) ? max( 1, (int) $args['limit'] ) : 500;
		$run_id = isset( $args['run_id'] ) ? sanitize_text_field( (string) $args['run_id'] ) : gmdate( 'YmdHis' );
		self::init_customer_import_progress( $run_id );

		$importer = new TMWNI_Customer_Import();

		// Push architecture: one call triggers Node.js to fetch all NS pages and push
		// each batch directly to the WP REST receiver, which writes users into WooCommerce.
		try {
			$ok = $importer->trigger_push_sync( array( 'limit' => $limit, 'run_id' => $run_id ) );
		} catch ( \Throwable $e ) {
			self::log(
				'error',
				sprintf( '[TMWNI] customer push sync failed run_id=%s msg=%s', $run_id, $e->getMessage() ),
				array( 'run_id' => $run_id )
			);
			self::mark_customer_import_progress_complete( $run_id );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is consumed by Action Scheduler logs, not rendered as HTML; escaped anyway.
			throw new \Exception( esc_html( $e->getMessage() ), (int) $e->getCode() );
		}

		if ( ! $ok ) {
			self::log( 'error', sprintf( '[TMWNI] customer push sync returned false run_id=%s', $run_id ), array( 'run_id' => $run_id ) );
			self::mark_customer_import_progress_complete( $run_id );
			throw new \Exception( 'Customer push sync failed — check Node.js connector logs.' );
		}

		if ( $importer->is_import_only_modified_enabled() ) {
			$importer->update_last_sync_timestamp();
		}
		self::mark_customer_import_progress_complete( $run_id );

	}

	/**
	 * Read manual customer import progress by run ID.
	 *
	 * @param string $run_id Run identifier.
	 * @return array{created:int,updated:int,completed:bool}
	 */
	public static function get_customer_import_progress( string $run_id ): array {
		$run_id = sanitize_text_field( $run_id );
		if ( '' === $run_id ) {
			return array( 'created' => 0, 'updated' => 0, 'completed' => false );
		}
		$data = get_transient( 'tmwni_customer_import_progress_' . $run_id );
		if ( ! is_array( $data ) ) {
			return array( 'created' => 0, 'updated' => 0, 'completed' => false );
		}
		return array(
			'created'   => isset( $data['created'] ) ? (int) $data['created'] : 0,
			'updated'   => isset( $data['updated'] ) ? (int) $data['updated'] : 0,
			'completed' => ! empty( $data['completed'] ),
		);
	}

	/**
	 * Initialize run-level customer import progress tracker.
	 *
	 * @param string $run_id Run identifier.
	 * @return void
	 */
	private static function init_customer_import_progress( string $run_id ): void {
		$run_id = sanitize_text_field( $run_id );
		if ( '' === $run_id ) {
			return;
		}
		$key      = 'tmwni_customer_import_progress_' . $run_id;
		$existing = get_transient( $key );
		if ( is_array( $existing ) ) {
			return;
		}
		set_transient(
			$key,
			array(
				'created'   => 0,
				'updated'   => 0,
				'completed' => false,
			),
			self::CUSTOMER_IMPORT_PROGRESS_TTL
		);
	}

	/**
	 * Increment run-level customer import counters.
	 *
	 * @param string $run_id Run identifier.
	 * @param int    $created_delta Number of created users in current batch.
	 * @param int    $updated_delta Number of updated users in current batch.
	 * @return void
	 */
	public static function increment_customer_import_progress( string $run_id, int $created_delta, int $updated_delta ): void {
		$run_id = sanitize_text_field( $run_id );
		if ( '' === $run_id ) {
			return;
		}
		$key  = 'tmwni_customer_import_progress_' . $run_id;
		$data = get_transient( $key );
		if ( ! is_array( $data ) ) {
			$data = array(
				'created'   => 0,
				'updated'   => 0,
				'completed' => false,
			);
		}
		$data['created']   = max( 0, (int) ( $data['created'] ?? 0 ) + $created_delta );
		$data['updated']   = max( 0, (int) ( $data['updated'] ?? 0 ) + $updated_delta );
		$data['completed'] = false;
		set_transient( $key, $data, self::CUSTOMER_IMPORT_PROGRESS_TTL );
	}

	/**
	 * Mark run-level customer import progress complete.
	 *
	 * @param string $run_id Run identifier.
	 * @return void
	 */
	private static function mark_customer_import_progress_complete( string $run_id ): void {
		$run_id = sanitize_text_field( $run_id );
		if ( '' === $run_id ) {
			return;
		}
		$key = 'tmwni_customer_import_progress_' . $run_id;
		// Fresh DB read — other PHP-FPM requests incremented this transient
		// while this process was blocked inside trigger_push_sync().
		$data = self::get_transient_fresh( $key );
		if ( ! is_array( $data ) ) {
			$data = array(
				'created'   => 0,
				'updated'   => 0,
				'completed' => true,
			);
		} else {
			$data['completed'] = true;
		}
		set_transient( $key, $data, self::CUSTOMER_IMPORT_PROGRESS_TTL );
	}

	// --- Manual inventory ---

	/**
	 * Worker: process one inventory SKU manually.
	 *
	 * @param array $args { sku, attempt }.
	 * @throws \Exception
	 */
	public static function manual_process_single_inventory( array $args ): void {
		self::bootstrap_job_context();
		$sku_raw = isset( $args['sku'] ) ? (string) $args['sku'] : '';
		$sku_raw = trim( $sku_raw );
		$attempt = isset( $args['attempt'] ) ? (int) $args['attempt'] : 0;
		if ( '' === $sku_raw ) {
			return;
		}

		try {
			if ( ! defined( 'TMWNI_DIR' ) ) {
				return;
			}
			require_once TMWNI_DIR . 'inc/inventory.php';

			if ( ! function_exists( 'tmwni_inventory_process_quoted_skus' ) ) {
				return;
			}

			if ( preg_match( "/^'.*'$/", $sku_raw ) ) {
				$sku_sql = $sku_raw;
			} else {
				$sku_sql = "'" . esc_sql( $sku_raw ) . "'";
			}

			tmwni_inventory_process_quoted_skus( array( $sku_sql ) );
		} catch ( \Throwable $e ) {
			$msg = sprintf( '[TMWNI] inventory job failed sku=%s attempt=%d msg=%s', $sku_raw, $attempt, $e->getMessage() );
			self::log( 'error', $msg, array( 'sku' => $sku_raw, 'attempt' => $attempt ) );

			if ( $attempt < TMWNI_Settings::get_queue_max_retries() && self::is_available() ) {
				$retry_args            = $args;
				$retry_args['attempt'] = $attempt + 1;
				as_schedule_single_action( time() + ( ( $attempt + 1 ) * TMWNI_Settings::get_queue_retry_delay_seconds() ), self::HOOK_MANUAL_PROCESS_SINGLE_INVENTORY, array( $retry_args ), self::GROUP, false );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message is consumed by Action Scheduler logs, not rendered as HTML; escaped anyway.
			throw new \Exception( esc_html( $e->getMessage() ), (int) $e->getCode() );
		}
	}

	/**
	 * Persist sync failures after retries are exhausted (visible in logs + tmwni_failed_syncs option).
	 *
	 * @param string $object_type order|customer|product|inventory.
	 * @param int    $object_id   Woo object ID.
	 * @param string $message     Error message.
	 */
	public static function record_failed_sync( $object_type, $object_id, $message ) {
		$object_type = sanitize_key( (string) $object_type );
		$object_id   = (int) $object_id;
		$message     = is_string( $message ) ? $message : '';

		$entry = array(
			'type'      => $object_type,
			'object_id' => $object_id,
			'message'   => $message,
			'time'      => current_time( 'mysql' ),
		);

		$failed = get_option( 'tmwni_failed_syncs', array() );
		if ( ! is_array( $failed ) ) {
			$failed = array();
		}
		$failed[] = $entry;
		if ( count( $failed ) > 100 ) {
			$failed = array_slice( $failed, -100 );
		}
		update_option( 'tmwni_failed_syncs', $failed, false );

		if ( class_exists( 'TMWNI_Settings' ) ) {
			TMWNI_Settings::write_log_to_db( 0, $object_id, $object_type . '_sync_failed', $message );
		}

		self::log(
			'error',
			sprintf( '[TMWNI] %s sync failed permanently for ID %d: %s', $object_type, $object_id, $message ),
			$entry
		);
	}
}
