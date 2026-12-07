<?php
/**
 * Announce handler file.
 *
 * @package Activitypub
 */

namespace Activitypub\Handler;

use Activitypub\Activity\Activity;
use Activitypub\Collection\Actors;
use Activitypub\Collection\Interactions;
use Activitypub\Comment;
use Activitypub\Moderation;
use Activitypub\Proxy;

use function Activitypub\camel_to_snake_case;
use function Activitypub\is_activity;
use function Activitypub\is_activity_public;
use function Activitypub\is_same_host;
use function Activitypub\object_to_id;

/**
 * Handle Create requests.
 */
class Announce {
	/**
	 * Initialize the class, registering WordPress hooks.
	 *
	 * @return void
	 */
	public static function init() {
		\add_action( 'activitypub_inbox_announce', array( self::class, 'handle_announce' ), 10, 3 );
	}

	/**
	 * Handles "Announce" requests.
	 *
	 * @param array                          $announcement The activity-object.
	 * @param int|int[]                      $user_ids     The id(s) of the local blog-user(s).
	 * @param \Activitypub\Activity\Activity $activity     The activity object.
	 *
	 * @return void
	 */
	public static function handle_announce( $announcement, $user_ids, $activity = null ) {
		// Check if Activity is public or not.
		if ( ! is_activity_public( $announcement ) ) {
			// @todo maybe send email
			return;
		}

		// Ignore announces from the blog actor.
		if ( Actors::BLOG_USER_ID === Actors::get_id_by_resource( $announcement['actor'] ) ) {
			return;
		}

		// Check if reposts are allowed.
		if ( ! Comment::is_comment_type_enabled( 'repost' ) ) {
			return;
		}

		self::maybe_save_announce( $announcement, $user_ids );

		$object_url = object_to_id( $announcement['object'] );

		/*
		 * The filter below recognizes the request by its URL, and `Proxy::get()` drops the
		 * fragment before it fetches, so the comparison uses that form. The identifier itself
		 * is passed on as it arrived, so the proxy still gets to refuse what it should refuse.
		 */
		$requested_url = \strip_fragment_from_url( $object_url );

		// Force no redirects for this object's request only, so the requested host stays the authoritative origin.
		$no_redirects = static function ( $args, $url ) use ( $requested_url ) {
			if ( $url === $requested_url ) {
				$args['redirection'] = 0;
			}
			return $args;
		};

		/*
		 * Fetch the activity from its own id rather than the inline copy the Announce
		 * carries: that copy is the announcer's, who is not necessarily the activity's
		 * author. Redirects are forbidden (above) and the cache is bypassed so the
		 * requested host is the authoritative origin — otherwise a redirect, or a
		 * response cached from an earlier redirect-following fetch, could resolve to
		 * attacker content while the host check below still saw the trusted host.
		 */
		\add_filter( 'http_request_args', $no_redirects, 10, 2 );
		$object = Proxy::get( $object_url, array( 'cached' => false ) );
		\remove_filter( 'http_request_args', $no_redirects, 10 );

		if ( ! $object || \is_wp_error( $object ) || ! \is_array( $object ) ) {
			return;
		}

		if ( ! is_activity( $object ) ) {
			return;
		}

		/*
		 * Like the inbox, which accepts only a string id and reads the actor as its id:
		 * the handlers store and compare both as strings.
		 */
		$actor = object_to_id( $object['actor'] ?? null );
		if ( ! $actor || ( isset( $object['id'] ) && ! \is_string( $object['id'] ) ) ) {
			return;
		}
		$object['actor'] = $actor;

		/*
		 * The fetch proves who wrote the activity, not that its actor sends it now. So only what
		 * groups relay for their members (FEP-1b12) is handed on: posts, their edits and deletions,
		 * and votes. Every other activity is only taken from its actor's own delivery. An announced
		 * Announce is not handed on either, so a chain of them ends here.
		 */
		if ( ! \in_array( $object['type'], array( 'Create', 'Update', 'Delete', 'Like', 'Dislike' ), true ) ) {
			return;
		}

		/*
		 * Only an actor's own server may vouch for an activity attributed to it, so the
		 * host it was fetched from must equal its actor's host — the same key-host ==
		 * actor-host binding verify_key_id() enforces for signed requests, generalised
		 * to every relayed activity type.
		 */
		if ( ! is_same_host( $object_url, $object['actor'] ) ) {
			return;
		}

		/*
		 * The requested URL is not always the host that answered: Proxy::get() re-fetches a
		 * document from the id it declares when the two disagree, and returns the re-fetched copy.
		 * Bind the actor to that id as well, which an authentic activity shares a host with.
		 *
		 * Only when the document declares one. The id is derived exactly as Proxy::get()
		 * derives it, so the two cannot disagree about what counts as declared: whatever it treats
		 * as id-less it returns as served, without re-fetching, and the origin check above is
		 * already authoritative for those. Binding them here would drop relayed activities that
		 * legitimately omit an id.
		 */
		$declared_id = $object['id'] ?? '';

		if ( '' !== $declared_id && ! is_same_host( $declared_id, $object['actor'] ) ) {
			return;
		}

		// The inbox checked its blocks against the Announce, not against the activity it carries.
		$inner = Activity::init_from_array( $object );
		if ( Moderation::activity_is_blocked( $inner ) ) {
			return;
		}

		$user_ids = \array_values(
			\array_filter(
				(array) $user_ids,
				static function ( $user_id ) use ( $inner ) {
					return ! Moderation::activity_is_blocked_for_user( $inner, $user_id );
				}
			)
		);

		if ( ! $user_ids ) {
			return;
		}

		// A request asks the owner of an object in their own inbox, an Announce of it asks nobody.
		if ( \str_ends_with( $object['type'], 'Request' ) ) {
			return;
		}

		// The same hook name as the inbox controllers, so `QuoteRequest` and `quote_request` match.
		$type = camel_to_snake_case( $object['type'] );

		/**
		 * Fires after an Announce has been received.
		 *
		 * @param array                               $object   The object.
		 * @param int[]                               $user_ids The ids of the local blog-users.
		 * @param string                              $type     The type of the activity.
		 * @param \Activitypub\Activity\Activity|null $activity The activity object.
		 */
		\do_action( 'activitypub_inbox', $object, (array) $user_ids, $type, $activity );

		/**
		 * Fires after an Announce of a specific type has been received.
		 *
		 * @param array                               $object   The object.
		 * @param int[]                               $user_ids The ids of the local blog-users.
		 * @param \Activitypub\Activity\Activity|null $activity The activity object.
		 */
		\do_action( "activitypub_inbox_{$type}", $object, (array) $user_ids, $activity );
	}

	/**
	 * Try to save the Announce.
	 *
	 * @param array     $activity The activity-object.
	 * @param int|int[] $user_ids The id of the local blog-user.
	 *
	 * @return void
	 */
	public static function maybe_save_announce( $activity, $user_ids ) {
		$url = object_to_id( $activity );

		if ( empty( $url ) ) {
			return;
		}

		// Match any status, so a repost that was marked as spam or trashed still counts as seen.
		$exists = Comment::object_id_to_comment( \esc_url_raw( $url ), array( 'status' => 'any' ) );
		if ( $exists ) {
			return;
		}

		// If the object is a Create activity, extract the actual object from it.
		if ( isset( $activity['object']['type'] ) && 'Create' === $activity['object']['type'] ) {
			$activity['object'] = object_to_id( $activity['object']['object'] );
		}

		$success = false;
		$result  = Interactions::add_reaction( $activity );

		if ( $result && ! \is_wp_error( $result ) ) {
			$success = true;
			$result  = \get_comment( $result );
		}

		/**
		 * Fires after an ActivityPub Announce activity has been handled.
		 *
		 * @param array                            $activity The ActivityPub activity data.
		 * @param int[]                            $user_ids The local user IDs.
		 * @param bool                             $success  True on success, false otherwise.
		 * @param array|string|int|\WP_Error|false $result   The WP_Comment object of the created announce/repost comment, or null if creation failed.
		 */
		\do_action( 'activitypub_handled_announce', $activity, (array) $user_ids, $success, $result );
	}
}
