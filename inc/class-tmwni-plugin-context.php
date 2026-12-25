<?php
/**
 * Request-scoped plugin context (settings + legacy service accessors).
 *
 * Replaces ad-hoc $GLOBALS['TMWNI_OPTIONS'] mutation in async jobs with an explicit
 * bootstrap that reloads settings from the database per Action Scheduler run.
 *
 * Planned domain splits (audit #38) — target modules under inc/:
 * - admin/          REST + admin UI (from class-tm-netsuite-integration-rest-api.php, admin-loader.php)
 * - orders/         OrderClient, refunds, tracking (order.php, orderRefund.php, orderTracking.php)
 * - catalog/        Product + inventory sync (product-sync.php, item.php, inventory.php)
 * - customers/      NS→Woo + Woo→NS (customer.php, customer_import.php, customer_handlers/)
 * - scheduling/     Action Scheduler + background queues (class-tmwni-action-scheduler.php)
 * - integration/    Loader orchestration (loader.php — hooks only, delegate to domains)
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Central plugin context; backward-compatible with legacy $GLOBALS keys.
 */
final class TMWNI_Plugin_Context {

	/**
	 * Singleton instance holder.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Cached plugin settings from the last bootstrap.
	 *
	 * @var array<string, mixed>|null
	 */
	private $options = null;

	/**
	 * Returns the shared plugin context instance.
	 *
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Bootstrap on plugins_loaded (web/admin request).
	 *
	 * @return array<string, mixed>
	 */
	public function bootstrap_for_web() {
		return $this->bootstrap_for_async_job();
	}

	/**
	 * Reload settings from DB and sync legacy globals (Action Scheduler / cron / CLI).
	 *
	 * Call at the start of every async worker so jobs never use stale options from another run.
	 *
	 * @return array<string, mixed>
	 */
	public function bootstrap_for_async_job() {
		if ( ! class_exists( 'TMWNI_Settings', false ) ) {
			$this->options = array();
			$this->sync_legacy_globals();
			return $this->options;
		}

		$this->options = apply_filters(
			'tmwni_get_tab_settings',
			TMWNI_Settings::getTabSettings()
		);

		$this->sync_legacy_globals();

		return $this->options;
	}

	/**
	 * Plugin settings (refreshes from DB when $refresh is true).
	 *
	 * @param bool $refresh Force reload from database.
	 * @return array<string, mixed>
	 */
	public function options( $refresh = false ) {
		if ( $refresh || null === $this->options ) {
			return $this->bootstrap_for_async_job();
		}

		return $this->options;
	}

	/**
	 * Resolves the main loader from globals or the loader singleton.
	 *
	 * @return TMWNI_Loader|null
	 */
	public function loader() {
		if ( ! empty( $GLOBALS['TMWNI_Loader'] ) && $GLOBALS['TMWNI_Loader'] instanceof TMWNI_Loader ) {
			return $GLOBALS['TMWNI_Loader'];
		}

		if ( class_exists( 'TMWNI_Loader', false ) ) {
			return TMWNI_Loader::getInstance();
		}

		return null;
	}

	/**
	 * Resolves the inventory service from legacy globals when present.
	 *
	 * @return NS_Inventory|null
	 */
	public function inventory() {
		if ( ! empty( $GLOBALS['tmwni_inventory'] ) && $GLOBALS['tmwni_inventory'] instanceof NS_Inventory ) {
			return $GLOBALS['tmwni_inventory'];
		}

		return null;
	}

	/**
	 * Keep legacy global keys populated for code not yet migrated off globals.
	 *
	 * @return void
	 */
	private function sync_legacy_globals() {
		$GLOBALS['TMWNI_OPTIONS'] = $this->options;

		if ( class_exists( 'TMWNI_Loader', false ) ) {
			$GLOBALS['TMWNI_Loader'] = TMWNI_Loader::getInstance();
		}
	}
}
