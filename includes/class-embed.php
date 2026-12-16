<?php
/**
 * ActivityPub Embed Handler.
 *
 * @package Activitypub
 */

namespace Activitypub;

/**
 * Class to handle embedding ActivityPub content.
 */
class Embed {

	/**
	 * Initialize the embed handler.
	 *
	 * @return void
	 */
	public static function init() {
		\add_filter( 'pre_oembed_result', array( self::class, 'maybe_use_activitypub_embed' ), 10, 3 );
		\add_filter( 'oembed_dataparse', array( self::class, 'handle_filtered_oembed_result' ), 11, 3 );
		\add_filter( 'oembed_request_post_id', array( self::class, 'register_fallback_hook' ) );
		\add_filter( 'embed_oembed_html', array( self::class, 'encode_embed_html' ) );
	}

	/**
	 * Encode the shortcode brackets of a card, also of one that core reads from its cache.
	 *
	 * @since unreleased
	 *
	 * @param string|false $html The embed HTML, also when core reads it from its cache.
	 *
	 * @return string|false The embed HTML, a card with `[` encoded.
	 */
	public static function encode_embed_html( $html ) {
		// Every card starts with this element; before 9.4.0 it had more classes.
		if ( ! \is_string( $html ) || false === \strpos( $html, '<div class="activitypub-embed' ) ) {
			return $html;
		}

		return encode_shortcode_brackets( $html );
	}

	/**
	 * Get an ActivityPub embed HTML for a URL.
	 *
	 * @param string  $url        The URL to get the embed for.
	 * @param boolean $inline_css Optional. Whether to inline CSS. Default true.
	 *
	 * @return string|false The embed HTML or false if not found.
	 */
	public static function get_html( $url, $inline_css = true ) {
		// Try to get ActivityPub representation.
		$object = Proxy::get( $url );

		if ( \is_wp_error( $object ) || ! is_activity_object( $object ) ) {
			return false;
		}

		return self::get_html_for_object( $object, $inline_css );
	}

	/**
	 * Get an ActivityPub embed HTML for an ActivityPub object.
	 *
	 * @param array   $activity_object The ActivityPub object to build the embed for.
	 * @param boolean $inline_css      Optional. Whether to inline CSS. Default true.
	 *
	 * @return string The embed HTML.
	 */
	public static function get_html_for_object( $activity_object, $inline_css = true ) {
		// An actor is its own author: the card is about them, not about something they wrote.
		$is_actor = is_actor( $activity_object );

		// `attributedTo` may be a string, an embedded actor object, or a list of references. Normalize it to a URI string before use.
		$author_url = $is_actor
			? object_to_uri( $activity_object['url'] ?? $activity_object['id'] ?? '' ) ?? ''
			: object_to_uri( $activity_object['attributedTo'] ?? '' ) ?? '';
		$avatar_url = object_to_uri( $activity_object['icon']['url'] ?? '' ) ?? '';
		$author     = $is_actor ? $activity_object : array();

		/*
		 * A post carries its author's address, rarely their name and almost never their avatar,
		 * so the actor is asked for both. The lookup is cached, so a rendered post costs nothing
		 * beyond the first one.
		 */
		if ( ! $is_actor && $author_url ) {
			$author = Proxy::get( $author_url );

			if ( \is_wp_error( $author ) ) {
				$author = array();
			} else {
				$avatar_url = $avatar_url ? $avatar_url : object_to_uri( $author['icon']['url'] ?? '' ) ?? '';
			}
		}

		// The display name, the handle, and the address as the last resort.
		$username    = string_or_empty( $author['preferredUsername'] ?? '' );
		$author_name = string_or_empty( $author['name'] ?? '' );
		if ( '' === $author_name ) {
			$author_name = $username ?: $author_url;
		}

		$webfinger = string_or_empty( $author['webfinger'] ?? '' );
		if ( '' === $webfinger ) {
			$domain = \wp_parse_url( object_to_uri( $author['url'] ?? '' ) ?? '', PHP_URL_HOST );
			// Construct webfinger-style identifier from username and domain, or fall back to the URL.
			$webfinger = $username && $domain ? '@' . $username . '@' . $domain : $author_url;
		} else {
			// A server gives the address as `user@host` or `acct:user@host`, the card shows it as `@user@host`.
			$webfinger = '@' . Sanitize::webfinger( $webfinger );
		}

		$title = $is_actor ? '' : string_or_empty( $activity_object['name'] ?? '' );
		// An actor's bio is its `summary`, a post's text its `content`.
		$content   = string_or_empty( $is_actor ? $activity_object['summary'] ?? '' : $activity_object['content'] ?? '' );
		$timestamp = date_to_timestamp( $activity_object['published'] ?? null );
		$published = $timestamp ? \gmdate( \get_option( 'date_format' ) . ', ' . \get_option( 'time_format' ), $timestamp ) : '';
		$boosts    = isset( $activity_object['shares']['totalItems'] ) ? (int) $activity_object['shares']['totalItems'] : null;
		$favorites = isset( $activity_object['likes']['totalItems'] ) ? (int) $activity_object['likes']['totalItems'] : null;

		$audio  = null;
		$images = array();
		$video  = null;
		$image  = object_to_uri( $activity_object['image'] ?? null );
		if ( $image ) {
			$images = array(
				array(
					'url'  => $image,
					'name' => string_or_empty( $activity_object['image']['name'] ?? '' ),
				),
			);
		} elseif ( \is_array( $activity_object['attachment'] ?? null ) ) {
			foreach ( $activity_object['attachment'] as $attachment ) {
				$item = array(
					'url'  => object_to_uri( $attachment['url'] ?? '' ),
					'name' => string_or_empty( $attachment['name'] ?? '' ),
				);
				if ( ! $item['url'] ) {
					continue;
				}

				$media_type = string_or_empty( $attachment['mediaType'] ?? '' );
				$type       = $media_type ? \strtok( $media_type, '/' ) : \strtolower( string_or_empty( $attachment['type'] ?? '' ) );

				switch ( $type ) {
					case 'image':
						$images[] = $item;
						break;
					case 'video':
						$video = $item;
						break 2;
					case 'audio':
						$audio = $item;
						break 2;
				}
			}
			$images = \array_slice( $images, 0, 4 );
		}

		\ob_start();
		\load_template(
			ACTIVITYPUB_PLUGIN_DIR . 'templates/embed.php',
			false,
			array(
				'audio'       => $audio,
				'author_name' => $author_name,
				'author_url'  => $author_url,
				'avatar_url'  => $avatar_url,
				'boosts'      => $boosts,
				'content'     => $content,
				'favorites'   => $favorites,
				'images'      => $images,
				'published'   => $published,
				'title'       => $title,
				'url'         => (string) object_to_id( $activity_object ),
				'video'       => $video,
				'webfinger'   => $webfinger,
			)
		);

		if ( $inline_css ) {
			// Grab the CSS.
			$css = \file_get_contents( ACTIVITYPUB_PLUGIN_DIR . 'assets/css/activitypub-embed.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			// We embed CSS directly because this may be in an iframe.
			\printf( '<style>%s</style>', $css ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		// A little light whitespace cleanup, and no shortcodes on any way the card takes into a post.
		return encode_shortcode_brackets( \preg_replace( '/\s+/', ' ', \ob_get_clean() ) );
	}

	/**
	 * Check if a real oEmbed result exists for the given URL.
	 *
	 * @param string $url The URL to check.
	 * @param array  $args Additional arguments passed to wp_oembed_get().
	 * @return bool True if a real oEmbed result exists, false otherwise.
	 */
	public static function has_real_oembed( $url, $args = array() ) {
		// Temporarily remove our filter to avoid infinite loops.
		\remove_filter( 'pre_oembed_result', array( self::class, 'maybe_use_activitypub_embed' ) );

		// Try to get a "real" oEmbed result. If found, it'll be cached to avoid unnecessary HTTP requests in `wp_oembed_get`.
		$oembed_result = \wp_oembed_get( $url, $args );

		// Add our filter back.
		\add_filter( 'pre_oembed_result', array( self::class, 'maybe_use_activitypub_embed' ), 10, 3 );

		return false !== $oembed_result;
	}

	/**
	 * Filter the oembed result to handle ActivityPub content when no oEmbed is found.
	 * Implementation is a bit weird because there's no way to filter on a false result, we have to use `pre_oembed_result`.
	 *
	 * @param null|string $result The UNSANITIZED (and potentially unsafe) HTML that should be used to embed.
	 * @param string      $url    The URL to the content that should be attempted to be embedded.
	 * @param array       $args   Additional arguments passed to wp_oembed_get().
	 * @return null|string         Return null to allow normal oEmbed processing, or string for ActivityPub embed.
	 */
	public static function maybe_use_activitypub_embed( $result, $url, $args ) {
		// If we already have a result, return it.
		if ( null !== $result ) {
			return $result;
		}

		// If we found a real oEmbed, return null to allow normal processing.
		if ( self::has_real_oembed( $url, $args ) ) {
			return null;
		}

		// No oEmbed found, try to get ActivityPub representation.
		$html = get_embed_html( $url );

		// If we couldn't get an ActivityPub embed either, return null to allow normal processing.
		if ( ! $html ) {
			return null;
		}

		// Return the ActivityPub embed HTML.
		return $html;
	}

	/**
	 * Handle cases where WordPress has filtered out the oEmbed result for security reasons,
	 * but we can provide a safe ActivityPub-specific markup.
	 *
	 * This runs after wp_filter_oembed_result has potentially nullified the result.
	 *
	 * @param string|false $html The returned oEmbed HTML.
	 * @param object       $data A data object result from an oEmbed provider.
	 * @param string       $url  The URL of the content to be embedded.
	 * @return string|false      The filtered oEmbed HTML or our ActivityPub embed.
	 */
	public static function handle_filtered_oembed_result( $html, $data, $url ) {
		// If we already have valid HTML, return it.
		if ( $html ) {
			return $html;
		}

		// If this isn't a rich or video type, we can't help.
		if ( ! isset( $data->type ) || ! \in_array( $data->type, array( 'rich', 'video' ), true ) ) {
			return $html;
		}

		// If there's no HTML in the data, we can't help.
		if ( empty( $data->html ) || ! \is_string( $data->html ) ) {
			return $html;
		}

		// Try to get ActivityPub representation.
		$activitypub_html = self::get_html( $url );
		if ( ! $activitypub_html ) {
			return $html;
		}

		// Return our safer ActivityPub embed HTML.
		return $activitypub_html;
	}

	/**
	 * Register the fallback hook for oEmbed requests.
	 *
	 * Avoids filtering every single API request.
	 *
	 * @param int $post_id The post ID.
	 * @return int The post ID.
	 */
	public static function register_fallback_hook( $post_id ) {
		\add_filter( 'rest_request_after_callbacks', array( self::class, 'oembed_fediverse_fallback' ), 10, 3 );

		return $post_id;
	}

	/**
	 * Fallback for oEmbed requests to the Fediverse.
	 *
	 * @param \WP_REST_Response|\WP_Error|\stdClass $response Result to send to the client. Core passes the oEmbed data as an object.
	 * @param array                                 $handler  Route handler used for the request.
	 * @param \WP_REST_Request                      $request  Request used to generate the response.
	 *
	 * @return \WP_REST_Response|\WP_Error|\stdClass The response to send to the client.
	 */
	public static function oembed_fediverse_fallback( $response, $handler, $request ) {
		if ( '/oembed/1.0/proxy' !== $request->get_route() ) {
			return $response;
		}

		if ( ( \is_wp_error( $response ) && 'oembed_invalid_url' === $response->get_error_code() ) || empty( $response->html ) ) {
			$url    = $request->get_param( 'url' );
			$object = Proxy::get( $url );
			$html   = \is_wp_error( $object ) || ! is_activity_object( $object ) ? false : self::get_html_for_object( $object );

			if ( $html ) {
				$args = $request->get_params();
				$data = (object) array(
					'provider_name'  => 'ActivityPub oEmbed',
					'html'           => $html,
					'scripts'        => array(),
					// A link to a post as another server shows it is answered by the post itself, so the editor can point the block at it.
					'activitypub_id' => object_to_id( $object ),
				);

				/** This filter is documented in wp-includes/class-wp-oembed.php */
				$data->html = \apply_filters( 'oembed_result', $data->html, $url, $args );

				/** This filter is documented in wp-includes/class-wp-oembed-controller.php */
				$ttl = \apply_filters( 'rest_oembed_ttl', DAY_IN_SECONDS, $url, $args );

				\set_transient( 'oembed_' . \md5( \serialize( $args ) ), $data, $ttl ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize

				$response = new \WP_REST_Response( $data );
			}
		} elseif ( ! empty( $request->get_param( 'activitypub' ) ) ) {
			/*
			 * If the 'activitypub' parameter is present, perform an additional validation step:
			 * Ensure the provided URL resolves to a valid ActivityPub object.
			 *
			 * This differs from the standard oEmbed flow, which does not explicitly validate
			 * the URL as an ActivityPub object unless the initial oEmbed lookup fails.
			 * This block is triggered for requests from the Federated Reply block, where we
			 * want to inform users whether post authors will be notified of the reply.
			 */
			$object = Proxy::get( $request->get_param( 'url' ) );

			if ( \is_wp_error( $object ) || ! is_activity_object( $object ) ) {
				$response = new \WP_Error( 'oembed_invalid_url', \get_status_header_desc( 404 ), array( 'status' => 404 ) );
			} elseif ( $response instanceof \stdClass ) {
				$response->activitypub_id = object_to_id( $object );
			}
		}

		return $response;
	}
}
