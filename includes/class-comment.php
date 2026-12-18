<?php
/**
 * ActivityPub Comment Class
 *
 * @package Activitypub
 */

namespace Activitypub;

use Activitypub\Collection\Actors;
use Activitypub\Collection\Remote_Posts;

/**
 * ActivityPub Comment Class.
 *
 * This class is a helper/utils class that provides a collection of static
 * methods that are used to handle comments.
 */
class Comment {
	/**
	 * Initialize the class, registering WordPress hooks.
	 *
	 * @return void
	 */
	public static function init() {
		self::register_comment_types();

		\add_filter( 'map_meta_cap', array( self::class, 'map_meta_cap' ), 10, 4 );
		\add_filter( 'comment_reply_link', array( self::class, 'comment_reply_link' ), 10, 3 );
		\add_filter( 'comment_class', array( self::class, 'comment_class' ), 10, 3 );
		\add_filter( 'comment_feed_where', array( static::class, 'comment_feed_where' ) );
		\add_filter( 'widget_comments_args', array( static::class, 'widget_comments_args' ) );
		\add_filter( 'get_comment_link', array( self::class, 'remote_comment_link' ), 11, 2 );
		\add_action( 'pre_get_comments', array( static::class, 'comment_query' ) );
		\add_filter( 'get_page_of_comment_query_args', array( static::class, 'get_page_of_comment_query_args' ) );
		// First, so it sees core's verdict and leaves approvals from other filters alone.
		\add_filter( 'pre_comment_approved', array( static::class, 'check_previous_comment_approval' ), PHP_INT_MIN, 2 );
		\add_filter( 'pre_comment_approved', array( static::class, 'pre_comment_approved' ), 11, 2 );
		\add_filter( 'comments_open', array( static::class, 'comments_open' ), 10, 2 );
		\add_filter( 'get_avatar_comment_types', array( static::class, 'get_avatar_comment_types' ), 99 );
		\add_action( 'update_option_activitypub_allow_likes', array( self::class, 'maybe_update_comment_counts' ), 10, 2 );
		\add_action( 'update_option_activitypub_allow_reposts', array( self::class, 'maybe_update_comment_counts' ), 10, 2 );
		\add_filter( 'pre_wp_update_comment_count_now', array( static::class, 'pre_wp_update_comment_count_now' ), 5, 3 );
		\add_filter( 'get_comment_author', array( static::class, 'render_emoji' ), 10, 2 );
		\add_filter( 'comment_author', array( static::class, 'unescape_emoji' ), 20, 2 ); // After esc_html().
		\add_filter( 'rest_comment_query', array( static::class, 'rest_comment_query' ) );
		\add_filter( 'comment_text', array( static::class, 'render_blocks' ), 5, 2 ); // Before other filters.
	}

	/**
	 * Render blocks in comment content.
	 *
	 * Comments don't automatically parse blocks like posts do.
	 * This filter renders only leaf activitypub/emoji and activitypub/image blocks, and only
	 * in comments received via ActivityPub.
	 *
	 * @param string           $content The comment content.
	 * @param \WP_Comment|null $comment Optional. The comment being rendered.
	 *
	 * @return string The content with blocks rendered.
	 */
	public static function render_blocks( $content, $comment = null ) {
		if ( empty( $content ) || ! \str_contains( $content, '<!-- wp:activitypub/' ) ) {
			return $content;
		}

		/*
		 * Only the inbox writes this plugin's blocks into comments, so a comment that was not
		 * received renders none and stays as it was stored. The render callbacks also check where
		 * a block comes from, see Blocks::is_activitypub_content(). Without a comment (a
		 * one-argument `comment_text` call), get_comment() returns the comment in scope.
		 */
		$comment = \get_comment( $comment );
		if ( ! $comment || ! self::was_received( $comment ) ) {
			return $content;
		}

		/*
		 * Only approved comments render their blocks, so showing a pending or spam comment, in the
		 * moderation queue for example, downloads nothing. Emoji stay as their shortcode text.
		 */
		$blocks         = \parse_blocks( Emoji::remove_blocks_in_tags( $content ) );
		$output         = '';
		$allowed_blocks = array();
		if ( 'approved' === \wp_get_comment_status( $comment ) ) {
			$allowed_blocks[] = 'activitypub/emoji';

			if ( \get_option( 'activitypub_allow_comment_images' ) ) {
				$allowed_blocks[] = 'activitypub/image';
			}
		}

		/*
		 * The render callbacks only act on blocks of a received comment, see
		 * Blocks::is_activitypub_content(), and images are cached per comment, so removing the
		 * comment removes them.
		 */
		$context_filter = static function ( $context ) use ( $comment ) {
			$context['activitypub/commentId'] = (int) $comment->comment_ID;
			return $context;
		};
		\add_filter( 'render_block_context', $context_filter );

		try {
			foreach ( $blocks as $block ) {
				// Rendering a parent also invokes its children's callbacks, so reject nested blocks.
				if ( \in_array( $block['blockName'], $allowed_blocks, true ) && empty( $block['innerBlocks'] ) ) {
					$output .= \render_block( $block );
				} elseif ( 'activitypub/image' === $block['blockName'] ) {
					// A hidden image is replaced by its description, so a stored img cannot show the remote image.
					$output .= Blocks::render_image_description( $block['attrs'] );
				} else {
					$output .= \serialize_block( $block );
				}
			}
		} finally {
			\remove_filter( 'render_block_context', $context_filter );
		}

		return $output;
	}

	/**
	 * Remove edit capabilities for comments received via ActivityPub.
	 *
	 * @param array  $caps    Array of capabilities.
	 * @param string $cap     Capability name.
	 * @param int    $user_id User ID.
	 * @param array  $args    Array of arguments.
	 *
	 * @return array Modified array of capabilities.
	 */
	public static function map_meta_cap( $caps, $cap, $user_id, $args ) {
		// Nobody may edit a cached post, and core asks for that right to edit a reply to it. A moderator may edit the reply instead.
		$comment = 'edit_comment' === $cap && isset( $args[0] ) ? \get_comment( $args[0] ) : null;
		if ( $comment && (int) $comment->comment_post_ID && is_ap_post( (int) $comment->comment_post_ID ) ) {
			$caps = array( 'moderate_comments' );
		}

		if ( 'edit_comment' === $cap && self::was_received( $args[0] ) ) {
			if ( ! \is_admin() || ( isset( $GLOBALS['current_screen'] ) && 'comment' === $GLOBALS['current_screen']->id ) ) {
				$caps[] = 'do_not_allow';
			}
		}

		return $caps;
	}

	/**
	 * Filter the comment reply link.
	 *
	 * Handles three cases for replies to fediverse comments:
	 * 1. User can federate → show normal reply link
	 * 2. User is logged in but can't federate → show warning (no reply link)
	 * 3. User is not logged in → show remote reply block
	 *
	 * @param string      $link    The HTML markup for the comment reply link.
	 * @param array       $args    An array of arguments overriding the defaults.
	 * @param \WP_Comment $comment The object of the comment being replied.
	 *
	 * @return string The filtered HTML markup for the comment reply link.
	 */
	public static function comment_reply_link( $link, $args, $comment ) {
		if ( self::are_comments_allowed( $comment ) ) {
			return $link;
		}

		// Logged-in user without ActivityPub capability - show warning instead of reply link.
		if ( \is_user_logged_in() ) {
			$author = \esc_html( $comment->comment_author );

			$message = \sprintf(
				/* translators: %s: comment author name */
				\__( '%s is on the Fediverse. To reply to them, ask your administrator to enable ActivityPub for your account.', 'activitypub' ),
				$author
			);

			// Add link to users page if current user can edit users.
			if ( \current_user_can( 'edit_users' ) ) {
				$message = \sprintf(
					/* translators: 1: comment author name, 2: URL to the users management page */
					\__( '%1$s is on the Fediverse. To reply to them, <a href="%2$s">enable ActivityPub for your account</a>.', 'activitypub' ),
					$author,
					\esc_url( \admin_url( 'users.php' ) )
				);
			}

			$warning = \sprintf(
				'<p class="activitypub-reply-warning"><em>%s</em></p>',
				\wp_kses( $message, array( 'a' => array( 'href' => array() ) ) )
			);

			/**
			 * Filters the warning message shown to logged-in users without ActivityPub capability.
			 *
			 * @param string      $warning The warning HTML markup.
			 * @param \WP_Comment $comment The comment being replied to.
			 */
			return \apply_filters( 'activitypub_federation_warning', $warning, $comment );
		}

		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( 'activitypub/remote-reply' ) ) {
			\register_block_type_from_metadata( ACTIVITYPUB_PLUGIN_DIR . 'build/remote-reply' );
		}

		$attributes = array(
			'selectedComment' => self::generate_id( $comment ),
			'commentId'       => $comment->comment_ID,
		);

		$block = \do_blocks( \sprintf( '<!-- wp:activitypub/remote-reply %s /-->', \wp_json_encode( $attributes ) ) );

		/**
		 * Filters the HTML markup for the ActivityPub remote comment reply container.
		 *
		 * @param string $block The HTML markup for the remote reply container.
		 */
		return \apply_filters( 'activitypub_comment_reply_link', $block );
	}

	/**
	 * Check if it is allowed to comment to a comment.
	 *
	 * Checks if the comment is local only or if the user can comment federated comments.
	 *
	 * @param mixed $comment Comment object or ID.
	 *
	 * @return boolean True if the user can comment, false otherwise.
	 */
	public static function are_comments_allowed( $comment ) {
		$comment = \get_comment( $comment );

		if ( ! self::was_received( $comment ) ) {
			return true;
		}

		$current_user = \get_current_user_id();

		if ( ! $current_user ) {
			return false;
		}

		if ( is_single_user() && \user_can( $current_user, 'activitypub' ) ) {
			// On a single user site, comments by users with the `activitypub` capability will be federated as the blog user.
			$current_user = Actors::BLOG_USER_ID;
		}

		// User is not allowed to federate comments.
		return user_can_activitypub( $current_user );
	}

	/**
	 * Check if a comment is federated.
	 *
	 * We consider a comment federated if comment was received via ActivityPub.
	 *
	 * Use this function to check if it is comment that was received via ActivityPub.
	 *
	 * @param mixed $comment Comment object or ID.
	 *
	 * @return boolean True if the comment is federated, false otherwise.
	 */
	public static function was_received( $comment ) {
		$comment = \get_comment( $comment );

		if ( ! $comment ) {
			return false;
		}

		$protocol = \get_comment_meta( $comment->comment_ID, 'protocol', true );

		if ( 'activitypub' === $protocol ) {
			return true;
		}

		return false;
	}

	/**
	 * Check if a comment was federated.
	 *
	 * This function checks if a comment was federated via ActivityPub.
	 *
	 * @param mixed $comment Comment object or ID.
	 *
	 * @return boolean True if the comment was federated, false otherwise.
	 */
	public static function was_sent( $comment ) {
		$comment = \get_comment( $comment );

		if ( ! $comment ) {
			return false;
		}

		$status = \get_comment_meta( $comment->comment_ID, 'activitypub_status', true );

		if ( $status ) {
			return true;
		}

		return false;
	}

	/**
	 * Check if a comment is local only.
	 *
	 * This function checks if a comment is local only and was not sent or received via ActivityPub.
	 *
	 * @param mixed $comment Comment object or ID.
	 *
	 * @return boolean True if the comment is local only, false otherwise.
	 */
	public static function is_local( $comment ) {
		if ( self::was_sent( $comment ) || self::was_received( $comment ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Check if a comment should be federated.
	 *
	 * We consider a comment should be federated if it is authored by a user that is
	 * not disabled for federation and if it is a reply directly to the post or to a
	 * federated comment.
	 *
	 * Use this function to check if a comment should be federated.
	 *
	 * @param mixed $comment Comment object or ID.
	 *
	 * @return boolean True if the comment should be federated, false otherwise.
	 */
	public static function should_be_federated( $comment ) {
		// We should not federate federated comments.
		if ( self::was_received( $comment ) ) {
			return false;
		}

		$comment = \get_comment( $comment );
		$user_id = (int) $comment->user_id;

		// Comments without user can't be federated.
		if ( ! $user_id ) {
			return false;
		}

		if ( is_single_user() && \user_can( $user_id, 'activitypub' ) ) {
			// On a single user site, comments by users with the `activitypub` capability will be federated as the blog user.
			$user_id = Actors::BLOG_USER_ID;
		}

		// User is not allowed to federate comments.
		if ( ! user_can_activitypub( $user_id ) ) {
			return false;
		}

		/*
		 * Do not federate brand-new comments on a post that is not federated itself
		 * (e.g. a private post, a post switched to local visibility, or a non-ActivityPub
		 * post type). This prevents leaking replies on content the post type's read rules
		 * would otherwise protect. Comments that were already sent are allowed through so
		 * their Update and Delete activities can still federate (and tear down remote copies).
		 */
		if ( ! self::was_sent( $comment ) && ! is_post_federated( $comment->comment_post_ID ) ) {
			return false;
		}

		// It is a comment to the post and can be federated.
		if ( empty( $comment->comment_parent ) ) {
			return true;
		}

		// Check if parent comment is federated.
		$parent_comment = \get_comment( $comment->comment_parent );

		return ! self::is_local( $parent_comment );
	}

	/**
	 * Examine a comment ID and look up an existing comment it represents.
	 *
	 * @since 9.1.0 Added the `$args` parameter.
	 *
	 * @param string $id   ActivityPub object ID (usually a URL) to check.
	 * @param array  $args Optional. Additional WP_Comment_Query arguments. Pass `array( 'status' => 'any' )`
	 *                     to also match comments in spam or trash, which the default status excludes.
	 *
	 * @return \WP_Comment|false Comment object, or false on failure.
	 */
	public static function object_id_to_comment( $id, $args = array() ) {
		// Core ignores an empty meta value, so the query would match any comment with a source_id.
		if ( ! $id ) {
			return false;
		}

		$args = \wp_parse_args(
			$args,
			array(
				'number'  => 1,
				'orderby' => 'comment_date',
				'order'   => 'DESC',
			)
		);

		// Force the lookup key and full comment objects, so callers cannot break the return contract.
		$args['fields']     = 'all';
		$args['meta_key']   = 'source_id'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$args['meta_value'] = $id;         // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$args['meta_type']  = 'BINARY';

		$comment_query = new \WP_Comment_Query( $args );

		if ( ! $comment_query->comments ) {
			return false;
		}

		return $comment_query->comments[0];
	}

	/**
	 * Verify if URL is a local comment, or if it is a previously received
	 * remote comment (For threading comments locally).
	 *
	 * @param string $url The URL to check.
	 *
	 * @return int|null Comment ID or null if not found.
	 */
	public static function url_to_commentid( $url ) {
		if ( ! $url || ! \filter_var( $url, \FILTER_VALIDATE_URL ) ) {
			return null;
		}

		// Check for local comment.
		if ( is_same_domain( $url ) ) {
			$query = \wp_parse_url( $url, \PHP_URL_QUERY );

			if ( $query ) {
				\parse_str( $query, $params );

				if ( ! empty( $params['c'] ) ) {
					$comment = \get_comment( $params['c'] );

					if ( $comment ) {
						return (int) $comment->comment_ID;
					}
				}
			}
		}

		$args = array(
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query' => array(
				// Only the ID identifies a comment; the link (`source_url`) is whatever the remote server sent along.
				array(
					'key'   => 'source_id',
					'value' => $url,
					'type'  => 'BINARY',
				),
			),
		);

		$query    = new \WP_Comment_Query();
		$comments = $query->query( $args );

		if ( $comments && \is_array( $comments ) ) {
			return (int) $comments[0]->comment_ID;
		}

		return null;
	}

	/**
	 * Filters the CSS classes to add an ActivityPub class.
	 *
	 * @param string[] $classes    An array of comment classes.
	 * @param string[] $css_class  An array of additional classes added to the list.
	 * @param string   $comment_id The comment ID as a numeric string.
	 *
	 * @return string[] An array of classes.
	 */
	public static function comment_class( $classes, $css_class, $comment_id ) {
		// Check if ActivityPub comment.
		if ( 'activitypub' === \get_comment_meta( $comment_id, 'protocol', true ) ) {
			$classes[] = 'activitypub-comment';
		}

		return $classes;
	}

	/**
	 * Makes the comment feed filterable by comment type.
	 *
	 * Also excludes ActivityPub comment types from the feed when no type is specified,
	 * and replies to remote posts in any case.
	 *
	 * @param string $where The `WHERE` clause for the comment feed query.
	 *
	 * @return string The modified `WHERE` clause.
	 */
	public static function comment_feed_where( $where ) {
		global $wpdb;

		// Replies to remote posts belong to the reader, not to the site's comments.
		$hide_for = self::hide_for();
		if ( $hide_for ) {
			$placeholders = \implode( ', ', \array_fill( 0, \count( $hide_for ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared
			$where .= $wpdb->prepare( \sprintf( " AND {$wpdb->comments}.comment_post_ID NOT IN ( SELECT ID FROM {$wpdb->posts} WHERE post_type IN (%s) )", $placeholders ), ...$hide_for );
		}

		$comment_type = \get_query_var( 'type' );

		if ( 'all' === $comment_type ) {
			return $where;
		}

		$comment_types = self::get_comment_type_slugs();

		if ( \in_array( $comment_type, $comment_types, true ) ) {
			$where .= $wpdb->prepare( ' AND comment_type = %s', $comment_type );
		} else {
			$placeholders = \implode( ', ', \array_fill( 0, \count( $comment_types ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared
			$where .= $wpdb->prepare( \sprintf( ' AND comment_type NOT IN (%s)', $placeholders ), ...$comment_types );
		}

		return $where;
	}

	/**
	 * Keeps replies to remote posts out of the Recent Comments widget and the Latest Comments block.
	 *
	 * @since 9.4.0
	 *
	 * @param array $args The comment query arguments.
	 *
	 * @return array The filtered arguments.
	 */
	public static function widget_comments_args( $args ) {
		$hide_for = self::hide_for();

		// The comment query has no `post_type__not_in`, so list every other post type.
		if ( $hide_for && empty( $args['post_type'] ) ) {
			$args['post_type'] = \array_values( \array_diff( \get_post_types(), $hide_for ) );
		}

		return $args;
	}

	/**
	 * Gets the public comment id via the WordPress comments meta.
	 *
	 * @param  int  $wp_comment_id The internal WordPress comment ID.
	 * @param  bool $fallback      Whether the code should fall back to `source_url` if `source_id` is not set.
	 *
	 * @return string|null           The ActivityPub id/url of the comment.
	 */
	public static function get_source_id( $wp_comment_id, $fallback = true ) {
		$comment_meta = \get_comment_meta( $wp_comment_id );

		if ( ! empty( $comment_meta['source_id'][0] ) ) {
			return $comment_meta['source_id'][0];
		} elseif ( ! empty( $comment_meta['source_url'][0] ) && $fallback ) {
			return $comment_meta['source_url'][0];
		}

		return null;
	}

	/**
	 * Gets the public comment url via the WordPress comments meta.
	 *
	 * @param  int  $wp_comment_id The internal WordPress comment ID.
	 * @param  bool $fallback      Whether the code should fall back to `source_id` if `source_url` is not set.
	 *
	 * @return string|null           The ActivityPub id/url of the comment.
	 */
	public static function get_source_url( $wp_comment_id, $fallback = true ) {
		$comment_meta = \get_comment_meta( $wp_comment_id );

		if ( ! empty( $comment_meta['source_url'][0] ) ) {
			return $comment_meta['source_url'][0];
		} elseif ( ! empty( $comment_meta['source_id'][0] ) && $fallback ) {
			return $comment_meta['source_id'][0];
		}

		return null;
	}

	/**
	 * Link remote comments to source url.
	 *
	 * @param string             $comment_link The comment link.
	 * @param object|\WP_Comment $comment      The comment object.
	 *
	 * @return string $url
	 */
	public static function remote_comment_link( $comment_link, $comment ) {
		if ( ! $comment || \is_admin() || \is_search() ) {
			return $comment_link;
		}

		$remote_comment_link = null;
		if ( 'comment' === $comment->comment_type ) {
			$remote_comment_link = self::get_source_url( $comment->comment_ID );
		}

		return $remote_comment_link ?? $comment_link;
	}


	/**
	 * Generates an ActivityPub URI for a comment
	 *
	 * @param \WP_Comment|int $comment A comment object or comment ID.
	 *
	 * @return string ActivityPub URI for comment
	 */
	public static function generate_id( $comment ) {
		$comment = \get_comment( $comment );

		// Show external comment ID if it exists.
		$public_comment_link = self::get_source_id( (int) $comment->comment_ID );

		if ( $public_comment_link ) {
			return $public_comment_link;
		}

		// Generate URI based on comment ID.
		return \add_query_arg( 'c', $comment->comment_ID, \home_url( '/' ) );
	}

	/**
	 * Check if a post has remote comments
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return bool True if the post has remote comments, false otherwise.
	 */
	private static function post_has_remote_comments( $post_id ) {
		$comments = \get_comments(
			array(
				'post_id'    => $post_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query' => array(
					'relation' => 'AND',
					array(
						'key'     => 'protocol',
						'value'   => 'activitypub',
						'compare' => '=',
					),
					array(
						'key'     => 'source_id',
						'compare' => 'EXISTS',
					),
				),
			)
		);

		return ! empty( $comments );
	}

	/**
	 * Get the comment type by activity type.
	 *
	 * @param string $activity_type The activity type.
	 *
	 * @return array|null The comment type.
	 */
	public static function get_comment_type_by_activity_type( $activity_type ) {
		$activity_type = \strtolower( $activity_type );
		$activity_type = \sanitize_key( $activity_type );
		$comment_types = self::get_comment_types();

		foreach ( $comment_types as $comment_type ) {
			if ( \in_array( $activity_type, $comment_type['activity_types'], true ) ) {
				return $comment_type;
			}
		}

		return null;
	}

	/**
	 * Return the registered custom comment types.
	 *
	 * @return array The registered custom comment types
	 */
	public static function get_comment_types() {
		global $activitypub_comment_types;

		return (array) $activitypub_comment_types;
	}

	/**
	 * Is this a registered comment type.
	 *
	 * @param string $slug The slug of the type.
	 *
	 * @return boolean True if registered.
	 */
	public static function is_registered_comment_type( $slug ) {
		$slug = \strtolower( $slug );
		$slug = \sanitize_key( $slug );

		$comment_types = self::get_comment_types();

		return isset( $comment_types[ $slug ] );
	}

	/**
	 * Return the registered custom comment type slugs.
	 *
	 * @return array The registered custom comment type slugs.
	 */
	public static function get_comment_type_slugs() {
		if ( ! \did_action( 'init' ) ) {
			\_doing_it_wrong( __METHOD__, 'This function should not be called before the init action has run. Comment types are only available after init.', '7.5.0' );

			return array();
		}

		return \array_keys( self::get_comment_types() );
	}

	/**
	 * Get the custom comment type.
	 *
	 * Check if the type is registered, if not, check if it is a custom type.
	 *
	 * It looks for the array key in the registered types and returns the array.
	 * If it is not found, it looks for the type in the custom types and returns the array.
	 *
	 * @param string $type The comment type.
	 *
	 * @return array The comment type.
	 */
	public static function get_comment_type( $type ) {
		$type = \strtolower( $type );
		$type = \sanitize_key( $type );

		$comment_types = self::get_comment_types();
		$type_array    = array();

		// Check array keys.
		if ( \in_array( $type, \array_keys( $comment_types ), true ) ) {
			$type_array = $comment_types[ $type ];
		}

		/**
		 * Filter the comment type.
		 *
		 * @param array $type_array The comment type.
		 */
		return \apply_filters( "activitypub_comment_type_{$type}", $type_array );
	}

	/**
	 * Get a comment type attribute.
	 *
	 * @param string $type The comment type.
	 * @param string $attr The attribute to get.
	 *
	 * @return mixed The value of the attribute.
	 */
	public static function get_comment_type_attr( $type, $attr ) {
		$type_array = self::get_comment_type( $type );

		if ( $type_array && isset( $type_array[ $attr ] ) ) {
			$value = $type_array[ $attr ];
		} else {
			$value = '';
		}

		/**
		 * Filter the comment type attribute.
		 *
		 * @param mixed  $value The value of the attribute.
		 * @param string $type  The comment type.
		 */
		return \apply_filters( "activitypub_comment_type_{$attr}", $value, $type );
	}

	/**
	 * Register the comment types used by the ActivityPub plugin.
	 *
	 * @return void
	 */
	public static function register_comment_types() {
		// Core's icon for the type when it has one (WordPress 7.1+), else the bundled SVG.
		$icon = static function ( $slug, $svg ) {
			$core_icon = \function_exists( 'wp_get_icon' ) ? \wp_get_icon( 'core/' . $slug ) : '';

			return $core_icon ? $core_icon : $svg;
		};

		register_comment_type(
			'repost',
			array(
				'label'          => \__( 'Reposts', 'activitypub' ),
				'singular'       => \__( 'Repost', 'activitypub' ),
				'description'    => 'A repost (or Announce) is when a post appears in the timeline because someone else shared it, while still showing the original author as the source.',
				'icon'           => $icon( 'repost', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="m11.3 17.2-5-5c-.1-.1-.1-.3 0-.4l2.3-2.3-1.1-1-2.3 2.3c-.7.7-.7 1.8 0 2.5l5 5H7.5v1.5h5.3v-5.2h-1.5v2.6zm7.5-6.4-5-5h2.7V4.2h-5.2v5.2h1.5V6.8l5 5c.1.1.1.3 0 .4l-2.3 2.3 1.1 1.1 2.3-2.3c.6-.7.6-1.9-.1-2.5z"/></svg>' ),
				'class'          => 'p-repost',
				'type'           => 'repost',
				'collection'     => 'reposts',
				'activity_types' => array( 'announce' ),
				'excerpt'        => \html_entity_decode( \__( '&hellip; reposted this!', 'activitypub' ) ),
				/* translators: %d: Number of reposts */
				'count_single'   => \_x( '%d repost', 'number of reposts', 'activitypub' ),
				/* translators: %d: Number of reposts */
				'count_plural'   => \_x( '%d reposts', 'number of reposts', 'activitypub' ),
			)
		);

		register_comment_type(
			'like',
			array(
				'label'          => \__( 'Likes', 'activitypub' ),
				'singular'       => \__( 'Like', 'activitypub' ),
				'description'    => 'A like is a small positive reaction that shows appreciation for a post without sharing it further.',
				'icon'           => $icon( 'like', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="m3 12 1 8h1.5l-1-8H3Zm15.8-2h-4.4l.8-3.6c.3-1.3-.7-2.4-1.9-2.4h-.2c-.6 0-1.2.3-1.6.8l-5 6.6c-.3.4-.4.8-.4 1.2v.2l.7 5.4v.2c.2.9 1 1.5 1.9 1.5h8.2c.9 0 1.7-.6 1.9-1.4l1.8-6c.4-1.3-.6-2.6-1.9-2.6Zm.5 2.1-1.8 6c0 .2-.3.4-.5.4H8.8c-.3 0-.5-.2-.5-.4l-.7-5.4v-.4l5-6.6c0-.1.2-.2.4-.2h.2c.3 0 .6.3.5.6l-.8 3.6c-.1.4 0 .9.3 1.3s.7.6 1.2.6h4.4c.3 0 .6.3.5.6Z"/></svg>' ),
				'class'          => 'p-like',
				'type'           => 'like',
				'collection'     => 'likes',
				'activity_types' => array( 'like' ),
				'excerpt'        => \html_entity_decode( \__( '&hellip; liked this!', 'activitypub' ) ),
				/* translators: %d: Number of likes */
				'count_single'   => \_x( '%d like', 'number of likes', 'activitypub' ),
				/* translators: %d: Number of likes */
				'count_plural'   => \_x( '%d likes', 'number of likes', 'activitypub' ),
			)
		);

		register_comment_type(
			'quote',
			array(
				'label'          => \__( 'Quotes', 'activitypub' ),
				'singular'       => \__( 'Quote', 'activitypub' ),
				'description'    => 'A quote is when a post is shared along with an added comment, so the original post appears together with the sharer&#8217;s own words.',
				'icon'           => $icon( 'quote', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M13 6v6h5.2v4c0 .8-.2 1.4-.5 1.7-.6.6-1.6.6-2.5.5h-.3v1.5h.5c1 0 2.3-.1 3.3-1 .6-.6 1-1.6 1-2.8V6H13zm-9 6h5.2v4c0 .8-.2 1.4-.5 1.7-.6.6-1.6.6-2.5.5h-.3v1.5h.5c1 0 2.3-.1 3.3-1 .6-.6 1-1.6 1-2.8V6H4v6z"/></svg>' ),
				'class'          => 'p-quote',
				'type'           => 'quote',
				'collection'     => 'quotes',
				'activity_types' => array( 'quote' ),
				'excerpt'        => \html_entity_decode( \__( '&hellip; quoted this!', 'activitypub' ) ),
				/* translators: %d: Number of quotes */
				'count_single'   => \_x( '%d quote', 'number of quotes', 'activitypub' ),
				/* translators: %d: Number of quotes */
				'count_plural'   => \_x( '%d quotes', 'number of quotes', 'activitypub' ),
			)
		);

		register_comment_type(
			'dislike',
			array(
				'label'          => \__( 'Dislikes', 'activitypub' ),
				'singular'       => \__( 'Dislike', 'activitypub' ),
				'description'    => 'A dislike is a small negative vote, sent by platforms like Lemmy or PieFed.',
				'icon'           => $icon( 'dislike', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M20 12L19 4M10.7705 19.25C11.2291 19.25 11.6602 19.0315 11.9314 18.6617L16.9397 11.8322C16.9784 11.7795 16.9948 11.7138 16.9856 11.649L16.1227 5.60858C16.0523 5.11593 15.6304 4.75 15.1327 4.75H6.72751C6.29382 4.75 5.90956 5.02955 5.77606 5.44218L3.77889 11.6152C3.51769 12.4226 4.11964 13.25 4.96819 13.25H9.02424C9.65647 13.25 10.129 13.8311 10 14.45L9.3611 17.5167C9.17485 18.4107 9.8573 19.25 10.7705 19.25Z"/></svg>' ),
				'class'          => 'p-dislike',
				'type'           => 'dislike',
				'collection'     => 'dislikes',
				'activity_types' => array( 'dislike' ),
				'excerpt'        => \html_entity_decode( \__( '&hellip; disliked this!', 'activitypub' ) ),
				/* translators: %d: Number of dislikes */
				'count_single'   => \_x( '%d dislike', 'number of dislikes', 'activitypub' ),
				/* translators: %d: Number of dislikes */
				'count_plural'   => \_x( '%d dislikes', 'number of dislikes', 'activitypub' ),
			)
		);
	}

	/**
	 * Show avatars on Activities if set.
	 *
	 * @param array $types List of avatar enabled comment types.
	 *
	 * @return array show avatars on Activities
	 */
	public static function get_avatar_comment_types( $types ) {
		$comment_types = self::get_comment_type_slugs();
		$types         = \array_merge( $types, $comment_types );

		return \array_unique( $types );
	}

	/**
	 * Whether the comment list leaves out the replies to a comment.
	 *
	 * The comment list leaves out the registered types, see comment_query(), and with threaded
	 * comments a reply is only shown below its parent, so a reply to such a comment is counted
	 * but never shown. Code that shows one of the types as a comment takes it off that list on
	 * `pre_get_comments`, so the same list is asked here. The hook runs without the query, which
	 * also leaves out the post types that hide their comments in the admin.
	 *
	 * @since 9.5.0
	 *
	 * @param int|\WP_Comment $comment The comment or its ID.
	 *
	 * @return bool True if the replies to the comment are not shown.
	 */
	public static function hides_replies( $comment ) {
		// Without one, get_comment() would return the comment in scope.
		$comment = $comment ? \get_comment( $comment ) : null;

		if ( ! $comment || ! \get_option( 'thread_comments' ) || ! self::is_registered_comment_type( $comment->comment_type ) ) {
			return false;
		}

		$query = new \WP_Comment_Query();
		$query->parse_query( array( 'type__not_in' => self::get_comment_type_slugs() ) );
		\do_action_ref_array( 'pre_get_comments', array( &$query ) );

		return \in_array( $comment->comment_type, (array) $query->query_vars['type__not_in'], true );
	}

	/**
	 * Excludes likes and reposts from comment queries.
	 *
	 * @author Jan Boddez
	 *
	 * @see https://github.com/janboddez/indieblocks/blob/a2d59de358031056a649ee47a1332ce9e39d4ce2/includes/functions.php#L423-L432
	 *
	 * @param \WP_Comment_Query $query Comment count.
	 *
	 * @return void
	 */
	public static function comment_query( $query ) {
		if ( ! $query instanceof \WP_Comment_Query ) {
			return;
		}

		// Do not exclude likes and reposts on ActivityPub requests.
		if ( \defined( 'ACTIVITYPUB_REQUEST' ) && ACTIVITYPUB_REQUEST ) {
			return;
		}

		// Do not exclude likes and reposts on REST requests (handled by rest_comment_query).
		if ( \wp_is_serving_rest_request() ) {
			return;
		}

		// Filter post types for admin requests.
		if ( \is_admin() ) {
			/*
			 * A query for named posts is only restricted when one of them has a hidden post type.
			 * Other posts keep their comments, also objects that are not posts at all, like
			 * WooCommerce orders stored in their own tables, whose notes are comments.
			 */
			$named = \array_filter(
				\array_merge(
					array( \absint( $query->query_vars['post_id'] ?? 0 ) ),
					\wp_parse_id_list( $query->query_vars['post__in'] ?? array() )
				)
			);

			if ( $named && ! \array_intersect( \array_map( 'get_post_type', $named ), self::hide_for() ) ) {
				return;
			}

			$query->query_vars['post_type'] = self::get_allowed_comment_post_types();
			return;
		}

		// Do not exclude likes and reposts on non-singular pages.
		if ( ! \is_singular() ) {
			return;
		}

		$ap_types = self::get_comment_type_slugs();

		/*
		 * If the caller is explicitly asking for one of the ActivityPub
		 * comment types (likes, reposts, …) — or for `'all'`, which WP
		 * treats as a sentinel meaning "include everything, even types we
		 * would normally exclude" — respect that. Otherwise we still merge
		 * our slugs into `type__not_in`, so the AP exclusion composes with
		 * whatever other plugins are filtering on. The previous version
		 * bailed out as soon as any of `type__in`, `type` or `type__not_in`
		 * was set — which let AP comments leak through on themes that use
		 * plugins like GatherPress (which sets `type__in` for its own RSVP
		 * filtering).
		 */
		foreach ( array( 'type__in', 'type' ) as $key ) {
			if ( empty( $query->query_vars[ $key ] ) ) {
				continue;
			}

			$requested = (array) $query->query_vars[ $key ];
			if ( \in_array( 'all', $requested, true ) || \array_intersect( $requested, $ap_types ) ) {
				return;
			}
		}

		$existing                          = (array) ( $query->query_vars['type__not_in'] ?? array() );
		$query->query_vars['type__not_in'] = \array_values( \array_unique( \array_merge( $existing, $ap_types ) ) );
	}

	/**
	 * Keeps comment page math in step with the rendered list.
	 *
	 * `get_page_of_comment()` counts the comments older than the given one with `type => 'all'`.
	 * That is a non-empty type, so `comment_query()` leaves the count alone, and it is the one
	 * value that makes core skip its own `note` exclusion too. `comments_template()` queries with
	 * no type and gets both applied. Counting what the list does not show places the comment on
	 * a later page than the one it renders on, so `get_comment_link()` emits a `cpage` the
	 * comment is not on. Clearing the type puts the count on the same footing as the render.
	 *
	 * @param array $comment_args Arguments for the older-comments count.
	 *
	 * @return array Arguments with the plugin's comment types excluded.
	 */
	public static function get_page_of_comment_query_args( $comment_args ) {
		// The rendered list shows everything on ActivityPub requests, so the count has to as well.
		if ( \defined( 'ACTIVITYPUB_REQUEST' ) && ACTIVITYPUB_REQUEST ) {
			return $comment_args;
		}

		// A caller asking for one type gets a page within that type; only the default is adjusted.
		if ( empty( $comment_args['type'] ) || 'all' !== $comment_args['type'] || ! empty( $comment_args['type__in'] ) ) {
			return $comment_args;
		}

		$excluded_types = self::get_comment_type_slugs();

		// Merge rather than assign, so an exclusion another plugin set earlier survives.
		if ( ! empty( $comment_args['type__not_in'] ) ) {
			$existing       = (array) $comment_args['type__not_in'];
			$excluded_types = \array_values( \array_unique( \array_merge( $existing, $excluded_types ) ) );
		}

		$comment_args['type']         = '';
		$comment_args['type__not_in'] = $excluded_types;

		return $comment_args;
	}

	/**
	 * Filters comments in REST API requests.
	 *
	 * Excludes comments on ActivityPub post types and ActivityPub comment
	 * types (likes, reposts) from the REST API.
	 *
	 * @param array $prepared_args Array of arguments for WP_Comment_Query.
	 *
	 * @return array Modified array of arguments.
	 */
	public static function rest_comment_query( $prepared_args ) {
		// Exclude comments on ActivityPub post types.
		$prepared_args['post_type'] = self::get_allowed_comment_post_types();

		// Exclude ActivityPub comment types (likes, reposts) unless explicitly requested.
		if ( empty( $prepared_args['type'] ) && empty( $prepared_args['type__in'] ) ) {
			$prepared_args['type__not_in'] = self::get_comment_type_slugs();
		}

		return $prepared_args;
	}

	/**
	 * Returns post types that should show comments (excluding hidden post types).
	 *
	 * @return array Array of post type names.
	 */
	private static function get_allowed_comment_post_types() {
		$hide_for = self::hide_for();

		if ( empty( $hide_for ) ) {
			return \get_post_types_by_support( 'comments' );
		}

		return \array_diff( \get_post_types_by_support( 'comments' ), $hide_for );
	}

	/**
	 * Whether comment data that is about to be saved comes from the inbox.
	 *
	 * The data form of was_received(), for filters that run before the comment exists.
	 *
	 * @param array $comment_data The comment data.
	 *
	 * @return bool True if the inbox is saving the comment.
	 */
	private static function is_from_inbox( $comment_data ) {
		return 'activitypub' === ( $comment_data['comment_meta']['protocol'] ?? '' );
	}

	/**
	 * Restrict the history used for core's previous-author approval.
	 *
	 * @since 9.4.1
	 *
	 * @param int|string|\WP_Error $approved     The approved comment status.
	 * @param array                $comment_data The comment data.
	 *
	 * @return int|string|\WP_Error The approval status. 1, 0, 'spam', 'trash', or WP_Error.
	 */
	public static function check_previous_comment_approval( $approved, $comment_data ) {
		/*
		 * Core approves an author with a previously approved comment of the same name and email. The email of a
		 * Fediverse comment is its public handle, not a secret, so core's approval only holds under two more rules.
		 * Both can only hold a comment, never approve one. Core decides everything else. The rules query directly,
		 * not with get_comments(): `pre_get_comments` filters (this plugin's included) change comment queries by context.
		 */
		if (
			( 1 !== $approved && '1' !== $approved ) ||
			! empty( $comment_data['user_id'] ) ||
			empty( $comment_data['comment_author_email'] ) ||
			'1' !== \get_option( 'comment_previously_approved' )
		) {
			return $approved;
		}

		global $wpdb;

		// Not from the Fediverse (comment form, reviews, Webmentions, any plugin): an email that is a Fediverse handle proves nothing.
		if ( ! self::is_from_inbox( $comment_data ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $wpdb->comments c INNER JOIN $wpdb->commentmeta m ON m.comment_id = c.comment_ID AND m.meta_key = 'protocol' AND m.meta_value = 'activitypub' WHERE c.comment_author_email = %s AND c.comment_approved = '1' LIMIT 1", \wp_unslash( $comment_data['comment_author_email'] ) ) ) ? 0 : $approved;
		}

		// Likes, reposts and quotes are left to core. A reply has the type `comment`, or `''` where core does not set that default (WordPress.com).
		if ( ! \in_array( $comment_data['comment_type'], array( 'comment', '' ), true ) ) {
			return $approved;
		}

		/*
		 * A Fediverse reply: a handle can move to another account, so only an approved reply of the same actor counts.
		 *
		 * @todo The remote actor post ID stands in for the actor. Compare the actor URI once remote actor posts are removed.
		 */
		$actor_id = (string) ( $comment_data['comment_meta']['_activitypub_remote_actor_id'] ?? '' );
		if ( ! $actor_id ) {
			return 0;
		}

		// Core's match, name and email (indexed), plus the actor.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $wpdb->comments c INNER JOIN $wpdb->commentmeta m ON m.comment_id = c.comment_ID AND m.meta_key = '_activitypub_remote_actor_id' AND m.meta_value = %s WHERE c.comment_author = %s AND c.comment_author_email = %s AND c.comment_approved = '1' AND c.comment_type IN ( 'comment', '' ) LIMIT 1", $actor_id, \wp_unslash( $comment_data['comment_author'] ), \wp_unslash( $comment_data['comment_author_email'] ) ) ) ? $approved : 0;
	}

	/**
	 * Filter the comment status before it is set.
	 *
	 * @param int|string|\WP_Error $approved     The approved comment status.
	 * @param array                $comment_data The comment data.
	 *
	 * @return int|string|\WP_Error The approval status.
	 */
	public static function pre_comment_approved( $approved, $comment_data ) {
		// Respect 'trash' since it comes from the WordPress disallowed list.
		if ( 'trash' === $approved || \is_wp_error( $approved ) ) {
			return $approved;
		}

		/*
		 * Only the inbox writes the plugin's blocks into comments, so a comment from anywhere else
		 * that contains one goes to spam, before an approval below can let it through. Other blocks
		 * are fine: comment editors such as Verbum save core blocks.
		 *
		 * Checked with the namespace rather than has_blocks(), which needs exactly `<!-- wp:`.
		 */
		if ( ! self::is_from_inbox( $comment_data ) && \str_contains( (string) ( $comment_data['comment_content'] ?? '' ), 'wp:activitypub/' ) ) {
			return 'spam';
		}

		/*
		 * Only return early for already-approved comments.
		 * Don't short-circuit on 'spam' - we may want to override Akismet.
		 */
		if ( 1 === $approved || '1' === $approved ) {
			return $approved;
		}

		// Maybe auto-approve likes and reposts.
		if (
			\in_array( $comment_data['comment_type'], self::get_comment_type_slugs(), true ) &&
			'1' === \get_option( 'activitypub_auto_approve_reactions' )
		) {
			return 1;
		}

		/*
		 * Auto-approve replies to remote posts (ap_post), which no moderation screen shows: the ones
		 * the inbox receives and the ones local users send. Comments are closed on these posts for
		 * every other route, see comments_open().
		 */
		$post_id = $comment_data['comment_post_ID'];
		$post    = \get_post( $post_id );

		if (
			$post && \in_array( $post->post_type, self::hide_for(), true ) &&
			( self::is_from_inbox( $comment_data ) || ! empty( $comment_data['user_id'] ) )
		) {
			return 1;
		}

		return $approved;
	}

	/**
	 * Close comments on remote posts for the comment form, the REST API and XML-RPC.
	 *
	 * Replies to remote posts only come from the inbox and from local users through the outbox,
	 * which do not ask whether comments are open.
	 *
	 * @since 9.6.0
	 *
	 * @param bool $open    Whether comments are open.
	 * @param int  $post_id The post ID.
	 *
	 * @return bool Whether comments are open.
	 */
	public static function comments_open( $open, $post_id ) {
		if ( \in_array( \get_post_type( $post_id ), self::hide_for(), true ) ) {
			return false;
		}

		return $open;
	}

	/**
	 * Update comment counts when interaction settings are disabled.
	 *
	 * Triggers a recount when likes or reposts are disabled to ensure accurate comment counts.
	 *
	 * @param mixed $old_value The old option value.
	 * @param mixed $value     The new option value.
	 *
	 * @return void
	 */
	public static function maybe_update_comment_counts( $old_value, $value ) {
		if ( '1' === $old_value && '1' !== $value ) {
			Migration::update_comment_counts();
		}
	}

	/**
	 * Filters the comment count to exclude ActivityPub comment types.
	 *
	 * @param int|null $new_count The new comment count. Default null.
	 * @param int      $old_count The old comment count.
	 * @param int      $post_id   Post ID.
	 *
	 * @return int|null The updated comment count, or null to use the default query.
	 */
	public static function pre_wp_update_comment_count_now( $new_count, $old_count, $post_id ) {
		if ( null === $new_count ) {
			$excluded_types = \array_filter( self::get_comment_type_slugs(), array( self::class, 'is_comment_type_enabled' ) );

			if ( ! empty( $excluded_types ) ) {
				/*
				 * Include 'note' type when Gutenberg's filter is registered, so a
				 * single query excludes both ActivityPub and Gutenberg types.
				 */
				if ( \has_filter( 'pre_wp_update_comment_count_now', 'gutenberg_exclude_notes_from_comment_count' ) ) {
					$excluded_types[] = 'note';
				}

				/**
				 * Filters the comment types excluded from the comment count.
				 *
				 * Runs at priority 5 on `pre_wp_update_comment_count_now` so that
				 * a single query can exclude types from multiple plugins. Other
				 * plugins can hook here to add their own comment types.
				 *
				 * @since 8.0.0
				 *
				 * @param string[] $excluded_types The comment type slugs to exclude.
				 * @param int      $post_id        The post ID.
				 */
				$excluded_types = \apply_filters( 'activitypub_excluded_comment_types', $excluded_types, $post_id );
				$excluded_types = \array_unique( \array_filter( $excluded_types ) );

				global $wpdb;

				// phpcs:ignore WordPress.DB
				$new_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->comments WHERE comment_post_ID = %d AND comment_approved = '1' AND comment_type NOT IN ('" . \implode( "','", $excluded_types ) . "')", $post_id ) );
			}
		}

		return $new_count;
	}

	/**
	 * Check if a comment type is enabled.
	 *
	 * @param string $comment_type The comment type.
	 * @return bool True if the comment type is enabled.
	 */
	public static function is_comment_type_enabled( $comment_type ) {
		return '1' === \get_option( "activitypub_allow_{$comment_type}s", '1' );
	}

	/**
	 * Get post types to hide comments for.
	 *
	 * These are non-public post types whose comments should not appear
	 * in the main comments list in the WordPress admin, and that only
	 * take replies from the Fediverse and from local users.
	 *
	 * @return string[] Array of post type names to hide comments for.
	 */
	public static function hide_for() {
		$post_types = array( Remote_Posts::POST_TYPE );

		/**
		 * Filters the list of post types to hide comments for.
		 *
		 * Comments on these post types are also closed, except for replies the inbox receives
		 * and replies local users send, which are approved without moderation.
		 *
		 * @param string[] $post_types Array of post type names to hide comments for.
		 */
		return \apply_filters( 'activitypub_hide_comments_for', $post_types );
	}

	/**
	 * Render emoji in comment author name.
	 *
	 * Replaces emoji shortcodes with img tags on the get_comment_author filter.
	 * Emoji data is retrieved from the linked remote actor.
	 *
	 * @param string $author     The comment author name.
	 * @param string $comment_id The comment ID as a numeric string.
	 *
	 * @return string The comment author name with rendered emoji.
	 */
	public static function render_emoji( $author, $comment_id ) {
		$remote_actor_id = \get_comment_meta( $comment_id, '_activitypub_remote_actor_id', true );

		if ( empty( $remote_actor_id ) ) {
			return $author;
		}

		$emoji_data = \get_post_meta( $remote_actor_id, '_activitypub_emoji', true );

		if ( empty( $emoji_data ) ) {
			return $author;
		}

		return Emoji::replace_from_json( $author, $emoji_data );
	}

	/**
	 * Selectively unescape emoji images in comment author.
	 *
	 * This runs at priority 20 after WordPress's esc_html() filter on comment_author.
	 *
	 * @since 9.3.0 Added the `$comment_id` parameter.
	 *
	 * @param string     $author     The comment author name (already escaped by WordPress).
	 * @param int|string $comment_id Optional. The comment ID, as a numeric string from core. Default 0.
	 *
	 * @return string The comment author name with emoji images unescaped.
	 */
	public static function unescape_emoji( $author, $comment_id = 0 ) {
		/*
		 * Core always passes the comment ID, but plugins and themes re-apply this filter
		 * with the name alone. Fall back to the comment in scope so a one-argument caller
		 * does not leave the emoji img sitting there as escaped text.
		 */
		if ( ! $comment_id ) {
			$comment_id = \get_comment_ID();
		}

		/*
		 * Only ActivityPub comments can carry emoji, since render_emoji() is what puts the
		 * img tags there in the first place. Scope this the same way, so an author name
		 * written by anything else is never decoded -- the substring check below is not a
		 * reliable signal on its own, and this filter runs on every comment on the site.
		 */
		if ( false === \strpos( $author, 'class=&quot;emoji&quot;' ) ) {
			return $author;
		}

		$remote_actor_id = \get_comment_meta( $comment_id, '_activitypub_remote_actor_id', true );
		if ( ! $remote_actor_id ) {
			return $author;
		}

		// Only the emoji of this actor, in the form render_emoji() writes them. The rest of the name stays escaped.
		return Emoji::restore_img_tags( $author, \get_post_meta( $remote_actor_id, '_activitypub_emoji', true ) );
	}
}
