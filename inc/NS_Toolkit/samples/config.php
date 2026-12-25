<?php
// Despite the legacy "samples" path (inherited from the upstream netsuite-php
// library layout), this is live configuration: it maps plugin settings onto
// the NS_* constants NetSuiteClient.php requires. It must ship with the plugin.
defined( 'ABSPATH' ) || exit;

$TMWNI_OPTIONS = TMWNI_Settings::getTabSettings();

// SOAP timeouts (do not ini_set default_socket_timeout here — that affects every PHP socket on the request).
// - TCP connect: NetSuiteClient::createOptions() connection_timeout (30s).
// - Response read: NetSuiteClient::makeSoapCall() temporarily sets default_socket_timeout to NS_SOAP_SOCKET_READ_TIMEOUT.
if ( ! defined( 'NS_SOAP_SOCKET_READ_TIMEOUT' ) ) {
	define( 'NS_SOAP_SOCKET_READ_TIMEOUT', 45 );
}

// SOAP WSDL version. Kept aligned with the bundled toolkit PHP classes
// (NetSuiteService::$generated_from_endpoint = '2022_2'). Do NOT jump to 2023_1+
// without also regenerating the toolkit classes and re-validating the country/state
// enums — newer versions renamed many country values (e.g. _czechia, _turkiye).
define('NS_ENDPOINT', '2022_2');
define('NS_HOST', isset($TMWNI_OPTIONS['ns_host']) ? rtrim($TMWNI_OPTIONS['ns_host'], '/\\') : '');
define('NS_ACCOUNT', isset($TMWNI_OPTIONS['ns_account']) ? trim($TMWNI_OPTIONS['ns_account']) : '');
define('NS_APPID', isset($TMWNI_OPTIONS['ns_app_id']) ? trim($TMWNI_OPTIONS['ns_app_id']) : '');
define('NS_TOKEN_ID', isset($TMWNI_OPTIONS['ns_token_id']) ? trim($TMWNI_OPTIONS['ns_token_id']) : '');
define('NS_TOKEN_SECRET', isset($TMWNI_OPTIONS['ns_token_secret']) ? trim($TMWNI_OPTIONS['ns_token_secret']) : '');
define('NS_CONSUMER_KEY', isset($TMWNI_OPTIONS['ns_consumer_key']) ? trim($TMWNI_OPTIONS['ns_consumer_key']) : '');
define('NS_CONSUMER_SECRET', isset($TMWNI_OPTIONS['ns_consumer_secret']) ? trim($TMWNI_OPTIONS['ns_consumer_secret']) : '');
define('NS_HMAC_ALGORITHM', 'HMAC-SHA256');
define('NS_HMAC_METHOD', 'sha256');   

