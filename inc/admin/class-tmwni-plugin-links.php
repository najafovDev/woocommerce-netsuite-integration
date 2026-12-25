<?php
/**
 * The plugin's own row on the Plugins screen: its action links, its meta links,
 * and the "View details" modal.
 *
 * This plugin is not distributed through wordpress.org, so WordPress has no
 * source for the details modal or the update row. Everything shown here is
 * supplied by the plugin itself.
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

class TMWNI_Plugin_Links {

	/**
	 * Slug used by the details modal. Must not collide with a wordpress.org
	 * plugin slug, or WordPress would show that plugin's information instead.
	 */
	const SLUG = 'netsuite-integration-for-woocommerce';

	/**
	 * Where each link points.
	 *
	 * Kept in one place, and filterable, so a reseller or a change of support
	 * desk does not mean hunting through the code.
	 *
	 * @return array<string, string>
	 */
	public static function urls(): array {
		return (array) apply_filters(
			'tmwni_plugin_links',
			array(
				'website'  => 'https://techmarbles.com/products/woocommerce-netsuite-integration/',
				'docs'     => 'https://techmarbles.com/products/docs/woocommerce-netsuite-integration/',
				'support'  => 'https://techmarbles.com/support/',
				'email'    => 'support@techmarbles.com',
				'book'     => 'https://calendly.com/techmarbles/30min',
			)
		);
	}

	public static function init(): void {
		$basename = plugin_basename( TMWNI_PLUGIN_FILE );

		add_filter( "plugin_action_links_{$basename}", array( __CLASS__, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 10, 3 );

		// The details modal is a thickbox, which the Plugins screen does not
		// load on its own unless an update row needs it.
		add_action(
			'admin_enqueue_scripts',
			static function ( $hook ) {
				if ( 'plugins.php' === $hook ) {
					add_thickbox();
				}
			}
		);
	}

	/**
	 * Links beside Deactivate.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public static function action_links( $links ): array {
		$links = is_array( $links ) ? $links : array();

		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=tmwni' ) ),
				esc_html__( 'Settings', 'netsuite-integration-for-woocommerce' )
			)
		);

		return $links;
	}

	/**
	 * Links under the description, after "By Techmarbles".
	 *
	 * WordPress puts the Plugin URI there as "Visit plugin site"; that is
	 * replaced by the set below.
	 *
	 * @param string[] $meta        Existing meta links.
	 * @param string   $plugin_file Plugin being rendered.
	 * @return string[]
	 */
	public static function row_meta( $meta, $plugin_file ): array {
		$meta = is_array( $meta ) ? $meta : array();

		if ( plugin_basename( TMWNI_PLUGIN_FILE ) !== $plugin_file ) {
			return $meta;
		}

		// Drop WordPress's own "Visit plugin site" — the links below say the
		// same thing more usefully.
		$meta = array_values(
			array_filter(
				$meta,
				static function ( $link ) {
					return false === strpos( (string) $link, 'plugin-site' )
						&& false === stripos( (string) $link, 'Visit plugin site' );
				}
			)
		);

		$urls = self::urls();

		$details_url = add_query_arg(
			array(
				'tab'       => 'plugin-information',
				'plugin'    => self::SLUG,
				'TB_iframe' => 'true',
				'width'     => 772,
				'height'    => 800,
			),
			self_admin_url( 'plugin-install.php' )
		);

		$links = array(
			sprintf(
				'<a href="%s" class="thickbox open-plugin-details-modal" aria-label="%s">%s</a>',
				esc_url( $details_url ),
				esc_attr__( 'More information about NetSuite Integration for WooCommerce', 'netsuite-integration-for-woocommerce' ),
				esc_html__( 'View details', 'netsuite-integration-for-woocommerce' )
			),
			self::link( $urls['website'], __( 'Website', 'netsuite-integration-for-woocommerce' ) ),
			self::link( $urls['support'], __( 'Support', 'netsuite-integration-for-woocommerce' ) ),
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( 'mailto:' . $urls['email'] ),
				esc_html__( 'Email us', 'netsuite-integration-for-woocommerce' )
			),
			self::link( $urls['book'], __( 'Book a call', 'netsuite-integration-for-woocommerce' ) ),
		);

		return array_merge( $meta, array_filter( $links ) );
	}

	/**
	 * One external link, or nothing when no URL is configured.
	 *
	 * @param string $url   Destination.
	 * @param string $label Link text.
	 */
	private static function link( string $url, string $label ): string {
		if ( '' === trim( $url ) ) {
			return '';
		}

		return sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( $url ),
			esc_html( $label )
		);
	}

	/**
	 * Feed the "View details" modal.
	 *
	 * @param false|object|array $result The result object or array. Default false.
	 * @param string             $action The type of information being requested.
	 * @param object             $args   Plugin API arguments.
	 * @return false|object
	 */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}

		$data = get_file_data(
			TMWNI_PLUGIN_FILE,
			array(
				'Name'        => 'Plugin Name',
				'Version'     => 'Version',
				'Author'      => 'Author',
				'AuthorURI'   => 'Author URI',
				'Description' => 'Description',
				'RequiresPHP' => 'Requires PHP',
				'RequiresWP'  => 'Requires at least',
				'TestedWC'    => 'WC tested up to',
			)
		);

		$urls = self::urls();

		$description = wpautop( $data['Description'] )
			. '<h4>' . esc_html__( 'Getting help', 'netsuite-integration-for-woocommerce' ) . '</h4><ul>'
			. '<li><a href="' . esc_url( $urls['docs'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Documentation', 'netsuite-integration-for-woocommerce' ) . '</a></li>'
			. '<li><a href="' . esc_url( $urls['support'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Support', 'netsuite-integration-for-woocommerce' ) . '</a></li>'
			. '<li><a href="mailto:' . esc_attr( $urls['email'] ) . '">' . esc_html( $urls['email'] ) . '</a></li>'
			. '<li><a href="' . esc_url( $urls['book'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Book a call', 'netsuite-integration-for-woocommerce' ) . '</a></li>'
			. '</ul>';

		$information = array(
			'name'          => $data['Name'],
			'slug'          => self::SLUG,
			'version'       => $data['Version'],
			'author'        => sprintf( '<a href="%s">%s</a>', esc_url( $data['AuthorURI'] ), esc_html( $data['Author'] ) ),
			'homepage'      => $urls['website'],
			'requires'      => $data['RequiresWP'] ? $data['RequiresWP'] : '',
			'requires_php'  => $data['RequiresPHP'],
			'last_updated'  => gmdate( 'Y-m-d', (int) filemtime( TMWNI_PLUGIN_FILE ) ),
			'sections'      => array(
				'description' => $description,
				'changelog'   => self::changelog_html(),
			),
			// No wordpress.org listing, so there is nothing to download from
			// here; leaving this empty stops WordPress offering an install
			// button that could not work.
			'download_link' => '',
		);

		return (object) $information;
	}

	/**
	 * The changelog.txt file, rendered for the modal's Changelog tab.
	 *
	 * The file is plain text, one release per block: a "DATE - version X.Y.Z"
	 * heading followed by one entry per line.
	 */
	private static function changelog_html(): string {
		$path = TMWNI_DIR . 'changelog.txt';

		if ( ! is_readable( $path ) ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a file shipped with the plugin.
		$raw = (string) file_get_contents( $path );
		if ( '' === trim( $raw ) ) {
			return '';
		}

		$html      = '';
		$in_list   = false;
		$releases  = 0;
		$max       = (int) apply_filters( 'tmwni_changelog_releases_shown', 10 );

		foreach ( preg_split( '/\r?\n/', $raw ) as $line ) {
			$line = trim( $line );

			if ( '' === $line ) {
				continue;
			}

			if ( preg_match( '/^(.*)\bversion\s+([0-9][0-9.]*)\s*$/i', $line, $m ) ) {
				if ( ++$releases > $max ) {
					break;
				}
				if ( $in_list ) {
					$html   .= '</ul>';
					$in_list = false;
				}
				$html .= '<h4>' . esc_html( trim( $m[2] ) ) . ' <span style="font-weight:400">' . esc_html( trim( $m[1], " -\t" ) ) . '</span></h4>';
				continue;
			}

			if ( 0 === $releases ) {
				// Anything before the first release heading is the file's own
				// title; not useful in the modal.
				continue;
			}

			if ( ! $in_list ) {
				$html   .= '<ul>';
				$in_list = true;
			}
			$html .= '<li>' . esc_html( $line ) . '</li>';
		}

		return $in_list ? $html . '</ul>' : $html;
	}
}
