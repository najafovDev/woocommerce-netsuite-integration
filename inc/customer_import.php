<?php
/**
 * NetSuite customer import: sync customers from NetSuite to WooCommerce (WordPress users).
 *
 * Uses saved Customer Settings: enable_customer_import, customer_import_frequency,
 * customer_import_types, ns_woo_customer_sync_identifier, customer_import_role, customer_fields.
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class TMWNI_Customer_Import
 *
 * Same pattern as TMWNI_Product_Sync: cron + background process for automatic sync,
 * manual sync (inline or via GET) with optional redirect.
 */
class TMWNI_Customer_Import {


	/**
	 * Cached Customer Settings option subset.
	 *
	 * @var array
	 */
	protected $settings = array();

	/**
	 * Field mapping from Customer Settings.
	 *
	 * @var array
	 */
	protected $customer_fields = array();

	/**
	 * Default WordPress role for imported users.
	 *
	 * @var string
	 */
	protected $default_role = 'customer';

	/**
	 * Optional NetSuite script ID for "sync to Woo" filter (e.g. custentity_sync_to_woo).
	 *
	 * @var string
	 */
	protected $sync_identifier = '';

	/**
	 * Background queue worker when Action Scheduler is unavailable.
	 *
	 * @var TMWNI_Customer_Sync_Process|null
	 */
	public $customer_sync_process;

	public function __construct() {
		if ( class_exists( 'WP_Background_Process', false ) ) {
			tmwni_require_wp_background_fallbacks();
			$this->customer_sync_process = new TMWNI_Customer_Sync_Process();
		} else {
			$this->customer_sync_process = null;
		}

		add_action( 'init', array( $this, 'register_cron' ) );
		// Manual URL trigger: runs on its own dedicated hook, completely separate from register_cron().
		add_action( 'init', array( $this, 'handle_manual_url_trigger' ), 5 );
		// Cron: Action Scheduler when available; else WP_Background_Process.
		add_action( 'tm_ns_fetch_customer', array( $this, 'schedule_customer_import_sync' ) );
		$this->load_settings();
	}

	/**
	 * Schedule customer import via Action Scheduler (deduped).
	 */
	public function schedule_customer_import_sync() {
		if ( class_exists( 'TMWNI_Action_Scheduler' ) && TMWNI_Action_Scheduler::is_available() ) {
			TMWNI_Action_Scheduler::maybe_schedule_customer_import_sync();
			return;
		}
		if ( $this->customer_sync_process ) {
			$this->sync_customers_to_woo( array() );
			return;
		}
		$this->sync_customers_to_woo( array( 'manual' => true ) );
	}

	/**
	 * Handle ?customer_sync=1 URL trigger.
	 * Hooked to init at priority 5 — runs independently, never blocked by register_cron() logic.
	 * Generate the URL: wp_nonce_url( admin_url( '?customer_sync=1' ), 'tmwni_customer_sync' )
	 */
	public function handle_manual_url_trigger() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- this only decides whether to enter the handler; the nonce is verified just below before anything runs.
		if ( ! isset( $_GET['customer_sync'] ) || 1 !== (int) $_GET['customer_sync'] ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to run customer import.', 'netsuite-integration-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		if ( empty( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'tmwni_customer_sync' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'netsuite-integration-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$this->load_settings();
		$this->sync_customers_to_woo( array( 'manual' => true ) );
		wp_safe_redirect( add_query_arg( 'customer_sync_done', 1, admin_url( 'admin.php?page=tmwni&tab=logs' ) ) );
		exit;
	}

	/**
	 * Schedule or unschedule customer sync cron based on Customer Settings.
	 * When enabled with no frequency set, defaults to hourly.
	 */
	public function register_cron() {
		global $TMWNI_OPTIONS;

		$enabled   = ! empty( $TMWNI_OPTIONS['enable_customer_import'] ) && TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['enable_customer_import'] );
		$frequency = ! empty( $TMWNI_OPTIONS['customer_import_frequency'] ) ? strtolower( sanitize_text_field( $TMWNI_OPTIONS['customer_import_frequency'] ) ) : 'hourly';

		if ( ! $enabled ) {
			wp_clear_scheduled_hook( 'tm_ns_fetch_customer' );

			// Only re-sync Action Scheduler on the enabled → disabled transition —
			// NOT on every page load. invalidate_recurring_catalog_schedule()
			// deletes the shared schedule hash, which forces the recurring catalog
			// actions (product/inventory too, not just this one) to be torn down
			// and re-created 60s out; running it unconditionally here meant every
			// request reset those jobs' next-run to "1 minute from now", so the
			// hourly syncs never actually fired on an active site.
			if ( false !== get_option( 'tmwni_customer_sync_cron_frequency', false ) ) {
				delete_option( 'tmwni_customer_sync_cron_frequency' );
				if ( class_exists( 'TMWNI_Action_Scheduler', false ) ) {
					TMWNI_Action_Scheduler::invalidate_recurring_catalog_schedule();
					if ( TMWNI_Action_Scheduler::uses_action_scheduler_for_catalog_cron() && TMWNI_Action_Scheduler::is_action_scheduler_initialized() ) {
						TMWNI_Action_Scheduler::sync_recurring_catalog_crons();
					}
				}
			}
			return;
		}

		if ( class_exists( 'TMWNI_Action_Scheduler', false ) && TMWNI_Action_Scheduler::uses_action_scheduler_for_catalog_cron() ) {
			wp_clear_scheduled_hook( 'tm_ns_fetch_customer' );
			update_option( 'tmwni_customer_sync_cron_frequency', $frequency, false );
		} else {
			if ( 'daily' === $frequency ) {
				$first_run = tmwni_get_staggered_daily_timestamp( 'tm_ns_fetch_customer', 2 );
			} else {
				$first_run = time();
			}
			$cron_schedule = tmwni_map_stored_frequency_to_schedule_slug( $frequency );
			tmwni_schedule_plugin_cron( 'tm_ns_fetch_customer', $cron_schedule, $first_run );
			update_option( 'tmwni_customer_sync_cron_frequency', $frequency, false );
		}
	}

	protected function load_settings() {
		global $TMWNI_OPTIONS;

		$option_key = TMWNI_Settings::get_tab_option_key( 'customer_settings' );
		$opts       = (array) get_option( $option_key, array() );
		if ( empty( $opts ) && ! empty( $TMWNI_OPTIONS ) && is_array( $TMWNI_OPTIONS ) ) {
			$opts = $TMWNI_OPTIONS;
		}
		$this->settings = $opts;

		$this->customer_fields = ! empty( $this->settings['customer_fields'] ) && is_array( $this->settings['customer_fields'] )
			? (array) $this->settings['customer_fields']
			: array();

		$this->default_role = ! empty( $this->settings['customer_import_role'] ) && is_string( $this->settings['customer_import_role'] )
			? sanitize_text_field( $this->settings['customer_import_role'] )
			: 'customer';

		$this->sync_identifier = ! empty( $this->settings['ns_woo_customer_sync_identifier'] ) && is_string( $this->settings['ns_woo_customer_sync_identifier'] )
			? trim( $this->settings['ns_woo_customer_sync_identifier'] )
			: '';
	}

	/**
	 * Whether "Import Only Modified" customers is enabled (default true).
	 *
	 * @return bool
	 */
	public function is_import_only_modified_enabled() {
		global $TMWNI_OPTIONS;
		if ( isset( $TMWNI_OPTIONS['customer_import_only_modified'] ) && !empty( $TMWNI_OPTIONS['customer_import_only_modified'] ) ) {
			return TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['customer_import_only_modified'] );
		}
		
		return false;
	}

	/**
	 * Get last customer sync timestamp (UTC). Empty if never synced.
	 *
	 * @return string
	 */
	protected function get_last_sync_timestamp() {
		$ts = get_option( 'tmwni_customer_last_sync', '' );
		return is_string( $ts ) ? trim( $ts ) : '';
	}

	/**
	 * Save current UTC timestamp as last customer sync (call after successful full sync when import-only-modified is on).
	 */
	public function update_last_sync_timestamp() {
		// Use UTC (second arg true) so the timestamp matches NetSuite's lastmodifieddate
		// which is stored in UTC. Local-time would cause wrong filtering on non-UTC sites.
		update_option( 'tmwni_customer_last_sync', current_time( 'Y-m-d H:i:s', true ), false );
	}

	/**
	 * Process one batch of customers from NetSuite into WooCommerce.
	 * Same pattern as product sync: manual = inline loop; cron = push to queue and recurse.
	 *
	 * @param array $args 'limit', 'offset', and optionally 'manual' (true = direct process, no queue).
	 * @return array { 'imported' => int, 'created' => int, 'updated' => int, 'has_more' => bool }
	 */
	public function sync_customers_to_woo( $args = array() ) {
		global $TMWNI_OPTIONS;

		if ( empty( $TMWNI_OPTIONS ) || ! is_array( $TMWNI_OPTIONS ) ) {
			$TMWNI_OPTIONS            = TMWNI_Settings::getTabSettings();
			$GLOBALS['TMWNI_OPTIONS'] = $TMWNI_OPTIONS;
		}

		$enabled = ! empty( $TMWNI_OPTIONS['enable_customer_import'] ) && TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['enable_customer_import'] );
		if ( ! $enabled ) {
			return array( 'imported' => 0, 'created' => 0, 'updated' => 0, 'has_more' => false );
		}

		$this->load_settings();

		$limit    = ! empty( $args['limit'] ) ? (int) $args['limit'] : 500;
		$offset   = ! empty( $args['offset'] ) ? (int) $args['offset'] : 0;
		$manual   = ! empty( $args['manual'] );
		$imported = 0;
		$created  = 0;
		$updated  = 0;

		// Manual sync: trigger Node.js push-sync (Node.js fetches all NS pages, pushes batches
		// to the WP REST receiver which merges addresses and writes users). Blocks until complete.
		if ( $manual ) {
			$ok = $this->trigger_push_sync( array( 'limit' => $limit ) );
			if ( $ok && $this->is_import_only_modified_enabled() ) {
				$this->update_last_sync_timestamp();
			}
			return array( 'imported' => 0, 'created' => 0, 'updated' => 0, 'has_more' => false );
		}

		// Automatic / cron: schedule Action Scheduler parent paging job and return quickly.
		if ( class_exists( 'TMWNI_Action_Scheduler' ) && TMWNI_Action_Scheduler::is_available() ) {
			TMWNI_Action_Scheduler::maybe_schedule_customer_import_sync(
				array(
					'limit'  => $limit,
					'offset' => $offset,
				)
			);
			return array( 'imported' => 0, 'created' => 0, 'updated' => 0, 'has_more' => true );
		}

		if ( $this->customer_sync_process ) {
			$ok = $this->trigger_push_sync( array( 'limit' => $limit ) );
			if ( $ok && $this->is_import_only_modified_enabled() ) {
				$this->update_last_sync_timestamp();
			}
			return array( 'imported' => 0, 'created' => 0, 'updated' => 0, 'has_more' => false );
		}

		return $this->sync_customers_to_woo( array( 'limit' => $limit, 'offset' => $offset, 'manual' => true ) );
	}

	/**
	 * Process a batch of merged customer items (create/update users, set NS id).
	 * Used by background process and by manual sync loop.
	 *
	 * @param array $items Merged customer items (one per customer, with billing_* / shipping_* keys).
	 * @return array { 'imported' => int, 'created' => int, 'updated' => int }
	 */
	public function dispatch_customer_sync_process( $items ) {
		$imported = 0;
		$created  = 0;
		$updated  = 0;
		$failed   = 0;
		$items    = is_array( $items ) ? $items : array();

		foreach ( $items as $item ) {
			$email = $this->get_customer_value( $item, $this->get_ns_field_for( 'email' ) );
			$email = is_string( $email ) ? strtolower( trim( $email ) ) : '';
			if ( empty( $email ) || ! is_email( $email ) ) {
				continue;
			}

			// Mark NS -> Woo import context so Woo hooks don't bounce back to NS for this same operation.
			$GLOBALS['tmwni_customer_import_context'] = 1;
			set_transient( 'tmwni_customer_import_context', 1, 300 );

			$user_id = 0;

			try {
				$user      = get_user_by( 'email', $email );
				$is_create = empty( $user );

				if ( $is_create ) {
					$user_id = $this->create_woo_user( $item );
					if ( $user_id ) {
						set_transient( 'tmwni_sync_lock_customer_' . (int) $user_id, 1, 1800 );
						$this->apply_mapping_to_user( $user_id, $item, true );
						++$created;
						++$imported;
					}
				} else {
					$user_id = (int) $user->ID;
					set_transient( 'tmwni_sync_lock_customer_' . (int) $user_id, 1, 1800 );
					$this->apply_mapping_to_user( $user_id, $item, false );
					++$updated;
					++$imported;
				}

				if ( empty( $user_id ) ) {
					++$failed;
					continue;
				}

				$ns_id = $this->get_customer_value( $item, 'id' );
				if ( ! empty( $ns_id ) ) {
					update_user_meta( $user_id, TMWNI_Settings::$ns_customer_id, $ns_id );
				}

				// Release temporary lock created during NetSuite -> Woo customer processing.
				delete_transient( 'tmwni_sync_lock_customer_' . (int) $user_id );
			} catch ( \Throwable $e ) {
				++$failed;
				$this->log_customer_import_message(
					sprintf(
						'Customer import row failed: %s',
						$e->getMessage()
					),
					array( 'email' => $email )
				);
			} finally {
				delete_transient( 'tmwni_customer_import_context' );
				unset( $GLOBALS['tmwni_customer_import_context'] );
			}
		}

		return array(
			'imported'          => $imported,
			'created'           => $created,
			'updated'           => $updated,
			'failed'            => $failed,
			'batch_succeeded'   => ( 0 === $failed ),
		);
	}

	/**
	 * Get NetSuite field name from customer_fields mapping for a given Woo field key.
	 *
	 * @param string $field_key e.g. 'email', 'user_login', 'first_name'.
	 * @return string NetSuite column/field name or empty.
	 */
	protected function get_ns_field_for( $field_key ) {
		if ( ! isset( $this->customer_fields[ $field_key ] ) || ! is_array( $this->customer_fields[ $field_key ] ) ) {
			return '';
		}
		$row = $this->customer_fields[ $field_key ];
		return ! empty( $row['ns_field'] ) && is_string( $row['ns_field'] ) ? trim( (string) $row['ns_field'] ) : '';
	}

	/**
	 * Check if create or update is enabled for a field.
	 *
	 * @param string $field_key Field key.
	 * @param bool   $is_create True for create, false for update.
	 * @return bool
	 */
	protected function is_field_enabled_for_op( $field_key, $is_create ) {
		if ( ! isset( $this->customer_fields[ $field_key ] ) || ! is_array( $this->customer_fields[ $field_key ] ) ) {
			return false;
		}
		$row = $this->customer_fields[ $field_key ];
		$key = $is_create ? 'creation' : 'update';
		return TMWNI_Settings::is_enabled( isset( $row[ $key ] ) ? $row[ $key ] : '' );
	}

	/**
	 * Whether to send password by email for new users (password field mapping).
	 *
	 * @return bool
	 */
	protected function should_send_password_email() {
		if ( ! $this->is_field_enabled_for_op( 'password', true ) ) {
			return false;
		}

		$row = isset( $this->customer_fields['password'] ) && is_array( $this->customer_fields['password'] )
			? $this->customer_fields['password']
			: array();
		return TMWNI_Settings::is_enabled( isset( $row['send_password'] ) ? $row['send_password'] : '' );
	}

	/**
	 * Password for a newly imported user when password mapping is enabled on create.
	 *
	 * @param array $item NetSuite customer row.
	 * @return string|null Plaintext password, or null to leave unset (WP lost-password / reset flow).
	 */
	protected function get_import_user_password( $item ) {
		if ( ! $this->is_field_enabled_for_op( 'password', true ) ) {
			return null;
		}

		$ns_field = $this->get_ns_field_for( 'password' );
		if ( '' !== $ns_field ) {
			$value = $this->get_customer_value( $item, $ns_field );
			if ( is_string( $value ) && '' !== $value ) {
				return $value;
			}
		}

		return wp_generate_password( 16, true );
	}

	/**
	 * Trigger the Node.js push-sync for customers: Node.js fetches all NetSuite pages and
	 * POSTs each raw-row batch to the WP REST push endpoint, which merges addresses and
	 * writes users into WooCommerce. Blocks until Node.js finishes (uses SYNC_TIMEOUT).
	 *
	 * @param array $args Optional: limit.
	 * @return bool True when Node.js returned 200; false on error.
	 */
	public function trigger_push_sync( array $args = array() ): bool {
		global $TMWNI_OPTIONS;

		if ( TMWNI_Settings::is_soap_mode() ) {
			return $this->trigger_soap_sync( $args );
		}

		if ( ! class_exists( 'TMWNI_Sync_Receiver' ) ) {
			require_once TMWNI_DIR . 'inc/class-tmwni-sync-receiver.php';
		}

		$limit  = isset( $args['limit'] ) ? (int) $args['limit'] : 500;
		$run_id = isset( $args['run_id'] ) ? sanitize_text_field( (string) $args['run_id'] ) : '';

		$customer_types = isset( $TMWNI_OPTIONS['customer_import_types'] ) && is_array( $TMWNI_OPTIONS['customer_import_types'] )
			? $TMWNI_OPTIONS['customer_import_types'] : array();

		$since_date = null;
		if ( $this->is_import_only_modified_enabled() ) {
			$last_sync = $this->get_last_sync_timestamp();
			if ( '' !== $last_sync ) {
				$since_date = $last_sync;
			}
		}

		$options = array(
			'limit'           => $limit,
			'run_id'          => $run_id,
			'customer_fields' => $this->customer_fields,
			'filters'         => array(
				'customer_types'  => $customer_types,
				'since_date'      => $since_date,
				'sync_identifier' => '' !== $this->sync_identifier ? $this->sync_identifier : null,
			),
		);

		/**
		 * Fetch the customers ourselves instead of having the connector post them
		 * in. The push path needs an inbound request to reach WordPress, which is
		 * exactly what a staging-site password prompt, a WAF or a CDN challenge
		 * blocks — the import then fails with "blocked by a firewall or CDN"
		 * through no fault of the merchant's settings. Pulling is entirely
		 * outbound, so none of that applies.
		 *
		 * @since 2.5.8
		 * @param bool $use_pull Filter to false to restore the legacy push path.
		 */
		if ( apply_filters( 'tmwni_use_pull_sync', true, 'customers' ) ) {
			if ( $this->trigger_pull_sync( $options ) ) {
				return true;
			}

			// See the tmwni_allow_push_fallback docblock in inc/inventory.php.
			$pull_reason = '' !== $this->last_pull_error ? ' (' . $this->last_pull_error . ')' : '';

			if ( ! apply_filters( 'tmwni_allow_push_fallback', true, 'customers' ) ) {
				$this->log_customer_import_message( sprintf( 'Direct customer fetch failed%s and the callback retry is disabled on this site, so this run was stopped.', $pull_reason ) );
				return false;
			}

			$this->log_customer_import_message( sprintf( 'Direct customer fetch was unavailable%s; retrying via the callback method. If this site is behind a firewall, CDN or password protection, that method may be blocked.', $pull_reason ) );
		}

		$secret = TMWNI_Sync_Receiver::generate_secret( 'customers' );
		$result = ( new TMWNI_API_Client() )->sync_post( '/api/sync/start', array(
			'type'            => 'customers',
			'callback_url'    => apply_filters( 'tmwni_push_callback_url', get_rest_url( null, 'tmwni/v1/push/customers' ), 'customers' ),
			'callback_secret' => $secret,
			'options'         => $options,
		) );
		TMWNI_Sync_Receiver::revoke_secret( 'customers' );

		return false !== $result;
	}

	/**
	 * Why the last direct (pull) fetch failed, so the push fallback's log entry
	 * can name the cause instead of pointing at an entry that was never written.
	 *
	 * @var string
	 */
	protected $last_pull_error = '';

	/**
	 * REST mode: page through NetSuite by asking the connector for one page at a
	 * time and writing each page into WooCommerce here, exactly as the push
	 * receiver does. The connector merges each customer's address rows before
	 * returning them, so the items arrive in the same shape either way.
	 *
	 * @param array $options The options block /api/sync/start would have received.
	 * @return bool True when every page was fetched and imported; false if the
	 *              connector could not serve the pull endpoint at all, so the
	 *              caller can fall back to the push path.
	 */
	protected function trigger_pull_sync( array $options ): bool {
		$run_id = (string) ( $options['run_id'] ?? '' );
		$offset = 0;
		$client = new TMWNI_API_Client();

		// Guards against a malformed hasMore/next_offset ever looping forever.
		$max_pages = 2000;

		for ( $page_num = 0; $page_num < $max_pages; $page_num++ ) {
			$response = $client->sync_post(
				'/api/sync/pull',
				array(
					'type'    => 'customers',
					'offset'  => $offset,
					'options' => $options,
				)
			);

			// Transport failure, or a connector that predates this endpoint —
			// let the caller fall back to the push path.
			if ( false === $response || ! is_array( $response ) ) {
				// Keep the reason so the push fallback's log entry can name it.
				$this->last_pull_error = $client->last_error ? $client->last_error : '';
				return false;
			}

			// request() already unwraps a { success, data } envelope; accept the
			// wrapped shape too so a change on the connector can't silently turn
			// a full import into "0 imported".
			$data  = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : $response;
			$items = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array();

			if ( ! empty( $items ) ) {
				$result = $this->dispatch_customer_sync_process( $items );

				if ( '' !== $run_id && class_exists( 'TMWNI_Action_Scheduler', false ) ) {
					TMWNI_Action_Scheduler::increment_customer_import_progress(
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
		}

		$this->log_customer_import_message( 'Customer import stopped after ' . $max_pages . ' pages — the connector kept reporting more results.' );

		return true;
	}

	/**
	 * SOAP mode: paginate NetSuite directly via SuiteQL (inc/NS_Restlet) —
	 * no Node connector server — merging address rows and feeding pages into
	 * the same dispatch_customer_sync_process() the REST/Node.js receiver uses.
	 *
	 * @param array $args Optional: limit, run_id (for progress watermarks).
	 * @return bool True when the full paginated fetch completed without error.
	 */
	private function trigger_soap_sync( array $args = array() ): bool {
		$limit  = isset( $args['limit'] ) ? (int) $args['limit'] : 500;
		$run_id = isset( $args['run_id'] ) ? sanitize_text_field( (string) $args['run_id'] ) : '';
		$offset = 0;

		try {
			while ( true ) {
				$response = $this->fetch_customers_from_netsuite( $limit, $offset );
				if ( ! $this->is_suiteql_response_success( $response ) ) {
					$this->log_customer_import_fetch_failure( $response, $offset );
					return false;
				}
				if ( empty( $response['items'] ) || ! is_array( $response['items'] ) ) {
					return true;
				}

				$merged = $this->merge_customer_address_rows( $response['items'] );
				$result = $this->dispatch_customer_sync_process( $merged );

				if ( '' !== $run_id && class_exists( 'TMWNI_Action_Scheduler', false ) ) {
					TMWNI_Action_Scheduler::increment_customer_import_progress(
						$run_id,
						(int) ( $result['created'] ?? 0 ),
						(int) ( $result['updated'] ?? 0 )
					);
				}

				if ( empty( $response['hasMore'] ) ) {
					return true;
				}

				$offset = $this->get_suiteql_next_offset( $response, $limit, $offset );
			}
		} catch ( \Throwable $e ) {
			$this->log_customer_import_message( 'SOAP customer sync failed: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * SOAP mode: SuiteQL fetch for one page of customers, direct to NetSuite
	 * (no Node connector server). Restored verbatim from the pre-Node
	 * implementation.
	 *
	 * @param int $limit  Page size.
	 * @param int $offset SuiteQL offset.
	 * @return array<string, mixed> Decoded API response (items list shape) or empty on failure.
	 */
	public function fetch_customers_from_netsuite( $limit, $offset ) {
		require_once TMWNI_DIR . 'inc/NS_Restlet/netsuiteRestAPI.php';

		$cols  = $this->get_suiteql_select_columns();
		$where = $this->get_suiteql_where();
		$q     = 'SELECT ' . implode( ', ', $cols );
		$q    .= ' FROM customer c';
		$q    .= ' LEFT JOIN customeraddressbook cab ON cab.entity = c.id';
		$q    .= ' LEFT JOIN entityaddress addr ON addr.nkey = cab.addressbookaddress';
		if ( '' !== $where ) {
			$q .= ' WHERE ' . $where;
		}
		$q .= ' ORDER BY c.id';

		$endpoint = '/suiteql?limit=' . (int) $limit . '&offset=' . (int) $offset;
		$client   = new NetsuiteRESTAPI();
		$response = $client->nsRESTRequest( 'post', $endpoint, true, array( 'q' => $q ) );

		return is_array( $response ) ? $response : array();
	}

	/**
	 * True when SuiteQL returned a usable result (not an API/transport error).
	 *
	 * @param mixed $response Decoded NetSuite REST response.
	 * @return bool
	 */
	public function is_suiteql_response_success( $response ): bool {
		return is_array( $response ) && empty( $response['o:errorDetails'] );
	}

	/**
	 * Next SuiteQL offset after a successful page.
	 *
	 * @param array $response  NetSuite REST response.
	 * @param int   $limit     Page size.
	 * @param int   $offset    Current offset.
	 * @return int
	 */
	protected function get_suiteql_next_offset( array $response, int $limit, int $offset ): int {
		$count = isset( $response['count'] ) ? (int) $response['count'] : $limit;
		if ( $count <= 0 ) {
			$count = $limit;
		}

		return isset( $response['offset'] ) ? (int) $response['offset'] + $count : $offset + $count;
	}

	/**
	 * Log a failed customer import fetch (SuiteQL / REST error).
	 *
	 * @param mixed $response Decoded NetSuite REST response.
	 * @param int   $offset   Current offset.
	 */
	public function log_customer_import_fetch_failure( $response, int $offset ): void {
		$code = '';
		if ( is_array( $response ) && ! empty( $response['o:errorDetails'][0]['o:errorCode'] ) ) {
			$code = (string) $response['o:errorDetails'][0]['o:errorCode'];
		}

		$this->log_customer_import_message(
			sprintf(
				'Customer import fetch failed at offset=%d%s',
				$offset,
				'' !== $code ? ' code=' . $code : ''
			),
			array( 'offset' => $offset )
		);
	}

	/**
	 * SOAP mode: build SELECT column list for SuiteQL: customer mapping
	 * fields (excluding billaddr/shipaddr) plus address join columns.
	 *
	 * @return array Column expressions (e.g. 'c.id', 'c.email', 'cab.defaultbilling', 'addr.addr1', ...).
	 */
	protected function get_customer_fields() {
		$ns_field_values = array();

		if ( ! empty( $this->customer_fields ) && is_array( $this->customer_fields ) ) {
			foreach ( $this->customer_fields as $customer_key => $section ) {
				if ( ! is_array( $section ) ) {
					continue;
				}
				$value = isset( $section['ns_field'] ) ? trim( (string) $section['ns_field'] ) : '';
				if ( '' === $value ) {
					continue;
				}
				if ( 'billaddr' !== $value && 'shipaddr' !== $value ) {
					$f = preg_replace( '/^c\./i', '', $value );
					$f = preg_replace( '/[^a-zA-Z0-9_.-]/', '', $f );
					if ( '' !== $f ) {
						$ns_field_values[] = 'c.' . $f;
					}
				}
			}
		}

		$ns_field_values[] = 'cab.defaultbilling';
		$ns_field_values[] = 'cab.defaultshipping';
		$ns_field_values[] = 'cab.addressbookaddress AS cab_nkey';
		$ns_field_values[] = 'addr.addr1';
		$ns_field_values[] = 'addr.addr2';
		$ns_field_values[] = 'addr.city';
		$ns_field_values[] = 'addr.state';
		$ns_field_values[] = 'addr.zip';
		$ns_field_values[] = 'addr.country';
		$ns_field_values[] = 'addr.addrtext';
		$ns_field_values[] = 'addr.attention';
		$ns_field_values[] = 'c.lastmodifieddate';

		return array_unique( $ns_field_values );
	}

	/**
	 * SOAP mode: build SuiteQL SELECT column list (uses get_customer_fields
	 * for c/cab/addr columns).
	 *
	 * @return array Column expressions for SELECT.
	 */
	protected function get_suiteql_select_columns() {
		$cols        = $this->get_customer_fields();
		$has_id      = false;
		$has_lastmod = false;
		foreach ( $cols as $col ) {
			if ( preg_match( '/\bc\.id\b/i', $col ) ) {
				$has_id = true;
			}
			if ( preg_match( '/\bc\.lastmodifieddate\b/i', $col ) ) {
				$has_lastmod = true;
			}
			if ( $has_id && $has_lastmod ) {
				break;
			}
		}
		if ( ! $has_id ) {
			array_unshift( $cols, 'c.id' );
		}
		if ( ! $has_lastmod ) {
			$cols[] = 'c.lastmodifieddate';
		}
		return $cols;
	}

	/**
	 * SOAP mode: build SuiteQL WHERE clause from customer_import_types and
	 * ns_woo_customer_sync_identifier.
	 *
	 * @return string
	 */
	protected function get_suiteql_where() {
		global $TMWNI_OPTIONS;
		$parts = array();

		$types = isset( $TMWNI_OPTIONS['customer_import_types'] ) && is_array( $TMWNI_OPTIONS['customer_import_types'] )
			? $TMWNI_OPTIONS['customer_import_types']
			: array();

		$has_person  = in_array( 'isperson', $types, true );
		$has_company = in_array( 'companyname', $types, true );

		if ( $has_person && ! $has_company ) {
			$parts[] = "c.isperson = 'T'";
		} elseif ( $has_company && ! $has_person ) {
			$parts[] = "c.isperson = 'F'";
		} elseif ( $has_person && $has_company ) {
			$parts[] = "c.isperson IN ('T','F')";
		} else {
			// No type selected — import nothing to prevent an unintended full-table dump.
			$parts[] = '1=0';
		}

		if ( '' !== $this->sync_identifier ) {
			$id = preg_replace( '/[^a-zA-Z0-9_]/', '', $this->sync_identifier );
			if ( '' !== $id ) {
				$parts[] = "c.{$id} = 'T'";
			}
		}

		if ( $this->is_import_only_modified_enabled() ) {
			$last_sync = $this->get_last_sync_timestamp();
			if ( '' !== $last_sync ) {
				$safe_ts = esc_sql( $last_sync );
				$parts[] = "c.lastmodifieddate >= TO_TIMESTAMP('" . $safe_ts . "', 'YYYY-MM-DD HH24:MI:SS')";
			}
		}

		return implode( ' AND ', $parts );
	}

	/**
	 * SOAP mode: group joined rows by customer id and merge into one item
	 * per customer with default billing/shipping address. SuiteQL returns
	 * one row per (customer, address); merged so each customer appears once
	 * with billing_* and shipping_* from the right rows.
	 *
	 * @param array $rows Raw items from SuiteQL (customer + customeraddressbook + entityaddress join).
	 * @return array One merged item per customer.
	 */
	public function merge_customer_address_rows( $rows ) {
		$by_customer = array();
		foreach ( $rows as $row ) {
			$cid = $this->get_customer_value( $row, 'id' );
			if ( null === $cid || '' === $cid ) {
				continue;
			}
			$cid = (string) $cid;
			if ( ! isset( $by_customer[ $cid ] ) ) {
				$by_customer[ $cid ] = array( 'rows' => array() );
			}
			$by_customer[ $cid ]['rows'][] = $row;
		}

		$out = array();
		foreach ( $by_customer as $cid => $group ) {
			$rows_list = $group['rows'];
			$first     = $rows_list[0];
			$merged    = $first;

			$billing_row  = null;
			$shipping_row = null;
			foreach ( $rows_list as $r ) {
				$def_bill = $this->get_customer_value( $r, 'defaultbilling' );
				$def_ship = $this->get_customer_value( $r, 'defaultshipping' );
				if ( true === $def_bill || 'T' === $def_bill || '1' === $def_bill || 1 === $def_bill ) {
					$billing_row = $r;
				}
				if ( true === $def_ship || 'T' === $def_ship || '1' === $def_ship || 1 === $def_ship ) {
					$shipping_row = $r;
				}
			}
			if ( null === $billing_row && count( $rows_list ) > 0 ) {
				$billing_row = $rows_list[0];
			}
			if ( null === $shipping_row && count( $rows_list ) > 0 ) {
				$shipping_row = $rows_list[0];
			}

			$merged['billing_addr1']      = $billing_row ? $this->get_customer_value( $billing_row, 'addr1' ) : null;
			$merged['billing_addr2']      = $billing_row ? $this->get_customer_value( $billing_row, 'addr2' ) : null;
			$merged['billing_city']       = $billing_row ? $this->get_customer_value( $billing_row, 'city' ) : null;
			$merged['billing_state']      = $billing_row ? $this->get_customer_value( $billing_row, 'state' ) : null;
			$merged['billing_zip']        = $billing_row ? $this->get_customer_value( $billing_row, 'zip' ) : null;
			$merged['billing_country']    = $billing_row ? $this->get_customer_value( $billing_row, 'country' ) : null;
			$merged['billing_attention']  = $billing_row ? $this->get_customer_value( $billing_row, 'attention' ) : null;
			$merged['shipping_addr1']     = $shipping_row ? $this->get_customer_value( $shipping_row, 'addr1' ) : null;
			$merged['shipping_addr2']     = $shipping_row ? $this->get_customer_value( $shipping_row, 'addr2' ) : null;
			$merged['shipping_city']      = $shipping_row ? $this->get_customer_value( $shipping_row, 'city' ) : null;
			$merged['shipping_state']     = $shipping_row ? $this->get_customer_value( $shipping_row, 'state' ) : null;
			$merged['shipping_zip']       = $shipping_row ? $this->get_customer_value( $shipping_row, 'zip' ) : null;
			$merged['shipping_country']   = $shipping_row ? $this->get_customer_value( $shipping_row, 'country' ) : null;
			$merged['shipping_attention'] = $shipping_row ? $this->get_customer_value( $shipping_row, 'attention' ) : null;

			$out[] = $merged;
		}

		return $out;
	}

	/**
	 * Write a customer import message to Action Scheduler logs or PHP error log.
	 *
	 * @param string $message Log message.
	 * @param array  $context Optional context.
	 */
	protected function log_customer_import_message( string $message, array $context = array() ): void {
		if ( class_exists( 'TMWNI_Action_Scheduler', false ) && method_exists( 'TMWNI_Action_Scheduler', 'log' ) ) {
			TMWNI_Action_Scheduler::log( 'error', '[TMWNI] ' . $message, $context );
			return;
		}

		error_log( '[TMWNI] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound
	}

	/**
	 * Get value from a SuiteQL row. Keys may be 'c_id', 'customer_id', 'id', or 'addr_addr1', 'addr1', etc.
	 *
	 * @param array  $item  Row from REST response (or merged item).
	 * @param string $field Field name (e.g. 'id', 'email', 'addr1', 'defaultbilling').
	 * @return mixed
	 */
	protected function get_customer_value( $item, $field ) {
		if ( '' === $field ) {
			return null;
		}
		$field = strtolower( trim( $field ) );
		$keys  = array( 'c_' . $field, 'customer_' . $field, 'addr_' . $field, 'cab_' . $field, $field );
		foreach ( $keys as $key ) {
			if ( isset( $item[ $key ] ) ) {
				$val = $item[ $key ];
				if ( is_array( $val ) && isset( $val['value'] ) ) {
					return $val['value'];
				}
				return $val;
			}
		}
		// Merged address keys (billing_*, shipping_*).
		if ( isset( $item[ $field ] ) ) {
			$val = $item[ $field ];
			if ( is_array( $val ) && isset( $val['value'] ) ) {
				return $val['value'];
			}
			return $val;
		}
		return null;
	}

	/**
	 * Create a new WordPress user from NetSuite row.
	 *
	 * Password is set only when password field mapping is enabled for creation; otherwise
	 * user_pass is omitted so WordPress uses the standard password-reset / lost-password flow.
	 *
	 * @param array $item NetSuite customer row.
	 * @return int User ID or 0 on failure.
	 */
	protected function create_woo_user( $item ) {
		$login = $this->get_customer_value( $item, $this->get_ns_field_for( 'user_login' ) );
		$email = $this->get_customer_value( $item, $this->get_ns_field_for( 'email' ) );

		if ( empty( $email ) || ! is_email( $email ) ) {
			return 0;
		}

		if ( empty( $login ) || ! $this->is_field_enabled_for_op( 'user_login', true ) ) {
			$login = sanitize_user( $email, true );
		} else {
			$login = sanitize_user( $login, true );
		}

		if ( empty( $login ) ) {
			$login = sanitize_user( $email, true );
		}

		$login = wp_slash( $login );
		$email = wp_slash( $email );

		if ( username_exists( $login ) ) {
			$login = $this->unique_username_from_email( $email );
		}
		if ( email_exists( $email ) ) {
			return 0;
		}

		$user_data = array(
			'user_login'   => $login,
			'user_email'   => $email,
			'role'         => $this->default_role,
			'display_name' => $email,
		);

		$pass = $this->get_import_user_password( $item );
		if ( null !== $pass ) {
			$user_data['user_pass'] = $pass;
		}

		$user_id = wp_insert_user( $user_data );
		if ( is_wp_error( $user_id ) ) {
			return 0;
		}

		// Set the same per-customer lock transient used by loader sync locks.
		$ttl_seconds   = 1800;
		$transient_key = 'tmwni_sync_lock_customer_' . (int) $user_id;
		set_transient( $transient_key, 1, $ttl_seconds );

		if ( null !== $pass && $this->should_send_password_email() ) {
			wp_new_user_notification( $user_id, null, 'user' );
		}

		return (int) $user_id;
	}

	/**
	 * Generate a unique username from email (prefix + increment if needed).
	 *
	 * @param string $email Email address.
	 * @return string
	 */
	protected function unique_username_from_email( $email ) {
		$base = sanitize_user( strstr( $email, '@', true ), true );
		if ( empty( $base ) ) {
			$base = 'user';
		}
		$base = preg_replace( '/[^a-z0-9_-]/i', '', $base );
		if ( strlen( $base ) > 50 ) {
			$base = substr( $base, 0, 50 );
		}
		$login = $base;
		$i     = 0;
		while ( username_exists( $login ) ) {
			++$i;
			$login = $base . (string) $i;
		}
		return $login;
	}

	/**
	 * Apply customer_fields mapping to an existing user (create or update).
	 *
	 * @param int  $user_id  User ID.
	 * @param array $item    NetSuite customer row.
	 * @param bool $is_create True on create, false on update.
	 */
	protected function apply_mapping_to_user( $user_id, $item, $is_create ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$meta_map = array(
			'first_name'  => 'first_name',
			'last_name'   => 'last_name',
			'phone'       => 'billing_phone',
			'company'     => 'billing_company',
		);

		// Apply billing/shipping from merged address data (cab/addr join).
		if ( $this->is_field_enabled_for_op( 'billing_address', $is_create ) ) {
			$this->apply_address_to_user_meta( $user_id, 'billing', $item );
		}
		if ( $this->is_field_enabled_for_op( 'shipping_address', $is_create ) ) {
			$this->apply_address_to_user_meta( $user_id, 'shipping', $item );
		}

		foreach ( $this->customer_fields as $field_key => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			// Skip address fields; handled above from merged cab/addr data.
			if ( 'billing_address' === $field_key || 'shipping_address' === $field_key ) {
				continue;
			}
			if ( ! $this->is_field_enabled_for_op( $field_key, $is_create ) ) {
				continue;
			}
			$ns_field = ! empty( $row['ns_field'] ) && is_string( $row['ns_field'] ) ? trim( (string) $row['ns_field'] ) : '';
			if ( '' === $ns_field ) {
				continue;
			}
			$value = $this->get_customer_value( $item, $ns_field );
			if ( null === $value || '' === $value ) {
				continue;
			}
			$value = is_string( $value ) ? $value : (string) $value;

			switch ( $field_key ) {
				case 'email':
					if ( is_email( $value ) ) {
						wp_update_user( array( 'ID' => $user_id, 'user_email' => wp_slash( $value ) ) );
					}
					break;
				case 'first_name':
				case 'last_name':
					$meta_key = $meta_map[ $field_key ];
					if ( $meta_key ) {
						update_user_meta( $user_id, $meta_key, $value );
					}
					break;
				case 'phone':
				case 'company':
					$meta_key = isset( $meta_map[ $field_key ] ) ? $meta_map[ $field_key ] : '';
					if ( '' !== $meta_key ) {
						update_user_meta( $user_id, $meta_key, $value );
					}
					break;
				case 'password':
					break;
				default:
					if ( ! empty( $row['woo_field'] ) && is_string( $row['woo_field'] ) ) {
						update_user_meta( $user_id, sanitize_key( $row['woo_field'] ), $value );
					}
					break;
			}
		}

		// Sync display_name from first + last if we have them.
		$first = get_user_meta( $user_id, 'first_name', true );
		$last  = get_user_meta( $user_id, 'last_name', true );
		if ( '' !== $first || '' !== $last ) {
			$display = trim( $first . ' ' . $last );
			if ( '' !== $display ) {
				wp_update_user( array( 'ID' => $user_id, 'display_name' => $display ) );
			}
		}
	}

	/**
	 * Apply billing or shipping address from merged item (from cab/addr join) to user meta.
	 * Address attention from NetSuite is saved into billing/shipping first name and last name (not a separate attention meta).
	 *
	 * @param int    $user_id User ID.
	 * @param string $prefix  'billing' or 'shipping'.
	 * @param array  $item    Merged item with keys like billing_addr1, billing_city, billing_attention, etc.
	 */
	protected function apply_address_to_user_meta( $user_id, $prefix, $item ) {
		$meta_keys = array(
			'addr1'   => $prefix . '_address_1',
			'addr2'   => $prefix . '_address_2',
			'city'    => $prefix . '_city',
			'state'   => $prefix . '_state',
			'zip'     => $prefix . '_postcode',
			'country' => $prefix . '_country',
		);
		foreach ( $meta_keys as $addr_key => $meta_key ) {
			$item_key = $prefix . '_' . $addr_key;
			$value    = isset( $item[ $item_key ] ) ? $item[ $item_key ] : null;
			if ( null !== $value && '' !== $value ) {
				update_user_meta( $user_id, $meta_key, is_string( $value ) ? $value : (string) $value );
			}
		}

		// Use attention from NetSuite address, or fallback to customer first + last name; save into address first/last name (no attention meta).
		$attention = isset( $item[ $prefix . '_attention' ] ) ? $item[ $prefix . '_attention' ] : null;
		if ( null === $attention || '' === $attention ) {
			$first     = $this->get_customer_value( $item, 'firstname' );
			$last      = $this->get_customer_value( $item, 'lastname' );
			$attention = trim( ( is_string( $first ) ? $first : '' ) . ' ' . ( is_string( $last ) ? $last : '' ) );
		} else {
			$attention = is_string( $attention ) ? trim( $attention ) : (string) $attention;
		}
		if ( '' !== $attention ) {
			$parts      = preg_split( '/\s+/', $attention, 2, PREG_SPLIT_NO_EMPTY );
			$addr_first = isset( $parts[0] ) ? $parts[0] : $attention;
			$addr_last  = isset( $parts[1] ) ? $parts[1] : '';
			update_user_meta( $user_id, $prefix . '_first_name', $addr_first );
			update_user_meta( $user_id, $prefix . '_last_name', $addr_last );
		}
	}
}

new TMWNI_Customer_Import();


