<?php
/**
 * Admin REST routes for the NetSuite connection itself: its live status,
 * the OAuth 2.0 (M2M) login, site key rotation and deleting the connection.
 *
 * Kept apart from TM_NetSuite_Integration_REST_API because every route here
 * reads or changes how the store reaches NetSuite, so all of them need an
 * administrator (manage_options), not the manage_woocommerce a Shop Manager
 * holds.
 *
 * @package netsuite-integration-for-woocommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connection routes under tm-netsuite-integration/v1.
 */
class TMWNI_Connection_REST {

	const NAMESPACE = 'tm-netsuite-integration/v1';

	/**
	 * Hook route registration.
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$admin = array( $this, 'can_manage_connection' );

		register_rest_route(
			self::NAMESPACE,
			'/connection',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_connection' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/connection/oauth2/certificate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_certificate' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/connection/oauth2',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'connect_oauth2' ),
				'permission_callback' => $admin,
				'args'                => array(
					'account_id'     => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'client_id'      => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'certificate_id' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/connection/rotate-key',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rotate_key' ),
				'permission_callback' => $admin,
			)
		);
		// POST rather than DELETE: some hosts and firewalls block DELETE.
		register_rest_route(
			self::NAMESPACE,
			'/connection/delete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'delete_connection' ),
				'permission_callback' => $admin,
			)
		);
	}

	/**
	 * Only administrators may see or change the NetSuite connection.
	 */
	public function can_manage_connection(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * The live state of the connection, for the status badge and the
	 * Connection panel.
	 *
	 * "connected" is true only when the connector answered just now and holds
	 * a login that NetSuite accepted, so the badge never claims a connection
	 * that is not there.
	 *
	 * @return WP_REST_Response
	 */
	public function get_connection(): WP_REST_Response {
		if ( TMWNI_Settings::is_soap_mode() ) {
			return rest_ensure_response(
				array(
					'success'   => true,
					'transport' => 'soap',
					'connected' => TMWNI_Settings::areCredentialsDefined(),
				)
			);
		}

		$client       = new TMWNI_API_Client();
		$status       = $client->get_ns_credentials_status();
		$capabilities = $client->capabilities();
		$reachable    = empty( $status['unreachable'] );
		$configured   = ! empty( $status['configured'] );
		$certificate  = TMWNI_NetSuite_M2M::certificate();
		$pending      = TMWNI_NetSuite_M2M::pending_certificate();

		return rest_ensure_response(
			array(
				'success'      => true,
				'transport'    => 'rest',
				'reachable'    => $reachable,
				'configured'   => $configured,
				'connected'    => $reachable && $configured && ! empty( $status['ns_creds_validated'] ),
				'auth_mode'    => TMWNI_NetSuite_M2M::is_enabled() ? TMWNI_NetSuite_M2M::MODE_OAUTH2 : TMWNI_NetSuite_M2M::MODE_TBA,
				'account_id'   => (string) ( $status['ns_account_id'] ?? '' ),
				'capabilities' => array(
					'oauth2'      => in_array( 'oauth2_m2m', $capabilities, true ),
					'rotate_key'  => in_array( 'site_key_rotation', $capabilities, true ),
					'delete_site' => in_array( 'site_delete', $capabilities, true ),
				),
				'oauth2'       => array(
					'account_id'              => TMWNI_NetSuite_M2M::account_id(),
					'client_id'               => (string) get_option( TMWNI_NetSuite_M2M::OPTION_CLIENT_ID, '' ),
					'certificate_id'          => (string) get_option( TMWNI_NetSuite_M2M::OPTION_CERTIFICATE_ID, '' ),
					// The certificate is public by design; it is what the merchant
					// uploads to NetSuite. The private key never leaves the server.
					'certificate'             => $certificate,
					'cert_expires_at'         => TMWNI_NetSuite_M2M::certificate_expires_at(),
					// A new certificate waiting to be uploaded and connected; the
					// one above stays in use until then.
					'pending_certificate'     => $pending,
					'pending_cert_expires_at' => '' !== $pending ? TMWNI_NetSuite_M2M::certificate_expires_at( $pending ) : 0,
					'key_in_file'             => TMWNI_NetSuite_M2M::uses_key_file(),
					'has_key'                 => TMWNI_NetSuite_M2M::has_private_key(),
				),
			)
		);
	}

	/**
	 * Create a new key pair and return the certificate to upload in NetSuite.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_certificate() {
		// OAuth 2.0 runs through the connector, which SOAP mode never uses.
		if ( TMWNI_Settings::is_soap_mode() ) {
			return new WP_Error( 'tmwni_oauth2_soap', __( 'OAuth 2.0 needs the REST connection. This site uses SOAP because a NetSuite add-on is active.', 'netsuite-integration-for-woocommerce' ), array( 'status' => 409 ) );
		}
		$certificate = TMWNI_NetSuite_M2M::generate_certificate();
		if ( is_wp_error( $certificate ) ) {
			return new WP_Error( $certificate->get_error_code(), $certificate->get_error_message(), array( 'status' => 400 ) );
		}
		return rest_ensure_response(
			array(
				'success'         => true,
				'certificate'     => $certificate,
				'cert_expires_at' => TMWNI_NetSuite_M2M::certificate_expires_at( $certificate ),
			)
		);
	}

	/**
	 * Save the OAuth 2.0 details and register the site with that login.
	 *
	 * The site switches to the new details only when NetSuite issued a token
	 * and the connector accepted it; on any failure the previous login and
	 * details stay in use. On success the connector deletes any TBA secrets
	 * it held.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function connect_oauth2( WP_REST_Request $request ) {
		$client = new TMWNI_API_Client();
		if ( ! $client->supports( 'oauth2_m2m' ) ) {
			return new WP_Error( 'tmwni_oauth2_unsupported', __( 'The connector does not support OAuth 2.0 yet. Keep using token-based authentication for now.', 'netsuite-integration-for-woocommerce' ), array( 'status' => 409 ) );
		}

		$before = TMWNI_NetSuite_M2M::apply_settings(
			(string) $request->get_param( 'account_id' ),
			(string) $request->get_param( 'client_id' ),
			(string) $request->get_param( 'certificate_id' )
		);
		if ( is_wp_error( $before ) ) {
			return new WP_Error( $before->get_error_code(), $before->get_error_message(), array( 'status' => 400 ) );
		}

		$previous_mode = TMWNI_NetSuite_M2M::is_enabled() ? TMWNI_NetSuite_M2M::MODE_OAUTH2 : TMWNI_NetSuite_M2M::MODE_TBA;
		TMWNI_NetSuite_M2M::set_mode( TMWNI_NetSuite_M2M::MODE_OAUTH2 );

		if ( ! $client->register_oauth2( TMWNI_NetSuite_M2M::account_id() ) ) {
			TMWNI_NetSuite_M2M::restore( $before );
			TMWNI_NetSuite_M2M::set_mode( $previous_mode );
			return new WP_Error(
				'tmwni_oauth2_register',
				sprintf( /* translators: %s: connector error */ __( 'NetSuite issued a token, but the connector did not accept it: %s', 'netsuite-integration-for-woocommerce' ), $client->last_error ),
				array( 'status' => 400 )
			);
		}

		delete_transient( TMWNI_API_Client::CAPABILITIES_TRANSIENT );
		return rest_ensure_response(
			array(
				'success' => true,
				'message' => __( 'Connected to NetSuite with OAuth 2.0. The connector no longer stores a NetSuite login for this store.', 'netsuite-integration-for-woocommerce' ),
			)
		);
	}

	/**
	 * Replace the connector site key.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function rotate_key() {
		$client = new TMWNI_API_Client();
		if ( ! $client->rotate_site_key() ) {
			return new WP_Error( 'tmwni_rotate_failed', $client->last_error ? $client->last_error : __( 'The connector did not issue a new key.', 'netsuite-integration-for-woocommerce' ), array( 'status' => 502 ) );
		}
		return rest_ensure_response(
			array(
				'success' => true,
				'message' => __( 'A new connector key is in use. The old one stops working in 15 minutes.', 'netsuite-integration-for-woocommerce' ),
			)
		);
	}

	/**
	 * Delete the store's registration and NetSuite login from the connector.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_connection() {
		$client = new TMWNI_API_Client();
		if ( ! $client->delete_site_registration() ) {
			return new WP_Error( 'tmwni_delete_failed', $client->last_error ? $client->last_error : __( 'The connector did not confirm the deletion. Nothing was removed.', 'netsuite-integration-for-woocommerce' ), array( 'status' => 502 ) );
		}
		return rest_ensure_response(
			array(
				'success' => true,
				'message' => __( 'The connection was deleted. The connector no longer holds any NetSuite login for this store, and syncing has stopped.', 'netsuite-integration-for-woocommerce' ),
			)
		);
	}
}
