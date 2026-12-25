<?php
/**
 * One-time data migrations carried out when a site upgrades.
 *
 * Each migration is guarded by its own option flag and is safe to call on every
 * request — the guard is the first thing it checks. They live here rather than
 * in the main plugin file because they are, by definition, temporary: each one
 * exists to carry sites across a single version boundary, and grouping them
 * makes it obvious which can eventually be retired.
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

class TMWNI_Migrations {

	/**
	 * How many times the connector credential migration may be attempted before
	 * it gives up for good.
	 *
	 * Small on purpose. The failure this guards against is a rejection, and a
	 * rejection does not become an acceptance by being repeated; the retries
	 * exist only to ride out a connector that is briefly unreachable.
	 */
	private const CONNECTOR_MIGRATION_MAX_ATTEMPTS = 5;

	/** Minimum gap between attempts. */
	private const CONNECTOR_MIGRATION_COOLDOWN = 15 * MINUTE_IN_SECONDS;

	private const CONNECTOR_MIGRATION_ATTEMPTS_OPTION  = 'tmwni_connector_credentials_migration_attempts';
	private const CONNECTOR_MIGRATION_COOLDOWN_TRANSIENT = 'tmwni_connector_credentials_migration_cooldown';

	/** Who agreed to send the stored keys to the connector, and when. */
	public const CONNECTOR_UPLOAD_CONSENT_OPTION = 'tmwni_connector_upload_consent';

	/** Set while stored keys wait for an administrator's agreement. */
	public const CONNECTOR_UPLOAD_AWAITING_OPTION = 'tmwni_connector_upload_awaiting_consent';

	/**
	 * Run every pending migration.
	 *
	 * Each is isolated: a migration that throws must not prevent the ones after
	 * it from running, nor abort the request that triggered it.
	 */
	public static function run(): void {
		$migrations = array(
			'credential encryption'       => array( __CLASS__, 'encrypt_stored_credentials' ),
			'connector credential upload' => array( __CLASS__, 'upload_legacy_credentials_to_connector' ),
			'log table indexes'           => array( __CLASS__, 'add_log_table_indexes' ),
		);

		foreach ( $migrations as $label => $callback ) {
			try {
				call_user_func( $callback );
			} catch ( \Throwable $e ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- migration failure; must surface regardless of WP_DEBUG.
				error_log( sprintf( 'TMWNI: %s migration failed: %s', $label, $e->getMessage() ) );
			}
		}
	}

	/**
	 * Add the missing indexes to the two log tables.
	 *
	 * The tables were created without any key but their primary, so on a store
	 * that had been running a while the Logs tab was sorting and filtering
	 * across an unindexed table of hundreds of thousands of rows. create_tables()
	 * only ran on activation, so an upgrade never picked up the corrected
	 * schema; dbDelta adds the keys to an existing table in place, without
	 * touching the rows.
	 *
	 * On a very large table this is a slow ALTER, which is why it is guarded to
	 * run exactly once rather than being re-checked on every request.
	 */
	public static function add_log_table_indexes(): void {
		if ( get_option( 'tmwni_log_table_indexes_v1', false ) ) {
			return;
		}

		if ( class_exists( 'TMWNI_Installer' ) ) {
			TMWNI_Installer::create_tables();
		}

		update_option( 'tmwni_log_table_indexes_v1', 1, false );
	}

	/**
	 * Encrypt NetSuite credentials that were stored in plain text by earlier
	 * versions.
	 */
	public static function encrypt_stored_credentials(): void {
		if ( get_option( 'tmwni_credentials_encrypted_v1', false ) ) {
			return;
		}

		$general_option = TMWNI_Settings::get_tab_option_key( 'general_settings' );
		$general        = (array) get_option( $general_option, array() );

		if ( ! empty( $general ) ) {
			update_option( $general_option, TMWNI_Settings::encrypt_credentials_in_settings( $general ), false );
		}

		update_option( 'tmwni_credentials_encrypted_v1', 1, false );
	}

	/**
	 * Hand locally-stored NetSuite credentials to the connector server.
	 *
	 * A site upgrading from a version that kept credentials locally (2.5.5, say,
	 * before the connector existed) into REST mode ends up with no site key: REST
	 * mode expects the credentials to live on the connector, but nothing ever
	 * forwarded what the merchant had already saved. The upgrade silently
	 * orphaned a working token. Register those same credentials so the merchant
	 * does not have to re-enter them.
	 *
	 * Only after an administrator agrees (see grant_upload_consent()). Sending
	 * a merchant's NetSuite keys to a service they did not choose is their
	 * decision, not the upgrade's: until someone agrees, an admin notice
	 * explains the choice, including OAuth 2.0, which sends no keys at all.
	 */
	public static function upload_legacy_credentials_to_connector(): void {
		if ( get_option( 'tmwni_connector_credentials_migrated_v1', false ) ) {
			return;
		}

		// Stop if we have already tried and failed too often, and wait between
		// tries. Without this the migration ran on every page load forever: one
		// merchant whose credentials the connector would not accept sent over a
		// million registration attempts in a single day, which cost them every
		// sync, filled the connector's logs and degraded the service for every
		// other site on it.
		//
		// Checked before the cheap exits below so that a site which is already
		// migrated, in SOAP mode, or has nothing to migrate still records that
		// and stops permanently on this request, exactly as before.
		if ( ! self::may_attempt_connector_migration() ) {
			return;
		}

		// SOAP-mode sites keep credentials locally by design — nothing to migrate.
		if ( TMWNI_Settings::is_soap_mode() ) {
			self::mark_connector_migration_done();
			return;
		}

		// Already has a site key — either migrated already, or set up fresh
		// through the normal Settings flow. Either way, nothing to do.
		if ( TMWNI_API_Client::is_configured() ) {
			self::mark_connector_migration_done();
			return;
		}

		$fields = self::stored_credentials();

		if ( ! self::is_complete_credential_set( $fields ) ) {
			// Nothing stored locally to migrate — a genuinely fresh REST-mode
			// install. Mark done so this doesn't run on every request.
			self::mark_connector_migration_done();
			return;
		}

		if ( ! get_option( self::CONNECTOR_UPLOAD_CONSENT_OPTION, false ) ) {
			update_option( self::CONNECTOR_UPLOAD_AWAITING_OPTION, 1, false );
			return;
		}

		// Record the attempt BEFORE making it. A request that dies mid-call — a
		// PHP timeout, a fatal, the connector hanging — would otherwise never be
		// counted, and an attempt that always kills the request would retry for
		// ever precisely because it never finishes.
		$attempts = self::record_connector_migration_attempt();

		$api_client = new TMWNI_API_Client();

		if ( $api_client->save_ns_credentials( $fields ) ) {
			self::mark_connector_migration_done();
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- one-time migration outcome; must surface regardless of WP_DEBUG.
			error_log( 'TMWNI: migrated legacy local NetSuite credentials to the connector server.' );
			return;
		}

		$error = $api_client->last_error ? $api_client->last_error : 'unknown error';

		if ( $attempts >= self::CONNECTOR_MIGRATION_MAX_ATTEMPTS ) {
			// Give up, and say so. The credentials are not lost: they are still
			// in the database, and the merchant can register them from Settings
			// at any time. Retrying past this point has never once succeeded —
			// a rejection is a rejection — and only does damage.
			update_option( 'tmwni_connector_credentials_migration_failed', $error, false );
			self::mark_connector_migration_done();

			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- one-time migration outcome; must surface regardless of WP_DEBUG.
			error_log(
				sprintf(
					'TMWNI: legacy credential migration to connector gave up after %d attempts: %s. '
					. 'Re-enter the NetSuite credentials on the plugin settings screen.',
					$attempts,
					$error
				)
			);
			return;
		}

		// Try again later, not on the very next request. The connector may
		// simply be briefly unreachable, and this is the merchant's only copy
		// of these credentials, so a few spaced-out retries are worth it.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound -- one-time migration outcome; must surface regardless of WP_DEBUG.
		error_log(
			sprintf(
				'TMWNI: legacy credential migration to connector failed (attempt %d of %d), will retry: %s',
				$attempts,
				self::CONNECTOR_MIGRATION_MAX_ATTEMPTS,
				$error
			)
		);
	}

	/**
	 * Whether a migration attempt may run on this request.
	 *
	 * Two brakes. The option counts attempts across the site's whole life and
	 * is the hard stop. The transient spaces them out, and is also what stops
	 * concurrent requests all attempting at once — on a busy store dozens of
	 * requests are in flight at any moment, and without this they would each
	 * make their own call before any of them had recorded a failure.
	 */
	private static function may_attempt_connector_migration(): bool {
		if ( (int) get_option( self::CONNECTOR_MIGRATION_ATTEMPTS_OPTION, 0 ) >= self::CONNECTOR_MIGRATION_MAX_ATTEMPTS ) {
			return false;
		}

		return ! get_transient( self::CONNECTOR_MIGRATION_COOLDOWN_TRANSIENT );
	}

	/**
	 * Count this attempt and start the cooldown. Returns the new total.
	 */
	private static function record_connector_migration_attempt(): int {
		$attempts = (int) get_option( self::CONNECTOR_MIGRATION_ATTEMPTS_OPTION, 0 ) + 1;

		// autoload false: this is read once per request only while a migration
		// is still pending, and never again afterwards.
		update_option( self::CONNECTOR_MIGRATION_ATTEMPTS_OPTION, $attempts, false );
		set_transient( self::CONNECTOR_MIGRATION_COOLDOWN_TRANSIENT, 1, self::CONNECTOR_MIGRATION_COOLDOWN );

		return $attempts;
	}

	/**
	 * The six NetSuite credential fields as currently stored locally.
	 *
	 * @return array<string, string>
	 */
	private static function stored_credentials(): array {
		$general_option = TMWNI_Settings::get_tab_option_key( 'general_settings' );
		$general        = (array) get_option( $general_option, array() );
		$general        = TMWNI_Settings::decrypt_credentials_in_settings( $general );

		return array(
			'ns_host'            => $general['ns_host'] ?? '',
			'ns_account'         => $general['ns_account'] ?? '',
			'ns_consumer_key'    => $general['ns_consumer_key'] ?? '',
			'ns_consumer_secret' => $general['ns_consumer_secret'] ?? '',
			'ns_token_id'        => $general['ns_token_id'] ?? '',
			'ns_token_secret'    => $general['ns_token_secret'] ?? '',
		);
	}

	/**
	 * Whether every field the connector needs is present.
	 *
	 * The ns_host field is excluded deliberately: the connector derives the host
	 * from the account ID, so a site that never stored one is still migratable.
	 *
	 * @param array<string, string> $fields Credential fields.
	 */
	private static function is_complete_credential_set( array $fields ): bool {
		foreach ( array( 'ns_account', 'ns_consumer_key', 'ns_consumer_secret', 'ns_token_id', 'ns_token_secret' ) as $key ) {
			if ( empty( $fields[ $key ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether stored NetSuite keys are waiting for an administrator to agree
	 * to send them to the connector.
	 */
	public static function awaiting_upload_consent(): bool {
		return (bool) get_option( self::CONNECTOR_UPLOAD_AWAITING_OPTION, false )
			&& ! get_option( 'tmwni_connector_credentials_migrated_v1', false )
			&& ! TMWNI_API_Client::is_configured();
	}

	/**
	 * Record an administrator's agreement and send the stored keys now.
	 *
	 * @param int $user_id The administrator who agreed.
	 * @return bool True when the connector accepted the keys.
	 */
	public static function grant_upload_consent( int $user_id ): bool {
		update_option(
			self::CONNECTOR_UPLOAD_CONSENT_OPTION,
			array(
				'user_id' => $user_id,
				'time'    => time(),
			),
			false
		);
		delete_option( self::CONNECTOR_UPLOAD_AWAITING_OPTION );
		delete_transient( self::CONNECTOR_MIGRATION_COOLDOWN_TRANSIENT );
		// An administrator's click is a fresh decision: earlier automatic
		// attempts must not use up the allowance and make it do nothing.
		delete_option( self::CONNECTOR_MIGRATION_ATTEMPTS_OPTION );
		self::upload_legacy_credentials_to_connector();
		return TMWNI_API_Client::is_configured();
	}

	private static function mark_connector_migration_done(): void {
		update_option( 'tmwni_connector_credentials_migrated_v1', 1, false );
		delete_option( self::CONNECTOR_UPLOAD_AWAITING_OPTION );

		// The counter and cooldown only exist while a migration is pending.
		// Leaving them behind would mean a site that eventually succeeded still
		// carried the record of having struggled.
		delete_option( self::CONNECTOR_MIGRATION_ATTEMPTS_OPTION );
		delete_transient( self::CONNECTOR_MIGRATION_COOLDOWN_TRANSIENT );
	}

	/**
	 * Why the connector credential migration gave up, or '' if it did not.
	 *
	 * Exposed so the Settings screen can tell the merchant that their stored
	 * credentials were refused, instead of leaving them with a plugin that
	 * silently does not sync. The credentials themselves are untouched and can
	 * still be registered by hand.
	 */
	public static function connector_migration_failure(): string {
		return (string) get_option( 'tmwni_connector_credentials_migration_failed', '' );
	}

	/**
	 * Clear the record of a failed migration.
	 *
	 * Called when credentials are registered successfully from the Settings
	 * screen: whatever was wrong has been put right, so the warning must go.
	 */
	public static function clear_connector_migration_failure(): void {
		delete_option( 'tmwni_connector_credentials_migration_failed' );
	}
}
