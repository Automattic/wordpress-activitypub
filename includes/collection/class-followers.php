<?php
/**
 * Followers collection file.
 *
 * @package Activitypub
 */

namespace Activitypub\Collection;

use Activitypub\Signature;
use Activitypub\Tombstone;

use function Activitypub\get_remote_metadata_by_actor;
use function Activitypub\get_rest_url_by_path;
use function Activitypub\get_stored_id_forms;
use function Activitypub\is_same_host;
use function Activitypub\object_to_id;

/**
 * ActivityPub Followers Collection.
 *
 * @author Matt Wiebe
 * @author Matthias Pfefferle
 */
class Followers {
	/**
	 * Cache key for the followers inbox.
	 *
	 * @var string
	 */
	const CACHE_KEY_INBOXES = 'follower_inboxes_%s';

	/**
	 * Meta key for the followers user ID.
	 *
	 * @var string
	 */
	const FOLLOWER_META_KEY = '_activitypub_following';

	/**
	 * Add new Follower.
	 *
	 * @param int    $user_id The ID of the WordPress User.
	 * @param string $actor   The Actor URL.
	 *
	 * @return int|\WP_Error The Follower ID or an WP_Error.
	 */
	public static function add( $user_id, $actor ) {
		$meta = get_remote_metadata_by_actor( $actor );

		if ( Tombstone::exists( $meta ) ) {
			return $meta;
		}

		if ( empty( $meta ) || ! \is_array( $meta ) || \is_wp_error( $meta ) ) {
			return new \WP_Error( 'activitypub_invalid_follower', \__( 'Invalid Follower', 'activitypub' ), array( 'status' => 400 ) );
		}

		/*
		 * The signed sender ($actor) must be the actor we actually resolved. A document that
		 * declares an id on a different host than the one that sent the Follow would
		 * otherwise record a third party, who never sent the Follow, as a follower.
		 */
		if ( ! is_same_host( $actor, object_to_id( $meta ) ) ) {
			return new \WP_Error(
				'activitypub_follower_host_mismatch',
				\__( 'The follower does not match the actor that sent the request.', 'activitypub' ),
				array( 'status' => 403 )
			);
		}

		$post_id = Remote_Actors::upsert( $meta );
		if ( \is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$post_meta = \get_post_meta( $post_id, self::FOLLOWER_META_KEY, false );
		if ( \is_array( $post_meta ) && ! \in_array( (string) $user_id, $post_meta, true ) ) {
			\add_post_meta( $post_id, self::FOLLOWER_META_KEY, $user_id );
			\wp_cache_delete( \sprintf( self::CACHE_KEY_INBOXES, $user_id ), 'activitypub' );
		}

		return $post_id;
	}

	/**
	 * Add new Follower.
	 *
	 * @deprecated 7.6.0 Use {@see Followers::add()}.
	 *
	 * @param int    $user_id The ID of the WordPress User.
	 * @param string $actor   The Actor URL.
	 *
	 * @return int|\WP_Error The Follower ID or an WP_Error.
	 */
	public static function add_follower( $user_id, $actor ) {
		\_deprecated_function( __METHOD__, '7.6.0', 'Activitypub\Collection\Followers::add' );

		return self::add( $user_id, $actor );
	}

	/**
	 * Remove a Follower.
	 *
	 * @param \WP_Post|int $post_or_id The ID of the remote Actor.
	 * @param int          $user_id    The ID of the WordPress User.
	 *
	 * @return bool True on success, false on failure.
	 */
	public static function remove( $post_or_id, $user_id ) {
		$post = \get_post( $post_or_id );

		if ( ! $post ) {
			return false;
		}

		\wp_cache_delete( \sprintf( self::CACHE_KEY_INBOXES, $user_id ), 'activitypub' );

		/**
		 * Fires before a Follower is removed.
		 *
		 * @param \WP_Post                    $post    The remote Actor object.
		 * @param int                         $user_id The ID of the WordPress User.
		 * @param \Activitypub\Activity\Actor $actor   The remote Actor object.
		 */
		\do_action( 'activitypub_followers_pre_remove_follower', $post, $user_id, Remote_Actors::get_actor( $post ) );

		return \delete_post_meta( $post->ID, self::FOLLOWER_META_KEY, $user_id );
	}

	/**
	 * Get a Follower by URI.
	 *
	 * @param int    $user_id The ID of the WordPress User.
	 * @param string $actor   The Actor URL.
	 *
	 * @return \WP_Post|\WP_Error The Follower object or WP_Error on failure.
	 */
	public static function get_by_uri( $user_id, $actor ) {
		global $wpdb;

		list( $inserted, $updated, $raw, $updated_in_admin ) = get_stored_id_forms( $actor );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID FROM $wpdb->posts p INNER JOIN $wpdb->postmeta pm ON p.ID = pm.post_id WHERE p.post_type = %s AND pm.meta_key = %s AND pm.meta_value = %d AND CAST(p.guid AS BINARY) IN (%s, %s, %s, %s) ORDER BY p.ID ASC",
				array(
					Remote_Actors::POST_TYPE,
					self::FOLLOWER_META_KEY,
					$user_id,
					$inserted,
					$updated,
					$raw,
					$updated_in_admin,
				)
			)
		);

		if ( ! $id ) {
			return new \WP_Error(
				'activitypub_follower_not_found',
				\__( 'Follower not found', 'activitypub' ),
				array( 'status' => 404 )
			);
		}

		return \get_post( $id );
	}

	/**
	 * Get a Follower.
	 *
	 * @deprecated 7.6.0 Use {@see Followers::get_by_uri()}
	 *
	 * @param int    $user_id The ID of the WordPress User.
	 * @param string $actor   The Actor URL.
	 *
	 * @return \WP_Post|\WP_Error The Follower object or WP_Error on failure.
	 */
	public static function get_follower( $user_id, $actor ) {
		\_deprecated_function( __METHOD__, '7.6.0', 'Activitypub\Collection\Followers::get_by_uri' );
		return self::get_by_uri( $user_id, $actor );
	}

	/**
	 * Get many followers.
	 *
	 * @param int|null $user_id The ID of the WordPress User.
	 * @param int      $number  Maximum number of results to return.
	 * @param int      $page    Page number.
	 * @param array    $args    The WP_Query arguments.
	 *
	 * @return \WP_Post[] List of `Follower` objects.
	 */
	public static function get_many( $user_id, $number = -1, $page = null, $args = array() ) {
		$data = self::query( $user_id, $number, $page, $args );

		return $data['followers'];
	}

	/**
	 * Get the Followers of a given user.
	 *
	 * @deprecated 7.6.0 Use {@see Followers::get_many()}
	 *
	 * @param int|null $user_id The ID of the WordPress User.
	 * @param int      $number  Maximum number of results to return.
	 * @param int      $page    Page number.
	 * @param array    $args    The WP_Query arguments.
	 *
	 * @return \WP_Post[] List of `Follower` objects.
	 */
	public static function get_followers( $user_id, $number = -1, $page = null, $args = array() ) {
		\_deprecated_function( __METHOD__, '7.6.0', 'Activitypub\Collection\Followers::get_many' );
		return self::get_many( $user_id, $number, $page, $args );
	}

	/**
	 * Get the Followers of a given user, along with a total count for pagination purposes.
	 *
	 * @deprecated 7.6.0 Use {@see Followers::query()}.
	 *
	 * @param int|null $user_id The ID of the WordPress User.
	 * @param int      $number  Maximum number of results to return.
	 * @param int      $page    Page number.
	 * @param array    $args    The WP_Query arguments.
	 *
	 * @return array {
	 *      Data about the followers.
	 *
	 *      @type \WP_Post[] $followers List of `Follower` objects.
	 *      @type int        $total     Total number of followers.
	 *  }
	 */
	public static function get_followers_with_count( $user_id, $number = -1, $page = null, $args = array() ) {
		\_deprecated_function( __METHOD__, '7.6.0', 'Activitypub\Collection\Followers::query' );

		return self::query( $user_id, $number, $page, $args );
	}

	/**
	 * Query followers with pagination info.
	 *
	 * @param int|null $user_id The ID of the WordPress User.
	 * @param int      $number  Maximum number of results to return.
	 * @param int      $page    Page number.
	 * @param array    $args    The WP_Query arguments.
	 *
	 * @return array {
	 *      Data about the followers.
	 *
	 *      @type \WP_Post[] $followers List of `Follower` objects.
	 *      @type int        $total     Total number of followers.
	 *  }
	 */
	public static function query( $user_id, $number = -1, $page = null, $args = array() ) {
		$defaults = array(
			'post_type'      => Remote_Actors::POST_TYPE,
			'posts_per_page' => $number,
			'paged'          => $page,
			'orderby'        => 'ID',
			'order'          => 'DESC',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'     => array(
				'relation' => 'OR',
				array(
					'key'   => self::FOLLOWER_META_KEY,
					'value' => $user_id,
				),
				// for backwards compatibility.
				array(
					'key'   => '_activitypub_user_id',
					'value' => $user_id,
				),
			),
		);

		$args      = \wp_parse_args( $args, $defaults );
		$query     = new \WP_Query( $args );
		$total     = $query->found_posts;
		$followers = \array_filter( $query->posts );

		return \compact( 'followers', 'total' );
	}

	/**
	 * Count the total number of followers.
	 *
	 * @param int $user_id The ID of the WordPress User.
	 *
	 * @return int The number of Followers
	 */
	public static function count( $user_id ) {
		return self::query( $user_id, 1 )['total'];
	}

	/**
	 * Count followers gained in a date range.
	 *
	 * @param int    $user_id The ID of the WordPress User.
	 * @param string $start   Start date (Y-m-d H:i:s).
	 * @param string $end     End date (Y-m-d H:i:s).
	 *
	 * @return int The number of new followers in the date range.
	 */
	public static function count_in_range( $user_id, $start, $end ) {
		$result = self::query(
			$user_id,
			1, // We only need the count.
			null,
			array(
				'date_query' => array(
					array(
						'after'     => $start,
						'before'    => $end,
						'inclusive' => true,
					),
				),
			)
		);

		return $result['total'];
	}

	/**
	 * Count the total number of followers.
	 *
	 * @deprecated 7.6.0 Use {@see Followers::count()}.
	 *
	 * @param int $user_id The ID of the WordPress User.
	 *
	 * @return int The number of Followers
	 */
	public static function count_followers( $user_id ) {
		\_deprecated_function( __METHOD__, '7.6.0', 'Activitypub\Collection\Followers::count' );

		return self::count( $user_id );
	}

	/**
	 * Returns all Inboxes for an Actor's Followers.
	 *
	 * @param int $user_id The ID of the WordPress User.
	 *
	 * @return array The list of Inboxes.
	 */
	public static function get_inboxes( $user_id ) {
		$cache_key = \sprintf( self::CACHE_KEY_INBOXES, $user_id );
		$inboxes   = \wp_cache_get( $cache_key, 'activitypub' );

		if ( false !== $inboxes ) {
			return $inboxes;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT inbox.meta_value
				FROM {$wpdb->postmeta} inbox
				INNER JOIN {$wpdb->postmeta} follower ON follower.post_id = inbox.post_id
				INNER JOIN {$wpdb->posts} actor ON actor.ID = inbox.post_id
				WHERE actor.post_type = %s
				AND actor.post_status = %s
				AND inbox.meta_key = '_activitypub_inbox'
				AND inbox.meta_value <> ''
				AND follower.meta_key = %s
				AND follower.meta_value = %s
				ORDER BY inbox.meta_value",
				Remote_Actors::POST_TYPE,
				'publish',
				self::FOLLOWER_META_KEY,
				(string) $user_id
			)
		);

		$inboxes = \array_filter( $results );
		\wp_cache_set( $cache_key, $inboxes, 'activitypub' );

		return $inboxes;
	}

	/**
	 * Get all Inboxes for a given Activity.
	 *
	 * @param string $json       The ActivityPub Activity JSON.
	 * @param int    $actor_id   The WordPress Actor ID.
	 * @param int    $batch_size Optional. The batch size. Default 50.
	 * @param int    $offset     Optional. The offset. Default 0.
	 *
	 * @return array The list of Inboxes.
	 */
	public static function get_inboxes_for_activity( $json, $actor_id, $batch_size = 50, $offset = 0 ) {
		$activity = \json_decode( $json, true );
		// A Delete or Move concerns every server holding a copy. Create handles its own "Announce" in dual user mode.
		if ( \in_array( $activity['type'] ?? null, array( 'Delete', 'Move' ), true ) ) {
			$inboxes = Remote_Actors::get_inboxes();
		} else {
			$inboxes = self::get_inboxes( $actor_id );
		}

		return \array_slice( $inboxes, $offset, $batch_size );
	}

	/**
	 * Check the status of a given following.
	 *
	 * @param int $post_id The ID of the Post.
	 * @param int $user_id The ID of the WordPress User.
	 *
	 * @return bool The status of the following.
	 */
	public static function follows( $post_id, $user_id ) {
		$all_meta  = \get_post_meta( $post_id );
		$following = $all_meta[ self::FOLLOWER_META_KEY ] ?? array();

		return \in_array( (string) $user_id, $following, true );
	}

	/**
	 * Remove blocked actors from follower lists.
	 *
	 * Called via activitypub_add_user_block hook.
	 *
	 * @param string $value   The blocked actor URI.
	 * @param string $type    The block type (actor, domain, keyword).
	 * @param int    $user_id The user ID.
	 *
	 * @return void
	 */
	public static function remove_blocked_actors( $value, $type, $user_id ) {
		if ( 'actor' !== $type ) {
			return;
		}

		$remote_actor = Remote_Actors::get_by_uri( $value );
		if ( \is_wp_error( $remote_actor ) ) {
			return;
		}

		self::remove( $remote_actor, $user_id );
	}

	/**
	 * Compute the partial follower collection digest for a specific instance.
	 *
	 * Implements FEP-8fcf: Followers collection synchronization.
	 * This is a convenience wrapper that filters followers by authority and then
	 * computes the digest using the standard FEP-8fcf algorithm.
	 *
	 * The digest is created by XORing together the individual SHA256 digests
	 * of each follower's ID.
	 *
	 * @see https://codeberg.org/fediverse/fep/src/branch/main/fep/8fcf/fep-8fcf.md
	 * @see Signature::get_collection_digest() for the core digest algorithm
	 *
	 * @param int    $user_id   The user ID whose followers to compute.
	 * @param string $authority The URI authority (scheme + host) to filter by.
	 *
	 * @return string|false The hex-encoded digest, or false if no followers.
	 */
	public static function compute_partial_digest( $user_id, $authority ) {
		// Get followers filtered by authority.
		$followers    = self::get_by_authority( $user_id, $authority );
		$follower_ids = \array_map( '\Activitypub\unescape_guid', \wp_list_pluck( $followers, 'guid' ) );

		// Delegate to the core digest computation algorithm.
		return Signature::get_collection_digest( $follower_ids );
	}

	/**
	 * Get partial followers collection for a specific instance.
	 *
	 * Returns only followers whose inbox is on the host of the specified URI authority.
	 * Used for FEP-8fcf synchronization.
	 *
	 * @param int    $user_id   The user ID whose followers to get.
	 * @param string $authority The URI authority (scheme + host) to filter by.
	 *
	 * @return \WP_Post[] Array of WP_Post objects.
	 */
	public static function get_by_authority( $user_id, $authority ) {
		$posts = new \WP_Query(
			array(
				'post_type'      => Remote_Actors::POST_TYPE,
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'   => self::FOLLOWER_META_KEY,
						'value' => $user_id,
					),
					array(
						'key'     => '_activitypub_inbox',
						'compare' => 'LIKE',
						'value'   => $authority,
					),
				),
			)
		);

		// Only followers whose inbox is on the host of the authority are kept.
		return \array_values(
			\array_filter(
				$posts->posts ?? array(),
				static function ( $post ) use ( $authority ) {
					return is_same_host( $authority, \get_post_meta( $post->ID, '_activitypub_inbox', true ) );
				}
			)
		);
	}

	/**
	 * Generate the Collection-Synchronization header value for FEP-8fcf.
	 *
	 * @param int    $user_id   The user ID whose followers collection to sync.
	 * @param string $authority The authority of the receiving instance.
	 *
	 * @return string|false The header value, or false if cannot generate.
	 */
	public static function generate_sync_header( $user_id, $authority ) {
		$followers = self::get_by_authority( $user_id, $authority );
		$followers = \array_map( '\Activitypub\unescape_guid', \wp_list_pluck( $followers, 'guid' ) );

		// Compute the digest for this specific authority.
		$digest = Signature::get_collection_digest( $followers );

		if ( ! $digest ) {
			return false;
		}

		// Build the collection ID (followers collection URL).
		$collection_id = get_rest_url_by_path( \sprintf( 'actors/%d/followers', $user_id ) );

		// Build the partial followers URL.
		$url = get_rest_url_by_path(
			\sprintf(
				'actors/%d/followers/sync?authority=%s',
				$user_id,
				\rawurlencode( $authority )
			)
		);

		// Format as per FEP-8fcf (similar to HTTP Signatures format).
		return \sprintf(
			'collectionId="%s", url="%s", digest="%s"',
			$collection_id,
			$url,
			$digest
		);
	}
}
