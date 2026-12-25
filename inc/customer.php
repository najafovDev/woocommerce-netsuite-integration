<?php

defined( 'ABSPATH' ) || exit;


/**
 * This class handles all API operations related to creating and updating customer 
 * on Netsuite
 * API Ref : http://tellsaqib.github.io/NSPHP-Doc/index.html
 *
 * Author : Manish Gautam
 */

// Including development toolkit provided by Netsuite
use NetSuite\NetSuiteService;
use NetSuite\Classes\Customer;
use NetSuite\Classes\Contact;
use NetSuite\Classes\UpdateRequest;
use NetSuite\Classes\AddRequest;
use NetSuite\Classes\SearchStringField;
use NetSuite\Classes\CustomerSearchBasic;
use NetSuite\Classes\SearchRequest;
use NetSuite\Classes\StringCustomFieldRef;
use NetSuite\Classes\CustomFieldList;
use NetSuite\Classes\MultiSelectCustomFieldRef;
use NetSuite\Classes\ListOrRecordRef;
use NetSuite\Classes\SelectCustomFieldRef;
use NetSuite\Classes\RecordRef;
use NetSuite\Classes\BooleanCustomFieldRef;
use NetSuite\Classes\UpdateResponse;
use NetSuite\Classes\DateCustomFieldRef;
use NetSuite\Classes\SearchMultiSelectField;
use NetSuite\Classes\SearchBooleanField;
use NetSuite\Classes\ContactSearch;
use NetSuite\Classes\ContactSearchBasic;

class CustomerClient extends CommonIntegrationFunctions {

	public $netsuiteService;
	public $object_id;  
	public $user_id;
	public $custFields = array();

	public function __construct() {
		if ( class_exists( 'SOAPClient', false ) && TMWNI_Settings::areCredentialsDefined() ) {
			$this->netsuiteService = new NetSuiteService( null, array( 'exceptions' => true ) );
		}
	}

	/**
	 * Normalize search input (email lowercased so Foo@bar.com matches foo@bar.com in NetSuite).
	 *
	 * @param string $search_type  email|company|internal_id.
	 * @param string $search_value Raw value.
	 * @return string
	 */
	private function normalize_customer_search_value( $search_type, $search_value ) {
		if ( ! is_string( $search_value ) ) {
			return $search_value;
		}
		if ( 'email' === $search_type ) {
			return strtolower( trim( $search_value ) );
		}
		if ( 'company' === $search_type ) {
			return trim( $search_value );
		}
		return $search_value;
	}

	/**
	 * Perform customer search with unified logic
	 * 
	 * @param string $search_type 'email', 'company', or 'internal_id'
	 * @param string $search_value Search value
	 * @param int $customer_id Customer ID for logging
	 * @param string $operator Search operator ('is' or 'contains')
	 * @return object|int Search response or 0 on failure
	 */
	private function perform_customer_search( $search_type, $search_value, $customer_id = 0, $operator = 'is', $order_id = 0 ) {
		$search_customer_status = apply_filters(
			'tm_netsuite_search_customer_status',
			true,
			$search_value,
			$customer_id
		);

		if ( false === $search_customer_status ) {
			return 0;
		}

		$search_value = $this->normalize_customer_search_value( $search_type, $search_value );

		// Registered customers use user ID; guests use order ID (same as customer-add logging).
		$this->object_id = $customer_id > 0 ? (int) $customer_id : (int) $order_id;

		if ( $this->object_id > 0 ) {
			$this->netsuiteService->logRequests();
		}

		$log_operation = 'customer-search-' . sanitize_key( $search_type );

		$this->netsuiteService->setSearchPreferences( false, 20 );

		$search_field              = new SearchStringField();
		$search_field->operator    = $operator;
		$search_field->searchValue = $search_value;

		$search = new CustomerSearchBasic();
		
		// Set the appropriate search field
		switch ( $search_type ) {
			case 'email':
				$search->email  = $search_field;
				$search_keyword = $search_value;
				break;
			case 'company':
				$search->companyName = $search_field;
				$search_keyword      = 'company: ' . $search_value;
				break;
			case 'internal_id':
				$search_multi              = new SearchMultiSelectField();
				$search_multi->operator    = 'anyOf';
				$search_multi->searchValue = array( $search_value );
				$search->internalId        = $search_multi;
				$search_keyword            = 'internal_id: ' . $search_value;
				break;
			default:
				return 0;
		}

		$inactive              = new SearchBooleanField();
		$inactive->operator    = 'is';
		$inactive->searchValue = false;
		$search->isInactive    = $inactive;

		$search = apply_filters( 'tm_ns_search_customer_request', $search, $search_value, $customer_id );

		// Logger reads metadata from searchRecord (SearchRequest has no "record" property).
		// NetSuite toolkit classes are not marked AllowDynamicProperties; suppress PHP 8.2+ deprecation notices.
		if ( $this->object_id > 0 ) {
			@$search->logId        = $this->object_id;
			@$search->requestType  = 'customer';
			@$search->logOperation = $log_operation;
		}

		$request               = new SearchRequest();
		$request->searchRecord = $search;

		try {
			$search_response = $this->netsuiteService->search( $request );
			
			// Skip logging for internal_id searches
			if ( 'internal_id' !== $search_type ) {
				$customer_internal_id = $this->handleAPISearchResponse( $search_response, $log_operation, $search_keyword );
			} 

			$search_response = apply_filters( 'tm_ns_customer_response', $search_response, $customer_internal_id, $customer_id );

			if ( isset( $search_response->searchResult->totalRecords ) && $search_response->searchResult->totalRecords > 0 ) {
				$customer_internal_id = $search_response->searchResult->recordList->record[0]->internalId;
				return $search_response;
			}


			return  0;

		} catch ( SoapFault $e ) {
			// Skip logging for internal_id searches
			if ( 'internal_id' !== $search_type ) {
				$this->handle_search_error( $e, $search_keyword, $log_operation );
			}
			return 0;
		}
	}

	/**
	 * Handle search error logging
	 * 
	 * @param SoapFault $e Exception
	 * @param string $search_keyword Search keyword for logging
	 * @param string $operation Operation slug stored in logs / XML filenames.
	 */
	private function handle_search_error( $e, $search_keyword, $operation = 'customer' ) {
		$error_msg = sprintf(
			"SOAP API Error occurred on '%s' operation failed for WooCommerce customer, ID = %d. Search Keyword: %s. Error Message: %s",
			$operation,
			$this->object_id,
			$search_keyword,
			$e->getMessage()
		);

		$this->handleLog( 0, $this->object_id, $operation, $error_msg );
	}

	/**
	 * Search customer using email
	 * 
	 * @param string $email Customer email
	 * @param int $customer_id Customer ID
	 * @return object|int Search response or 0 on failure
	 */
	public function searchCustomer( $email, $customer_id = 0, $order_id = 0 ) {
		$email = is_string( $email ) ? strtolower( trim( $email ) ) : $email;
		return $this->perform_customer_search( 'email', $email, $customer_id, 'is', $order_id );
	}

	/**
	 * Search customer by company name
	 * 
	 * @param string $company_name Company name
	 * @param int $customer_id Customer ID
	 * @return object|int Search response or 0 on failure
	 */
	public function searchCustomerByCompanyName( $company_name, $customer_id = 0, $order_id = 0 ) {
		return $this->perform_customer_search( 'company', $company_name, $customer_id, 'contains', $order_id );
	}

	/**
	 * Search customer by internal ID
	 * 
	 * @param int $internal_id NetSuite internal ID
	 * @param int $customer_id Customer ID for logging
	 * @return object|null Customer record with addressbook list or null
	 */
	public function searchCustomerByInternalId( $internal_id, $customer_id = 0 ) {
		$search_response = $this->perform_customer_search( 'internal_id', $internal_id, $customer_id, 'anyOf' );
		
		if ( empty( $search_response ) || ! is_object( $search_response ) ) {
			return null;
		}

		if ( isset( $search_response->searchResult->recordList->record[0]->addressbookList ) ) {
			return $search_response->searchResult->recordList->record[0]->addressbookList;
		}

		return null;
	}

	/**
	 * Get customer data from WordPress user
	 * 
	 * @param int $customer_id User ID
	 * @return array Customer data
	 */
	public function get_customer_data_from_user( $customer_id ) {
		$user = get_userdata( $customer_id );
		if ( ! $user ) {
			return array();
		}

		$first_name = ! empty( $user->first_name )
			? $user->first_name
			: get_user_meta( $customer_id, 'billing_first_name', true );

		$last_name = ! empty( $user->last_name )
			? $user->last_name
			: get_user_meta( $customer_id, 'billing_last_name', true );

		return array(
			'customer_id' => $customer_id,
			'firstName'   => $first_name,
			'lastName'    => $last_name,
			'email'       => $user->user_email,
			'companyName' => get_user_meta( $customer_id, 'billing_company', true ),
			'phone'       => get_user_meta( $customer_id, 'billing_phone', true ),
		);
	}

	/**
	 * Get customer data from WooCommerce order
	 * 
	 * @param WC_Order $order WooCommerce order
	 * @return array Customer data
	 */
	public function get_customer_data_from_order( $order ) {
		return array(
			'customer_id'  => 0,
			'firstName'    => $order->get_billing_first_name(),
			'lastName'     => $order->get_billing_last_name(),
			'email'        => $order->get_billing_email(),
			'companyName'  => $order->get_billing_company(),
			'phone'        => $order->get_billing_phone(),
		);
	}

	/**
	 * Extract internal ID from search response
	 * 
	 * @param object|int $search_response Search response object or 0
	 * @return int Customer internal ID (0 if not found)
	 */
	public function extract_internal_id_from_search( $search_response ) {
		if ( empty( $search_response ) || ! is_object( $search_response ) ) {
			return 0;
		}

		if ( isset( $search_response->searchResult->recordList->record[0]->internalId ) ) {
			return $search_response->searchResult->recordList->record[0]->internalId;
		}

		return 0;
	}

	/**
	 * Get existing addresses from search response or fetch by internal ID
	 * 
	 * @param object|null $search_response Search response
	 * @param int $customer_internal_id Customer internal ID
	 * @param int $customer_id Customer ID (for logging)
	 * @return object|null Addressbook list or null
	 */
	public function get_existing_addresses( $search_response, $customer_internal_id, $customer_id = 0 ) {
		if ( empty( $customer_internal_id ) ) {
			return null;
		}

		// Try to get from search response first
		if ( ! empty( $search_response ) 
			&& is_object( $search_response )
			&& isset( $search_response->searchResult->recordList->record[0]->addressbookList )
			&& ! empty( $search_response->searchResult->recordList->record[0]->addressbookList ) ) {
			return $search_response->searchResult->recordList->record[0]->addressbookList;
		}

		// Fallback: fetch by internal ID
		return $this->searchCustomerByInternalId( $customer_internal_id, $customer_id );
	}

	/**
	 * Update or create customer in NetSuite
	 * Unified method to handle both update and create operations
	 * 
	 * @param array $customer_data Customer data
	 * @param int $customer_internal_id NetSuite customer internal ID (0 for new customer)
	 * @param CustomerAddressbookList $addressbook_list Addressbook list
	 * @param int $order_id Optional order ID
	 * @param int $customer_id Customer ID (for registered customers, 0 for guest)
	 * @return int Customer internal ID (0 on failure)
	 */
	public function update_or_create_customer( $customer_data, $customer_internal_id, $addressbook_list, $order_id = 0, $customer_id = 0 ) {
		global $TMWNI_OPTIONS;

		if ( ! empty( $customer_internal_id ) ) {
			if ( isset( $TMWNI_OPTIONS['disableCustomerUpdate'] ) && 'on' === $TMWNI_OPTIONS['disableCustomerUpdate'] ) {
				return (int) $customer_internal_id;
			}

			return $this->updateCustomer(
				$customer_data,
				$customer_internal_id,
				$addressbook_list,
				$order_id
			);
		}

		// Create new customer
		$new_internal_id = $this->addCustomer(
			$customer_data,
			$addressbook_list,
			$order_id
		);

		if ( $new_internal_id ) {
			if ( $customer_id > 0 ) {
				// Registered customer.
				update_user_meta( $customer_id, TMWNI_Settings::$ns_customer_id, $new_internal_id );
				if ( ! empty( $order_id ) ) {
					tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_customer_id, $new_internal_id );
				}
			} elseif ( ! empty( $order_id ) ) {
				// Guest checkout — no user account to store the ID on, so it
				// belongs on the order under its own meta key. This was
				// previously never written for guests at all: every guest
				// order (even repeat orders from the same email) re-searched
				// with nothing to find and could end up re-creating records.
				tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_guest_customer_id, $new_internal_id );
			}
		}

		return $new_internal_id;
	}

	/**
	 * Search customer with settings-aware logic
	 * Respects disableEmailCustomerSearch and allowCompanyBasedSearch settings
	 * 
	 * @param string $email Customer email
	 * @param string $company_name Optional company name
	 * @param int $customer_id Customer ID (0 for guest)
	 * @return object|int Search response or 0 on failure
	 */
	public function search_customer_with_settings( $email, $company_name = '', $customer_id = 0, $order_id = 0 ) {
		global $TMWNI_OPTIONS;

		// Check if email search is enabled
		// If disableEmailCustomerSearch is NOT checked (empty/false), then don't search by email
		// If disableEmailCustomerSearch IS checked (enabled/true), then search by email
		$email_search_enabled = TMWNI_Settings::is_enabled(
			$TMWNI_OPTIONS['disableEmailCustomerSearch'] ?? null
		);

		// Check if company-based search is enabled
		$allow_company_search = TMWNI_Settings::is_enabled(
			$TMWNI_OPTIONS['allowCompanyBasedSearch'] ?? null
		);

		// Try email search only if email search is enabled (disableEmailCustomerSearch is checked)
		if ( ! $email_search_enabled && ! empty( $email ) ) {
			$response = $this->searchCustomer( $email, $customer_id, $order_id );
			if ( $response && $this->extract_internal_id_from_search( $response ) > 0 ) {
				return $response;
			}
		}

		// Try company search if enabled
		if ( $allow_company_search && ! empty( $company_name ) ) {
			$response = $this->searchCustomerByCompanyName( $company_name, $customer_id, $order_id );
			if ( $response && $this->extract_internal_id_from_search( $response ) > 0 ) {
				return $response;
			}
		}

		return 0;
	}

	/**
	 * Build customer request data
	 * 
	 * @param array $customer_data Customer data
	 * @param CustomerAddressbookList $add_list Addressbook list
	 * @param int $order_id Order ID
	 * @param int $customer_internal_id Customer internal ID (0 for new)
	 * @return Customer Customer object
	 */
	public function CustomerRequestData( $customer_data, $add_list, $order_id, $customer_internal_id = 0 ) {
		global $TMWNI_OPTIONS;
		
		$order  = wc_get_order( $order_id );
		$log_id = ! empty( $customer_data['customer_id'] ) ? $customer_data['customer_id'] : $order_id;
		
		$customer = new Customer();
		$this->customerConditionalMapping( $customer_data, $order, $customer_internal_id );

		if ( ! isset( $TMWNI_OPTIONS['isEntityIdAuto'] ) ) {
			$customer->entityId = $customer_data['email'];
		}

		if ( isset( $TMWNI_OPTIONS['customer_subsidiary'] ) && ! empty( $TMWNI_OPTIONS['customer_subsidiary'] ) ) {
			$subsidiary             = new RecordRef();
			$subsidiary->internalId = $TMWNI_OPTIONS['customer_subsidiary'];
			$customer->subsidiary   = $subsidiary;
		}

		$customer->addressbookList = $add_list;
		$this->set_customer_company_person_fields( $customer, $customer_data );
		$customer->email = $customer_data['email'];
		$customer->phone = $customer_data['phone'];
		// Custom properties for logging (suppress PHP 8.2+ deprecation warning)
		@$customer->logId       = $log_id;
		@$customer->requestType = 'customer';

		$this->createRequest( $customer, $customer_data );

		return $customer;
	}

	/**
	 * Set customer company/person fields based on settings
	 * 
	 * @param Customer $customer Customer object
	 * @param array $customer_data Customer data
	 */
	private function set_customer_company_person_fields( &$customer, $customer_data ) {
		global $TMWNI_OPTIONS;

		// Check if "Send customers as Company" is enabled
		$send_as_company = TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['enableSendCustomersAsCo'] ?? null );

		if ( ! $send_as_company ) {
			// Send as person
			$customer->isPerson  = true;
			$customer->firstName = ! empty( $customer_data['firstName'] )
				? $customer_data['firstName']
				: TMWNI_Settings::$customerDummyFisrtName;
			$customer->lastName  = ! empty( $customer_data['lastName'] )
				? $customer_data['lastName']
				: TMWNI_Settings::$customerDummyLastName;
			return;
		}

		// Get the sub-option: 'all' or 'billing'
		$company_option = $TMWNI_OPTIONS['enableCustomerAsCompany'] ?? 'all';

		// Determine if this customer should be sent as company
		$should_send_as_company = false;

		if ( 'all' === $company_option ) {
			// "Send All Customers as Company" - always send as company
			$should_send_as_company = true;
		} elseif ( 'billing' === $company_option ) {
			// "Send as Company When Billing Address Has Company Name" - only if company name exists
			$should_send_as_company = ! empty( $customer_data['companyName'] );
		}

		if ( $should_send_as_company ) {
			$customer->isPerson    = false;
			$customer->companyName = ! empty( $customer_data['companyName'] )
				? $customer_data['companyName']
				: $customer_data['firstName'] . ' ' . $customer_data['lastName'];
		} else {
			// Sub-option condition not met, send as person
			$customer->isPerson  = true;
			$customer->firstName = ! empty( $customer_data['firstName'] )
				? $customer_data['firstName']
				: TMWNI_Settings::$customerDummyFisrtName;
			$customer->lastName  = ! empty( $customer_data['lastName'] )
				? $customer_data['lastName']
				: TMWNI_Settings::$customerDummyLastName;
		}
	}

	/**
	 * Adding customer in Netsuite based on woocommerce customer data
	 * 
	 * @param array $customer_data Customer data
	 * @param CustomerAddressbookList $add_list Addressbook list
	 * @param int $order_id Order ID
	 * @return int Customer internal ID (0 on failure)
	 */
	public function addCustomer( $customer_data, $add_list, $order_id = 0 ) {
		$customer_sync_status = apply_filters(
			'tm_netsuite_customer_sync_status',
			true,
			$customer_data,
			$add_list,
			$order_id
		);

		if ( false === $customer_sync_status ) {
			return 0;
		}

		// Enable SOAP request/response XML logging for both:
		// - registered customers (customer_id is set)
		// - guest/order-based customers (customer_id is 0, but order_id is set)
		if ( ! empty( $customer_data['customer_id'] ) || ! empty( $order_id ) ) {
			$this->netsuiteService->logRequests();
		}

		// For guest/order-based customers, customer_id is 0; use order_id for logging/XML download filenames.
		$this->object_id = ! empty( $customer_data['customer_id'] ) ? (int) $customer_data['customer_id'] : (int) $order_id;
		$customer        = $this->CustomerRequestData( $customer_data, $add_list, $order_id );

		$customer = apply_filters( 'tm_add_request_customer_data', $customer, $customer_data['customer_id'], $order_id );

		$request         = new AddRequest();
		$request->record = $customer;

		

		try {
			$add_response = $this->netsuiteService->add( $request );

			if ( 1 == $add_response->writeResponse->status->isSuccess ) {
				do_action( 'tm_netsuite_after_customer_add', $add_response, $customer_data, $add_list, $order_id );
			}

			return $this->handleAPIAddResponse( $add_response, 'customer-add', $order_id );

		} catch ( SoapFault $e ) {
			$this->handle_api_error( $e, 'customer-add', $order_id );
			return 0;
		}
	}

	/**
	 * Updating customer based on its internal id
	 * 
	 * @param array $customer_data Customer data
	 * @param int $customer_internal_id Customer internal ID
	 * @param CustomerAddressbookList $add_list Addressbook list
	 * @param int $order_id Order ID
	 * @return int Customer internal ID (0 on failure)
	 */
	public function updateCustomer( $customer_data, $customer_internal_id, $add_list, $order_id = 0 ) {
		$customer_sync_status = apply_filters(
			'tm_netsuite_customer_update_status',
			true,
			$customer_data,
			$add_list,
			$order_id
		);

		if ( false === $customer_sync_status ) {
			return $customer_internal_id;
		}

		// Enable SOAP request/response XML logging for both:
		// - registered customers (customer_id is set)
		// - guest/order-based updates (customer_id is 0, but order_id is set)
		if ( ! empty( $customer_data['customer_id'] ) || ! empty( $order_id ) ) {
			$this->netsuiteService->logRequests();
		}

		// For guest/order-based customers, customer_id is 0; use order_id for logging/XML download filenames.
		$this->object_id      = ! empty( $customer_data['customer_id'] ) ? (int) $customer_data['customer_id'] : (int) $order_id;
		$customer             = $this->CustomerRequestData( $customer_data, $add_list, $order_id, $customer_internal_id );
		$customer->internalId = $customer_internal_id;

		$customer = apply_filters( 'tm_update_request_customer_data', $customer, $customer_data['customer_id'], $order_id );

		$request         = new UpdateRequest();
		$request->record = $customer;

		try {
			$update_response = $this->netsuiteService->update( $request );

			if ( 1 == $update_response->writeResponse->status->isSuccess ) {
				do_action( 'tm_netsuite_after_customer_update', $customer_data, $add_list, $order_id );
			}

			return $this->handleAPIUpdateResponse( $update_response, 'customer-update', $order_id );

		} catch ( SoapFault $e ) {
			$this->handle_api_error( $e, 'customer-update', $order_id );
			return 0;
		}
	}

	/**
	 * Search NetSuite for an existing Contact record by email address.
	 *
	 * @param string $email      Contact email to search for.
	 * @param int    $object_id  WooCommerce user or order ID used for logging.
	 * @return int  Contact internal ID, or 0 if not found.
	 */
	public function search_contact_by_email( $email, $object_id = 0 ) {
		if ( empty( $email ) ) {
			return 0;
		}

		$this->object_id = (int) $object_id;

		if ( $this->object_id > 0 ) {
			$this->netsuiteService->logRequests();
		}

		$this->netsuiteService->setSearchPreferences( false, 1 );

		$email_field              = new SearchStringField();
		$email_field->operator    = 'is';
		$email_field->searchValue = strtolower( trim( $email ) );

		$inactive              = new SearchBooleanField();
		$inactive->operator    = 'is';
		$inactive->searchValue = false;

		$basic             = new ContactSearchBasic();
		$basic->email      = $email_field;
		$basic->isInactive = $inactive;

		$search        = new ContactSearch();
		$search->basic = $basic;

		$request               = new SearchRequest();
		$request->searchRecord = $search;

		try {
			$response = $this->netsuiteService->search( $request );

			if (
				isset( $response->searchResult->totalRecords ) &&
				$response->searchResult->totalRecords > 0 &&
				isset( $response->searchResult->recordList->record[0]->internalId )
			) {
				$found_id = (int) $response->searchResult->recordList->record[0]->internalId;
				$this->handleLog(
					1,
					$this->object_id,
					'contact-search',
					sprintf( "'Contact Search' operation successful for email '%s'. Found existing NetSuite Contact Internal ID: %d.", $email, $found_id )
				);
				return $found_id;
			}

			$this->handleLog(
				1,
				$this->object_id,
				'contact-search',
				sprintf( "'Contact Search' operation successful for email '%s'. No existing contact found.", $email )
			);
			return 0;

		} catch ( SoapFault $e ) {
			$this->handleLog(
				0,
				$this->object_id,
				'contact-search',
				sprintf( "'Contact Search' operation failed for email '%s'. Error Message: %s", $email, $e->getMessage() )
			);
			return 0;
		}
	}

	/**
	 * Determine whether the given customer_data would be synced as a Company
	 * (not a Person) based on current plugin settings.
	 *
	 * @param array $customer_data Customer data array (must include 'companyName').
	 * @return bool
	 */
	public function is_customer_synced_as_company( $customer_data ) {
		global $TMWNI_OPTIONS;

		if ( ! TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['enableSendCustomersAsCo'] ?? null ) ) {
			return false;
		}

		$company_option = $TMWNI_OPTIONS['enableCustomerAsCompany'] ?? 'all';

		if ( 'all' === $company_option ) {
			return true;
		}

		if ( 'billing' === $company_option ) {
			return ! empty( $customer_data['companyName'] );
		}

		return false;
	}

	/**
	 * Create a NetSuite Contact record linked to a Company customer.
	 *
	 * @param array $customer_data  Customer data (firstName, lastName, email, phone).
	 * @param int   $company_internal_id  NetSuite internal ID of the parent Company record.
	 * @param int   $order_id  Optional order ID used for logging.
	 * @return int  Contact internal ID, or 0 on failure.
	 */
	public function create_contact( $customer_data, $company_internal_id, $order_id = 0 ) {
		global $TMWNI_OPTIONS;

		$contact            = new Contact();
		$contact->firstName = ! empty( $customer_data['firstName'] )
			? $customer_data['firstName']
			: TMWNI_Settings::$customerDummyFisrtName;
		$contact->lastName  = ! empty( $customer_data['lastName'] )
			? $customer_data['lastName']
			: TMWNI_Settings::$customerDummyLastName;
		$contact->email     = $customer_data['email'] ?? '';
		$contact->phone     = $customer_data['phone'] ?? '';

		// Link contact to its parent company
		$company_ref             = new RecordRef();
		$company_ref->internalId = $company_internal_id;
		$contact->company        = $company_ref;

		// Mirror the subsidiary setting used for customers
		if ( ! empty( $TMWNI_OPTIONS['customer_subsidiary'] ) ) {
			$subsidiary             = new RecordRef();
			$subsidiary->internalId = $TMWNI_OPTIONS['customer_subsidiary'];
			$contact->subsidiary    = $subsidiary;
		}

		// Custom properties used for log file naming (suppress PHP 8.2+ deprecation)
		@$contact->logId       = ! empty( $customer_data['customer_id'] ) ? $customer_data['customer_id'] : $order_id;
		@$contact->requestType = 'contact';

		$this->object_id = ! empty( $customer_data['customer_id'] )
			? (int) $customer_data['customer_id']
			: (int) $order_id;

		if ( ! empty( $customer_data['customer_id'] ) || ! empty( $order_id ) ) {
			$this->netsuiteService->logRequests();
		}

		$request         = new AddRequest();
		$request->record = $contact;

		try {
			$add_response = $this->netsuiteService->add( $request );

			return $this->handleAPIAddResponse( $add_response, 'contact-add', $order_id );

		} catch ( SoapFault $e ) {
			$this->handle_api_error( $e, 'contact-add', $order_id );
			return 0;
		}
	}

	/**
	 * Create a NetSuite Contact linked to the Company customer when applicable.
	 *
	 * Shared by both the registered-customer and guest-customer sync paths so the
	 * behaviour is identical regardless of whether a WooCommerce user account exists.
	 * Creates a Contact only when:
	 *   1. The "Also create a contact record" setting is enabled.
	 *   2. The customer is being synced as a Company (not a Person).
	 *   3. A Contact does not already exist for this customer.
	 *
	 * On success, persists the Contact Internal ID to user meta (registered only)
	 * and order meta (when an order ID is supplied).
	 *
	 * @param array $customer_data        WooCommerce customer data array.
	 * @param int   $customer_id          WooCommerce user ID (0 for guests).
	 * @param int   $company_internal_id  NetSuite Company customer internal ID.
	 * @param int   $order_id             Optional order ID.
	 * @return int  Contact internal ID, or 0 if none created/found.
	 */
	public function maybe_create_contact( $customer_data, $customer_id, $company_internal_id, $order_id = 0 ) {
		global $TMWNI_OPTIONS;

		$customer_id = (int) $customer_id;
		$order_id    = (int) $order_id;

		// 1. Bail if "Also create a contact record" setting is off.
		if ( ! TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['enableContactCreate'] ?? null ) ) {
			return 0;
		}

		// 2. Bail if this customer is synced as a Person, not a Company.
		if ( ! $this->is_customer_synced_as_company( $customer_data ) ) {
			return 0;
		}

		$log_object_id = $customer_id > 0 ? $customer_id : $order_id;

		// 3. Fast local check — reuse a contact ID already stored on the user.
		if ( $customer_id > 0 ) {
			$existing_contact_id = get_user_meta( $customer_id, TMWNI_Settings::$ns_contact_id, true );
			if ( ! empty( $existing_contact_id ) ) {
				if ( ! empty( $order_id ) ) {
					tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_contact_id, $existing_contact_id );
				}
				return (int) $existing_contact_id;
			}
		} elseif ( ! empty( $order_id ) ) {
			// Guests: reuse a contact ID already stored on the order.
			$existing_contact_id = tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_contact_id, true );
			if ( ! empty( $existing_contact_id ) ) {
				return (int) $existing_contact_id;
			}
		}

		// 4. Check WordPress's own DB for another user/order already carrying a
		// contact ID under this email, before falling back to a live NetSuite
		// search — faster, and catches cases (e.g. guest-then-registers) a
		// same-user-only meta check above can't.
		$email               = $customer_data['email'] ?? '';
		$existing_contact_id = 0;
		if ( class_exists( 'TMWNI_API_Client' ) && $email ) {
			$local_match = TMWNI_API_Client::find_local_ns_ids_by_email( $email, $customer_id );
			if ( ! empty( $local_match['ns_contact_id'] ) ) {
				$existing_contact_id = (int) $local_match['ns_contact_id'];
				$this->handleLog(
					1,
					$log_object_id,
					'contact-search',
					sprintf( "'Contact Search' operation successful for email '%s'. Found existing NetSuite Contact Internal ID: %d (matched locally in WordPress).", $email, $existing_contact_id )
				);
			}
		}

		// 5. Search NetSuite by email before creating to prevent duplicates.
		if ( ! $existing_contact_id ) {
			$existing_contact_id = $this->search_contact_by_email( $email, $log_object_id );
		}

		if ( $existing_contact_id ) {
			if ( $customer_id > 0 ) {
				update_user_meta( $customer_id, TMWNI_Settings::$ns_contact_id, $existing_contact_id );
			}
			if ( ! empty( $order_id ) ) {
				tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_contact_id, $existing_contact_id );
			}
			return (int) $existing_contact_id;
		}

		// 6. No existing contact found — create one.
		$contact_internal_id = $this->create_contact(
			$customer_data,
			$company_internal_id,
			$order_id
		);

		if ( ! $contact_internal_id ) {
			// The create can fail with "a contact record with this name already
			// exists" even right after our own search came back empty — NetSuite's
			// search index can lag a few seconds behind a write, so a concurrent
			// sync (e.g. a retry, or two triggers firing for the same customer)
			// can create the contact in that gap. Re-search once before giving up
			// — if it exists now, recover its ID instead of failing the sync.
			$contact_internal_id = $this->search_contact_by_email( $email, $log_object_id );
			if ( ! $contact_internal_id ) {
				return 0;
			}
		}

		// 6. Persist the new Contact Internal ID.
		if ( $customer_id > 0 ) {
			update_user_meta( $customer_id, TMWNI_Settings::$ns_contact_id, $contact_internal_id );
		}
		if ( ! empty( $order_id ) ) {
			tm_ns_update_post_meta( $order_id, TMWNI_Settings::$ns_contact_id, $contact_internal_id );
		}

		return (int) $contact_internal_id;
	}

	/**
	 * Handle API error logging
	 *
	 * @param SoapFault $e Exception
	 * @param string $operation Operation name
	 * @param int $order_id Order ID
	 */
	private function handle_api_error( $e, $operation, $order_id = 0 ) {
		$error_msg = sprintf(
			"SOAP API Error occurred on '%s' operation failed for WooCommerce %s, ID = %d. Error Message: %s",
			ucfirst( $operation ),
			$operation,
			$this->object_id,
			$e->getMessage()
		);

		$this->handleLog( 0, $this->object_id, $operation, $error_msg, $order_id );
	}

	/**
	 * Creating customer request with custom fields
	 * 
	 * @param Customer $customer Customer object (passed by reference)
	 * @param array $customer_data Customer data with ns_customer_fields
	 */
	public function createRequest( &$customer, $customer_data ) {
		// Same reuse hazard as OrderClient::createRequest() -- see the note
		// there. CustomerClient is built in the constructor of the customer
		// handlers, which are themselves created once on the singleton loader,
		// so custom fields from the previous customer would otherwise ride
		// along on the next one.
		$this->custFields = array();

		if ( empty( $customer_data['ns_customer_fields'] ) || ! is_array( $customer_data['ns_customer_fields'] ) ) {
			return;
		}

		foreach ( $customer_data['ns_customer_fields'] as $ns_field => $value ) {
			if ( empty( $value['type'] ) ) {
				continue;
			}

			$this->set_custom_field_value( $customer, $ns_field, $value );
		}
	}

	/**
	 * Set custom field value based on type
	 * 
	 * @param Customer $customer Customer object (passed by reference)
	 * @param string $ns_field Field name
	 * @param array $value Field value with type
	 */
	private function set_custom_field_value( &$customer, $ns_field, $value ) {
		$type        = trim( $value['type'] );
		$field_value = $value['value'] ?? '';

		switch ( $type ) {
			case 'string':
			case 'float':
			case 'integer':
			case 'GlobalSubscriptionStatus':
				// Special handling for phone field
				if ( 'phone' === $ns_field && strlen( $field_value ) <= 6 ) {
					break;
				}
				$customer->$ns_field = $field_value;
				break;

			case 'dateTime':
				$customer->$ns_field = gmdate( DATE_ATOM, strtotime( $field_value ) );
				break;

			case 'boolean':
				$customer->$ns_field = $field_value;
				break;

			case 'RecordRef':
				$customer->$ns_field             = new RecordRef();
				$customer->$ns_field->internalId = $field_value;
				break;

			case 'customboolean':
				$customer->customFieldList = $this->customFieldboolean( $ns_field, $field_value );
				break;

			case 'customstringfield':
				$customer->customFieldList = $this->customField( $ns_field, $field_value );
				break;

			case 'customselectfield':
				$customer->customFieldList = $this->customFieldSelect( $ns_field, $field_value );
				break;

			case 'custommultiselectfield':
				$multiselect_values        = explode( ',', $field_value );
				$customer->customFieldList = $this->customFieldMultiSelect( $ns_field, $multiselect_values );
				break;

			case 'customrecordref':
				$customer->customFieldList = $this->customRecordRefField( $ns_field, $field_value );
				break;

			case 'customcurrdatefield':
				$customer->customFieldList = $this->customField( $ns_field, gmdate( DATE_ATOM ) );
				break;

			case 'customdateTime':
				$customer->customFieldList = $this->customField( $ns_field, $field_value );
				break;
		}
	}

	/**
	 * Creating custom field list array
	 * 
	 * @param object $cust_field Custom field object
	 * @return CustomFieldList Custom field list
	 */
	public function customFieldList( $cust_field ) {
		$this->custFields[]             = $cust_field;
		$custom_field_list              = new CustomFieldList();
		$custom_field_list->customField = $this->custFields;
		return $custom_field_list;
	}

	/**
	 * Creating custom string field instance
	 * 
	 * @param string $script_id Script ID
	 * @param string $value Field value
	 * @return CustomFieldList Custom field list
	 */
	public function customField( $script_id, $value ) {
		$cust_field           = new StringCustomFieldRef();
		$cust_field->scriptId = $script_id;
		$cust_field->value    = $value;
		return $this->customFieldList( $cust_field );
	}

	/**
	 * Creating custom record ref field instance
	 * 
	 * @param string $script_id Script ID
	 * @param string $value Internal ID value
	 * @return CustomFieldList Custom field list
	 */
	public function customRecordRefField( $script_id, $value ) {
		$cust_field                    = new StringCustomFieldRef();
		$cust_field->scriptId          = $script_id;
		$cust_field->value             = new RecordRef();
		$cust_field->value->internalId = $value;
		return $this->customFieldList( $cust_field );
	}

	/**
	 * Creating custom select field instance
	 * 
	 * @param string $script_id Script ID
	 * @param string $value Internal ID value
	 * @return CustomFieldList Custom field list
	 */
	public function customFieldSelect( $script_id, $value ) {
		$cust_field_select           = new SelectCustomFieldRef();
		$cust_field_select->scriptId = $script_id;
		$rec_ref                     = new ListOrRecordRef();
		$rec_ref->internalId         = $value;
		$cust_field_select->value    = $rec_ref;
		return $this->customFieldList( $cust_field_select );
	}

	/**
	 * Creating custom multiselect field instance
	 * 
	 * @param string $script_id Script ID
	 * @param array $values Array of values
	 * @return CustomFieldList Custom field list
	 */
	public function customFieldMultiSelect( $script_id, array $values ) {
		$multi_values                     = array();
		$cust_field_multiselect           = new MultiSelectCustomFieldRef();
		$cust_field_multiselect->scriptId = $script_id;

		foreach ( $values as $item ) {
			$rec_ref        = new ListOrRecordRef();
			$rec_ref->name  = $item;
			$multi_values[] = $rec_ref;
		}

		$cust_field_multiselect->value = $multi_values;
		return $this->customFieldList( $cust_field_multiselect );
	}

	/**
	 * Creating custom boolean field instance
	 * 
	 * @param string $script_id Script ID
	 * @param bool $value Boolean value
	 * @return CustomFieldList Custom field list
	 */
	public function customFieldboolean( $script_id, $value ) {
		$cust_field_boolean           = new BooleanCustomFieldRef();
		$cust_field_boolean->scriptId = $script_id;
		$cust_field_boolean->value    = $value;
		return $this->customFieldList( $cust_field_boolean );
	}

	/**
	 * Get saved value based on mapping type
	 * 
	 * @param array $mapping Mapping configuration
	 * @param array $customer_data Customer data
	 * @param WC_Order|null $order Order object
	 * @return string Saved value
	 */
	private function get_mapping_saved_value( $mapping, $customer_data, $order = null ) {
		$saved_value = '';

		switch ( $mapping['type'] ) {
			case 1: // WooCommerce default field
				if ( 'user_id' === $mapping['wc_field_key'] ) {
					$saved_value = $this->user_id;
				} elseif ( 'email' === $mapping['wc_field_key'] ) {
					$saved_value = $customer_data['email'];
				} else {
					$prefix      = ( false === strstr( $mapping['wc_field_key'], 'shipping_' ) ) ? 'billing_' : '';
					$saved_value = get_user_meta( $this->user_id, $prefix . $mapping['wc_field_key'], true );
				}
				break;

			case 2: // User meta
				$saved_value = get_user_meta( $this->user_id, $mapping['wc_field_key'], true );
				break;

			case 3: // Order data
				if ( ! empty( $order ) ) {
					$saved_value = tm_ns_get_order_data( $order, $mapping );
				}
				break;

			case 4: // Order meta
				if ( ! empty( $order ) ) {
					$saved_value = tm_ns_get_post_meta( $order->get_id(), $mapping['wc_field_key'] );
				}
				break;
		}

		return $saved_value;
	}

	/**
	 * Check if mapping condition matches
	 * 
	 * @param string $saved_value Saved value
	 * @param array $mapping Mapping configuration
	 * @return bool True if condition matches
	 */
	private function check_mapping_condition( $saved_value, $mapping ) {
		$operator          = $mapping['wc_where_op'] ?? '';
		$expected_value    = strtolower( (string) ( $mapping['wc_field_value'] ?? '' ) );
		$saved_value_lower = strtolower( (string) $saved_value );

		switch ( $operator ) {
			case 'contains':
				return false !== strpos( $saved_value_lower, $expected_value );

			case 'doesnotcontain':
				return false === strpos( $saved_value_lower, $expected_value );

			case 'is':
				if ( 'null' === $expected_value ) {
					return empty( $saved_value );
				}
				return $saved_value_lower === $expected_value;

			case 'isnot':
				if ( 'null' === $expected_value ) {
					return ! empty( $saved_value );
				}
				return $saved_value_lower !== $expected_value;

			default:
				return false;
		}
	}

	/**
	 * Creating conditional mapping for customer
	 * 
	 * @param array $customer_data Customer data (passed by reference)
	 * @param WC_Order|null $order Order object
	 * @param int $customer_internal_id Customer internal ID
	 * @return bool True on success
	 */
	public function customerConditionalMapping( &$customer_data, $order, $customer_internal_id = '' ) {
		$this->user_id                       = $customer_data['customer_id'];
		$customer_data['ns_customer_fields'] = array();

		$cm_options = get_option( 'customer_cm_options' );
		if ( empty( $cm_options ) || ! is_array( $cm_options ) ) {
			return true;
		}

		// NetSuite fields that must not be sent on an update, because at least one
		// rule targeting them is flagged "skip when updating". Collected rather than
		// simply skipping the rule: rules all write into one field map, so another
		// (unflagged) rule targeting the same field would otherwise put the value
		// straight back and the flag would appear to do nothing. A flag therefore
		// suppresses the FIELD, not merely its own rule.
		$blocked_on_update = array();

		foreach ( $cm_options as $mapping ) {
			// Skip if exclude in update is enabled and customer exists
			if ( ! empty( $customer_internal_id )
				&& isset( $mapping['exlcude_in_update'] )
				&& TMWNI_Settings::is_enabled( $mapping['exlcude_in_update'] ) ) {
				$blocked_key = trim( (string) ( $mapping['ns_field_key'] ?? '' ) );
				if ( '' !== $blocked_key ) {
					$blocked_on_update[ $blocked_key ] = true;
				}
				continue;
			}

			$operator = $mapping['operator'] ?? 0;

			switch ( $operator ) {
				case 1: // Conditional mapping
					if ( empty( $mapping['wc_field_key'] ) 
						|| empty( $mapping['wc_field_value'] ) 
						|| empty( $mapping['ns_field_key'] ) 
						|| empty( $mapping['ns_field_value'] ) ) {
						break;
					}

					$saved_value = $this->get_mapping_saved_value( $mapping, $customer_data, $order );

					if ( $this->check_mapping_condition( $saved_value, $mapping ) ) {
						$customer_data['ns_customer_fields'][ $mapping['ns_field_key'] ] = array(
							'type'  => trim( $mapping['ns_field_type_value'] ),
							'value' => $mapping['ns_field_value'],
						);
					}
					break;

				case 2: // Always map
					if ( ! empty( $mapping['ns_field_key'] ) && ! empty( $mapping['ns_field_value'] ) ) {
						$customer_data['ns_customer_fields'][ $mapping['ns_field_key'] ] = array(
							'type'  => trim( $mapping['ns_field_type_value'] ),
							'value' => $mapping['ns_field_value'],
						);
					}
					break;

				case 3: // Map from WooCommerce field
					if ( empty( $mapping['wc_field_key'] ) || empty( $mapping['ns_field_key'] ) ) {
						break;
					}

					$saved_value = $this->get_mapping_saved_value( $mapping, $customer_data, $order );
					$prefix      = $mapping['wc_field_value_prefix'] ?? '';

					if ( ! empty( $saved_value ) ) {
						$customer_data['ns_customer_fields'][ $mapping['ns_field_key'] ] = array(
							'type'  => trim( $mapping['ns_field_type_value'] ),
							'value' => $prefix . $saved_value,
						);
					}
					break;
			}
		}

		// Enforce the suppression after every rule has run, so ordering can't defeat it.
		foreach ( array_keys( $blocked_on_update ) as $blocked_key ) {
			unset( $customer_data['ns_customer_fields'][ $blocked_key ] );
		}

		return true;
	}
}
