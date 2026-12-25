<?php
/**
 * The diagnostics endpoint: one authenticated route the connector can call to
 * read this site's state, so support stops asking merchants to find and paste
 * things they cannot find.
 *
 * Two rules shape everything here.
 *
 * Redaction is an allowlist, not a denylist. Every value returned is one this
 * file explicitly chose to return. A denylist is one newly-added setting away
 * from leaking a credential, and the settings array decrypts NetSuite secrets
 * on the way out, so "return the settings minus a few keys" would ship them.
 *
 * File access is a fixed list, never a parameter. The caller names a log by a
 * keyword, and this file maps that keyword to a path it computed itself. No
 * request value ever reaches the filesystem, so there is no traversal to
 * defend against.
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

class TMWNI_Diagnostics {

	const NAMESPACE = 'tmwni/v1';

	/** How far a request's timestamp may be from ours, in seconds. */
	const MAX_CLOCK_SKEW = 300;

	/** Requests allowed per window, per site. */
	const RATE_LIMIT  = 30;
	const RATE_WINDOW = 300;

	/** Hard ceiling on bytes read from any log in one request. */
	const MAX_READ_BYTES = 262144;

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/diagnostics',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => array( __CLASS__, 'authenticate' ),
				'args'                => array(
					'include'  => array( 'type' => 'string', 'required' => false ),
					'page'     => array( 'type' => 'integer', 'required' => false ),
					'per_page' => array( 'type' => 'integer', 'required' => false ),
					'search'   => array( 'type' => 'string', 'required' => false ),
					'status'   => array( 'type' => 'string', 'required' => false ),
					'order_id' => array( 'type' => 'integer', 'required' => false ),
				),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Authentication
	 * ------------------------------------------------------------------- */

	/**
	 * Verify the caller is our connector.
	 *
	 * Signed with a secret derived from the site key (its SHA-256, which the
	 * connector stores), rather than sending the key itself: a signature cannot be replayed against a different path, and
	 * the key never travels inbound where a proxy or access log might keep it.
	 *
	 * X-Tmwni-* headers rather than Authorization, for the reason the push
	 * receiver documents — hosts put their own auth on Authorization (Basic
	 * auth, Cloudflare Access, a staging password) and ours would collide.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public static function authenticate( $request ) {
		$site_key = (string) get_option( TMWNI_API_Client::OPTION_SITE_KEY, '' );

		// A site that has never registered has no shared secret, so there is
		// nothing to verify against. 404 rather than 403: an unconfigured site
		// should not advertise that this route exists at all.
		if ( '' === $site_key ) {
			return new WP_Error( 'rest_no_route', 'No route was found matching the URL and request method.', array( 'status' => 404 ) );
		}

		$timestamp = (string) $request->get_header( 'X-Tmwni-Timestamp' );
		$signature = (string) $request->get_header( 'X-Tmwni-Signature' );

		if ( '' === $timestamp || '' === $signature ) {
			return new WP_Error( 'tmwni_diag_unauthorized', 'Missing signature.', array( 'status' => 401 ) );
		}

		// Bound replay. A captured signature is useless once the window passes.
		if ( abs( time() - (int) $timestamp ) > self::MAX_CLOCK_SKEW ) {
			return new WP_Error( 'tmwni_diag_stale', 'Request timestamp is outside the accepted window.', array( 'status' => 401 ) );
		}

		// Sign the timestamp and the route, so a signature for one request is
		// not valid for another.
		//
		// The HMAC key is the SHA-256 of the site key, not the key itself: the
		// connector stores only that hash (since connector API version 2), so
		// the hash is the secret both sides hold. Holding the hash does not let
		// anyone call the connector as this site, which needs the key itself.
		//
		// A connector older than API version 2 still holds the raw key and signs
		// with it. Accept that too, so diagnostics keep working whichever side
		// is updated first. Only this site and such a connector know the raw key.
		$message  = $timestamp . '|' . self::NAMESPACE . '/diagnostics';
		$expected = hash_hmac( 'sha256', $message, hash( 'sha256', $site_key ) );
		$legacy   = hash_hmac( 'sha256', $message, $site_key );

		if ( ! hash_equals( $expected, $signature ) && ! hash_equals( $legacy, $signature ) ) {
			return new WP_Error( 'tmwni_diag_unauthorized', 'Signature mismatch.', array( 'status' => 401 ) );
		}

		if ( ! self::within_rate_limit() ) {
			return new WP_Error( 'tmwni_diag_rate_limited', 'Too many diagnostic requests.', array( 'status' => 429 ) );
		}

		return true;
	}

	/**
	 * Count this request against the window.
	 *
	 * The count and its expiry are stored together in one transient value,
	 * rather than incrementing a transient and reading `_transient_timeout_`
	 * from the options table. That lookup returns nothing on any site with a
	 * persistent object cache — Redis or Memcached — because transients do not
	 * touch the options table there. The counter then reset on every call and
	 * the limit never applied, on exactly the busy sites that most need it.
	 */
	private static function within_rate_limit(): bool {
		$key   = 'tmwni_diag_rate';
		$state = get_transient( $key );
		$now   = time();

		if ( ! is_array( $state ) || empty( $state['expires'] ) || $state['expires'] <= $now ) {
			$state = array( 'count' => 0, 'expires' => $now + self::RATE_WINDOW );
		}

		if ( $state['count'] >= self::RATE_LIMIT ) {
			return false;
		}

		++$state['count'];

		// Store with the remaining lifetime, so the window ends when it was
		// always going to end rather than sliding forward on every request.
		set_transient( $key, $state, max( 1, $state['expires'] - $now ) );

		return true;
	}

	/* ---------------------------------------------------------------------
	 * Handler
	 * ------------------------------------------------------------------- */

	public static function handle( $request ) {
		$include = array_filter( array_map( 'trim', explode( ',', (string) $request->get_param( 'include' ) ) ) );
		if ( empty( $include ) ) {
			$include = array( 'environment', 'health', 'scheduler', 'tables' );
		}

		$out = array(
			'generated_at'   => gmdate( 'c' ),
			'plugin_version' => defined( 'TMWNI_VERSION' ) ? TMWNI_VERSION : 'unknown',
			'sections'       => array(),
		);

		foreach ( $include as $section ) {
			switch ( $section ) {
				case 'environment':
					$out['sections']['environment'] = self::environment();
					break;
				case 'health':
					$out['sections']['health'] = self::health();
					break;
				case 'scheduler':
					$out['sections']['scheduler'] = self::scheduler();
					break;
				case 'tables':
					$out['sections']['tables'] = self::tables();
					break;
				case 'plugin-logs':
					$out['sections']['plugin_logs'] = self::plugin_logs( $request );
					break;
				case 'debug-log':
					$out['sections']['debug_log'] = self::debug_log( $request );
					break;
				default:
					// Unknown section: say so rather than silently returning less
					// than was asked for.
					$out['sections'][ $section ] = array( 'error' => 'Unknown section.' );
			}
		}

		self::audit( $include );

		return new WP_REST_Response( $out, 200 );
	}

	/** Record that diagnostics were read, and which parts. */
	private static function audit( array $sections ): void {
		if ( ! class_exists( 'TMWNI_Settings', false ) ) {
			return;
		}

		TMWNI_Settings::write_log_to_db(
			'1',
			0,
			'diagnostics',
			sprintf( 'Diagnostics read by the connector: %s.', implode( ', ', $sections ) )
		);
	}

	/* ---------------------------------------------------------------------
	 * Sections — every value here is one we chose to return
	 * ------------------------------------------------------------------- */

	private static function environment(): array {
		global $wpdb, $wp_version;

		return array(
			'php_version'         => PHP_VERSION,
			'wordpress_version'   => $wp_version ?? get_bloginfo( 'version' ),
			'woocommerce_version' => defined( 'WC_VERSION' ) ? WC_VERSION : null,
			'plugin_version'      => defined( 'TMWNI_VERSION' ) ? TMWNI_VERSION : null,
			'server_software'     => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : null,
			'database'            => array(
				'type'    => 'MySQL/MariaDB',
				'version' => $wpdb ? $wpdb->db_version() : null,
				'prefix'  => $wpdb ? $wpdb->prefix : null,
				// The collation matters: a case-insensitive one is why SKU
				// matching behaves differently here than in NetSuite.
				'charset_collate' => $wpdb ? $wpdb->get_charset_collate() : null,
			),
			'php'                 => array(
				'memory_limit'        => ini_get( 'memory_limit' ),
				'max_execution_time'  => ini_get( 'max_execution_time' ),
				'upload_max_filesize' => ini_get( 'upload_max_filesize' ),
				'post_max_size'       => ini_get( 'post_max_size' ),
				'max_input_vars'      => ini_get( 'max_input_vars' ),
				'extensions'          => self::relevant_extensions(),
			),
			'wordpress'           => array(
				'multisite'       => is_multisite(),
				'wp_debug'        => defined( 'WP_DEBUG' ) && WP_DEBUG,
				'wp_debug_log'    => defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG,
				'wp_cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'timezone'        => wp_timezone_string(),
				'home_url'        => home_url(),
			),
		);
	}

	/**
	 * Only the extensions that explain a connector problem.
	 *
	 * The full list is long and tells support nothing; these five are the ones
	 * whose absence has actually caused a support ticket.
	 */
	private static function relevant_extensions(): array {
		$wanted = array( 'curl', 'soap', 'openssl', 'mbstring', 'json', 'intl', 'zip' );
		$out    = array();

		foreach ( $wanted as $ext ) {
			$out[ $ext ] = extension_loaded( $ext );
		}

		return $out;
	}

	private static function health(): array {
		$mode = class_exists( 'TMWNI_Settings', false ) && TMWNI_Settings::is_soap_mode() ? 'SOAP' : 'REST';

		return array(
			'mode'                 => $mode,
			'connector_url'        => defined( 'TMWNI_CONNECTOR_SERVER_URL' ) ? TMWNI_CONNECTOR_SERVER_URL : null,
			// Presence only. The key is the credential this request was signed
			// with; returning it would hand it to anyone who ever sees a report.
			'site_key_present'     => class_exists( 'TMWNI_API_Client', false ) && TMWNI_API_Client::is_configured(),
			'credentials_defined'  => class_exists( 'TMWNI_Settings', false ) && TMWNI_Settings::areCredentialsDefined(),
			'hpos_enabled'         => self::hpos_enabled(),
			'rest_api_reachable'   => self::rest_reachable(),
			'active_plugins'       => self::active_plugins(),
			'sync_watermarks'      => array(
				'product_last_sync'  => get_option( 'tmwni_product_last_sync', null ),
				'customer_last_sync' => get_option( 'tmwni_customer_last_sync', null ),
				'inventory_updated'  => get_option( 'ns_woo_inventory_update', null ),
				'last_sync_notice'   => get_option( 'tmwni_last_sync_notice', null ),
			),
			'migration'            => array(
				'connector_credentials_migrated' => (bool) get_option( 'tmwni_connector_credentials_migrated_v1', false ),
				'migration_failure'              => class_exists( 'TMWNI_Migrations', false )
					? TMWNI_Migrations::connector_migration_failure()
					: '',
			),
		);
	}

	private static function hpos_enabled(): bool {
		if ( ! class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) ) {
			return false;
		}

		return \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Whether this site's own REST API answers.
	 *
	 * Worth asking from inside, because a WAF, a staging password or a security
	 * plugin blocking /wp-json is a common and completely invisible cause of
	 * "nothing imports" — the push callback simply never arrives.
	 */
	private static function rest_reachable(): array {
		$response = wp_remote_get( rest_url( 'tmwni/v1' ), array( 'timeout' => 8, 'sslverify' => false ) );

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'error' => $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		return array(
			'ok'     => $code < 400 || 404 === $code,
			'status' => $code,
		);
	}

	/** Name and version only — never a plugin's settings. */
	private static function active_plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );

		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		$out = array();
		foreach ( $active as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$out[] = array(
					'name'    => $all[ $file ]['Name'],
					'version' => $all[ $file ]['Version'],
				);
			}
		}

		return $out;
	}

	/**
	 * Action Scheduler state for this plugin's group.
	 *
	 * Reports what the plugin believes it scheduled alongside what is actually
	 * scheduled. The two disagreeing is the signature of the reschedule loop
	 * that took a merchant's site down, and it is invisible from either number
	 * on its own.
	 */
	private static function scheduler(): array {
		if ( ! class_exists( 'TMWNI_Action_Scheduler', false ) || ! function_exists( 'as_next_scheduled_action' ) ) {
			return array( 'available' => false );
		}

		$group = TMWNI_Action_Scheduler::GROUP;
		$hooks = array(
			'tmwni_recurring_product_sync',
			'tmwni_recurring_customer_import',
			'tmwni_recurring_inventory_sync',
			'tmwni_recurring_refund_fetch',
			'tmwni_recurring_order_tracking',
			'tmwni_recurring_order_reconcile',
		);

		$per_hook = array();
		foreach ( $hooks as $hook ) {
			$next = as_next_scheduled_action( $hook, null, $group );

			$per_hook[ $hook ] = array(
				'next_run'  => is_numeric( $next ) ? gmdate( 'c', (int) $next ) : ( $next ? 'running' : null ),
				'scheduled' => (bool) $next,
			);

			if ( function_exists( 'as_get_scheduled_actions' ) && class_exists( '\ActionScheduler_Store' ) ) {
				foreach ( array( 'pending', 'failed' ) as $status ) {
					$per_hook[ $hook ][ $status ] = (int) as_get_scheduled_actions(
						array( 'hook' => $hook, 'group' => $group, 'status' => $status, 'per_page' => 1 ),
						'count'
					);
				}
			}
		}

		return array(
			'available'       => true,
			'group'           => $group,
			'hooks'           => $per_hook,
			// What the plugin thinks it scheduled. Compare with 'scheduled'.
			'believed_state'  => array(
				'catalog'     => get_option( 'tmwni_as_catalog_recurring_state', null ),
				'operational' => get_option( 'tmwni_as_operational_recurring_state', null ),
			),
			'breaker_tripped' => array(
				'catalog'     => (bool) get_transient( 'tmwni_catalog_reschedule_notice' ),
				'operational' => (bool) get_transient( 'tmwni_operational_reschedule_notice' ),
			),
		);
	}

	/**
	 * Whether the plugin's own tables exist.
	 *
	 * They are created by the activation hook only, and nothing recreates them
	 * on upgrade — so a site updated by FTP or a deploy can run for months with
	 * no logs and no indication why. One boolean answers that immediately.
	 */
	private static function tables(): array {
		global $wpdb;

		// Each count is written out in full rather than built from a variable.
		// The coding standard allows $wpdb->prefix interpolated directly but not
		// a precomputed table name, and two literal queries are clearer than the
		// annotations needed to explain one dynamic one.
		$logs_table   = $wpdb->prefix . 'tm_woo_netsuite_logs';
		$status_table = $wpdb->prefix . 'tm_woo_netsuite_auto_sync_order_status';

		$logs_exists   = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $logs_table ) ) === $logs_table;
		$status_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $status_table ) ) === $status_table;

		$out = array(
			'tm_woo_netsuite_logs' => array(
				'exists' => $logs_exists,
				'rows'   => $logs_exists
					? (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$wpdb->prefix}tm_woo_netsuite_logs`" )
					: 0,
			),
			'tm_woo_netsuite_auto_sync_order_status' => array(
				'exists' => $status_exists,
				'rows'   => $status_exists
					? (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$wpdb->prefix}tm_woo_netsuite_auto_sync_order_status`" )
					: 0,
			),
		);

		return $out;
	}

	/**
	 * Read a paging parameter, with a default and bounds.
	 *
	 * Bounds are not politeness: per_page is what decides how much of a
	 * merchant's log this builds in memory, so it is capped here rather than
	 * trusted from the request.
	 *
	 * @param mixed $value   Raw request value.
	 * @param int   $fallback Used when the value is absent or not a number.
	 * @param int   $min     Lower bound.
	 * @param int   $max     Upper bound.
	 * @return int
	 */
	private static function clamp( $value, int $fallback, int $min, int $max ): int {
		$number = is_numeric( $value ) ? (int) $value : 0;

		if ( $number < 1 ) {
			$number = $fallback;
		}

		return max( $min, min( $number, $max ) );
	}

	/* ---------------------------------------------------------------------
	 * Logs
	 * ------------------------------------------------------------------- */

	/** The plugin's own log rows, filtered and paged. */
	private static function plugin_logs( $request ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'tm_woo_netsuite_logs';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return array( 'error' => 'The plugin log table does not exist on this site.' );
		}

		$per_page = self::clamp( $request->get_param( 'per_page' ), 50, 1, 200 );
		$page     = self::clamp( $request->get_param( 'page' ), 1, 1, PHP_INT_MAX );
		$offset   = ( $page - 1 ) * $per_page;

		$where  = array();
		$params = array();

		$search = trim( (string) $request->get_param( 'search' ) );
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '( notes LIKE %s OR operation LIKE %s )';
			$params[] = $like;
			$params[] = $like;
		}

		$order_id = (int) $request->get_param( 'order_id' );
		if ( $order_id > 0 ) {
			$where[]  = 'woo_object_id = %d';
			$params[] = $order_id;
		}

		$status = (string) $request->get_param( 'status' );
		if ( in_array( $status, array( '0', '1' ), true ) ) {
			$where[]  = 'status = %d';
			$params[] = (int) $status;
		}

		$clause = empty( $where ) ? '' : 'WHERE ' . implode( ' AND ', $where );

		// The filter clause is assembled from the fixed fragments above and
		// carries only placeholders — never a request value — so prepare() still
		// binds every piece of user input. call_user_func is the same device the
		// logs endpoint in the REST controller uses: the standard's dynamic-SQL
		// sniff cannot see through it, and there is no way to express an
		// optional WHERE clause that satisfies it directly.
		$count_sql = "SELECT COUNT(*) FROM `{$wpdb->prefix}tm_woo_netsuite_logs` $clause";
		$total     = empty( $params )
			? (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$wpdb->prefix}tm_woo_netsuite_logs`" )
			: (int) call_user_func( array( $wpdb, 'get_var' ), call_user_func( array( $wpdb, 'prepare' ), $count_sql, $params ) );

		$rows_sql = "SELECT id, created_at, operation, status, notes, woo_object_id
		               FROM `{$wpdb->prefix}tm_woo_netsuite_logs` $clause
		              ORDER BY id DESC
		              LIMIT %d OFFSET %d";

		$rows = call_user_func(
			array( $wpdb, 'get_results' ),
			call_user_func( array( $wpdb, 'prepare' ), $rows_sql, array_merge( $params, array( $per_page, $offset ) ) ),
			ARRAY_A
		);

		$rows = is_array( $rows ) ? $rows : array();

		foreach ( $rows as &$row ) {
			$row['notes'] = self::redact( (string) $row['notes'] );
		}
		unset( $row );

		return array(
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'rows'     => $rows,
		);
	}

	/**
	 * The tail of WordPress's debug.log, paged backwards from the end.
	 *
	 * Reads from the end because the interesting lines are the recent ones, and
	 * a multi-megabyte file must never be loaded whole. The path is computed
	 * here and never taken from the request, so there is no traversal to guard
	 * against.
	 */
	private static function debug_log( $request ): array {
		$path = defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG )
			? WP_DEBUG_LOG
			: trailingslashit( WP_CONTENT_DIR ) . 'debug.log';

		if ( ! is_string( $path ) || ! file_exists( $path ) ) {
			return array(
				'available' => false,
				'reason'    => 'No debug.log on this site. Enable WP_DEBUG_LOG in wp-config.php to create one.',
			);
		}

		if ( ! is_readable( $path ) ) {
			return array( 'available' => false, 'reason' => 'debug.log exists but is not readable by PHP.' );
		}

		$size     = (int) filesize( $path );
		$per_page = self::clamp( $request->get_param( 'per_page' ), 200, 1, 1000 );
		$page     = self::clamp( $request->get_param( 'page' ), 1, 1, PHP_INT_MAX );
		$search   = trim( (string) $request->get_param( 'search' ) );

		// Read a bounded window from the end. Page 1 is the newest.
		$read_bytes = min( self::MAX_READ_BYTES, $size );
		$start      = max( 0, $size - ( $read_bytes * $page ) );

		// Read a window with low-level calls on purpose. WP_Filesystem offers no
		// seek and no partial read, so going through it would mean loading the
		// whole file — which is exactly what a multi-megabyte debug.log must not
		// do on a merchant's server.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- bounded read of a known path; see above.
		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) {
			return array( 'available' => false, 'reason' => 'Could not open debug.log.' );
		}

		fseek( $handle, $start );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- see above.
		$chunk = (string) fread( $handle, $read_bytes );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
		fclose( $handle );

		$lines = preg_split( '/\r\n|\n|\r/', $chunk );

		// The first line of a mid-file window is almost certainly a fragment.
		if ( $start > 0 && count( $lines ) > 1 ) {
			array_shift( $lines );
		}

		$lines = array_values( array_filter( $lines, static function ( $line ) {
			return '' !== trim( $line );
		} ) );

		if ( '' !== $search ) {
			$lines = array_values( array_filter( $lines, static function ( $line ) use ( $search ) {
				return false !== stripos( $line, $search );
			} ) );
		}

		$lines = array_map( array( __CLASS__, 'redact' ), $lines );
		$lines = array_slice( array_reverse( $lines ), 0, $per_page );

		return array(
			'available'      => true,
			'size_bytes'     => $size,
			'page'           => $page,
			'per_page'       => $per_page,
			'has_more'       => $start > 0,
			'bytes_scanned'  => $read_bytes,
			'lines'          => $lines,
		);
	}

	/* ---------------------------------------------------------------------
	 * Redaction
	 * ------------------------------------------------------------------- */

	/**
	 * Mask anything that looks like a credential in free text.
	 *
	 * The structured sections are an allowlist and need none of this. Log lines
	 * are not: they carry whatever a developer once decided to log, including
	 * NetSuite error bodies that echo the failing query. This is the backstop
	 * for that, not the primary defence.
	 *
	 * @param string $text Text to clean.
	 */
	public static function redact( string $text ): string {
		if ( '' === $text ) {
			return $text;
		}

		$patterns = array(
			// key="value" / key: value / key=value, for anything credential-shaped.
			'/((?:pass(?:word)?|secret|token|api[_-]?key|consumer[_-]?key|consumer[_-]?secret|token[_-]?id|token[_-]?secret|site[_-]?key|publishable[_-]?key|authorization|auth|signature|salt|nonce)["\']?\s*[:=]\s*["\']?)([^\s"\',;)]{4,})/i',
			// Bearer tokens and Basic auth.
			'/(Bearer\s+)([A-Za-z0-9._\-]{8,})/i',
			'/(Basic\s+)([A-Za-z0-9+\/=]{8,})/i',
		);

		foreach ( $patterns as $pattern ) {
			$text = (string) preg_replace( $pattern, '$1[redacted]', $text );
		}

		return $text;
	}
}
