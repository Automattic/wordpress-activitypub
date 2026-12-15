<?php
/**
 * PWA integration file.
 *
 * @package Activitypub
 */

namespace Activitypub\Integration;

use Activitypub\Rest\Interaction_Controller;

use function Activitypub\get_rest_url_by_path;

/**
 * Progressive Web App integration.
 *
 * Adds the site to the share sheet of a device it is installed on, so a shared
 * Fediverse link opens the interaction endpoint (follow, reply), and makes the
 * installed site the handler of the Fediverse link schemes.
 *
 * @see https://wordpress.org/plugins/pwa/
 * @see https://wordpress.org/plugins/super-progressive-web-apps/
 * @see https://wordpress.org/plugins/pwa-for-wp/
 * @see https://wordpress.org/plugins/iworks-pwa/
 *
 * @since unreleased
 */
class Pwa {

	/**
	 * The filters the supported plugins run their web app manifest through.
	 *
	 * @var string[]
	 */
	const MANIFEST_FILTERS = array(
		'web_app_manifest',
		'superpwa_manifest',
		'pwaforwp_manifest',
		'iworks-pwa/manifest/data',
	);

	/**
	 * Initialize the PWA integration.
	 *
	 * A filter of a plugin that is not active never runs, so there is nothing to detect.
	 *
	 * @return void
	 */
	public static function init() {
		foreach ( self::MANIFEST_FILTERS as $filter ) {
			\add_filter( $filter, array( self::class, 'add_share_target' ) );
			\add_filter( $filter, array( self::class, 'add_protocol_handlers' ) );
		}
	}

	/**
	 * Add the interaction endpoint as handler of the Fediverse link schemes to a web app manifest.
	 *
	 * @since unreleased
	 *
	 * @param array $manifest The web app manifest.
	 *
	 * @return array The web app manifest.
	 */
	public static function add_protocol_handlers( $manifest ) {
		if ( ! \is_array( $manifest ) ) {
			return $manifest;
		}

		$manifest += array( 'protocol_handlers' => array() );

		foreach ( Interaction_Controller::get_protocol_handlers() as $protocol => $url ) {
			$manifest['protocol_handlers'][] = array(
				'protocol' => $protocol,
				'url'      => $url,
			);
		}

		return $manifest;
	}

	/**
	 * Add the interaction endpoint as share target to a web app manifest.
	 *
	 * @param array $manifest The web app manifest.
	 *
	 * @return array The web app manifest.
	 */
	public static function add_share_target( $manifest ) {
		// A share target the site has set up itself wins.
		if ( ! \is_array( $manifest ) || isset( $manifest['share_target'] ) ) {
			return $manifest;
		}

		$action = get_rest_url_by_path( 'interactions' );

		// The shared values replace the query of the action, which would drop `rest_route` on plain permalinks.
		if ( \wp_parse_url( $action, PHP_URL_QUERY ) ) {
			return $manifest;
		}

		$manifest['share_target'] = array(
			'action' => $action,
			'method' => 'GET',
			// Android hands over the shared link as text.
			'params' => array( 'text' => 'uri' ),
		);

		return $manifest;
	}
}
