<?php
/**
 * Comment Reply Email Notification integration.
 *
 * @package Activitypub
 */

namespace Activitypub\Integration;

use function Activitypub\was_comment_received;

/**
 * Prevent email notifications to remote ActivityPub handles.
 *
 * @see https://wordpress.org/plugins/comment-reply-email-notification/
 */
class Comment_Reply_Email_Notification {
	/**
	 * Initialize the integration.
	 *
	 * @since unreleased
	 *
	 * @return void
	 */
	public static function init() {
		\add_filter( 'get_comment_metadata', array( self::class, 'get_comment_metadata' ), 10, 4 );
	}

	/**
	 * Treat remote comments as unsubscribed from reply emails.
	 *
	 * Remote handles are stored in the email field but are not email addresses.
	 * The notification plugin assumes comments without subscription metadata are
	 * subscribed. Filter reads so this also protects previously received comments.
	 *
	 * @since unreleased
	 *
	 * @param mixed  $value      The existing metadata override.
	 * @param int    $comment_id The comment ID.
	 * @param string $meta_key   The metadata key.
	 * @param bool   $single     Whether to return a single value.
	 * @return mixed The subscription override, or the original value.
	 */
	public static function get_comment_metadata( $value, $comment_id, $meta_key, $single ) {
		if ( 'cren_subscribe_to_comment' === $meta_key && was_comment_received( $comment_id ) ) {
			return $single ? 'off' : array( 'off' );
		}

		return $value;
	}
}
