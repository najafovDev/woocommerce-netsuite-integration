<?php

defined( 'ABSPATH' ) || exit;

/**
 * NetSuite ↔ WooCommerce order refunds (Return Authorizations).
 *
 * Fetches Return Authorizations from NetSuite via the Node.js connector server
 * and syncs them back to WooCommerce refunds.
 */
class OrderRefund extends CommonIntegrationFunctions {

	/**
	 * True while this class is creating a WooCommerce refund from NetSuite.
	 *
	 * Woocommerce_order_refunded fires inside wc_create_refund(), before the
	 * new refund can be marked as imported, so a persistent tag alone cannot
	 * stop the push: by the time it could be written the push has already run.
	 * This closes that window; the tag below covers everything afterwards.
	 *
	 * @var bool
	 */
	public static $importing = false;

	/**
	 * Return Authorizations this order has already exchanged with NetSuite.
	 *
	 * Covers both directions deliberately. An RA this plugin raised from a
	 * WooCommerce refund must not then be pulled back in as a new refund, and
	 * an RA already imported must not be imported twice.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array<string, true> RA internal IDs as keys.
	 */
	public static function known_ra_ids( $order_id ): array {
		$raw  = tm_ns_get_post_meta( (int) $order_id, TMWNI_Settings::$ns_refund_ra_ids, true );
		$list = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : array();
		$out  = array();

		if ( is_array( $list ) ) {
			foreach ( $list as $id ) {
				$id = trim( (string) $id );
				if ( '' !== $id ) {
					$out[ $id ] = true;
				}
			}
		}

		// Sites that imported or pushed before this list existed have one ID in
		// the old single-value key. Honouring it stops the first run after the
		// upgrade re-importing the refund they already have.
		$legacy = tm_ns_get_post_meta( (int) $order_id, TMWNI_Settings::$ns_order_refund_internal_id, true );
		$legacy = is_scalar( $legacy ) ? trim( (string) $legacy ) : '';
		if ( '' !== $legacy ) {
			$out[ $legacy ] = true;
		}

		return $out;
	}

	/**
	 * Record that this order and this Return Authorization are now linked.
	 *
	 * @param int    $order_id WooCommerce order ID.
	 * @param string $ra_id    NetSuite Return Authorization internal ID.
	 * @return void
	 */
	public static function remember_ra_id( $order_id, $ra_id ): void {
		$ra_id = trim( (string) $ra_id );
		if ( '' === $ra_id ) {
			return;
		}

		$known           = self::known_ra_ids( $order_id );
		$known[ $ra_id ] = true;

		tm_ns_update_post_meta(
			(int) $order_id,
			TMWNI_Settings::$ns_refund_ra_ids,
			wp_json_encode( array_keys( $known ) )
		);
	}


	/**
	 * Current WooCommerce order ID context.
	 *
	 * @var int
	 */
	protected $order_id;

	public function __construct() {}

	/* -------------------------------------------------------------------------
	 * FETCH RETURN AUTHORIZATIONS FROM NETSUITE → CREATE WOO REFUNDS
	 * ---------------------------------------------------------------------- */

	public static function fetch_ns_refunds() {

		if ( TMWNI_Settings::is_soap_mode() ) {
			self::fetch_ns_refunds_soap();
			return;
		}

		global $TMWNI_OPTIONS;

		// See the SOAP branch: a return is usually raised against an order that
		// has already shipped, so 'processing' alone never found it.
		$statuses = apply_filters(
			'tm_ns_refund_fetch_order_statuses',
			array( 'processing', 'completed' )
		);

		$args = array(
			'type'       => 'shop_order',
			'status'     => $statuses,
			'limit'      => 1000,
			'return'     => 'ids',
			'meta_query' => array(
				'relation' => 'OR',
				array(
					'key'     => 'ns_order_internal_id',
					'compare' => 'EXISTS',
				),
				array(
					'key'     => 'ns_cash_sale_internal_id',
					'compare' => 'EXISTS',
				),
			),
		);

		try {
			$order_ids = wc_get_orders( $args );
		} catch ( \Throwable $e ) {
			self::log_refund_error( 'fetch_ns_refunds: wc_get_orders failed — ' . $e->getMessage() );
			return;
		}

		$ns_to_wc = array();
		foreach ( (array) $order_ids as $order_id ) {
			// The meta_query above also matches cash-sale orders (which only carry
			// ns_cash_sale_internal_id, not ns_order_internal_id) — check both, or
			// every cash-sale order is silently dropped here despite being fetched.
			$ns_id = tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_order_id );
			if ( ! $ns_id ) {
				$ns_id = tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_cash_sale_id );
			}
			if ( $ns_id ) {
				$ns_to_wc[ (string) $ns_id ] = (int) $order_id;
			}
		}

		if ( empty( $ns_to_wc ) ) {
			return;
		}

		$status = ( ! empty( $TMWNI_OPTIONS['ns_order_refund_status'] ) )
			? $TMWNI_OPTIONS['ns_order_refund_status']
			: 'All';

		$api_client = new TMWNI_API_Client();
		$items      = array();

		// Sent in batches, because every NetSuite order ID goes into the QUERY
		// STRING and the whole request line has to fit inside the web server's
		// limit.
		//
		// Apache's default LimitRequestLine is 8190 bytes, and the route plus
		// `status` leaves roughly 8,120 for the IDs. At 8-digit internal IDs
		// plus a comma that is about 900 orders — past which the server answers
		// 414 Request-URI Too Long with an HTML error page, before the request
		// ever reaches the connector. The merchant sees
		// "fetch_ns_refunds: connector request failed" with raw HTML in it, and
		// because the order count only ever grows, refund pulls stay broken
		// from then on. Seen in production on a store with ~1,000 synced
		// orders; the 1000-order cap above is no protection, it is the cause.
		//
		// Batching rather than POSTing the IDs: this needs no connector change,
		// so it also fixes sites running an older connector.
		//
		// @since 2.6.2
		$batch_size = (int) apply_filters( 'tmwni_refund_fetch_batch_size', 200 );
		$batch_size = max( 1, min( 500, $batch_size ) );

		foreach ( array_chunk( array_keys( $ns_to_wc ), $batch_size ) as $index => $batch ) {
			$result = $api_client->get(
				'/api/orders/ns-refunds',
				array(
					'ns_order_ids' => implode( ',', $batch ),
					'status'       => $status,
				)
			);

			if ( false === $result ) {
				// Log and carry on. One failed batch used to mean no refunds at
				// all were pulled; the rest of the orders are still worth
				// checking, and the log says exactly which slice was missed.
				self::log_refund_error(
					sprintf(
						'fetch_ns_refunds: connector request failed for orders %d-%d of %d — %s',
						( $index * $batch_size ) + 1,
						( $index * $batch_size ) + count( $batch ),
						count( $ns_to_wc ),
						$api_client->last_error ? $api_client->last_error : 'unknown error'
					)
				);
				continue;
			}

			if ( ! empty( $result['items'] ) && is_array( $result['items'] ) ) {
				foreach ( $result['items'] as $row ) {
					$items[] = $row;
				}
			}
		}

		if ( empty( $items ) ) {
			return;
		}

		// Group SuiteQL rows by ra_id so each Return Authorization is processed once.
		$by_ra = array();
		foreach ( $items as $row ) {
			$ra_id       = (string) ( $row['ra_id'] ?? '' );
			$ns_order_id = (string) ( $row['ns_order_id'] ?? '' );
			if ( ! $ra_id || ! $ns_order_id ) {
				continue;
			}
			if ( ! isset( $by_ra[ $ra_id ] ) ) {
				$by_ra[ $ra_id ] = array(
					'ns_order_id' => $ns_order_id,
					'rows'        => array(),
				);
			}
			$by_ra[ $ra_id ]['rows'][] = $row;
		}

		foreach ( $by_ra as $ra_id => $group ) {
			$ns_order_id = $group['ns_order_id'];
			if ( ! isset( $ns_to_wc[ $ns_order_id ] ) ) {
				continue;
			}
			$wc_order_id = $ns_to_wc[ $ns_order_id ];
			self::processWooRefund( $wc_order_id, $ra_id, $group['rows'] );
		}
	}

	/* -------------------------------------------------------------------------
	 * PROCESS WOOCOMMERCE REFUND
	 * ---------------------------------------------------------------------- */

	/**
	 * Apply one Return Authorization's line items as a WooCommerce refund.
	 *
	 * @param int    $order_id   WooCommerce order ID.
	 * @param string $ns_refund_id  NetSuite Return Authorization internal ID.
	 * @param array  $rows       SuiteQL rows for this RA (item_id, quantity, amount, taxamount).
	 */
	protected static function processWooRefund( $order_id, $ns_refund_id, $rows ) {

		$order_id     = absint( $order_id );
		$ns_refund_id = is_scalar( $ns_refund_id ) ? (string) $ns_refund_id : '';
		if ( ! $order_id || '' === $ns_refund_id ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$line_items = array();
		$total      = 0;

		foreach ( $rows as $row ) {
			$ns_item_id = (string) ( $row['item_id'] ?? '' );
			if ( ! $ns_item_id ) {
				continue;
			}

			$product_id = self::get_post_id_by_meta_key_and_value(
				TMWNI_Settings::$ns_product_id,
				$ns_item_id
			);

			if ( ! $product_id ) {
				continue;
			}

			foreach ( $order->get_items() as $order_item_id => $order_item ) {
				// Match the variation OR the parent.
				//
				// A variation line's get_product_id() returns the PARENT, so
				// comparing only that could never be true when the NetSuite item
				// maps to the variation — no line matched and the refund was
				// silently not created. Comparing only the variation would break
				// the opposite case, where the parent carries the NetSuite ID.
				// Both mappings exist in the wild, so both are accepted.
				$line_ids = array( (int) $order_item->get_product_id() );
				if ( method_exists( $order_item, 'get_variation_id' ) && $order_item->get_variation_id() ) {
					$line_ids[] = (int) $order_item->get_variation_id();
				}

				if ( in_array( (int) $product_id, $line_ids, true ) ) {
					$line_items[ $order_item_id ] = array(
						'qty'          => absint( $row['quantity'] ?? 0 ),
						'refund_total' => abs( (float) ( $row['amount'] ?? 0 ) ),
						'refund_tax'   => abs( (float) ( $row['taxamount'] ?? 0 ) ),
					);
					$total                       += abs( (float) ( $row['amount'] ?? 0 ) );
				}
			}
		}

		// Already seen, in either direction: either we imported it before, or we
		// raised it ourselves from a WooCommerce refund. Importing again would
		// create a second refund for the same money.
		if ( isset( self::known_ra_ids( $order_id )[ $ns_refund_id ] ) ) {
			return;
		}

		if ( $total > 0 && ! empty( $line_items ) ) {
			self::$importing = true;

			$refund = wc_create_refund(
				array(
					'order_id'       => $order->get_id(),
					'amount'         => $total,
					'reason'         => 'NetSuite Refund',
					'line_items'     => $line_items,
					'refund_payment' => false,
				)
			);

			self::$importing = false;

			if ( ! is_wp_error( $refund ) ) {
				// Kept for anything still reading the old single-value key.
				tm_ns_update_post_meta(
					$order_id,
					TMWNI_Settings::$ns_order_refund_internal_id,
					$ns_refund_id
				);

				self::remember_ra_id( $order_id, $ns_refund_id );

				// Durable counterpart to the $importing flag: a later push —
				// a retry, a queued job, a manual re-sync — still sees that
				// this refund came from NetSuite and leaves it alone.
				if ( $refund instanceof WC_Order_Refund ) {
					$refund->update_meta_data( TMWNI_Settings::$ns_refund_from_netsuite, 1 );
					$refund->save();
				}
			}
		}
	}

	/* -------------------------------------------------------------------------
	 * SOAP mode: legacy direct-to-NetSuite refund fetch (restored from HEAD).
	 * Builds the same { item_id, quantity, amount, taxamount } row shape the
	 * REST branch's SuiteQL rows use, then calls the shared processWooRefund().
	 * ---------------------------------------------------------------------- */

	private static function fetch_ns_refunds_soap() {
		global $TMWNI_OPTIONS;

		// Completed as well as processing. A return is usually raised against
		// an order that has already shipped, and polling only 'processing' meant
		// those Return Authorizations were never looked for — the pull appeared
		// to do nothing at all on a site whose orders complete promptly.
		$statuses = apply_filters(
			'tm_ns_refund_fetch_order_statuses',
			array( 'processing', 'completed' )
		);

		$args = array(
			'type'       => 'shop_order',
			'status'     => $statuses,
			'limit'      => 1000,
			'return'     => 'ids',
			'meta_query' => array(
				'relation' => 'OR',
				array(
					'key'     => 'ns_order_internal_id',
					'compare' => 'EXISTS',
				),
				array(
					'key'     => 'ns_cash_sale_internal_id',
					'compare' => 'EXISTS',
				),
			),
		);

		$order_map = array();
		$ns_ids    = array();

		try {
			$order_ids = wc_get_orders( $args );
			if ( ! empty( $order_ids ) ) {
				foreach ( $order_ids as $order_id ) {
					// The meta_query above also matches cash-sale orders (which only
					// carry ns_cash_sale_internal_id, not ns_order_internal_id) — check
					// both, or every cash-sale order is silently dropped here.
					$ns_id = tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_order_id );
					if ( ! $ns_id ) {
						$ns_id = tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_cash_sale_id );
					}
					if ( $ns_id ) {
						$ref                          = new \NetSuite\Classes\RecordRef();
						$ref->internalId              = $ns_id;
						$ns_ids[]                     = $ref;
						$order_map[ (string) $ns_id ] = (int) $order_id;
					}
				}
			}
		} catch ( \Throwable $e ) {
			self::log_refund_error( 'fetch_ns_refunds_soap: wc_get_orders failed — ' . $e->getMessage() );
			return;
		}

		if ( empty( $ns_ids ) ) {
			return;
		}

		$search              = new \NetSuite\Classes\TransactionSearchBasic();
		$search->createdFrom = self::multiSelect( $ns_ids );
		$search->recordType  = self::stringField( 'returnAuthorization' );

		if (
			! empty( $TMWNI_OPTIONS['ns_order_refund_status'] ) &&
			'All' !== $TMWNI_OPTIONS['ns_order_refund_status']
		) {
			$search->status = self::enumField( $TMWNI_OPTIONS['ns_order_refund_status'] );
		}

		$request               = new \NetSuite\Classes\SearchRequest();
		$request->searchRecord = $search;

		try {
			if ( ! class_exists( 'SOAPClient', false ) ) {
				self::log_refund_error( 'fetch_ns_refunds_soap: PHP SOAP extension not available.' );
				return;
			}
			$service  = new \NetSuite\NetSuiteService();
			$response = $service->search( $request );

			if ( empty( $response->searchResult->status->isSuccess ) ) {
				$detail = $response->searchResult->status->statusDetail[0]->message ?? 'unknown reason';
				self::log_refund_error( 'fetch_ns_refunds_soap: search returned failure — ' . $detail );
				return;
			}

			$records = $response->searchResult->recordList->record ?? null;
			if ( empty( $records ) ) {
				return;
			}
			if ( ! is_array( $records ) ) {
				$records = array( $records );
			}

			foreach ( $records as $record ) {
				if ( ! is_object( $record ) || empty( $record->createdFrom->internalId ) || empty( $record->internalId ) ) {
					continue;
				}
				$ns_order_id = (string) $record->createdFrom->internalId;

				if ( isset( $order_map[ $ns_order_id ] ) ) {
					self::process_return_authorization_soap(
						(int) $order_map[ $ns_order_id ],
						(string) $record->internalId
					);
				}
			}
		} catch ( \Throwable $e ) {
			self::log_refund_error( 'fetch_ns_refunds_soap: SOAP search failed — ' . $e->getMessage() );
			return;
		}
	}

	/**
	 * Log a refund-fetch failure so it's diagnosable — the recurring cron runs
	 * silently otherwise, and every failure path here used to just `return`.
	 *
	 * @param string $message
	 */
	private static function log_refund_error( string $message ): void {
		error_log( '[TMWNI] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound
		// '0' is the failure status the log table and the Logs screen understand;
		// 'error' matched neither the Success nor the Failed filter, so these
		// rows were written and then could not be found.
		TMWNI_Settings::write_log_to_db( '0', 0, 'refund_fetch', $message );
	}

	/**
	 * SOAP mode: fetch one Return Authorization's line items and adapt them
	 * into the shared processWooRefund() row shape.
	 */
	private static function process_return_authorization_soap( $order_id, $ns_refund_id ) {
		$record = self::getReturnAuthorization( $ns_refund_id );
		if ( ! $record ) {
			return;
		}

		$items = self::getReturnItems( $record );
		if ( empty( $items ) ) {
			return;
		}
		if ( ! is_array( $items ) ) {
			$items = array( $items );
		}

		$rows = array();
		foreach ( $items as $item ) {
			if ( empty( $item->item->internalId ) ) {
				continue;
			}
			$rows[] = array(
				'item_id'   => (string) $item->item->internalId,
				'quantity'  => $item->quantity ?? 0,
				'amount'    => $item->amount ?? 0,
				'taxamount' => $item->taxAmount ?? 0,
			);
		}

		if ( ! empty( $rows ) ) {
			self::processWooRefund( $order_id, $ns_refund_id, $rows );
		}
	}

	protected static function getReturnAuthorization( $id ) {
		$request                      = new \NetSuite\Classes\GetRequest();
		$request->baseRef             = new \NetSuite\Classes\RecordRef();
		$request->baseRef->internalId = $id;
		$request->baseRef->type       = 'returnAuthorization';

		try {
			if ( ! class_exists( 'SOAPClient', false ) ) {
				return null;
			}
			$service  = new \NetSuite\NetSuiteService();
			$response = $service->get( $request );
			return $response->readResponse->record ?? null;
		} catch ( \SoapFault $e ) {
			return null;
		}
	}

	protected static function getReturnItems( $record ) {
		return $record->itemList->item ?? array();
	}

	protected static function multiSelect( $values ) {
		$field              = new \NetSuite\Classes\SearchMultiSelectField();
		$field->operator    = 'anyOf';
		$field->searchValue = $values;
		return $field;
	}

	protected static function stringField( $value ) {
		$field              = new \NetSuite\Classes\SearchStringField();
		$field->operator    = 'is';
		$field->searchValue = $value;
		return $field;
	}

	protected static function enumField( $value ) {
		$field              = new \NetSuite\Classes\SearchEnumMultiSelectField();
		$field->operator    = 'anyOf';
		$field->searchValue = $value;
		return $field;
	}

	/* -------------------------------------------------------------------------
	 * HELPERS
	 * ---------------------------------------------------------------------- */

	protected function buildRefundItems( $items, $refund = null ) {
		return array();
	}
}
