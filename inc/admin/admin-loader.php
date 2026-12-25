<?php
/**
 * Admin loader for NetSuite Integration for WooCommerce.
 *
 * Registers the settings page (React app), order meta box, user profile fields,
 * admin assets, REST API routes (via {@see TM_NetSuite_Integration_REST_API}), and
 * NetSuite SOAP helpers used by refresh endpoints.
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Utilities\OrderUtil;

require_once TMWNI_DIR . 'inc/admin/class-tm-netsuite-integration-rest-api.php';

/**
 * Class TMWNI_Admin_Loader
 *
 * Singleton that bootstraps admin UI: menu, React assets, meta boxes, user profile.
 */
class TMWNI_Admin_Loader {

	/**
	 * Whether admin hooks were already attached (avoids duplicate hooks when the class is instantiated more than once).
	 *
	 * @var bool
	 */
	private static $admin_hooks_registered = false;

	/**
	 * Admin menu slug for the NetSuite settings page.
	 *
	 * @var string
	 */
	const ADMIN_PAGE_SLUG = 'tmwni';

	/**
	 * Singleton instance.
	 *
	 * @var TMWNI_Admin_Loader|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return TMWNI_Admin_Loader
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Backward-compatible alias for get_instance().
	 *
	 * @return TMWNI_Admin_Loader
	 */
	public static function getInstance() {
		return self::get_instance();
	}

	/**
	 * Constructor: register menu, meta boxes, profile fields, assets, and REST API.
	 */
	public function __construct() {
		if ( self::$admin_hooks_registered ) {
			return;
		}
		self::$admin_hooks_registered = true;

		// Menu & main settings page
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'redirect_legacy_submenu_urls' ) );

		// Order meta box (NetSuite sync info)
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );

		// User profile: NetSuite Internal ID field + AJAX handler for clear button
		add_action( 'show_user_profile', array( $this, 'render_user_profile_ns_field' ) );
		add_action( 'edit_user_profile', array( $this, 'render_user_profile_ns_field' ) );
		add_action( 'wp_ajax_tm_clear_customer_ns_id', array( $this, 'ajax_delete_user_ns_id' ) );
		add_action( 'admin_footer-profile.php', array( $this, 'render_user_profile_ns_script' ) );
		add_action( 'admin_footer-user-edit.php', array( $this, 'render_user_profile_ns_script' ) );

		// Scripts: React on settings page, common.js (e.g. profile delete button) on admin
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ), 10, 1 );

		// REST routes are registered in netsuite-integration-for-woocommerce.php (single instance).
	}

	/**
	 * Run an addon hook and wrap output in a form-table when non-empty (React tabs expect table rows).
	 *
	 * @param string $hook_name Action hook.
	 * @return string HTML or empty string.
	 */
	private function capture_addon_settings_table_html( $hook_name ) {
		ob_start();
		do_action( $hook_name );
		$html = ob_get_clean();

		if ( '' === trim( $html ) ) {
			return '';
		}

		return '<table class="form-table"><tbody>' . $html . '</tbody></table>';
	}

	/**
	 * Enqueue React bundle and localize script only on the NetSuite settings page.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	/**
	 * Whether the current admin screen belongs to this plugin (top-level or submenu slugs).
	 *
	 * @param string $hook_suffix Admin screen hook suffix.
	 * @return bool
	 */
	private function is_plugin_admin_screen( $hook_suffix ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin-screen/routing check, not a form submission.
		if ( isset( $_GET['page'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin-screen/routing check, not a form submission.
			$page = sanitize_text_field( wp_unslash( $_GET['page'] ) );
			if ( self::ADMIN_PAGE_SLUG === $page || 0 === strpos( $page, self::ADMIN_PAGE_SLUG . '-' ) ) {
				return true;
			}
		}

		$hook_suffix = (string) $hook_suffix;
		if ( '' !== $hook_suffix && false !== strpos( $hook_suffix, 'tmwni' ) ) {
			return true;
		}

		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( $screen && ! empty( $screen->id ) && false !== strpos( (string) $screen->id, 'tmwni' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Absolute paths and public URLs for built admin assets.
	 *
	 * @return array{js_path:string,css_path:string,js_url:string,css_url:string}
	 */
	private function get_admin_asset_paths() {
		$plugin_file = defined( 'TMWNI_PLUGIN_FILE' ) ? TMWNI_PLUGIN_FILE : dirname( dirname( dirname( __FILE__ ) ) ) . '/netsuite-integration-for-woocommerce.php';

		return array(
			'js_path'  => TMWNI_DIR . 'assets/js/admin/index.js',
			'css_path' => TMWNI_DIR . 'assets/js/admin/index.css',
			'js_url'   => plugins_url( 'assets/js/admin/index.js', $plugin_file ),
			'css_url'  => plugins_url( 'assets/js/admin/index.css', $plugin_file ),
		);
	}

	public function enqueue_admin_assets( $hook_suffix ) {
		if ( ! $this->is_plugin_admin_screen( $hook_suffix ) ) {
			return;
		}

		$this->register_and_enqueue_admin_assets( $hook_suffix );
	}

	/**
	 * Late pass: some hosts/plugins dequeue styles; put them back on plugin screens.
	 *
	 * @param string $hook_suffix Admin screen hook.
	 */
	public function ensure_admin_assets_enqueued( $hook_suffix ) {
		if ( ! $this->is_plugin_admin_screen( $hook_suffix ) ) {
			return;
		}

		$paths = $this->get_admin_asset_paths();
		if ( ! wp_style_is( 'tmwni-react-css', 'enqueued' ) ) {
			$this->enqueue_admin_stylesheet( $paths );
		}

		if ( file_exists( $paths['js_path'] ) && (int) filesize( $paths['js_path'] ) > 0 && ! wp_script_is( 'tmwni-react', 'enqueued' ) ) {
			$this->register_and_enqueue_admin_assets( $hook_suffix );
		}
	}

	/**
	 * Register and enqueue the React admin script and stylesheet on the plugin screen.
	 *
	 * @param string $hook_suffix Admin screen hook.
	 */
	private function register_and_enqueue_admin_assets( $hook_suffix ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin-screen/routing check, not a form submission.
		$page         = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		$initial_tab  = self::tab_query_for_settings_page( $page );
		$paths        = $this->get_admin_asset_paths();
		$react_js     = $paths['js_path'];
		$react_css    = $paths['css_path'];
		$asset_file   = TMWNI_DIR . 'assets/js/admin/index.asset.php';
		$asset        = file_exists( $asset_file ) ? include $asset_file : array(
			'dependencies' => array(),
			'version'      => file_exists( $react_js ) ? (string) filemtime( $react_js ) : TMWNI_VERSION,
		);
		$dependencies = array_values( array_unique( array_merge( $asset['dependencies'], array( 'wp-api' ) ) ) );

		$js_ok = file_exists( $react_js ) && (int) filesize( $react_js ) > 0;

		if ( ! $js_ok ) {
			add_action( 'admin_footer', array( $this, 'render_build_required_notice' ) );
			return;
		}

		// Always enqueue CSS when JS is present (URL may work even if file_exists fails on some hosts).
		$this->enqueue_admin_stylesheet( $paths );

		wp_enqueue_script(
			'tmwni-react',
			$paths['js_url'],
			$dependencies,
			$asset['version'],
			true
		);

		$addon_hooks = array(
			'tm_ns_after_customer_settings'           => 'afterCustomerSettingsHtml',
			'tm_ns_after_inventory_settings'          => 'afterInventorySettingsHtml',
			'tm_ns_after_inventory_common_settings'   => 'afterInventoryCommonSettingsHtml',
			'tm_ns_after_order_general_settings'      => 'afterOrderGeneralSettingsHtml',
			'tm_ns_after_order_fulfillment_settings'  => 'afterOrderFulfillmentSettingsHtml',
			'tm_ns_after_order_settings'              => 'afterOrderSettingsHtml',
		);

		$localized = array(
			'apiBaseUrl'          => rest_url( 'tm-netsuite-integration/v1/' ),
			'root'                => esc_url_raw( rest_url( 'tm-netsuite-integration/v1/' ) ),
			'nonce'               => wp_create_nonce( 'wp_rest' ),
			'isAdmin'             => current_user_can( 'manage_woocommerce' ),
			// Reading or changing the NetSuite connection needs an administrator
			// (see TMWNI_Connection_REST); the UI hides those parts otherwise.
			'canManageConnection' => current_user_can( 'manage_options' ),
			// 'rest' (via the connector) or 'soap' (direct, with the add-on).
			// The Setup screens describe where credentials are kept from this.
			'transport'           => TMWNI_Settings::is_soap_mode() ? 'soap' : 'rest',
			'version'             => TMWNI_VERSION,
			'assetsImagesUrl'     => esc_url_raw( trailingslashit( TMWNI_URL ) . 'assets/images/' ),
			'initialTab'          => is_string( $initial_tab ) ? $initial_tab : '',
			'timezoneString'      => wp_timezone_string(),
		);

		foreach ( $addon_hooks as $hook_name => $localized_key ) {
			$localized[ $localized_key ] = $this->capture_addon_settings_table_html( $hook_name );
		}

		wp_localize_script(
			'tmwni-react',
			'tm_netsuite_integration',
			$localized
		);

		// Cron frequency dropdown options (Product, Customer, Inventory tabs use window.tmwniSettings.cronFrequencyOptions).
		$cron_frequency_options = self::get_cron_frequency_options();
		wp_localize_script(
			'tmwni-react',
			'tmwniSettings',
			array(
				'cronFrequencyOptions' => $cron_frequency_options,
			)
		);
	}

	/**
	 * Build cron frequency options for dropdowns (hourly, twicedaily, daily, and any custom schedules like 10min).
	 *
	 * @return array List of { value, label } for use in Select components.
	 */
	public static function get_cron_frequency_options() {
		$schedules = array(
			'hourly'     => array(
				'interval' => HOUR_IN_SECONDS,
				'display'  => __( 'Hourly', 'netsuite-integration-for-woocommerce' ),
			),
			'twicedaily' => array(
				'interval' => 12 * HOUR_IN_SECONDS,
				'display'  => __( 'Twice Daily', 'netsuite-integration-for-woocommerce' ),
			),
			'daily'      => array(
				'interval' => DAY_IN_SECONDS,
				'display'  => __( 'Daily', 'netsuite-integration-for-woocommerce' ),
			),
		);

		$out = array();
		foreach ( $schedules as $value => $schedule ) {
			if ( ! is_array( $schedule ) || empty( $value ) ) {
				continue;
			}
			$out[] = array(
				'value' => (string) $value,
				'label' => ( isset( $schedule['display'] ) && is_string( $schedule['display'] ) )
					? $schedule['display']
					: (string) $value,
			);
		}

		return $out;
	}

	/**
	 * Enqueue admin stylesheet (uses filemtime when the file is readable on disk).
	 *
	 * @param array $paths From get_admin_asset_paths().
	 */
	private function enqueue_admin_stylesheet( array $paths ) {
		$css_ver = TMWNI_VERSION;
		if ( file_exists( $paths['css_path'] ) ) {
			$mtime = filemtime( $paths['css_path'] );
			if ( false !== $mtime ) {
				$css_ver = (string) $mtime;
			}
		}
		wp_enqueue_style( 'tmwni-react-css', $paths['css_url'], array(), $css_ver );
	}

	/**
	 * Print stylesheet in head if another plugin prevented wp_enqueue_style from outputting it.
	 */
	public function maybe_print_admin_stylesheet_link() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin-screen/routing check, not a form submission.
		if ( ! isset( $_GET['page'] ) || ! $this->is_plugin_admin_screen( '' ) ) {
			return;
		}
		if ( wp_style_is( 'tmwni-react-css', 'done' ) || wp_style_is( 'tmwni-react-css', 'enqueued' ) ) {
			return;
		}

		$paths   = $this->get_admin_asset_paths();
		$css_ver = TMWNI_VERSION;
		if ( file_exists( $paths['css_path'] ) ) {
			$mtime = filemtime( $paths['css_path'] );
			if ( false !== $mtime ) {
				$css_ver = (string) $mtime;
			}
		}

		if ( ! wp_style_is( 'tmwni-react-css', 'registered' ) ) {
			wp_register_style( 'tmwni-react-css', $paths['css_url'], array(), $css_ver );
		}
		wp_enqueue_style( 'tmwni-react-css' );
	}

	/**
	 * Output inline notice when React bundle is missing (e.g. build not run).
	 */
	public function render_build_required_notice() {
		?>
		<script>
		(function() {
			var root = document.getElementById('tmwni-root');
			if (root) {
				root.innerHTML = '<div class="notice notice-error"><p><strong><?php echo esc_js( __( 'Build required', 'netsuite-integration-for-woocommerce' ) ); ?>:</strong> <?php echo esc_js( __( 'The React bundle is missing. Run "npm run build" in the plugin directory.', 'netsuite-integration-for-woocommerce' ) ); ?></p></div>';
			}
			console.warn('NetSuite Integration: React bundle missing. Run: npm run build');
		})();
		</script>
	<?php
	}

	/**
	 * Warn when admin assets are missing from disk or were not enqueued (no index.css in page source).
	 */
	public function maybe_render_missing_assets_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin-screen/routing check, not a form submission.
		if ( ! isset( $_GET['page'] ) || ! $this->is_plugin_admin_screen( '' ) ) {
			return;
		}

		$paths  = $this->get_admin_asset_paths();
		$js_ok  = file_exists( $paths['js_path'] ) && (int) filesize( $paths['js_path'] ) > 0;
		$css_ok = file_exists( $paths['css_path'] ) && (int) filesize( $paths['css_path'] ) > 0;

		if ( ! $js_ok || ! $css_ok ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'NetSuite Integration', 'netsuite-integration-for-woocommerce' ) . ':</strong> ';
			if ( ! $js_ok ) {
				echo esc_html__( 'Missing or empty assets/js/admin/index.js — re-upload the full plugin or run npm run build.', 'netsuite-integration-for-woocommerce' );
			} else {
				echo esc_html__( 'Missing or empty assets/js/admin/index.css — re-upload the assets/js/admin/ folder from a working install.', 'netsuite-integration-for-woocommerce' );
			}
			echo '</p></div>';
			return;
		}

		if ( ! wp_style_is( 'tmwni-react-css', 'enqueued' ) && ! wp_style_is( 'tmwni-react-css', 'done' ) ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'NetSuite Integration', 'netsuite-integration-for-woocommerce' ) . ':</strong> ';
			echo esc_html__( 'Admin stylesheet was not loaded. Disable CSS combine/minify for this plugin or clear cache, then reload.', 'netsuite-integration-for-woocommerce' );
			echo ' <code>' . esc_html( $paths['css_url'] ) . '</code></p></div>';
		}
	}

	/**
	 * Render NetSuite Internal ID field (read-only) and delete button on user profile.
	 *
	 * @param WP_User $user User object.
	 */
	public function render_user_profile_ns_field( $user ) {
		$ns_id = get_the_author_meta( 'ns_customer_internal_id', $user->ID );
		$ns_id = is_string( $ns_id ) ? trim( $ns_id ) : '';
		?>
		<table class="form-table">
			<tr>
				<th><label for="ns_customer_internal_id"><?php esc_html_e( 'NetSuite Internal ID', 'netsuite-integration-for-woocommerce' ); ?></label></th>
				<td>
					<input type="text"
						name="ns_customer_internal_id"
						id="ns_customer_internal_id"
						value="<?php echo esc_attr( $ns_id ); ?>"
						class="regular-text"
						readonly
						disabled
					/>
				</td>
				<td>
					<button type="button"
						class="button button-primary"
						id="delete_user_ns_id"
						data-user-id="<?php echo esc_attr( (string) $user->ID ); ?>"
						<?php echo empty( $ns_id ) ? ' disabled' : ''; ?>
					>
						<?php esc_html_e( 'Clear NetSuite ID', 'netsuite-integration-for-woocommerce' ); ?>
					</button>
				</td> 
			</tr>
		</table>
		<?php
	}

	/**
	 * Register the NetSuite Sales Order sync meta box on the order edit screen.
	 */
	public function add_meta_box() {
		tmns_hpos_add_meta_box(
			'woocommerce-netsuite-order-sync',
			__( 'NetSuite Sales Order Synchronization', 'netsuite-integration-for-woocommerce' ),
			array( $this, 'render_order_meta_box' ),
			'shop_order',
			'side',
			'high'
		);
	}

	/**
	 * Render order meta box: sync status and NetSuite IDs (order, invoice, external ID).
	 *
	 * @param WP_Post|WC_Order $post_or_order Post or order object (HPOS compatible).
	 */
	public function render_order_meta_box( $post_or_order_object ) {
		$post_id = $this->get_order_or_post_id( $post_or_order_object );

		// 'ns_record_type' meta was never actually written anywhere, so this
		// always fell through to treating every order as a Sales Order — check
		// which ID this specific order actually has instead (more reliable
		// than trusting a "current setting" too, since it reflects what this
		// order really synced as even if the site's setting changed since).
		$cash_sale_internal_id   = tm_ns_get_post_meta( $post_id, TMWNI_Settings::$ns_cash_sale_id, true );
		$record_type             = $cash_sale_internal_id ? 'cashsale.nl' : 'salesord.nl';
		$sales_order_internal_id = $cash_sale_internal_id ? $cash_sale_internal_id : tm_ns_get_post_meta( $post_id, TMWNI_Settings::$ns_order_id, true );

		if ( empty( $sales_order_internal_id ) ) {
			echo '<p>';
			echo esc_html__( 'This order has not been synced to NetSuite yet.', 'netsuite-integration-for-woocommerce' );
			echo '<br>';
			echo esc_html__( "Use the order action 'Sync to NetSuite' to sync it.", 'netsuite-integration-for-woocommerce' );
			echo '</p>';
		} else {
			echo '<p>';
			echo esc_html__( 'This order has been synced to NetSuite.', 'netsuite-integration-for-woocommerce' );
			echo '<br><br><strong>' . esc_html__( 'NS Internal Order ID', 'netsuite-integration-for-woocommerce' ) . ':</strong> ';
			echo esc_html( $sales_order_internal_id );
			echo '</p>';
		}


		$invoice_id = tm_ns_get_post_meta( $post_id, TMWNI_Settings::$ns_invoice_id, true );
		if ( ! empty( $invoice_id ) ) {
			echo '<p><strong>' . esc_html__( 'NS Invoice ID', 'netsuite-integration-for-woocommerce' ) . ':</strong> ' . esc_html( $invoice_id ) . '</p>';
		}

		$external_id = tm_ns_get_post_meta( $post_id, TMWNI_Settings::$ns_external_order_id, true );
		if ( ! empty( $external_id ) ) {
			echo '<p><strong>' . esc_html__( 'NS Order ID', 'netsuite-integration-for-woocommerce' ) . ':</strong> ' . esc_html( $external_id ) . '</p>';
		}

		/**
					* Order Custom meta box
					*
					* @since 1.0.0
		*/
		do_action( 'tm_ns_after_meta_box_sales_order', $post_or_order_object );
	}

	/**
	 * Get order or post ID in an HPOS-compatible way.
	 *
	 * @param WP_Post|WC_Order $post_or_order Post or order object.
	 * @return int
	 */
	private function get_order_or_post_id( $post_or_order_object ) {
		if ( class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() && is_a( $post_or_order_object, 'WC_Order' ) ) {
			return (int) $post_or_order_object->get_id();
		}
		global $post;
		return isset( $post->ID ) ? (int) $post->ID : 0;
	}

	/**
	 * Map settings submenu `page` slugs to the legacy `tab` query key consumed by the React app.
	 *
	 * @param string $page Current `$_GET['page']` value.
	 * @return string|null Tab value, or null when no mapping (e.g. main Dashboard).
	 */
	private static function tab_query_for_settings_page( $page ) {
		$page = is_string( $page ) ? $page : '';
		$tab  = array(
			'tmwni-general'   => 'general_settings',
			'tmwni-order'     => 'order_settings',
			'tmwni-product'   => 'product_import_settings',
			'tmwni-customer'  => 'customer_settings',
			'tmwni-inventory' => 'inventory_settings',
			'tmwni-logs'      => 'logs',
			'tmwni-help'      => 'help_settings',
		);
		return isset( $tab[ $page ] ) ? $tab[ $page ] : null;
	}

	/**
	 * Register the top-level NetSuite settings menu and page.
	 */
	public function register_admin_menu() {
		$cap = 'manage_woocommerce';

		// Single top-level menu page only. The React app's left sidebar
		// handles navigation between Dashboard / Setup / Inventory /
		// Customers / Orders / Products / Import-Export / Logs / Help via
		// HashRouter routes inside the same page. Sub-menus were removed
		// in the Phase-3 redesign so every legacy `?page=tmwni-foo` URL
		// is now redundant.
		add_menu_page(
			__( 'TM NetSuite', 'netsuite-integration-for-woocommerce' ),
			__( 'TM NetSuite', 'netsuite-integration-for-woocommerce' ),
			$cap,
			self::ADMIN_PAGE_SLUG,
			array( $this, 'render_settings_page' ),
			// dashicons-update conveys the "sync" nature of the integration
			// better than the generic gear icon used previously.
			'dashicons-update',
			56
		);
	}

	/**
	 * Catch old `?page=tmwni-foo` URLs and bounce them to the single
	 * `?page=tmwni` entry with the matching hash route. Lets us drop the
	 * WP submenu without breaking bookmarks the user may have shared.
	 */
	public function redirect_legacy_submenu_urls() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin-screen/routing check, not a form submission.
		if ( ! isset( $_GET['page'] ) ) {
return;
		}
		$legacy = array(
			'tmwni-general'   => 'general-settings',
			'tmwni-order'     => 'order',
			'tmwni-product'   => 'product-import',
			'tmwni-customer'  => 'customer',
			'tmwni-inventory' => 'inventory',
			'tmwni-logs'      => 'logs',
			'tmwni-help'      => 'help-support',
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- redirects legacy bookmarked URLs to the new page slug; not a form submission.
		$page   = sanitize_text_field( wp_unslash( $_GET['page'] ) );
		if ( ! isset( $legacy[ $page ] ) ) {
return;
		}
		$dest = admin_url( 'admin.php?page=' . self::ADMIN_PAGE_SLUG . '#/' . $legacy[ $page ] );
		wp_safe_redirect( $dest );
		exit;
	}

	/**
	 * Render the settings page (React root only).
	 */
	public function render_settings_page() {
		require_once TMWNI_DIR . 'inc/admin/admin-page.php';
	}

	/**
	 * AJAX handler: clear NetSuite customer internal ID for a user.
	 *
	 * Requires nonce and either edit_users capability or editing own profile.
	 * Responds with JSON for common.js (response.success / response.data.message).
	 */
	public function ajax_delete_user_ns_id() {
		ob_start();

		$user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
		if ( ! $user_id ) {
			ob_end_clean();
			wp_send_json_error( array( 'message' => __( 'Invalid user.', 'netsuite-integration-for-woocommerce' ) ) );
		}

		$can_edit = current_user_can( 'edit_users' ) || ( (int) get_current_user_id() === $user_id );
		if ( ! $can_edit ) {
			ob_end_clean();
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'netsuite-integration-for-woocommerce' ) ) );
		}

		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ), 'security_nonce' ) ) {
			ob_end_clean();
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'netsuite-integration-for-woocommerce' ) ) );
		}

		delete_user_meta( $user_id, TMWNI_Settings::$ns_customer_id );
		ob_end_clean();
		wp_send_json_success( array( 'message' => __( 'NetSuite ID cleared.', 'netsuite-integration-for-woocommerce' ) ) );
	}

	/**
	 * SOAP client for admin “refresh from NetSuite” dropdowns.
	 *
	 * @return \NetSuite\NetSuiteService|null Null when credentials are not configured.
	 */
	private function get_net_suite_service() {
		if ( ! TMWNI_Settings::is_soap_mode() || ! class_exists( 'SOAPClient', false ) ) {
			return null;
		}
		require_once TMWNI_DIR . 'inc/NS_Toolkit/src/NetSuiteService.php';
		try {
			return new \NetSuite\NetSuiteService( null, array( 'exceptions' => true ) );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Execute NetSuite logic that returns an internalId => label map; swallow errors (same as prior behavior).
	 *
	 * @param callable(\NetSuite\NetSuiteService): array<string, string> $callback Callback receiving the SOAP client.
	 * @return array<string, string>
	 */
	private function run_net_suite_id_label_callback( callable $callback ) {
		$service = $this->get_net_suite_service();
		if ( null === $service ) {
			return array();
		}
		try {
			return $callback( $service );
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/**
	 * Normalize a SOAP list property that may be one object or an array of objects.
	 *
	 * @param mixed $items Record list, baseRef list, etc.
	 * @return array<int, object>
	 */
	private function normalize_net_suite_list( $items ) {
		if ( empty( $items ) ) {
			return array();
		}
		return is_array( $items ) ? $items : array( $items );
	}

	/**
	 * Map NetSuite rows that expose internalId to option labels.
	 *
	 * @param array<int, object>            $records NetSuite objects with internalId.
	 * @param callable(object): string|null $label_fn Optional resolver; default prefers ->name.
	 * @return array<string, string>
	 */
	private function map_records_by_internal_id( array $records, ?callable $label_fn = null ) {
		$map = array();
		foreach ( $records as $record ) {
			if ( ! is_object( $record ) || ! isset( $record->internalId ) ) {
				continue;
			}
			$id = (string) $record->internalId;
			if ( null !== $label_fn ) {
				$map[ $id ] = $label_fn( $record );
			} elseif ( isset( $record->name ) ) {
				$map[ $id ] = (string) $record->name;
			} else {
				$map[ $id ] = '';
			}
		}
		return $map;
	}

	/**
	 * Whether a NetSuite search response reports success.
	 *
	 * @param object $response Value from NetSuiteService::search().
	 * @return bool
	 */
	private function net_suite_search_succeeded( $response ) {
		return ! empty( $response->searchResult->status->isSuccess );
	}

	/**
	 * Whether a NetSuite getAll response reports success.
	 *
	 * @param object $response Value from NetSuiteService::getAll().
	 * @return bool
	 */
	private function net_suite_get_all_succeeded( $response ) {
		return ! empty( $response->getAllResult->status->isSuccess );
	}

	/**
	 * Reusable “active only” filter for Item / Price Level / Tax searches.
	 *
	 * @return \NetSuite\Classes\SearchBooleanField
	 */
	private function net_suite_is_inactive_false_field() {
		$field              = new \NetSuite\Classes\SearchBooleanField();
		$field->searchValue = false;
		return $field;
	}

	/**
	 * Run a standard saved search and return record objects, or empty array if the call failed.
	 *
	 * @param \NetSuite\NetSuiteService              $service SOAP client.
	 * @param \NetSuite\Classes\SearchRecord $search  Concrete search (ItemSearch, PriceLevelSearch, …).
	 * @return array<int, object>
	 */
	private function net_suite_search_records( $service, $search ) {
		$request               = new \NetSuite\Classes\SearchRequest();
		$request->searchRecord = $search;
		$response              = $service->search( $request );

		if ( ! $this->net_suite_search_succeeded( $response ) ) {
			return array();
		}

		return $this->normalize_net_suite_list( $response->searchResult->recordList->record ?? null );
	}

	/**
	 * Pull dropdown values from NetSuite (getSelectValue), e.g. locations on inventory items.
	 *
	 * @param string $field       Field script ID (e.g. `location`).
	 * @param string $record_type Record type (e.g. `inventoryItem`).
	 * @return array<string, string> Internal ID => label for wp_option storage.
	 */
	public function getSettingsFromNS( $field, $record_type ) {
		$field       = is_scalar( $field ) ? (string) $field : '';
		$record_type = is_scalar( $record_type ) ? (string) $record_type : '';
		if ( '' === $field || '' === $record_type ) {
			return array();
		}

		return $this->run_net_suite_id_label_callback(
			function ( $service ) use ( $field, $record_type ) {
				$description             = new \NetSuite\Classes\GetSelectValueFieldDescription();
				$description->recordType = $record_type;
				$description->field      = $field;

				$map         = array();
				$page_index  = 0;
				$total_pages = 1;

				while ( $page_index < $total_pages ) {
					$request                   = new \NetSuite\Classes\GetSelectValueRequest();
					$request->fieldDescription = $description;
					$request->pageIndex        = $page_index;

					$response = $service->getSelectValue( $request );
					if ( empty( $response->getSelectValueResult ) ) {
						break;
					}

					$result = $response->getSelectValueResult;
					if ( empty( $result->status ) || empty( $result->status->isSuccess ) ) {
						break;
					}

					$total_pages = max( 1, (int) ( $result->totalPages ?? 1 ) );

					foreach ( $this->normalize_net_suite_list( $result->baseRefList->baseRef ?? null ) as $ref ) {
						if ( is_object( $ref ) && isset( $ref->internalId ) ) {
							$map[ (string) $ref->internalId ] = isset( $ref->name ) ? (string) $ref->name : '';
						}
					}

					++$page_index;
				}

				return $map;
			}
		);
	}

	/**
	 * Fetch active NetSuite price levels (SOAP search).
	 *
	 * @return array<string, string> Internal ID => name for `netstuite_price_levels`.
	 */
	public function getPriceLevels() {
		return $this->run_net_suite_id_label_callback(
			function ( $service ) {
				$search                    = new \NetSuite\Classes\PriceLevelSearch();
				$search->basic             = new \NetSuite\Classes\PriceLevelSearchBasic();
				$search->basic->isInactive = $this->net_suite_is_inactive_false_field();

				$records = $this->net_suite_search_records( $service, $search );

				return $this->map_records_by_internal_id(
					$records,
					function ( $record ) {
						return isset( $record->name ) ? (string) $record->name : '';
					}
				);
			}
		);
	}

	/**
	 * Fetch NetSuite currencies (getAll; supported for static lists).
	 *
	 * @return array<string, string> Internal ID => name for `netstuite_price_currency`.
	 */
	public function getPriceCurrencies() {
		return $this->run_net_suite_id_label_callback(
			function ( $service ) {
				$record             = new \NetSuite\Classes\GetAllRecord();
				$record->recordType = \NetSuite\Classes\GetAllRecordType::CURRENCY;

				$request         = new \NetSuite\Classes\GetAllRequest();
				$request->record = $record;

				$response = $service->getAll( $request );
				if ( ! $this->net_suite_get_all_succeeded( $response ) ) {
					return array();
				}

				$rows = $this->normalize_net_suite_list( $response->getAllResult->recordList->record ?? null );

				return $this->map_records_by_internal_id(
					$rows,
					function ( $currency ) {
						if ( isset( $currency->name ) && '' !== (string) $currency->name ) {
							return (string) $currency->name;
						}
						if ( isset( $currency->symbol ) ) {
							return (string) $currency->symbol;
						}
						return '';
					}
				);
			}
		);
	}

	/**
	 * Discount items (Item type discount) for promotion mapping.
	 *
	 * @return array<string, string> Internal ID => label for `netsuite_promo_discountItem`.
	 */
	public function getDiscountItems() {
		return $this->run_net_suite_id_label_callback(
			function ( $service ) {
				$search        = new \NetSuite\Classes\ItemSearch();
				$search->basic = new \NetSuite\Classes\ItemSearchBasic();

				$item_types                = new \NetSuite\Classes\SearchEnumMultiSelectField();
				$item_types->operator      = 'anyOf';
				$item_types->searchValue   = array( \NetSuite\Classes\ItemType::_DISCOUNT );
				$search->basic->type       = $item_types;
				$search->basic->isInactive = $this->net_suite_is_inactive_false_field();

				$records = $this->net_suite_search_records( $service, $search );

				return $this->map_records_by_internal_id(
					$records,
					function ( $item ) {
						if ( isset( $item->displayName ) && '' !== (string) $item->displayName ) {
							return (string) $item->displayName;
						}
						if ( isset( $item->itemId ) && '' !== (string) $item->itemId ) {
							return (string) $item->itemId;
						}
						if ( isset( $item->name ) ) {
							return (string) $item->name;
						}
						return '';
					}
				);
			}
		);
	}

	/**
	 * Sales tax items + tax groups (merged) for order line tax mapping.
	 *
	 * @return array<string, string> Internal ID => label for `netsuite_tax_codes`.
	 */
	public function getTaxCodes() {
		return $this->run_net_suite_id_label_callback(
			function ( $service ) {
				$sales_tax                    = new \NetSuite\Classes\SalesTaxItemSearch();
				$sales_tax->basic             = new \NetSuite\Classes\SalesTaxItemSearchBasic();
				$sales_tax->basic->isInactive = $this->net_suite_is_inactive_false_field();

				$sales_tax_map = $this->map_records_by_internal_id(
					$this->net_suite_search_records( $service, $sales_tax ),
					function ( $item ) {
						if ( isset( $item->displayName ) && '' !== (string) $item->displayName ) {
							return (string) $item->displayName;
						}
						if ( isset( $item->name ) && '' !== (string) $item->name ) {
							return (string) $item->name;
						}
						if ( isset( $item->itemId ) ) {
							return (string) $item->itemId;
						}
						return '';
					}
				);

				$tax_group                    = new \NetSuite\Classes\TaxGroupSearch();
				$tax_group->basic             = new \NetSuite\Classes\TaxGroupSearchBasic();
				$tax_group->basic->isInactive = $this->net_suite_is_inactive_false_field();

				$tax_group_map = $this->map_records_by_internal_id(
					$this->net_suite_search_records( $service, $tax_group ),
					function ( $group ) {
						if ( isset( $group->description ) && '' !== (string) $group->description ) {
							return (string) $group->description;
						}
						if ( isset( $group->itemId ) ) {
							return (string) $group->itemId;
						}
						return '';
					}
				);

				// Tax groups win on duplicate internal IDs (matches prior sequential merge behavior).
				return array_merge( $sales_tax_map, $tax_group_map );
			}
		);
	}

	/**
	 * Fetch active NetSuite locations (SOAP search).
	 *
	 * @return array<string, string> Internal ID => name for `netstuite_locations`.
	 */
	public function getLocations() {
		return $this->run_net_suite_id_label_callback(
			function ( $service ) {
				$search                    = new \NetSuite\Classes\LocationSearch();
				$search->basic             = new \NetSuite\Classes\LocationSearchBasic();
				$search->basic->isInactive = $this->net_suite_is_inactive_false_field();

				$records = $this->net_suite_search_records( $service, $search );

				return $this->map_records_by_internal_id(
					$records,
					function ( $record ) {
						return isset( $record->name ) ? (string) $record->name : '';
					}
				);
			}
		);
	}

	/**
	 * Render JS for "Clear NetSuite ID" button on user profile screens.
	 *
	 * Uses existing AJAX action `tm_clear_customer_ns_id` and nonce `security_nonce`.
	 */
	public function render_user_profile_ns_script() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'profile', 'user-edit' ), true ) ) {
			return;
		}
		$nonce = wp_create_nonce( 'security_nonce' );
		?>
		<script type="text/javascript">
		(function () {
			var btn = document.getElementById('delete_user_ns_id');
			if (!btn || typeof window.ajaxurl === 'undefined') {
				return;
			}

			btn.addEventListener('click', function () {
				if (btn.disabled) {
					return;
				}
				var userId = btn.getAttribute('data-user-id');
				if (!userId) {
					return;
				}
				var formData = new URLSearchParams();
				formData.append('action', 'tm_clear_customer_ns_id');
				formData.append('user_id', userId);
				formData.append('nonce', '<?php echo esc_js( $nonce ); ?>');

				btn.disabled = true;
				fetch(window.ajaxurl, {
					method: 'POST',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
					body: formData.toString(),
					credentials: 'same-origin'
				})
					.then(function (resp) { return resp.json(); })
					.then(function (data) {
						if (!data || !data.success) {
							var msg = (data && data.data && data.data.message) ? data.data.message : 'Unable to clear NetSuite ID.';
							alert(msg);
							btn.disabled = false;
							return;
						}
						var input = document.getElementById('ns_customer_internal_id');
						if (input) {
							input.value = '';
						}
						alert((data.data && data.data.message) ? data.data.message : 'NetSuite ID cleared.');
					})
					.catch(function () {
						alert('Request failed. Please try again.');
						btn.disabled = false;
					});
			});
		})();
		</script>
		<?php
	}
}

TMWNI_Admin_Loader::get_instance();
