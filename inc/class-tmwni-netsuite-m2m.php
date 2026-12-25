<?php
/**
 * NetSuite OAuth 2.0 machine-to-machine (client credentials) login.
 *
 * With this login the connector stores no NetSuite secret for the site. This
 * site holds a private key; NetSuite holds the matching certificate, uploaded
 * once by the merchant's NetSuite administrator. For each connector request
 * the site sends a NetSuite access token (valid 60 minutes) that it mints by
 * signing a short JWT with that key. Nobody has to approve anything again
 * until the certificate expires (NetSuite allows at most two years), and the
 * merchant can cut access at any time by revoking the certificate in NetSuite.
 *
 * Where the private key lives, most protected first:
 *  1. A PEM file named by the TMWNI_M2M_PRIVATE_KEY_FILE constant in
 *     wp-config.php. The key is never in the database.
 *  2. The database, encrypted with AES-256-GCM under a key that is not in the
 *     database: TMWNI_ENCRYPTION_KEY from wp-config.php when defined, otherwise
 *     one derived from the WordPress salts (also in wp-config.php). A database
 *     dump alone therefore does not reveal it. Rotating the salts without
 *     TMWNI_ENCRYPTION_KEY makes the stored key unreadable; the settings screen
 *     then asks for a new certificate.
 *
 * A new certificate is kept as "pending" next to the one in use. The site
 * switches to it only when NetSuite issues a token with it, so renewing the
 * certificate or mistyping an ID never breaks a working connection.
 *
 * Signing uses ES256 (ECDSA P-256), one of the algorithms NetSuite accepts for
 * this flow, because PHP's OpenSSL extension cannot produce the RSA-PSS
 * signatures PS256 needs.
 *
 * @package netsuite-integration-for-woocommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Key pair, certificate and access tokens for NetSuite M2M.
 */
class TMWNI_NetSuite_M2M {

	const OPTION_AUTH_MODE      = 'tmwni_auth_mode';
	const OPTION_ACCOUNT_ID     = 'tmwni_m2m_account_id';
	const OPTION_CLIENT_ID      = 'tmwni_m2m_client_id';
	const OPTION_CERTIFICATE_ID = 'tmwni_m2m_certificate_id';
	const OPTION_CERTIFICATE    = 'tmwni_m2m_certificate';
	const OPTION_PRIVATE_KEY    = 'tmwni_m2m_private_key';
	const OPTION_PENDING_CERT   = 'tmwni_m2m_pending_certificate';
	const OPTION_PENDING_KEY    = 'tmwni_m2m_pending_private_key';
	const TOKEN_TRANSIENT       = 'tmwni_m2m_access_token';

	const MODE_TBA    = 'tba';
	const MODE_OAUTH2 = 'oauth2';

	/** NetSuite's limit for an M2M certificate. */
	const CERTIFICATE_DAYS = 730;

	/** Tokens last 60 minutes; renew this long before they expire. */
	const TOKEN_RENEW_MARGIN = 300;

	/** Prefix marking values encrypted by this class. */
	const SEALED_PREFIX = 'tmwni-gcm1:';

	/** Account IDs as NetSuite issues them: 1234567, 1234567_SB1, TSTDRV123. */
	const ACCOUNT_ID_PATTERN = '/^[A-Za-z0-9]+(?:[_-][A-Za-z0-9]+)*$/';

	/**
	 * Whether this site logs in to NetSuite with OAuth 2.0 M2M.
	 */
	public static function is_enabled(): bool {
		return self::MODE_OAUTH2 === get_option( self::OPTION_AUTH_MODE, self::MODE_TBA );
	}

	/**
	 * Whether every value needed to mint a token is present.
	 */
	public static function is_ready(): bool {
		return '' !== self::account_id()
			&& '' !== (string) get_option( self::OPTION_CLIENT_ID, '' )
			&& '' !== (string) get_option( self::OPTION_CERTIFICATE_ID, '' )
			&& self::has_private_key();
	}

	/**
	 * The NetSuite account ID the M2M login is for.
	 */
	public static function account_id(): string {
		return (string) get_option( self::OPTION_ACCOUNT_ID, '' );
	}

	/**
	 * Whether the private key is kept in a file instead of the database.
	 */
	public static function uses_key_file(): bool {
		return defined( 'TMWNI_M2M_PRIVATE_KEY_FILE' ) && '' !== (string) TMWNI_M2M_PRIVATE_KEY_FILE;
	}

	/**
	 * Whether a private key is available (file or database).
	 */
	public static function has_private_key(): bool {
		if ( self::uses_key_file() ) {
			return is_readable( (string) TMWNI_M2M_PRIVATE_KEY_FILE );
		}
		return '' !== (string) get_option( self::OPTION_PRIVATE_KEY, '' );
	}

	/**
	 * The public certificate to upload in NetSuite, PEM, or '' when none.
	 */
	public static function certificate(): string {
		return (string) get_option( self::OPTION_CERTIFICATE, '' );
	}

	/**
	 * A new certificate not yet in use, PEM, or '' when none.
	 */
	public static function pending_certificate(): string {
		return (string) get_option( self::OPTION_PENDING_CERT, '' );
	}

	/**
	 * When a certificate expires (Unix time), or 0 when unknown.
	 *
	 * @param string $certificate PEM; defaults to the certificate in use.
	 */
	public static function certificate_expires_at( string $certificate = '' ): int {
		if ( '' === $certificate ) {
			$certificate = self::certificate();
		}
		if ( '' === $certificate ) {
			return 0;
		}
		$parsed = openssl_x509_parse( $certificate );
		return is_array( $parsed ) && isset( $parsed['validTo_time_t'] ) ? (int) $parsed['validTo_time_t'] : 0;
	}

	/**
	 * Check new NetSuite details with NetSuite, and use them only if it issues a token.
	 *
	 * Uses the pending certificate when there is one and the Certificate ID
	 * is new, otherwise the one in use. Nothing stored changes when NetSuite refuses, so a working
	 * connection keeps working.
	 *
	 * @param string $account_id     NetSuite account ID.
	 * @param string $client_id      Client ID (consumer key) of the integration record.
	 * @param string $certificate_id Certificate ID NetSuite showed after the upload.
	 * @return array|WP_Error The values stored before, for restore(), or an error.
	 */
	public static function apply_settings( string $account_id, string $client_id, string $certificate_id ) {
		$account_id     = trim( $account_id );
		$client_id      = trim( $client_id );
		$certificate_id = trim( $certificate_id );

		if ( ! preg_match( self::ACCOUNT_ID_PATTERN, $account_id ) ) {
			return new WP_Error( 'tmwni_m2m_account', __( 'Enter the NetSuite account ID, for example 1234567 or 1234567_SB1.', 'netsuite-integration-for-woocommerce' ) );
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{8,128}$/', $client_id ) ) {
			return new WP_Error( 'tmwni_m2m_client', __( 'Enter the Client ID from the NetSuite integration record.', 'netsuite-integration-for-woocommerce' ) );
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{8,128}$/', $certificate_id ) ) {
			return new WP_Error( 'tmwni_m2m_certificate', __( 'Enter the Certificate ID NetSuite showed after you uploaded the certificate.', 'netsuite-integration-for-woocommerce' ) );
		}

		// Read the pending pair together: a second "create certificate" while
		// NetSuite answers must not leave one pair's key next to another's
		// certificate.
		$pending_key  = self::uses_key_file() ? '' : (string) get_option( self::OPTION_PENDING_KEY, '' );
		$pending_cert = self::pending_certificate();

		// Which key goes with this Certificate ID: the pending one, unless the
		// ID is the one already in use (an admin editing other details while
		// a new certificate waits, perhaps never to be uploaded).
		$use_pending = '' !== $pending_key && '' !== $pending_cert
			&& (string) get_option( self::OPTION_CERTIFICATE_ID, '' ) !== $certificate_id;
		if ( $use_pending ) {
			$private_pem = self::open( $pending_key );
			if ( null === $private_pem || '' === $private_pem ) {
				return new WP_Error( 'tmwni_m2m_key', __( 'The new certificate\'s key could not be read. Create a new certificate and upload it in NetSuite.', 'netsuite-integration-for-woocommerce' ) );
			}
		} else {
			$private_pem = self::private_key_pem();
			if ( is_wp_error( $private_pem ) ) {
				return $private_pem;
			}
		}

		$token = self::request_token( $account_id, $client_id, $certificate_id, $private_pem );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$before = self::snapshot();
		update_option( self::OPTION_ACCOUNT_ID, $account_id, false );
		update_option( self::OPTION_CLIENT_ID, $client_id, false );
		update_option( self::OPTION_CERTIFICATE_ID, $certificate_id, false );
		if ( $use_pending ) {
			update_option( self::OPTION_PRIVATE_KEY, $pending_key, false );
			update_option( self::OPTION_CERTIFICATE, $pending_cert, false );
			delete_option( self::OPTION_PENDING_KEY );
			delete_option( self::OPTION_PENDING_CERT );
		}
		self::cache_token( $token['token'], $token['expires_in'] );
		return $before;
	}

	/**
	 * Put back the values apply_settings() replaced.
	 *
	 * @param array $before Return value of apply_settings().
	 */
	public static function restore( array $before ): void {
		foreach ( $before as $option => $value ) {
			if ( null === $value ) {
				delete_option( $option );
			} else {
				update_option( $option, $value, false );
			}
		}
		self::forget_token();
	}

	/**
	 * The stored M2M values, null where an option is missing.
	 */
	private static function snapshot(): array {
		$values = array();
		foreach ( array( self::OPTION_ACCOUNT_ID, self::OPTION_CLIENT_ID, self::OPTION_CERTIFICATE_ID, self::OPTION_CERTIFICATE, self::OPTION_PRIVATE_KEY, self::OPTION_PENDING_CERT, self::OPTION_PENDING_KEY ) as $option ) {
			$value             = get_option( $option, null );
			$values[ $option ] = null === $value ? null : (string) $value;
		}
		return $values;
	}

	/**
	 * Switch the login mode. Forgets any cached token.
	 *
	 * @param string $mode self::MODE_TBA or self::MODE_OAUTH2.
	 */
	public static function set_mode( string $mode ): void {
		update_option( self::OPTION_AUTH_MODE, self::MODE_OAUTH2 === $mode ? self::MODE_OAUTH2 : self::MODE_TBA, false );
		self::forget_token();
	}

	/**
	 * Create a new key pair and a self-signed certificate for it.
	 *
	 * The pair is stored as pending: the one in use keeps working until
	 * apply_settings() succeeds with the new Certificate ID. Creating another
	 * replaces only the pending pair. Not available when the key lives in a
	 * file: that key is managed by whoever manages the file.
	 *
	 * @return string|WP_Error The certificate PEM to upload in NetSuite.
	 */
	public static function generate_certificate() {
		if ( self::uses_key_file() ) {
			return new WP_Error( 'tmwni_m2m_key_file', __( 'The private key is kept in a file (TMWNI_M2M_PRIVATE_KEY_FILE). Create the certificate from that key instead.', 'netsuite-integration-for-woocommerce' ) );
		}
		if ( ! function_exists( 'openssl_pkey_new' ) ) {
			return new WP_Error( 'tmwni_m2m_openssl', __( 'The PHP OpenSSL extension is required for OAuth 2.0.', 'netsuite-integration-for-woocommerce' ) );
		}

		$key = openssl_pkey_new(
			array(
				'private_key_type' => OPENSSL_KEYTYPE_EC,
				'curve_name'       => 'prime256v1',
			)
		);
		if ( false === $key ) {
			return new WP_Error( 'tmwni_m2m_keygen', __( 'Could not create a key pair on this server.', 'netsuite-integration-for-woocommerce' ) );
		}

		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$dn   = array(
			'commonName'       => substr( 'WooCommerce ' . ( '' !== $host ? $host : 'store' ), 0, 64 ),
			'organizationName' => 'NetSuite Integration for WooCommerce',
		);
		$csr  = openssl_csr_new( $dn, $key, array( 'digest_alg' => 'sha256' ) );
		$cert = false !== $csr ? openssl_csr_sign( $csr, null, $key, self::CERTIFICATE_DAYS, array( 'digest_alg' => 'sha256' ), random_int( 1, PHP_INT_MAX ) ) : false;
		if ( false === $cert || ! openssl_x509_export( $cert, $certificate_pem ) || ! openssl_pkey_export( $key, $private_pem ) ) {
			return new WP_Error( 'tmwni_m2m_cert', __( 'Could not create the certificate on this server.', 'netsuite-integration-for-woocommerce' ) );
		}

		$sealed = self::seal( $private_pem );
		if ( is_wp_error( $sealed ) ) {
			return $sealed;
		}

		update_option( self::OPTION_PENDING_KEY, $sealed, false );
		update_option( self::OPTION_PENDING_CERT, $certificate_pem, false );

		return $certificate_pem;
	}

	/**
	 * A valid NetSuite access token, from cache or newly minted.
	 *
	 * @param bool $force Mint a new one even if a cached token is still valid
	 *                    (used once after NetSuite rejects a cached token).
	 * @return string|WP_Error
	 */
	public static function access_token( bool $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::TOKEN_TRANSIENT );
			if ( is_string( $cached ) && '' !== $cached ) {
				$token = self::open( $cached );
				if ( is_string( $token ) && '' !== $token ) {
					return $token;
				}
			}
		}

		if ( ! self::is_ready() ) {
			return new WP_Error( 'tmwni_m2m_not_ready', __( 'OAuth 2.0 is not fully set up: enter the account ID, Client ID and Certificate ID.', 'netsuite-integration-for-woocommerce' ) );
		}

		$private_pem = self::private_key_pem();
		if ( is_wp_error( $private_pem ) ) {
			return $private_pem;
		}
		$token = self::request_token(
			self::account_id(),
			(string) get_option( self::OPTION_CLIENT_ID, '' ),
			(string) get_option( self::OPTION_CERTIFICATE_ID, '' ),
			$private_pem
		);
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		self::cache_token( $token['token'], $token['expires_in'] );
		return $token['token'];
	}

	/**
	 * Ask NetSuite for an access token with the given details.
	 *
	 * @param string $account_id     NetSuite account ID.
	 * @param string $client_id      Client ID.
	 * @param string $certificate_id Certificate ID.
	 * @param string $private_pem    Private key PEM matching the certificate.
	 * @return array|WP_Error { token, expires_in } or an error.
	 */
	private static function request_token( string $account_id, string $client_id, string $certificate_id, string $private_pem ) {
		$token_url = 'https://' . self::account_host( $account_id ) . '.suitetalk.api.netsuite.com/services/rest/auth/oauth2/v1/token';
		$assertion = self::client_assertion( $token_url, $client_id, $certificate_id, $private_pem );
		if ( is_wp_error( $assertion ) ) {
			return $assertion;
		}

		$response = wp_remote_post(
			$token_url,
			array(
				'timeout' => 20,
				'headers' => array( 'Accept' => 'application/json' ),
				'body'    => array(
					'grant_type'            => 'client_credentials',
					'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
					'client_assertion'      => $assertion,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'tmwni_m2m_http', sprintf( /* translators: %s: error message */ __( 'Could not reach NetSuite for a token: %s', 'netsuite-integration-for-woocommerce' ), $response->get_error_message() ) );
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || empty( $body['access_token'] ) ) {
			// NetSuite's error codes (invalid_client, invalid_grant…) are safe to
			// show and are what an administrator needs to fix the setup.
			$reason = is_array( $body ) && ! empty( $body['error'] ) ? (string) $body['error'] : 'HTTP ' . (int) wp_remote_retrieve_response_code( $response );
			return new WP_Error( 'tmwni_m2m_rejected', sprintf( /* translators: %s: NetSuite error code */ __( 'NetSuite refused the token request (%s). Check the Client ID, the Certificate ID, and that the certificate is uploaded and active in NetSuite.', 'netsuite-integration-for-woocommerce' ), $reason ) );
		}

		return array(
			'token'      => (string) $body['access_token'],
			'expires_in' => isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600,
		);
	}

	/**
	 * Cache an access token, encrypted, until shortly before it expires.
	 *
	 * @param string $token      Access token.
	 * @param int    $expires_in Lifetime in seconds.
	 */
	private static function cache_token( string $token, int $expires_in ): void {
		$sealed = self::seal( $token );
		if ( is_string( $sealed ) ) {
			set_transient( self::TOKEN_TRANSIENT, $sealed, max( 60, $expires_in - self::TOKEN_RENEW_MARGIN ) );
		}
	}

	/**
	 * Drop the cached access token.
	 */
	public static function forget_token(): void {
		delete_transient( self::TOKEN_TRANSIENT );
	}

	/**
	 * Remove every M2M value this site stores.
	 */
	public static function delete_all(): void {
		foreach ( array( self::OPTION_AUTH_MODE, self::OPTION_ACCOUNT_ID, self::OPTION_CLIENT_ID, self::OPTION_CERTIFICATE_ID, self::OPTION_CERTIFICATE, self::OPTION_PRIVATE_KEY, self::OPTION_PENDING_CERT, self::OPTION_PENDING_KEY ) as $option ) {
			delete_option( $option );
		}
		self::forget_token();
	}

	/**
	 * Account ID as it appears in NetSuite host names: 1234567_SB1 → 1234567-sb1.
	 *
	 * @param string $account_id Account ID.
	 */
	private static function account_host( string $account_id ): string {
		return strtolower( str_replace( '_', '-', $account_id ) );
	}

	/**
	 * The signed JWT NetSuite exchanges for an access token.
	 *
	 * @param string $audience       Token endpoint URL.
	 * @param string $client_id      Client ID (the JWT issuer).
	 * @param string $certificate_id Certificate ID (the JWT key ID).
	 * @param string $private_pem    Private key PEM.
	 * @return string|WP_Error
	 */
	private static function client_assertion( string $audience, string $client_id, string $certificate_id, string $private_pem ) {
		$key = openssl_pkey_get_private( $private_pem );
		if ( false === $key ) {
			return new WP_Error( 'tmwni_m2m_key', __( 'The stored private key could not be read. Create a new certificate and upload it in NetSuite.', 'netsuite-integration-for-woocommerce' ) );
		}

		// Backdated a little so a server clock running slightly fast is not
		// refused for a token "issued in the future"; still 60 minutes long.
		$now    = time() - 30;
		$header = array(
			'alg' => 'ES256',
			'typ' => 'JWT',
			'kid' => $certificate_id,
		);
		$claims = array(
			'iss'   => $client_id,
			'scope' => array( 'rest_webservices' ),
			'aud'   => $audience,
			'iat'   => $now,
			'exp'   => $now + 3600,
		);

		$signing_input = self::base64url( wp_json_encode( $header ) ) . '.' . self::base64url( wp_json_encode( $claims ) );
		if ( ! openssl_sign( $signing_input, $der_signature, $key, OPENSSL_ALGO_SHA256 ) ) {
			return new WP_Error( 'tmwni_m2m_sign', __( 'Could not sign the token request.', 'netsuite-integration-for-woocommerce' ) );
		}

		$signature = self::der_to_jose( $der_signature, 32 );
		if ( '' === $signature ) {
			return new WP_Error( 'tmwni_m2m_sign', __( 'Could not sign the token request.', 'netsuite-integration-for-woocommerce' ) );
		}
		return $signing_input . '.' . self::base64url( $signature );
	}

	/**
	 * The private key PEM, from the key file or the database.
	 *
	 * @return string|WP_Error
	 */
	private static function private_key_pem() {
		if ( self::uses_key_file() ) {
			$pem = is_readable( (string) TMWNI_M2M_PRIVATE_KEY_FILE ) ? file_get_contents( (string) TMWNI_M2M_PRIVATE_KEY_FILE ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file named by the site owner in wp-config.php, not a URL.
			return is_string( $pem ) && '' !== $pem
				? $pem
				: new WP_Error( 'tmwni_m2m_key_file', __( 'The private key file named in TMWNI_M2M_PRIVATE_KEY_FILE cannot be read.', 'netsuite-integration-for-woocommerce' ) );
		}

		$pem = self::open( (string) get_option( self::OPTION_PRIVATE_KEY, '' ) );
		return is_string( $pem ) && '' !== $pem
			? $pem
			: new WP_Error( 'tmwni_m2m_key', __( 'The stored private key could not be decrypted (were the WordPress salts changed?). Create a new certificate and upload it in NetSuite.', 'netsuite-integration-for-woocommerce' ) );
	}

	/**
	 * Convert an OpenSSL DER ECDSA signature to the fixed-length r||s form JWS uses.
	 *
	 * @param string $der         DER-encoded SEQUENCE { INTEGER r, INTEGER s }.
	 * @param int    $part_length Bytes per integer (32 for P-256).
	 * @return string Raw signature, or '' if the input is malformed.
	 */
	private static function der_to_jose( string $der, int $part_length ): string {
		$offset = 0;
		if ( "\x30" !== substr( $der, $offset++, 1 ) ) {
			return '';
		}
		$length = ord( $der[ $offset++ ] );
		if ( $length & 0x80 ) {
			$offset += $length & 0x7f;
		}

		$parts = array();
		for ( $i = 0; $i < 2; $i++ ) {
			if ( "\x02" !== substr( $der, $offset++, 1 ) ) {
				return '';
			}
			$int_length = ord( $der[ $offset++ ] );
			$value      = ltrim( substr( $der, $offset, $int_length ), "\x00" );
			$offset    += $int_length;
			if ( strlen( $value ) > $part_length ) {
				return '';
			}
			$parts[] = str_pad( $value, $part_length, "\x00", STR_PAD_LEFT );
		}
		return $parts[0] . $parts[1];
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $data Bytes.
	 */
	private static function base64url( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWS encoding, not obfuscation.
	}

	/**
	 * The 32-byte key that protects values this class stores.
	 *
	 * Kept out of the database on purpose: see the class docblock.
	 */
	private static function storage_key(): string {
		$material = defined( 'TMWNI_ENCRYPTION_KEY' ) && '' !== (string) TMWNI_ENCRYPTION_KEY
			? (string) TMWNI_ENCRYPTION_KEY
			: wp_salt( 'auth' ) . wp_salt( 'secure_auth' );
		return hash_hmac( 'sha256', 'tmwni-m2m-storage-v1', $material, true );
	}

	/**
	 * Encrypt a value for storage (AES-256-GCM).
	 *
	 * @param string $plaintext Value.
	 * @return string|WP_Error
	 */
	private static function seal( string $plaintext ) {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return new WP_Error( 'tmwni_m2m_openssl', __( 'The PHP OpenSSL extension is required for OAuth 2.0.', 'netsuite-integration-for-woocommerce' ) );
		}
		$iv         = random_bytes( 12 );
		$tag        = '';
		$ciphertext = openssl_encrypt( $plaintext, 'aes-256-gcm', self::storage_key(), OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $ciphertext ) {
			return new WP_Error( 'tmwni_m2m_encrypt', __( 'Could not encrypt the value for storage.', 'netsuite-integration-for-woocommerce' ) );
		}
		return self::SEALED_PREFIX . base64_encode( $iv . $tag . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- storage encoding of ciphertext.
	}

	/**
	 * Decrypt a value written by seal().
	 *
	 * @param string $stored Stored value.
	 * @return string|null Plaintext, or null when it cannot be read.
	 */
	private static function open( string $stored ): ?string {
		if ( 0 !== strpos( $stored, self::SEALED_PREFIX ) || ! function_exists( 'openssl_decrypt' ) ) {
			return null;
		}
		$raw = base64_decode( substr( $stored, strlen( self::SEALED_PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- storage encoding of ciphertext.
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return null;
		}
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::storage_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $plain ? null : $plain;
	}
}
