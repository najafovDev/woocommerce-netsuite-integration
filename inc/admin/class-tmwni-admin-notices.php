<?php
/**
 * Admin notices, and the redirect to settings after activation.
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin notices shown by the plugin.
 */
class TMWNI_Admin_Notices {

	/**
	 * Register the notices and the activation redirect.
	 */
	public static function init(): void {
		add_action( 'admin_notices', array( __CLASS__, 'soap_extension_missing' ) );
		add_action( 'admin_notices', array( __CLASS__, 'soap_mode_active' ) );
		add_action( 'admin_notices', array( __CLASS__, 'connector_migration_failed' ) );
		add_action( 'admin_notices', array( __CLASS__, 'connector_upload_consent' ) );
		add_action( 'admin_post_tmwni_connector_upload_consent', array( __CLASS__, 'handle_upload_consent' ) );
		add_action( 'admin_init', array( __CLASS__, 'redirect_after_activation' ) );
	}

	/**
	 * Tell the merchant when their stored credentials were refused by the
	 * connector and the automatic migration has stopped trying.
	 *
	 * Without this the site simply does not sync, with nothing on screen to say
	 * why: the plugin looks installed and configured, every setting is filled
	 * in, and the only symptom is that nothing ever reaches NetSuite. This is
	 * the notice that turns that into something a merchant can act on.
	 */
	public static function connector_migration_failed(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( ! class_exists( 'TMWNI_Migrations', false ) ) {
			return;
		}

		$error = TMWNI_Migrations::connector_migration_failure();
		if ( '' === $error ) {
			return;
		}

		// Already sorted out through the Settings screen — the warning is stale.
		if ( class_exists( 'TMWNI_API_Client', false ) && TMWNI_API_Client::is_configured() ) {
			TMWNI_Migrations::clear_connector_migration_failure();
			return;
		}

		echo '<div class="notice notice-error"><p>';
		echo '<strong>' . esc_html__( 'NetSuite Integration: not connected', 'netsuite-integration-for-woocommerce' ) . '</strong><br>';
		echo esc_html__( 'Your saved NetSuite credentials were refused, so nothing is syncing. Re-enter them on the settings screen and use Test Connection.', 'netsuite-integration-for-woocommerce' );
		echo '<br><em>' . esc_html( $error ) . '</em><br>';
		echo '<a href="' . esc_url( admin_url( 'admin.php?page=tmwni' ) ) . '">';
		echo esc_html__( 'Open NetSuite settings', 'netsuite-integration-for-woocommerce' );
		echo '</a>';
		echo '</p></div>';
	}

	/**
	 * Ask an administrator before stored NetSuite keys go to the connector.
	 *
	 * Shown only on sites that upgraded from a version that kept the keys in
	 * WordPress and have not connected since. Offers both ways forward: send
	 * the stored keys, or connect with OAuth 2.0 so the connector holds none.
	 */
	public static function connector_upload_consent(): void {
		if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'TMWNI_Migrations', false ) || ! TMWNI_Migrations::awaiting_upload_consent() ) {
			return;
		}

		echo '<div class="notice notice-warning"><p>';
		echo '<strong>' . esc_html__( 'NetSuite Integration: choose how to connect to NetSuite', 'netsuite-integration-for-woocommerce' ) . '</strong><br>';
		echo esc_html__( 'This version syncs through the Techmarbles connector service. Your NetSuite keys are saved in WordPress, but nothing is sent until you choose. Syncing is paused until then.', 'netsuite-integration-for-woocommerce' );
		echo '</p><p>';
		echo esc_html__( 'Send the saved keys: the connector stores them encrypted and uses them only to sync this store. Or connect with OAuth 2.0 under Setup: the connector then stores no NetSuite login at all.', 'netsuite-integration-for-woocommerce' );
		echo '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 10px">';
		echo '<input type="hidden" name="action" value="tmwni_connector_upload_consent">';
		wp_nonce_field( 'tmwni_connector_upload_consent' );
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Send saved keys to the connector', 'netsuite-integration-for-woocommerce' ) . '</button> ';
		echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=tmwni#/general-settings' ) ) . '">' . esc_html__( 'Set up OAuth 2.0 instead', 'netsuite-integration-for-woocommerce' ) . '</a>';
		echo '</form></div>';
	}

	/**
	 * The notice's "Send saved keys" button.
	 */
	public static function handle_upload_consent(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only administrators can change the NetSuite connection.', 'netsuite-integration-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'tmwni_connector_upload_consent' );

		TMWNI_Migrations::grant_upload_consent( get_current_user_id() );
		wp_safe_redirect( admin_url( 'admin.php?page=tmwni#/general-settings' ) );
		exit;
	}

	/**
	 * Warn when the PHP SOAP extension is missing.
	 *
	 * The transient is set at activation; it is cleared here the moment the
	 * extension appears, so the notice disappears on its own once the host
	 * enables it rather than needing to be dismissed.
	 */
	public static function soap_extension_missing(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( class_exists( 'SOAPClient', false ) ) {
			delete_transient( 'tmwni_soap_missing' );
			return;
		}

		if ( ! get_transient( 'tmwni_soap_missing' ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'NetSuite Integration: the PHP SOAP extension is not enabled on this server. Enable SOAP in php.ini to use NetSuite API features.', 'netsuite-integration-for-woocommerce' );
		echo '</p></div>';
	}

	/**
	 * Tell the merchant when the plugin is running in SOAP mode — that is, the
	 * companion add-on is active — rather than through the REST connector.
	 */
	public static function soap_mode_active(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( ! class_exists( 'TMWNI_Settings', false ) || ! TMWNI_Settings::is_soap_mode() ) {
			return;
		}

		echo '<div class="notice notice-info"><p>';
		echo '<strong>' . esc_html__( 'NetSuite is connected through SOAP (older method)', 'netsuite-integration-for-woocommerce' ) . '</strong><br>';
		echo esc_html__( 'Your NetSuite add-on keeps this store on SOAP, which NetSuite is phasing out. Moving to the REST connection lets you sign in with OAuth 2.0, so no long-lived NetSuite keys are needed. Our team moves your store and checks your add-on\'s custom changes.', 'netsuite-integration-for-woocommerce' );
		echo '</p><p><a class="button button-secondary" href="' . esc_url( 'https://techmarbles.com/support' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Ask support to move to REST', 'netsuite-integration-for-woocommerce' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * Send the merchant to the settings screen once, immediately after
	 * activation.
	 */
	public static function redirect_after_activation(): void {
		if ( ! get_transient( '_tmwni_redirect' ) ) {
			return;
		}

		delete_transient( '_tmwni_redirect' );

		if ( is_network_admin() || wp_doing_ajax() ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=tmwni' ) );
		exit;
	}
}
