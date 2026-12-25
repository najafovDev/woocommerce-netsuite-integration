=== NetSuite Integration for WooCommerce ===
Contributors: smgom
Donate link: https://paypal.me/megautam
Tags: netsuite, woocommerce, sync, orders, inventory
Requires at least: 5.9
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 2.6.3
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Syncs WooCommerce orders, customers, products, and inventory with NetSuite in real time via SOAP or a hosted REST API connector.

== Description ==

NetSuite Integration for WooCommerce keeps your store and your NetSuite account in sync automatically:

* Orders sync to NetSuite when their status changes to Processing (or another configured trigger status).
* Customers sync to NetSuite automatically when they register on WooCommerce, and can be matched to existing NetSuite customers by email or company name.
* Products, inventory, and pricing can be pulled from NetSuite on a schedule or on demand.
* Refunds raised in WooCommerce can be reflected back to NetSuite.

The plugin supports two connection modes:

1. **SOAP mode** — connects directly to NetSuite using the legacy SOAP/SuiteTalk API, with credentials stored locally.
2. **REST API mode** — connects to NetSuite through a hosted REST API connector, so the separate NetSuite addon isn't required. You can sign in to NetSuite with token-based authentication (TBA) or with OAuth 2.0, in which case the connector stores no NetSuite login for your store.

== External services ==

In REST API mode this plugin relies on the Techmarbles connector service (woocommerce-netsuite-connector.techmarbles.com), which talks to NetSuite on your store's behalf. SOAP mode does not use it.

* **What is sent:** your store's address and NetSuite account ID; the orders, customers, refunds and product requests being synced; and, with token-based authentication only, your NetSuite keys, once, when you save them.
* **What is stored:** your store's address, NetSuite account ID and, with token-based authentication, your NetSuite keys, encrypted. With OAuth 2.0 no NetSuite login is stored: each request carries a NetSuite token that expires within an hour. Synced records are passed on, not kept, and the service's logs leave out keys and customers' personal details.
* **When:** whenever a sync runs and when you save the connection settings.
* **Your controls:** under Setup you can choose OAuth 2.0 as the sign-in method, and under Your data get a new connector key, or delete the connection, which removes everything the service holds for your store. Deleting the plugin does the same.
* Privacy policy: https://techmarbles.com/privacy-policy/

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/netsuite-integration-for-woocommerce`, or install the plugin through the WordPress Plugins screen directly.
2. Activate the plugin through the 'Plugins' screen in WordPress.
3. Go to the plugin's Settings page and follow the setup wizard to connect your NetSuite account.

== Frequently Asked Questions ==

= Do I need a separate addon to use this plugin? =

No. If you don't have the NetSuite addon installed, the plugin connects to NetSuite through the hosted REST API connector instead — all core sync features work either way.

= Where are my NetSuite keys stored? =

In SOAP mode, encrypted in your WordPress database. In REST API mode with token-based authentication, encrypted on the Techmarbles connector service; WordPress keeps only a connector key. With OAuth 2.0, the connector stores no NetSuite login: your WordPress site keeps a private key, and your NetSuite administrator uploads the matching certificate in NetSuite, where it can be revoked at any time.

= How do I remove my data from the connector? =

Go to Setup › Your data and choose Delete connection, or delete the plugin. Either removes your store's registration and NetSuite login from the connector service.

= Which NetSuite record types are supported? =

Sales Orders, Cash Sales, Customers (individual and company), Contacts, Invoices, Credit Memos, Return Authorizations, and Inventory/Price items.

== Changelog ==

See `changelog.txt` for the full version history.
