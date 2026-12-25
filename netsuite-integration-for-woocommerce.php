<?php
/**
 * Plugin Name: NetSuite Integration for WooCommerce
 * Plugin URI: https://woocommerce.com/products/netsuite-integration-for-woocommerce/
 * Description: Plugin will be used to add/update WooCommerce orders and customers to NetSuite.
 * Version: 2.6.3
 * Author: Techmarbles
 * Author URI: https://techmarbles.com/
 * Text Domain: netsuite-integration-for-woocommerce
 * Requires PHP: 8.0
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * WC requires at least: 2.2
 * WC tested up to: 11.3
 *
 * This file is the bootstrap and nothing else: what loads, and in what order.
 * Install and upgrade work lives in inc/class-tmwni-installer.php and
 * inc/class-tmwni-migrations.php; admin notices in
 * inc/admin/class-tmwni-admin-notices.php; the Plugins-screen row links in
 * inc/admin/class-tmwni-plugin-links.php.
 * Woo: 8277071:774402b21708c84be5bee56906b069f1

 */

defined( 'ABSPATH' ) || exit;

/* -----------------------------------------------------------
 * Section: Constants
 * --------------------------------------------------------- */

/**
 * Define plugin path/version constants (idempotent).
 *
 * @return void
 */
function tmwni_define_constants() {
	if ( ! defined( 'TMWNI_VERSION' ) ) {
		define( 'TMWNI_VERSION', get_file_data( __FILE__, [ 'Version' => 'Version' ] )['Version'] ?? '1.0.0' );
	}
	if ( ! defined( 'TMWNI_DIR' ) ) {
		define( 'TMWNI_DIR', plugin_dir_path( __FILE__ ) );
	}
	if ( ! defined( 'TMWNI_URL' ) ) {
		define( 'TMWNI_URL', plugin_dir_url( __FILE__ ) );
	}
	if ( ! defined( 'TMWNI_PLUGIN_FILE' ) ) {
		define( 'TMWNI_PLUGIN_FILE', __FILE__ );
	}
	// Vendor-hosted NetSuite connector server — one URL for every merchant.
	// Override via wp-config.php (e.g. for local development) if needed.
	if ( ! defined( 'TMWNI_CONNECTOR_SERVER_URL' ) ) {
		define( 'TMWNI_CONNECTOR_SERVER_URL', 'https://woocommerce-netsuite-connector.techmarbles.com' );
	}
}

/* -----------------------------------------------------------
 * Section: Dependency check
 * --------------------------------------------------------- */

require_once plugin_dir_path( __FILE__ ) . 'woo-includes/woo-functions.php';

/**
 * Whether WooCommerce is active for this site.
 *
 * @return bool
 */
function tmwni_woocommerce_active() {
	return is_woocommerce_active();
}

if ( ! tmwni_woocommerce_active() ) {
	add_action(
		'admin_init',
		function () {
			deactivate_plugins( plugin_basename( __FILE__ ) );
		}
	);
	return;
}

/* -----------------------------------------------------------
 * Section: Bootstrap
 * --------------------------------------------------------- */

add_action( 'plugins_loaded', 'tmwni_init' );

// Activation, deactivation and log-directory hardening. Registered at file
// scope because register_activation_hook() must run before plugins_loaded.
require_once plugin_dir_path( __FILE__ ) . 'inc/class-tmwni-installer.php';
TMWNI_Installer::init( __FILE__ );

require_once plugin_dir_path( __FILE__ ) . 'inc/admin/class-tmwni-admin-notices.php';
TMWNI_Admin_Notices::init();

/**
 * Plugin bootstrap: constants, dependencies, context, REST, admin, loader.
 *
 * @return void
 */
function tmwni_init() {
	tmwni_define_constants();
	tmwni_load_dependencies();

	// Register the REST controller FIRST and unconditionally. The admin UI is driven
	// entirely by these routes, so route registration must never depend on the success
	// of the steps below. If credential migration, the settings bootstrap or the Action
	// Scheduler throws on a given environment (PHP version mismatch, missing openssl, a
	// malformed stored option, etc.), the routes must still register — otherwise every
	// request returns rest_no_route ("Could not load settings").
	tmwni_bootstrap_rest_api();

	// Each remaining bootstrap step is isolated so a failure in one cannot abort the
	// request and take down the others (or the REST API registered above).
	try {
		TMWNI_Action_Scheduler::register();
	} catch ( \Throwable $e ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- critical bootstrap failure; must surface regardless of WP_DEBUG.
		error_log( 'TMWNI: Action Scheduler registration failed: ' . $e->getMessage() );
	}

	// Each migration isolates its own failures; see TMWNI_Migrations::run().
	TMWNI_Migrations::run();

	try {
		tmwni_plugin_context()->bootstrap_for_web();
	} catch ( \Throwable $e ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- critical bootstrap failure; must surface regardless of WP_DEBUG.
		error_log( 'TMWNI: settings bootstrap failed: ' . $e->getMessage() );
	}

	if ( is_admin() ) {
		tmwni_bootstrap_admin();

		// Settings / View details / Website / Support / Email us / Book a call
		// on the Plugins screen.
		require_once TMWNI_DIR . 'inc/admin/class-tmwni-plugin-links.php';
		TMWNI_Plugin_Links::init();
	}
	add_action( 'init', 'tmwni_bootstrap_admin', 1 );

	// Load the loader once real credentials exist for whichever mode this site is in.
	// TMWNI_API_Client::is_configured() only checks the REST-mode JWT — using it alone
	// here meant a fresh SOAP-mode site (which never sets a JWT) never loaded loader.php
	// at all, silently skipping real-time order/customer hooks and the refund/tracking
	// recurring-action bootstrap. areCredentialsDefined() branches correctly per mode.
	if ( ! empty( $GLOBALS['TMWNI_OPTIONS'] ) && TMWNI_Settings::areCredentialsDefined() ) {
		require_once TMWNI_DIR . 'inc/loader.php';
		$GLOBALS['TMWNI_Loader'] = TMWNI_Loader::getInstance();
	}

	add_action(
		'init',
		static function () {
			do_action( 'tm_netsuite_loaded' );
		},
		1
	);
}

/**
 * Load admin UI (menu, React assets). Safe to call multiple times.
 *
 * @return void
 */
function tmwni_bootstrap_admin() {
	if ( ! is_admin() || ! defined( 'TMWNI_DIR' ) ) {
		return;
	}
	if ( ! class_exists( 'TMWNI_Admin_Loader', false ) ) {
		require_once TMWNI_DIR . 'inc/admin/admin-loader.php';
	}
}

/**
 * Load WP_Background_Process fallback queue classes (single include, safe to call multiple times).
 *
 * No-op unless {@see WP_Background_Process} is available and {@see TMWNI_DIR} is defined.
 *
 * @return void
 */
function tmwni_require_wp_background_fallbacks() {
	if ( ! defined( 'TMWNI_DIR' ) ) {
		return;
	}
	if ( ! class_exists( 'WP_Background_Process', false ) ) {
		return;
	}
	static $tmwni_bg_fallbacks_loaded = false;
	if ( $tmwni_bg_fallbacks_loaded ) {
		return;
	}
	require_once TMWNI_DIR . 'inc/background-process/class-tmwni-background-process-fallbacks.php';
	$tmwni_bg_fallbacks_loaded = true;
}

/* -----------------------------------------------------------
 * Section: Setup helpers
 * --------------------------------------------------------- */

/**
 * Require core plugin PHP files (settings, context, AS, autoloader, REST).
 *
 * @return void
 */
function tmwni_load_dependencies() {
	require_once TMWNI_DIR . 'inc/tmwni-settings.php';
	require_once TMWNI_DIR . 'inc/class-tmwni-api-client.php';
	require_once TMWNI_DIR . 'inc/class-tmwni-netsuite-m2m.php';
	require_once TMWNI_DIR . 'inc/class-tmwni-plugin-context.php';
	require_once TMWNI_DIR . 'inc/class-tmwni-migrations.php';
	tmwni_load_wc_background_process_lib();
	require_once TMWNI_DIR . 'inc/action-scheduler/class-tmwni-action-scheduler.php';
	require_once TMWNI_DIR . 'inc/tmAutoloader.php';
	require_once TMWNI_DIR . 'inc/admin/class-tm-netsuite-integration-rest-api.php';
	require_once TMWNI_DIR . 'inc/admin/class-tmwni-connection-rest.php';

	// The connector's read-only window into this site, for support. Registered
	// unconditionally like the admin REST controller: /wp-json is not is_admin(),
	// and a site whose settings failed to load is exactly the one worth asking
	// about. It refuses every request until the site has registered, because
	// before that there is no shared secret to verify a caller against.
	require_once TMWNI_DIR . 'inc/class-tmwni-diagnostics.php';
	TMWNI_Diagnostics::init();
}

/**
 * Load WooCommerce WP_Background_Process libraries when Action Scheduler is unavailable.
 *
 * @return void
 */
function tmwni_load_wc_background_process_lib() {
	if ( ! defined( 'WC_ABSPATH' ) ) {
		return;
	}
	$tmwni_wc_async = WC_ABSPATH . 'includes/libraries/wp-async-request.php';
	$tmwni_wc_bg    = WC_ABSPATH . 'includes/libraries/wp-background-process.php';
	if ( file_exists( $tmwni_wc_async ) && file_exists( $tmwni_wc_bg ) && ! class_exists( 'WP_Background_Process', false ) ) {
		require_once $tmwni_wc_async;
		require_once $tmwni_wc_bg;
	}
}

/**
 * Register REST routes for the React admin UI (/wp-json/tm-netsuite-integration/v1).
 *
 * Must run on every request; /wp-json/ is not is_admin() and REST_REQUEST is
 * undefined at plugins_loaded.
 *
 * @return void
 */
function tmwni_bootstrap_rest_api() {
	static $tmwni_rest_bootstrapped = false;
	if ( $tmwni_rest_bootstrapped ) {
		return;
	}

	// Defensive: the controller is normally loaded in tmwni_load_dependencies(), but
	// require it here too so route registration never silently no-ops if the load order
	// changes or a dependency include was skipped.
	if ( ! class_exists( 'TM_NetSuite_Integration_REST_API', false ) && defined( 'TMWNI_DIR' ) ) {
		$rest_controller = TMWNI_DIR . 'inc/admin/class-tm-netsuite-integration-rest-api.php';
		if ( file_exists( $rest_controller ) ) {
			require_once $rest_controller;
		}
	}

	if ( class_exists( 'TM_NetSuite_Integration_REST_API', false ) ) {
		new TM_NetSuite_Integration_REST_API();
		if ( ! class_exists( 'TMWNI_Connection_REST', false ) ) {
			require_once TMWNI_DIR . 'inc/admin/class-tmwni-connection-rest.php';
		}
		new TMWNI_Connection_REST();
		$tmwni_rest_bootstrapped = true;
	}
}

/* -----------------------------------------------------------
 * Section: WooCommerce compatibility
 * --------------------------------------------------------- */

add_action( 'before_woocommerce_init', 'tmwni_declare_hpos_compatibility' );

/**
 * Declare compatibility with WooCommerce HPOS (custom order tables).
 *
 * @return void
 */
function tmwni_declare_hpos_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'custom_order_tables',
			__FILE__,
			true
		);
	}
}
