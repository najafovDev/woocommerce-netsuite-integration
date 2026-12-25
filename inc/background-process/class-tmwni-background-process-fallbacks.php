<?php
/**
 * WooCommerce WP_Background_Process fallbacks when Action Scheduler is unavailable.
 *
 * Loads queue worker classes. Each worker lives in its own file for coding standards
 * (one object structure per file). Loaded only when {@see WP_Background_Process} is
 * available (WooCommerce libraries).
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-tmwni-product-sync-process.php';
require_once __DIR__ . '/class-tmwni-customer-sync-process.php';
require_once __DIR__ . '/class-add-netsuite-order.php';
require_once __DIR__ . '/class-add-netsuite-customer.php';
require_once __DIR__ . '/class-manually-update-inventory.php';
