<?php
/**
 * Posts collection file.
 *
 * @package Activitypub
 */

namespace Activitypub\Collection;

use Activitypub\Blocks;
use Activitypub\Hashtag;
use Activitypub\Link;

use function Activitypub\get_content_visibility;
use function Activitypub\object_to_id;
use function Activitypub\user_can_act_as_blog;

/**
 * Posts collection.
 *
 * Provides CRUD methods for local WordPress posts created
 * via ActivityPub Client-to-Server (C2S) outbox.
 *
 * @see Remote_Posts for federated posts received via Server-to-Server (S2S).
 */
class Posts {
	/**
	 * Create a WordPress post from an ActivityPub activity.
	 *
	 * @since 8.1.0
	 *
	 * @param array       $activity   The activity data.
	 * @param int         $user_id    The local user ID.
	 * @param string|null $visibility Content visibility.
	 *
	 * @return \WP_Post|\WP_Error The created post on success, WP_Error on failure.
	 */
	public static function create( $activity, $user_id, $visibility = null ) {
		// Resolve the post author. Blog actor falls back to the current user for a real byline.
		$post_author = $user_id > 0 ? $user_id : \get_current_user_id();

		/*
		 * Authorize the request:
		 * - Per-user path: require `publish_posts` on the URL-specified user.
		 * - Blog actor path (post_author falls back to current user): require
		 *   the act-as-blog grant. `publish_posts` is implicit because the
		 *   helper defaults to `manage_options` (administrators).
		 * - Cron/CLI path keeps `post_author = 0` and bypasses both checks.
		 */
		if ( $post_author > 0 ) {
			$authorized = $post_author === (int) $user_id
				? \user_can( $user_id, 'publish_posts' )
				: user_can_act_as_blog();

			if ( ! $authorized ) {
				return new \WP_Error(
					'activitypub_forbidden',
					\__( 'You do not have permission to create posts.', 'activitypub' ),
					array(
						'status' => 403,
						'type'   => 'https://w3id.org/fep/c180#actor-not-authorized',
						'title'  => 'Actor not authorized',
					)
				);
			}
		}

		$object = $activity['object'] ?? array();

		$object_type   = $object['type'] ?? '';
		$content       = \wp_kses_post( $object['content'] ?? '' );
		$name          = \sanitize_text_field( $object['name'] ?? '' );
		$summary       = \wp_kses_post( $object['summary'] ?? '' );
		$plain_summary = \sanitize_text_field( $summary );

		// A summary marked sensitive is a content warning (plain text); otherwise it's a regular excerpt.
		// Route on the sanitized summary so whitespace-only values don't pollute either field.
		$content_warning = ! empty( $object['sensitive'] ) && '' !== $plain_summary ? $plain_summary : '';
		$post_excerpt    = '' === $content_warning && '' !== $plain_summary ? $summary : '';

		// Process content: autop, autolink, hashtags, and convert to blocks.
		$content = self::prepare_content( $content );

		// The Reply block is what makes Transformer\Post::get_in_reply_to() emit inReplyTo.
		if ( ! empty( $object['inReplyTo'] ) ) {
			$content = self::reply_block( object_to_id( $object['inReplyTo'] ) ) . $content;
		}

		// Use name as title for Articles, or generate from content for Notes.
		$title = $name;
		if ( empty( $title ) && ! empty( $content ) ) {
			$title = \wp_trim_words( \wp_strip_all_tags( $content ), 10, '...' );
		}

		// Determine visibility if not provided.
		if ( null === $visibility ) {
			$visibility = get_content_visibility( $activity );
		}

		$post_data = array(
			'post_author'  => $post_author,
			'post_title'   => $title,
			'post_content' => $content,
			'post_excerpt' => $post_excerpt,
			'post_status'  => ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE === $visibility ? 'private' : 'publish',
			'post_type'    => 'post',
			'meta_input'   => array(
				'activitypub_content_visibility' => $visibility,
				'activitypub_content_warning'    => $content_warning,
			),
		);

		$set_status_format = static function ( $post_id ) {
			\set_post_format( $post_id, 'status' );
		};

		// The scheduler serializes the Create on this hook at priority 33; the format must be set before that.
		if ( 'Note' === $object_type ) {
			\add_action( 'wp_after_insert_post', $set_status_format, 10 );
		}

		// Slashed, because wp_insert_post() unslashes what it is given, the block attributes and the meta included.
		$post_id = \wp_insert_post( \wp_slash( $post_data ), true );

		\remove_action( 'wp_after_insert_post', $set_status_format, 10 );

		if ( \is_wp_error( $post_id ) ) {
			return $post_id;
		}

		return \get_post( $post_id );
	}

	/**
	 * Update a WordPress post from an ActivityPub activity.
	 *
	 * @since 8.1.0
	 *
	 * @param \WP_Post    $post       The post to update.
	 * @param array       $activity   The activity data.
	 * @param string|null $visibility Content visibility.
	 *
	 * @return \WP_Post|\WP_Error The updated post on success, WP_Error on failure.
	 */
	public static function update( $post, $activity, $visibility = null ) {
		$object = $activity['object'] ?? array();

		$content       = \wp_kses_post( $object['content'] ?? '' );
		$name          = \sanitize_text_field( $object['name'] ?? '' );
		$summary       = \wp_kses_post( $object['summary'] ?? '' );
		$plain_summary = \sanitize_text_field( $summary );

		// A summary marked sensitive is a content warning (plain text); otherwise it's a regular excerpt.
		// Route on the sanitized summary so whitespace-only values don't pollute either field.
		$content_warning = ! empty( $object['sensitive'] ) && '' !== $plain_summary ? $plain_summary : '';
		$post_excerpt    = '' === $content_warning && '' !== $plain_summary ? $summary : '';

		// Process content: autop, autolink, hashtags, and convert to blocks.
		$content = self::prepare_content( $content );

		$in_reply_to = ! empty( $object['inReplyTo'] ) ? object_to_id( $object['inReplyTo'] ) : '';

		// The reply target only lives in the stored Reply block, so an Update without inReplyTo keeps it.
		if ( ! $in_reply_to ) {
			foreach ( \parse_blocks( $post->post_content ) as $block ) {
				if ( 'activitypub/reply' === $block['blockName'] && ! empty( $block['attrs']['url'] ) ) {
					$in_reply_to = $block['attrs']['url'];
					break;
				}
			}
		}

		if ( $in_reply_to ) {
			$content = self::reply_block( $in_reply_to ) . $content;
		}

		// Use name as title for Articles, or generate from content for Notes.
		$title = $name;
		if ( empty( $title ) && ! empty( $content ) ) {
			$title = \wp_trim_words( \wp_strip_all_tags( $content ), 10, '...' );
		}

		// Determine visibility if not provided.
		if ( null === $visibility ) {
			$visibility = get_content_visibility( $activity );
		}

		$post_data = array(
			'ID'           => $post->ID,
			'post_title'   => $title,
			'post_content' => $content,
			'post_excerpt' => $post_excerpt,
			'meta_input'   => array(
				'activitypub_content_visibility' => $visibility,
				'activitypub_content_warning'    => $content_warning,
			),
		);

		// Slashed like in create().
		$post_id = \wp_update_post( \wp_slash( $post_data ), true );

		if ( \is_wp_error( $post_id ) ) {
			return $post_id;
		}

		return \get_post( $post_id );
	}

	/**
	 * Delete (trash) a WordPress post.
	 *
	 * @since 8.1.0
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return \WP_Post|false|null Post data on success, false or null on failure.
	 */
	public static function delete( $post_id ) {
		return \wp_trash_post( $post_id );
	}

	/**
	 * Serialize a Reply block for the given URL.
	 *
	 * @since 9.4.0
	 *
	 * @param string $url The URL of the object being replied to.
	 *
	 * @return string The block markup, followed by a newline.
	 */
	private static function reply_block( $url ) {
		// Stripping angle brackets keeps a URL containing `-->` from closing the block comment early.
		return '<!-- wp:activitypub/reply ' . \wp_json_encode( array( 'url' => \esc_url_raw( $url ) ), JSON_UNESCAPED_SLASHES ) . ' /-->' . "\n";
	}

	/**
	 * Prepare content for storage as a WordPress post.
	 *
	 * Applies wpautop (for plain text), autolinks bare URLs,
	 * converts hashtags to links, and wraps in block markup.
	 *
	 * @since 8.1.0
	 *
	 * @param string $content The HTML or plain-text content.
	 *
	 * @return string The processed content with block markup.
	 */
	public static function prepare_content( $content ) {
		if ( empty( $content ) ) {
			return '';
		}

		// Wrap plain text in paragraphs if it has no block-level HTML.
		if ( ! \preg_match( '/<(p|h[1-6]|ul|ol|blockquote|figure|hr|img|div|pre|table)\b/i', $content ) ) {
			$content = \wpautop( $content );
		}

		// Convert bare URLs to links.
		$content = Link::the_content( $content );

		// Convert #hashtags to links.
		$content = Hashtag::the_content( $content );

		// Convert HTML to block markup.
		$content = Blocks::convert_from_html( $content );

		return $content;
	}
}
