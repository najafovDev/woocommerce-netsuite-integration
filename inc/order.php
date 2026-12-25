<?php

defined( 'ABSPATH' ) || exit;


/**
 * This class handles all API operations related to creating sales order on Netsuite
 * API Ref : http://tellsaqib.github.io/NSPHP-Doc/index.html
 *
 * Author : Manish Gautam
 */
use NetSuite\NetSuiteService;
use NetSuite\Classes\SearchStringField;
use NetSuite\Classes\ItemSearchBasic;
use NetSuite\Classes\SearchRequest;
use NetSuite\Classes\SalesOrder;
use NetSuite\Classes\RecordRef;
use NetSuite\Classes\Address;
use NetSuite\Classes\SalesOrderItemList;
use NetSuite\Classes\SalesOrderItem;
use NetSuite\Classes\UpdateRequest;
use NetSuite\Classes\AddRequest;
use NetSuite\Classes\GetRequest;
use NetSuite\Classes\PromotionsList;
use NetSuite\Classes\Promotions;
use NetSuite\Classes\PromotionCodeUseType;
use NetSuite\Classes\PromotionCode;
use NetSuite\Classes\PromotionCodeSearchBasic;
use NetSuite\Classes\DeleteRequest;
use NetSuite\Classes\CustomFieldList;
use NetSuite\Classes\StringCustomFieldRef;
use NetSuite\Classes\SelectCustomFieldRef;
use NetSuite\Classes\ListOrRecordRef;
use NetSuite\Classes\MultiSelectCustomFieldRef;
use NetSuite\Classes\BooleanCustomFieldRef;
use NetSuite\Classes\DoubleCustomFieldRef;
use NetSuite\Classes\SearchCustomFieldList;
use NetSuite\Classes\SearchCustomField;
use NetSuite\Classes\SearchStringCustomField;
use NetSuite\Classes\CashSale;
use NetSuite\Classes\CashSaleItemList;
use NetSuite\Classes\CashSaleItem;
use NetSuite\Classes\InitializeRecord;
use NetSuite\Classes\InitializeRef;
use NetSuite\Classes\Invoice;
use NetSuite\Classes\InitializeRequest;
use NetSuite\Classes\InvoiceItemList;
use NetSuite\Classes\InvoiceItem;
use NetSuite\Classes\CustomerDeposit;
use NetSuite\Classes\SearchBooleanField;
use NetSuite\Classes\ReturnAuthorization;


class OrderClient extends CommonIntegrationFunctions {

	public $netsuiteService;
	public $object_id;
	public $custFields = array();
	public $user_id    = 0;
	public $order_id   = 0;

	/**
	 * Per-order SKU → NetSuite internalId cache (avoids duplicate SOAP lookups).
	 *
	 * @var array<string, int>
	 */
	private $order_item_lookup_cache = array();

	public function __construct() {
		//set netsuite API client object
		if ( class_exists( 'SOAPClient', false ) && TMWNI_Settings::areCredentialsDefined() ) {
			$this->netsuiteService = new NetSuiteService();
		}
	}

	/**
	 * Deterministic externalId for addOrder idempotency (wc_so_{id} / wc_cs_{id}).
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return string
	 */
	protected function buildOrderExternalId( $order_id ) {
		global $TMWNI_OPTIONS;
		$record_type = ( isset( $TMWNI_OPTIONS['ns_order_record_type'] ) && 'cashsale' === $TMWNI_OPTIONS['ns_order_record_type'] )
			? 'cs'
			: 'so';
		return apply_filters( 'tm_ns_order_external_id', 'wc_' . $record_type . '_' . (int) $order_id, $order_id );
	}

	/**
	 * On DUP_RCRD, fetch existing NetSuite record by externalId and return its internalId.
	 *
	 * @param object $addResponse NetSuite add() response.
	 * @param int    $order_id    WooCommerce order ID.
	 * @return int|string NetSuite internal ID or 0.
	 */
	protected function recoverInternalIdOnDuplicate( $addResponse, $order_id ) {
		global $TMWNI_OPTIONS;

		$status = $addResponse->writeResponse->status ?? null;
		if ( null === $status ) {
			return 0;
		}

		$details = $status->statusDetail ?? array();
		if ( ! is_array( $details ) ) {
			$details = array( $details );
		}

		$is_duplicate = false;
		foreach ( $details as $detail ) {
			$code = isset( $detail->code ) ? (string) $detail->code : '';
			if ( 'DUP_RCRD' === $code || 'DUP_REF_RCRD' === $code ) {
				$is_duplicate = true;
				break;
			}
		}
		if ( ! $is_duplicate ) {
			return 0;
		}

		return $this->fetchInternalIdByExternalId( $order_id );
	}

	/**
	 * Look up an order's NetSuite internal ID using its deterministic externalId.
	 *
	 * Used both for DUP_RCRD recovery and for recovering after a SOAP transport
	 * timeout (e.g. "Error Fetching http headers"), where NetSuite created the
	 * order but the HTTP response never made it back to us.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return int|string NetSuite internal ID, or 0 if not found.
	 */
	protected function fetchInternalIdByExternalId( $order_id ) {
		global $TMWNI_OPTIONS;

		$record_type = ( isset( $TMWNI_OPTIONS['ns_order_record_type'] ) && 'cashsale' === $TMWNI_OPTIONS['ns_order_record_type'] )
			? 'cashSale'
			: 'salesOrder';

		try {
			$request                      = new GetRequest();
			$request->baseRef             = new RecordRef();
			$request->baseRef->externalId = $this->buildOrderExternalId( $order_id );
			$request->baseRef->type       = $record_type;

			$response = $this->netsuiteService->get( $request );
			if ( ! empty( $response->readResponse->status->isSuccess )
				&& ! empty( $response->readResponse->record->internalId ) ) {
				return $response->readResponse->record->internalId;
			}
		} catch ( \Exception $e ) {
			$this->handleLog( 0, $order_id, 'order-add', 'externalId recovery lookup failed: ' . $e->getMessage() );
		}

		return 0;
	}

	/**
	 * Clear per-order item lookup cache (call once per order before line-item resolution).
	 */
	public function reset_order_item_lookup_cache() {
		$this->order_item_lookup_cache = array();
	}

	/**
	 * Resolve NetSuite item internal IDs for many order lines (batch SuiteQL + deduped SOAP fallback).
	 *
	 * @param array<int, array{sku:string, product_id:int, variation_id:int}> $lookups Lines missing ns_product_id meta.
	 */
	public function prefetch_order_items( array $lookups ) {
		if ( empty( $lookups ) || ! $this->netsuiteService ) {
			return;
		}

		$pending = array();
		foreach ( $lookups as $lookup ) {
			$sku = isset( $lookup['sku'] ) ? trim( (string) $lookup['sku'] ) : '';
			if ( '' === $sku ) {
				continue;
			}

			$sku       = apply_filters( 'tm_netsuite_order_item_search_sku', $sku, (int) ( $lookup['product_id'] ?? 0 ), (int) ( $lookup['variation_id'] ?? 0 ) );
			$cache_key = strtolower( $sku );
			if ( isset( $this->order_item_lookup_cache[ $cache_key ] ) ) {
				continue;
			}

			$persisted_id = $this->get_persistent_item_internal_id(
				$cache_key,
				(int) ( $lookup['product_id'] ?? 0 ),
				(int) ( $lookup['variation_id'] ?? 0 )
			);
			if ( $persisted_id > 0 ) {
				$this->order_item_lookup_cache[ $cache_key ] = $persisted_id;
				continue;
			}

			if ( ! isset( $pending[ $cache_key ] ) ) {
				$pending[ $cache_key ] = array(
					'sku'           => $sku,
					'product_id'    => (int) ( $lookup['product_id'] ?? 0 ),
					'variation_id'  => (int) ( $lookup['variation_id'] ?? 0 ),
				);
			}
		}

		if ( empty( $pending ) ) {
			return;
		}

		$batch_results = $this->batch_search_items_by_sku( array_column( $pending, 'sku' ) );

		foreach ( $pending as $cache_key => $lookup ) {
			$result      = $batch_results[ $cache_key ] ?? array();
			$internal_id = (int) ( $result['internalId'] ?? 0 );
			$location_id = (string) ( $result['locationId'] ?? '' );

			if ( $internal_id <= 0 && $this->requires_per_item_soap_item_search() ) {
				$internal_id = $this->searchItem( $lookup['sku'], $lookup['product_id'], $lookup['variation_id'] );
				continue;
			}

			if ( $internal_id > 0 ) {
				$this->persist_order_item_search_meta( $lookup['product_id'], $lookup['variation_id'], $internal_id, $location_id );
			}

			$this->order_item_lookup_cache[ $cache_key ] = max( 0, $internal_id );
		}
	}

	/**
	 * Search item using woocommerce product SKU (cached per order).
	 * ref: samples provided in Netsuite API toolkit
	 */
	public function searchItem( $item_sku, $product_id = 0, $variation_id = 0 ) {
		$item_sku  = apply_filters( 'tm_netsuite_order_item_search_sku', $item_sku, $product_id, $variation_id );
		$cache_key = strtolower( trim( (string) $item_sku ) );

		if ( '' === $cache_key ) {
			return 0;
		}

		if ( isset( $this->order_item_lookup_cache[ $cache_key ] ) ) {
			return (int) $this->order_item_lookup_cache[ $cache_key ];
		}

		$cached_id = $this->get_persistent_item_internal_id( $cache_key, $product_id, $variation_id );
		if ( $cached_id > 0 ) {
			$this->order_item_lookup_cache[ $cache_key ] = $cached_id;
			return $cached_id;
		}

		$internal_id                                 = $this->search_item_via_soap( $item_sku, $product_id, $variation_id );
		$this->order_item_lookup_cache[ $cache_key ] = (int) $internal_id;
		if ( $internal_id > 0 ) {
			$this->set_persistent_item_internal_id( $cache_key, (int) $internal_id, $product_id, $variation_id );
		}

		return (int) $internal_id;
	}

	/**
	 * Resolve NetSuite item internalId from product meta, then the SKU cache.
	 *
	 * Product meta is consulted FIRST whenever the caller knows which product it
	 * is asking about. The order used to be the other way round, which made the
	 * cache authoritative for a full week: a merchant who cleared the NetSuite ID
	 * on a single product — the usual move after an item is inactivated in
	 * NetSuite and re-created under the same SKU — kept getting the old internal
	 * ID on every order, with nothing in WooCommerce still showing that ID. Only
	 * "Remove NetSuite IDs" appeared to work, because it clears these cache
	 * entries explicitly, and sites with Redis or Memcached were affected for the
	 * full week rather than the length of one request.
	 *
	 * Meta is the record of the link, so meta decides. The SKU-keyed cache is
	 * still used when no product is in hand (the coupon/SKU batch path), and is
	 * still written on a hit so repeat lookups inside one order stay cheap.
	 *
	 * @since 2.6.2 Meta now takes precedence over the cached SKU entry.
	 *
	 * @param string $cache_key    Lowercase SKU key.
	 * @param int    $product_id   Woo product ID.
	 * @param int    $variation_id Woo variation ID.
	 * @return int NetSuite internalId or 0.
	 */
	protected function get_persistent_item_internal_id( $cache_key, $product_id = 0, $variation_id = 0 ) {
		$group   = 'tmwni';
		$post_id = $variation_id > 0 ? $variation_id : $product_id;

		if ( $post_id > 0 ) {
			$meta_id = (int) get_post_meta( $post_id, TMWNI_Settings::$ns_product_id, true );
			if ( $meta_id <= 0 ) {
				// Read-only fallback for products linked by older versions, which
				// stored the ID under this legacy key. Nothing writes it any more;
				// it exists so those products still resolve without a NetSuite
				// search, and the next sync stores the canonical key.
				$meta_id = (int) get_post_meta( $post_id, '_ns_item_internal_id', true );
			}
			if ( $meta_id > 0 ) {
				wp_cache_set( 'ns_item_' . $cache_key, $meta_id, $group, WEEK_IN_SECONDS );
				return $meta_id;
			}

			// The product is known and carries no link, so the SKU cache cannot
			// speak for it: a stale entry here is exactly the bug above. Drop it
			// so the batch path does not serve it to another caller either.
			wp_cache_delete( 'ns_item_' . $cache_key, $group );

			return 0;
		}

		$found  = false;
		$cached = wp_cache_get( 'ns_item_' . $cache_key, $group, false, $found );
		if ( $found && (int) $cached > 0 ) {
			return (int) $cached;
		}

		return 0;
	}

	/**
	 * Store SKU → internalId in object cache (and meta is saved by persist_order_item_search_meta).
	 *
	 * @param string $cache_key    Lowercase SKU key.
	 * @param int    $internal_id  NetSuite internalId.
	 * @param int    $product_id   Woo product ID.
	 * @param int    $variation_id Woo variation ID.
	 * @return void
	 */
	protected function set_persistent_item_internal_id( $cache_key, $internal_id, $product_id = 0, $variation_id = 0 ) {
		wp_cache_set( 'ns_item_' . $cache_key, (int) $internal_id, 'tmwni', WEEK_IN_SECONDS );

		$post_id = $variation_id > 0 ? $variation_id : $product_id;
		if ( $post_id > 0 && $internal_id > 0 ) {
			// This used to write only the internal `_ns_item_internal_id` key, which nothing outside
			// this file reads — so an item first resolved here was invisible to the
			// REST order payload, refunds and product sync, and each had to search
			// NetSuite by SKU again. Store the canonical key that every consumer
			// actually reads.
			update_post_meta( $post_id, TMWNI_Settings::$ns_product_id, (int) $internal_id );
		}
	}

	/**
	 * Batch SKU lookup: SuiteQL IN (...) when possible, else one SOAP search per unique SKU.
	 *
	 * @param string[] $skus Coupon/SKU codes.
	 * @return array<string, array{internalId:int, locationId:string}> Lowercase SKU keys.
	 */
	protected function batch_search_items_by_sku( array $skus ) {
		$skus = array_values(
			array_unique(
				array_filter(
					array_map(
						static function ( $sku ) {
							return trim( (string) $sku );
						},
						$skus
					)
				)
			)
		);

		if ( empty( $skus ) ) {
			return array();
		}

		if ( $this->can_batch_search_items_via_suiteql() ) {
			$suiteql_map = $this->batch_search_items_via_suiteql( $skus );
			if ( ! empty( $suiteql_map ) ) {
				return $suiteql_map;
			}
		}

		$map = array();
		foreach ( $skus as $sku ) {
			$cache_key = strtolower( $sku );
			if ( isset( $map[ $cache_key ] ) ) {
				continue;
			}

			$internal_id                                 = $this->search_item_via_soap( $sku, 0, 0 );
			$map[ $cache_key ]                           = array(
				'internalId'  => (int) $internal_id,
				'locationId'  => '',
			);
			$this->order_item_lookup_cache[ $cache_key ] = (int) $internal_id;
		}

		return $map;
	}

	/**
	 * Batch-resolve NetSuite item IDs for many SKUs using SuiteQL.
	 *
	 * @param string[] $skus SKU list.
	 * @return array<string, array{internalId:int, locationId:string}>
	 */
	protected function batch_search_items_via_suiteql( array $skus ) {
		require_once TMWNI_DIR . 'inc/NS_Restlet/netsuiteRestAPI.php';

		if ( ! TMWNI_Settings::areCredentialsDefined() ) {
			return array();
		}

		$column = $this->get_order_item_suiteql_sku_column();
		if ( '' === $column ) {
			return array();
		}

		$map    = array();
		$client = new NetsuiteRESTAPI();

		foreach ( array_chunk( $skus, 100 ) as $chunk ) {
			$quoted = array();
			foreach ( $chunk as $sku ) {
				$quoted[] = "'" . str_replace( "'", "''", $sku ) . "'";
			}

			$query = array(
				'q' => "SELECT item.id, item.{$column}, item.location
					FROM item
					WHERE item.{$column} IN (" . implode( ', ', $quoted ) . ")
					  AND (item.matrixtype != 'CHILD' OR item.matrixtype IS NULL)
					  AND item.isinactive = 'F'",
			);

			$response = $client->nsRESTRequest( 'post', '/suiteql', true, $query );
			if ( empty( $response['items'] ) || ! is_array( $response['items'] ) || ! empty( $response['o:errorDetails'] ) ) {
				continue;
			}

			foreach ( $response['items'] as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}

				$sku_value = $row[ $column ] ?? $row[ strtolower( $column ) ] ?? '';
				$sku_key   = strtolower( trim( (string) $sku_value ) );
				if ( '' === $sku_key ) {
					continue;
				}

				$map[ $sku_key ] = array(
					'internalId'  => (int) ( $row['id'] ?? 0 ),
					'locationId'  => isset( $row['location'] ) ? (string) $row['location'] : '',
				);
			}
		}

		return $map;
	}

	/**
	 * Whether order line items can use SuiteQL batch SKU lookup.
	 *
	 * @return bool
	 */
	protected function can_batch_search_items_via_suiteql() {
		return ! $this->requires_per_item_soap_item_search();
	}

	/**
	 * Custom-field SKU mapping requires SOAP search per item.
	 *
	 * @return bool
	 */
	protected function requires_per_item_soap_item_search() {
		global $TMWNI_OPTIONS;

		return isset( $TMWNI_OPTIONS['sku_mapping_field'] ) && 'customFieldList' === $TMWNI_OPTIONS['sku_mapping_field'];
	}

	/**
	 * SuiteQL column used to match Woo SKUs to NetSuite items.
	 *
	 * @return string
	 */
	protected function get_order_item_suiteql_sku_column() {
		global $TMWNI_OPTIONS;

		if ( empty( $TMWNI_OPTIONS['sku_mapping_field'] ) || 'customFieldList' === $TMWNI_OPTIONS['sku_mapping_field'] ) {
			return 'itemid';
		}

		$column = strtolower( trim( (string) $TMWNI_OPTIONS['sku_mapping_field'] ) );
		$column = preg_replace( '/^c\./i', '', $column );
		$column = preg_replace( '/[^a-z0-9_]/i', '', $column );

		return '' !== $column ? $column : 'itemid';
	}

	/**
	 * Save NetSuite item internal ID (and optional location) on the line product/variation.
	 *
	 * @param int    $product_id    Woo product ID.
	 * @param int    $variation_id  Woo variation ID.
	 * @param int    $internal_id   NetSuite item internalId.
	 * @param string $location_id   NetSuite location internalId.
	 */
	protected function persist_order_item_search_meta( $product_id, $variation_id, $internal_id, $location_id = '' ) {
		$internal_id = (int) $internal_id;
		if ( $internal_id <= 0 ) {
			return;
		}

		if ( ! empty( $variation_id ) ) {
			update_post_meta( $variation_id, TMWNI_Settings::$ns_product_id, $internal_id );
			if ( '' !== $location_id && null !== $location_id ) {
				update_post_meta( $variation_id, 'ns_item_location_id', $location_id );
			}
		} elseif ( ! empty( $product_id ) ) {
			update_post_meta( $product_id, TMWNI_Settings::$ns_product_id, $internal_id );
			if ( '' !== $location_id && null !== $location_id ) {
				update_post_meta( $product_id, 'ns_item_location_id', $location_id );
			}
		}
	}

	/**
	 * Single-item SOAP search (used by searchItem and SOAP batch fallback).
	 *
	 * @param string $item_sku       SKU.
	 * @param int    $product_id     Woo product ID.
	 * @param int    $variation_id   Woo variation ID.
	 * @return int NetSuite internalId or 0.
	 */
	protected function search_item_via_soap( $item_sku, $product_id = 0, $variation_id = 0 ) {
		if ( ! $this->netsuiteService ) {
			return 0;
		}

		$this->netsuiteService->setSearchPreferences( false, 20 );

		global $TMWNI_OPTIONS;

		$search_field              = new SearchStringField();
		$search_field->operator    = 'is';
		$search_field->searchValue = $item_sku;
		$search                    = new ItemSearchBasic();

		if ( ! isset( $TMWNI_OPTIONS['sku_mapping_field'] ) || empty( $TMWNI_OPTIONS['sku_mapping_field'] ) ) {
			$search->itemId = $search_field;
		} elseif ( 'customFieldList' === $TMWNI_OPTIONS['sku_mapping_field'] ) {
			$search->{$TMWNI_OPTIONS['sku_mapping_field']} = $this->customSearchField( $TMWNI_OPTIONS['sku_mapping_custom_field'], $item_sku );
		} else {
			$search->{$TMWNI_OPTIONS['sku_mapping_field']} = $search_field;
		}

		$inactive              = new SearchBooleanField();
		$inactive->searchValue = false;
		$search->isInactive    = $inactive;

		$search = apply_filters( 'tm_ns_order_search_item', $search, $item_sku, $product_id );

		$request               = new SearchRequest();
		$request->searchRecord = $search;
		$item_internal_id      = 0;

		if ( ! empty( $variation_id ) ) {
			$object_id = $variation_id;
			$object    = 'order product_variation search';
		} else {
			$object_id = $product_id;
			$object    = 'order product search';
		}

		try {
			$search_response = $this->netsuiteService->search( $request );
			if ( ! $search_response->searchResult->status->isSuccess ) {
				$error_msg  = "'" . ucfirst( $object ) . " Search' operation failed for WooCommerce " . $object . ', ID = ' . $object_id . '. ';
				$error_msg .= 'Search Keyword:' . $item_sku . '. ';
				if ( isset( $search_response->searchResult->status->statusDetail[0]->message ) ) {
					$error_msg .= 'Error Message : ' . $search_response->searchResult->status->statusDetail[0]->message;
				}
				$this->handleLog( 0, $object_id, $object, $error_msg );
			} elseif ( 1 == $search_response->searchResult->status->isSuccess ) {
				apply_filters( 'tm_ns_after_search_item', $search_response, $item_sku, $product_id );
				$item_internal_id = $search_response->searchResult->recordList->record[0]->internalId;
				$item_location_id = isset( $search_response->searchResult->recordList->record[0]->location->internalId )
					? $search_response->searchResult->recordList->record[0]->location->internalId
					: '';

				$this->persist_order_item_search_meta( $product_id, $variation_id, $item_internal_id, $item_location_id );
				$this->handleLog( 1, $object_id, $object );
			}

			return (int) $item_internal_id;
		} catch ( \Exception $e ) {
			$error_msg = "SOAP API Error occured on '" . ucfirst( $object ) . " Search' operation failed for WooCommerce " . $object . ', ID = ' . $object_id . '. ';
			if ( ! empty( $variation_id ) ) {
				$error_msg .= 'Product ID: ' . $product_id . '. ';
			}
			$error_msg .= 'SKU: ' . $item_sku . '. ';
			$error_msg .= 'Error Message: ' . $e->getMessage();
			$this->handleLog( 0, $object_id, $object, $error_msg );

			return 0;
		}
	}

	public function OrderNSRequest( $order_data, $customer_internal_id, $order_internal_id = 0 ) {
			
		global $TMWNI_OPTIONS;

		$order = $order_data['order'];
		if (isset($TMWNI_OPTIONS['ns_order_record_type']) && 'cashsale' == $TMWNI_OPTIONS['ns_order_record_type']) {
			$so           = new CashSale();
			$so->itemList = new CashSaleItemList();
			$record_type  =  'cash_sale';
		} else {
			$so           = new SalesOrder();
			$so->itemList = new SalesOrderItemList();
			$record_type  = 'salesord.nl';
		}

		$so->entity             = new RecordRef();
		$so->entity->internalId = $customer_internal_id;

		// First add only: NetSuite enforces uniqueness via externalId (retry → DUP_RCRD, not a second SO).
		if ( 0 == $order_internal_id ) {
			$so->externalId = $this->buildOrderExternalId( $order_data['order_id'] );
		}

		$this->salesOrderConditionalMapping($order_data, $order, $order_internal_id);

		$this->createRequest($so, $order_data);

		$so->billingAddress  = $this->getBillingAddress($order_data, $so);
		$so->shippingAddress = $this->getShippingAddress($order_data, $so);

		$items = $this->_setOrderItems(
			$order_data['items'],
			$order_data['total_shipping'],
			$order_data['total_tax'] ?? 0
		);

		$so->itemList->item = $items;
		/** 
			* Order item object hook.
	
			* @since 1.0.0

			**/         
		$so->itemList->item = apply_filters(
			'tm_ns_order_item',
			$items,
			$order_data['items'],
			$order_data['total_shipping'],
			$order_data['order_id']
		);

		if (isset($TMWNI_OPTIONS['ns_coupon_netsuite_sync']) && !empty($TMWNI_OPTIONS['ns_coupon_netsuite_sync'])) {

			$promoCodes = array();

			$order = new WC_Order($order_data['order_id']);

			$applied_coupons = $order->get_coupon_codes();

			$coupon_sync_status = true;
			/** 
				* Coupon sync status hook.
	
				* @since 1.4.8

				**/
			$coupon_sync_status = apply_filters('tm_ns_add_netsuite_coupon', $order_data, $customer_internal_id);

			if (!empty($applied_coupons) && true == $coupon_sync_status) {
				foreach ( $applied_coupons as $key => $value) {
					if (isset($TMWNI_OPTIONS['ns_promo_discount_id']) && !empty($TMWNI_OPTIONS['ns_promo_discount_id']) ) {
						$promo_internal_id = $this->_addNSpromo($value, $TMWNI_OPTIONS['ns_promo_discount_id']);
					} else {
						$promo_internal_id = $this->_addNSpromo($value);
					}
					if ( ! empty( $promo_internal_id ) ) {
						$promoCodes[] = $promo_internal_id;
					}
				}
			}

			if ( isset($promoCodes) && !empty($promoCodes) ) {

				$so->canHaveStackable = 1;

				$promoListObj             = new PromotionsList();
				$promoListObj->promotions = array();
				foreach ($promoCodes as $codeKey => $codeValue) {
					$internal_id = (int) $codeValue;
					if ( $internal_id <= 0 ) {
						continue;
					}

					$recRef                                        = new RecordRef();
					$recRef->internalId                            = $internal_id;
					$promoListObj->promotions[$codeKey]            = new Promotions();
					$promoListObj->promotions[$codeKey]->promoCode = $recRef;
				}

				if ( ! empty( $promoListObj->promotions ) ) {
					$so->promotionsList = $promoListObj;
				}

			}
		}

		// Custom properties for logging (suppress PHP 8.2+ deprecation warning)
		@$so->logId       = $order_data['order_id'];
		@$so->requestType = 'order';

		tm_ns_update_post_meta($order_data['order_id'], TMWNI_Settings::$ns_external_order_id, $order_data['order_id']);
		tm_ns_update_post_meta($order_data['order_id'], $TMWNI_OPTIONS['ns_order_record_type'], $record_type);

		return $so;
	}
	/**
	 * Adding sales order to Netsuite
	 */
	public function addOrder( $order_data, $customer_internal_id ) {

		global $TMWNI_OPTIONS;

		$this->object_id = isset( $order_data['order_id'] ) ? (int) $order_data['order_id'] : 0;
		$order           = isset( $order_data['order'] ) ? $order_data['order'] : null;
		if ( ! $order && $this->object_id && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( $this->object_id );
		}

		
		$order_sync_status = true;

		/** 
			*Before order add hook.
		
			* @since 1.0.0
 
			**/
			do_action('before_add_netsuite_order', $order_data, $customer_internal_id);


		/** 
			*Order add status hook.
		
			* @since 1.0.0
 
			**/
			$order_sync_status = apply_filters('tm_netsuite_order_sync_status', $order_sync_status, $order_data);
		if (false != $order_sync_status) {
			$this->netsuiteService->logRequests();

			$so = $this->OrderNSRequest($order_data, $customer_internal_id);

			/** 
				*Order add request data hook.
	
				* @since 1.0.0

				**/
			$so = apply_filters('tm_add_request_order_data', $so, $order_data['order_id']);     

			$request         = new AddRequest();
			$request->record = $so;

			try {
				$addResponse = $this->netsuiteService->add($request);

				if ( empty( $addResponse->writeResponse->status->isSuccess ) ) {
					$recovered_internal_id = $this->recoverInternalIdOnDuplicate( $addResponse, $order_data['order_id'] );
					if ( ! empty( $recovered_internal_id ) ) {
						tm_ns_update_post_meta( $order_data['order_id'], TMWNI_Settings::$ns_order_id, $recovered_internal_id );
						if ( isset( $TMWNI_OPTIONS['ns_order_record_type'] ) && 'cashsale' === $TMWNI_OPTIONS['ns_order_record_type'] ) {
							tm_ns_update_post_meta( $order_data['order_id'], TMWNI_Settings::$ns_cash_sale_id, $recovered_internal_id );
						}
						tm_ns_update_post_meta( $order_data['order_id'], TMWNI_Settings::$ns_customer_id, $customer_internal_id );
						$this->handleLog( 1, $this->object_id, 'order-add', 'Recovered existing NetSuite internalId via externalId after DUP_RCRD.' );
						$this->netsuiteAutoSyncOrderStatus( 1, $this->object_id, 'order Add', '', 'Success', $recovered_internal_id );
						return $recovered_internal_id;
					}
				}

				if (1 == $addResponse->writeResponse->status->isSuccess) {
					$order_internal_id = $addResponse->writeResponse->baseRef->internalId;

					// Persist NS order id immediately so a retry cannot create a duplicate SalesOrder.
					tm_ns_update_post_meta( $order_data['order_id'], TMWNI_Settings::$ns_order_id, $order_internal_id );
					if ( isset( $TMWNI_OPTIONS['ns_order_record_type'] ) && 'cashsale' === $TMWNI_OPTIONS['ns_order_record_type'] ) {
						tm_ns_update_post_meta( $order_data['order_id'], TMWNI_Settings::$ns_cash_sale_id, $order_internal_id );
					}

					tm_ns_update_post_meta($order_data['order_id'], TMWNI_Settings::$ns_customer_id, $customer_internal_id);

					//Customer Deposit code
					if ('salesorder' == $TMWNI_OPTIONS['ns_order_record_type'] && isset($TMWNI_OPTIONS['enableCustomerDeposit']) && !empty($TMWNI_OPTIONS['enableCustomerDeposit'])) {
						$this->createCustomerDeposite($order_data, $customer_internal_id, $order_internal_id, $so);
					}

					if ('salesorder' == $TMWNI_OPTIONS['ns_order_record_type'] && isset($TMWNI_OPTIONS['ns_auto_invoice_sync']) && !empty($TMWNI_OPTIONS['ns_auto_invoice_sync'])) {
						$order = wc_get_order($order_data['order_id']);
						if ( $order->has_status($TMWNI_OPTIONS['ns_auto_invoice_status']) ) {
							$this->createSOInvoice($order_data['order_id'], $customer_internal_id, $order_internal_id);
						}           
					}
					/** 
						*After Add order data response hook.
		
						* @since 1.0.0
 
						**/
					do_action('tm_netsuite_after_order_add', $order_data, $customer_internal_id, $order_internal_id);
				} elseif (isset($TMWNI_OPTIONS['ns_order_send_email_to_admin_enable']) && TMWNI_Settings::is_enabled($TMWNI_OPTIONS['ns_order_send_email_to_admin_enable']) && !empty($TMWNI_OPTIONS['ns_order_admin_email'])) {

					$this->sendEmailIfOrderFailed($addResponse, $order_data, $order_data['order_id'], $order_data['items']);
				}

				// The Customer Deposit / Invoice helpers above overwrite $this->object_id
				// (e.g. createCustomerDeposite sets it to 'CustomerDeposite'). Restore the
				// real WooCommerce order id so the order-add status row is keyed correctly
				// and not collapsed into a bogus woo_object_id = 0 dashboard entry.
				$this->object_id = isset( $order_data['order_id'] ) ? (int) $order_data['order_id'] : 0;

				return $this->handleAPIAddResponse($addResponse, 'order-add');
			} catch (SoapFault $e) {
				$object = 'order-add';

				// A SOAP transport error such as "Error Fetching http headers" usually
				// means NetSuite ALREADY created the order but the HTTP response timed
				// out before reaching us, so the internal ID was never saved. Recover it
				// via the deterministic externalId; this both saves the ID and prevents a
				// duplicate order on the next retry.
				$recovered_internal_id = $this->fetchInternalIdByExternalId( $order_data['order_id'] );
				if ( ! empty( $recovered_internal_id ) ) {
					tm_ns_update_post_meta( $order_data['order_id'], TMWNI_Settings::$ns_order_id, $recovered_internal_id );
					if ( isset( $TMWNI_OPTIONS['ns_order_record_type'] ) && 'cashsale' === $TMWNI_OPTIONS['ns_order_record_type'] ) {
						tm_ns_update_post_meta( $order_data['order_id'], TMWNI_Settings::$ns_cash_sale_id, $recovered_internal_id );
					}
					tm_ns_update_post_meta( $order_data['order_id'], TMWNI_Settings::$ns_customer_id, $customer_internal_id );
					$this->handleLog( 1, $this->object_id, $object, 'Recovered NetSuite internalId via externalId after SOAP timeout (' . $e->getMessage() . ').' );
					$this->netsuiteAutoSyncOrderStatus( 1, $this->object_id, 'order Add', '', 'Success', $recovered_internal_id );
					return $recovered_internal_id;
				}

				$error_msg  = "SOAP API Error occured on '" . ucfirst($object) . " Add' operation failed for WooCommerce " . $object . ', ID = ' . $this->object_id . '. ';
				$error_msg .= 'Error Message: ' . $e->getMessage();

				$this->sendEmailIfOrderFailed( null, $order_data, $order_data['order_id'], $order_data['items'] );

				$this->handleLog(0, $this->object_id, $object, $error_msg);

				return 0;
			}
		}   
	}

	/**
	 * Update Order
	 *
	*/ 
	public function updateOrder( $order_data, $customer_internal_id, $order_internal_id ) {
		global $TMWNI_OPTIONS;

		$this->object_id = isset( $order_data['order_id'] ) ? (int) $order_data['order_id'] : 0;
		$order           = isset( $order_data['order'] ) ? $order_data['order'] : null;
		if ( ! $order && $this->object_id && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( $this->object_id );
		}

		$order_sync_status = true;
		/**
			* Before order update hook
		 *
			* @since 1.0.0
			*
		*/ 
			do_action('before_update_netsuite_order', $order_data, $customer_internal_id, $order_internal_id);
		/** 
			*Update order status hook.
		
			* @since 1.0.0
 
			**/
			$order_sync_status = apply_filters('tm_netsuite_order_update_status', $order_sync_status, $order_data, $order_sync_status);

		if (false != $order_sync_status) {
			$this->netsuiteService->logRequests();

			$so = $this->OrderNSRequest($order_data, $customer_internal_id, $order_internal_id);

			$so->internalId = $order_internal_id;
			/** 
				*Update order data request hook.
		
				* @since 1.0.0
 
				**/
			$so = apply_filters('tm_update_request_order_data', $so, $order_data['order_id']);

			$request         = new UpdateRequest();
			$request->record = $so;
			try {
				$updateResponse = $this->netsuiteService->update($request);
				if (isset($updateResponse->writeResponse->status->isSuccess) && 1 == $updateResponse->writeResponse->status->isSuccess) {
					/** 
						*After Update order hook.
		
						* @since 1.0.0
 
						**/
					do_action('tm_netsuite_after_order_update', $order_data, $customer_internal_id, $order_internal_id, $so);
				}
				return $this->handleAPIAddResponse($updateResponse, 'order-update');
			} catch (SoapFault $e) {
				$object     = 'order-update';
				$error_msg  = "SOAP API Error occured on '" . ucfirst($object) . " Add' operation failed for WooCommerce " . $object . ', ID = ' . $this->object_id . '. ';
				$error_msg .= 'Error Message: ' . $e->getMessage();

				$this->handleLog(0, $this->object_id, $object, $error_msg);

				return 0;
			}
		}
	}
	public function createSOInvoice( $order_id, $customer_internal_id, $order_internal_id ) {
		$this->object_id = $order_id;

		$invoice = new Invoice();
			
		$invoice->createdFrom             = new RecordRef();
		$invoice->createdFrom->internalId = $order_internal_id;
			
		$invoice->entity             = new RecordRef();
		$invoice->entity->internalId = $customer_internal_id; // Replace with the customer internal ID

		// Submit the Invoice
		$request         = new AddRequest();
		$request->record = $invoice;

		try {
			$addResponse = $this->netsuiteService->add($request);
			$invoice_id  =  $this->handleAPIAddResponse($addResponse, 'invoice');
			tm_ns_update_post_meta($order_id, TMWNI_Settings::$ns_invoice_id, $invoice_id);
			return $invoice_id;
		} catch (SoapFault $e) {
			$object     = 'invoice';
			$error_msg  = "SOAP API Error occured on '" . ucfirst($object) . " Add' operation failed for WooCommerce " . $object . ', ID = ' . $this->object_id . '. ';
			$error_msg .= 'Error Message: ' . $e->getMessage();

			$this->handleLog(0, $this->object_id, $object, $error_msg);

			return 0;
		}
	}

	/**
	 * Create a NetSuite Return Authorization (SOAP mode), transformed directly
	 * from the original Sales Order or Cash Sale — mirroring createSOInvoice()'s
	 * transform pattern: setting createdFrom + entity and letting NetSuite
	 * auto-populate the rest (lines, amounts) from the source record. Goods
	 * returns and any invoice/credit-memo accounting are handled entirely on
	 * the NetSuite side; this plugin's only job on a WooCommerce refund is to
	 * raise the RMA — no Invoice or Credit Memo involved.
	 *
	 * @param int $order_id             WooCommerce order ID (for logging).
	 * @param int $customer_internal_id NetSuite customer internal ID.
	 * @param int $source_internal_id   Internal ID of the CashSale/SalesOrder being refunded.
	 * @return int NetSuite Return Authorization internal ID, or 0 on failure.
	 */
	public function createNetsuiteRefund( $order_id, $customer_internal_id, $source_internal_id ) {
		$this->object_id = $order_id;

		$rma = new ReturnAuthorization();

		$rma->createdFrom             = new RecordRef();
		$rma->createdFrom->internalId = $source_internal_id;

		$rma->entity             = new RecordRef();
		$rma->entity->internalId = $customer_internal_id;

		$request         = new AddRequest();
		$request->record = $rma;

		try {
			$addResponse = $this->netsuiteService->add( $request );
			return $this->handleAPIAddResponse( $addResponse, 'refund-add' );
		} catch ( SoapFault $e ) {
			$object     = 'refund-add';
			$error_msg  = "SOAP API Error occured on '" . ucfirst( $object ) . "' operation failed for WooCommerce order, ID = " . $this->object_id . '. ';
			$error_msg .= 'Error Message: ' . $e->getMessage();

			$this->handleLog( 0, $this->object_id, $object, $error_msg );

			return 0;
		}
	}

	/**
	 * Build NetSuite address from order data
	 * 
	 * @param array $address_data Address data from order
	 * @return Address NetSuite Address object
	 */
	private function build_address( $address_data ) {
		$address            = new Address();
		$address->addr1     = $address_data['address1'] ?? '';
		$address->addr2     = $address_data['address2'] ?? '';
		$address->city      = $address_data['city'] ?? '';
		$address->zip       = $address_data['postcode'] ?? '';
		$address->addrPhone = $address_data['phone'] ?? '';

		// SOAP's Address->country is a WSDL enum ("_unitedStates"), not the
		// two-letter code WooCommerce stores ("US"). Sending the raw code left
		// the address effectively country-less, so NetSuite could not resolve a
		// tax nexus and rejected the order with "Please enter value(s) for: Tax
		// Code" — even on accounts that need no explicit tax code. Customer
		// addresses already mapped this correctly; order addresses never did.
		// convert_country_code() also validates against the active WSDL and
		// returns '' for anything unmappable, so a bad value can't abort the sync.
		$country_code = $address_data['country'] ?? '';
		if ( '' !== $country_code ) {
			if ( ! class_exists( 'TMWNI_Address_Builder', false ) ) {
				require_once TMWNI_DIR . 'inc/customer_handlers/class-address-builder.php';
			}
			$address_builder = new TMWNI_Address_Builder();

			// State/county goes through the same resolver as customer addresses: a
			// free-text county ("Herts") is refused by NetSuite as mismatched with
			// its country, which aborts the whole order. Assigned only when it
			// survives, so an omitted county leaves the element out entirely.
			$ns_state = $address_builder->resolve_state_for_netsuite( $address_data['state'] ?? '', $country_code );
			if ( '' !== $ns_state ) {
				$address->state = $ns_state;
			}
			$ns_country = $address_builder->convert_country_code( $country_code );

			// Assign only when we have a real value. Setting '' makes PHP send
			// <country></country>, which asserts an empty enum and lets NetSuite
			// substitute a country of its own choosing — the same wrong one on
			// every order. Leaving the property unset omits the element, so
			// NetSuite keeps whatever the record already had.
			if ( '' !== $ns_country ) {
				$address->country = $ns_country;
			} else {
				// Say so rather than fail silently. An unmappable country is a
				// one-line mapping change, but only if somebody can see it.
				TMWNI_Settings::write_log_to_db(
					'0',
					0,
					'address',
					sprintf( 'Country "%s" could not be mapped to a NetSuite value; the country was omitted from the address.', $country_code )
				);
			}
		}

		$first_name         = $address_data['firstName'] ?? '';
		$last_name          = $address_data['lastName'] ?? '';
		$address->attention = trim( $first_name . ' ' . $last_name );

		if ( ! empty( $address_data['companyName'] ) ) {
			$address->addressee = $address_data['companyName'];
		}

		return $address;
	}

	/**
	 * Get billing address for NetSuite order
	 * 
	 * @param array $order_data Order data
	 * @param object $so Sales order object
	 * @return Address Billing address
	 */
	public function getBillingAddress( $order_data, $so ) {
		$so->billingAddress = $this->build_address( $order_data['billing_address'] ?? array() );
		return $so->billingAddress;
	}

	/**
	 * Get shipping address for NetSuite order
	 * 
	 * @param array $order_data Order data
	 * @param object $so Sales order object
	 * @return Address Shipping address
	 */
	public function getShippingAddress( $order_data, $so ) {
		$so->shippingAddress = $this->build_address( $order_data['shipping_address'] ?? array() );
		return $so->shippingAddress;
	}
	/**
	 * Check if record type is cash sale
	 * 
	 * @return bool True if cash sale, false otherwise
	 */
	private function is_cash_sale() {
		global $TMWNI_OPTIONS;
		return isset( $TMWNI_OPTIONS['ns_order_record_type'] ) && 'cashsale' === $TMWNI_OPTIONS['ns_order_record_type'];
	}

	/**
	 * Create order item object (SalesOrderItem or CashSaleItem)
	 * 
	 * @return SalesOrderItem|CashSaleItem Order item object
	 */
	private function create_order_item() {
		return $this->is_cash_sale() ? new CashSaleItem() : new SalesOrderItem();
	}

	/**
	 * Set item location if configured
	 * 
	 * @param object $order_item Order item object
	 * @param array $item Item data
	 */
	private function set_item_location( &$order_item, $item ) {
		global $TMWNI_OPTIONS;

		if ( empty( $TMWNI_OPTIONS['order_item_location'] ) ) {
			return;
		}

		$location_id = null;

		// Fixed location value
		if ( 3 == $TMWNI_OPTIONS['order_item_location'] 
			&& ! empty( $TMWNI_OPTIONS['order_item_location_value'] ) ) {
			$location_id = $TMWNI_OPTIONS['order_item_location_value'];
		} elseif ( 2 == $TMWNI_OPTIONS['order_item_location'] 
			&& ! empty( $item['locationId'] ) ) {
			// Item-specific location.
			$location_id = $item['locationId'];
		}

		if ( $location_id ) {
			$order_item->location             = new RecordRef();
			$order_item->location->internalId = $location_id;
		}
	}

	/**
	 * Set item price and amount
	 * 
	 * @param object $order_item Order item object
	 * @param array $item Item data
	 */
	private function set_item_pricing( &$order_item, $item ) {
		global $TMWNI_OPTIONS;

		if ( TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['order_item_price_level_name_enable'] ?? null ) ) {
			$price              = new RecordRef();
			$price->internalId  = $TMWNI_OPTIONS['order_item_price_level_name'];
			$order_item->price  = $price;
			$order_item->amount = $item['subtotal'];
			if ( TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['order_item_send_rate_enable'] ?? null ) ) {
				$order_item->rate = $item['unit_price'];
			}
		} else {
			$order_item->amount = $item['subtotal'];
			$order_item->price  = $item['unit_price'];
		}
	}

	/**
	 * Set item tax code if configured
	 * 
	 * @param object $order_item Order item object
	 */
	private function set_item_tax_code( &$order_item, $item ) {
		global $TMWNI_OPTIONS;

		if ( TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['order_item_tax_code_enable'] ?? null ) ) {
			$taxcode             = new RecordRef();
			$taxcode->internalId = $TMWNI_OPTIONS['order_item_tax_code'];
			$order_item->taxCode = $taxcode;
			if (TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['send_tax_item_from_wc_enable'] ?? null )) {
				$order_item->tax1Amt = (float) $item['total_tax'];
			}
		}
	}

	/**
	 * Create order item from item data
	 * 
	 * @param array $item Item data
	 * @return SalesOrderItem|CashSaleItem Order item object
	 */
	private function create_order_item_from_data( $item ) {
		$order_item                   = $this->create_order_item();
		$order_item->item             = new RecordRef();
		$order_item->item->internalId = $item['internalId'];
		$order_item->quantity         = $item['qty'];

		$this->set_item_location( $order_item, $item );
		$this->set_item_pricing( $order_item, $item );
		$this->set_item_tax_code( $order_item, $item );

		return $order_item;
	}

	/**
	 * Create shipping line item if configured
	 * 
	 * @param float $shipping_cost Shipping cost
	 * @return SalesOrderItem|CashSaleItem|null Shipping item or null
	 */
	private function create_shipping_item( $shipping_cost ) {
		global $TMWNI_OPTIONS;
		$shipping_item                   = $this->create_order_item();
		$shipping_item->item             = new RecordRef();
		$shipping_item->item->internalId = $TMWNI_OPTIONS['ns_order_shiping_line_item'];
		$shipping_item->quantity         = 1;

		if ( TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['order_item_price_level_name_enable'] ?? null ) ) {
			$price                = new RecordRef();
			$price->internalId    = $TMWNI_OPTIONS['order_item_price_level_name'];
			$shipping_item->price = $price;
		}

		$shipping_item->amount = $shipping_cost;

		return $shipping_item;
	}

	/**
	 * Create tax line item if configured.
	 *
	 * @param float $tax_total WooCommerce order tax total.
	 * @return SalesOrderItem|CashSaleItem|null
	 */
	private function create_tax_item( $tax_total ) {
		global $TMWNI_OPTIONS;

		$enabled = TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['ns_order_tax_line_item_enable'] ?? null );
		$item_id = $TMWNI_OPTIONS['ns_order_tax_line_item'] ?? '';
		$amount  = (float) $tax_total;

		if ( ! $enabled || empty( $item_id ) || $amount <= 0 ) {
			return null;
		}

		$tax_item                   = $this->create_order_item();
		$tax_item->item             = new RecordRef();
		$tax_item->item->internalId = $item_id;
		$tax_item->quantity         = 1;

		if ( TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['order_item_price_level_name_enable'] ?? null ) ) {
			$price             = new RecordRef();
			$price->internalId = $TMWNI_OPTIONS['order_item_price_level_name'];
			$tax_item->price   = $price;
		}

		$tax_item->amount = $amount;

		return $tax_item;
	}

	/**
	 * Setting sales order items
	 * 
	 * @param array $order_items Order items data
	 * @param float $shipping_cost Shipping cost
	 * @return array Array of order item objects
	 */
	private function _setOrderItems( $order_items, $shipping_cost, $tax_total = 0 ) {
		global $TMWNI_OPTIONS;
		$soi = array();

		if ( ! empty( $order_items ) ) {
			foreach ( $order_items as $key => $item ) {
				$soi[ $key ] = $this->create_order_item_from_data( $item );
			}

			$soi = array_reverse( $soi );

			$is_shipping_line_item_enabled = TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['ns_order_shiping_line_item_enable'] ?? null );
			$has_shipping_line_item        = ! empty( $TMWNI_OPTIONS['ns_order_shiping_line_item'] );
			$has_shipping_cost             = ! empty( $shipping_cost );

			if ( $is_shipping_line_item_enabled && $has_shipping_line_item && $has_shipping_cost ) {
				$shipping_item = $this->create_shipping_item( $shipping_cost );
				if ( $shipping_item ) {
					$soi[] = $shipping_item;
				}
			}

			$tax_item = $this->create_tax_item( $tax_total );
			if ( $tax_item ) {
				$soi[] = $tax_item;
			}
		}

		return $soi;
	}

	/**
	 * Resolve a usable WooCommerce coupon by code (published, not trashed).
	 *
	 * @param string $code Coupon code from the order.
	 * @return WC_Coupon|null
	 */
	private function get_valid_wc_coupon_by_code( $code ) {
		$code = is_string( $code ) ? trim( $code ) : '';
		if ( '' === $code ) {
			return null;
		}

		if ( class_exists( 'WC_Coupon' ) ) {
			$coupon = new WC_Coupon( $code );
			if ( $coupon->get_id() > 0 ) {
				$post = get_post( $coupon->get_id() );
				if ( $post instanceof WP_Post && ! in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
					return $coupon;
				}
			}
		}

		global $wpdb;
		$coupon_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'shop_coupon' AND post_title = %s AND post_status NOT IN ('trash','auto-draft') LIMIT 1",
				$code
			)
		);
		if ( $coupon_id <= 0 ) {
			return null;
		}

		$coupon_post = get_post( $coupon_id );
		if ( ! $coupon_post instanceof WP_Post ) {
			return null;
		}

		return class_exists( 'WC_Coupon' ) ? new WC_Coupon( $coupon_id ) : null;
	}

	/**
	 * Build NetSuite PromotionCode payload from a WooCommerce coupon.
	 *
	 * @param string $value               Coupon code.
	 * @param int    $discount_internal_id NetSuite discount item internal id.
	 * @param int    $promoInternalID      Existing NetSuite promotion internal id (update).
	 * @return PromotionCode|null Null when the Woo coupon is missing or payload cannot be built.
	 */
	public function getPromoData( $value, $discount_internal_id, $promoInternalID ) {
		$wc_coupon = $this->get_valid_wc_coupon_by_code( $value );
		if ( ! $wc_coupon instanceof WC_Coupon ) {
			return null;
		}

		$coupon_post_obj = get_post( $wc_coupon->get_id() );
		if ( ! $coupon_post_obj instanceof WP_Post ) {
			return null;
		}

		$coupon_meta   = get_metadata( 'post', $coupon_post_obj->ID );
		$discount_type = isset( $coupon_meta['discount_type'][0] ) ? $coupon_meta['discount_type'][0] : '';
		$discountRate  = '';

		if ( 'fixed_cart' === $discount_type || 'fixed_product' === $discount_type ) {
			$discountRate = isset( $coupon_meta['coupon_amount'][0] ) ? $coupon_meta['coupon_amount'][0] : '';
		} elseif ( 'percent' === $discount_type ) {
			$amount       = isset( $coupon_meta['coupon_amount'][0] ) ? $coupon_meta['coupon_amount'][0] : '';
			$discountRate = $amount . '%';
		}

			//Set Coupon code Use Type 
		$couponUseType = new PromotionCodeUseType();

		$limit_usage = isset( $coupon_meta['limit_usage_to_x_items'][0] ) ? (int) $coupon_meta['limit_usage_to_x_items'][0] : 0;
		if ( $limit_usage > 0 ) {
			$usetype = $couponUseType::_MULTIPLEUSES;
		} else {
			$usetype = $couponUseType::_SINGLEUSE;
		}

		$coupan_expiry = '';

		if (!empty($coupon_meta['date_expires'][0])) {
			$coupan_expiry = gmdate(DATE_ATOM, $coupon_meta['date_expires'][0]);
		}

		$coupon_data = new PromotionCode();

		if (!empty($promoInternalID)) {
			$coupon_data->internalId = $promoInternalID;
		}

		$discRef = new RecordRef();

		$discRef->internalId = $discount_internal_id;

		$customForm = new RecordRef();


		$promoCustomForm = get_option( 'netsuite_promo_customForm');
		if (!empty($promoCustomForm)) {
			$promoForm = array_search( 'Order Promotion', $promoCustomForm, true );
		} else {
			if ( ! class_exists( 'TMWNI_Admin_Loader', false ) ) {
				require_once TMWNI_DIR . 'inc/admin/admin-loader.php';
			}
			$load_admin_loader = new TMWNI_Admin_Loader();
			$promoForm         = $load_admin_loader->getSettingsFromNS( 'customForm', 'promotionCode' );
			if (!empty($promoForm)) {
				update_option('netsuite_promo_customForm', $promoForm);
				$promoForm = array_search( 'Order Promotion', $promoForm, true );
			}
		}

		$fieldsArray = array(
			'name' => $coupon_post_obj->post_name,
			'code' => $coupon_post_obj->post_title,
					//"discount" => $this->createRecordRef($discount_internal_id),   //Uncomment if discount internal id is availble (Use 1701 for testing)
			'discount' => $discRef,
					'rate' => $discountRate,                                               //Uncomment if "discount" field is active
					//"useType" => $usetype,                                               //INSUFFICIENT_PERMISSION or Readonly field
					'description' => $coupon_post_obj->post_excerpt,
					'startDate' => gmdate(DATE_ATOM, strtotime($coupon_post_obj->post_date)),
					'endDate' => $coupan_expiry,
				);

		// A specific "Order Promotion" custom form is optional — most NetSuite
		// accounts have no custom form configured for Promotion Code records
		// at all, and NetSuite creates the record fine using its standard form
		// when customForm is simply omitted. Requiring that exact form name to
		// exist meant coupon sync silently never worked for any account
		// without it (i.e. almost everyone).
		if ( isset( $promoForm ) && ! empty( $promoForm ) ) {
			$customForm                = new RecordRef();
			$customForm->internalId    = $promoForm;
			$fieldsArray['customForm'] = $customForm;
		}

		setFields($coupon_data, $fieldsArray);
		return $coupon_data;
	}


	/**
	 * Add order promo to NetSuite
	 */
	public function _addNSpromo( $value, $discount_internal_id = 0 ) {

		global $TMWNI_OPTIONS;

		$promoInternalID = (int) $this->searchPromoCode( $value );
		$wc_coupon       = $this->get_valid_wc_coupon_by_code( $value );

		if ( $promoInternalID > 0 ) {
			if ( $wc_coupon instanceof WC_Coupon ) {
				$update_coupon = $this->getPromoData( $value, $discount_internal_id, $promoInternalID );
				if ( $update_coupon instanceof PromotionCode ) {
					try {
						$netsuitePromo         = new UpdateRequest();
						$netsuitePromo->record = $update_coupon;
						$writeResponse         = $this->netsuiteService->update( $netsuitePromo );
						$this->handleAPIAddResponse( $writeResponse, 'coupon_update' );
					} catch ( SoapFault $exc ) {
						$object     = 'coupon update';
						$error_msg  = "SOAP API Error occured on '" . ucfirst( $object ) . " update' operation failed for WooCommerce " . $object . ', ID = ' . $this->object_id . '. ';
						$error_msg .= 'Error Message: ' . $exc->getMessage();

						$this->handleLog( 0, $this->object_id, $object, $error_msg );
					}
				}
			}

			return $promoInternalID;
		}

		if ( ! $wc_coupon instanceof WC_Coupon ) {
			$this->handleLog(
				0,
				$this->object_id,
				'coupon',
				sprintf( 'Skipped NetSuite promo sync: WooCommerce coupon "%s" not found or was deleted.', $value )
			);
			return 0;
		}

		$add_coupon = $this->getPromoData( $value, $discount_internal_id, $promoInternalID );
		if ( ! $add_coupon instanceof PromotionCode ) {
			$this->handleLog(
				0,
				$this->object_id,
				'coupon',
				sprintf( 'Skipped NetSuite promo create: could not build PromotionCode for coupon "%s".', $value )
			);
			return 0;
		}

		try {
			$netsuitePromo         = new AddRequest();
			$netsuitePromo->record = $add_coupon;
			$writeResponse         = $this->netsuiteService->add( $netsuitePromo );

			$this->handleAPIAddResponse( $writeResponse, 'coupon' );

			if ( isset( $writeResponse->writeResponse->status->isSuccess ) && 1 == $writeResponse->writeResponse->status->isSuccess && isset( $writeResponse->writeResponse->baseRef->internalId ) && ! empty( $writeResponse->writeResponse->baseRef->internalId ) ) {
				return $writeResponse->writeResponse->baseRef->internalId;
			}

			return 0;
		} catch ( SoapFault $exc ) {
			$object     = 'coupon';
			$error_msg  = "SOAP API Error occured on '" . ucfirst( $object ) . " Add' operation failed for WooCommerce " . $object . ', ID = ' . $this->object_id . '. ';
			$error_msg .= 'Error Message: ' . $exc->getMessage();

			$this->handleLog( 0, $this->object_id, $object, $error_msg );

			return 0;
		}
	}


	/**
	 * Search order promo on NetSuite
	 */
	public function searchPromoCode( $PromotionCode ) {


		$this->netsuiteService->setSearchPreferences(false, 20);

		$SearchCoupon = new SearchStringField();

		$SearchCoupon->operator = 'is';

		$SearchCoupon->searchValue = $PromotionCode;


		$search = new PromotionCodeSearchBasic();

		$search->code = $SearchCoupon;


		$request               = new SearchRequest();
		$request->searchRecord = $search;

		try {
			$searchResponse = $this->netsuiteService->search($request);
			$this->handleAPISearchResponse($searchResponse, 'coupon', $PromotionCode);
			if (isset($searchResponse->searchResult->status->isSuccess) && 1 == $searchResponse->searchResult->status->isSuccess && isset($searchResponse->searchResult->recordList->record[0]->internalId) && !empty($searchResponse->searchResult->recordList->record[0]->internalId)) {
				return $searchResponse->searchResult->recordList->record[0]->internalId;
			} else {
				return 0;
			}
		} catch (SoapFault $exc) {
			$object     = 'coupon';
			$error_msg  = "SOAP API Error occured on '" . ucfirst($object) . " Add' operation failed for WooCommerce " . $object . ', ID = ' . $this->object_id . '. ';
			$error_msg .= 'Error Message: ' . $exc->getMessage();

			$this->handleLog(0, $this->object_id, $object, $error_msg);

			return 0;

		}
	}
	/**
	 * Adding customer deposite on NetSuite
	 */
	public function createCustomerDeposite( $order_data, $customer_internal_id, $order_internal_id ) {
		global $TMWNI_OPTIONS;
		$customer_deposit_sync = true;
		/**
				* Filter to modify the status of the  customer deposit process.
		 *
				* @since 1.0.0
				*

		*/
		$customer_deposit_sync = apply_filters('tm_ns_customer_deposit_sync_status_check', $customer_deposit_sync, $order_data, $customer_internal_id, $order_internal_id);

		if (true == $customer_deposit_sync) {
			$order_id = $order_data['order_id'];
			$order    = wc_get_order($order_id);

			// woo_object_id is an INT column. 'CustomerDeposite' landed there as
			// 0 on a lax MySQL and was refused outright under
			// STRICT_TRANS_TABLES -- the default on most managed hosts -- so a
			// failed deposit left no trace at all while the order reported
			// success. The operation name carries the label instead, matching
			// the 'deposit-add' the REST path already writes.
			$this->object_id = (int) $order_id;

			// Trashed or deleted between queueing and this worker running. On
			// PHP 8, reading ->total off false yields null, which would send a
			// deposit carrying no payment amount.
			if ( ! $order instanceof WC_Order ) {
				$this->handleLog(
					0,
					(int) $order_id,
					'deposit-add',
					'Customer deposit skipped: WooCommerce order ' . (int) $order_id . ' no longer exists.'
				);
				return 0;
			}

			$customer_deposite = new CustomerDeposit();

			$customer_deposite->customer             = new RecordRef();
			$customer_deposite->customer->internalId = $customer_internal_id;

			$customer_deposite->salesOrder             = new RecordRef();
			$customer_deposite->salesOrder->internalId = $order_internal_id;

			$customer_deposite->payment = $order->get_total();

			/**
				* Filter to modify the customer deposit data.
			 *
				* @since 1.0.0
				*

			*/
			$customer_deposite = apply_filters('tm_customer_deposit_data', $customer_deposite, $order_data, $customer_internal_id, $order_internal_id);

			$request         = new AddRequest();
			$request->record = $customer_deposite;

			try {
				$addResponse = $this->netsuiteService->add($request);
				return $this->handleAPIAddResponse($addResponse, 'customer deposite');
			} catch (SoapFault $e) {
				$error_msg  = "SOAP API Error occured on 'Customer Deposit Add' operation failed for WooCommerce Order ID = " . (int) $order_id . '. ';
				$error_msg .= 'Error Message: ' . $e->getMessage();

				$this->handleLog(0, (int) $order_id, 'deposit-add', $error_msg);

				return 0;
			}

		}
	} 


	/**
	 * Delete Order
	 *
	*/ 
	public function deleteOrder( $nsOrderInternalId, $order_id ) {
		$this->object_id = $order_id;

		// $TMWNI_OPTIONS was never imported into this scope (no `global`), so this
		// read used an undefined variable as the meta key and always came back
		// empty — a Cash Sale was then deleted as a salesOrder, which NetSuite
		// rejects. The stored record type lives under the same meta key the
		// loader writes and reads it from.
		$record_type = tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_rec_type_order, true );
		if ('cashsale.nl' == $record_type) {
			$type = 'cashSale';
		} else {
			$type = 'salesOrder';
		}

		$nsSalesOrder             = new RecordRef();
		$nsSalesOrder->type       = $type;
		$nsSalesOrder->internalId = $nsOrderInternalId;

		$deleteOrder          = new DeleteRequest();
		$deleteOrder->baseRef = $nsSalesOrder;

		try {
			$delResponse = $this->netsuiteService->delete($deleteOrder);
			$this->handleAPIAddResponse($delResponse, 'order Delete');
			return;
		} catch (SoapFault $e) {
			$object     = 'order';
			$error_msg  = "SOAP API Error occured on '" . ucfirst($object) . "Delete' operation failed for WooCommerce " . $object . ', ID = ' . $this->object_id . '. ';
			$error_msg .= 'Error Message: ' . $e->getMessage();
			$this->handleLog(0, $this->object_id, $object, $error_msg);
			return 0;
		}     
	}

	/**
	 * Create mapping Request
	 *
	 * Starts each record from an empty custom-field list. $custFields
	 * accumulates on purpose -- customFieldList() appends so that every mapped
	 * custom field ends up in one list on the record -- but OrderClient is
	 * reused: TMWNI_Loader::init_clients() builds it only once and the loader
	 * is a singleton, so one PHP process syncing several orders shares the same
	 * instance (an Action Scheduler batch runs many queued jobs in a single
	 * process). Without this reset, order B's request still carried order A's
	 * custom fields, and because a mapping rule that does not match simply adds
	 * nothing, a field left blank on B was never overwritten -- it reached
	 * NetSuite holding A's value. Intermittent by nature: it only appears when
	 * two orders are built in the same process.
	*/ 
	public function createRequest( &$so, $order_data ) {
		$this->custFields = array();

		foreach ($order_data['ns_salesorder_fields'] as $nsfield => $value) {

			// A NetSuite custom field can never be set as a plain property on the
			// record — it has to go through customFieldList. The UI's "Custom
			// field" + "Number / Decimal / Currency" option stores the type as
			// 'float', which fell into the standard-field branch below and was
			// written as $so->custbody6 — not a real SalesOrder property, so SOAP
			// dropped it silently and the field stayed empty in NetSuite.
			$is_custom_field = 0 === strpos( (string) $nsfield, 'custbody' )
				|| 0 === strpos( (string) $nsfield, 'custcol' )
				|| 0 === strpos( (string) $nsfield, 'custentity' );

			if ( $is_custom_field && isset( $value['type'] ) && in_array( $value['type'], array( 'string', 'float', 'integer' ), true ) ) {

				// 'string' reaches a custom field whenever a rule was built by
				// switching Standard -> Custom (the type carried over) or saved
				// before the type was chosen — the stored default is 'string'.
				// Route it by intent rather than rejecting it, so rules already
				// saved that way populate instead of being silently discarded.
				if ( 'string' === $value['type'] ) {
					$so->customFieldList = $this->customField( $nsfield, $value['value'] );
				} else {
					$so->customFieldList = $this->customFieldDouble( $nsfield, $value['value'] );
				}

			} elseif (isset($value['type']) && ( 'string' == $value['type'] || 'float' == $value['type'] || 'integer' == $value['type'] || 'SalesOrderOrderStatus' == $value['type'] )) {
				if ('phone'==$nsfield && strlen($value['value']) > 6) {
					$so->$nsfield = $value['value'];
				} else {
					$so->$nsfield = $value['value'];

				}

			} elseif ( isset($value['type']) && 'dateTime' == $value['type']) {

				$so->$nsfield = gmdate(DATE_ATOM, strtotime($value['value']));

			} elseif ( isset($value['type']) && 'boolean' == $value['type']) {

				$so->$nsfield = $value['value'];

			} elseif ( isset($value['type']) && 'RecordRef' == $value['type']) {

				$so->$nsfield = new RecordRef();

				$so->$nsfield->internalId = $value['value'];

			} elseif ( isset($value['type']) && 'customboolean' == $value['type']) {

				$so->customFieldList = $this->customFieldboolean($nsfield, $value['value']);

			} elseif ( isset($value['type']) && 'customstringfield' == $value['type']) {

				$so->customFieldList = $this->customField($nsfield, $value['value']);

			} elseif ( isset($value['type']) && 'customselectfield' == $value['type']) {

				$so->customFieldList = $this->customFieldSelect($nsfield, $value['value']);

			} elseif ( isset($value['type']) && 'custommultiselectfield' == $value['type']) {

				$multiselectvalues = explode(',', $value['value']);

				$so->customFieldList = $this->customFieldMultiSelect($nsfield, $multiselectvalues);

			} elseif ( isset($value['type']) && 'customrecordref' == $value['type']) {

				// Pass the scalar, not the whole {type, value} pair — every other
				// branch here passes $value['value']. Handing the array to
				// customRecordRefField() made PHP stringify it, so the request
				// went out as internalId="Array" and the field never populated.
				$so->customFieldList = $this->customRecordRefField($nsfield, $value['value']);

			} elseif ( isset($value['type']) && 'customcurrdatefield' == $value['type']) {

				$so->customFieldList = $this->customField($nsfield, gmdate('d/m/Y H:i:s'));

			} elseif ( isset($value['type']) &&  'customdateTime' == $value['type']) {

				$so->customFieldList = $this->customField($nsfield, $value['value']);

			}


		}
	}


	/**
	 * Creating custom field list array.
	 */
	public function customFieldList( $custfield ) {
		$this->custFields[]           = $custfield;
		$customFieldList              = new customFieldList();
		$customFieldList->customField = $this->custFields;
		return $customFieldList;
	}


	/**
	 * Creating custom string field instance.
	 */
	public function customField( $scriptId, $value ) {
		$custfield           = new StringCustomFieldRef();
		$custfield->scriptId = $scriptId;
		$custfield->value    = $value;
		return $this->customFieldList($custfield);
	}

	/**
	 * Creating custom string field instance.
	 */
	public function customRecordRefField( $scriptId, $value ) {
		$custfield                    = new StringCustomFieldRef();
		$custfield->scriptId          = $scriptId;
		$custfield->value             = new RecordRef();
		$custfield->value->internalId = $value;
		return $this->customFieldList($custfield);
	}

	/**
	 * Creating a numeric (Decimal/Currency) custom field instance.
	 *
	 * NetSuite's SOAP API models numeric custom fields as DoubleCustomFieldRef;
	 * sending them as a plain record property (or as a string ref) leaves the
	 * field empty on the created transaction.
	 */
	public function customFieldDouble( $scriptId, $value ) {
		$custfielddouble           = new DoubleCustomFieldRef();
		$custfielddouble->scriptId = $scriptId;
		$custfielddouble->value    = (float) $value;
		return $this->customFieldList($custfielddouble);
	}

	/**
	 * Creating custom select field instance.
	 */
	public function customFieldSelect( $scriptId, $value ) {
		$custfieldselect           = new SelectCustomFieldRef();
		$custfieldselect->scriptId = $scriptId;
		$recref                    = new ListOrRecordRef();
		$recref->internalId        = $value;
		$custfieldselect->value    = $recref;
		return $this->customFieldList($custfieldselect);
	}


	/**
	 * Creating custom multiselect field instance.
	 */
	public function customFieldMultiSelect( $scriptId, array $value ) {
		$multivalues                    = array();
		$custfieldmultiselect           = new MultiSelectCustomFieldRef();
		$custfieldmultiselect->scriptId = $scriptId;
		foreach ($value as $key => $item) {
			// Values arrive from an "a, b, c" rule split on commas, so every
			// entry after the first carries the separator's space. NetSuite
			// matches list values exactly, so " 7759" never resolved.
			$item = is_scalar( $item ) ? trim( (string) $item ) : $item;
			if ( '' === $item ) {
				continue;
			}
			$recref        = new ListOrRecordRef();
			$recref->name  = $item;
			$multivalues[] = $recref;
		}
		$custfieldmultiselect->value = $multivalues;
		return $this->customFieldList($custfieldmultiselect);
	}


	/**
	 * Creating custom boolean field instance.
	 */
	public function customFieldboolean( $scriptId, $value ) {
		$custfieldselect           = new BooleanCustomFieldRef();
		$custfieldselect->scriptId = $scriptId;
		$custfieldselect->value    = $value;
		return $this->customFieldList($custfieldselect);
	}


	/**
	 * Creating custom field list array.
	 */
	public function customSearchFieldList( $custfield ) {
		$customFieldList              = new SearchCustomFieldList();
		$customFieldList->customField = array( $custfield );
		return $customFieldList;
	}


	/**
	 * Creating custom string field instance.
	 */
	public function customSearchField( $scriptId, $value ) {
		$custfield              = new SearchStringCustomField();
		$custfield->scriptId    = $scriptId;
		$custfield->searchValue = $value;
		$custfield->operator    = 'is';
		return $this->customSearchFieldList($custfield);
	}

	/**
	 * Get saved value based on mapping type
	 * 
	 * @param array $mapping Mapping configuration
	 * @param array $order_data Order data
	 * @param WC_Order|null $order Order object
	 * @return string Saved value
	 */
	private function get_order_mapping_saved_value( $mapping, $order_data, $order = null ) {
		$saved_value = '';

		switch ( $mapping['type'] ) {
			case 1: // WooCommerce default field
				if ( 'user_id' === $mapping['wc_field_key'] ) {
					$saved_value = $this->user_id;
				} elseif ( 'email' === $mapping['wc_field_key'] ) {
					$saved_value = $order_data['customer_email'] ?? '';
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
	private function check_order_mapping_condition( $saved_value, $mapping ) {
		$operator               = $mapping['wc_where_op'] ?? '';
		$expected_value         = html_entity_decode( mb_strtolower( (string) ( $mapping['wc_field_value'] ?? '' ) ) , ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401);
		$saved_value_normalized = html_entity_decode( mb_strtolower( (string) $saved_value ) , ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401);

		switch ( $operator ) {
			case 'contains':
				return false !== strpos( $saved_value_normalized, $expected_value );

			case 'doesnotcontain':
				return false === strpos( $saved_value_normalized, $expected_value );

			case 'is':
				if ( 'null' === $expected_value ) {
					return empty( $saved_value );
				}
				return $saved_value_normalized === $expected_value;

			case 'isnot':
				if ( 'null' === $expected_value ) {
					return ! empty( $saved_value );
				}
				return $saved_value_normalized !== $expected_value;

			default:
				return false;
		}
	}

	/**
	 * Add field to sales order fields array
	 * 
	 * @param array $order_data Order data (passed by reference)
	 * @param array $mapping Mapping\\
	 * \ configuration
	 * @param string $value Field value
	 */
	private function add_salesorder_field( &$order_data, $mapping, $value ) {
		$order_data['ns_salesorder_fields'][ trim( $mapping['ns_field_key'] ) ] = array(
			'type'  => trim( $mapping['ns_field_type_value'] ),
			'value' => $value,
		);
	}

	/**
	 * Creating conditional mapping for orders.
	 */
	public function salesOrderConditionalMapping( &$order_data, $order, $order_internal_id = 0 ) {
		$order_data['ns_salesorder_fields'] =array();
		if (!empty($order->get_user_id())) {
			$this->user_id = $order->get_user_id();
		}
		// NetSuite fields that must not be sent on an update, because at least one
		// rule targeting them is flagged "skip when updating". Collected rather than
		// simply skipping the rule: rules all write into one field map, so another
		// (unflagged) rule targeting the same field would otherwise put the value
		// straight back and the flag would appear to do nothing. A flag therefore
		// suppresses the FIELD, not merely its own rule.
		$blocked_on_update = array();

		$cm_options = get_option('order_cm_options');
		if (!empty($cm_options)) {
			foreach ($cm_options as $key => $mapping) {
				if (( !empty($order_internal_id) && isset($mapping['exlcude_in_update']) && TMWNI_Settings::is_enabled($mapping['exlcude_in_update']) ) ) {
					$blocked_key = trim( (string) ( isset($mapping['ns_field_key']) ? $mapping['ns_field_key'] : '' ) );
					if ( '' !== $blocked_key ) {
						$blocked_on_update[ $blocked_key ] = true;
					}
					continue;
				}
				$saved_value = '';
				switch ($mapping['operator']) {
					case 1:
						if ('' != $mapping['wc_field_key'] && '' != $mapping['wc_field_value'] && '' != $mapping ['ns_field_key'] && '' != $mapping['ns_field_value']) {
							if (1 == $mapping['type']) {
								if ('user_id' == $mapping['wc_field_key']) {
									$saved_value = $this->user_id;
								} elseif ('email' == $mapping['wc_field_key']) {
									$saved_value = $order_data['customer_email'];
								} else {
									//woo default  ////
									$saved_value = get_user_meta($this->user_id, ( false === strstr($mapping['wc_field_key'], 'shipping_') ? 'billing_' : '' ) . $mapping ['wc_field_key'], true);
								}
							
							} elseif (2 == $mapping['type']) {
								$saved_value = get_user_meta($this->user_id, $mapping['wc_field_key'], true);
							} elseif (3 == $mapping['type']) {
								if (!empty($order)) {
									$saved_value = tm_ns_get_order_data($order, $mapping);

								}
							} elseif (4 == $mapping ['type']) {
								if (!empty($order)) {
									$saved_value = tm_ns_get_post_meta($order->get_id(), $mapping['wc_field_key']);
								}
							}
						

							if ('contains'  == $mapping['wc_where_op'] ) {
								if (false !== strpos(html_entity_decode(mb_strtolower((string) $saved_value), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401), html_entity_decode(mb_strtolower((string) ( $mapping['wc_field_value'] ?? '' )), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401))) {
									$order_data['ns_salesorder_fields'][trim($mapping['ns_field_key'])] = array( 'type'=>trim($mapping['ns_field_type_value']), 'value'=>$mapping['ns_field_value'] );
								}
							} elseif ('doesnotcontain' == $mapping['wc_where_op']) {
								if (false === strpos(html_entity_decode(strtolower((string) $saved_value), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401), html_entity_decode(strtolower((string) ( $mapping['wc_field_value'] ?? '' )), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401))) {
									$order_data['ns_salesorder_fields'][trim($mapping['ns_field_key'])] = array( 'type'=>trim($mapping['ns_field_type_value']), 'value'=>$mapping['ns_field_value'] );
								}
							} elseif ('is' == $mapping['wc_where_op']) {
								if ('null' == strtolower($mapping['wc_field_value'])) {
									if (empty($saved_value)) {
										$order_data['ns_salesorder_fields'][trim($mapping['ns_field_key'])] = array( 'type'=>trim($mapping['ns_field_type_value']), 'value'=>$mapping['ns_field_value'] );
									}
								} elseif (html_entity_decode(strtolower($mapping['wc_field_value']), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401) == html_entity_decode(strtolower($saved_value), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401)) {
									$order_data['ns_salesorder_fields'][trim($mapping['ns_field_key'])] = array(
									'type' => trim($mapping['ns_field_type_value']),
									'value' => $mapping['ns_field_value'],
									);
								}
							} elseif ('isnot' == $mapping['wc_where_op']) {
								if ('null' == strtolower($mapping['wc_field_value'])) {
									if (!empty($saved_value)) {
										$order_data['ns_salesorder_fields'][trim($mapping['ns_field_key'])] = array( 'type'=>trim($mapping['ns_field_type_value']), 'value'=>$mapping['ns_field_value'] );
									}
								} elseif ( html_entity_decode(strtolower($saved_value), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401) != html_entity_decode(strtolower($mapping['wc_field_value']), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401)) {
									$order_data['ns_salesorder_fields'][trim($mapping['ns_field_key'])] = array( 'type'=>trim($mapping['ns_field_type_value']), 'value'=>$mapping['ns_field_value'] );
								}
							}
						}
						break;
					case 2:
						if ('' != $mapping['ns_field_key'] && '' != $mapping['ns_field_value']) {
							$order_data['ns_salesorder_fields'][trim($mapping['ns_field_key'])] = array( 'type'=>trim($mapping['ns_field_type_value']), 'value'=>$mapping['ns_field_value'] );
						}
						break;
					case 3:
						if ('' != $mapping['wc_field_key'] && '' != $mapping['ns_field_key']) {
							$prefix = isset($mapping['wc_field_value_prefix']) ? $mapping['wc_field_value_prefix'] : '';
							if (1 == $mapping['type']) {
								if ('user_id' == $mapping['wc_field_key']) {
									$saved_value = $this->user_id;
								} elseif ('email' == $mapping['wc_field_key']) {
									$saved_value = $order_data['customer_email'];
								} else {
									//woo default
									$saved_value = get_user_meta($this->user_id, ( false === strstr($mapping['wc_field_key'], 'shipping_') ? 'billing_' : '' ) . $mapping ['wc_field_key'], true);
								}
							} elseif (2 == $mapping['type']) {
								$saved_value = get_user_meta($this->user_id, $mapping['wc_field_key'], true);
							} elseif (3 == $mapping['type']) {
								if (!empty($order)) {
									$saved_value = tm_ns_get_order_data($order, $mapping);
								}
							} elseif (4 == $mapping ['type']) {
								if (!empty($order)) {
									$saved_value = tm_ns_get_post_meta($order->get_id(), $mapping['wc_field_key']);
								}
							}

							if (isset($saved_value) && !empty($saved_value)) {
								$order_data['ns_salesorder_fields'][trim($mapping['ns_field_key'])] = array( 'type'=>trim($mapping['ns_field_type_value']), 'value'=>$prefix . $saved_value );
							}
						}
						break;
					default:
						break;
				}
			}
		}

		// Enforce the suppression after every rule has run, so ordering can't defeat it.
		foreach ( array_keys( $blocked_on_update ) as $blocked_key ) {
			unset( $order_data['ns_salesorder_fields'][ $blocked_key ] );
		}

		return true;
	}


	public function sendEmailIfOrderFailed( $addResponse, $order_data, $order_id, $order_items ) {
		global $TMWNI_OPTIONS;
		$admin_email = $TMWNI_OPTIONS['ns_order_admin_email'];
		$subject     = 'Order Failed on NetSuite';
		$headers     = array( 'Content-Type: text/html; charset=UTF-8' );

		$Order = $order_data['order'];

		// $addResponse is null when the failure was a SOAP transport error (timeout)
		// rather than a NetSuite write failure, so read the message defensively.
		$error_msg = $addResponse->writeResponse->status->statusDetail[0]->message
			?? 'NetSuite did not return a response (request may have timed out).';


		$message = '<div class="container-fluid"><p style="font-size: 12px;text-transform:uppercase;">HEY ' .
		$order_data['billing_address']['first_name'] . '</p><h4>Order Failed : ' . $order_id . '</h4><p>Your Order' .
		$order_id . ' Add NetSuite operation  failed Due to reason ' . $error_msg . '</p>
		<table>
		<tr>
		<th>Billing Address</th>
		<th>Shipping Address</th>
		</tr>
		<tr>
		<td>' . $order_data['billing_address']['first_name'] . '</td>
		<td>' . $order_data['shipping_address']['first_name'] . '</td>
		</tr>
		<tr>
		<td>' . $order_data['billing_address']['last_name'] . '</td>
		<td>' . $order_data['shipping_address']['last_name'] . '</td>
		</tr>
		<tr>
		<td>' . $order_data['billing_address']['address_1'] . '</td>
		<td>' . $order_data['shipping_address']['address_1'] . '</td>
		</tr>
		<tr>
		<td>' . $order_data['billing_address']['city'] . '</td>
		<td>' . $order_data['shipping_address']['city'] . '</td>
		</tr>
		<tr>
		<td>' . $order_data['billing_address']['state'] . '</td>
		<td>' . $order_data['shipping_address']['state'] . '</td>
		</tr>
		<tr>
		<td>' . $order_data['billing_address']['postcode'] . '</td>
		<td>' . $order_data['shipping_address']['postcode'] . '</td>
		</tr>
		<tr>
		<td>' . $order_data['billing_address']['country'] . '</td>
		<td>' . $order_data['shipping_address']['country'] . '</td>
		</tr>
		<tr>
		<td>' . $order_data['billing_address']['email'] . '</td>
		</tr>
		<tr>
		<td>' . $order_data['billing_address']['phone'] . '</td>
		</tr>
		</table>	
		</div>
		<div>
		<h4>
		Item Information</h4>
		<table>
		<tr>
		<th>Product Id</th>
		<th>Quantity</th>
		<th>Price</th>
		</tr>';
		foreach ($order_items as $key => $item) {
			$price    = $item['subtotal'] / $item['qty'];
			$message .= '<tr>
			<td>' . $item['productId'] . '</td>
			<td>' . $item['qty'] . '</td>
			<td>' . $price . '</td>			
			</tr>';
		}

		$message .= '</table>';


		wp_mail($admin_email, $subject, $message, $headers);
		/** 
			*Order failed  send hook.
		
			* @since 1.0.0
 
			**/
			do_action('tm_woocommerce_netsuite_order_failed', $addResponse, $order_data, $order_id, $order_items);
	}
}
