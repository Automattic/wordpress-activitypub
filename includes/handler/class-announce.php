<?php
/**
 * Announce handler file.
 *
 * @package Activitypub
 */

namespace Activitypub\Handler;

use Activitypub\Collection\Actors;
use Activitypub\Collection\Following;
use Activitypub\Collection\Interactions;
use Activitypub\Comment;
use Activitypub\Proxy;

use function Activitypub\get_rest_url_by_path;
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
		\add_action( 'activitypub_inbox_announce', array( self::class, 'handle_announce' ), 10, 2 );
	}

	/**
	 * Handles "Announce" requests.
	 *
	 * @param array     $announcement The activity-object.
	 * @param int|int[] $user_ids     The id(s) of the local blog-user(s).
	 *
	 * @return void
	 */
	public static function handle_announce( $announcement, $user_ids ) {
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
		 * An activity without an id is not handed on. One sent between servers has to have an id
		 * (ActivityPub 3.1), and the inbox stores and finds it under that id.
		 */
		$declared_id = $object['id'] ?? '';

		if ( ! is_same_host( $declared_id, $object['actor'] ) ) {
			return;
		}

		/*
		 * The fetch above takes the place of a signature. So the activity is delivered to the inbox
		 * of each recipient without one, the way the Dispatcher delivers to local inboxes, and is
		 * checked, stored and handled there like any other delivery, blocks included.
		 */
		$json = \wp_json_encode( $object );

		/*
		 * A group relays the activities of its members to its followers (FEP-1b12). So the activity
		 * is only handed on to recipients who follow the announcing actor.
		 */
		$user_ids = \array_intersect( \array_map( 'intval', (array) $user_ids ), Following::get_follower_ids( $announcement['actor'] ) );

		foreach ( $user_ids as $user_id ) {
			// Core resolves the route of the inbox URL, as in the Dispatcher.
			$inbox = \WP_REST_Request::from_url( get_rest_url_by_path( \sprintf( 'actors/%d/inbox', $user_id ) ) );
			if ( ! $inbox ) {
				continue;
			}

			$request = new \WP_REST_Request( 'POST', $inbox->get_route() );
			$request->set_header( 'Content-Type', 'application/activity+json' );
			$request->set_body( $json );

			// Only this request goes without a signature, and never one to a route that forces it.
			$defer = static function ( $deferred, $inner_request, $force_signature ) use ( $request ) {
				return $inner_request === $request && ! $force_signature ? true : $deferred;
			};

			\add_filter( 'activitypub_defer_signature_verification', $defer, \PHP_INT_MAX, 3 );
			\rest_do_request( $request );
			\remove_filter( 'activitypub_defer_signature_verification', $defer, \PHP_INT_MAX );
		}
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
