<?php

defined( 'ABSPATH' ) || exit;

class TMWNI_Settings {

	public static $VERSION               = 1;
	public static $ns_inventory_log_file = 'netsuite-inventory-log.html';
	public static $ns_price_log_file     = 'netsuite-price-log.html';
	/** Post meta key for synced NetSuite tracking (YITH Order Tracking compatible). */
	public static $ns_tracking_code = 'ywot_tracking_code';

	public static $ns_order_id                 = 'ns_order_internal_id';
	public static $ns_rec_type_order           = 'order';
	public static $ns_customer_user_id         = '_customer_user';
	public static $ns_external_order_id        = 'ns_order_external_id';
	public static $ns_product_id               = 'ns_product_internal_id';
	public static $ns_customer_id              = 'ns_customer_internal_id';
	public static $ns_contact_id               = 'ns_contact_internal_id';
	public static $ns_guest_customer_id        = 'ns_guest_customer_internal_id';
	public static $ns_order_refund_internal_id = 'ns_order_refund_internal_id';

	/**
	 * Every NetSuite Return Authorization this order has already exchanged
	 * with NetSuite, in either direction, as a JSON list.
	 *
	 * $ns_order_refund_internal_id holds one value and both directions wrote to
	 * it, so each overwrote the other and neither could tell whether an RA had
	 * been seen before. The pull re-imported the same RA on every run and the
	 * resulting WooCommerce refund pushed itself straight back.
	 */
	public static $ns_refund_ra_ids = 'ns_refund_ra_ids';

	/** Marks a WooCommerce refund as having come from NetSuite. */
	public static $ns_refund_from_netsuite = '_tmwni_refund_from_netsuite';
	public static $ns_invoice_id               = 'ns_invoice_internal_id';
	public static $ns_cash_sale_id             = 'ns_cash_sale_internal_id';

	/**
	 * NetSuite id of the Credit Memo a WooCommerce refund produced. Stored on
	 * the refund object (not the order) by the credit-memo refund job, so a
	 * retry after a failed Customer Refund resumes instead of crediting twice.
	 */
	public static $ns_credit_memo_id = 'ns_credit_memo_internal_id';

	/** NetSuite id of the Customer Refund that paid out the Credit Memo above. Same object. */
	public static $ns_customer_refund_id = 'ns_customer_refund_internal_id';

	/**
	 * Amount of the Credit Memo that NetSuite applied to the invoice's open
	 * balance ('0' when it applied none), stored on the refund object beside
	 * the Credit Memo id. A resumed job reads it to decide whether a Customer
	 * Refund is due without asking NetSuite again. Absent means "not known".
	 */
	public static $ns_credit_memo_applied = 'ns_credit_memo_applied_amount';

	/** Refund strategies a merchant can choose (option ns_refund_strategy). */
	public const REFUND_STRATEGY_RETURN_AUTHORIZATION = 'returnauthorization';
	public const REFUND_STRATEGY_CREDIT_MEMO          = 'creditmemo';
	public static $ns_customer_deposit_id      = 'ns_customer_deposit_internal_id';

	public static $page_id              = 'tmwni';
	public static $error_log_file_name  = 'tmwni_errors.log';
	public static $ns_order_customer_id = 'ns_order_customer_id';

	/** How long log rows are kept, in days. */
	public const OPTION_LOG_RETENTION_DAYS = 'tmwni_log_retention_days';

	/**
	 * Default retention, in days.
	 *
	 * Long enough to investigate a sync problem a merchant noticed last month,
	 * short enough that the table does not outgrow the database.
	 */
	public const DEFAULT_LOG_RETENTION_DAYS = 60;

	/** Default Action Scheduler worker retries (attempt 0..N). */
	public const DEFAULT_QUEUE_MAX_RETRIES = 3;

	/** Default seconds between Action Scheduler retry attempts (scaled by attempt index). */
	public const DEFAULT_QUEUE_RETRY_DELAY_SECONDS = 60;

	/** Default SKU count per SuiteQL inventory/price batch. */
	public const DEFAULT_INVENTORY_SKU_LOT_LIMIT = 50;

	// define default tab
	public static $default_tab = 'dashboard-new';
	// customer
	public static $order_shipping_line_item_id = '2174';
	public static $pricing_group               = 'Base Price';
	public static $customerDummyFisrtName      = 'Woo';
	public static $customerDummyLastName       = 'Customer';
	public static $product_statuses            = array(
		'publish' => 'Published',
		'draft'   => 'Draft',
		'pending' => 'Pending Review',
		'private' => 'Private',
	);

	/* =========================
	 * UI / Tabs
	 * ========================= */
	public static $tabs = [
		'dashboard'               => 'Dashboard',
		'product_import_settings' => 'Product Import Settings',
		'general_settings'        => 'General Settings',
		'inventory_settings'      => 'Inventory Settings',
		'customer_settings'       => 'Customer Settings',
		'order_settings'          => 'Order Settings',
	];

	public static $inventory_sync_frequency = [
		'hourly'       => 'Hourly',
		'twicedaily'   => 'Twice a day',
		'daily'        => 'Every day',
	];

	public static $hmac_methods = [
		'HMAC-SHA1'   => 'HMAC-SHA1',
		'HMAC-SHA256' => 'HMAC-SHA256',
	];

	/* =========================
	 * Country Mapping
	 * ========================= */
	public const NS_NETSUITE_COUNTRY = array(
		'AF' => '_afghanistan',
		'AX' => '_alandIslands',
		'AL' => '_albania',
		'DZ' => '_algeria',
		'AS' => '_americanSamoa',
		'AD' => '_andorra',
		'AO' => '_angola',
		'AI' => '_anguilla',
		'AQ' => '_antarctica',
		'AG' => '_antiguaAndBarbuda',
		'AR' => '_argentina',
		'AM' => '_armenia',
		'AW' => '_aruba',
		'AU' => '_australia',
		'AT' => '_austria',
		'AZ' => '_azerbaijan',
		'BS' => '_bahamas',
		'BH' => '_bahrain',
		'BD' => '_bangladesh',
		'BB' => '_barbados',
		'BY' => '_belarus',
		'BE' => '_belgium',
		'BZ' => '_belize',
		'BJ' => '_benin',
		'BM' => '_bermuda',
		'BT' => '_bhutan',
		'BO' => '_bolivia',
		'BQ' => '_bonaireSaintEustatiusAndSaba',
		'BA' => '_bosniaAndHerzegovina',
		'BW' => '_botswana',
		'BV' => '_bouvetIsland',
		'BR' => '_brazil',
		'IO' => '_britishIndianOceanTerritory',
		'BN' => '_bruneiDarussalam',
		'BG' => '_bulgaria',
		'BF' => '_burkinaFaso',
		'BI' => '_burundi',
		'CV' => '_capeVerde',
		'KH' => '_cambodia',
		'CM' => '_cameroon',
		'CA' => '_canada',
		'IC' => '_canaryIslands',
		'KY' => '_caymanIslands',
		'CF' => '_centralAfricanRepublic',
		'EA' => '_ceutaAndMelilla',
		'TD' => '_chad',
		'CL' => '_chile',
		'CN' => '_china',
		'CX' => '_christmasIsland',
		'CC' => '_cocosKeelingIslands',
		'CO' => '_colombia',
		'KM' => '_comoros',
		'CG' => '_congoRepublicOf',
		'CD' => '_congoDemocraticPeoplesRepublic',
		'CK' => '_cookIslands',
		'CR' => '_costaRica',
		'CI' => '_coteDIvoire',
		'HR' => '_croatiaHrvatska',
		'CU' => '_cuba',
		'CW' => '_curacao',
		'CY' => '_cyprus',
		'CZ' => '_czechRepublic',
		'DK' => '_denmark',
		'DJ' => '_djibouti',
		'DM' => '_dominica',
		'DO' => '_dominicanRepublic',
		'EC' => '_ecuador',
		'EG' => '_egypt',
		'SV' => '_elSalvador',
		'GQ' => '_equatorialGuinea',
		'ER' => '_eritrea',
		'EE' => '_estonia',
		'SZ' => '_swaziland',
		'ET' => '_ethiopia',
		'FK' => '_falklandIslands',
		'FO' => '_faroeIslands',
		'FJ' => '_fiji',
		'FI' => '_finland',
		'FR' => '_france',
		'GF' => '_frenchGuiana',
		'PF' => '_frenchPolynesia',
		'TF' => '_frenchSouthernTerritories',
		'GA' => '_gabon',
		'GM' => '_gambia',
		'GE' => '_georgia',
		'DE' => '_germany',
		'GH' => '_ghana',
		'GI' => '_gibraltar',
		'GR' => '_greece',
		'GL' => '_greenland',
		'GD' => '_grenada',
		'GP' => '_guadeloupe',
		'GU' => '_guam',
		'GT' => '_guatemala',
		'GG' => '_guernsey',
		'GN' => '_guinea',
		'GW' => '_guineaBissau',
		'GY' => '_guyana',
		'HT' => '_haiti',
		'HM' => '_heardAndMcDonaldIslands',
		'VA' => '_holySeeCityVaticanState',
		'HN' => '_honduras',
		'HK' => '_hongKong',
		'HU' => '_hungary',
		'IS' => '_iceland',
		'IN' => '_india',
		'ID' => '_indonesia',
		'IR' => '_iranIslamicRepublicOf',
		'IQ' => '_iraq',
		'IE' => '_ireland',
		'IM' => '_isleOfMan',
		'IL' => '_israel',
		'IT' => '_italy',
		'JM' => '_jamaica',
		'JP' => '_japan',
		'JE' => '_jersey',
		'JO' => '_jordan',
		'KZ' => '_kazakhstan',
		'KE' => '_kenya',
		'KI' => '_kiribati',
		'KP' => '_koreaDemocraticPeoplesRepublic',
		'KR' => '_koreaRepublicOf',
		'XK' => '_kosovo', // Note: User-assigned code, not universally compatible
		'KW' => '_kuwait',
		'KG' => '_kyrgyzstan',
		'LA' => '_laoPeoplesDemocraticRepublic',
		'LV' => '_latvia',
		'LB' => '_lebanon',
		'LS' => '_lesotho',
		'LR' => '_liberia',
		'LY' => '_libya',
		'LI' => '_liechtenstein',
		'LT' => '_lithuania',
		'LU' => '_luxembourg',
		'MO' => '_macau',
		'MG' => '_madagascar',
		'MW' => '_malawi',
		'MY' => '_malaysia',
		'MV' => '_maldives',
		'ML' => '_mali',
		'MT' => '_malta',
		'MH' => '_marshallIslands',
		'MQ' => '_martinique',
		'MR' => '_mauritania',
		'MU' => '_mauritius',
		'YT' => '_mayotte',
		'MX' => '_mexico',
		'FM' => '_micronesiaFederalStateOf',
		'MD' => '_moldovaRepublicOf',
		'MC' => '_monaco',
		'MN' => '_mongolia',
		'ME' => '_montenegro',
		'MS' => '_montserrat',
		'MA' => '_morocco',
		'MZ' => '_mozambique',
		'MM' => '_myanmar',
		'NA' => '_namibia',
		'NR' => '_nauru',
		'NP' => '_nepal',
		'NL' => '_netherlands',
		'NC' => '_newCaledonia',
		'NZ' => '_newZealand',
		'NI' => '_nicaragua',
		'NE' => '_niger',
		'NG' => '_nigeria',
		'NU' => '_niue',
		'NF' => '_norfolkIsland',
		'MP' => '_northernMarianaIslands',
		'MK' => '_macedonia',
		'NO' => '_norway',
		'OM' => '_oman',
		'PK' => '_pakistan',
		'PW' => '_palau',
		'PS' => '_stateOfPalestine',
		'PA' => '_panama',
		'PG' => '_papuaNewGuinea',
		'PY' => '_paraguay',
		'PE' => '_peru',
		'PH' => '_philippines',
		'PN' => '_pitcairnIsland',
		'PL' => '_poland',
		'PT' => '_portugal',
		'PR' => '_puertoRico',
		'QA' => '_qatar',
		'RE' => '_reunionIsland',
		'RO' => '_romania',
		'RU' => '_russianFederation',
		'RW' => '_rwanda',
		'BL' => '_saintBarthelemy',
		'SH' => '_saintHelena',
		'KN' => '_saintKittsAndNevis',
		'LC' => '_saintLucia',
		'MF' => '_saintMartin',
		'PM' => '_stPierreAndMiquelon',
		'VC' => '_saintVincentAndTheGrenadines',
		'WS' => '_samoa',
		'SM' => '_sanMarino',
		'ST' => '_saoTomeAndPrincipe',
		'SA' => '_saudiArabia',
		'SN' => '_senegal',
		'RS' => '_serbia',
		'SC' => '_seychelles',
		'SL' => '_sierraLeone',
		'SG' => '_singapore',
		'SX' => '_sintMaarten',
		'SK' => '_slovakRepublic',
		'SI' => '_slovenia',
		'SB' => '_solomonIslands',
		'SO' => '_somalia',
		'ZA' => '_southAfrica',
		'GS' => '_southGeorgia',
		'SS' => '_southSudan',
		'ES' => '_spain',
		'LK' => '_sriLanka',
		'SD' => '_sudan',
		'SR' => '_suriname',
		'SJ' => '_svalbardAndJanMayenIslands',
		'SE' => '_sweden',
		'CH' => '_switzerland',
		'SY' => '_syrianArabRepublic',
		'TW' => '_taiwan',
		'TJ' => '_tajikistan',
		'TZ' => '_tanzania',
		'TH' => '_thailand',
		'TL' => '_eastTimor',
		'TG' => '_togo',
		'TK' => '_tokelau',
		'TO' => '_tonga',
		'TT' => '_trinidadAndTobago',
		'TN' => '_tunisia',
		'TR' => '_turkey',
		'TM' => '_turkmenistan',
		'TC' => '_turksAndCaicosIslands',
		'TV' => '_tuvalu',
		'UG' => '_uganda',
		'UA' => '_ukraine',
		'AE' => '_unitedArabEmirates',
		'GB' => '_unitedKingdom',
		'US' => '_unitedStates',
		'UM' => '_uSMinorOutlyingIslands',
		'UY' => '_uruguay',
		'UZ' => '_uzbekistan',
		'VU' => '_vanuatu',
		'VE' => '_venezuela',
		'VN' => '_vietnam',
		'VG' => '_virginIslandsBritish',
		'VI' => '_virginIslandsUSA',
		'WF' => '_wallisAndFutunaIslands',
		'EH' => '_westernSahara',
		'YE' => '_yemen',
		'ZM' => '_zambia',
		'ZW' => '_zimbabwe',
	);


	/* =========================
	 * Settings Helpers
	 * ========================= */

	public static function get_tab_option_key( string $tab_id, string $sub_tab = '' ): string {
		$key =  self::$page_id . '_' . $tab_id . ( $sub_tab ? "_{$sub_tab}" : '' ) . '_options';
		return $key;
	}

	/**
	 * Control/transport keys that may ride along in a settings payload but must
	 * never be persisted into a tab option.
	 *
	 * @var string[]
	 */
	private const NON_PERSISTED_KEYS = array( 'current_tab_id', 'current_tab', 'tab', 'sub_tab' );

	/**
	 * Persist a tab's settings.
	 *
	 * Thin wrapper kept for backward compatibility; delegates to {@see save_tab_options()}
	 * which merges with (rather than replaces) existing data so no saved key is ever lost.
	 *
	 * @param array  $data   Settings to persist.
	 * @param string $tab_id Tab id (defaults to the dashboard tab).
	 */
	public static function save_option( array $data, string $tab_id = '' ): void {
		$tab_id = ( '' !== $tab_id ) ? $tab_id : self::$default_tab;
		self::save_tab_options( $data, $tab_id );
	}

	/**
	 * Non-destructively persist settings for a tab / sub-tab.
	 *
	 * Behaviour designed for safe updates, imports and migrations:
	 *  - The incoming array is validated and stripped of transport-only keys.
	 *  - When $merge is true (default) the incoming values are shallow-merged over
	 *    whatever is already stored, so keys absent from the payload (e.g. fields that
	 *    only exist in a newer plugin version, or were omitted by an old export file)
	 *    are preserved instead of being wiped.
	 *  - NetSuite credentials are encrypted at rest for general_settings.
	 *  - Returns true when the option ends up holding the intended value, including the
	 *    case where update_option() reports "false" because the value was unchanged.
	 *
	 * @param array  $incoming Settings to persist.
	 * @param string $tab_id   Tab id (e.g. 'general_settings', 'order_settings').
	 * @param string $sub_tab  Optional sub-tab id (e.g. 'line_item_settings').
	 * @param bool   $merge    Merge with existing data (true) or replace it (false).
	 * @return bool
	 */
	public static function save_tab_options( array $incoming, string $tab_id, string $sub_tab = '', bool $merge = true ): bool {
		$tab_id  = str_replace( '-', '_', $tab_id );
		$sub_tab = $sub_tab ? str_replace( '-', '_', $sub_tab ) : '';

		$incoming = self::sanitize_settings_array( $incoming );

		// The settings screen and export files only ever hold masked secrets
		// (see mask_credential()). A mask coming back means "unchanged": drop
		// it so the merge below keeps the stored value instead of saving the
		// asterisks as a credential.
		if ( 'general_settings' === $tab_id && '' === $sub_tab ) {
			foreach ( self::get_credential_keys() as $credential_key ) {
				if ( isset( $incoming[ $credential_key ] ) && self::is_masked_credential( $incoming[ $credential_key ] ) ) {
					unset( $incoming[ $credential_key ] );
				}
			}
		}

		$option_name = self::get_tab_option_key( $tab_id, $sub_tab );
		$existing    = (array) get_option( $option_name, array() );

		$data = $merge ? array_merge( $existing, $incoming ) : $incoming;

		// Nothing meaningful to store and nothing stored yet: skip to avoid creating empty rows.
		if ( empty( $data ) && empty( $existing ) ) {
			return true;
		}

		if ( 'general_settings' === $tab_id && '' === $sub_tab ) {
			if ( self::is_soap_mode() ) {
				$data = self::encrypt_credentials_in_settings( $data );
			} else {
				// REST mode: these six fields live only on the connector server
				// (see TMWNI_API_Client::save_ns_credentials()) — never in WordPress.
				foreach ( array( 'ns_host', 'ns_account', 'ns_consumer_key', 'ns_consumer_secret', 'ns_token_id', 'ns_token_secret' ) as $ns_field ) {
					unset( $data[ $ns_field ] );
				}
			}
		}

		return self::write_option( $option_name, $data );
	}

	/**
	 * Write an option and treat WordPress's "value unchanged" false return as success.
	 *
	 * @param string $option_name Option key.
	 * @param mixed  $value       Value to store.
	 * @return bool
	 */
	private static function write_option( string $option_name, $value ): bool {
		if ( update_option( $option_name, $value, false ) ) {
			return true;
		}
		// update_option() returns false when the stored value already equals $value.
		return get_option( $option_name ) == $value; // phpcs:ignore WordPress.PHP.StrictComparisons.LooseComparison
	}

	/**
	 * Validate and normalise an incoming settings payload before it is stored.
	 *
	 * Guards against non-array input and removes transport-only keys that the React
	 * claaient may include (current tab id, etc.) so they never leak into wp_options.
	 *
	 * @param mixed $data Raw payload.
	 * @return array
	 */
	public static function sanitize_settings_array( $data ): array {
		if ( is_object( $data ) ) {
			$data = (array) $data;
		}
		if ( ! is_array( $data ) ) {
			return array();
		}

		foreach ( self::NON_PERSISTED_KEYS as $key ) {
			unset( $data[ $key ] );
		}

		return $data;
	}

	/**
	 * Persist conditional-mapping rules for a given type ('order', 'customer', ...).
	 *
	 * Rules are stored in their own option ("{type}_cm_options") as a 0-indexed list.
	 * Exact-duplicate rules are collapsed so repeated saves, imports or migrations can
	 * never accumulate duplicates. When $merge is true the incoming rules are appended
	 * to the existing ones (de-duplicated); when false they replace the stored list.
	 *
	 * @param string $type  Mapping type. Sanitised to [a-z0-9_].
	 * @param array  $rules Incoming rule rows.
	 * @param bool   $merge Append to existing rules (true) or replace them (false).
	 * @return bool
	 */
	public static function save_conditional_mapping_option( string $type, array $rules, bool $merge = false ): bool {
		$type = preg_replace( '/[^a-z0-9_]/', '', strtolower( $type ) );
		if ( '' === $type ) {
			return false;
		}

		$option_name = $type . '_cm_options';

		$existing_rules = (array) get_option( $option_name, array() );

		$incoming = array_values( $rules );
		if ( $merge ) {
			$incoming = array_merge( array_values( $existing_rules ), $incoming );
		}

		$deduped = self::dedupe_conditional_mapping_rules( $incoming );

		// Safety net: keep a copy of the last non-empty rule set whenever a save
		// would reduce the number of stored rules. Mapping rules are hand-built
		// configuration that can represent hours of work, and a save that drops
		// rules — whether from de-duplication, a half-loaded editor, or an
		// upgrade/restore mishap — is otherwise unrecoverable. Restore with
		// TMWNI_Settings::restore_conditional_mapping_backup( $type ).
		if ( ! empty( $existing_rules ) && count( $deduped ) < count( $existing_rules ) ) {
			update_option(
				$option_name . '_backup',
				array(
					'saved_at' => time(),
					'rules'    => array_values( $existing_rules ),
				),
				false
			);
		}

		return self::write_option( $option_name, $deduped );
	}

	/**
	 * Restore the most recent conditional-mapping backup for a type.
	 *
	 * @param string $type Mapping type ('order', 'customer', ...).
	 * @return int|false Number of rules restored, or false when no backup exists.
	 */
	public static function restore_conditional_mapping_backup( string $type ) {
		$type = preg_replace( '/[^a-z0-9_]/', '', strtolower( $type ) );
		if ( '' === $type ) {
			return false;
		}

		$backup = get_option( $type . '_cm_options_backup', array() );
		if ( empty( $backup['rules'] ) || ! is_array( $backup['rules'] ) ) {
			return false;
		}

		self::write_option( $type . '_cm_options', array_values( $backup['rules'] ) );
		return count( $backup['rules'] );
	}

	/**
	 * Remove exact-duplicate conditional-mapping rules while preserving order.
	 *
	 * The volatile per-row "index" key is ignored when comparing, so reordering or
	 * re-keying in the UI does not defeat de-duplication.
	 *
	 * @param array $rules Rule rows.
	 * @return array 0-indexed, de-duplicated list.
	 */
	private static function dedupe_conditional_mapping_rules( array $rules ): array {
		$seen   = array();
		$result = array();

		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$compare = $rule;
			unset( $compare['index'] );
			ksort( $compare );
			$fingerprint = md5( wp_json_encode( $compare ) );
			if ( isset( $seen[ $fingerprint ] ) ) {
				continue;
			}
			$seen[ $fingerprint ] = true;
			$result[]             = $rule;
		}

		return array_values( $result );
	}

	/**
	 * Load merged settings for one tab or all tabs.
	 *
	 * @param string $tab_id   Tab id or empty for all tabs.
	 * @param string $sub_tab  Sub-tab id (for order_settings etc).
	 * @param bool   $exclude_large_fields When true, exclude product_mapping_fields from product_import_settings (used when building global $TMWNI_OPTIONS).
	 */
	public static function getTabSettings( string $tab_id = '', string $sub_tab = '', bool $exclude_large_fields = false ): array {
		static $memo = array();

		$memo_key = $tab_id . "\0" . $sub_tab . "\0" . ( $exclude_large_fields ? '1' : '0' );
		if ( isset( $memo[ $memo_key ] ) ) {
			return $memo[ $memo_key ];
		}

		if ( $tab_id ) {
			// Special handling for order_settings: merge all sub-tabs
			if ( 'order_settings' === $tab_id && empty( $sub_tab ) ) {
				$order_sub_tabs = [ 'general_settings', 'line_item_settings', 'refund_settings', 'fulfillment_settings' ];
				$settings       = [];

				foreach ( $order_sub_tabs as $sub_tab_name ) {
					$sub_tab_settings = (array) get_option( self::get_tab_option_key( $tab_id, $sub_tab_name ), [] );
					if ( ! empty( $sub_tab_settings ) && is_array( $sub_tab_settings ) ) {
						$settings = array_merge( $settings, $sub_tab_settings );
					}
				}

				$memo[ $memo_key ] = self::decrypt_credentials_in_settings( $settings );
				return $memo[ $memo_key ];
			}

			// For specific sub-tab or other tabs
			$settings = (array) get_option( self::get_tab_option_key( $tab_id, $sub_tab ), [] );

			// Back-compat: pre-1.8.x stored customer import + product mapping under separate option keys.
			if ( '' === $sub_tab ) {
				if ( 'customer_settings' === $tab_id ) {
					$settings = array_merge(
						(array) get_option( 'tmwni_customer_import_settings_general_settings_options', [] ),
						(array) get_option( 'tmwni_customer_import_settings_mapping_options', [] ),
						$settings
					);
				} elseif ( 'product_import_settings' === $tab_id ) {
					$settings = array_merge(
						(array) get_option( 'tmwni_product_settings_general_settings_options', [] ),
						(array) get_option( 'tmwni_product_settings_product_mapping_options', [] ),
						$settings
					);
				}
			}

			if ( $exclude_large_fields && 'product_import_settings' === $tab_id && isset( $settings['product_mapping_fields'] ) ) {
				unset( $settings['product_mapping_fields'] );
			}
			if ( $exclude_large_fields && 'customer_settings' === $tab_id && isset( $settings['customer_fields'] ) ) {
				unset( $settings['customer_fields'] );
			}
			$memo[ $memo_key ] = self::decrypt_credentials_in_settings( $settings );
			return $memo[ $memo_key ];
		}

		// If no tab_id provided, get all tabs (exclude product_mapping_fields from global merge).
		$settings = array();

		foreach ( array_keys( self::$tabs ) as $tab ) {
			$settings = array_merge( $settings, self::getTabSettings( $tab, '', true ) );
		}

		$memo[ $memo_key ] = self::decrypt_credentials_in_settings( $settings );
		return $memo[ $memo_key ];
	}

	/* =========================
	 * Settings Helpers
	 * ========================= */

	/**
	 * Whether SOAP request/response XML files should be written (default off in production).
	 *
	 * Enable via general_settings `enable_soap_xml_logging`, filter `tmwni_enable_soap_xml_logging`,
	 * or {@see arm_soap_xml_logging_for_debug()} (auto-expires after 7 days).
	 *
	 * @param string $context Optional context label (order-add, customer-add, etc.).
	 * @return bool
	 */
	public static function is_soap_xml_logging_enabled( string $context = '' ): bool {
		$expires = (int) get_option( 'tmwni_soap_xml_log_until', 0 );
		if ( $expires > 0 && time() > $expires ) {
			delete_option( 'tmwni_soap_xml_log_until' );
			$expires = 0;
		}

		$enabled = false;
		if ( $expires > 0 && time() <= $expires ) {
			$enabled = true;
		} else {
			$general = self::getTabSettings( 'general_settings' );
			if ( ! empty( $general['enable_soap_xml_logging'] ) && self::is_enabled( $general['enable_soap_xml_logging'] ) ) {
				$enabled = true;
			}
		}

		return (bool) apply_filters( 'tmwni_enable_soap_xml_logging', $enabled, $context );
	}

	/**
	 * Turn on SOAP XML file logging for debugging; auto-disables after $days days.
	 *
	 * @param int $days Number of days (default 7).
	 * @return void
	 */
	public static function arm_soap_xml_logging_for_debug( int $days = 7 ): void {
		$days = max( 1, $days );
		update_option( 'tmwni_soap_xml_log_until', time() + ( $days * DAY_IN_SECONDS ), false );
	}

	/**
	 * The refund strategy in force: 'creditmemo' or 'returnauthorization'.
	 *
	 * Anything else, including an absent key on a site that has never saved
	 * the setting, is 'returnauthorization', so an upgraded store keeps
	 * behaving exactly as before. Always read the strategy through here
	 * rather than comparing the raw option.
	 *
	 * @param array|null $options Settings to read; null reads $GLOBALS['TMWNI_OPTIONS'].
	 * @return string One of the REFUND_STRATEGY_* constants.
	 */
	public static function get_refund_strategy( ?array $options = null ): string {
		if ( null === $options ) {
			$options = isset( $GLOBALS['TMWNI_OPTIONS'] ) && is_array( $GLOBALS['TMWNI_OPTIONS'] ) ? $GLOBALS['TMWNI_OPTIONS'] : array();
		}
		$strategy = isset( $options['ns_refund_strategy'] ) && is_string( $options['ns_refund_strategy'] ) ? trim( $options['ns_refund_strategy'] ) : '';
		return self::REFUND_STRATEGY_CREDIT_MEMO === $strategy ? $strategy : self::REFUND_STRATEGY_RETURN_AUTHORIZATION;
	}

	/**
	 * Check if a setting value is enabled
	 * Accepts both 'on' (old format) and '1' (new format) for backward compatibility
	 * 
	 * @param mixed $value The setting value to check
	 * @return bool True if enabled, false otherwise
	 */
	public static function is_enabled( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return 1 === (int) $value;
		}
		if ( is_string( $value ) ) {
			$normalized = strtolower( trim( $value ) );
			return in_array( $normalized, array( '1', 'on', 'yes', 'true' ), true );
		}
		return false;
	}

	/** Prefix for AES-encrypted credential values stored in wp_options. */
	private const CREDENTIAL_ENCRYPT_PREFIX = 'tmenc:';

	/**
	 * Option keys that hold NetSuite secrets (encrypted at rest).
	 *
	 * @return string[]
	 */
	public static function get_credential_keys(): array {
		return array(
			'ns_consumer_key',
			'ns_consumer_secret',
			'ns_token_id',
			'ns_token_secret',
		);
	}

	/**
	 * Hide the middle of a secret, leaving enough to recognise it.
	 *
	 * Used wherever a credential is shown or exported, so the browser, export
	 * files and anything between never hold a usable value.
	 *
	 * @param mixed $value Raw value.
	 * @return mixed Masked string, or the value unchanged when it is not one.
	 */
	public static function mask_credential( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		$len = strlen( $value );
		if ( $len <= 8 ) {
			return str_repeat( '*', $len );
		}
		return substr( $value, 0, 4 ) . str_repeat( '*', 8 ) . substr( $value, -4 );
	}

	/**
	 * Is this value a placeholder from mask_credential() (or the connector's
	 * all-asterisk placeholder) rather than a secret someone typed?
	 *
	 * Real NetSuite keys and secrets are hexadecimal, so none contains an
	 * asterisk and no real value can be mistaken for a mask.
	 *
	 * @param mixed $value Submitted field value.
	 * @return bool
	 */
	public static function is_masked_credential( $value ): bool {
		if ( ! is_string( $value ) || '' === $value ) {
			return false;
		}
		return 1 === preg_match( '/^\*+$/', $value )
			|| 1 === preg_match( '/^.{4}\*{8}.{4}$/s', $value );
	}

	/**
	 * Return a stable AES-256 encryption key stored in the database.
	 *
	 * Unlike wp_salt(), this key never changes after it is first generated, so
	 * rotating WordPress salts (e.g. via a security plugin) will not make
	 * previously saved credentials unreadable.
	 */
	private static function get_encryption_key(): string {
		$stored = (string) get_option( 'tmwni_encryption_key', '' );
		if ( '' === $stored ) {
			$stored = wp_generate_password( 64, true, true );
			update_option( 'tmwni_encryption_key', $stored, false );
		}
		return hash( 'sha256', $stored, true );
	}

	/**
	 * Encrypt a credential for storage (no-op when OpenSSL is unavailable).
	 */
	public static function encrypt_credential( string $value ): string {
		$value = trim( $value );
		if ( '' === $value || 0 === strpos( $value, self::CREDENTIAL_ENCRYPT_PREFIX ) ) {
			return $value;
		}
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return $value;
		}

		$key = self::get_encryption_key();
		$iv  = random_bytes( 16 );
		$raw = openssl_encrypt( $value, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $raw ) {
			return $value;
		}

		return self::CREDENTIAL_ENCRYPT_PREFIX . base64_encode( $iv . $raw );
	}

	/**
	 * Decrypt a stored credential (returns plaintext values unchanged for back-compat).
	 *
	 * Tries the stable plugin key first. Falls back to the legacy WP-salt-based key
	 * so that credentials saved before this change can still be read on sites whose
	 * salts have not yet been rotated (they will be re-encrypted on next save).
	 */
	public static function decrypt_credential( string $value ): string {
		if ( 0 !== strpos( $value, self::CREDENTIAL_ENCRYPT_PREFIX ) ) {
			return $value;
		}
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}

		$payload = base64_decode( substr( $value, strlen( self::CREDENTIAL_ENCRYPT_PREFIX ) ), true );
		if ( false === $payload || strlen( $payload ) < 17 ) {
			return '';
		}

		$iv  = substr( $payload, 0, 16 );
		$raw = substr( $payload, 16 );

		// Try the stable plugin key (new default).
		$plain = openssl_decrypt( $raw, 'aes-256-cbc', self::get_encryption_key(), OPENSSL_RAW_DATA, $iv );
		if ( false !== $plain ) {
			return $plain;
		}

		// Fall back to the legacy WP-salt key for credentials saved before this change.
		$legacy_key = hash( 'sha256', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ), true );
		$plain      = openssl_decrypt( $raw, 'aes-256-cbc', $legacy_key, OPENSSL_RAW_DATA, $iv );
		return ( false === $plain ) ? '' : $plain;
	}

	/**
	 * Encrypt NetSuite credential fields in a settings array before save.
	 *
	 * @param array $settings Settings array.
	 * @return array
	 */
	public static function encrypt_credentials_in_settings( array $settings ): array {
		foreach ( self::get_credential_keys() as $key ) {
			if ( ! empty( $settings[ $key ] ) && is_string( $settings[ $key ] ) ) {
				$settings[ $key ] = self::encrypt_credential( $settings[ $key ] );
			}
		}
		return $settings;
	}

	/**
	 * Decrypt NetSuite credential fields in a settings array after load.
	 *
	 * @param array $settings Settings array.
	 * @return array
	 */
	public static function decrypt_credentials_in_settings( array $settings ): array {
		foreach ( self::get_credential_keys() as $key ) {
			if ( ! empty( $settings[ $key ] ) && is_string( $settings[ $key ] ) ) {
				$settings[ $key ] = self::decrypt_credential( $settings[ $key ] );
			}
		}
		return $settings;
	}

	/* =========================
	 * Credentials Check
	 * ========================= */
	/**
	 * Max Action Scheduler retries for queue workers (general settings).
	 *
	 * @param array|null $options Merged plugin options; loaded when omitted.
	 */
	public static function get_queue_max_retries( ?array $options = null ): int {
		$options = self::resolve_options_slice( $options, 'general_settings' );
		$value   = isset( $options['queue_max_retries'] ) ? (int) $options['queue_max_retries'] : self::DEFAULT_QUEUE_MAX_RETRIES;

		return max( 0, min( 20, $value ) );
	}

	/**
	 * Base delay (seconds) between Action Scheduler retries (general settings).
	 *
	 * @param array|null $options Merged plugin options; loaded when omitted.
	 */
	public static function get_queue_retry_delay_seconds( ?array $options = null ): int {
		$options = self::resolve_options_slice( $options, 'general_settings' );
		$value   = isset( $options['queue_retry_delay_seconds'] ) ? (int) $options['queue_retry_delay_seconds'] : self::DEFAULT_QUEUE_RETRY_DELAY_SECONDS;

		return max( 1, min( 3600, $value ) );
	}

	/**
	 * SKUs per SuiteQL batch for inventory and price sync (inventory settings).
	 *
	 * @param array|null $options Merged plugin options; loaded when omitted.
	 */
	public static function get_inventory_sku_lot_limit( ?array $options = null ): int {
		$options = self::resolve_options_slice( $options, 'inventory_settings' );
		$value   = isset( $options['inventory_sku_lot_limit'] ) ? (int) $options['inventory_sku_lot_limit'] : self::DEFAULT_INVENTORY_SKU_LOT_LIMIT;

		return max( 1, min( 500, $value ) );
	}

	/**
	 * Resolve merged options from a passed array, tmwni_options(), or a tab load.
	 *
	 * @param array|null $options     Full or tab options.
	 * @param string     $tab_id      Tab to load when $options is null.
	 */
	private static function resolve_options_slice( ?array $options, string $tab_id ): array {
		if ( is_array( $options ) ) {
			return $options;
		}
		if ( function_exists( 'tmwni_options' ) ) {
			return tmwni_options();
		}
		return self::getTabSettings( $tab_id );
	}

	/**
	 * Whether the plugin should talk to NetSuite directly (legacy SOAP/SuiteQL,
	 * no Node connector server) instead of through the REST connector.
	 *
	 * Detected by the presence of a "NetSuite Addon for WooCommerce" companion
	 * plugin — no separate settings toggle. Different client sites run their
	 * own customized copy of this addon under different plugin slugs (e.g.
	 * "woocommerce-netsuite-addon", "woocommerce-netsuite-addon-single-customer"),
	 * so detection matches by slug PATTERN (contains both "netsuite" and
	 * "addon"), not one hardcoded folder name. Every variant is built directly
	 * on inc/NS_Toolkit, so its activation state is still a reliable,
	 * merchant-free signal of which integration path to run.
	 */
	public static function is_soap_mode(): bool {
		static $cached = null;
		if ( null !== $cached ) {
			return $cached;
		}

		$cached = false;

		$active_plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$network_active = (array) get_site_option( 'active_sitewide_plugins', array() );
			$active_plugins = array_merge( $active_plugins, array_keys( $network_active ) );
		}

		foreach ( $active_plugins as $plugin_file ) {
			$slug = strtolower( (string) $plugin_file );
			if ( false !== strpos( $slug, 'netsuite' ) && false !== strpos( $slug, 'addon' ) ) {
				$cached = true;
				break;
			}
		}

		return $cached;
	}

	/**
	 * SOAP mode stores the six NetSuite fields locally (direct-to-NetSuite,
	 * no connector server involved) — unchanged. REST mode's credentials live
	 * on the connector server itself; this site only holds the opaque site
	 * key issued for it, so "defined" means "we have that key".
	 */
	public static function areCredentialsDefined(): bool {
		if ( self::is_soap_mode() ) {
			global $TMWNI_OPTIONS;
			return ! empty( $TMWNI_OPTIONS['ns_host'] ) && ! empty( $TMWNI_OPTIONS['ns_account'] )
				&& ! empty( $TMWNI_OPTIONS['ns_consumer_key'] ) && ! empty( $TMWNI_OPTIONS['ns_consumer_secret'] )
				&& ! empty( $TMWNI_OPTIONS['ns_token_id'] ) && ! empty( $TMWNI_OPTIONS['ns_token_secret'] );
		}

		return TMWNI_API_Client::is_configured();
	}

	/* =========================
	 * Logging
	 * ========================= */
	public static function write_log_to_db( string $status, int $object_id, string $object, string $error = '' ): void {
		global $wpdb;

		$wpdb->insert(
			$wpdb->prefix . 'tm_woo_netsuite_logs',
			[
				'status'        => $status,
				'woo_object_id' => $object_id,
				'operation'     => $object,
				'notes'         => $error,
			]
		);
	}

	/**
	 * How many days of log rows to keep.
	 *
	 * @return int Days, or 0 to keep everything.
	 */
	public static function log_retention_days(): int {
		$days = (int) get_option( self::OPTION_LOG_RETENTION_DAYS, self::DEFAULT_LOG_RETENTION_DAYS );

		return $days > 0 ? $days : 0;
	}

	/**
	 * Delete log rows older than the retention window.
	 *
	 * Both tables are written on every sync, so on a busy store they grow by
	 * thousands of rows a day and nothing ever removed them: the only way to
	 * reclaim the space was the Logs tab's "clear" button, which throws away
	 * the recent rows a merchant actually needs along with the old ones. A
	 * sweep keeps the window a support request needs and drops the rest.
	 *
	 * Deletes in batches, because a store that has gone years without a sweep
	 * can have a very large first pass, and one unbounded DELETE on a busy
	 * table is how you lock it against the syncs still writing to it.
	 *
	 * @param int $max_batches Safety cap on batches per run.
	 * @return int Rows deleted.
	 */
	public static function prune_logs( int $max_batches = 20 ): int {
		global $wpdb;

		$days = self::log_retention_days();
		if ( 0 === $days ) {
			return 0;
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
		$total  = 0;

		foreach ( array( 'tm_woo_netsuite_logs', 'tm_woo_netsuite_auto_sync_order_status' ) as $table ) {
			$full = $wpdb->prefix . $table;

			for ( $batch = 0; $batch < $max_batches; $batch++ ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- housekeeping on the plugin's own table; nothing to cache.
				$deleted = (int) $wpdb->query(
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is built from $wpdb->prefix and a literal.
						"DELETE FROM `{$full}` WHERE created_at < %s LIMIT 1000",
						$cutoff
					)
				);

				$total += $deleted;

				if ( $deleted < 1000 ) {
					break;
				}
			}
		}

		return $total;
	}

	/* =========================
	 * Allowed HTML
	 * ========================= */
	public static function allowed_html(): array {

		$allowed = wp_kses_allowed_html( 'post' );

		$common_atts = [
			'class'    => true,
			'id'       => true,
			'name'     => true,
			'value'    => true,
			'type'     => true,
			'style'    => true,
			'checked'  => true,
			'selected' => true,
			'multiple' => true,
		];

		$allowed['form']   = array_merge( $common_atts, [ 'action' => true, 'method' => true ] );
		$allowed['input']  = $common_atts;
		$allowed['select'] = $common_atts;
		$allowed['option'] = $common_atts;
		$allowed['script'] = [ 'type' => true ];
		$allowed['style']  = [];

		return $allowed;
	}
}
