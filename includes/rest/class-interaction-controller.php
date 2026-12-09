<?php
/**
 * ActivityPub Interaction Controller file.
 *
 * @package Activitypub
 */

namespace Activitypub\Rest;

use Activitypub\Activity\Activity;
use Activitypub\Collection\Actors;
use Activitypub\Proxy;

use function Activitypub\get_rest_url_by_path;
use function Activitypub\is_user_type_disabled;
use function Activitypub\user_can_activitypub;

/**
 * Interaction Controller.
 *
 * @see https://codeberg.org/fediverse/fep/src/branch/main/fep/3b86/fep-3b86.md
 */
class Interaction_Controller extends \WP_REST_Controller {
	use Rate_Limit;

	/**
	 * The namespace of this controller's route.
	 *
	 * @var string
	 */
	protected $namespace = ACTIVITYPUB_REST_NAMESPACE;

	/**
	 * The base of this controller's route.
	 *
	 * @var string
	 */
	protected $rest_base = 'interactions';

	/**
	 * Readable intent aliases mapped to their FEP-3b86 activity-type intent.
	 *
	 * @since 9.4.0
	 *
	 * @var string[]
	 */
	const INTENT_ALIASES = array(
		'reply' => 'create',
		'quote' => 'quote_request',
	);

	/**
	 * The link schemes a browser can open with this endpoint, mapped to the intent they stand for.
	 *
	 * `web+activitypub` links to an object without saying what to do with it.
	 *
	 * @see https://codeberg.org/fediverse/fep/src/branch/main/fep/07d7/fep-07d7.md
	 *
	 * @since unreleased
	 *
	 * @var string[]
	 */
	const PROTOCOLS = array(
		'web+activitypub' => '',
		'web+follow'      => 'follow',
		'web+reply'       => 'reply',
		'web+share'       => 'quote',
	);

	/**
	 * Get the address a browser opens for a link of each scheme, with `%s` in place of the link.
	 *
	 * @since unreleased
	 *
	 * @return string[] The addresses, keyed by scheme.
	 */
	public static function get_protocol_handlers() {
		$handlers = array();

		foreach ( self::PROTOCOLS as $protocol => $intent ) {
			$args = \array_filter(
				array(
					'intent' => $intent,
					'uri'    => '%s',
				)
			);

			$handlers[ $protocol ] = \add_query_arg( $args, get_rest_url_by_path( 'interactions' ) );
		}

		return $handlers;
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		\register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					// Public by design, it answers a click on another site, so the only gate is how often one caller may ask.
					'permission_callback' => function ( $request ) {
						return $this->rate_limit( 'interactions', 10, $request );
					},
					'args'                => array(
						'uri'    => array(
							'description'       => 'The URI or webfinger ID of the object to interact with.',
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => array( $this, 'sanitize_uri' ),
						),
						'intent' => array(
							'description' => 'The intent of the interaction as a snake-cased activity type (e.g. follow, create, quote_request) or one of the aliases reply, quote.',
							'type'        => 'string',
							'enum'        => \array_merge( \array_map( 'Activitypub\camel_to_snake_case', Activity::TYPES ), \array_keys( self::INTENT_ALIASES ) ),
						),
					),
				),
			)
		);
	}

	/**
	 * Sanitize the URI parameter.
	 *
	 * @param string $uri The URI or webfinger ID of the object to interact with, a link with one of
	 *                    the schemes in `PROTOCOLS`, or shared text with a URL in it.
	 *
	 * @return string Sanitized URI.
	 */
	public function sanitize_uri( $uri ) {
		// A protocol handler passes the whole link, so take its scheme off again.
		$schemes = \implode( '|', \array_map( 'preg_quote', \array_keys( self::PROTOCOLS ) ) );
		$uri     = \preg_replace( \sprintf( '#^(%s):(//)?#i', $schemes ), '', $uri, 1, $is_link );

		// Remove "acct:" prefix if present.
		if ( \str_starts_with( $uri, 'acct:' ) ) {
			$uri = \substr( $uri, 5 );
		}

		// Remove "@" prefix if present.
		$uri = \ltrim( $uri, '@' );

		// A link with a path is an address, also when a part of it looks like a handle ("host/@user.name").
		if ( \is_email( $uri ) && ! ( $is_link && \str_contains( $uri, '/' ) ) ) {
			return \sanitize_text_field( $uri );
		}

		// Such a link has its own scheme in place of HTTPS, and its intent is not part of the address (FEP-07d7).
		if ( $is_link ) {
			// Core builds the whole query again, so only do that to a link that has an intent.
			if ( \preg_match( '/\?(.*&)?intent=/', $uri ) ) {
				$uri = \remove_query_arg( 'intent', $uri );
			}

			if ( ! \preg_match( '#^https?://#i', $uri ) ) {
				$uri = \sprintf( 'https://%s', $uri );
			}
		}

		// A share sheet sends text around the link ("Title https://…"), so take the first URL from it.
		if ( \preg_match( '/\s/', $uri ) && ! \preg_match( '#^\s*https?://#i', $uri ) ) {
			$uri = (string) \current( \preg_grep( '#^https?://#i', \wp_extract_urls( $uri ) ) );
		}

		return \sanitize_url( $uri );
	}

	/**
	 * Retrieves the interaction URL for a given URI.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response Response object on success, dies on failure.
	 */
	public function get_item( $request ) {
		$uri    = $request->get_param( 'uri' );
		$intent = $request->get_param( 'intent' );
		// Aliases resolve to their activity type before dispatch, so callers below only ever see the canonical intent.
		$intent       = \is_string( $intent ) ? ( self::INTENT_ALIASES[ $intent ] ?? $intent ) : $intent;
		$redirect_url = '';
		$object       = Proxy::get( $uri );

		if ( \is_wp_error( $object ) || ! isset( $object['type'] ) ) {
			// Use wp_die as this can be called from the front-end. See https://github.com/Automattic/wordpress-activitypub/pull/1149/files#r1915297109.
			\wp_die(
				\esc_html__( 'The URL is not supported!', 'activitypub' ),
				'',
				array(
					'response'  => 400,
					'back_link' => true,
				)
			);
		}

		if ( ! empty( $object['id'] ) ) {
			$uri = \esc_url_raw( $object['id'] );
		}

		// Prepare URL parameter.
		$url_param = \rawurlencode( $uri );

		switch ( $object['type'] ) {
			case 'Group':
			case 'Person':
			case 'Service':
			case 'Application':
			case 'Organization':
				if ( \get_option( 'activitypub_following_ui', '0' ) ) {
					/*
					 * A browser that opens this link sends no REST nonce, so the current user ID is 0,
					 * which is also the ID of the blog actor. Without a known user, the screen is
					 * chosen by the actors the site has.
					 */
					$user_id = \get_current_user_id();

					if ( $user_id ? user_can_activitypub( $user_id ) : ! is_user_type_disabled( 'user' ) ) {
						$redirect_url = \admin_url( 'users.php?page=activitypub-following-list&resource=' . $url_param );
					} elseif ( user_can_activitypub( Actors::BLOG_USER_ID ) ) {
						$redirect_url = \admin_url( 'options-general.php?page=activitypub&tab=following&resource=' . $url_param );
					}
				}

				/**
				 * Filters the URL used for following an ActivityPub actor.
				 *
				 * @param string $redirect_url The URL to redirect to.
				 * @param string $uri          The URI of the actor to follow.
				 * @param array  $object       The full actor object data.
				 * @param string $intent       The intent of the interaction.
				 */
				$redirect_url = \apply_filters( 'activitypub_interactions_follow_url', $redirect_url, $uri, $object, $intent );
				break;
			case 'Collection':
			case 'CollectionPage':
			case 'OrderedCollection':
			case 'OrderedCollectionPage':
				if ( \get_option( 'activitypub_following_ui', '0' ) ) {
					$redirect_url = \admin_url( 'admin.php?import=starter-kit&url=' . $url_param );
				}

				/**
				 * Filters the URL used for importing a Starter Kit collection.
				 *
				 * @param string $redirect_url The URL to redirect to.
				 * @param string $uri          The URI of the collection to import.
				 * @param array  $object       The full collection object data.
				 * @param string $intent       The intent of the interaction.
				 */
				$redirect_url = \apply_filters( 'activitypub_interactions_starter_kit_url', $redirect_url, $uri, $object, $intent );
				break;
			default:
				if ( 'quote_request' === $intent ) {
					$redirect_url = \admin_url( 'post-new.php?quotation_of=' . $url_param );

					/**
					 * Filters the URL used for quoting an ActivityPub object.
					 *
					 * @since 9.4.0
					 *
					 * @param string $redirect_url The URL to redirect to.
					 * @param string $uri          The URI of the object to quote.
					 * @param array  $object       The full object data being quoted.
					 * @param string $intent       The intent of the interaction.
					 */
					$redirect_url = \apply_filters( 'activitypub_interactions_quote_url', $redirect_url, $uri, $object, $intent );
					break;
				}

				$redirect_url = \admin_url( 'post-new.php?in_reply_to=' . $url_param );

				/**
				 * Filters the URL used for replying to an ActivityPub object.
				 *
				 * By default, this redirects to the WordPress post editor with the in_reply_to parameter set.
				 *
				 * @param string $redirect_url The URL to redirect to.
				 * @param string $uri          The URI of the object to reply to.
				 * @param array  $object       The full object data being replied to.
				 * @param string $intent       The intent of the interaction.
				 */
				$redirect_url = \apply_filters( 'activitypub_interactions_reply_url', $redirect_url, $uri, $object, $intent );
		}

		/**
		 * Filters the redirect URL.
		 *
		 * This filter runs after the type-specific filters and allows for final modifications
		 * to the interaction URL regardless of the object type.
		 *
		 * @param string $redirect_url The URL to redirect to.
		 * @param string $uri          The URI of the object.
		 * @param array  $object       The object being interacted with.
		 * @param string $intent       The intent of the interaction.
		 */
		$redirect_url = \apply_filters( 'activitypub_interactions_url', $redirect_url, $uri, $object, $intent );

		// Check if hook is implemented.
		if ( ! $redirect_url ) {
			// Use wp_die as this can be called from the front-end. See https://github.com/Automattic/wordpress-activitypub/pull/1149/files#r1915297109.
			\wp_die(
				\esc_html__( 'This Interaction type is not supported yet!', 'activitypub' ),
				'',
				array(
					'response'  => 400,
					'back_link' => true,
				)
			);
		}

		return new \WP_REST_Response( null, 302, array( 'Location' => $redirect_url ) );
	}
}
