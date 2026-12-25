<?php

defined( 'ABSPATH' ) || exit;

/**
 * Customer Sync Handler
 * Handles registered customer sync to NetSuite
 * Eliminates duplication and centralizes customer sync logic
 */

require_once TMWNI_DIR . 'inc/customer.php';
require_once TMWNI_DIR . 'inc/customer_handlers/class-address-builder.php';

use NetSuite\Classes\CustomerAddressbookList;

class TMWNI_Customer_Sync_Handler {

	/**
	 * Builds and compares WooCommerce / NetSuite addresses.
	 *
	 * @var TMWNI_Address_Builder
	 */
	private $address_builder;

	/**
	 * NetSuite customer SOAP client.
	 *
	 * @var CustomerClient
	 */
	private $netsuite_customer_client;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->address_builder          = new TMWNI_Address_Builder();
		$this->netsuite_customer_client = new CustomerClient();
	}

	/**
	 * Check if user role should be synced
	 *
	 * @param array $user_roles User roles
	 * @param array $allowed_roles Allowed roles from settings
	 * @return bool
	 */
	public function should_sync_role( $user_roles, $allowed_roles ) {

		// An empty "Sync these user roles" setting means the merchant has not
		// restricted anything, so every role syncs. This used to return false,
		// which is the opposite of what REST mode does in
		// TMWNI_Loader::is_customer_role_allowed() — so a SOAP site that had
		// never opened Customer Settings synced no customers at all, and the
		// only log row said "Please select <role> in customer tab" for a setting
		// the merchant had no reason to think was required. Both modes now treat
		// "nothing selected" as "no restriction".
		//
		// @since 2.6.2
		if ( empty( $allowed_roles ) || ! is_array( $allowed_roles ) ) {
			return true;
		}

		$user_roles    = array_map( 'strtolower', $user_roles );
		$allowed_roles = array_map( 'strtolower', $allowed_roles );

		$roles_to_check = array_intersect( $user_roles, $allowed_roles );

		return (bool) $roles_to_check;
	}

	/**
	 * Get customer data from user
	 *
	 * @param int $customer_id User ID
	 * @return array Customer data
	 */
	public function get_customer_data( $customer_id ) {
		return $this->netsuite_customer_client->get_customer_data_from_user( $customer_id );
	}

	/**
	 * Build addressbook list for customer
	 *
	 * @param int $customer_id User ID
	 * @param int $customer_internal_id NetSuite customer internal ID
	 * @param object|null $existing_addresses Existing addresses from NetSuite
	 * @return CustomerAddressbookList
	 */
	public function build_addressbook_list( $customer_id, $customer_internal_id, $existing_addresses = null ) {
		global $TMWNI_OPTIONS;

		$address_types = array( 'billing', 'shipping' );
		$addresses     = array();

		// Get addresses from user meta
		foreach ( $address_types as $address_type ) {
			$addresses[ $address_type ] = $this->address_builder->get_user_address( $address_type, $customer_id );
		}

		$update_instead_of_new = TMWNI_Settings::is_enabled( 
			$TMWNI_OPTIONS['addressUpdateInsteadOfNewAddress'] ?? null 
		);

		return $this->address_builder->build_addressbook_list_unified(
			$addresses,
			$customer_internal_id,
			$existing_addresses,
			$update_instead_of_new,
			$customer_id
		);
	}

	/**
	 * Sync customer to NetSuite
	 *
	 * @param int $customer_id User ID
	 * @param int $order_id Optional order ID
	 * @return int Customer internal ID (0 on failure)
	 */
	public function sync_customer( $customer_id, $order_id = 0 ) {
	
		global $TMWNI_OPTIONS;

		// Check sync status
		$customer_sync = apply_filters( 'tm_ns_customer_sync_status_check', true, $customer_id );
		if ( ! $customer_sync ) {
			return 0;
		}

		if ( $order_id ) {
			do_action( 'before_add_update_netsuite_customer', $customer_id, $order_id );
		}

		$user_data = get_userdata( $customer_id );
		if ( ! $user_data ) {
			return 0;
		}

		$user_roles = (array) $user_data->roles;	
		// Check if role should be synced
		if ( ! $this->should_sync_role( $user_roles, $TMWNI_OPTIONS['customer_roles'] ?? array() ) ) {

			// Logged unconditionally and in the same words REST mode uses. It
			// used to be written only when the user had a role at all, so a user
			// with no role was dropped in silence and the Logs tab gave the
			// merchant nothing to go on.
			$first_role = ! empty( $user_roles[0] ) ? (string) $user_roles[0] : '';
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
			return 0;
		}

		// Get customer data
		$customer_data = $this->get_customer_data( $customer_id );
		if ( empty( $customer_data ) ) {
			// Previously a silent return: the merchant saw no log row at all and
			// could not tell this apart from the sync never having run.
			TMWNI_Settings::write_log_to_db(
				'0',
				$customer_id,
				'customer-add',
				sprintf( 'Customer sync skipped for WooCommerce Customer ID = %d — could not build a NetSuite customer payload (missing/invalid customer data).', $customer_id )
			);
			return 0;
		}

		// Get customer internal ID from database
		$get_from_db          = apply_filters( 'tm_netsuite_get_customer_db_status', true, $customer_id );
		$customer_internal_id = $get_from_db
			? get_user_meta( $customer_id, TMWNI_Settings::$ns_customer_id, true )
			: 0;

		$search_response = null;

		// Search NetSuite if no internal ID
		if ( empty( $customer_internal_id ) ) {
			$email        = apply_filters( 'tm_ns_search_customer_email', $customer_data['email'], $customer_id );
			$company_name = apply_filters( 'tm_ns_search_customer_company', $customer_data['companyName'] ?? '', $customer_id );

			// Before hitting NetSuite, check WordPress's own DB for another user
			// account or past guest order already synced under this email —
			// faster than a live search, and catches the guest-then-registers
			// case a plain NetSuite email search can't always resolve.
			if ( class_exists( 'TMWNI_API_Client' ) && $email ) {
				$local_match = TMWNI_API_Client::find_local_ns_ids_by_email( $email, $customer_id );
				if ( ! empty( $local_match['ns_internal_id'] ) ) {
					$customer_internal_id = $local_match['ns_internal_id'];
				}
			}

			if ( empty( $customer_internal_id ) ) {
				$search_response      = $this->netsuite_customer_client->search_customer_with_settings(
					$email,
					$company_name,
					$customer_id,
					$order_id
				);
				$customer_internal_id = $this->netsuite_customer_client->extract_internal_id_from_search( $search_response );
			}
		}

		// Get existing addresses if customer exists
		$existing_addresses = $this->netsuite_customer_client->get_existing_addresses(
			$search_response,
			$customer_internal_id,
			$customer_id
		);

		// Build addressbook list
		$addressbook_list = $this->build_addressbook_list(
			$customer_id,
			$customer_internal_id,
			$existing_addresses
		);

		// Apply filters
		$customer_data = apply_filters(
			'tm_netsuite_customer_data',
			$customer_data,
			$customer_id,
			$search_response
		);

		// Update or create customer
		$final_customer_internal_id = $this->netsuite_customer_client->update_or_create_customer(
			$customer_data,
			$customer_internal_id,
			$addressbook_list,
			$order_id,
			$customer_id
		);

		// Create a Contact record under the Company if the setting is enabled
		if ( $final_customer_internal_id ) {
			$this->netsuite_customer_client->maybe_create_contact( $customer_data, $customer_id, $final_customer_internal_id, $order_id );
		}

		return $final_customer_internal_id;
	}
}
