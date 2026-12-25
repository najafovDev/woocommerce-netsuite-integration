<?php
/**
 * Activation, deactivation, and everything the plugin needs on disk or in the
 * database before it can run.
 *
 * Kept out of the main plugin file so that file stays a bootstrap: what loads,
 * in what order. Install work runs at most a handful of times in a site's life
 * and reads very differently from the request-time wiring it used to sit
 * alongside.
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

class TMWNI_Installer {

	/**
	 * Name of the log directory created under wp-content/uploads.
	 *
	 * Removed again by uninstall.php, which refers to it by this same name —
	 * keep the two in step.
	 */
	const LOG_DIR_NAME = 'TM-NetSuite';

	/**
	 * Hook activation, deactivation and the one runtime task install owns:
	 * hardening log folders created before that hardening existed.
	 *
	 * @param string $plugin_file Main plugin file, for the activation hooks.
	 */
	public static function init( string $plugin_file ): void {
		register_activation_hook( $plugin_file, array( __CLASS__, 'activate' ) );
		register_deactivation_hook( $plugin_file, array( __CLASS__, 'deactivate' ) );

		add_action( 'init', array( __CLASS__, 'secure_existing_log_dirs' ), 5 );
	}

	/**
	 * Activation: transients, upload folder, database tables, scheduled actions.
	 */
	public static function activate(): void {
		if ( class_exists( 'SOAPClient', false ) ) {
			set_transient( '_tmwni_redirect', true, 30 );
		} else {
			set_transient( 'tmwni_soap_missing', 1, WEEK_IN_SECONDS );
		}

		self::create_upload_folder();
		self::create_tables();

		// Force the recurring operational timers (refund pull, order tracking, and
		// the hourly order-reconciliation safety net) to be (re)scheduled on next
		// init. The Action Scheduler store may not be ready during activation, so
		// only invalidate the cached hash here and let the init bootstrap create
		// the rows.
		if ( class_exists( 'TMWNI_Action_Scheduler', false )
			&& method_exists( 'TMWNI_Action_Scheduler', 'on_operational_settings_updated' ) ) {
			TMWNI_Action_Scheduler::on_operational_settings_updated();
		} else {
			// Class not loaded yet during activation; clearing the hash makes the
			// normal init-time sync recreate every operational recurring action.
			delete_option( 'tmwni_as_operational_recurring_hash' );
		}
	}

	/**
	 * Deactivation: tear down every recurring scheduled action, so no background
	 * sync keeps firing while the plugin is inactive.
	 */
	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) && class_exists( 'TMWNI_Action_Scheduler', false ) ) {
			$group = TMWNI_Action_Scheduler::GROUP;

			$recurring_hooks = array(
				TMWNI_Action_Scheduler::HOOK_RECURRING_PRODUCT_SYNC,
				TMWNI_Action_Scheduler::HOOK_RECURRING_CUSTOMER_IMPORT,
				TMWNI_Action_Scheduler::HOOK_RECURRING_INVENTORY_SYNC,
				TMWNI_Action_Scheduler::HOOK_RECURRING_REFUND_FETCH,
				TMWNI_Action_Scheduler::HOOK_RECURRING_ORDER_TRACKING,
				TMWNI_Action_Scheduler::HOOK_RECURRING_ORDER_RECONCILE,
				TMWNI_Action_Scheduler::HOOK_RECURRING_LOG_CLEANUP,
			);

			foreach ( $recurring_hooks as $hook ) {
				as_unschedule_all_actions( $hook, null, $group );
			}
		}

		// Legacy WP-Cron fallback hooks (in case Action Scheduler was unavailable).
		wp_clear_scheduled_hook( 'tm_ns_fetch_order_tracking_info' );

		// Also remove any orphaned Action Scheduler entries for the old hook name.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'tm_ns_fetch_order_tracking_info', array(), 'tmwni' );
			as_unschedule_all_actions( 'tm_ns_fetch_order_tracking_info', null, '' );
		}

		// Clear cached schedule hashes so everything is rebuilt cleanly on
		// reactivation.
		delete_option( 'tmwni_as_operational_recurring_hash' );
		delete_option( 'tmwni_as_catalog_recurring_hash' );
	}

	/**
	 * Create the TM-NetSuite upload directory, protected against direct access.
	 */
	public static function create_upload_folder(): void {
		$upload_dir = wp_upload_dir();

		if ( empty( $upload_dir['basedir'] ) ) {
			return;
		}

		$dir = trailingslashit( $upload_dir['basedir'] ) . self::LOG_DIR_NAME;

		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		if ( is_dir( $dir ) ) {
			self::secure_log_directory( $dir );
		}
	}

	/**
	 * Create the plugin's log and order-sync tables.
	 */
	public static function create_tables(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();

		// Both tables are written on every sync (over a hundred call sites) and
		// read by the Logs tab, which sorts newest-first and filters by order.
		// Without these keys each page load was a full table scan that got
		// slower for the life of the store, and the retention sweep in
		// TMWNI_Settings::prune_logs() had no index to delete by either.
		$tables = array(
			"{$wpdb->prefix}tm_woo_netsuite_logs" => '
				id INT AUTO_INCREMENT,
				created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
				operation VARCHAR(100),
				status TINYINT,
				notes TEXT,
				woo_object_id INT,
				PRIMARY KEY (id),
				KEY created_at (created_at),
				KEY woo_object_id (woo_object_id)
			',

			"{$wpdb->prefix}tm_woo_netsuite_auto_sync_order_status" => '
				id INT AUTO_INCREMENT,
				created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
				operation VARCHAR(100),
				status TINYINT,
				notes TEXT,
				woo_object_id INT,
				ns_order_internal_id INT,
				ns_order_status VARCHAR(100),
				PRIMARY KEY (id),
				KEY created_at (created_at),
				KEY woo_object_id (woo_object_id)
			',
		);

		foreach ( $tables as $table => $schema ) {
			dbDelta( "CREATE TABLE $table ($schema) $charset;" );
		}
	}

	/**
	 * A per-site random token woven into log file names.
	 *
	 * The log directories carry an .htaccess denying direct access. Apache
	 * honours it; nginx ignores .htaccess entirely, and a large share of
	 * WooCommerce stores run nginx (WP Engine, Kinsta, Cloudways and most
	 * managed WordPress hosting). On those sites the payload files — which
	 * hold customer names, addresses and order contents — are served straight
	 * over HTTP, and the old names were guessable from a date, an order id and
	 * a time of day.
	 *
	 * This is the same defence WooCommerce itself applies to wc-logs: make the
	 * path unguessable so the deny rule is a second line rather than the only
	 * one. The token is stable per site because the SOAP XML logs are appended
	 * to and rotated, which a per-file token would break; the JSON snapshots
	 * are written once each and add their own per-file randomness on top.
	 *
	 * @return string 16 hex characters.
	 */
	public static function log_file_token(): string {
		$token = (string) get_option( 'tmwni_log_file_token', '' );
		if ( 16 === strlen( $token ) && ctype_xdigit( $token ) ) {
			return $token;
		}

		try {
			$token = bin2hex( random_bytes( 8 ) );
		} catch ( \Exception $e ) {
			$token = substr( md5( wp_generate_password( 32, true, true ) ), 0, 16 );
		}

		update_option( 'tmwni_log_file_token', $token, true );
		return $token;
	}

	/**
	 * Drop index.php and .htaccess into a log directory to block direct HTTP
	 * access to log files.
	 *
	 * @param string $dir Absolute directory path.
	 */
	public static function secure_log_directory( string $dir ): void {
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}

		$index_path = trailingslashit( $dir ) . 'index.php';
		if ( ! file_exists( $index_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $index_path, "<?php\n// Silence is golden.\n" );
		}

		$htaccess_path = trailingslashit( $dir ) . '.htaccess';
		if ( ! file_exists( $htaccess_path ) ) {
			$rules = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $htaccess_path, $rules );
		}
	}

	/**
	 * Protect log folders on sites that activated before this hardening existed.
	 *
	 * Runs on init rather than activation because the folders in question were
	 * created by an earlier version, so activation has already been and gone.
	 */
	public static function secure_existing_log_dirs(): void {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;

		$upload_dir = wp_upload_dir();
		if ( empty( $upload_dir['basedir'] ) ) {
			return;
		}

		$dir = trailingslashit( $upload_dir['basedir'] ) . self::LOG_DIR_NAME;
		if ( ! is_dir( $dir ) ) {
			return;
		}

		self::secure_log_directory( $dir );

		$subdirs = glob( trailingslashit( $dir ) . '*', GLOB_ONLYDIR );
		if ( is_array( $subdirs ) ) {
			foreach ( $subdirs as $subdir ) {
				self::secure_log_directory( $subdir );
			}
		}
	}
}

/**
 * Back-compat wrapper.
 *
 * The toolkit's Logger calls this at runtime, guarded by function_exists().
 * Kept as a function so that call site — and any add-on doing the same — keeps
 * working.
 *
 * @param string $dir Absolute directory path.
 * @return void
 */
function tmwni_secure_log_directory( $dir ) {
	TMWNI_Installer::secure_log_directory( (string) $dir );
}
