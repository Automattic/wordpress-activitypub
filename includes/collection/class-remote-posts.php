<?php
/**
 * Remote Posts collection file.
 *
 * @package Activitypub
 */

namespace Activitypub\Collection;

use Activitypub\Emoji;
use Activitypub\Sanitize;

use function Activitypub\date_to_timestamp;
use function Activitypub\get_id_hash;
use function Activitypub\get_stored_id_forms;
use function Activitypub\is_same_actor;
use function Activitypub\is_same_host;
use function Activitypub\object_to_id;
use function Activitypub\object_to_uri;
use function Activitypub\process_remote_media;
use function Activitypub\string_or_empty;

/**
 * Remote Posts collection.
 *
 * Provides methods to retrieve, create, update, and manage remote
 * ActivityPub posts (articles, notes, media, etc.) received via
 * Server-to-Server (S2S) federation.
 *
 * @see Posts for local posts created via Client-to-Server (C2S) outbox.
 */
class Remote_Posts {
	/**
	 * The post type for the posts.
	 *
	 * @var string
	 */
	const POST_TYPE = 'ap_post';

	/**
	 * Maximum number of remote post items to keep.
	 *
	 * @var int
	 */
	const MAX_ITEMS = 5000;

	/**
	 * Maximum number of hashtags stored for one post.
	 *
	 * @var int
	 */
	const MAX_HASHTAGS = 30;

	/**
	 * Maximum length of a hashtag that is stored, in characters.
	 *
	 * @var int
	 */
	const MAX_HASHTAG_LENGTH = 100;

	/**
	 * Number of items to process per batch during purge.
	 *
	 * @var int
	 */
	const PURGE_BATCH_SIZE = 100;

	/**
	 * Maximum seconds a purge run may take before yielding.
	 *
	 * @var int
	 */
	const PURGE_TIMEOUT = 30;

	/**
	 * Add an object to the collection.
	 *
	 * @param array     $activity   The activity object data.
	 * @param int|int[] $recipients The id(s) of the local blog-user(s).
	 *
	 * @return \WP_Post|\WP_Error The object post or WP_Error on failure.
	 */
	public static function add( $activity, $recipients ) {
		$recipients      = (array) $recipients;
		$activity_object = $activity['object'] ?? null;

		$valid = self::check_object_id( $activity_object );
		if ( \is_wp_error( $valid ) ) {
			return $valid;
		}

		$existing = self::get_by_guid( $activity_object['id'] );
		// If post exists, call update instead.
		if ( ! \is_wp_error( $existing ) ) {
			return self::update( $activity, $recipients );
		}

		// An actor may only create posts attributed to itself; only the actor is signature-bound, not attributedTo.
		if ( ! is_same_actor( $activity['actor'] ?? '', $activity_object['attributedTo'] ?? '' ) ) {
			return new \WP_Error(
				'activitypub_create_unauthorized',
				\__( 'The Create actor does not match the object attributedTo.', 'activitypub' ),
				array( 'status' => 403 )
			);
		}

		/*
		 * A post is cached under its own id (guid), so that id must live on the same host
		 * as its author. Otherwise a signed Create could cache a post under a different
		 * host's object id, mis-recording its origin and taking over that id, so the
		 * genuine post can no longer overwrite the cached copy (the update owner-check
		 * would then reject the real author).
		 */
		if ( ! is_same_host( $activity_object['id'] ?? '', $activity['actor'] ?? '' ) ) {
			return new \WP_Error(
				'activitypub_create_host_mismatch',
				\__( 'The object id must be on the same host as the actor.', 'activitypub' ),
				array( 'status' => 403 )
			);
		}

		// Post doesn't exist, create new post.
		$actor = Remote_Actors::fetch_by_uri( object_to_id( $activity_object['attributedTo'] ) );

		if ( \is_wp_error( $actor ) ) {
			return $actor;
		}

		$post_array = self::activity_to_post( $activity_object );
		$post_id    = \wp_insert_post( $post_array, true );

		if ( \is_wp_error( $post_id ) ) {
			return $post_id;
		}

		\add_post_meta( $post_id, '_activitypub_remote_actor_id', $actor->ID );

		// Add recipients as separate meta entries after post is created.
		foreach ( $recipients as $user_id ) {
			self::add_recipient( $post_id, $user_id );
		}

		self::add_taxonomies( $post_id, $activity_object );

		return \get_post( $post_id );
	}

	/**
	 * Get an object from the collection.
	 *
	 * @param int $id The object ID.
	 *
	 * @return \WP_Post|null The post object or null on failure.
	 */
	public static function get( $id ) {
		return \get_post( $id );
	}

	/**
	 * Get an object by its GUID.
	 *
	 * @param string $guid The object GUID.
	 *
	 * @return \WP_Post|\WP_Error The object post or WP_Error on failure.
	 */
	public static function get_by_guid( $guid ) {
		global $wpdb;
		list( $inserted, $updated, $raw, $updated_in_admin ) = get_stored_id_forms( $guid );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM $wpdb->posts WHERE CAST(guid AS BINARY) IN (%s, %s, %s, %s) AND post_type=%s ORDER BY ID ASC",
				$inserted,
				$updated,
				$raw,
				$updated_in_admin,
				self::POST_TYPE
			)
		);

		if ( ! $post_id ) {
			return new \WP_Error(
				'activitypub_post_not_found',
				\__( 'Post not found', 'activitypub' ),
				array( 'status' => 404 )
			);
		}

		return \get_post( $post_id );
	}

	/**
	 * Update an object in the collection.
	 *
	 * @param array     $activity   The activity object data.
	 * @param int|int[] $recipients The id(s) of the local blog-user(s).
	 *
	 * @return \WP_Post|\WP_Error The updated object post or WP_Error on failure.
	 */
	public static function update( $activity, $recipients ) {
		$recipients = (array) $recipients;

		$valid = self::check_object_id( $activity['object'] ?? null );
		if ( \is_wp_error( $valid ) ) {
			return $valid;
		}

		$post = self::get_by_guid( $activity['object']['id'] );
		if ( \is_wp_error( $post ) ) {
			return $post;
		}

		/*
		 * Only the post's author may update it. Compare the actor against the remote actor
		 * stored when the post was first cached (its guid is the actor URI), so a remote
		 * server cannot overwrite another host's cached post by sending an Update whose
		 * object.id points at a post it does not own. The actor must be used here, not the
		 * payload's attributedTo, because only the actor is bound to the HTTP signature.
		 * An activity without an actor owns nothing, like in add().
		 */
		if ( ! self::actor_can_update( $activity['actor'] ?? '', (int) \get_post_meta( $post->ID, '_activitypub_remote_actor_id', true ) ) ) {
			return new \WP_Error(
				'activitypub_update_forbidden',
				\__( 'Update failed: the actor does not own this post.', 'activitypub' ),
				array( 'status' => 403 )
			);
		}

		$post_array       = self::activity_to_post( $activity['object'] );
		$post_array['ID'] = $post->ID;
		$post_id          = \wp_update_post( $post_array, true );

		if ( \is_wp_error( $post_id ) ) {
			return $post_id;
		}

		// Add new recipients using add_recipient (handles deduplication).
		foreach ( $recipients as $user_id ) {
			self::add_recipient( $post_id, $user_id );
		}

		self::add_taxonomies( $post_id, $activity['object'] );

		return \get_post( $post_id );
	}

	/**
	 * Whether an actor may update a stored post of the given owner.
	 *
	 * Some Group implementations (like Mobilizon) let a member send the Update
	 * for an object of the Group. Like Mastodon, a member is trusted for a Group
	 * on its own host. This only covers posts that are already stored, new posts
	 * of a Group still come in through the Announce of the Group.
	 *
	 * @since unreleased
	 *
	 * @param array|string $actor    The activity actor.
	 * @param int          $owner_id The ID of the remote actor post of the stored owner.
	 *
	 * @return bool True if the actor may update the post.
	 */
	private static function actor_can_update( $actor, $owner_id ) {
		if ( Remote_Actors::has_uri( $owner_id, $actor ) ) {
			return true;
		}

		if ( ! $owner_id || ! is_same_host( $actor, \get_post_field( 'guid', $owner_id, 'raw' ) ) ) {
			return false;
		}

		$group = Remote_Actors::get_actor( $owner_id );

		return ! \is_wp_error( $group ) && 'Group' === $group->get_type();
	}

	/**
	 * Delete an object from the collection.
	 *
	 * @param int $id The object ID.
	 *
	 * @return \WP_Post|false|null Post data on success, false or null on failure.
	 */
	public static function delete( $id ) {
		return \wp_delete_post( $id, true );
	}

	/**
	 * Delete an object from the collection by its GUID.
	 *
	 * @param string $guid The object GUID.
	 *
	 * @return \WP_Post|\WP_Error|false|null Post data on success, false or null on failure, or WP_Error if no post to delete.
	 */
	public static function delete_by_guid( $guid ) {
		$post = self::get_by_guid( $guid );
		if ( \is_wp_error( $post ) ) {
			return $post;
		}

		return self::delete( $post->ID );
	}

	/**
	 * Extract hashtag names from ActivityPub tag array.
	 *
	 * @param array $tags Array of ActivityPub tags.
	 *
	 * @return array Array of normalized hashtag names (without # prefix, trimmed, sanitized).
	 */
	public static function extract_hashtags( $tags ) {
		$hashtags = array();

		if ( empty( $tags ) || ! \is_array( $tags ) ) {
			return $hashtags;
		}

		foreach ( $tags as $tag ) {
			if ( isset( $tag['type'] ) && 'Hashtag' === $tag['type'] ) {
				// Strip # prefix, trim whitespace, and sanitize.
				$normalized = \trim( \ltrim( string_or_empty( $tag['name'] ?? null ), '#' ) );
				$normalized = \wp_strip_all_tags( $normalized );

				if ( ! empty( $normalized ) ) {
					$hashtags[] = $normalized;
				}
			}
		}

		return $hashtags;
	}

	/**
	 * Get the hashtags a post stores.
	 *
	 * The first MAX_HASHTAGS unique names, without the ones longer than MAX_HASHTAG_LENGTH.
	 *
	 * @param array $tags Array of ActivityPub tags.
	 *
	 * @return string[] The hashtag names.
	 */
	private static function get_stored_hashtags( $tags ) {
		$hashtags = \array_filter(
			self::extract_hashtags( $tags ),
			static function ( $tag ) {
				return \mb_strlen( $tag ) <= self::MAX_HASHTAG_LENGTH;
			}
		);

		return \array_slice( \array_unique( $hashtags ), 0, self::MAX_HASHTAGS );
	}

	/**
	 * Remove hashtags from content.
	 *
	 * Removes the hashtags the post stores from the run of hashtags at the end of the content,
	 * so a hashtag only leaves the content when it is kept as a term.
	 * Handles both plain text and HTML content, including hashtags within anchor tags.
	 *
	 * @param string $content The content to process.
	 * @param array  $tags    Array of tag objects from activity (with 'type' and 'name' keys).
	 *
	 * @return string The content with trailing hashtags removed.
	 */
	public static function remove_hashtags( $content, $tags ) {
		if ( empty( $content ) || empty( $tags ) || ! \is_array( $tags ) ) {
			return $content;
		}

		// The hashtags the post stores.
		$normalized_tags = self::get_stored_hashtags( $tags );

		if ( empty( $normalized_tags ) ) {
			return $content;
		}

		/*
		 * One hashtag, plain or in an anchor tag. The pattern does not grow with the number of tags,
		 * and a name holds no quote or angle bracket, so a hashtag never reaches into a tag.
		 */
		$hashtag = '\s+(?:<a[^>]*>\s*)?#([^\s<>"\']+)(?:\s*<\/a>)?';
		$known   = \array_flip( \array_map( 'strtolower', $normalized_tags ) );

		/*
		 * Pattern explanation:
		 * Match the run of hashtags at the end of content, before closing HTML tags or the end of
		 * the string. A run that is not at the end is skipped as a whole, so it is only read once.
		 */
		$stripped = \preg_replace_callback(
			'/(?:' . $hashtag . ')++(*SKIP)(?=\s*(?:<\/[^>]+>)*\s*$)/i',
			static function ( $run ) use ( $hashtag, $known ) {
				// Remove the hashtags the post stores and keep the others.
				return \preg_replace_callback(
					'/' . $hashtag . '/i',
					static function ( $item ) use ( $known ) {
						return isset( $known[ \strtolower( $item[1] ) ] ) ? '' : $item[0];
					},
					$run[0]
				);
			},
			$content
		);

		// A failed match keeps the content as it is.
		$content = $stripped ?? $content;

		// Clean up any extra whitespace at end of paragraphs.
		$content = \preg_replace( '/<p>\s*<\/p>/', '', $content );
		$content = \preg_replace( '/\s+<\/p>/', '</p>', $content );
		$content = \preg_replace( '/\s+<\/strong>/', '</strong>', $content );

		return \trim( $content );
	}

	/**
	 * Check the id a post is stored under.
	 *
	 * A post is stored under its id, and other servers decide the types in their documents.
	 *
	 * @param array|null $activity_object The object of the activity.
	 *
	 * @return true|\WP_Error True when the id is a string, otherwise an error.
	 */
	private static function check_object_id( $activity_object ) {
		if ( \is_string( $activity_object['id'] ?? null ) ) {
			return true;
		}

		return new \WP_Error(
			'activitypub_invalid_object_id',
			\__( 'The object id must be a string.', 'activitypub' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Convert an activity to a post array.
	 *
	 * @param array $activity The activity array.
	 *
	 * @return array|\WP_Error The post array or WP_Error on failure.
	 */
	private static function activity_to_post( $activity ) {
		if ( ! \is_array( $activity ) ) {
			return new \WP_Error( 'invalid_activity', \__( 'Invalid activity format', 'activitypub' ) );
		}

		$published = date_to_timestamp( $activity['published'] ?? null );
		// A post is never dated in the future, so it is stored as published, not scheduled.
		$gm_date = \gmdate( 'Y-m-d H:i:s', $published ? \min( $published, \time() ) : \time() );

		// Sanitize content and remove hashtags.
		$content = isset( $activity['content'] ) ? Sanitize::content( $activity['content'] ) : '';
		$content = self::remove_hashtags( $content, $activity['tag'] ?? array() );
		$content = Emoji::wrap_in_content( $content, $activity );

		// Process remote media: wrap inline images and append attachments.
		$attachments = self::extract_attachments( $activity );
		$content     = process_remote_media( $content, $attachments );

		/*
		 * Slashed on the way out: wp_insert_post() and wp_update_post() both unslash what
		 * they are given, so an unslashed remote title like `C:\Users\foo` would be stored
		 * as `C:Usersfoo`. Remote_Actors::prepare_custom_post_type() slashes for the same
		 * reason.
		 */
		return array(
			'post_title'    => \wp_slash( \wp_strip_all_tags( string_or_empty( $activity['name'] ?? null ) ) ),
			'post_content'  => \wp_slash( $content ),
			'post_excerpt'  => \wp_slash( \is_string( $activity['summary'] ?? null ) ? \wp_strip_all_tags( $activity['summary'] ) : \wp_trim_words( $content, 55 ) ),
			'post_status'   => 'publish',
			'post_type'     => self::POST_TYPE,
			'post_date_gmt' => $gm_date,
			'post_date'     => \get_date_from_gmt( $gm_date ),
			'guid'          => isset( $activity['id'] ) ? \esc_url_raw( $activity['id'] ) : '',
			'post_name'     => isset( $activity['id'] ) ? get_id_hash( $activity['id'] ) : '',
		);
	}

	/**
	 * Add taxonomies to the object post.
	 *
	 * @param int   $post_id         The post ID.
	 * @param array $activity_object The activity object data.
	 *
	 * @return void
	 */
	private static function add_taxonomies( $post_id, $activity_object ) {
		// Save Object Type as Taxonomy item.
		\wp_set_post_terms( $post_id, array( string_or_empty( $activity_object['type'] ?? null ) ), 'ap_object_type' );

		// Save the Hashtags as Taxonomy items.
		$tags = self::get_stored_hashtags( $activity_object['tag'] ?? array() );

		\wp_set_post_terms( $post_id, $tags, 'ap_tag' );
	}

	/**
	 * Extract media attachments from an activity object.
	 *
	 * Extracts attachments with URL, alt text, and media type for appending to content.
	 * Inspects at most 20 candidates, or the requested limit if higher, including unusable items.
	 *
	 * @param array  $activity_object The activity object data.
	 * @param int    $limit           Maximum number of attachments. Default 20.
	 * @param string $attachment_type Optional media type to include, such as 'image'.
	 *
	 * @return array<int, array{url: string, alt: string, type: string}> Array of attachments with 'url', 'alt', and 'type' keys.
	 */
	public static function extract_attachments( $activity_object, $limit = 20, $attachment_type = '' ) {
		$limit = (int) $limit;
		if ( $limit <= 0 ) {
			return array();
		}

		$items = $activity_object['attachment'] ?? array();

		/*
		 * Some senders only carry the representative picture in `image`. Read it as an attachment
		 * so it still reaches the post, the way `Embed::render()` already falls back for previews.
		 */
		if ( empty( $items ) && ! empty( $activity_object['image'] ) ) {
			$items = $activity_object['image'];
		}

		if ( \is_string( $items ) ) {
			$items = array( 'url' => $items );
		}
		if ( \is_object( $items ) ) {
			$items = \get_object_vars( $items );
		}
		if ( \is_array( $items ) && ! \array_is_list( $items ) ) {
			$items = array( $items );
		}

		if ( empty( $items ) || ! \is_array( $items ) ) {
			return array();
		}

		$attachments = array();
		foreach ( \array_slice( $items, 0, \max( 20, $limit ) ) as $attachment ) {
			if ( \is_object( $attachment ) ) {
				$attachment = \get_object_vars( $attachment );
			}

			// A list of bare URL strings.
			if ( \is_string( $attachment ) ) {
				$attachment = array( 'url' => $attachment );
			}

			// `url` may be a `Link` object or a list of them.
			$url = object_to_uri( $attachment['url'] ?? null );

			if ( empty( $url ) || ! \is_string( $url ) ) {
				continue;
			}
			$mime_type = \strtolower( string_or_empty( $attachment['mediaType'] ?? null ) );

			if ( '' === $mime_type ) {
				// Without a media type, only the object type can mark audio or video.
				$type = \strtolower( string_or_empty( $attachment['type'] ?? null ) );
				$type = \in_array( $type, array( 'audio', 'video' ), true ) ? $type : 'image';
			} elseif ( \str_starts_with( $mime_type, 'video/' ) ) {
				$type = 'video';
			} elseif ( \str_starts_with( $mime_type, 'audio/' ) ) {
				$type = 'audio';
			} elseif ( \str_starts_with( $mime_type, 'image/' ) ) {
				$type = 'image';
			} else {
				$type = 'document';
			}

			if ( $attachment_type && $attachment_type !== $type ) {
				continue;
			}

			// Only absolute HTTP(S) URLs; the media cache checks the host before downloading.
			if (
				! \wp_parse_url( $url, PHP_URL_HOST ) ||
				! \in_array( \strtolower( \wp_parse_url( $url, PHP_URL_SCHEME ) ?? '' ), array( 'http', 'https' ), true ) ||
				! \esc_url_raw( $url, array( 'http', 'https' ) )
			) {
				continue;
			}

			$attachments[] = array(
				'url'  => $url,
				// Descriptions are plain text; HTML attribute escaping happens when building the image.
				'alt'  => \wp_check_invalid_utf8( string_or_empty( $attachment['name'] ?? null ) ),
				'type' => $type,
			);
			if ( \count( $attachments ) >= $limit ) {
				break;
			}
		}

		return $attachments;
	}

	/**
	 * Get posts by remote actor.
	 *
	 * @param string $actor The remote actor URI.
	 *
	 * @return array Array of WP_Post objects.
	 */
	public static function get_by_remote_actor( $actor ) {
		$remote_actor = Remote_Actors::fetch_by_uri( $actor );

		if ( \is_wp_error( $remote_actor ) ) {
			return array();
		}

		return self::get_by_remote_actor_id( $remote_actor->ID );
	}

	/**
	 * Get posts by remote actor ID.
	 *
	 * @param int $actor_id The remote actor post ID.
	 *
	 * @return array Array of WP_Post objects.
	 */
	public static function get_by_remote_actor_id( $actor_id ) {
		$query = new \WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'posts_per_page' => -1,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_key'       => '_activitypub_remote_actor_id',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_value'     => $actor_id,
			)
		);

		return $query->posts;
	}

	/**
	 * Get all recipients for a post.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return int[] Array of user IDs who are recipients.
	 */
	public static function get_recipients( $post_id ) {
		// Get all meta values with key '_activitypub_user_id' (single => false).
		$recipients = \get_post_meta( $post_id, '_activitypub_user_id', false );
		$recipients = \array_map( 'intval', $recipients );

		return $recipients;
	}

	/**
	 * Check if a user is a recipient of a post.
	 *
	 * @param int $post_id The post ID.
	 * @param int $user_id The user ID to check.
	 *
	 * @return bool True if user is a recipient, false otherwise.
	 */
	public static function has_recipient( $post_id, $user_id ) {
		$recipients = self::get_recipients( $post_id );

		return \in_array( (int) $user_id, $recipients, true );
	}

	/**
	 * Add a recipient to an existing post.
	 *
	 * @param int $post_id The post ID.
	 * @param int $user_id The user ID to add.
	 *
	 * @return bool True on success, false on failure.
	 */
	public static function add_recipient( $post_id, $user_id ) {
		$user_id = (int) $user_id;
		// Allow 0 for blog user, but reject negative values.
		if ( $user_id < 0 ) {
			return false;
		}

		// Check if already a recipient.
		if ( self::has_recipient( $post_id, $user_id ) ) {
			return true;
		}

		// Add new recipient as separate meta entry.
		return (bool) \add_post_meta( $post_id, '_activitypub_user_id', $user_id, false );
	}

	/**
	 * Add multiple recipients to an existing post.
	 *
	 * @param int   $post_id  The post ID.
	 * @param int[] $user_ids The user ID or array of user IDs to add.
	 *
	 * @return void
	 */
	public static function add_recipients( $post_id, $user_ids ) {
		foreach ( $user_ids as $user_id ) {
			self::add_recipient( $post_id, $user_id );
		}
	}

	/**
	 * Remove a recipient from a post.
	 *
	 * @param int $post_id The post ID.
	 * @param int $user_id The user ID to remove.
	 *
	 * @return bool True on success, false on failure.
	 */
	public static function remove_recipient( $post_id, $user_id ) {
		$user_id = (int) $user_id;

		// Allow 0 for blog user, but reject negative values.
		if ( $user_id < 0 ) {
			return false;
		}

		// Delete the specific meta entry with this value.
		return \delete_post_meta( $post_id, '_activitypub_user_id', $user_id );
	}

	/**
	 * Delete all posts.
	 *
	 * Used during plugin uninstall to clean up all remote posts.
	 *
	 * @return int The number of posts deleted.
	 */
	public static function delete_all() {
		$post_ids = \get_posts(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => array( 'any', 'trash', 'auto-draft' ),
				'fields'      => 'ids',
				'numberposts' => -1,
			)
		);

		foreach ( $post_ids as $post_id ) {
			\wp_delete_post( $post_id, true );
		}

		return \count( $post_ids );
	}

	/**
	 * Purge old remote posts.
	 *
	 * Deletes remote posts older than the specified number of days,
	 * but preserves posts that have comments from local users
	 * as these indicate meaningful local interactions.
	 *
	 * @param int $days Number of days to keep items. Items older than this will be deleted.
	 *
	 * @return int The number of items deleted.
	 */
	public static function purge( $days ) {
		if ( $days <= 0 ) {
			return 0;
		}

		$counts = \wp_count_posts( self::POST_TYPE );
		$total  = 0;
		foreach ( $counts as $count ) {
			$total += (int) $count;
		}

		if ( $total <= 200 ) {
			return 0;
		}

		global $wpdb;

		$deleted    = 0;
		$cutoff     = \gmdate( 'Y-m-d', \time() - ( $days * DAY_IN_SECONDS ) );
		$start_time = \time();
		$exclude    = array();

		// If total exceeds the hard cap, drop the date filter to purge oldest items first.
		$overflow   = $total > self::MAX_ITEMS;
		$date_query = array(
			array(
				'before' => $cutoff,
			),
		);

		$query_args = array(
			'post_type'   => self::POST_TYPE,
			'post_status' => 'any',
			'fields'      => 'ids',
			'numberposts' => self::PURGE_BATCH_SIZE,
			'orderby'     => 'date',
			'order'       => 'ASC',
		);

		if ( ! $overflow ) {
			$query_args['date_query'] = $date_query;
		}

		do {
			$query_args['exclude'] = $exclude;
			$post_ids              = \get_posts( $query_args );

			if ( empty( $post_ids ) ) {
				break;
			}

			// Batch-fetch post IDs that have local user comments (single query per batch).
			$placeholders = \implode( ',', \array_fill( 0, \count( $post_ids ), '%d' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$commented_post_ids = $wpdb->get_col(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
				$wpdb->prepare( "SELECT DISTINCT comment_post_ID FROM $wpdb->comments WHERE comment_post_ID IN ($placeholders) AND user_id > 0", $post_ids )
			);
			$commented_post_ids = \array_flip( $commented_post_ids );

			foreach ( $post_ids as $post_id ) {
				/**
				 * Filter whether to preserve a specific ap_post from being purged.
				 *
				 * @param bool $preserve Whether to preserve this post. Default false.
				 * @param int  $post_id  The ap_post ID being considered for deletion.
				 *
				 * @return bool Whether to preserve this post from deletion.
				 */
				if ( \apply_filters( 'activitypub_preserve_ap_post', false, $post_id ) ) {
					$exclude[] = $post_id;
					continue;
				}

				// Preserve posts with comments from local users.
				if ( isset( $commented_post_ids[ $post_id ] ) ) {
					$exclude[] = $post_id;
					continue;
				}

				\wp_delete_post( $post_id, true );
				++$deleted;
			}

			// Once we're back under the cap, re-apply the date filter.
			if ( $overflow && ( $total - $deleted ) <= self::MAX_ITEMS ) {
				$overflow                 = false;
				$query_args['date_query'] = $date_query;
			}
		} while ( ! empty( $post_ids ) && ( \time() - $start_time ) < self::PURGE_TIMEOUT );

		return $deleted;
	}
}
