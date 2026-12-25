<?php

defined( 'ABSPATH' ) || exit;

// SOAP mode only — these classes are lazy-autoloaded from inc/NS_Toolkit,
// referenced here by the restored NetSuite address-object builders below.
use NetSuite\Classes\Address;
use NetSuite\Classes\CustomerAddressbook;

/**
 * Address utility: build address arrays from WP user meta or WC_Order
 * (used by both modes), plus NetSuite SOAP address-object builders
 * (SOAP mode only — REST mode builds JSON addresses in class-tmwni-api-client.php).
 */
class TMWNI_Address_Builder {

	/**
	 * Build address array from user meta (registered customers).
	 *
	 * @param string $address_type 'billing' or 'shipping'.
	 * @param int    $customer_id  WP user ID.
	 * @return array
	 */
	public function get_user_address( $address_type, $customer_id ) {
		return array(
			'firstName'   => get_user_meta( $customer_id, $address_type . '_first_name', true ),
			'lastName'    => get_user_meta( $customer_id, $address_type . '_last_name', true ),
			'companyName' => get_user_meta( $customer_id, $address_type . '_company', true ),
			'address1'    => get_user_meta( $customer_id, $address_type . '_address_1', true ),
			'address2'    => get_user_meta( $customer_id, $address_type . '_address_2', true ),
			'city'        => get_user_meta( $customer_id, $address_type . '_city', true ),
			'state'       => get_user_meta( $customer_id, $address_type . '_state', true ),
			'postcode'    => get_user_meta( $customer_id, $address_type . '_postcode', true ),
			'country'     => get_user_meta( $customer_id, $address_type . '_country', true ),
			'phone'       => get_user_meta( $customer_id, $address_type . '_phone', true ),
		);
	}

	/**
	 * Build address array from a WC_Order (guest customers).
	 *
	 * @param string   $address_type 'billing' or 'shipping'.
	 * @param WC_Order $order
	 * @return array
	 */
	public function get_order_address( $address_type, $order ) {
		if ( 'billing' === $address_type ) {
			return array(
				'firstName'   => $order->get_billing_first_name(),
				'lastName'    => $order->get_billing_last_name(),
				'companyName' => $order->get_billing_company(),
				'address1'    => $order->get_billing_address_1(),
				'address2'    => $order->get_billing_address_2(),
				'city'        => $order->get_billing_city(),
				'state'       => $order->get_billing_state(),
				'postcode'    => $order->get_billing_postcode(),
				'country'     => $order->get_billing_country(),
				'phone'       => $order->get_billing_phone(),
			);
		}
		return array(
			'firstName'   => $order->get_shipping_first_name(),
			'lastName'    => $order->get_shipping_last_name(),
			'companyName' => $order->get_shipping_company(),
			'address1'    => $order->get_shipping_address_1(),
			'address2'    => $order->get_shipping_address_2(),
			'city'        => $order->get_shipping_city(),
			'state'       => $order->get_shipping_state(),
			'postcode'    => $order->get_shipping_postcode(),
			'country'     => $order->get_shipping_country(),
			'phone'       => '',
		);
	}

	// --- SOAP mode: legacy NetSuite address-object builders (restored from HEAD) ---

	/**
	 * Convert country code to NetSuite format
	 * 
	 * @param string $country_code WooCommerce country code
	 * @return string NetSuite country code
	 */
	public function convert_country_code( $country_code ) {
		if ( empty( $country_code ) ) {
			return '';
		}

		// Already a NetSuite value: hand it back untouched.
		//
		// The map is keyed by ISO-2, so converting an already-converted value
		// missed and returned '' — which is how every SOAP order came to carry
		// an empty country. Making this idempotent means a second call is
		// harmless, so the bug cannot return by a different route.
		if ( 0 === strpos( (string) $country_code, '_' ) && $this->is_legal_netsuite_country( $country_code ) ) {
			return (string) $country_code;
		}

		$country_map = TMWNI_Settings::NS_NETSUITE_COUNTRY;
		$ns_country  = isset( $country_map[ $country_code ] ) ? $country_map[ $country_code ] : '';

		if ( '' === $ns_country ) {
			return '';
		}

		// Safety net: make sure the mapped value is actually a legal NetSuite Country
		// enum for the WSDL in use. An invalid value (e.g. a name NetSuite renamed in a
		// newer version) would otherwise abort the WHOLE order with a SAXException like
		// "_xxx is not a legal value for ...Country". If it is not legal, drop the
		// country (the order still syncs) and log it so the mapping can be corrected.
		if ( ! $this->is_legal_netsuite_country( $ns_country ) ) {
			self::log_address_change(
				0,
				sprintf( 'Country "%s" mapped to NetSuite value "%s" which is not valid for the active NetSuite WSDL. Country was omitted to avoid a sync failure.', $country_code, $ns_country )
			);
			return '';
		}

		return $ns_country;
	}

	/**
	 * Resolve a WooCommerce region into a value NetSuite will accept as state.
	 *
	 * NetSuite validates state against its own subdivision list for the given
	 * country and rejects the whole record when it does not match -- "The country
	 * and state/province are mismatched, the country is GB and the state/province
	 * is bristol. Please enter a state/province short name that matches the
	 * country." That failure blocks customer-add, which in turn blocks the order,
	 * and it comes from NetSuite, so SOAP and REST are refused alike.
	 *
	 * WooCommerce only maintains a state list for some countries (US, CA, AU, IN,
	 * DE, ...). Where it has none -- GB above all -- the region is a free-text box,
	 * so whatever the shopper or an address-lookup plugin typed ("bristol",
	 * "Herts", a town, an empty space) arrives here unvalidated and NetSuite has no
	 * reason to recognise it. Note WooCommerce returns false, not an empty array,
	 * for a country it has no list for.
	 *
	 * So: send the value only when WooCommerce itself validated it against a list.
	 * Otherwise omit it and log -- a missing county is cosmetic, a refused customer
	 * is not.
	 *
	 * @param string $state        WooCommerce state/county value.
	 * @param string $country_code WooCommerce country code (e.g. "GB").
	 * @param int    $object_id    WooCommerce user or order ID, for the log row.
	 * @return string Value for NetSuite's state field, or '' to omit it.
	 */
	public function resolve_state_for_netsuite( $state, $country_code, $object_id = 0 ) {
		$state = trim( (string) $state );

		if ( '' === $state || '' === (string) $country_code ) {
			return '';
		}

		// Without WooCommerce loaded there is nothing to validate against; leave
		// the value alone rather than silently dropping a correct one.
		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->countries ) {
			return $state;
		}

		$states = WC()->countries->get_states( $country_code );

		if ( ! empty( $states ) && is_array( $states ) ) {
			// Already the code WooCommerce and NetSuite both use.
			if ( isset( $states[ $state ] ) ) {
				return $state;
			}

			// The full name ("California") rather than the code. Checkout stores
			// the code, but a CSV import, a REST call, another plugin or a
			// hand-edited order can all leave the name — or the wrong case — in
			// the field, and NetSuite refuses the whole record on a value it
			// cannot match. Translate it rather than send something it rejects.
			foreach ( $states as $code => $label ) {
				if ( 0 === strcasecmp( (string) $code, $state ) || 0 === strcasecmp( (string) $label, $state ) ) {
					return (string) $code;
				}
			}

			// In a constrained country but not in the list: free text that
			// NetSuite will reject. Drop the field instead of losing the record.
			self::log_address_change(
				$object_id,
				sprintf(
					'State/province "%1$s" was omitted because it is not one of the states WooCommerce lists for country "%2$s", and NetSuite refuses the whole record on a value it cannot match.',
					$state,
					$country_code
				)
			);

			return '';
		}

		self::log_address_change(
			$object_id,
			sprintf(
				'State/county "%s" was omitted because WooCommerce has no state list for country "%s", so the value is free text that NetSuite rejects as mismatched.',
				$state,
				$country_code
			)
		);

		return '';
	}

	/**
	 * Record a field this class dropped on the way to NetSuite.
	 *
	 * These drops are deliberate -- they keep one unmappable field from having the
	 * whole customer refused -- but a value that silently vanishes between
	 * WooCommerce and NetSuite is indistinguishable from a sync that never ran.
	 * This class has no handleLog() of its own (that lives on
	 * CommonIntegrationFunctions), so the earlier method_exists() guard here was
	 * never true and nothing was ever written. Go straight to the DB log the
	 * admin Logs tab reads.
	 *
	 * Status is '1', not '0': the table's status column is a TINYINT the Logs tab
	 * reads as failed/succeeded, and dropping one field does not fail the sync --
	 * it is what lets the sync succeed. Logging it as '0' would mark every GB
	 * customer red and bury the real failures.
	 *
	 * @param int    $object_id WooCommerce user or order ID.
	 * @param string $message   What was dropped and why.
	 * @return void
	 */
	private static function log_address_change( $object_id, $message ) {
		if ( class_exists( 'TMWNI_Settings' ) && method_exists( 'TMWNI_Settings', 'write_log_to_db' ) ) {
			TMWNI_Settings::write_log_to_db( '1', (int) $object_id, 'address', $message );
		}
	}

	/**
	 * Whether a value is a legal NetSuite Country enum for the bundled WSDL.
	 *
	 * Resolved once from the toolkit's Country class constants and cached.
	 *
	 * @param string $value NetSuite country enum value (e.g. "_croatiaHrvatska").
	 * @return bool
	 */
	private function is_legal_netsuite_country( $value ) {
		static $legal = null;

		if ( null === $legal ) {
			$legal = array();
			if ( class_exists( '\\NetSuite\\Classes\\Country' ) ) {
				try {
					$ref = new \ReflectionClass( '\\NetSuite\\Classes\\Country' );
					foreach ( $ref->getConstants() as $const_value ) {
						$legal[ (string) $const_value ] = true;
					}
				} catch ( \Exception $e ) {
					$legal = array();
				}
			}
		}

		// If we could not load the enum (class missing), do not block — assume valid.
		if ( empty( $legal ) ) {
			return true;
		}

		return isset( $legal[ (string) $value ] );
	}

	/**
	 * Whether NetSuite already has a default billing address on this customer.
	 *
	 * @param object|null $existing_addresses Addressbook list from a customer search/get.
	 * @return bool
	 */
	public function has_default_billing_address( $existing_addresses ) {
		if ( empty( $existing_addresses ) || ! is_object( $existing_addresses ) ) {
			return false;
		}

		if ( ! isset( $existing_addresses->addressbook ) || ! is_array( $existing_addresses->addressbook ) ) {
			return false;
		}

		foreach ( $existing_addresses->addressbook as $existing ) {
			if ( ! empty( $existing->defaultBilling ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build NetSuite CustomerAddressbook object
	 *
	 * @param array       $address_data           Address data array.
	 * @param string      $address_type           'billing' or 'shipping'.
	 * @param int         $customer_internal_id   NetSuite customer internal ID.
	 * @param bool|null   $set_default_billing    True to set default billing; null to omit (leave NS default unchanged).
	 * @param int         $woo_object_id          WooCommerce user or order ID, used only to attribute log rows.
	 * @return CustomerAddressbook
	 */
	public function build_netsuite_address( $address_data, $address_type, $customer_internal_id, $set_default_billing = null, $woo_object_id = 0 ) {
		$ns_country = $this->convert_country_code( $address_data['country'] );
		$phone      = isset( $address_data['phone'] ) ? $address_data['phone'] : '';

		$addressbook = new CustomerAddressbook();

		if ( 'shipping' === $address_type ) {
			$addressbook->defaultShipping = true;
		}

		if ( true === $set_default_billing && 'billing' === $address_type ) {
			$addressbook->defaultBilling = true;
		}

		$addressbook->isResidential = ( 'billing' === $address_type );
		$addressbook->label         = 'Customer Address ' . ucfirst( $address_type );

		$addressbook->addressbookAddress = new Address();
		$addr                            = $addressbook->addressbookAddress;

		$addr->addr1      = $address_data['address1'];
		$addr->addr2      = $address_data['address2'];
		$addr->addr3      = '';
		$addr->addrPhone  = ( 'billing' === $address_type ) ? $phone : '';
		$addr->addrText   = $address_data['address1'];
		$addr->city       = $address_data['city'];
		$addr->country    = $ns_country;
		$addr->internalId = $customer_internal_id;
		$addr->override   = false;
		$ns_state         = $this->resolve_state_for_netsuite( $address_data['state'], $address_data['country'], (int) $woo_object_id );
		if ( '' !== $ns_state ) {
			$addr->state = $ns_state;
		}
		$addr->zip = $address_data['postcode'];

		// Handle company name and attention
		if ( ! empty( $address_data['companyName'] ) ) {
			$addr->attention = $address_data['firstName'] . ' ' . $address_data['lastName'];
			$addr->addressee = $address_data['companyName'];
		} else {
			$addr->addressee = $address_data['firstName'] . ' ' . $address_data['lastName'];
			$addr->attention = $address_data['firstName'] . ' ' . $address_data['lastName'];
		}

		return $addressbook;
	}

	/**
	 * Build addressbook list for new customer
	 * 
	 * @param array $addresses Array of address data arrays
	 * @param int $customer_internal_id NetSuite customer internal ID
	 * @return array Array of CustomerAddressbook objects
	 */
	public function build_new_customer_addresses( $addresses, $customer_internal_id ) {
		$address_data = array();

		foreach ( $addresses as $address_type => $address ) {
			if ( ! empty( $address['postcode'] ) ) {
				// New customer: first billing address is default billing; shipping stays normal.
				$set_default_billing = ( 'billing' === $address_type ) ? true : null;
				$addressbook         = $this->build_netsuite_address( $address, $address_type, $customer_internal_id, $set_default_billing );
				$address_data[]      = $addressbook;
			}
		}

		return $address_data;
	}

	/**
	 * Check if address already exists in NetSuite
	 * 
	 * @param object $existing_addresses Existing addressbook list from NetSuite
	 * @param CustomerAddressbook $new_address New address to check
	 * @return bool True if exists, false otherwise
	 */
	public function address_exists( $existing_addresses, $new_address ) {
		if ( empty( $existing_addresses ) || ! is_object( $existing_addresses ) ) {
			return false;
		}

		$new_addr  = $new_address->addressbookAddress;
		$new_addr1 = isset( $new_addr->addr1 ) ? $new_addr->addr1 : '';
		$new_zip   = isset( $new_addr->zip ) ? $new_addr->zip : '';

		if ( isset( $existing_addresses->addressbook ) && is_array( $existing_addresses->addressbook ) ) {
			foreach ( $existing_addresses->addressbook as $existing ) {
				if ( isset( $existing->addressbookAddress ) ) {
					$existing_addr1 = isset( $existing->addressbookAddress->addr1 ) ? $existing->addressbookAddress->addr1 : '';
					$existing_zip   = isset( $existing->addressbookAddress->zip ) ? $existing->addressbookAddress->zip : '';

					if ( $new_addr1 === $existing_addr1 && $new_zip === $existing_zip ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Find existing address in NetSuite by matching criteria
	 * 
	 * @param object $existing_addresses Existing addressbook list from NetSuite
	 * @param array $address_data Address data to match
	 * @param string $address_type 'billing' or 'shipping'
	 * @return object|null Existing address object or null if not found
	 */
	public function find_existing_address( $existing_addresses, $address_data, $address_type ) {
		if ( empty( $existing_addresses ) || ! is_object( $existing_addresses ) ) {
			return null;
		}

		$new_addr1 = isset( $address_data['address1'] ) ? trim( strtolower( $address_data['address1'] ) ) : '';
		$new_zip   = isset( $address_data['postcode'] ) ? trim( strtolower( $address_data['postcode'] ) ) : '';

		if ( empty( $new_addr1 ) || empty( $new_zip ) ) {
			return null;
		}

		if ( isset( $existing_addresses->addressbook ) && is_array( $existing_addresses->addressbook ) ) {
			foreach ( $existing_addresses->addressbook as $existing ) {
				if ( isset( $existing->addressbookAddress ) ) {
					$existing_addr1 = isset( $existing->addressbookAddress->addr1 ) 
						? trim( strtolower( $existing->addressbookAddress->addr1 ) ) 
						: '';
					$existing_zip   = isset( $existing->addressbookAddress->zip ) 
						? trim( strtolower( $existing->addressbookAddress->zip ) ) 
						: '';

					// Match by address1 and zip
					if ( $new_addr1 === $existing_addr1 && $new_zip === $existing_zip ) {
						return $existing;
					}
				}
			}
		}

		return null;
	}

	/**
	 * Build addressbook list for customer (unified for registered and guest)
	 * 
	 * @param array $addresses Array of address data arrays keyed by address type
	 * @param int $customer_internal_id NetSuite customer internal ID
	 * @param object|null $existing_addresses Existing addresses from NetSuite
	 * @param bool $update_instead_of_new Whether to update existing addresses instead of creating new ones
	 * @param int $customer_id Customer ID (for filters)
	 * @return CustomerAddressbookList
	 */
	public function build_addressbook_list_unified( $addresses, $customer_internal_id, $existing_addresses = null, $update_instead_of_new = false, $customer_id = 0 ) {
		$address_data = array();

		// New NetSuite customer (no internal ID yet).
		if ( empty( $customer_internal_id ) ) {
			$address_data = $this->build_new_customer_addresses( $addresses, $customer_internal_id );
		} else {
			$has_default_billing = $this->has_default_billing_address( $existing_addresses );

			foreach ( $addresses as $address_type => $address ) {
				if ( empty( $address['postcode'] ) ) {
					continue;
				}

				// Updates: never send defaultBilling (keeps the current NS default).
				// Add-new-address: set default billing only when NS has none yet.
				$set_default_billing = null;
				if ( ! $update_instead_of_new && 'billing' === $address_type && ! $has_default_billing ) {
					$set_default_billing = true;
				}

				$ns_address = $this->build_netsuite_address(
					$address,
					$address_type,
					$customer_internal_id,
					$set_default_billing,
					(int) $customer_id
				);

				if ( $update_instead_of_new ) {
					$address_data[] = $ns_address;
				} elseif ( ! $this->address_exists( $existing_addresses, $ns_address ) ) {
					$address_data[] = $ns_address;
				}
			}
		}

		$address_data = apply_filters( 'tm_netsuite_customer_address_data', $address_data, $customer_id );

		$addressbook_list              = new \NetSuite\Classes\CustomerAddressbookList();
		$addressbook_list->addressbook = $address_data;
		if ($update_instead_of_new) {
			$addressbook_list->replaceAll = true;
		} else {
			$addressbook_list->replaceAll = false;
		}
		return $addressbook_list;
	}

}
