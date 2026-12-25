<?php

defined( 'ABSPATH' ) || exit;

/**
 * Guest Customer Handler
 * Handles guest customer sync to NetSuite
 * Eliminates duplication with registered customer sync
 */

require_once TMWNI_DIR . 'inc/customer.php';
require_once TMWNI_DIR . 'inc/customer_handlers/class-address-builder.php';

use NetSuite\Classes\CustomerAddressbookList;

class TMWNI_Guest_Customer_Handler {

	private $address_builder;
	private $netsuite_customer_client;

	public function __construct() {
		$this->address_builder          = new TMWNI_Address_Builder();
		$this->netsuite_customer_client = new CustomerClient();
	}

	/**
	 * Get customer data from order
	 * 
	 * @param WC_Order $order WooCommerce order
	 * @return array Customer data
	 */
	public function get_customer_data( $order ) {
		return $this->netsuite_customer_client->get_customer_data_from_order( $order );
	}

	/**
	 * Build addressbook list for guest customer
	 * 
	 * @param WC_Order $order WooCommerce order
	 * @param int $customer_internal_id NetSuite customer internal ID
	 * @param object|null $existing_addresses Existing addresses from NetSuite
	 * @return CustomerAddressbookList
	 */
	public function build_addressbook_list( $order, $customer_internal_id, $existing_addresses = null ) {
		global $TMWNI_OPTIONS;
		
		$address_types = array( 'billing', 'shipping' );
		$addresses     = array();

		// Get addresses from order
		foreach ( $address_types as $address_type ) {
			$addresses[ $address_type ] = $this->address_builder->get_order_address( $address_type, $order );
		}

		$update_instead_of_new = TMWNI_Settings::is_enabled( 
			$TMWNI_OPTIONS['addressUpdateInsteadOfNewAddress'] ?? null 
		);

		return $this->address_builder->build_addressbook_list_unified(
			$addresses,
			$customer_internal_id,
			$existing_addresses,
			$update_instead_of_new,
			0 // Guest customer has no user ID
		);
	}

	/**
	 * Sync guest customer to NetSuite
	 * 
	 * @param WC_Order $order WooCommerce order
	 * @return int|0 Customer internal ID
	 */
	public function sync_guest_customer( $order ) {
		// Check sync status
		$guest_customer_sync = apply_filters( 'tm_ns_guest_customer_sync_status_check', true, $order );
		if ( ! $guest_customer_sync ) {
			return 0;
		}

		$customer_internal_id = apply_filters( 'before_add_update_guest_netsuite_customer', 0, $order );

		// Get customer data
		$customer_data = $this->get_customer_data( $order );
		if ( empty( $customer_data ) ) {
			return 0;
		}

		$email        = apply_filters( 'tm_ns_search_customer_email', $customer_data['email'], 0 );
		$company_name = apply_filters( 'tm_ns_search_customer_company', $customer_data['companyName'] ?? '', 0 );

		// Search for existing customer
		if (empty($customer_internal_id)) {
		$search_response = $this->netsuite_customer_client->search_customer_with_settings(
			$email,
			$company_name,
			0,
			$order->get_id()
		);
			
		$customer_internal_id = $this->netsuite_customer_client->extract_internal_id_from_search( $search_response );

		}

		// Get existing addresses if customer exists
		$existing_addresses = $this->netsuite_customer_client->get_existing_addresses(
			$search_response,
			$customer_internal_id,
			0
		);

		// Build addressbook list
		$addressbook_list = $this->build_addressbook_list( 
			$order, 
			$customer_internal_id, 
			$existing_addresses 
		);

		// Update or create customer
		$final_customer_internal_id = $this->netsuite_customer_client->update_or_create_customer(
			$customer_data,
			$customer_internal_id,
			$addressbook_list,
			$order->get_id(),
			0 // Guest customer has no user ID
		);

		// Create a Contact record under the Company if the setting is enabled.
		// Guests have no user ID, so contact ID is persisted to order meta only.
		if ( $final_customer_internal_id ) {
			$this->netsuite_customer_client->maybe_create_contact(
				$customer_data,
				0, // Guest customer has no user ID
				$final_customer_internal_id,
				$order->get_id()
			);
		}

		return $final_customer_internal_id;
	}
}
