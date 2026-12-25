<?php

namespace NetSuite;

defined( 'ABSPATH' ) || exit;

class Logger {

	/** Max bytes per daily log file before rotation. */
	private const MAX_LOG_FILE_BYTES = 5242880;

	/**
	 * Base directory under uploads.
	 *
	 * @var string
	 */
	private $path;

	/**
	 * Initialize the logger with an optional base path.
	 *
	 * @param string|null $path Optional log base path.
	 */
	public function __construct( $path = null ) {
		$uploads_dir = wp_upload_dir();
		$this->path  = $path ? rtrim( (string) $path, '/\\' ) : $uploads_dir['basedir'] . '/TM-NetSuite';
	}

	/**
	 * Mask a string for logging: show first 3 chars of each alphanumeric segment, then '**'.
	 *
	 * @param string $value Plain string to mask.
	 * @return string Masked string safe for logs.
	 */
	private function maskSensitiveValue( $value ) {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return $value;
		}
		return preg_replace_callback(
			'/[a-zA-Z0-9]+/',
			function ( $m ) {
				$s = $m[0];
				return strlen( $s ) > 3 ? substr( $s, 0, 3 ) . '**' : $s;
			},
			$value
		);
	}

	/**
	 * Apply full redaction and masking to the entire request XML.
	 *
	 * @param string $requestXml Raw SOAP request XML.
	 * @return string XML string safe for logging.
	 */
	private function maskAllRequestFields( $requestXml ) {
		$redacted = '[Content Removed for Security Reasons]';
		$dom      = new \DOMDocument( '1.0', 'UTF-8' );
		$dom->loadXML( $requestXml, LIBXML_NOCDATA );

		$xpath = new \DOMXPath( $dom );

		$privateLocalNames = array(
			'password', 'password2', 'currentPassword', 'newPassword', 'newPassword2',
			'ccNumber', 'ccSecurityCode', 'socialSecurityNumber',
		);
		foreach ( $privateLocalNames as $name ) {
			foreach ( $xpath->query( "//*[local-name()='" . $name . "']" ) as $el ) {
				$this->setElementText( $el, $redacted );
			}
		}

		foreach ( $xpath->query( '//text()' ) as $textNode ) {
			$val = trim( $textNode->nodeValue );
			if ( '' === $val || $redacted === $val ) {
				continue;
			}
			$textNode->nodeValue = $this->maskSensitiveValue( $textNode->nodeValue );
		}

		$out = $dom->saveXML();
		return str_replace( 'xsitype', 'xsi:type', $out );
	}

	/**
	 * Set an element's direct text content (replace existing text nodes).
	 *
	 * @param \DOMElement $el   Element to update.
	 * @param string      $text New text content.
	 */
	private function setElementText( $el, $text ) {
		while ( $el->firstChild ) {
			$el->removeChild( $el->firstChild );
		}
		$el->appendChild( $el->ownerDocument->createTextNode( $text ) );
	}

	/**
	 * Log the last soap call as request and response XML files (daily dir, append, size-capped).
	 *
	 * @param \SoapClient $client     SOAP client instance.
	 * @param string      $operation  Operation name.
	 * @param mixed       $parameter  Request parameter object.
	 * @return void
	 */
	public function logSoapCall( $client, $operation, $parameter ) {
		if ( ! file_exists( $this->path ) ) {
			if ( function_exists( 'wp_mkdir_p' ) ) {
				wp_mkdir_p( $this->path );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- fallback for standalone (non-WordPress) toolkit use only; inside WordPress wp_mkdir_p() above always runs.
				@mkdir( $this->path, 0775, true );
			}
		}

		if ( ! file_exists( $this->path ) ) {
			return;
		}

		if ( function_exists( 'tmwni_secure_log_directory' ) ) {
			tmwni_secure_log_directory( $this->path );
		}

		$day_dir = $this->path . '/' . gmdate( 'Y-m-d' );
		if ( ! file_exists( $day_dir ) ) {
			wp_mkdir_p( $day_dir );
		}
		if ( ! is_dir( $day_dir ) ) {
			return;
		}

		if ( function_exists( 'tmwni_secure_log_directory' ) ) {
			tmwni_secure_log_directory( $day_dir );
		}

		$file_slug     = 'ryanwinchester-netsuite-php-' . gmdate( 'His' ) . '-' . sanitize_file_name( (string) $operation );
		$log_id        = 0;
		$request_type  = '';
		$log_operation = sanitize_file_name( (string) $operation );

		if ( is_object( $parameter ) ) {
			$meta_source = null;

			if ( isset( $parameter->logId, $parameter->requestType ) ) {
				$meta_source = $parameter;
			} elseif ( property_exists( $parameter, 'record' )
				&& is_object( $parameter->record )
				&& isset( $parameter->record->logId, $parameter->record->requestType )
			) {
				$meta_source = $parameter->record;
			} elseif ( property_exists( $parameter, 'searchRecord' )
				&& is_object( $parameter->searchRecord )
				&& isset( $parameter->searchRecord->logId, $parameter->searchRecord->requestType )
			) {
				$meta_source = $parameter->searchRecord;
			}

			if ( null !== $meta_source ) {
				$log_id       = (int) $meta_source->logId;
				$request_type = sanitize_file_name( (string) $meta_source->requestType );
				if ( ! empty( $meta_source->logOperation ) ) {
					$log_operation = sanitize_file_name( (string) $meta_source->logOperation );
				}
			}
		}

		if ( $log_id > 0 && '' !== $request_type ) {
			$file_slug = $request_type . '-' . $log_operation . '-request-' . $log_id;
		}

		// Prefix with the site's log token so the path cannot be guessed on a
		// host that ignores .htaccess. Stable rather than per-file because these
		// files are appended to and rotated. The Logs tab globs
		// "*-{operation}-request-{id}-{type}.xml", whose leading wildcard
		// already covers this prefix.
		if ( class_exists( '\\TMWNI_Installer' ) ) {
			$file_slug = \TMWNI_Installer::log_file_token() . '-' . $file_slug;
		}

		$log_base = $day_dir . '/' . $file_slug;

		$request_xml = $client->__getLastRequest();
		if ( is_string( $request_xml ) && '' !== $request_xml ) {
			try {
				$request_body = $this->maskAllRequestFields( $request_xml );
			} catch ( \Throwable $e ) {
				$request_body = $request_xml;
			}
			$this->append_log_file( $log_base . '-request.xml', $request_body );
		}

		$response_xml = $client->__getLastResponse();
		if ( is_string( $response_xml ) && '' !== $response_xml ) {
			$this->append_log_file( $log_base . '-response.xml', $response_xml );
		}
	}

	/**
	 * Append to a log file with LOCK_EX; rotate when over max size.
	 *
	 * @param string $file_path Absolute file path.
	 * @param string $content   Content to append.
	 * @return void
	 */
	private function append_log_file( $file_path, $content ) {
		if ( file_exists( $file_path ) && filesize( $file_path ) >= self::MAX_LOG_FILE_BYTES ) {
			$rotated = $file_path . '.' . gmdate( 'His' ) . '.bak';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- local log-file rotation in the uploads dir; WP_Filesystem is not guaranteed to be initialized on the SOAP request paths that log here.
			@rename( $file_path, $rotated );
		}

		$separator = file_exists( $file_path ) ? "\n<!-- " . gmdate( 'c' ) . " -->\n" : '';
		file_put_contents( $file_path, $separator . $content, FILE_APPEND | LOCK_EX );
	}
}
