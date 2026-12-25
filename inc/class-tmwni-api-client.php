<?php

defined( 'ABSPATH' ) || exit;

/**
 * Thin HTTP client that forwards WooCommerce events to the NetSuite Connector Server.
 *
 * All NetSuite business logic lives on the remote server.
 * This class only handles auth headers, wp_remote_post, and response parsing.
 */
class TMWNI_API_Client {

	/** The wp_options key for the Node server base URL. */
	const OPTION_SERVER_URL = 'tmwni_node_server_url';

	/** The wp_options key for the opaque per-site key issued by the connector server. */
	const OPTION_SITE_KEY = 'tmwni_connector_site_key';

	/** Cached GET /api/capabilities result. */
	const CAPABILITIES_TRANSIENT = 'tmwni_connector_capabilities';

	/** Stored in the applied-amount refund meta when NetSuite refused to apply a Credit Memo. */
	const CREDIT_MEMO_APPLY_FAILED = 'apply_failed';

	/** Seconds before a regular remote call times out. */
	const TIMEOUT = 30;

	/** How many times a throttled (429/503) request is retried before giving up. */
	const THROTTLE_MAX_ATTEMPTS = 3;

	/** Longest we will wait between throttled retries, whatever Retry-After says. */
	const THROTTLE_MAX_WAIT = 30;

	/** Seconds before a long-running push-sync call times out (Node.js fetches all NS pages + pushes to WP). */
	const SYNC_TIMEOUT = 300;

	/**
	 * Seconds before an order add/update call times out.
	 *
	 * The connector chains customer search, customer create/update and the order
	 * create/update into this one request, so the ceiling has to cover all of
	 * them. At 60s busy NetSuite accounts intermittently overran it and the order
	 * was logged as failed ("cURL error 28 … 0 bytes received") even though a
	 * retry minutes later succeeded. Raised to give the chain real headroom; the
	 * connector now bounds each individual NetSuite call well below this, so a
	 * genuine stall still surfaces as a readable error rather than a timeout.
	 *
	 * Retries are safe: orders carry a deterministic externalId (WC-{order_id}),
	 * which the connector looks up before creating, so a timed-out request that
	 * NetSuite actually committed is recovered instead of duplicated.
	 */
	const ORDER_TIMEOUT = 120;

	/**
	 * Resolve a WooCommerce region into a value NetSuite will accept as state.
	 *
	 * Mode parity: SOAP mode gets this through TMWNI_Address_Builder when it
	 * builds the toolkit Address object. REST mode had no equivalent, so the raw
	 * WooCommerce value went to the connector and on to NetSuite, which refuses
	 * the whole record -- "the country is GB and the state/province is bristol" --
	 * and takes the order down with the customer. The rule is NetSuite's, not the
	 * transport's, so both paths need the same guard. Delegating rather than
	 * copying keeps one definition of it.
	 *
	 * @param string $state        WooCommerce state/county value.
	 * @param string $country_code WooCommerce country code (e.g. "GB").
	 * @param int    $object_id    WooCommerce user or order ID, for the log row.
	 * @return string Value for NetSuite's state field, or '' to omit it.
	 */
	private static function state_for_netsuite( $state, $country_code, $object_id = 0 ): string {
		static $builder = null;

		if ( null === $builder ) {
			if ( ! class_exists( 'TMWNI_Address_Builder' ) && defined( 'TMWNI_DIR' ) ) {
				$file = TMWNI_DIR . 'inc/customer_handlers/class-address-builder.php';
				if ( is_readable( $file ) ) {
					require_once $file;
				}
			}
			// false, not null, so a missing class is not re-probed on every address.
			$builder = class_exists( 'TMWNI_Address_Builder' ) ? new TMWNI_Address_Builder() : false;
		}

		if ( ! $builder ) {
			return (string) $state;
		}

		return (string) $builder->resolve_state_for_netsuite( $state, $country_code, (int) $object_id );
	}

	/**
	 * Normalize a NetSuite internal ID for a JSON payload: 0 (not found /
	 * never synced) becomes null, so the connector can tell "no ID" apart
	 * from a real ID of 0.
	 *
	 * @param int $id
	 * @return int|null
	 */
	private static function zero_to_null( int $id ) {
		return $id ? $id : null;
	}

	private string $server_url;

	/** Last error message from a failed request — available for callers after request() returns false. */
	public string $last_error = '';

	/**
	 * HTTP status of the last response, 0 when the request never got one
	 * (DNS, TLS, timeout, connection cut). Lets callers — add-ons included —
	 * tell a 5xx/429 worth retrying from a 4xx that is not.
	 */
	public int $last_http_code = 0;

	/** Which sync step failed on the server (e.g. 'customer' during order sync), when reported. */
	public string $last_error_stage = '';

	/**
	 * Machine-readable error code from the connector's last error body, or ''.
	 *
	 * The connector sends `code` when a 400 means something specific that the
	 * caller must act on differently. Keying a merchant-facing message off the
	 * status alone attributes every 400 on a route to one cause, which is how a
	 * site ends up told to sync a product over an unrelated NetSuite refusal.
	 *
	 * @var string
	 */
	public string $last_error_code = '';

	/**
	 * When an order sync fails AFTER the customer was already resolved/created/
	 * updated in NetSuite, the connector reports that outcome alongside the
	 * error so it can still be logged — otherwise a real NetSuite customer
	 * mutation would go completely unlogged just because the order step
	 * failed afterward. Same shape as the customer fields on a successful
	 * order response (ns_customer_id, customer_matched_by, customer_updated,
	 * ns_contact_id, contact_created, ns_customer_request), or null.
	 *
	 * @var array|null
	 */
	public ?array $last_error_customer = null;

	/**
	 * What the connector reported about the NetSuite call behind the last
	 * failure, or null when it sent none of it (older connectors never do).
	 *
	 * Keys, each present only when reported: ns_call ("POST /services/rest/
	 * record/v1/customer"), ns_status (NetSuite's HTTP status), ns_error_code,
	 * ns_request (the record or query sent to NetSuite) and customer_steps (how
	 * the connector looked for the customer: [{step, value, result}, ...]).
	 * Without these the log could only say which stage failed, not which call
	 * or what it sent — and "this ID already exists" could not be read next to
	 * the email search that had just missed the customer.
	 *
	 * @var array|null
	 */
	public ?array $last_error_details = null;

	/**
	 * Structured diagnosis of the last connection-level failure (network/DNS/SSL,
	 * as opposed to a normal HTTP error response), or null if the last failure
	 * (if any) wasn't connection-level. Populated by request() so the UI can
	 * show a plain-English cause and a ready-to-send message for the merchant's
	 * host support — without anyone needing to manually inspect cURL output.
	 *
	 * @var array{type:string,title:string,explanation:string,host_message:string}|null
	 */
	public ?array $last_error_diagnosis = null;

	/**
	 * Send a connector request, defending its timeout from other code.
	 *
	 * Any plugin can filter `http_request_args` and shorten every outbound
	 * request on the site — security and performance plugins commonly cap them
	 * globally. When that cap lands on a NetSuite call the merchant sees
	 * "cURL error 28 … timed out after 15000 milliseconds with 0 bytes received"
	 * on a request the plugin had allowed 30+ seconds, and nothing in our own
	 * settings explains it.
	 *
	 * So re-assert our timeout at the very end of the filter chain, and only for
	 * requests to our own connector host — every other request on the site is
	 * left exactly as other plugins intended.
	 *
	 * This cannot help when the limit is imposed below WordPress (a PHP or proxy
	 * cap at the hosting layer); the request still dies at the host's ceiling.
	 *
	 * @param string $url  Full request URL.
	 * @param array  $args wp_remote_request() arguments, including our timeout.
	 * @return array|WP_Error
	 */
	private function request_with_enforced_timeout( string $url, array $args ) {
		$intended = isset( $args['timeout'] ) ? (int) $args['timeout'] : self::TIMEOUT;
		$host     = (string) wp_parse_url( $url, PHP_URL_HOST );

		$guard = static function ( $request_args, $request_url ) use ( $intended, $host ) {
			if ( '' !== $host && (string) wp_parse_url( $request_url, PHP_URL_HOST ) === $host ) {
				$request_args['timeout'] = $intended;
			}
			return $request_args;
		};

		add_filter( 'http_request_args', $guard, PHP_INT_MAX, 2 );

		try {
			return wp_remote_request( $url, $args );
		} finally {
			remove_filter( 'http_request_args', $guard, PHP_INT_MAX );
		}
	}

	/**
	 * Turn a raw WP_Error/cURL message into a plain-English diagnosis, with a
	 * ready-to-send message for whoever manages the merchant's hosting. Pattern
	 * matching is deliberately coarse — cURL error text is stable enough for
	 * this ("cURL error 28", "cURL error 6", "cURL error 60" are consistent
	 * across libcurl versions) — a wrong guess just falls through to the
	 * generic case, which is still useful.
	 *
	 * @param string $curl_message Raw error text from a failed wp_remote_request() call.
	 */
	private function classify_connection_error( string $curl_message ): array {
		$parsed_host = wp_parse_url( $this->server_url, PHP_URL_HOST );
		$host        = $parsed_host ? $parsed_host : $this->server_url;
		$ip          = gethostbyname( $host );
		// gethostbyname() returns the input unchanged when it can't resolve —
		// only trust the result if it actually looks like an IP.
		$ip = filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';

		$target = $ip ? "{$host} (IP {$ip}), port 443" : "{$host}, port 443";

		if ( false !== stripos( $curl_message, 'timed out' ) || false !== stripos( $curl_message, 'timeout' ) ) {
			return array(
				'type'        => 'timeout',
				'title'       => 'Connection blocked by your hosting network',
				'explanation' => 'Your server could not reach our connector server at all — the connection attempt got no response and timed out. This almost always means your hosting provider\'s firewall is blocking outbound connections to this destination, not a problem with your NetSuite credentials.',
				'host_message' => "Our website can't reach an external server we need (outbound connection times out): {$target}. Can you check your outbound firewall rules for this IP/port and allow it? You can test with: curl https://{$host}/health",
			);
		}

		if ( false !== stripos( $curl_message, 'could not resolve host' ) || false !== stripos( $curl_message, 'resolve host' ) ) {
			return array(
				'type'        => 'dns',
				'title'       => 'Your server could not look up our domain',
				'explanation' => 'Your server\'s DNS could not resolve ' . $host . ' to an address at all. This is usually a DNS configuration issue on your hosting provider\'s side.',
				'host_message' => "Our website can't resolve the domain name {$host} via DNS. Can you check whether outbound DNS lookups are working correctly on this server?",
			);
		}

		if ( false !== stripos( $curl_message, 'ssl' ) || false !== stripos( $curl_message, 'certificate' ) ) {
			return array(
				'type'        => 'ssl',
				'title'       => 'A secure connection could not be established',
				'explanation' => 'Your server reached our connector server but could not complete a secure (TLS) connection — usually caused by an outdated CA certificate bundle on your hosting server.',
				'host_message' => "Our website gets an SSL/TLS error connecting to {$host}. Can you check whether this server's CA certificate bundle (ca-certificates) is up to date?",
			);
		}

		if ( false !== stripos( $curl_message, 'refused' ) || false !== stripos( $curl_message, "couldn't connect" ) ) {
			return array(
				'type'        => 'refused',
				'title'       => 'Connection actively refused',
				'explanation' => 'Your server reached the network but the connection was actively refused — this is unusual and may indicate a temporary issue with the connector server itself rather than your hosting.',
				'host_message' => "Our website's connection to {$target} was actively refused. Please retry in a few minutes — if it persists, contact us.",
			);
		}

		return array(
			'type'        => 'unknown',
			'title'       => 'Connection failed',
			'explanation' => 'Your server could not complete the request. Raw error: ' . $curl_message,
			'host_message' => "Our website can't connect to {$target}. Raw error: {$curl_message}. Can you check your outbound network/firewall configuration?",
		);
	}

	/** One-shot logging context: operation slug for request/response file capture. */
	private string $log_operation = '';

	/** One-shot logging context: WooCommerce object ID for request/response file capture. */
	private int $log_object_id = 0;

	/**
	 * Arm request/response file capture for the next request.
	 *
	 * Files land in uploads/TM-NetSuite/YYYY-MM-DD/ using the same naming
	 * convention the Logs tab's FILES column searches, so each log row gets
	 * downloadable request/response payloads (JSON now, XML in the SOAP era).
	 *
	 * @param string $operation Operation slug (e.g. 'order-add').
	 * @param int    $object_id WooCommerce object ID (order or user).
	 */
	public function set_log_context( string $operation, int $object_id ): void {
		$this->log_operation = sanitize_file_name( $operation );
		$this->log_object_id = absint( $object_id );
	}

	/**
	 * Write the request/response snapshot files for the armed context, then disarm.
	 *
	 * @param string $method  HTTP method.
	 * @param string $url     Full request URL.
	 * @param mixed  $body    Request body (array|null).
	 * @param int    $status  Response HTTP status (0 for transport errors).
	 * @param mixed  $response Decoded response body, or raw string on decode failure.
	 */
	private function write_payload_logs( string $method, string $url, $body, int $status, $response ): void {
		if ( '' === $this->log_operation || $this->log_object_id <= 0 ) {
			return;
		}

		$operation = $this->log_operation;
		$object_id = $this->log_object_id;
		// Disarm immediately — context is one-shot per request.
		$this->log_operation = '';
		$this->log_object_id = 0;

		// Prefer the actual NetSuite payload the server sent (data.ns_request):
		// the files should show what went to NetSuite, not internal plumbing.
		$data = is_array( $response ) && isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [];

		if ( isset( $data['ns_request'] ) && null !== $data['ns_request'] ) {
			$request_snapshot  = [
				'timestamp'        => gmdate( 'c' ),
				'netsuite_request' => $data['ns_request'],
			];
			$response_snapshot = [
				'timestamp'         => gmdate( 'c' ),
				'http_status'       => $status,
				'netsuite_response' => $data['ns_response'] ?? null,
			];
		} else {
			// No NetSuite payload reported (errors, non-record calls) — keep the raw HTTP snapshot.
			$request_snapshot  = [
				'timestamp' => gmdate( 'c' ),
				'method'    => $method,
				'url'       => $url,
				'body'      => $body,
			];
			$response_snapshot = [
				'timestamp'   => gmdate( 'c' ),
				'http_status' => $status,
				'body'        => $response,
			];
		}

		$this->write_snapshot_files( $operation, $object_id, $request_snapshot, $response_snapshot );
	}

	/**
	 * Write a request/response snapshot file pair for a log row.
	 *
	 * @param string $operation Operation slug (matches the log row's operation).
	 * @param int    $object_id WooCommerce object ID.
	 * @param array  $request_snapshot  Content for the -request.json file.
	 * @param array  $response_snapshot Content for the -response.json file.
	 */
	public function write_snapshot_files( string $operation, int $object_id, array $request_snapshot, array $response_snapshot ): void {
		$operation = sanitize_file_name( $operation );
		$object_id = absint( $object_id );
		if ( '' === $operation || $object_id <= 0 ) {
			return;
		}

		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return;
		}

		$dir = trailingslashit( $uploads['basedir'] ) . 'TM-NetSuite/' . gmdate( 'Y-m-d' );
		if ( ! wp_mkdir_p( $dir ) ) {
			return;
		}

		// Harden the day folder the moment it is created. TMWNI_Installer also
		// sweeps every folder on init, but that already ran for today's request:
		// without this the first day's files sit unprotected until the next page
		// load.
		if ( class_exists( 'TMWNI_Installer' ) ) {
			TMWNI_Installer::secure_log_directory( $dir );
		}

		// The random segment makes the URL unguessable on hosts that ignore
		// .htaccess (nginx). It sits in the prefix, not the suffix, because the
		// Logs tab finds these files with the glob
		// "*-{operation}-request-{id}-{request|response}.{ext}" — the wildcard
		// covers the prefix, so the reader needs no change.
		$nonce = class_exists( 'TMWNI_Installer' ) ? TMWNI_Installer::log_file_token() : '';
		try {
			$nonce .= ( '' !== $nonce ? '-' : '' ) . bin2hex( random_bytes( 6 ) );
		} catch ( \Exception $e ) {
			$nonce .= ( '' !== $nonce ? '-' : '' ) . substr( md5( (string) wp_rand() ), 0, 12 );
		}

		$base = trailingslashit( $dir ) . gmdate( 'H-i-s' ) . '-' . $nonce . '-' . $operation . '-request-' . $object_id;

		$request_snapshot  = self::readable_snapshot( 'request', $operation, $object_id, $request_snapshot );
		$response_snapshot = self::readable_snapshot( 'response', $operation, $object_id, $response_snapshot );

		$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $base . '-request.json', wp_json_encode( $request_snapshot, $flags ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $base . '-response.json', wp_json_encode( $response_snapshot, $flags ) );
	}

	/**
	 * Shape a snapshot so a person can read it without tooling.
	 *
	 * Someone opening one of these files is usually debugging a failed sync, so
	 * the things they need first — what the operation was, which WooCommerce
	 * object, whether it succeeded, and the error message if not — go at the
	 * top. Below that, nested JSON strings are decoded and multi-line text
	 * (stack traces, HTML error pages) is split into lines, because a 4,000
	 * character string full of \n escapes is not readable by anyone.
	 *
	 * @param string $kind      'request' or 'response'.
	 * @param string $operation Operation slug.
	 * @param int    $object_id WooCommerce object ID.
	 * @param array  $snapshot  Raw snapshot.
	 * @return array
	 */
	private static function readable_snapshot( string $kind, string $operation, int $object_id, array $snapshot ): array {
		$header = [
			'file'              => $kind,
			'operation'         => $operation,
			'woocommerce_id'    => $object_id,
			'mode'              => 'REST (connector)',
			'timestamp'         => $snapshot['timestamp'] ?? gmdate( 'c' ),
		];
		unset( $snapshot['timestamp'] );

		if ( 'response' === $kind ) {
			$status = isset( $snapshot['http_status'] ) ? (int) $snapshot['http_status'] : null;
			unset( $snapshot['http_status'] );

			if ( null !== $status ) {
				$header['http_status'] = $status;
				$header['result']      = 0 === $status ? 'no response (transport error)'
					: ( $status >= 200 && $status < 300 ? 'success' : 'failed' );
			}

			$error = self::find_error_message( $snapshot );
			if ( '' !== $error ) {
				$header['error'] = $error;
			}
		}

		return $header + self::humanize_snapshot_value( $snapshot );
	}

	/**
	 * Recursively decode JSON-in-strings and split multi-line strings into arrays.
	 *
	 * @param mixed $value Any value.
	 * @return mixed
	 */
	private static function humanize_snapshot_value( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::humanize_snapshot_value( $v );
			}
			return $value;
		}

		if ( is_string( $value ) ) {
			$trimmed = trim( $value );
			// A JSON document stored as a string (the connector's error bodies, for
			// one) is far easier to read once expanded in place.
			if ( '' !== $trimmed && ( '{' === $trimmed[0] || '[' === $trimmed[0] ) ) {
				$decoded = json_decode( $trimmed, true );
				if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
					return self::humanize_snapshot_value( $decoded );
				}
			}
			if ( false !== strpos( $value, "\n" ) ) {
				return preg_split( '/\r?\n/', rtrim( $value ) );
			}
		}

		return $value;
	}

	/**
	 * Pull the most useful error message out of a response, wherever it sits.
	 *
	 * NetSuite reports errors as o:errorDetails[].detail; the connector as
	 * error / message; the plugin's own pre-flight failures as error.
	 *
	 * @param mixed $value Response body or part of one.
	 * @return string
	 */
	private static function find_error_message( $value ): string {
		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );
			$value   = is_array( $decoded ) ? $decoded : null;
		}
		if ( ! is_array( $value ) ) {
			return '';
		}

		// NetSuite's own detail first, wherever it is nested: it names the field
		// and value at fault, where the connector's wrapper only says "rejected".
		$ns = self::find_netsuite_error_detail( $value );
		if ( '' !== $ns ) {
			return $ns;
		}

		return self::find_generic_error( $value );
	}

	/**
	 * Pull NetSuite's own error detail out of a decoded response.
	 *
	 * @param array $value Decoded response fragment.
	 * @return string
	 */
	private static function find_netsuite_error_detail( array $value ): string {
		if ( ! empty( $value['o:errorDetails'][0]['detail'] ) ) {
			return (string) $value['o:errorDetails'][0]['detail'];
		}
		foreach ( $value as $v ) {
			if ( is_string( $v ) && '' !== $v && ( '{' === $v[0] || '[' === $v[0] ) ) {
				$v = json_decode( $v, true );
			}
			if ( is_array( $v ) ) {
				$found = self::find_netsuite_error_detail( $v );
				if ( '' !== $found ) {
					return $found;
				}
			}
		}
		return '';
	}

	/**
	 * Fall back to any message-shaped field when NetSuite's own shape is absent.
	 *
	 * @param array $value Decoded response fragment.
	 * @return string
	 */
	private static function find_generic_error( array $value ): string {
		foreach ( [ 'error', 'message', 'detail', 'title' ] as $key ) {
			if ( isset( $value[ $key ] ) && is_string( $value[ $key ] ) && '' !== $value[ $key ] ) {
				return $value[ $key ];
			}
		}
		foreach ( $value as $v ) {
			if ( is_array( $v ) ) {
				$found = self::find_generic_error( $v );
				if ( '' !== $found ) {
					return $found;
				}
			}
		}
		return '';
	}

	public function __construct() {
		$this->server_url = self::secure_url( (string) get_option( self::OPTION_SERVER_URL, '' ) );
		// The connector server is one vendor-hosted service — fall back to the
		// baked-in constant so merchants never need to know/enter a URL. The
		// option only wins when explicitly set (local dev override).
		if ( '' === $this->server_url && defined( 'TMWNI_CONNECTOR_SERVER_URL' ) ) {
			$this->server_url = self::secure_url( TMWNI_CONNECTOR_SERVER_URL );
		}
	}

	/**
	 * The connector URL over HTTPS, unless it is a local development host.
	 *
	 * Every request carries the site key, and OAuth 2.0 sites a NetSuite
	 * token, so plain HTTP would expose them. It also fails quietly: the
	 * host's redirect to HTTPS makes WordPress resend each POST as a GET, and
	 * the capability list comes back empty, which hides OAuth 2.0 on Setup.
	 *
	 * @param string $url Connector URL from the option or the constant.
	 * @return string
	 */
	private static function secure_url( string $url ): string {
		$url = rtrim( trim( $url ), '/' );
		if ( 0 !== stripos( $url, 'http://' ) ) {
			return $url;
		}
		$host  = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$local = in_array( $host, [ 'localhost', '127.0.0.1', '[::1]' ], true )
			|| (bool) preg_match( '/\.(local|test|localhost)$/', $host );
		return $local ? $url : 'https://' . substr( $url, 7 );
	}

	/**
	 * Whether the plugin is ready to talk to the connector server. NetSuite
	 * credentials live on the connector server itself now — this site just
	 * needs to hold the opaque key that was issued for it.
	 */
	public static function is_configured(): bool {
		return '' !== (string) get_option( self::OPTION_SITE_KEY, '' );
	}

	/**
	 * Whether a connector request goes on to NetSuite (and so needs a token
	 * for an OAuth 2.0 site). Registration management and the capability
	 * list do not. Saving credentials needs one only for an OAuth 2.0
	 * registration, which the connector checks against NetSuite; a TBA save
	 * carries its own keys, so a store whose certificate broke can still
	 * switch back to TBA.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   API path.
	 * @param array|null $body   Request body.
	 */
	private static function path_reaches_netsuite( string $method, string $path, ?array $body = null ): bool {
		$route = (string) strtok( $path, '?' );
		if ( '/api/site/credentials' === $route ) {
			return TMWNI_NetSuite_M2M::MODE_OAUTH2 === ( $body['auth_mode'] ?? '' );
		}
		if ( '/api/capabilities' === $route || '/api/site/status' === $route || '/api/site/key/rotate' === $route ) {
			return false;
		}
		if ( '/api/site' === $route && 'DELETE' === strtoupper( $method ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Features the connector supports, cached for an hour.
	 *
	 * Merchants update the plugin and we update the connector on separate
	 * schedules, so a feature is used only when the connector lists it. An
	 * older connector has no /api/capabilities and gives an empty list.
	 *
	 * @return string[]
	 */
	public function capabilities(): array {
		$cached = get_transient( self::CAPABILITIES_TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$result       = $this->request( 'GET', '/api/capabilities' );
		$capabilities = is_array( $result ) && isset( $result['capabilities'] ) && is_array( $result['capabilities'] )
			? array_values( array_filter( $result['capabilities'], 'is_string' ) )
			: [];
		// Cache a failure briefly, so a connector outage is not hammered but
		// the features come back soon after it recovers.
		set_transient( self::CAPABILITIES_TRANSIENT, $capabilities, $capabilities ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		return $capabilities;
	}

	/**
	 * Whether the connector supports one feature.
	 *
	 * @param string $capability Name from /api/capabilities.
	 */
	public function supports( string $capability ): bool {
		return in_array( $capability, $this->capabilities(), true );
	}

	/**
	 * Register (or switch) this site to the OAuth 2.0 login.
	 *
	 * Sends no secret: the connector checks the access token from the
	 * request header against NetSuite and stores only the account ID.
	 *
	 * @param string $account_id NetSuite account ID.
	 * @return bool True when the connector accepted it (site key stored).
	 */
	public function register_oauth2( string $account_id ): bool {
		$result = $this->request( 'POST', '/api/site/credentials', [
			'auth_mode'     => TMWNI_NetSuite_M2M::MODE_OAUTH2,
			'site_url'      => home_url(),
			'ns_account_id' => $account_id,
		] );
		if ( false === $result || empty( $result['site_key'] ) ) {
			return false;
		}
		update_option( self::OPTION_SITE_KEY, sanitize_text_field( $result['site_key'] ), false );
		return true;
	}

	/**
	 * Replace this site's connector key with a new one.
	 *
	 * The old key keeps working for a short overlap on the connector, so a
	 * sync already running with it is not cut off.
	 *
	 * @return bool
	 */
	public function rotate_site_key(): bool {
		$result = $this->request( 'POST', '/api/site/key/rotate', [] );
		if ( false === $result || empty( $result['site_key'] ) ) {
			return false;
		}
		update_option( self::OPTION_SITE_KEY, sanitize_text_field( $result['site_key'] ), false );
		return true;
	}

	/**
	 * Delete this site's registration and stored NetSuite login from the
	 * connector, then forget the site key and any cached NetSuite token here.
	 *
	 * The OAuth 2.0 key pair and IDs stay: they live only on this site, and
	 * keeping them lets an administrator reconnect with one click instead of
	 * uploading a new certificate in NetSuite. To cut NetSuite access for good,
	 * revoke the certificate in NetSuite; uninstalling removes them too.
	 *
	 * @return bool True when the connector confirmed the deletion.
	 */
	public function delete_site_registration(): bool {
		$result = $this->request( 'DELETE', '/api/site' );
		if ( false === $result ) {
			return false;
		}
		delete_option( self::OPTION_SITE_KEY );
		TMWNI_NetSuite_M2M::set_mode( TMWNI_NetSuite_M2M::MODE_TBA );
		delete_transient( self::CAPABILITIES_TRANSIENT );
		return true;
	}

	/**
	 * POST data to the Node server.
	 *
	 * @param string $path    API path, e.g. '/api/orders'.
	 * @param array  $body    Data to JSON-encode.
	 * @param int    $timeout Seconds before the request times out.
	 * @return array|false  Decoded response data, or false on error.
	 */
	public function post( string $path, array $body, int $timeout = self::TIMEOUT ) {
		return $this->request( 'POST', $path, $body, $timeout );
	}

	/**
	 * Validate NetSuite credentials live and persist them on the connector
	 * server. The five fields (plus optional ns_host) are sent once, in the
	 * request body — never stored in WordPress. On success, the site key the
	 * connector returns is stored locally so future requests only ever send
	 * that opaque identifier, never the credentials themselves.
	 *
	 * @param array $fields { ns_host?, ns_account, ns_consumer_key, ns_consumer_secret, ns_token_id, ns_token_secret }.
	 * @return bool True on success (site key stored), false otherwise (see $this->last_error).
	 */
	public function save_ns_credentials( array $fields ): bool {
		$result = $this->request( 'POST', '/api/site/credentials', [
			'site_url'           => home_url(),
			'ns_host'            => $fields['ns_host'] ?? '',
			'ns_account_id'      => $fields['ns_account'] ?? '',
			'ns_consumer_key'    => $fields['ns_consumer_key'] ?? '',
			'ns_consumer_secret' => $fields['ns_consumer_secret'] ?? '',
			'ns_token_id'        => $fields['ns_token_id'] ?? '',
			'ns_token_secret'    => $fields['ns_token_secret'] ?? '',
		] );

		if ( false === $result || empty( $result['site_key'] ) ) {
			return false;
		}

		update_option( self::OPTION_SITE_KEY, sanitize_text_field( $result['site_key'] ), false );
		// Saving token-based credentials is also how a site leaves OAuth 2.0.
		TMWNI_NetSuite_M2M::set_mode( TMWNI_NetSuite_M2M::MODE_TBA );
		return true;
	}

	/**
	 * Current connector-side credential status for this site (never includes
	 * secrets — used to render the Settings UI without WordPress holding them).
	 *
	 * @return array{configured:bool, ns_host?:string, ns_account_id?:string, ns_creds_validated?:bool}
	 */
	public function get_ns_credentials_status(): array {
		if ( ! self::is_configured() ) {
			// No site key stored: genuinely not set up yet.
			return [ 'configured' => false, 'unreachable' => false ];
		}

		$result = $this->get( '/api/site/status' );

		if ( ! is_array( $result ) ) {
			// The request failed (network, rate limit, connector down). This is
			// NOT the same as "not configured" — the credentials are still held
			// by the connector. Returning a bare configured=false here made the
			// Settings screen fall back to WordPress's own (deliberately empty)
			// copy and render blank fields, which reads as "my credentials were
			// deleted". Say what actually happened instead.
			return [
				'configured'  => false,
				'unreachable' => true,
				'error'       => $this->last_error ? $this->last_error : 'The connector could not be reached.',
			];
		}

		$result['unreachable'] = false;
		return $result;
	}

	/**
	 * Look up an order in NetSuite by the externalId the connector stamps on it
	 * ("WC-{order_id}").
	 *
	 * Used to tell a genuine failure apart from a request that timed out AFTER
	 * NetSuite had already committed the record. WordPress giving up waiting
	 * says nothing about what NetSuite did, so on a transport failure the order
	 * is often actually there — logging it as failed is simply wrong, and sends
	 * merchants hunting for a problem that does not exist.
	 *
	 * Uses the existing /api/orders/search endpoint, so no connector change is
	 * required for this to work.
	 *
	 * @param int    $order_id    WooCommerce order ID.
	 * @param string $record_type 'salesorder' or 'cashsale'.
	 * @return int|null NetSuite internal ID, or null when not found / lookup failed.
	 */
	public function find_order_by_external_id( int $order_id, string $record_type = 'salesorder' ) {
		if ( $order_id <= 0 ) {
			return null;
		}

		$type = ( 'cashsale' === strtolower( $record_type ) ) ? 'CashSale' : 'SalesOrd';
		$ext  = 'WC-' . $order_id;

		$result = $this->post(
			'/api/orders/search',
			array(
				'query' => sprintf(
					"SELECT id FROM transaction WHERE type = '%s' AND externalid = '%s'",
					$type,
					str_replace( "'", "''", $ext )
				),
				'limit' => 1,
			)
		);

		if ( ! is_array( $result ) ) {
			return null;
		}

		// request() unwraps one { data: ... } envelope; accept either shape.
		$items = $result['items'] ?? ( $result['data']['items'] ?? array() );
		$id    = is_array( $items ) && ! empty( $items[0]['id'] ) ? (int) $items[0]['id'] : 0;

		return $id > 0 ? $id : null;
	}

	/**
	 * POST to the Node server with an extended timeout — for push-sync calls where Node.js
	 * fetches all NetSuite pages and pushes batches back to WP before responding.
	 *
	 * @param string $path  API path, e.g. '/api/sync/start'.
	 * @param array  $body  Data to JSON-encode.
	 * @return array|false
	 */
	public function sync_post( string $path, array $body ) {
		return $this->request( 'POST', $path, $body, self::SYNC_TIMEOUT );
	}

	/**
	 * PATCH data on the Node server.
	 *
	 * @param string $path    API path, e.g. '/api/orders/123'.
	 * @param array  $body    Data to JSON-encode.
	 * @param int    $timeout Seconds before the request times out.
	 * @return array|false
	 */
	public function patch( string $path, array $body, int $timeout = self::TIMEOUT ) {
		return $this->request( 'PATCH', $path, $body, $timeout );
	}

	/**
	 * GET from the Node server.
	 *
	 * @param string $path    API path.
	 * @param array  $params  Optional query parameters appended to the URL.
	 * @return array|false
	 */
	public function get( string $path, array $params = [] ) {
		if ( ! empty( $params ) ) {
			$path .= '?' . http_build_query( $params );
		}
		return $this->request( 'GET', $path );
	}

	/**
	 * Run an arbitrary SuiteQL query through the Node server.
	 *
	 * The Node server's /api/netsuite/suiteql response has the same shape as the
	 * raw NetSuite SuiteQL response: { items: [...], hasMore: bool, count: int, offset: int }.
	 * TMWNI_API_Client::request() already unwraps the { data: ... } envelope, so callers
	 * receive the SuiteQL payload directly.
	 *
	 * @param string $q       SuiteQL query string.
	 * @param int    $limit   Page size.
	 * @param int    $offset  Row offset.
	 * @return array SuiteQL response array (may be empty on error).
	 */
	public function suiteql( string $q, int $limit = 100, int $offset = 0 ): array {
		$result = $this->post( '/api/netsuite/suiteql', [
			'q'      => $q,
			'limit'  => $limit,
			'offset' => $offset,
		] );
		return is_array( $result ) ? $result : [];
	}

	/**
	 * DELETE on the Node server.
	 *
	 * @param string $path  API path, e.g. '/api/orders/123'.
	 * @return array|false
	 */
	public function delete( string $path ) {
		return $this->request( 'DELETE', $path );
	}

	/**
	 * Core request method.
	 *
	 * @param string     $method  HTTP method.
	 * @param string     $path    API path (must start with /).
	 * @param array|null $body    Request body (null for GET/DELETE).
	 * @param int        $timeout Request timeout in seconds.
	 * @return array|false        Decoded 'data' key from JSON response, or false.
	 */
	/**
	 * The sync-failure notification address, when that notification is on.
	 *
	 * Read from the merged options with a direct settings read as a fallback,
	 * for the same reason get_relevant_options() does it: an async job whose
	 * context never loaded the order tab would otherwise report no address at
	 * all and look like a merchant who had not configured one.
	 *
	 * @return string The address, or the literal "none" when the notification
	 *                is off, unset, or not a valid address. "none" is what tells
	 *                the connector to forget an address it already holds.
	 */
	private static function support_contact_email(): string {
		global $TMWNI_OPTIONS;

		$options = is_array( $TMWNI_OPTIONS ) ? $TMWNI_OPTIONS : array();

		$needed = array( 'ns_order_send_email_to_admin_enable', 'ns_order_admin_email' );
		foreach ( $needed as $key ) {
			if ( ! isset( $options[ $key ] ) && class_exists( 'TMWNI_Settings' ) ) {
				$options = array_merge( (array) TMWNI_Settings::getTabSettings(), $options );
				break;
			}
		}

		if ( empty( $options['ns_order_send_email_to_admin_enable'] )
			|| ! TMWNI_Settings::is_enabled( $options['ns_order_send_email_to_admin_enable'] ) ) {
			return 'none';
		}

		$email = sanitize_email( (string) ( $options['ns_order_admin_email'] ?? '' ) );

		// A header value must be a single line: a stray newline in a stored
		// setting would otherwise split the header. is_email() already rejects
		// one, and this is the only place the value is trusted.
		return is_email( $email ) ? $email : 'none';
	}

	private function request( string $method, string $path, ?array $body = null, int $timeout = self::TIMEOUT ) {
		$this->last_error           = '';
		$this->last_error_stage     = '';
		$this->last_error_diagnosis = null;
		$this->last_error_customer  = null;
		$this->last_error_details   = null;
		$this->last_error_code      = '';
		$this->last_http_code       = 0;

		// Belt-and-suspenders: SOAP mode must never reach the connector server,
		// even if some future call site forgets its own is_soap_mode() guard.
		if ( TMWNI_Settings::is_soap_mode() ) {
			$this->log_error( 'Blocked: TMWNI_API_Client called while in SOAP mode.', [ 'path' => $path ] );
			return false;
		}

		if ( empty( $this->server_url ) ) {
			$this->log_error( 'Node server URL not configured.' );
			return false;
		}

		$url = $this->server_url . $path;

		$headers  = [
			'Content-Type'           => 'application/json',
			'Accept'                 => 'application/json',
			// Lets the connector see which plugin versions are still in use
			// before it changes or retires anything they depend on.
			'X-Tmwni-Plugin-Version' => defined( 'TMWNI_VERSION' ) ? TMWNI_VERSION : '',
		];
		$site_key = (string) get_option( self::OPTION_SITE_KEY, '' );
		if ( '' !== $site_key ) {
			$headers['X-Tmwni-Site-Key'] = $site_key;
		}

		// OAuth 2.0 sites: the connector stores no NetSuite login for them, so
		// every request that reaches NetSuite carries a short-lived access
		// token minted here (see TMWNI_NetSuite_M2M). Requests that only manage
		// the registration itself do not need one.
		$sends_ns_token = TMWNI_NetSuite_M2M::is_enabled() && self::path_reaches_netsuite( $method, $path, $body );
		if ( $sends_ns_token ) {
			$token = TMWNI_NetSuite_M2M::access_token();
			if ( is_wp_error( $token ) ) {
				$this->last_error = $token->get_error_message();
				$this->log_error( 'NetSuite OAuth 2.0 token unavailable: ' . $this->last_error, [ 'path' => $path ] );
				return false;
			}
			$headers['X-Tmwni-NS-Token'] = $token;
		}

		// Support metadata, sent on every request rather than in any payload.
		//
		// A header reaches the connector from every endpoint -- inventory,
		// products, customers, orders -- so a store identifies itself on its
		// next sync rather than only when an order happens to go through. It
		// also keeps these values out of the request/response snapshot files
		// written under wp-content/uploads/TM-NetSuite/, which a payload field
		// would not.
		//
		// X-Tmwni-Plugin-Version has been read by the connector's request log
		// since that log was built, but nothing ever sent it, so every row
		// recorded a null version.
		//
		// @since 2.6.2
		if ( defined( 'TMWNI_VERSION' ) ) {
			$headers['X-Tmwni-Plugin-Version'] = (string) TMWNI_VERSION;
		}

		// The "Email admin on sync failure" address, so support can tell a
		// merchant their syncing is broken instead of waiting to be told. Sent
		// on every request, and as the literal "none" when the merchant has
		// that notification switched off: the connector only forgets an
		// address it is told to forget, so an omitted header would leave a
		// stale one on file for a merchant who opted out.
		$headers['X-Tmwni-Admin-Email'] = self::support_contact_email();

		$args = [
			'method'  => strtoupper( $method ),
			'timeout' => $timeout,
			'headers' => $headers,
		];

		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		// A 429 means the request was rejected before it was processed — nothing
		// happened in NetSuite, so retrying is safe even for a POST. Wait out the
		// window the server asks for (Retry-After) instead of surfacing a throttle
		// to the merchant as a failed sync. 503 is treated the same: the server is
		// telling us to come back, not that the work failed.
		$attempts = 0;
		do {
			++$attempts;
			$response = $this->request_with_enforced_timeout( $url, $args );

			if ( is_wp_error( $response ) ) {
				break;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 429 !== $code && 503 !== $code ) {
				break;
			}

			if ( $attempts >= self::THROTTLE_MAX_ATTEMPTS ) {
				break;
			}

			// Retry-After is seconds (or an HTTP date, which we ignore rather than
			// risk parsing into a long sleep). Clamp so one unlucky sync can never
			// hold a PHP process open for minutes.
			$retry_after = (int) wp_remote_retrieve_header( $response, 'retry-after' );
			$wait        = $retry_after > 0 ? $retry_after : ( $attempts * 2 );
			$wait        = max( 1, min( self::THROTTLE_MAX_WAIT, $wait ) );

			$this->log_error(
				sprintf( 'Server returned %d (throttled); retrying in %ds (attempt %d of %d).', $code, $wait, $attempts + 1, self::THROTTLE_MAX_ATTEMPTS ),
				[ 'url' => $url ]
			);

			sleep( $wait );
		} while ( true );

		// A cached token can be revoked or expire early on NetSuite's side.
		// Mint a fresh one and try once more before reporting a failure, but
		// not when the connector rejected the site key itself: a new token
		// cannot fix that.
		if ( $sends_ns_token && ! is_wp_error( $response ) && 401 === (int) wp_remote_retrieve_response_code( $response )
			&& 'site_key_invalid' !== ( json_decode( (string) wp_remote_retrieve_body( $response ), true )['code'] ?? '' ) ) {
			$token = TMWNI_NetSuite_M2M::access_token( true );
			if ( ! is_wp_error( $token ) ) {
				$args['headers']['X-Tmwni-NS-Token'] = $token;
				$response = $this->request_with_enforced_timeout( $url, $args );
			}
		}

		if ( is_wp_error( $response ) ) {
			$this->last_error           = $response->get_error_message();
			$this->last_error_diagnosis = $this->classify_connection_error( $this->last_error );
			$this->write_payload_logs( $method, $url, $body, 0, [ 'error' => $this->last_error ] );
			$this->log_error( 'HTTP error: ' . $this->last_error, [ 'url' => $url ] );
			return false;
		}

		$status = wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$json   = json_decode( $raw, true );

		$this->last_http_code = (int) $status;

		$this->write_payload_logs( $method, $url, $body, (int) $status, null !== $json ? $json : $raw );

		if ( $status < 200 || $status >= 300 ) {
			$this->last_error          = $json['error'] ?? $raw;
			$this->last_error_stage    = (string) ( $json['stage'] ?? '' );
			$this->last_error_code     = (string) ( $json['code'] ?? '' );
			$this->last_error_customer = isset( $json['customer'] ) && is_array( $json['customer'] ) ? $json['customer'] : null;
			$this->last_error_details  = self::extract_error_details( is_array( $json ) ? $json : [] );
			$this->log_error( "Server returned {$status}: {$this->last_error}", [ 'url' => $url ] );
			return false;
		}

		return $json['data'] ?? $json ?? [];
	}

	/**
	 * Pick the NetSuite call details out of a connector error body.
	 *
	 * @param array $json Decoded error response.
	 * @return array|null See $last_error_details; null when none were sent.
	 */
	private static function extract_error_details( array $json ): ?array {
		$details = array_intersect_key(
			$json,
			array_flip( [ 'ns_call', 'ns_status', 'ns_error_code', 'ns_request', 'customer_steps' ] )
		);
		$details = array_filter(
			$details,
			static function ( $value ) {
				return null !== $value && '' !== $value && [] !== $value;
			}
		);

		return $details ? $details : null;
	}

	/**
	 * One plain sentence for a log row from $last_error_details, or '' when
	 * there are none.
	 *
	 * The record sent is left out: it can be long, and it goes into the
	 * request file next to the row instead.
	 *
	 * @param array|null $details See $last_error_details.
	 * @return string
	 */
	public static function describe_error_details( ?array $details ): string {
		if ( empty( $details ) ) {
			return '';
		}

		$parts = [];

		if ( ! empty( $details['ns_call'] ) ) {
			$answer  = array_filter(
				[
					! empty( $details['ns_status'] ) ? 'HTTP ' . (int) $details['ns_status'] : '',
					! empty( $details['ns_error_code'] ) ? (string) $details['ns_error_code'] : '',
				]
			);
			$parts[] = 'NetSuite call: ' . $details['ns_call'] . ( $answer ? ' (' . implode( ', ', $answer ) . ')' : '' ) . '.';
		}

		if ( ! empty( $details['customer_steps'] ) && is_array( $details['customer_steps'] ) ) {
			$steps = [];
			foreach ( $details['customer_steps'] as $step ) {
				if ( ! is_array( $step ) || empty( $step['step'] ) ) {
					continue;
				}
				$label   = (string) $step['step'];
				$label  .= isset( $step['value'] ) && '' !== (string) $step['value'] ? ' (' . $step['value'] . ')' : '';
				$steps[] = $label . ': ' . ( $step['result'] ?? '' );
			}
			if ( $steps ) {
				$parts[] = 'Customer lookup: ' . implode( '; ', $steps ) . '.';
			}
		}

		return implode( ' ', $parts );
	}

	/**
	 * Work out which order lines belong to a product bundle.
	 *
	 * WooCommerce Product Bundles records a bundle as a container line plus one
	 * line per component. The container is what resolves to the NetSuite kit,
	 * and that kit already holds the components — so sending the component lines
	 * as well had NetSuite take the stock off them a second time.
	 *
	 * Returns:
	 *   skip   [ order_item_id => true ]  lines to leave out of the payload
	 *   rollup [ container_item_id => [ subtotal, total, total_tax ] ]
	 *          component amounts to fold into their container, which matters
	 *          only when per-item pricing puts the money on the components.
	 *
	 * Everything is guarded by function_exists(): most merchants do not run
	 * Product Bundles, and the plugin must not depend on it. Sites running a
	 * different bundle plugin can supply their own answer through
	 * tm_netsuite_skip_order_line.
	 *
	 * @param WC_Order $order Order being sent.
	 * @return array{skip: array<int, bool>, rollup: array<int, array<string, float>>}
	 */
	private static function map_bundle_lines( WC_Order $order ): array {
		$skip   = [];
		$rollup = [];

		$pb_active = function_exists( 'wc_pb_is_bundled_order_item' );

		foreach ( $order->get_items() as $order_item_id => $item ) {
			$is_bundled = $pb_active ? (bool) wc_pb_is_bundled_order_item( $item, $order ) : false;

			/**
			 * Whether this order line should be left out of the NetSuite payload.
			 *
			 * Bundled components default to true because the NetSuite kit already
			 * contains them. Other bundle or composite plugins can use the same
			 * filter rather than each needing its own branch here.
			 *
			 * @since 2.6.1
			 * @param bool          $is_bundled Whether to drop this line.
			 * @param WC_Order_Item $item       The order line.
			 * @param WC_Order      $order      The order.
			 */
			if ( ! apply_filters( 'tm_netsuite_skip_order_line', $is_bundled, $item, $order ) ) {
				continue;
			}

			$skip[ $order_item_id ] = true;

			// Find the container this component belongs to, so its money is not
			// lost with it. Product Bundles' own helper handles every version's
			// meta layout; without it there is nothing reliable to match on, and
			// the amounts are simply not rolled up.
			if ( ! $pb_active || ! function_exists( 'wc_pb_get_bundled_order_item_container' ) ) {
				continue;
			}

			$container = wc_pb_get_bundled_order_item_container( $item, $order );
			if ( ! $container instanceof WC_Order_Item ) {
				continue;
			}

			$container_id = $container->get_id();
			if ( ! isset( $rollup[ $container_id ] ) ) {
				$rollup[ $container_id ] = [
					'subtotal'  => 0.0,
					'total'     => 0.0,
					'total_tax' => 0.0,
				];
			}

			$rollup[ $container_id ]['subtotal']  += (float) $item->get_subtotal();
			$rollup[ $container_id ]['total']     += (float) $item->get_total();
			$rollup[ $container_id ]['total_tax'] += (float) $item->get_total_tax();
		}

		return [ 'skip' => $skip, 'rollup' => $rollup ];
	}

	/**
	 * Build the refunded-line list the connector matches against the NetSuite
	 * record's own lines.
	 *
	 * Refund-shaped sibling of the item loop in build_order_payload(). Covers
	 * product lines, shipping and fee lines. WooCommerce stores refunded
	 * quantities and totals as negatives; every value here is a positive
	 * magnitude. A line with neither quantity nor amount is left out.
	 *
	 * The connector matches by netsuite_item_id only (a NetSuite REST item line
	 * carries no SKU), and refuses the whole refund if a line with money on it
	 * matches nothing. So a line with neither a NetSuite id nor a SKU is never
	 * emitted: it could only fail the refund. It is reported through
	 * $unmatchable instead, for the caller to refuse or log by name. A line with
	 * a SKU but no id is emitted (netsuite_item_id null); a caller that needs an
	 * id on every line, such as the credit memo strategy, checks for that itself.
	 *
	 * Bundle components roll up to their container exactly as build_order_payload()
	 * folds them into it: the NetSuite record has no line for a component, so its
	 * refunded amount is added to the container's line. A component whose
	 * container cannot be found is reported in $unmatchable.
	 *
	 * Unlike build_order_payload(), the SKU is the raw product SKU and is NOT
	 * passed through tm_netsuite_order_item_search_sku. That was a deliberate
	 * decision to keep this change small.
	 *
	 * Test for emitting a line: was it ever sent to NetSuite as a line on the
	 * order? Product lines always are, so they are emitted even with a null
	 * netsuite_item_id (SKU only); the connector then refuses the refund with
	 * HTTP 400, which is intended: a product that should be on the record but
	 * cannot be matched must not be silently under-credited. Shipping is emitted
	 * only when the shipping line item setting is on with an item chosen, with
	 * that item as its id. Fees are never sent as lines, so they are always
	 * reported in $unmatchable, as is shipping when that setting is off.
	 *
	 * A bundle-component refund can produce a container line with quantity 0 and
	 * a positive amount (the component's quantity is not the container's). That
	 * is intended: the connector treats a matched line with quantity <= 0 and
	 * amount > 0 as "the amount decides" and sends {orderLine, amount} with no
	 * quantity, so it is not a bug.
	 *
	 * An amount-only refund has no lines and returns [].
	 *
	 * @param WC_Order_Refund $refund      The refund.
	 * @param array           $unmatchable Out: refunded lines that cannot be sent,
	 *                                     each [name, quantity, amount, reason].
	 * @return array<int, array{netsuite_item_id: ?int, sku: string, quantity: float, amount: float}>
	 */
	public static function build_refund_lines( WC_Order_Refund $refund, array &$unmatchable = [] ): array {
		$unmatchable = [];
		$parent      = wc_get_order( $refund->get_parent_id() );
		$bundle      = $parent instanceof WC_Order ? self::map_bundle_lines( $parent ) : [ 'skip' => [], 'rollup' => [] ];
		$acc         = [];
		$lines       = [];
		// Money as the merchant sees it elsewhere in WooCommerce (the store's
		// own separators and symbol), for the log-ready reasons below.
		$money = fn( float $amount ): string => html_entity_decode(
			wp_strip_all_tags( wc_price( $amount, [ 'currency' => $refund->get_currency() ] ) ),
			ENT_QUOTES,
			'UTF-8'
		);

		foreach ( $refund->get_items() as $item ) {
			$qty    = abs( (float) $item->get_quantity() );
			$amount = abs( (float) $item->get_total() );
			if ( $qty <= 0 && $amount <= 0 ) {
				// A tax-only refund (quantity and total both zero, tax not) has
				// no line to send, but it is real money. Leaving it out silently
				// would look like an amount-only refund to the caller, which
				// then raises a record for the whole order. Report it instead,
				// so the caller sees "something was left off" and refuses.
				$tax = abs( (float) $item->get_total_tax() );
				if ( $tax > 0 ) {
					$unmatchable[] = [
						'name'     => $item->get_name(),
						'quantity' => 0.0,
						'amount'   => $tax,
						'reason'   => sprintf(
							'Tax is not sent to NetSuite as a line item, so the refund record does not cover the %1$s tax refunded on "%2$s".',
							$money( $tax ),
							$item->get_name()
						),
					];
				}
				continue;
			}

			$orig_id = (int) $item->get_meta( '_refunded_item_id' );
			$source  = $item;

			if ( $orig_id && isset( $bundle['skip'][ $orig_id ] ) ) {
				// A component: the NetSuite record only has its container.
				$component = $parent->get_item( $orig_id );
				$container = $component && function_exists( 'wc_pb_get_bundled_order_item_container' )
					? wc_pb_get_bundled_order_item_container( $component, $parent )
					: null;
				if ( ! $container instanceof WC_Order_Item ) {
					$unmatchable[] = [
						'name'     => $item->get_name(),
						'quantity' => $qty,
						'amount'   => $amount,
						'reason'   => sprintf( '"%s" is a bundle component and its bundle line could not be found on the order, so the refund record does not cover the %s refunded for it.', $item->get_name(), $money( $amount ) ),
					];
					continue;
				}
				$orig_id = $container->get_id();
				$source  = $container;
				// The component's quantity is not the container's.
				$qty = 0.0;
			}

			$key = $orig_id ? $orig_id : 'r' . $item->get_id();
			if ( ! isset( $acc[ $key ] ) ) {
				$acc[ $key ] = [ 'item' => $source, 'qty' => 0.0, 'amount' => 0.0 ];
			}
			$acc[ $key ]['qty']    += $qty;
			$acc[ $key ]['amount'] += $amount;
		}

		foreach ( $acc as $row ) {
			$src          = $row['item'];
			$product_id   = $src->get_product_id();
			$variation_id = $src->get_variation_id();
			$product      = $variation_id ? wc_get_product( $variation_id ) : wc_get_product( $product_id );
			$ns_id        = (int) get_post_meta( $variation_id ? $variation_id : $product_id, TMWNI_Settings::$ns_product_id, true );
			$sku          = $product ? (string) $product->get_sku() : '';

			if ( ! $ns_id && '' === $sku ) {
				$unmatchable[] = [
					'name'     => $src->get_name(),
					'quantity' => $row['qty'],
					'amount'   => $row['amount'],
					'reason'   => sprintf( '"%s" has no NetSuite item id and no SKU, so it cannot be matched to a NetSuite line and the refund record does not cover the %s refunded for it.', $src->get_name(), $money( $row['amount'] ) ),
				];
				continue;
			}

			$lines[] = [
				'netsuite_item_id' => $ns_id ? $ns_id : null,
				'sku'              => $sku,
				'quantity'         => $row['qty'],
				'amount'           => $row['amount'],
			];
		}

		// Shipping and fees: refuse loudly only for money NetSuite was sent as a
		// line. The order puts shipping on the record as its own line only when
		// the shipping line item setting is on and an item is chosen, and it
		// never sends fees as lines, so for those there is nothing on the
		// NetSuite record to match and emitting them would make the connector
		// refuse an otherwise valid refund.
		global $TMWNI_OPTIONS;
		// Same reading as the order sync (is_enabled), so a legacy 'off' string
		// counts as off here exactly as it did when the order was sent.
		$ship_on = TMWNI_Settings::is_enabled( $TMWNI_OPTIONS['ns_order_shiping_line_item_enable'] ?? null );
		$ship_id = $ship_on ? (int) ( $TMWNI_OPTIONS['ns_order_shiping_line_item'] ?? 0 ) : 0;

		foreach ( $refund->get_shipping_methods() as $method ) {
			$amount = abs( (float) $method->get_total() );
			if ( $amount <= 0 ) {
				continue;
			}
			if ( ! $ship_id ) {
				$unmatchable[] = [
					'name'     => $method->get_name(),
					'quantity' => 1.0,
					'amount'   => $amount,
					'reason'   => sprintf(
						'Shipping is not sent to NetSuite as a line item (the shipping line item setting is off or has no item chosen), so the refund record does not cover the %1$s refunded for the "%2$s" shipping line.',
						$money( $amount ),
						$method->get_name()
					),
				];
				continue;
			}
			$lines[] = [
				'netsuite_item_id' => $ship_id,
				'sku'              => (string) ( $method->get_method_id() ? $method->get_method_id() : 'shipping' ),
				'quantity'         => 1.0,
				'amount'           => $amount,
			];
		}

		foreach ( $refund->get_fees() as $fee ) {
			$amount = abs( (float) $fee->get_total() );
			if ( $amount <= 0 ) {
				continue;
			}
			$unmatchable[] = [
				'name'     => $fee->get_name(),
				'quantity' => 1.0,
				'amount'   => $amount,
				'reason'   => sprintf(
					'Fees are not sent to NetSuite as line items, so the refund record does not cover the %1$s "%2$s" fee.',
					$money( $amount ),
					$fee->get_name()
				),
			];
		}

		return $lines;
	}

	/**
	 * Send one WooCommerce refund to NetSuite as a Credit Memo, then, when
	 * money was collected, a Customer Refund (the credit-memo refund strategy).
	 *
	 * The chain is Invoice -> Credit Memo -> Customer Refund, one connector
	 * call per step. It does not write to the log itself: it returns the rows
	 * in order and the caller writes every one, so no exit can go unlogged.
	 *
	 * Before anything is sent it refuses, and sends nothing, when the chain
	 * could not finish or would credit the wrong amount: no invoice id on the
	 * order, no Refund Method configured (NetSuite rejects a Customer Refund
	 * without one, which would leave an orphan Credit Memo), a refunded
	 * product line with no NetSuite item id, or no lines at all (the connector
	 * reads empty lines as "credit the whole invoice").
	 *
	 * Amount. Fees, tax-only items and shipping that is not sent as a line are
	 * left out of `lines` (see build_refund_lines()), so the refund's gross
	 * amount can exceed what the lines are worth. The Credit Memo is worth its
	 * lines, and the connector applies `amount` to the invoice, so sending the
	 * gross would ask NetSuite to apply more than the memo holds and the apply
	 * would fail. `amount` is therefore the sum of the lines actually sent. The
	 * difference is logged (status '1') so the merchant can see the gap; the
	 * left-off items and their reasons are logged as well. Tax charged by
	 * NetSuite on the lines is not known here, so a memo worth slightly more
	 * than `amount` is left partly unapplied, which is safe; the reverse is not.
	 *
	 * Ids are saved on the refund object the moment each record exists, so
	 * if the Customer Refund fails the Credit Memo id is already stored, and a
	 * retry resumes at the Customer Refund instead of crediting twice. Both
	 * calls also carry an external id (WC-CM-{refund}, WC-CR-{refund}) that the
	 * connector looks up first, which covers a response that was lost.
	 *
	 * When NetSuite applied the Credit Memo to an open invoice balance, no
	 * money was collected, so no Customer Refund is created and the log says why.
	 *
	 * @param int $order_id  WooCommerce order ID.
	 * @param int $refund_id WooCommerce refund ID.
	 * @return array{ns_credit_memo_id: ?int, ns_customer_refund_id: ?int, error: ?string, retryable: bool, log: array<int, array{0: string, 1: string}>}
	 *         `log` is a list of [status, message] rows to write in order.
	 *         `error` is null on success, including a deliberate Customer Refund skip.
	 *         `retryable` is true only for a transient failure worth trying again.
	 */
	public function create_credit_memo_refund( int $order_id, int $refund_id ): array {
		$result = [
			'ns_credit_memo_id'     => null,
			'ns_customer_refund_id' => null,
			'error'                 => null,
			'retryable'             => false,
			'log'                   => [],
		];
		$say    = static function ( string $status, string $message ) use ( &$result ): void {
			$result['log'][] = [ $status, $message ];
		};
		$fail   = static function ( string $message, bool $retryable = false ) use ( &$result, $say ): array {
			$result['error']     = $message;
			$result['retryable'] = $retryable;
			$say( '0', $message );
			return $result;
		};
		$label  = sprintf( 'Refund %1$d on WooCommerce Order ID = %2$d', $refund_id, $order_id );

		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order instanceof WC_Order || ! $refund instanceof WC_Order_Refund ) {
			return $fail( sprintf( '%s: the order or the refund could not be loaded, so nothing was sent to NetSuite.', $label ) );
		}

		$credit_memo_id  = (int) $refund->get_meta( TMWNI_Settings::$ns_credit_memo_id );
		$customer_refund = (int) $refund->get_meta( TMWNI_Settings::$ns_customer_refund_id );
		if ( $customer_refund ) {
			$result['ns_credit_memo_id']     = $credit_memo_id ? $credit_memo_id : null;
			$result['ns_customer_refund_id'] = $customer_refund;
			$say( '1', sprintf( '%s was already sent to NetSuite (Credit Memo %d, Customer Refund %d). Nothing more to do.', $label, $credit_memo_id, $customer_refund ) );
			return $result;
		}

		// What the refund covers, and what it cannot.
		$unmatchable = [];
		$lines       = self::build_refund_lines( $refund, $unmatchable );
		foreach ( $unmatchable as $left_off ) {
			$say( '1', sprintf( '%s: %s', $label, $left_off['reason'] ?? '' ) );
		}

		// Pre-flight. Every cause that applies is logged, not only the first.
		$invoice_id = (int) tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_invoice_id, true );
		global $TMWNI_OPTIONS;
		$method_id  = trim( (string) ( $TMWNI_OPTIONS['ns_refund_payment_method_id'] ?? '' ) );
		$account_id = trim( (string) ( $TMWNI_OPTIONS['ns_refund_account_id'] ?? '' ) );

		$refusals = [];
		if ( ! $invoice_id && ! $credit_memo_id ) {
			$refusals[] = sprintf( '%s was not sent to NetSuite: the order has no NetSuite invoice, and a Credit Memo is raised against an invoice. Create the invoice (or choose the Return Authorization refund strategy), then refund again.', $label );
		}
		if ( '' === $method_id ) {
			$refusals[] = sprintf( '%s was not sent to NetSuite: no refund payment method is set. NetSuite will not create a Customer Refund without a Refund Method, which would leave a Credit Memo with nothing paid out. Set "Refund payment method ID" in Order settings, then refund again.', $label );
		}
		$unmatched_items = [];
		foreach ( $lines as $line ) {
			if ( empty( $line['netsuite_item_id'] ) ) {
				$unmatched_items[] = '' !== (string) ( $line['sku'] ?? '' ) ? (string) $line['sku'] : 'unknown item';
			}
		}
		if ( $unmatched_items ) {
			$refusals[] = sprintf( '%1$s was not sent to NetSuite: refunded product(s) %2$s have no NetSuite item id, so they cannot be matched to a line on the invoice and the Credit Memo would under-credit. Sync the product(s) so they have a NetSuite item id, then refund again.', $label, implode( ', ', array_unique( $unmatched_items ) ) );
		}
		if ( ! $lines ) {
			$refusals[] = $unmatchable
				? sprintf( '%s: no NetSuite record was created. Nothing the refund covers exists as a line on the NetSuite invoice, and a Credit Memo with no lines would credit the whole invoice. The amounts not covered are listed above.', $label )
				: sprintf( '%s was not sent to NetSuite: it is an amount-only refund with no refunded lines, and a Credit Memo with no lines would credit the whole invoice. Create the Credit Memo in NetSuite by hand.', $label );
		}
		if ( $refusals ) {
			$result['error'] = implode( ' ', $refusals );
			foreach ( $refusals as $refusal ) {
				$say( '0', $refusal );
			}
			return $result;
		}

		// Reconcile the amount with the lines actually sent (see docblock).
		$lines_total = round( array_sum( array_map( static fn( $l ) => (float) $l['amount'], $lines ) ), 2 );
		$gross       = round( abs( (float) $refund->get_amount() ), 2 );
		$gap         = round( $gross - $lines_total, 2 );
		$amount      = $lines_total;
		if ( abs( $gap ) >= 0.01 ) {
			$say(
				'1',
				sprintf(
					'%1$s: the refund is %2$s but the lines sent to NetSuite add up to %3$s, so the Credit Memo is applied for %3$s and the %4$s difference is not on the NetSuite records. It is the tax, fees or shipping that the NetSuite invoice does not carry as separate lines (listed above where known).',
					$label,
					number_format( $gross, 2, '.', '' ),
					number_format( $lines_total, 2, '.', '' ),
					number_format( abs( $gap ), 2, '.', '' )
				)
			);
		}

		$date_created = $refund->get_date_created();
		$refund_date  = $date_created ? $date_created->date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
		$only_ids     = array_map(
			static fn( $l ) => [
				'netsuite_item_id' => (int) $l['netsuite_item_id'],
				'quantity'         => (float) $l['quantity'],
				'amount'           => (float) $l['amount'],
			],
			$lines
		);

		// Step 1: the Credit Memo, unless an earlier attempt already made it.
		if ( ! $credit_memo_id ) {
			$this->set_log_context( 'refund-add', $order_id );
			$response = $this->post(
				'/api/orders/' . $invoice_id . '/credit-memo',
				[
					'amount'      => $amount,
					'lines'       => $only_ids,
					'external_id' => 'WC-CM-' . $refund_id,
					'apply'       => true,
					'order_id'    => $order_id,
					'reason'      => (string) $refund->get_reason(),
					'refund_date' => $refund_date,
				]
			);
			$cm_id = is_array( $response ) ? (int) ( $response['ns_credit_memo_id'] ?? 0 ) : 0;
			if ( ! $cm_id ) {
				$http      = (int) $this->last_http_code;
				$retryable = 0 === $http || $http >= 500;
				$detail    = $this->last_error ? $this->last_error : 'Unknown error.';
				return $fail(
					sprintf( '%s: the Credit Memo could not be created against invoice %d, and nothing was created in NetSuite. NetSuite said: %s', $label, $invoice_id, $detail ),
					$retryable
				);
			}

			// Save before anything else can fail. The applied amount is saved
			// with it, so a resumed job still knows whether a refund is due.
			$credit_memo_id = $cm_id;
			$refund->update_meta_data( TMWNI_Settings::$ns_credit_memo_id, $cm_id );
			if ( ! empty( $response['warning'] ) && ! isset( $response['amount_applied'] ) ) {
				// The connector made the memo but NetSuite refused to apply it
				// (it returns 201 with a warning and no amount_applied). On a
				// partly paid invoice that is the case where a full Customer
				// Refund would repay money the invoice balance should absorb.
				$refund->update_meta_data( TMWNI_Settings::$ns_credit_memo_applied, self::CREDIT_MEMO_APPLY_FAILED );
			} elseif ( array_key_exists( 'amount_applied', $response ) ) {
				$refund->update_meta_data( TMWNI_Settings::$ns_credit_memo_applied, (string) ( (float) $response['amount_applied'] ) );
			}
			$refund->save_meta_data();

			$note = ! empty( $response['reused'] ) ? ' NetSuite already had this Credit Memo from an earlier attempt, so it was reused.' : '';
			if ( ! empty( $response['warning'] ) ) {
				$note .= ' ' . $response['warning'];
			}

			// Lines the connector could not place on the invoice. The pre-flight
			// check above only catches a product with no NetSuite item id at
			// all; this is the other case — it has one, but the invoice carries
			// no line it could be matched to, so the Credit Memo credits less
			// than WooCommerce refunded. The memo exists, so this is reported
			// rather than treated as a failure.
			if ( ! empty( $response['unmatched_lines'] ) && is_array( $response['unmatched_lines'] ) ) {
				$names = array();
				foreach ( $response['unmatched_lines'] as $line ) {
					if ( ! is_array( $line ) ) {
						continue;
					}
					$names[] = '' !== (string) ( $line['sku'] ?? '' )
						? (string) $line['sku']
						: 'NetSuite item ' . (string) ( $line['netsuite_item_id'] ?? '?' );
				}
				if ( $names ) {
					$note .= sprintf(
						' WARNING: refunded line(s) %s could not be matched to a line on invoice %d, so the Credit Memo credits less than was refunded in WooCommerce. Check the Credit Memo in NetSuite.',
						implode( ', ', array_unique( $names ) ),
						$invoice_id
					);
				}
			}
			$say( '1', sprintf( '%s: NetSuite Credit Memo Internal ID: %d, raised against invoice %d for the %d refunded line(s) sent, amount %s.%s', $label, $cm_id, $invoice_id, count( $lines ), number_format( $amount, 2, '.', '' ), $note ) );
		}
		$result['ns_credit_memo_id'] = $credit_memo_id;

		$applied = (string) $refund->get_meta( TMWNI_Settings::$ns_credit_memo_applied );

		// Apply failed: do not move money automatically. Also what a resumed
		// job sees, since the marker is stored with the memo id.
		if ( self::CREDIT_MEMO_APPLY_FAILED === $applied ) {
			$result['error'] = sprintf( '%1$s: Credit Memo %2$d exists in NetSuite but was not applied to invoice %3$d, so no Customer Refund was created.', $label, $credit_memo_id, $invoice_id );
			$say(
				'0',
				sprintf(
					'%1$s: Credit Memo %2$d (amount %3$s) was created in NetSuite but could not be applied to invoice %4$d, so no Customer Refund was created and no money was moved. Apply the Credit Memo, or refund the customer, by hand in NetSuite.',
					$label,
					$credit_memo_id,
					number_format( $amount, 2, '.', '' ),
					$invoice_id
				)
			);
			return $result;
		}

		// No refund is due when the credit settled an open invoice balance.
		if ( '' !== $applied && (float) $applied > 0 ) {
			$say( '1', sprintf( '%1$s: no Customer Refund was created. Credit Memo %2$d was applied to the open balance of invoice %3$d (%4$s), so no payment was collected and none is owed back.', $label, $credit_memo_id, $invoice_id, number_format( (float) $applied, 2, '.', '' ) ) );
			return $result;
		}

		// Step 2: the Customer Refund that returns the money.
		$body = [
			'amount'            => $amount,
			'payment_method_id' => $method_id,
			'order_id'          => $order_id,
			'refund_date'       => $refund_date,
			'external_id'       => 'WC-CR-' . $refund_id,
		];
		if ( '' !== $account_id ) {
			$body['account_id'] = $account_id;
		}
		$this->set_log_context( 'refund-add', $order_id );
		$response = $this->post( '/api/orders/' . $credit_memo_id . '/customer-refund', $body );
		$cr_id    = is_array( $response ) ? (int) ( $response['ns_customer_refund_id'] ?? 0 ) : 0;
		if ( ! $cr_id ) {
			$http      = (int) $this->last_http_code;
			$retryable = 0 === $http || $http >= 500;
			$detail    = $this->last_error ? $this->last_error : 'Unknown error.';
			return $fail(
				sprintf( '%1$s: Credit Memo %2$d was created in NetSuite and its id is saved, but the Customer Refund step failed. %3$sNetSuite said: %4$s', $label, $credit_memo_id, $retryable ? 'It will be resumed at the Customer Refund, not recreated. ' : 'Fix the cause, or create the Customer Refund from the Credit Memo in NetSuite. ', $detail ),
				$retryable
			);
		}

		$refund->update_meta_data( TMWNI_Settings::$ns_customer_refund_id, $cr_id );
		$refund->save_meta_data();
		$result['ns_customer_refund_id'] = $cr_id;
		$say( '1', sprintf( "%s: 'Refund Add' operation successful. NetSuite Credit Memo Internal ID: %d, Customer Refund Internal ID: %d, amount %s.", $label, $credit_memo_id, $cr_id, number_format( $amount, 2, '.', '' ) ) );
		return $result;
	}

	/**
	 * Build a clean order payload from a WC_Order for the Node server.
	 *
	 * @param WC_Order $order
	 * @return array
	 */
	public static function build_order_payload( WC_Order $order, bool $is_update = false ): array {
		$items  = [];
		$bundle = self::map_bundle_lines( $order );

		foreach ( $order->get_items() as $order_item_id => $item ) {
			// A bundle's components are already inside the NetSuite kit that the
			// container line resolves to. Sending them as lines of their own made
			// NetSuite take the stock off twice.
			if ( isset( $bundle['skip'][ $order_item_id ] ) ) {
				continue;
			}

			$product_id   = $item->get_product_id();
			$variation_id = $item->get_variation_id();
			$product      = $variation_id ? wc_get_product( $variation_id ) : wc_get_product( $product_id );
			$ns_id        = $variation_id
				? get_post_meta( $variation_id, TMWNI_Settings::$ns_product_id, true )
				: get_post_meta( $product_id, TMWNI_Settings::$ns_product_id, true );

			$line_qty      = (float) $item->get_quantity();
			$line_subtotal = (float) $item->get_subtotal();
			$line_total    = (float) $item->get_total();
			$line_tax      = (float) $item->get_total_tax();

			// Product Bundles with per-item pricing puts the money on the
			// component lines and leaves the container at zero. Those components
			// are the lines we just dropped, so without this the kit would reach
			// NetSuite priced at nothing and the sales order would not match the
			// WooCommerce total. Fold their amounts into the container instead.
			// With per-item pricing off the container already carries the price
			// and there is nothing to add.
			if ( isset( $bundle['rollup'][ $order_item_id ] ) ) {
				$line_subtotal += (float) $bundle['rollup'][ $order_item_id ]['subtotal'];
				$line_total    += (float) $bundle['rollup'][ $order_item_id ]['total'];
				$line_tax      += (float) $bundle['rollup'][ $order_item_id ]['total_tax'];
			}

			$line_unit_price = $line_qty > 0
				? round( $line_subtotal / $line_qty, 6 )
				: ( $product ? (float) $product->get_price() : 0 );

			$items[] = [
				'product_id'           => $product_id,
				'variation_id'         => $variation_id,
				// Filterable so an add-on can match NetSuite on something other
				// than the product's own SKU — a parent SKU, a supplier code.
				// Same filter the SOAP order path uses, so an add-on written for
				// one mode works unchanged in the other.
				'sku'                  => (string) apply_filters(
					'tm_netsuite_order_item_search_sku',
					$product ? $product->get_sku() : '',
					$product_id,
					$variation_id
				),
				'name'                 => $item->get_name(),
				'quantity'             => $item->get_quantity(),
				// Totals come from the locals above, not straight off the item,
				// so a bundle container carries its components' amounts.
				'total'                => $line_total,
				'subtotal'             => $line_subtotal,
				'total_tax'            => $line_tax,
				// Per-unit price for THIS order line, not the product's catalogue
				// price. get_price() returns the current shop price, which for a
				// wholesale or role-priced customer is the MSRP — so NetSuite
				// received a rate that contradicted the amount
				// (Qty 1 x Rate 499.99 = Amount 288.00) and the line did not add up.
				// Derive it from the line's own subtotal so rate x quantity always
				// equals the amount we send.
				'unit_price'           => $line_unit_price,
				'netsuite_internal_id' => $ns_id ? $ns_id : null,
				'location_id'          => $variation_id
					? get_post_meta( $variation_id, 'ns_item_location_id', true )
					: get_post_meta( $product_id, 'ns_item_location_id', true ),
			];
		}

		$shipping_methods = array_values(
			array_map(
				fn( $m ) => [ 'method_id' => $m->get_method_id(), 'title' => $m->get_name() ],
				$order->get_shipping_methods()
			)
		);

		// Whether the connector will UPDATE the NetSuite customer rather than
		// create it. Assuming "create" here meant no customer rule flagged "skip
		// when updating" was ever skipped during an order sync — and since most
		// customers reach NetSuite as a side-effect of an order, the flag had no
		// effect at all on that path: the field was re-sent on every order,
		// overwriting whatever had been set in NetSuite since.
		//
		// Resolved the same way build_customer_payload() resolves ns_internal_id,
		// so both paths agree: user meta, then the guest-order meta, then the
		// local-email lookup that recovers an ID from a past guest checkout or a
		// second WP account.
		$order_user_id     = (int) $order->get_user_id();
		$known_ns_customer = $order_user_id
			? (int) get_user_meta( $order_user_id, TMWNI_Settings::$ns_customer_id, true )
			: 0;
		if ( ! $known_ns_customer ) {
			$known_ns_customer = (int) tm_ns_get_post_meta( $order->get_id(), TMWNI_Settings::$ns_guest_customer_id, true );
		}
		if ( ! $known_ns_customer ) {
			$local_match       = self::find_local_ns_ids_by_email( $order->get_billing_email(), $order_user_id );
			$known_ns_customer = (int) ( $local_match['ns_internal_id'] ?? 0 );
		}
		$customer_is_update = $known_ns_customer > 0;

		return [
			'order_id'             => $order->get_id(),
			'order_status'         => $order->get_status(),
			'order_currency'       => $order->get_currency(),
			'order_total'          => $order->get_total(),
			'total_tax'            => $order->get_total_tax(),
			'total_shipping'       => $order->get_total_shipping(),
			'discount_total'       => $order->get_discount_total(),
			'coupon_codes'         => array_values( (array) $order->get_coupon_codes() ),
			'payment_method'       => $order->get_payment_method(),
			'customer_id'          => $order->get_user_id(),
			'customer_email'       => $order->get_billing_email(),
			// $known_ns_customer, not a fresh user-meta read.
			//
			// The resolution above already walks user meta, then the guest-order
			// meta, then the local-email lookup — and its result was being used
			// only to decide create-vs-update, while the connector was sent the
			// bare user-meta value. So whenever WordPress knew the NetSuite ID
			// from a past guest checkout or a second WP account, it kept that
			// knowledge to itself: the connector received no ID, fell through to
			// its email and company searches, and created a duplicate customer
			// for someone already linked to an established NetSuite account.
			'ns_customer_id'       => self::zero_to_null( (int) $known_ns_customer ),
			'ns_guest_customer_id' => self::zero_to_null( (int) tm_ns_get_post_meta( $order->get_id(), TMWNI_Settings::$ns_guest_customer_id, true ) ),
			'ns_contact_id'        => self::zero_to_null( (int) ( $order->get_user_id()
				? get_user_meta( $order->get_user_id(), TMWNI_Settings::$ns_contact_id, true )
				: tm_ns_get_post_meta( $order->get_id(), TMWNI_Settings::$ns_contact_id, true ) ) ),
			'billing'              => [
				'first_name' => $order->get_billing_first_name(),
				'last_name'  => $order->get_billing_last_name(),
				'company'    => $order->get_billing_company(),
				'address_1'  => $order->get_billing_address_1(),
				'address_2'  => $order->get_billing_address_2(),
				'city'       => $order->get_billing_city(),
				'state'      => self::state_for_netsuite( $order->get_billing_state(), $order->get_billing_country(), $order->get_id() ),
				'postcode'   => $order->get_billing_postcode(),
				'country'    => $order->get_billing_country(),
				'email'      => $order->get_billing_email(),
				'phone'      => $order->get_billing_phone(),
			],
			'shipping'             => [
				'first_name' => $order->get_shipping_first_name(),
				'last_name'  => $order->get_shipping_last_name(),
				'company'    => $order->get_shipping_company(),
				'address_1'  => $order->get_shipping_address_1(),
				'address_2'  => $order->get_shipping_address_2(),
				'city'       => $order->get_shipping_city(),
				'state'      => self::state_for_netsuite( $order->get_shipping_state(), $order->get_shipping_country(), $order->get_id() ),
				'postcode'   => $order->get_shipping_postcode(),
				'country'    => $order->get_shipping_country(),
				// WooCommerce has a separate shipping phone; it was never sent, so
				// NetSuite's shipping address had no contact number on it.
				// (method_exists: WooCommerce added it in 5.6.)
				'phone'      => method_exists( $order, 'get_shipping_phone' ) ? $order->get_shipping_phone() : '',
			],
			'shipping_methods'     => $shipping_methods,
			'items'                => $items,
			// Conditional-mapping rules resolved against this order's Woo data.
			'ns_fields'            => self::build_conditional_fields(
				(array) get_option( 'order_cm_options', [] ),
				$order,
				(int) $order->get_user_id(),
				$is_update
			),
			// Customer rules + settings too — Node may create the customer during order sync.
			'customer_ns_fields'   => self::build_conditional_fields(
				(array) get_option( 'customer_cm_options', [] ),
				$order,
				$order_user_id,
				$customer_is_update
			),
			// The connector drops these once it knows the customer was matched
			// rather than created — see collect_skip_on_update_keys().
			'customer_ns_fields_skip_on_update' => self::collect_skip_on_update_keys( (array) get_option( 'customer_cm_options', [] ) ),
			'customer_settings'    => self::get_customer_sync_settings(),
			'meta'                 => [
				'woo_options' => self::get_relevant_options(),
			],
		];
	}

	/**
	 * Build a customer payload from a WP user ID for the Node server.
	 *
	 * @param int      $customer_id  WP user ID.
	 * @param int      $order_id     Associated order ID (0 for standalone sync).
	 * @return array
	 */
	public static function build_customer_payload( int $customer_id, int $order_id = 0 ): array {
		$user = get_userdata( $customer_id );
		if ( ! $user ) {
			return [];
		}

		$customer = new WC_Customer( $customer_id );

		$ns_internal_id = self::zero_to_null( (int) get_user_meta( $customer_id, TMWNI_Settings::$ns_customer_id, true ) );
		$ns_contact_id  = self::zero_to_null( (int) get_user_meta( $customer_id, TMWNI_Settings::$ns_contact_id, true ) );

		// This user has never synced before — before asking the connector to do a
		// live NetSuite search (or worse, create a duplicate), check whether we
		// already know this email's NetSuite IDs from a DIFFERENT WordPress user
		// or a past guest checkout. A local DB lookup is faster and catches cases
		// the NetSuite-side email search might miss (e.g. someone who registered
		// an account after checking out as a guest with the same email).
		if ( ! $ns_internal_id ) {
			$local_match    = self::find_local_ns_ids_by_email( $user->user_email, $customer_id );
			$ns_internal_id = $local_match['ns_internal_id'];
			$ns_contact_id  = $ns_contact_id ? $ns_contact_id : $local_match['ns_contact_id'];
		}

		$order_for_cm = $order_id ? wc_get_order( $order_id ) : false;

		return [
			'customer_id'      => $customer_id,
			'order_id'         => $order_id,
			'email'            => $user->user_email,
			'first_name'       => $customer->get_first_name(),
			'last_name'        => $customer->get_last_name(),
			'ns_internal_id'   => $ns_internal_id,
			'ns_contact_id'    => $ns_contact_id,
			'billing'          => [
				'first_name' => $customer->get_billing_first_name(),
				'last_name'  => $customer->get_billing_last_name(),
				'company'    => $customer->get_billing_company(),
				'address_1'  => $customer->get_billing_address_1(),
				'address_2'  => $customer->get_billing_address_2(),
				'city'       => $customer->get_billing_city(),
				'state'      => self::state_for_netsuite( $customer->get_billing_state(), $customer->get_billing_country(), $customer_id ),
				'postcode'   => $customer->get_billing_postcode(),
				'country'    => $customer->get_billing_country(),
				'email'      => $customer->get_billing_email(),
				'phone'      => $customer->get_billing_phone(),
			],
			'shipping'         => [
				'first_name' => $customer->get_shipping_first_name(),
				'last_name'  => $customer->get_shipping_last_name(),
				'company'    => $customer->get_shipping_company(),
				'address_1'  => $customer->get_shipping_address_1(),
				'address_2'  => $customer->get_shipping_address_2(),
				'city'       => $customer->get_shipping_city(),
				'state'      => self::state_for_netsuite( $customer->get_shipping_state(), $customer->get_shipping_country(), $customer_id ),
				'postcode'   => $customer->get_shipping_postcode(),
				'country'    => $customer->get_shipping_country(),
				'phone'      => method_exists( $customer, 'get_shipping_phone' ) ? $customer->get_shipping_phone() : '',
			],
			'ns_fields'        => self::build_conditional_fields(
				(array) get_option( 'customer_cm_options', [] ),
				$order_for_cm ? $order_for_cm : null,
				$customer_id,
				! empty( $ns_internal_id )
			),
			'ns_fields_skip_on_update' => self::collect_skip_on_update_keys( (array) get_option( 'customer_cm_options', [] ) ),
			'settings'         => self::get_customer_sync_settings(),
		];
	}

	/**
	 * Look up known NetSuite customer/contact IDs for an email address, purely
	 * from WordPress's own database — no NetSuite call. Checks other WP user
	 * accounts first (most reliable: same login, previously synced), then falls
	 * back to a past guest-checkout order carrying the same email.
	 *
	 * @param string $email              Email to match.
	 * @param int    $exclude_customer_id Current user ID, excluded from the user search.
	 * @return array{ns_internal_id: ?int, ns_contact_id: ?int}
	 */
	public static function find_local_ns_ids_by_email( string $email, int $exclude_customer_id = 0 ): array {
		$none  = [ 'ns_internal_id' => null, 'ns_contact_id' => null ];
		$email = sanitize_email( $email );
		if ( '' === $email ) {
			return $none;
		}

		global $wpdb;

		// 1. Another WordPress user account with the same email, already synced.
		$user_row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT um1.meta_value AS ns_internal_id, um2.meta_value AS ns_contact_id
				 FROM {$wpdb->users} u
				 INNER JOIN {$wpdb->usermeta} um1 ON um1.user_id = u.ID AND um1.meta_key = %s
				 LEFT JOIN {$wpdb->usermeta} um2 ON um2.user_id = u.ID AND um2.meta_key = %s
				 WHERE u.user_email = %s AND u.ID != %d
				 ORDER BY u.ID DESC
				 LIMIT 1",
				TMWNI_Settings::$ns_customer_id,
				TMWNI_Settings::$ns_contact_id,
				$email,
				$exclude_customer_id
			)
		);
		if ( $user_row && ! empty( $user_row->ns_internal_id ) ) {
			return [
				'ns_internal_id' => (int) $user_row->ns_internal_id,
				'ns_contact_id'  => ! empty( $user_row->ns_contact_id ) ? (int) $user_row->ns_contact_id : null,
			];
		}

		// 2. A past guest-checkout order with the same billing email.
		// Combining billing_email with meta_query in a single wc_get_orders()
		// call unreliably returns nothing (each filters correctly alone, not
		// together) — so filter by email first, then check each order's meta
		// directly. Recent orders for one email are always a short list.
		$order_ids = wc_get_orders( [
			'limit'         => 10,
			'orderby'       => 'date',
			'order'         => 'DESC',
			'return'        => 'ids',
			'billing_email' => $email,
		] );
		foreach ( $order_ids as $order_id ) {
			$ns_id = (int) tm_ns_get_post_meta( $order_id, TMWNI_Settings::$ns_guest_customer_id, true );
			if ( $ns_id > 0 ) {
				return [ 'ns_internal_id' => $ns_id, 'ns_contact_id' => null ];
			}
		}

		return $none;
	}

	/**
	 * Build a guest customer payload from a WC_Order for the Node server.
	 *
	 * @param WC_Order $order
	 * @return array
	 */
	public static function build_guest_customer_payload( WC_Order $order ): array {
		$ns_internal_id = self::zero_to_null( (int) tm_ns_get_post_meta( $order->get_id(), TMWNI_Settings::$ns_guest_customer_id, true ) );
		$ns_contact_id  = self::zero_to_null( (int) tm_ns_get_post_meta( $order->get_id(), TMWNI_Settings::$ns_contact_id, true ) );

		// This order has never synced before — check WordPress's own DB (a
		// registered account, or an earlier guest order) for a known NetSuite
		// ID under the same email before asking the connector to search/create.
		if ( ! $ns_internal_id ) {
			$local_match    = self::find_local_ns_ids_by_email( $order->get_billing_email(), 0 );
			$ns_internal_id = $local_match['ns_internal_id'];
			$ns_contact_id  = $ns_contact_id ? $ns_contact_id : $local_match['ns_contact_id'];
		}

		return [
			'order_id'         => $order->get_id(),
			'email'            => $order->get_billing_email(),
			'first_name'       => $order->get_billing_first_name(),
			'last_name'        => $order->get_billing_last_name(),
			'ns_internal_id'   => $ns_internal_id,
			'ns_contact_id'    => $ns_contact_id,
			'billing'          => [
				'first_name' => $order->get_billing_first_name(),
				'last_name'  => $order->get_billing_last_name(),
				'company'    => $order->get_billing_company(),
				'address_1'  => $order->get_billing_address_1(),
				'address_2'  => $order->get_billing_address_2(),
				'city'       => $order->get_billing_city(),
				'state'      => self::state_for_netsuite( $order->get_billing_state(), $order->get_billing_country(), $order->get_id() ),
				'postcode'   => $order->get_billing_postcode(),
				'country'    => $order->get_billing_country(),
				'email'      => $order->get_billing_email(),
				'phone'      => $order->get_billing_phone(),
			],
			'shipping'         => [
				'first_name' => $order->get_shipping_first_name(),
				'last_name'  => $order->get_shipping_last_name(),
				'company'    => $order->get_shipping_company(),
				'address_1'  => $order->get_shipping_address_1(),
				'address_2'  => $order->get_shipping_address_2(),
				'city'       => $order->get_shipping_city(),
				'state'      => self::state_for_netsuite( $order->get_shipping_state(), $order->get_shipping_country(), $order->get_id() ),
				'postcode'   => $order->get_shipping_postcode(),
				'country'    => $order->get_shipping_country(),
				// WooCommerce has a separate shipping phone; it was never sent, so
				// NetSuite's shipping address had no contact number on it.
				// (method_exists: WooCommerce added it in 5.6.)
				'phone'      => method_exists( $order, 'get_shipping_phone' ) ? $order->get_shipping_phone() : '',
			],
			'ns_fields'        => self::build_conditional_fields(
				(array) get_option( 'customer_cm_options', [] ),
				$order,
				0,
				! empty( $ns_internal_id )
			),
			'ns_fields_skip_on_update' => self::collect_skip_on_update_keys( (array) get_option( 'customer_cm_options', [] ) ),
			'settings'         => self::get_customer_sync_settings(),
		];
	}

	/**
	 * Customer-tab settings the Node server needs to build/match customer records.
	 *
	 * @return array
	 */
	public static function get_customer_sync_settings(): array {
		global $TMWNI_OPTIONS;

		$keys = [
			'disableEmailCustomerSearch',
			'allowCompanyBasedSearch',
			'enableSendCustomersAsCo',
			'enableCustomerAsCompany',
			'enableContactCreate',
			'disableCustomerUpdate',
			'addressUpdateInsteadOfNewAddress',
			'isEntityIdAuto',
			'customer_subsidiary',
		];

		// A key missing from the global was silently dropped, and the connector
		// then applied its own default. That is how "Order record type =
		// CashSale" became a Sales Order: the setting was saved, but whatever
		// context built this payload had not loaded it, so it was never sent
		// and nothing said so.
		//
		// Reading the settings directly when the global is short closes the
		// whole class of bug rather than one key. getTabSettings() memoises, so
		// the fallback costs at most one read per request.
		$out      = [];
		$fallback = null;

		foreach ( $keys as $k ) {
			if ( isset( $TMWNI_OPTIONS[ $k ] ) ) {
				$out[ $k ] = $TMWNI_OPTIONS[ $k ];
				continue;
			}

			if ( null === $fallback ) {
				$fallback = class_exists( 'TMWNI_Settings' ) ? TMWNI_Settings::getTabSettings() : array();
			}

			if ( isset( $fallback[ $k ] ) ) {
				$out[ $k ] = $fallback[ $k ];
			}
		}

		return $out;
	}

	/**
	 * Evaluate conditional-mapping rules into a flat NS field map.
	 *
	 * The Woo-side condition evaluation must run here (it needs the WP DB);
	 * the Node server applies the resolved fields to the NetSuite record.
	 *
	 * @param array         $cm_options Rules from order_cm_options / customer_cm_options.
	 * @param WC_Order|null $order      Order context (null for standalone customer sync).
	 * @param int           $user_id    WP user ID (0 for guests).
	 * @param bool          $is_update  True when updating an existing NetSuite record.
	 * @return array<string, array{type: string, value: string}>
	 */
	/**
	 * NetSuite field names from rules flagged "skip when updating".
	 *
	 * Sent alongside the resolved fields so the connector can drop them once it
	 * knows whether the customer was created or matched to an existing record.
	 *
	 * This is belt-and-braces, not a replacement: WordPress still strips these
	 * fields itself whenever it knows the record is an update, so the behaviour
	 * is correct even against a connector that predates this list. The list only
	 * covers what WordPress cannot know.
	 * WordPress cannot decide that reliably: a customer it has never synced may
	 * still exist in NetSuite and be matched there by email or company, which is
	 * an update WordPress had no way to predict.
	 *
	 * @param array $cm_options Rules from customer_cm_options / order_cm_options.
	 * @return string[] Unique NetSuite field keys.
	 */
	public static function collect_skip_on_update_keys( array $cm_options ): array {
		$keys = [];

		foreach ( $cm_options as $mapping ) {
			if ( ! is_array( $mapping ) ) {
				continue;
			}
			if ( ! isset( $mapping['exlcude_in_update'] ) || ! TMWNI_Settings::is_enabled( $mapping['exlcude_in_update'] ) ) {
				continue;
			}
			$key = trim( (string) ( $mapping['ns_field_key'] ?? '' ) );
			if ( '' !== $key ) {
				$keys[ $key ] = true;
			}
		}

		return array_keys( $keys );
	}

	public static function build_conditional_fields( array $cm_options, ?WC_Order $order, int $user_id, bool $is_update ): array {
		$fields = [];

		// NetSuite fields that must not be sent on an update, because at least one
		// rule targeting them is flagged "skip when updating". Collected rather than
		// simply skipping the rule: rules all write into one field map, so another
		// (unflagged) rule targeting the same field would otherwise put the value
		// straight back and the flag would appear to do nothing. A flag therefore
		// suppresses the FIELD, not merely its own rule.
		$blocked_on_update = [];

		foreach ( $cm_options as $mapping ) {
			if ( ! is_array( $mapping ) ) {
				continue;
			}

			// Skip rules flagged "exclude in update" when the record already exists.
			if ( $is_update && isset( $mapping['exlcude_in_update'] ) && TMWNI_Settings::is_enabled( $mapping['exlcude_in_update'] ) ) {
				$blocked_key = trim( (string) ( $mapping['ns_field_key'] ?? '' ) );
				if ( '' !== $blocked_key ) {
					$blocked_on_update[ $blocked_key ] = true;
				}
				continue;
			}

			$operator = (int) ( $mapping['operator'] ?? 0 );
			$ns_key   = trim( (string) ( $mapping['ns_field_key'] ?? '' ) );
			$ns_type  = trim( (string) ( $mapping['ns_field_type_value'] ?? 'string' ) );

			if ( '' === $ns_key ) {
				continue;
			}

			if ( 2 === $operator ) { // Always set fixed value.
				if ( '' !== (string) ( $mapping['ns_field_value'] ?? '' ) ) {
					$fields[ $ns_key ] = [ 'type' => $ns_type, 'value' => (string) $mapping['ns_field_value'] ];
				}
				continue;
			}

			$wc_key = (string) ( $mapping['wc_field_key'] ?? '' );
			if ( '' === $wc_key ) {
				continue;
			}

			$saved_value = self::get_cm_saved_value( $mapping, $order, $user_id );

			if ( 1 === $operator ) { // Set fixed value when the Woo condition matches.
				if ( '' === (string) ( $mapping['wc_field_value'] ?? '' ) || '' === (string) ( $mapping['ns_field_value'] ?? '' ) ) {
					continue;
				}
				if ( self::cm_condition_matches( $saved_value, $mapping ) ) {
					$fields[ $ns_key ] = [ 'type' => $ns_type, 'value' => (string) $mapping['ns_field_value'] ];
				}
			} elseif ( 3 === $operator ) { // Copy the Woo value into the NS field.
				if ( ! empty( $saved_value ) ) {
					$prefix            = (string) ( $mapping['wc_field_value_prefix'] ?? '' );
					$fields[ $ns_key ] = [ 'type' => $ns_type, 'value' => $prefix . $saved_value ];
				}
			}
		}

		// Enforce the suppression after every rule has run, so ordering can't defeat it.
		foreach ( array_keys( $blocked_on_update ) as $blocked_key ) {
			unset( $fields[ $blocked_key ] );
		}

		return $fields;
	}

	/**
	 * Resolve the WooCommerce-side value a rule compares/copies.
	 */
	private static function get_cm_saved_value( array $mapping, ?WC_Order $order, int $user_id ) {
		$type   = (int) ( $mapping['type'] ?? 0 );
		$wc_key = (string) ( $mapping['wc_field_key'] ?? '' );

		switch ( $type ) {
			case 1: // WooCommerce default field.
				if ( 'user_id' === $wc_key ) {
					return $user_id;
				}
				if ( 'email' === $wc_key ) {
					return $order ? $order->get_billing_email() : ( get_userdata( $user_id )->user_email ?? '' );
				}
				$prefix = ( false === strstr( $wc_key, 'shipping_' ) ) ? 'billing_' : '';
				return get_user_meta( $user_id, $prefix . $wc_key, true );

			case 2: // User meta.
				return get_user_meta( $user_id, $wc_key, true );

			case 3: // Order data.
				return ( $order && function_exists( 'tm_ns_get_order_data' ) ) ? tm_ns_get_order_data( $order, $mapping ) : '';

			case 4: // Order meta.
				return ( $order && function_exists( 'tm_ns_get_post_meta' ) ) ? tm_ns_get_post_meta( $order->get_id(), $wc_key ) : '';
		}

		return '';
	}

	/**
	 * Evaluate a rule's contains / doesnotcontain / is / isnot condition.
	 */
	private static function cm_condition_matches( $saved_value, array $mapping ): bool {
		$op       = (string) ( $mapping['wc_where_op'] ?? '' );
		$expected = html_entity_decode( mb_strtolower( (string) ( $mapping['wc_field_value'] ?? '' ) ) , ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401);
		$saved    = html_entity_decode( mb_strtolower( (string) $saved_value ) , ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401);

		switch ( $op ) {
			case 'contains':
				return false !== strpos( $saved, $expected );
			case 'doesnotcontain':
				return false === strpos( $saved, $expected );
			case 'is':
				return 'null' === $expected ? empty( $saved_value ) : $saved === $expected;
			case 'isnot':
				return 'null' === $expected ? ! empty( $saved_value ) : $saved !== $expected;
		}

		return false;
	}

	/**
	 * Grab the plugin options that the Node server needs for field-mapping decisions.
	 *
	 * @return array
	 */
	private static function get_relevant_options(): array {
		global $TMWNI_OPTIONS;

		$keys = [
			'ns_order_record_type',
			'ns_price_level',
			'ns_department',
			'ns_class',
			'ns_location',
			'ns_subsidiary',
			'ns_shipping_item',
			'ns_tax_item',
			'ns_discount_item',
			'ns_payment_method',
			// Customer resolution settings (Node searches/creates the customer during order sync).
			'disableEmailCustomerSearch',
			'allowCompanyBasedSearch',
			'enableSendCustomersAsCo',
			'enableCustomerAsCompany',
			'enableContactCreate',
			'disableCustomerUpdate',
			'addressUpdateInsteadOfNewAddress',
			'isEntityIdAuto',
			'customer_subsidiary',
			// Order general settings applied server-side.
			'enableCustomerDeposit',
			'ns_coupon_netsuite_sync',
			'ns_promo_discount_id',
			// Line-item shaping settings.
			'ns_order_shiping_line_item_enable',
			'ns_order_shiping_line_item',
			'ns_order_tax_line_item_enable',
			'ns_order_tax_line_item',
			'send_tax_item_from_wc_enable',
			'order_item_location',
			'order_item_location_value',
			'order_item_price_level_name_enable',
			'order_item_price_level_name',
			'order_item_tax_code_enable',
			'order_item_tax_code',
			'order_item_send_rate_enable',
			// Which NetSuite item field the connector matches a line's WooCommerce
			// SKU against when resolving order-line items (Item Name/Number, UPC
			// Code, Display Name/Code, Vendor Name/Code, or a custom field).
			'sku_mapping_field',
			'sku_mapping_custom_field',
		];

		// A key missing from the global was silently dropped, and the connector
		// then applied its own default. That is how "Order record type =
		// CashSale" became a Sales Order: the setting was saved, but whatever
		// context built this payload had not loaded it, so it was never sent
		// and nothing said so.
		//
		// Reading the settings directly when the global is short closes the
		// whole class of bug rather than one key. getTabSettings() memoises, so
		// the fallback costs at most one read per request.
		$out      = [];
		$fallback = null;

		foreach ( $keys as $k ) {
			if ( isset( $TMWNI_OPTIONS[ $k ] ) ) {
				$out[ $k ] = $TMWNI_OPTIONS[ $k ];
				continue;
			}

			if ( null === $fallback ) {
				$fallback = class_exists( 'TMWNI_Settings' ) ? TMWNI_Settings::getTabSettings() : array();
			}

			if ( isset( $fallback[ $k ] ) ) {
				$out[ $k ] = $fallback[ $k ];
			}
		}

		return $out;
	}

	private function log_error( string $message, array $context = [] ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound
			error_log( '[TMWNI API Client] ' . $message . ( $context ? ' | ' . wp_json_encode( $context ) : '' ) );
		}

		// Name the endpoint in the database log too. Without it the Logs screen
		// showed entries like "Server returned 500: read ECONNRESET" with no way
		// to tell which call had failed, and the URL only ever reached the PHP
		// error log, which needs WP_DEBUG and is off on production sites.
		//
		// The path, not the full URL: it is the part that identifies the call,
		// and it keeps the message short. Nothing secret is exposed either way —
		// the site key is sent as a header, never in the URL.
		$path = '';
		if ( isset( $context['url'] ) ) {
			$path = (string) wp_parse_url( (string) $context['url'], PHP_URL_PATH );
		} elseif ( isset( $context['path'] ) ) {
			$path = (string) $context['path'];
		}

		if ( '' !== $path ) {
			$message .= ' [' . $path . ']';
		}

		TMWNI_Settings::write_log_to_db( 'error', 0, 'api_client', $message );
	}
}
