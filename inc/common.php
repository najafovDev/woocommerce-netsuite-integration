<?php

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Utilities\OrderUtil;

class CommonIntegrationFunctions {
	/**
	 * Handling API response for ADD operations
	 */
	public function handleAPIAddResponse( $response, $object ) {
		if (!$response->writeResponse->status->isSuccess) {
			$error_msg  = ucfirst($object) . ' Add operation failed for WooCommerce ' . $object . ', ID = ' . $this->object_id . '. ';
			$error_msg .= 'Error Message : ' . $response->writeResponse->status->statusDetail[0]->message;

			$this->handleLog(0, $this->object_id, $object, $error_msg);
			if ('order-add' == $object || 'order-update' == $object) {
				$this->netsuiteAutoSyncOrderStatus(0, $this->object_id, 'order Add', $error_msg, 'Failed', '');
			}
			return 0;
		} else {
			$internalId = $response->writeResponse->baseRef->internalId;
			$error_msg  = '';
			if ('order-add' == $object || 'order-update' == $object) {
			$this->netsuiteAutoSyncOrderStatus(1, $this->object_id, 'order Add', $error_msg, 'Success', $response->writeResponse->baseRef->internalId);
			}
			$this->handleLog(1, $this->object_id, $object);

			

			return $internalId;
		}
	}
	 //Handling API "update operation" response 
	public function handleAPIUpdateResponse( $response, $object ) {
		
		if (!$response->writeResponse->status->isSuccess) {
			$error_msg  = ( $object ) . ' Update operation failed for WooCommerce ' . $object . ', ID = ' . $this->object_id . '. ';
			$error_msg .= 'Error Message : ' . $response->writeResponse->status->statusDetail[0]->message;

			$this->handleLog(0, $this->object_id, $object, $error_msg);

			return 0;
		} else {
			$this->handleLog(1, $this->object_id, $object);
			return $response->writeResponse->baseRef->internalId;
		}
	}

	/**
	 * Handling API response for search operations
	 */
	public function handleAPISearchResponse( $response, $object, $search_keyword = '' ) {
		if (!$response->searchResult->status->isSuccess) {
			$error_msg = "'" . ucfirst($object) . " Search' operation failed for WooCommerce " . $object . ', ID = ' . $this->object_id . '. ';
			if (!empty($search_keyword)) {
				$error_msg .= 'Search Keyword:' . $search_keyword;
			}

			$error_msg .= 'Error Message : ' . $response->writeResponse->status->statusDetail[0]->message;

			$this->handleLog(0, $this->object_id, $object, $error_msg);
		} elseif (0 == $response->searchResult->totalRecords) {
				$error_msg = "'" . ucfirst($object) . " Search' operation returned no results for WooCommerce " . $object . ', ID = ' . $this->object_id . '. ';
			if (!empty($search_keyword)) {
				$error_msg .= 'Search Keyword:' . $search_keyword;
			}
				$this->handleLog(1, $this->object_id, $object, $error_msg);
				
				return 0;
		} else {
			$this->handleLog(1, $this->object_id, $object);
				
			return $response->searchResult->recordList->record[0]->internalId;
		}
	}

	public function handleLog( $status, $object_id, $object, $error = '' ) {
		$this->writeLogtoDB($status, $object_id, $object, $error);
		if (0 == $status) {
			$this->logNetsuiteApiError($error);
		}
	}

	public function writeLogtoDB( $status, $object_id, $object, $error = '' ) {
		global $wpdb;
		// Cast at the boundary: woo_object_id is an INT column, and MySQL either
		// zeroes a non-numeric value or refuses the whole row depending on
		// sql_mode. Refusing the row loses the log entry, which is how a failed
		// sync became indistinguishable from one that never ran.
		$query_array          = array(
			'status'        => $status,
			'woo_object_id' => is_numeric( $object_id ) ? (int) $object_id : 0,
			'operation'     => $object,
		);
		$query_array['notes'] = $error;
		$wpdb->insert($wpdb->prefix . 'tm_woo_netsuite_logs', $query_array);
		return false;
	}
	public function get_distinct_meta_values( string $table, string $meta_key ): array {
		global $wpdb;

		$allowed_tables = array( 'usermeta', 'postmeta', 'wc_orders_meta' );
		if ( ! in_array( $table, $allowed_tables, true ) ) {
			return array();
		}

		if ( 'usermeta' === $table ) {
			$results = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT meta_value FROM `{$wpdb->prefix}usermeta` WHERE meta_key = %s",
					$meta_key
				)
			);
		} elseif ( 'postmeta' === $table ) {
			$results = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT meta_value FROM `{$wpdb->prefix}postmeta` WHERE meta_key = %s",
					$meta_key
				)
			);
		} else {
			$results = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT meta_value FROM `{$wpdb->prefix}wc_orders_meta` WHERE meta_key = %s",
					$meta_key
				)
			);
		}

		return array_filter( $results );
	}

	/**
	 * Get dashboard statistics (customers synced, orders synced, inventory last updated)
	 * Shared method to avoid code duplication
	 * 
	 * @return array Array with keys: customers_synced, orders_synced, inventory_last_updated
	 */
	public function get_dashboard_stats(): array {
		// Ensure TMWNI_Settings class is loaded
		if (!class_exists('TMWNI_Settings')) {
			require_once TMWNI_DIR . 'inc/tmwni-settings.php';
		}

		// Get customer sync count
		$customer_sync       = $this->get_distinct_meta_values('usermeta', TMWNI_Settings::$ns_customer_id);
		$customer_sync_count = count($customer_sync);
		
		$guest_customer_sync       = $this->get_distinct_meta_values('postmeta', TMWNI_Settings::$ns_guest_customer_id);
		$guest_customer_sync_count = count($guest_customer_sync);
		
		$customers_synced = $customer_sync_count + $guest_customer_sync_count;
		
		// Get order sync count
		if (class_exists(\Automattic\WooCommerce\Utilities\OrderUtil::class) && OrderUtil::custom_orders_table_usage_is_enabled()) {
			$order_sync = $this->get_distinct_meta_values('wc_orders_meta', TMWNI_Settings::$ns_order_id);
		} else {
			$order_sync = $this->get_distinct_meta_values('postmeta', TMWNI_Settings::$ns_order_id);
		}
		$orders_synced = count($order_sync);
		
		// Get inventory last updated time
		$inventory_last_updated = get_option('ns_woo_inventory_update', '');
		$inventory_last_updated = $inventory_last_updated ? $inventory_last_updated : 'Never';

		return [
			'customers_synced' => $customers_synced,
			'orders_synced' => $orders_synced,
			'inventory_last_updated' => $inventory_last_updated
		];
	}
	
	/**
	 * API Error logging function (WooCommerce logger; WC 8.6+ compatible).
	 */
	public function logNetsuiteApiError( $error ) {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		$message = is_string( $error ) ? $error : wp_json_encode( $error );
		if ( ! is_string( $message ) || '' === $message ) {
			$message = 'Unknown error';
		}

		wc_get_logger()->error( $message, array( 'source' => 'netsuite-integration' ) );
	}

	//order sync logs
	public function netsuiteAutoSyncOrderStatus( $status, $object_id, $object, $error, $ns_status, $ns_order_internal_id ) {
		global $wpdb;
		$wpdb->netsuite_order_logs = $wpdb->prefix . 'tm_woo_netsuite_auto_sync_order_status';

		// Only real WooCommerce order IDs belong in the dashboard order table. Some
		// helpers (e.g. the customer deposit) set object_id to a non-numeric token
		// like 'CustomerDeposite'; without this guard that casts to 0 and every such
		// order collapses into a single bogus "#0" dashboard row.
		$object_id = (int) $object_id;
		if ( $object_id <= 0 ) {
			return false;
		}

		$order_data_logs = $wpdb->get_results($wpdb->prepare("SELECT DISTINCT id FROM {$wpdb->netsuite_order_logs} WHERE woo_object_id = %d", $object_id));
 
		$query_array = array( 'operation' => $object, 'status' => $status, 'ns_order_internal_id' => $ns_order_internal_id, 'woo_object_id' => $object_id, 'ns_order_status'=>$ns_status );
		
		$query_array['notes'] = $error;
		
		if (empty($order_data_logs)) {
			$wpdb->insert($wpdb->netsuite_order_logs, $query_array);
		} else {
			$r = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->netsuite_order_logs} SET notes = %s, ns_order_status = %s,ns_order_internal_id=%d WHERE woo_object_id = %d", $error, $ns_status, $ns_order_internal_id , $object_id) );


		}
		return false;
	}

	

	/**
	 * Every NetSuite order id this store has recorded.
	 *
	 * Reads whichever meta table WooCommerce is actually using: with HPOS on,
	 * order meta lives in wc_orders_meta, not postmeta.
	 *
	 * @return array
	 */
	public function getNetsuiteOrderSync() {
		global $wpdb;

		if ( class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() ) {
			return $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DISTINCT meta_value FROM `{$wpdb->prefix}wc_orders_meta` WHERE meta_key = %s",
					TMWNI_Settings::$ns_order_id
				),
				OBJECT
			);
		}

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT meta_value FROM `{$wpdb->postmeta}` WHERE meta_key = %s",
				TMWNI_Settings::$ns_order_id
			),
			OBJECT
		);
	}

	public function getOrderSyncLogs() {
		global $wpdb;
		$table                     = $wpdb->prefix . 'tm_woo_netsuite_auto_sync_order_status';
		$wpdb->netsuite_order_logs = $table;

		return $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM `' . esc_sql( $table ) . '`' )
		);
	}

	public function getOrderLogByOrderId( $order_id ) {
		global $wpdb;
		$wpdb->netsuite_order_logs = $wpdb->prefix . 'tm_woo_netsuite_auto_sync_order_status';
		$order_sync_log            = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `{$wpdb->netsuite_order_logs}` WHERE woo_object_id = %d",
				$order_id
			)
		);

		return $order_sync_log; 
	}

	public static function get_post_id_by_meta_key_and_value( $key, $value ) {
		global $wpdb;

		$meta = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id FROM `{$wpdb->postmeta}` WHERE meta_key = %s AND meta_value = %s LIMIT 1",
				$key,
				$value
			)
		);

		if ( is_array( $meta ) && ! empty( $meta ) && isset( $meta[0] ) ) {
			$meta = $meta[0];
		}
		if ( is_object( $meta ) ) {
			return (int) $meta->post_id;
		}

		return false;
	}
}
