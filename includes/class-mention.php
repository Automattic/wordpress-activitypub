<?php
/**
 * Mention class file.
 *
 * @package Activitypub
 */

namespace Activitypub;

use Activitypub\Collection\Remote_Actors;
use Activitypub\Webfinger;

/**
 * ActivityPub Mention Class.
 *
 * @author Alex Kirk
 */
class Mention {
	/**
	 * Initialize the class, registering WordPress hooks.
	 *
	 * @return void
	 */
	public static function init() {
		\add_filter( 'the_content', array( self::class, 'the_content' ), 99 );
		\add_filter( 'get_the_excerpt', array( self::class, 'the_excerpt' ), 99, 2 );
		\add_filter( 'comment_text', array( self::class, 'comment_text' ), 10, 2 );
		\add_filter( 'activitypub_extra_field_content', array( self::class, 'the_content' ) );
		\add_filter( 'activitypub_extract_mentions', array( self::class, 'extract_mentions' ), 99, 2 );
		\add_filter( 'activitypub_activity_object_array', array( self::class, 'filter_activity_object' ), 99 );
	}

	/**
	 * Filter only the activity object and replace summery it with URLs
	 * add tag to user.
	 *
	 * @param array $object_array Array of activity.
	 *
	 * @return array The activity object array.
	 */
	public static function filter_activity_object( $object_array ) {
		if ( ! empty( $object_array['summary'] ) ) {
			$object_array['summary'] = self::the_content( $object_array['summary'] );
		}

		if ( ! empty( $object_array['content'] ) ) {
			$object_array['content'] = self::the_content( $object_array['content'] );
		}

		// The maps hold the same text in other languages, so they get the same links.
		if ( ! empty( $object_array['summaryMap'] ) && \is_array( $object_array['summaryMap'] ) ) {
			$object_array['summaryMap'] = \array_map( array( self::class, 'the_content' ), $object_array['summaryMap'] );
		}

		if ( ! empty( $object_array['contentMap'] ) && \is_array( $object_array['contentMap'] ) ) {
			$object_array['contentMap'] = \array_map( array( self::class, 'the_content' ), $object_array['contentMap'] );
		}

		return $object_array;
	}

	/**
	 * Filter to replace the mentions in the content with links.
	 *
	 * @param string $the_content The post content.
	 *
	 * @return string The filtered post-content.
	 */
	public static function the_content( $the_content ) {
		/*
		 * An excerpt is stripped of its tags, which would leave only the `@user` of the link. Without
		 * the link it keeps `@user@host`, which `the_excerpt()` links once the excerpt is built.
		 */
		if ( \doing_filter( 'get_the_excerpt' ) || ! \is_string( $the_content ) ) {
			return $the_content;
		}

		// A received post has its mentions as links already.
		if ( \doing_filter( 'the_content' ) && is_ap_post( \get_post() ) ) {
			return $the_content;
		}

		return enrich_content_data( $the_content, self::get_pattern( $the_content ), array( self::class, 'replace_with_links' ) );
	}

	/**
	 * Filter to replace the mentions in a comment with links.
	 *
	 * In a comment, a handle is only a mention when the comment is sent to the Fediverse. A received
	 * reply has its mentions as links already, and a comment that stays on this site mentions nobody.
	 *
	 * @since 9.5.0
	 *
	 * @param string           $comment_text The comment text.
	 * @param \WP_Comment|null $comment      Optional. The comment. Core passes none when it counts the links of a new comment. Default null.
	 *
	 * @return string The filtered comment text.
	 */
	public static function comment_text( $comment_text, $comment = null ) {
		if ( ! $comment || ! Comment::should_be_federated( $comment ) ) {
			return $comment_text;
		}

		return self::the_content( $comment_text );
	}

	/**
	 * Filter to replace the mentions in an excerpt with links.
	 *
	 * Runs after core and themes built the excerpt, so the links are not stripped with the
	 * rest of the content's HTML.
	 *
	 * @since 9.4.1
	 * @since 9.5.0 Added the `$post` parameter.
	 *
	 * @param string            $excerpt The post excerpt.
	 * @param \WP_Post|int|null $post    Optional. The post of the excerpt. Default null, the current post.
	 *
	 * @return string The filtered excerpt.
	 */
	public static function the_excerpt( $excerpt, $post = null ) {
		// A received post has its mentions as links already.
		if ( is_ap_post( $post ) ) {
			return $excerpt;
		}

		return enrich_content_data( $excerpt, self::get_pattern( $excerpt ), array( self::class, 'replace_with_links' ) );
	}

	/**
	 * The mention pattern for the given content.
	 *
	 * The `u` modifier fails on invalid UTF-8, and without it `\p{…}` matches single bytes of
	 * multibyte characters, so such content is only matched against ASCII handles.
	 *
	 * @param string $content The content to match.
	 *
	 * @return string The pattern.
	 */
	private static function get_pattern( $content ) {
		if ( \preg_match( '//u', $content ) ) {
			return '/@' . ACTIVITYPUB_USERNAME_REGEXP . '/iu';
		}

		return '/@' . \strtr(
			ACTIVITYPUB_USERNAME_REGEXP,
			array(
				'\p{L}'     => 'A-Za-z',
				'\p{Latin}' => 'A-Za-z',
				'\p{M}'     => '',
				'\p{N}'     => '0-9',
			)
		) . '/i';
	}

	/**
	 * A callback for preg_replace to build the user links.
	 *
	 * @param array $result The preg_match results.
	 *
	 * @return string The final string.
	 */
	public static function replace_with_links( $result ) {
		$post = Remote_Actors::fetch_by_acct( $result[0] );

		if ( \is_wp_error( $post ) ) {
			return $result[0];
		}

		$actor = Remote_Actors::get_actor( $post );

		if ( \is_wp_error( $actor ) ) {
			return $result[0];
		}

		$username = $actor->get_preferred_username() ?: $actor->get_name() ?: Sanitize::webfinger( $result[0] );
		$url      = object_to_uri( $actor->get_url() ?: $actor->get_id() );

		return \sprintf( '<a rel="mention" class="u-url mention" href="%1$s">@%2$s</a>', \esc_url( $url ), \esc_html( $username ) );
	}

	/**
	 * Get the Inboxes for the mentioned Actors.
	 *
	 * @param array $mentioned The list of Actors that were mentioned.
	 *
	 * @return array The list of Inboxes.
	 */
	public static function get_inboxes( $mentioned ) {
		$inboxes = array();

		foreach ( $mentioned as $actor ) {
			$inbox = self::get_inbox_by_mentioned_actor( $actor );

			if ( ! \is_wp_error( $inbox ) && $inbox ) {
				$inboxes[] = $inbox;
			}
		}

		return $inboxes;
	}

	/**
	 * Get the inbox from the Remote-Profile of a mentioned Actor.
	 *
	 * @param string $actor The Actor URL.
	 *
	 * @return string|\WP_Error The Inbox-URL or WP_Error if not found.
	 */
	public static function get_inbox_by_mentioned_actor( $actor ) {
		$metadata = get_remote_metadata_by_actor( $actor );

		if ( \is_wp_error( $metadata ) ) {
			return $metadata;
		}

		if ( isset( $metadata['endpoints']['sharedInbox'] ) ) {
			return $metadata['endpoints']['sharedInbox'];
		}

		if ( \array_key_exists( 'inbox', $metadata ) ) {
			return $metadata['inbox'];
		}

		return new \WP_Error( 'activitypub_no_inbox', \__( 'No "Inbox" found', 'activitypub' ), $metadata );
	}

	/**
	 * Extract the mentions from the post_content.
	 *
	 * @param array  $mentions     The already found mentions.
	 * @param string $post_content The post content.
	 *
	 * @return array The discovered mentions.
	 */
	public static function extract_mentions( $mentions, $post_content ) {
		\preg_match_all( self::get_pattern( $post_content ), $post_content, $matches );
		foreach ( $matches[0] ?? array() as $match ) {
			$link = Webfinger::resolve( $match );
			if ( ! \is_wp_error( $link ) ) {
				$mentions[ $match ] = $link;
			}
		}

		/*
		 * Clients and Mastodon write a mention as a link to the actor with a short label,
		 * `<a class="u-url mention" href="…">@user</a>`, so the handle is not in the text.
		 */
		foreach ( self::extract_mention_links( $post_content ) as $href ) {
			if ( \in_array( $href, $mentions, true ) ) {
				continue;
			}

			$acct = Webfinger::uri_to_acct( $href );
			if ( ! \is_wp_error( $acct ) ) {
				$mentions[ \str_replace( 'acct:', '@', $acct ) ] = $href;
			}
		}

		return \array_unique( $mentions );
	}

	/**
	 * The links a piece of content marks as mentions.
	 *
	 * A mention link marks itself with the `mention` class, the microformats convention Mastodon
	 * and the plugin share, or with `rel="mention"`.
	 *
	 * @since 9.4.0
	 *
	 * @param string $content The content.
	 *
	 * @return string[] The hrefs, in order of appearance, without duplicates.
	 */
	public static function extract_mention_links( $content ) {
		$links     = array();
		$processor = new \WP_HTML_Tag_Processor( $content );

		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			$rel = (string) $processor->get_attribute( 'rel' );
			if ( ! $processor->has_class( 'mention' ) && ! \in_array( 'mention', \preg_split( '/\s+/', $rel ), true ) ) {
				continue;
			}

			$href = $processor->get_attribute( 'href' );
			if ( \is_string( $href ) && '' !== $href ) {
				$links[] = $href;
			}
		}

		return \array_values( \array_unique( $links ) );
	}
}
