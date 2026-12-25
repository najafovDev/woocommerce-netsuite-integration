<?php
/**
 * WooCommerce dependency check for this plugin.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WC_Dependencies' ) ) {
	require_once __DIR__ . '/class-wc-dependencies.php';
}

if ( ! function_exists( 'is_woocommerce_active' ) ) {
	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	function is_woocommerce_active() {
		return WC_Dependencies::woocommerce_active_check();
	}
}
