<?php

defined( 'ABSPATH' ) || exit;


use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Plugin context singleton (settings + legacy service accessors).
 *
 * @return TMWNI_Plugin_Context
 */
function tmwni_plugin_context() {
	return TMWNI_Plugin_Context::instance();
}

/**
 * Merged plugin settings (use in new code instead of global $TMWNI_OPTIONS).
 *
 * @param bool $refresh When true, reload from the database (required at async job start).
 * @return array<string, mixed>
 */
function tmwni_options( $refresh = false ) {
	return tmwni_plugin_context()->options( $refresh );
}

/**
 * Reload settings for Action Scheduler / cron workers and sync legacy $GLOBALS.
 *
 * @return array<string, mixed>
 */
function tmwni_bootstrap_async_job() {
	return tmwni_plugin_context()->bootstrap_for_async_job();
}

/**
 * Returns the main plugin loader when bootstrapped.
 *
 * @return TMWNI_Loader|null
 */
function tmwni_loader() {
	return tmwni_plugin_context()->loader();
}

/**
 * Returns the inventory integration instance when registered globally.
 *
 * @return NS_Inventory|null
 */
function tmwni_inventory() {
	return tmwni_plugin_context()->inventory();
}

/**
 * Check if HPOS is enabled
 */
function tm_ns_is_hpos_enabled() {
	return (
		class_exists( OrderUtil::class ) &&
		OrderUtil::custom_orders_table_usage_is_enabled()
	);
}

/**
 * Read a single meta value from HPOS `wc_orders_meta` when `wc_get_order()` is unavailable or returns false.
 *
 * @param int    $order_id Order row id (same as URL `id=` on the HPOS order screen).
 * @param string $meta_key Meta key (e.g. ns_order_internal_id).
 * @return string|string[]|mixed Normalized scalar string when possible; empty string if missing.
 */
function tm_ns_get_order_meta_from_hpos_table( $order_id, $meta_key ) {
	global $wpdb;

	$order_id = absint( $order_id );
	if ( ! $order_id || '' === (string) $meta_key ) {
		return '';
	}

	$meta_table = $wpdb->prefix . 'wc_orders_meta';

	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $meta_table ) ) !== $meta_table ) {
		return '';
	}

	$order_exists = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT id FROM `{$wpdb->prefix}wc_orders` WHERE id = %d LIMIT 1",
			$order_id
		)
	);
	if ( ! $order_exists ) {
		return '';
	}

	$value = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT meta_value FROM `{$wpdb->prefix}wc_orders_meta` WHERE order_id = %d AND meta_key = %s ORDER BY id DESC LIMIT 1",
			$order_id,
			$meta_key
		)
	);

	if ( null === $value || '' === $value ) {
		return '';
	}

	return tm_ns_meta_value_to_scalar_string( $value );
}

/**
 * Safely normalize stored meta to a scalar string (no object instantiation on read).
 *
 * Uses unserialize( ..., [ 'allowed_classes' => false ] ) instead of maybe_unserialize(),
 * which can instantiate PHP objects before any type check (object-injection risk).
 *
 * @param mixed $value Raw meta_value from the database or order object.
 * @return string Scalar string or empty string when not a safe scalar.
 */
function tm_ns_meta_value_to_scalar_string( $value ) {
	if ( is_array( $value ) || is_object( $value ) ) {
		return '';
	}

	if ( is_bool( $value ) ) {
		return $value ? '1' : '0';
	}

	if ( is_int( $value ) || is_float( $value ) ) {
		return (string) $value;
	}

	if ( ! is_string( $value ) ) {
		return '';
	}

	if ( is_serialized( $value ) ) {
		$unserialized = @unserialize( $value, array( 'allowed_classes' => false ) );
		if ( false !== $unserialized || 'b:0;' === $value ) {
			$value = $unserialized;
		}
	}

	if ( is_array( $value ) || is_object( $value ) ) {
		return '';
	}

	if ( is_bool( $value ) ) {
		return $value ? '1' : '0';
	}

	if ( ! is_scalar( $value ) ) {
		return '';
	}

	return (string) $value;
}



/**
 * Get order meta (HPOS + non-HPOS compatible)
 */
function tm_ns_get_post_meta( $order_id, $meta_key ) {
	$order_id = absint( $order_id );
	if ( ! $order_id || '' === (string) $meta_key ) {
		return '';
	}

	// HPOS: read from the order object first, then wc_orders_meta, then legacy postmeta.
	if ( tm_ns_is_hpos_enabled() && function_exists( 'wc_get_order' ) ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$value = $order->get_meta( $meta_key, true );
			if ( '' !== $value && null !== $value ) {
				return $value;
			}
		}
		$hpos = tm_ns_get_order_meta_from_hpos_table( $order_id, $meta_key );
		if ( '' !== $hpos && null !== $hpos ) {
			return $hpos;
		}
		$legacy = get_post_meta( $order_id, $meta_key, true );
		if ( '' !== $legacy && null !== $legacy && false !== $legacy ) {
			return $legacy;
		}
		return '';
	}

	return get_post_meta( $order_id, $meta_key, true );
}

/**
 * Update order meta (HPOS + non-HPOS compatible)
 */
function tm_ns_update_post_meta( $order_id, $meta_key, $meta_value ) {

	$order_id = absint( $order_id );
	if ( ! $order_id || '' === (string) $meta_key ) {
		return;
	}

	if ( tm_ns_is_hpos_enabled() && function_exists( 'wc_get_order' ) ) {
		$order = wc_get_order( $order_id );

		if ( $order ) {
			$order->update_meta_data( $meta_key, $meta_value );
			$order->save();
			return;
		}
	}

	update_post_meta( $order_id, $meta_key, $meta_value );
}

/**
 * Delete order meta (HPOS + non-HPOS compatible)
 */
function tm_ns_delete_post_meta( $order_id, $meta_key ) {

	$order_id = absint( $order_id );
	if ( ! $order_id || '' === (string) $meta_key ) {
		return;
	}

	if ( tm_ns_is_hpos_enabled() && function_exists( 'wc_get_order' ) ) {
		$order = wc_get_order( $order_id );

		if ( $order ) {
			$order->delete_meta_data( $meta_key );
			$order->save();
			return;
		}
	}

	delete_post_meta( $order_id, $meta_key );
}

/**
 * Get post / order type
 */
function tm_ns_get_post_type( $post_id ) {

	if ( tm_ns_is_hpos_enabled() ) {
		return OrderUtil::get_order_type( $post_id );
	}

	return get_post_type( $post_id );
}

/**
 * Get mapped WooCommerce order data
 */
function tm_ns_get_order_data( WC_Order $order, array $mapping ) {

	$key      = $mapping['wc_field_key'] ?? '';
	$meta_key = '_' . $key;
	$value    = '';

	switch ( $key ) {
		case 'id':
			$value = $order->get_id();
			break;

		case 'woo_order_number':
			// Display order number (may differ from ID due to sequential order number plugins).
			$value = $order->get_order_number();
			break;

		case 'shipping_method':
			$value = $order->get_shipping_method();
			break;

		case 'cart_discount':
			$value = $order->get_discount_total();
			break;

		case 'cart_discount_tax':
			$value = $order->get_discount_tax();
			break;

		case 'customer_user':
			$value = $order->get_user_id();
			break;

		case 'order_tax':
			$value = $order->get_cart_tax();
			break;

		case 'order_shipping_tax':
			$value = $order->get_shipping_tax();
			break;

		case 'order_shipping':
			$value = $order->get_shipping_total();
			break;

		case 'order_total':
			$value = $order->get_subtotal();
			break;

		case 'memo':
		case 'customer_note':
			$value = $order->get_customer_note();
			break;

		case 'billing_full_name':
			$value = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
			break;

		case 'shipping_full_name':
			$value = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
			break;
	}

	// Meta fallback (HPOS + non-HPOS safe)
	if ( '' === $value || null === $value ) {
		$value = tm_ns_get_post_meta( $order->get_id(), $meta_key );
	}

	return $value;
}

/**
 * Add meta box with HPOS compatibility
 */
if ( ! function_exists( 'tmns_hpos_add_meta_box' ) ) {

	function tmns_hpos_add_meta_box( $id, $title, $callback, $screen, $context = 'advanced', $priority = 'default' ) {

		if ( tm_ns_is_hpos_enabled() ) {
			$screen = wc_get_page_screen_id( $screen );
		}

		add_meta_box(
			$id,
			$title,
			$callback,
			$screen,
			$context,
			$priority
		);
	}
}
/**
 * Get Unix timestamp for next midnight in the store timezone.
 * Used so daily crons run at midnight store time instead of peak hours.
 *
 * @return int Unix timestamp for next 00:00:00 in store timezone.
 */
function tmwni_get_next_midnight_store_timestamp() {
	$tz       = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( wp_timezone_string() );
	$now      = new DateTime( 'now', $tz );
	$midnight = clone $now;
	$midnight->setTime( 0, 0, 0 );
	if ( $midnight <= $now ) {
		$midnight->modify( '+1 day' );
	}
	return $midnight->getTimestamp();
}


/**
 * Get staggered first-run timestamp for daily crons so they don't all start at midnight.
 *
 * Example: first daily job at 00:00, next at 02:00, then 04:00, etc.
 * Uses store timezone and persists an offset index in an option so
 * different hooks get different slots.
 *
 * @param string $hook_name      Cron hook name (used for uniqueness & cache).
 * @param int    $interval_hours Gap between jobs in hours (default 2).
 * @return int  Unix timestamp for next run time.
 */
function tmwni_get_staggered_daily_timestamp( $hook_name, $interval_hours = 2 ) {
	if ( empty( $hook_name ) ) {
		return time();
	}

	$interval_hours = max( 1, (int) $interval_hours );
	$base_midnight  = tmwni_get_next_midnight_store_timestamp();

	// Global index for assigning slots.
	$option_key = 'tmwni_daily_cron_offset_index';
	$index      = (int) get_option( $option_key, 0 );

	// Per-hook offset index so each hook keeps its slot.
	$hook_offset_option = 'tmwni_daily_cron_offset_' . md5( $hook_name );
	$offset_index       = get_option( $hook_offset_option, null );

	if ( null === $offset_index ) {
		$offset_index = $index;
		update_option( $hook_offset_option, $offset_index, false );

		// Move global index forward, wrapping in 24h window.
		++$index;
		$max_slots = (int) floor( 24 / $interval_hours );
		if ( $index >= $max_slots ) {
			$index = 0;
		}
		update_option( $option_key, $index, false );
	}

	$offset_seconds = $offset_index * $interval_hours * HOUR_IN_SECONDS;
	return $base_midnight + $offset_seconds;
}

if ( ! function_exists( 'tmwni_schedule_plugin_cron' ) ) {

	/**
	 * Schedule or update a plugin cron event based on desired schedule.
	 *
	 * Behavior:
	 * 1. If the event does not exist, schedule it.
	 * 2. If it exists but the recurrence has changed, unschedule and reschedule.
	 * 3. If it exists and the recurrence is the same, do nothing.
	 *
	 * @param string $hook_name       The cron hook name (e.g. 'tm_ns_fetch_product').
	 * @param string $schedule        Recurrence key: use tmwni_map_stored_frequency_to_schedule_slug() so slugs match DB frequency (tmwni_hourly, tmwni_twicedaily, tmwni_daily).
	 * @param int    $first_timestamp Optional. When the first event should run. Defaults to now.
	 * @param array  $args            Optional. Args array passed to the cron callback.
	 *
	 * @return void
	 */
	function tmwni_schedule_plugin_cron( $hook_name, $schedule, $first_timestamp = 0, $args = array() ) {
		if ( empty( $hook_name ) || empty( $schedule ) ) {
			return;
		}

		if ( empty( $first_timestamp ) || ! is_int( $first_timestamp ) ) {
			$first_timestamp = time();
		}

		$event = wp_get_scheduled_event( $hook_name, $args );

		if ( false === $event ) {
			wp_schedule_event( $first_timestamp, $schedule, $hook_name, $args );
			return;
		}

		if ( isset( $event->schedule ) && $event->schedule !== $schedule ) {
			wp_unschedule_event( $event->timestamp, $hook_name, $args );
			wp_schedule_event( $first_timestamp, $schedule, $hook_name, $args );
		}
	}
}

/**
 * Cron schedule definitions for NetSuite sync hooks (appear in tools like WP Crontrol → Schedules).
 * Intervals match the frequency values saved in settings: hourly, twicedaily, daily.
 *
 * @return array<string, array{interval: int, display: string}>
 */
function tmwni_get_plugin_cron_schedule_definitions() {
	$definitions = array(
		'tmwni_hourly'     => array(
			'interval' => HOUR_IN_SECONDS,
			'display'  => __( 'NetSuite integration: hourly', 'netsuite-integration-for-woocommerce' ),
		),
		'tmwni_twicedaily' => array(
			'interval' => 12 * HOUR_IN_SECONDS,
			'display'  => __( 'NetSuite integration: twice daily', 'netsuite-integration-for-woocommerce' ),
		),
		'tmwni_daily'      => array(
			'interval' => DAY_IN_SECONDS,
			'display'  => __( 'NetSuite integration: daily', 'netsuite-integration-for-woocommerce' ),
		),
	);

	return apply_filters( 'tmwni_plugin_cron_schedule_definitions', $definitions );
}

/**
 * Register custom recurrence keys for wp_schedule_event (WP Crontrol → Schedules).
 *
 * @param array<string, array{interval: int, display: string}> $schedules Schedules.
 * @return array<string, array{interval: int, display: string}>
 */
function tmwni_register_cron_schedules( $schedules ) {
	if ( ! is_array( $schedules ) ) {
		$schedules = array();
	}
	foreach ( tmwni_get_plugin_cron_schedule_definitions() as $slug => $def ) {
		if ( ! is_array( $def ) || empty( $def['interval'] ) ) {
			continue;
		}
		$schedules[ $slug ] = array(
			'interval' => (int) $def['interval'],
			'display'  => isset( $def['display'] ) ? (string) $def['display'] : $slug,
		);
	}
	return $schedules;
}
add_filter( 'cron_schedules', 'tmwni_register_cron_schedules', 20 );

/**
 * Map a frequency string from plugin settings (DB) to a registered cron schedule slug.
 *
 * Settings store: hourly | twicedaily | daily (same as admin dropdown values).
 *
 * @param string $frequency Raw value from options.
 * @return string Recurrence key passed to wp_schedule_event().
 */
function tmwni_map_stored_frequency_to_schedule_slug( $frequency ) {
	$frequency = strtolower( trim( (string) $frequency ) );

	$map = array(
		'hourly'           => 'tmwni_hourly',
		'twicedaily'       => 'tmwni_twicedaily',
		'daily'            => 'tmwni_daily',
		'tmwni_hourly'     => 'tmwni_hourly',
		'tmwni_twicedaily' => 'tmwni_twicedaily',
		'tmwni_daily'      => 'tmwni_daily',
	);

	if ( isset( $map[ $frequency ] ) ) {
		return $map[ $frequency ];
	}

	/**
	 * Allow custom DB frequency values to map to a schedule slug (must be registered on `cron_schedules`).
	 *
	 * @param string $default   Default slug if unknown.
	 * @param string $frequency Sanitized frequency from settings.
	 */
	return apply_filters( 'tmwni_map_frequency_to_cron_schedule', 'tmwni_hourly', $frequency );
}

/**
 * Interval in seconds for Action Scheduler recurring actions (MYOB-style), from saved frequency.
 *
 * @param string $frequency hourly|twicedaily|daily or tmwni_* slug key via map.
 * @return int Seconds, minimum 60.
 */
function tmwni_get_interval_seconds_for_stored_frequency( $frequency ) {
	$slug      = tmwni_map_stored_frequency_to_schedule_slug( $frequency );
	$schedules = wp_get_schedules();
	if ( isset( $schedules[ $slug ]['interval'] ) ) {
		return max( 60, (int) $schedules[ $slug ]['interval'] );
	}
	return HOUR_IN_SECONDS;
}

/**
 * Whether to load the Zoho SalesIQ widget (skipped in QIT / headless automation).
 *
 * @return bool
 */
function tmwni_should_enqueue_zoho_salesiq() {
	// Off unless the merchant turns it on. This loads third-party JavaScript
	// onto the one screen that holds the NetSuite credentials and the wp_rest
	// nonce, so it is not something to enable on a merchant's behalf — and a
	// support convenience for us is not a reason to put a script we do not
	// control next to their secrets.
	if ( ! apply_filters( 'tmwni_enqueue_zoho_salesiq', (bool) get_option( 'tmwni_support_chat_enabled', false ) ) ) {
		return false;
	}

	if ( getenv( 'QIT' ) || getenv( 'QIT_TEST' ) ) {
		return false;
	}

	$ua = '';
	if ( isset( $_SERVER['HTTP_USER_AGENT'] ) ) {
		$ua = strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) );
	}
	$automation_markers = array( 'headlesschrome', 'playwright', 'puppeteer', 'phantomjs' );

	foreach ( $automation_markers as $marker ) {
		if ( str_contains( $ua, $marker ) ) {
			return false;
		}
	}

	return true;
}

/**
 * Enqueue Zoho SalesIQ chat widget only on this plugin's admin screens.
 *
 * Uses admin_enqueue_scripts so it does not affect front-end pages
 * or other admin screens.
 */
function tmwni_enqueue_zoho_salesiq_admin( $hook ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check to decide whether to enqueue a script, not a form submission.
	$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'tmwni' !== $page || ! tmwni_should_enqueue_zoho_salesiq() ) {
		return;
	}
	wp_enqueue_script(
		'tmwni-zoho-salesiq',
		// release-check: allow -- Zoho SalesIQ public widget id, not a secret.
		'https://salesiq.zohopublic.in/widget?wc=siqbd0fb293ea018cb26292edffe2d11b48117525ffc989124701cf21f602bc5c74',
		array(),
		null,
		true
	);
}
add_action( 'admin_enqueue_scripts', 'tmwni_enqueue_zoho_salesiq_admin', 20 );

/**
 * Convert a plugin log MySQL datetime to a Unix timestamp for display in the store timezone.
 *
 * Log tables use MySQL TIMESTAMP (UTC in DB); WooCommerce order screens use wp_date / wc_format_datetime.
 *
 * @param string $mysql_datetime Datetime string from tm_woo_netsuite_* tables.
 * @return int Unix timestamp, or 0 if parsing fails.
 */
function tmwni_log_datetime_to_timestamp( $mysql_datetime ) {
	if ( empty( $mysql_datetime ) ) {
		return 0;
	}

	$ts = (int) get_date_from_gmt( $mysql_datetime, 'U' );
	if ( $ts <= 0 ) {
		$ts = (int) strtotime( $mysql_datetime );
	}

	/**
	 * Filter the timestamp used when formatting plugin log datetimes.
	 *
	 * @param int    $ts             Parsed Unix timestamp.
	 * @param string $mysql_datetime Original DB value.
	 */
	return (int) apply_filters( 'tmwni_log_datetime_timestamp', $ts, $mysql_datetime );
}

/**
 * Format a plugin log datetime using WordPress date/time formats and store timezone.
 *
 * @param string      $mysql_datetime Datetime from log tables.
 * @param string|null $format         Optional PHP date format; defaults to site date + time formats.
 * @return string
 */
function tmwni_format_log_datetime( $mysql_datetime, $format = null ) {
	$ts = tmwni_log_datetime_to_timestamp( $mysql_datetime );
	if ( $ts <= 0 ) {
		return (string) $mysql_datetime;
	}

	if ( null === $format ) {
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
	}

	return wp_date( $format, $ts, wp_timezone() );
}

/**
 * ISO 8601 datetime in the store timezone (for React / JSON APIs).
 *
 * @param string $mysql_datetime Datetime from log tables.
 * @return string
 */
function tmwni_log_datetime_to_iso8601( $mysql_datetime ) {
	$ts = tmwni_log_datetime_to_timestamp( $mysql_datetime );
	if ( $ts <= 0 ) {
		return (string) $mysql_datetime;
	}

	return wp_date( 'c', $ts, wp_timezone() );
}
