<?php

defined( 'ABSPATH' ) || exit;

require_once TMWNI_DIR . 'inc/common.php';
require_once TMWNI_DIR . 'inc/helper.php';

// SOAP mode (NetSuite Addon for WooCommerce active): register the legacy
// NetSuite PHP Toolkit — lazy per-class autoload, so this costs nothing
// when REST mode (the default) is running.
if ( TMWNI_Settings::is_soap_mode() ) {
	require_once TMWNI_DIR . 'inc/NS_Toolkit/src/NetSuiteService.php';
	require_once TMWNI_DIR . 'inc/NS_Toolkit/src/includes/functions.php';

	spl_autoload_register(
		function ( $class_name ) {
			$parts      = explode( '\\', $class_name );
			$short_name = end( $parts );

			$base_dir  = TMWNI_DIR . 'inc/NS_Toolkit/src/Classes/';
			$file_path = $base_dir . $short_name . '.php';

			$normalized_base = str_replace( '\\', '/', $base_dir );
			$real_path       = realpath( $file_path );
			$normalized_path = $real_path ? str_replace( '\\', '/', $real_path ) : false;

			if ( false !== $normalized_path && 0 === strpos( $normalized_path, $normalized_base ) && is_file( $normalized_path ) ) {
				require_once $normalized_path;
			}
		}
	);
}
