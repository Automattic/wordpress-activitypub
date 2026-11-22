<?php
/**
 * Enable Mastodon Apps integration class file.
 *
 * @package Activitypub
 */

namespace Activitypub\Integration;

use Activitypub\Activity\Actor;
use Activitypub\Collection\Actors;
use Activitypub\Collection\Extra_Fields;
use Activitypub\Collection\Followers;
use Activitypub\Collection\Inbox;
use Activitypub\Collection\Remote_Actors;
use Activitypub\Collection\Remote_Posts;
use Activitypub\Http;
use Activitypub\Proxy;
use Activitypub\Sanitize;
use Activitypub\Transformer\Factory;
use Activitypub\Webfinger as Webfinger_Util;
use Enable_Mastodon_Apps\Comment_CPT;
use Enable_Mastodon_Apps\Entity\Account;
use Enable_Mastodon_Apps\Entity\Media_Attachment;
use Enable_Mastodon_Apps\Entity\Notification;
use Enable_Mastodon_Apps\Entity\Status;
use WP_Tax_Query;

use function Activitypub\date_to_timestamp;
use function Activitypub\get_remote_metadata_by_actor;
use function Activitypub\is_user_type_disabled;
use function Activitypub\object_to_id;
use function Activitypub\unescape_guid;
use function Activitypub\user_can_act_as_blog;
use function Activitypub\user_can_activitypub;

/**
 * Class Enable_Mastodon_Apps.
 *
 * This class is used to enable Mastodon Apps to work with ActivityPub.
 *
 * @see https://github.com/akirk/enable-mastodon-apps
 */
class Enable_Mastodon_Apps {
	/**
	 * Default limit for notifications.
	 *
	 * @var int
	 */
	const DEFAULT_NOTIFICATION_LIMIT = 15;

	/**
	 * Initialize the class, registering WordPress hooks.
	 *
	 * @return void
	 */
	public static function init() {
		\add_filter( 'mastodon_api_valid_user', array( self::class, 'is_ap_actor' ), 10, 2 );
		\add_filter( 'mastodon_api_account_followers', array( self::class, 'api_account_followers' ), 10, 2 );
		\add_filter( 'mastodon_api_account', array( self::class, 'api_account_external' ), 15, 2 );
		\add_filter( 'mastodon_api_account', array( self::class, 'api_account_internal' ), 9, 2 );
		\add_filter( 'mastodon_api_account', array( self::class, 'api_account_comment' ), 8, 4 );
		\add_filter( 'mastodon_api_status', array( self::class, 'api_status' ), 9, 2 );
		\add_filter( 'mastodon_api_search', array( self::class, 'api_search' ), 40, 2 );
		\add_filter( 'mastodon_api_search', array( self::class, 'api_search_by_url' ), 40, 2 );
		\add_filter( 'mastodon_api_get_posts_query_args', array( self::class, 'api_get_posts_query_args' ) );
		\add_filter( 'mastodon_api_statuses', array( self::class, 'api_statuses_external' ), 10, 2 );
		\add_filter( 'mastodon_api_status_by_url', array( self::class, 'api_status_by_url' ), 10, 2 );
		\add_filter( 'mastodon_api_status_context', array( self::class, 'api_get_replies' ), 10, 3 );
		\add_filter( 'mastodon_api_update_credentials', array( self::class, 'api_update_credentials' ), 10, 2 );
		\add_filter( 'mastodon_api_notifications_get', array( self::class, 'api_notifications_get' ), 10, 5 );
		\add_filter( 'mastodon_api_notifications_get', array( self::class, 'filter_reader_comment_notifications' ), 90 );
		\add_filter( 'mastodon_api_tag_timeline', array( self::class, 'api_tag_timeline_tags_pub' ), 20, 2 );
		\add_filter( 'mastodon_api_timelines_args', array( self::class, 'api_home_timeline_args' ), 20, 2 );
		\add_filter( 'mastodon_api_timeline_post_identity', array( self::class, 'reader_timeline_post_identity' ), 10, 2 );
		\add_filter( 'mastodon_api_timeline_post_priority', array( self::class, 'reader_timeline_post_priority' ), 10, 2 );
		\add_filter( 'posts_where', array( self::class, 'filter_reader_timeline_where' ), 20, 2 );
		\add_filter( 'mastodon_api_status', array( self::class, 'api_reader_status' ), 99, 2 );
		\add_filter( 'activitypub_locale', array( self::class, 'get_post_locale' ), 9, 2 );
	}

	/**
	 * Add cached reader posts to the home timeline, sharing it with other caches.
	 *
	 * @since unreleased
	 *
	 * @param array            $args    Timeline query arguments.
	 * @param \WP_REST_Request $request The timeline request.
	 * @return array The query arguments.
	 */
	public static function api_home_timeline_args( $args, $request ) {
		if ( '/enable-mastodon-apps/api/v1/timelines/home' !== $request->get_route()
			|| ( \class_exists( '\\Friends\\Friends' ) && ! \apply_filters( 'mastodon_api_timeline_supports_deduplication', false ) )
			|| ! \get_option( 'activitypub_reader_ui', false )
			|| ! \is_user_logged_in() || empty( $args ) ) {
			return $args;
		}

		$actor_id = self::get_reader_actor_id();
		if ( null === $actor_id ) {
			return $args;
		}

		$args['post_type']                = \array_unique( \array_merge( (array) $args['post_type'], array( Remote_Posts::POST_TYPE ) ) );
		$args['activitypub_reader_actor'] = $actor_id;
		$args['mastodon_api_deduplicate'] = array( Remote_Posts::POST_TYPE );
		// WordPress taxonomy filters describe local posts, not cached reader posts.
		if ( ! empty( $args['tax_query'] ) ) {
			$args['activitypub_reader_local_tax_query'] = $args['tax_query'];
			unset( $args['tax_query'] );
		}
		// The pagination cursors are WordPress post IDs, including for cached posts.
		$args['orderby'] = 'ID';
		return $args;
	}

	/**
	 * Identify reader objects without rendering a status or fetching remote actors.
	 *
	 * @since unreleased
	 *
	 * @param string|false|null $identity Cached object identity.
	 * @param \WP_Post          $post     Cached post.
	 * @return string|false|null Cached object identity.
	 */
	public static function reader_timeline_post_identity( $identity, $post ) {
		return Remote_Posts::POST_TYPE === $post->post_type ? $post->guid : $identity;
	}

	/**
	 * Prefer an existing integration's representation of a shared cached object.
	 *
	 * @since unreleased
	 *
	 * @param int      $priority Representation priority.
	 * @param \WP_Post $post     Cached post.
	 * @return int Representation priority.
	 */
	public static function reader_timeline_post_priority( $priority, $post ) {
		return Remote_Posts::POST_TYPE === $post->post_type ? -10 : $priority;
	}

	/**
	 * Scope remote posts without restricting the timeline's existing local posts.
	 *
	 * @since unreleased
	 *
	 * @param string    $where The SQL WHERE clause.
	 * @param \WP_Query $query The query.
	 * @return string The scoped WHERE clause.
	 */
	public static function filter_reader_timeline_where( $where, $query ) {
		$actor_id = $query->get( 'activitypub_reader_actor', null );
		if ( null === $actor_id ) {
			return $where;
		}
		global $wpdb;
		$where .= $wpdb->prepare(
			" AND ({$wpdb->posts}.post_type <> %s OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} ap_reader WHERE ap_reader.post_id = {$wpdb->posts}.ID AND ap_reader.meta_key = %s AND ap_reader.meta_value = %s))",
			Remote_Posts::POST_TYPE,
			'_activitypub_user_id',
			(string) $actor_id
		);

		$local_tax_query = $query->get( 'activitypub_reader_local_tax_query' );
		if ( $local_tax_query ) {
			$tax_query = new WP_Tax_Query( $local_tax_query );
			$sql       = $tax_query->get_sql( $wpdb->posts, 'ID' );
			// The subquery preserves local filters without requiring remote posts to
			// have WordPress post formats or categories. IN also avoids duplicates.
			$where .= $wpdb->prepare( " AND ({$wpdb->posts}.post_type = %s OR {$wpdb->posts}.ID IN (SELECT {$wpdb->posts}.ID FROM {$wpdb->posts} ", Remote_Posts::POST_TYPE )
				. $sql['join'] . ' WHERE 1=1 ' . $sql['where'] . '))';
		}
		return $where;
	}

	/**
	 * Get the reader actor, requiring permission before using the shared blog feed.
	 *
	 * @since unreleased
	 *
	 * @return int|null The actor ID, or null when reader access is unavailable.
	 */
	private static function get_reader_actor_id() {
		if ( ! \is_user_logged_in() ) {
			return null;
		}
		if ( user_can_activitypub( \get_current_user_id() ) ) {
			return \get_current_user_id();
		}
		if ( user_can_act_as_blog() ) {
			return Actors::BLOG_USER_ID;
		}
		return null;
	}

	/**
	 * Represent a cached reader post using its remote author and canonical URL.
	 *
	 * Also applies to individual status requests so cached feed data cannot be read
	 * by guessing another user's post ID. ActivityPub owns the sanitized content.
	 *
	 * @since unreleased
	 *
	 * @param Status|null $status  The status from earlier handlers.
	 * @param int         $post_id The post ID.
	 * @return Status|null The reader status, or the original local status.
	 */
	public static function api_reader_status( $status, $post_id ) {
		$post = \get_post( $post_id );
		if ( ! $post || Remote_Posts::POST_TYPE !== $post->post_type ) {
			return $status;
		}
		$actor_id   = self::get_reader_actor_id();
		$recipients = Remote_Posts::get_recipients( $post_id );
		if ( null === $actor_id || ! \in_array( $actor_id, $recipients, true ) ) {
			return null;
		}
		$remote_actor = \get_post_meta( $post_id, '_activitypub_remote_actor_id', true );
		if ( ! $remote_actor ) {
			return null;
		}
		$account = self::api_account_external( null, $remote_actor );
		if ( ! $account instanceof Account ) {
			return null;
		}
		$date = $post->post_date_gmt;
		if ( ! $date || '0000-00-00 00:00:00' === $date ) {
			$date = \get_gmt_from_date( $post->post_date );
		}
		$media       = self::reader_media( $post->post_content, (array) \get_post_meta( $post_id, '_activitypub_attachments', true ) );
		$attachments = array();
		foreach ( $media['attachments'] as $attachment ) {
			$attachment['mediaType'] = $attachment['type'] . '/octet-stream';
			$attachment['name']      = $attachment['alt'] ?? '';
			$attachments[]           = $attachment;
		}
		$status = self::activity_to_status(
			array(
				'type'       => 'Note',
				'id'         => unescape_guid( $post->guid ),
				'url'        => unescape_guid( $post->guid ),
				'published'  => $date,
				'content'    => $media['content'],
				'attachment' => $attachments,
			),
			$account,
			$post_id
		);
		if ( ! $status ) {
			return null;
		}
		if ( $post->post_title ) {
			$status->content = '<strong>' . \esc_html( $post->post_title ) . '</strong>' . PHP_EOL . $status->content;
		}
		return $status;
	}

	/**
	 * Convert inline reader images and cached media into native attachments.
	 *
	 * Cached metadata takes precedence over HTML attributes. Conversion only reads
	 * the stored HTML and never downloads media while building a timeline.
	 *
	 * @since unreleased
	 *
	 * @param string $content     Cached reader HTML.
	 * @param array  $attachments Cached attachment metadata.
	 * @return array Reader content and normalized attachments.
	 */
	private static function reader_media( $content, $attachments ) {
		$media = array();
		foreach ( $attachments as $attachment ) {
			if ( \is_array( $attachment ) && ! empty( $attachment['url'] ) && \in_array( $attachment['type'] ?? '', array( 'image', 'audio', 'video' ), true ) ) {
				$media[ $attachment['url'] ] = $attachment;
			}
		}

		// Cached audio and video blocks are displayed by the client's media player.
		$html = '';
		foreach ( \parse_blocks( $content ) as $block ) {
			if ( \in_array( $block['blockName'], array( 'activitypub/audio', 'activitypub/video' ), true ) && isset( $media[ $block['attrs']['url'] ?? '' ] ) ) {
				continue;
			}
			$html .= \serialize_block( $block );
		}

		$content = '';
		foreach ( \wp_html_split( \wp_kses_post( $html ) ) as $fragment ) {
			$processor = new \WP_HTML_Tag_Processor( $fragment );
			if ( ! $processor->next_tag( 'IMG' ) ) {
				$content .= $fragment;
				continue;
			}
			$images = Remote_Posts::extract_attachments(
				array(
					'attachment' => array(
						'type'   => 'Image',
						'url'    => $processor->get_attribute( 'src' ),
						'name'   => $processor->get_attribute( 'alt' ),
						'width'  => $processor->get_attribute( 'width' ),
						'height' => $processor->get_attribute( 'height' ),
					),
				),
				1
			);
			if ( ! $images ) {
				$content .= $fragment;
				continue;
			}
			$image = $images[0];
			$url   = $image['url'];
			if ( ! isset( $media[ $url ] ) && \count( $media ) >= 20 ) {
				$content .= $fragment;
				continue;
			}
			$media[ $url ] = \array_merge( $image, $media[ $url ] ?? array() );
		}
		return array(
			'content'     => \trim( $content ),
			'attachments' => \array_values( $media ),
		);
	}

	/**
	 * Do not notify readers about unrelated interactions in remote conversations.
	 *
	 * EMA exposes mapped comments as notifications. Reactions require a locally owned
	 * target; comments on cached Reader posts require a direct reply or explicit mention.
	 *
	 * @since unreleased
	 *
	 * @param array $notifications The combined EMA notifications before pagination.
	 * @return array Relevant notifications.
	 */
	public static function filter_reader_comment_notifications( $notifications ) {
		if ( ! \class_exists( Comment_CPT::class ) ) {
			return $notifications;
		}
		$actor_id  = self::get_reader_actor_id();
		$actor     = null === $actor_id ? null : Actors::get_by_id( $actor_id );
		$actor_url = $actor && ! \is_wp_error( $actor ) ? \untrailingslashit( $actor->get_id() ) : '';
		foreach ( $notifications as $key => $notification ) {
			$data   = (array) $notification;
			$status = $data['status'] ?? null;
			if ( $status && \in_array( $data['type'] ?? '', array( 'reblog', 'favourite' ), true ) ) {
				$target = \get_post( $status->id );
				if ( $target && \get_current_user_id() !== (int) $target->post_author ) {
					// A reaction concerns the target's author, not everyone caching their post.
					unset( $notifications[ $key ] );
					continue;
				}
			}
			if ( 'mention' !== ( $data['type'] ?? '' ) || ! $status ) {
				continue;
			}
			$comment_id = Comment_CPT::post_id_to_comment_id( $status->id );
			$comment    = $comment_id ? \get_comment( $comment_id ) : null;
			if ( ! $comment || Remote_Posts::POST_TYPE !== \get_post_type( (int) $comment->comment_post_ID ) ) {
				continue;
			}
			$parent = $comment->comment_parent ? \get_comment( $comment->comment_parent ) : null;
			if ( $parent && \get_current_user_id() === (int) $parent->user_id && $parent->user_id ) {
				continue;
			}
			$mentioned = false;
			if ( $actor_url ) {
				// WordPress comment sanitization can remove the mention class and rel.
				$links = new \WP_HTML_Tag_Processor( $comment->comment_content );
				while ( $links->next_tag( 'a' ) ) {
					if ( \untrailingslashit( (string) $links->get_attribute( 'href' ) ) === $actor_url ) {
						$mentioned = true;
						break;
					}
				}
				$source_id = \get_comment_meta( $comment_id, 'source_id', true );
				$inbox     = $source_id ? Inbox::get_by_type_and_object( 'Create', $source_id ) : null;
				if ( $inbox instanceof \WP_Post ) {
					$activity = \json_decode( $inbox->post_content, true );
					foreach ( (array) ( $activity['object']['tag'] ?? array() ) as $tag ) {
						if ( \is_array( $tag ) && 'Mention' === ( $tag['type'] ?? '' ) && \untrailingslashit( $tag['href'] ?? '' ) === $actor_url ) {
							$mentioned = true;
							break;
						}
					}
				}
			}
			if ( ! $mentioned ) {
				unset( $notifications[ $key ] );
			}
		}
		return \array_values( $notifications );
	}

	/**
	 * Use the language a Mastodon app set for a post as the locale of the ActivityPub object.
	 *
	 * Enable Mastodon Apps stores the language an app submits with a status as post meta.
	 * Runs before the multilingual integrations, so a language those know takes precedence.
	 * A comment takes the language of the post it belongs to.
	 *
	 * @param string $lang The language code.
	 * @param mixed  $item The transformed object.
	 *
	 * @return string The language code.
	 */
	public static function get_post_locale( $lang, $item ) {
		if ( $item instanceof \WP_Comment ) {
			$item = \get_post( $item->comment_post_ID );
		}

		if ( ! $item instanceof \WP_Post ) {
			return $lang;
		}

		$app_lang = \get_post_meta( $item->ID, 'ema_language', true );

		return $app_lang ? $app_lang : $lang;
	}

	/**
	 * Map user to blog if user is disabled.
	 *
	 * @param int $user_id The user id.
	 *
	 * @return int The user id.
	 */
	public static function maybe_map_user_to_blog( $user_id ) {
		if (
			is_user_type_disabled( 'user' ) &&
			! is_user_type_disabled( 'blog' ) &&
			// Only a user of the site: for an unknown one, core checks the current user on a network.
			\get_userdata( $user_id ) &&
			// Check if the blog user is permissible for this user.
			\user_can( $user_id, 'activitypub' )
		) {
			return Actors::BLOG_USER_ID;
		}

		return $user_id;
	}

	/**
	 * Whether the current user owns an actor: may change its profile and see what it hides.
	 *
	 * In blog-only mode every user is mapped to the blog actor for display, but only users
	 * who may act as the blog own it.
	 *
	 * @param int $actor_id The actor's user ID, or the blog actor's ID.
	 *
	 * @return bool True if the current user owns the actor.
	 */
	private static function current_user_owns_actor( $actor_id ) {
		if ( Actors::BLOG_USER_ID === (int) $actor_id ) {
			return user_can_act_as_blog();
		}

		return \get_current_user_id() === (int) $actor_id;
	}

	/**
	 * Update profile data for Mastodon API.
	 *
	 * @param array $data    The data to act on.
	 * @param int   $user_id The user id.
	 * @return array         The possibly-filtered data (data that's saved gets unset from the array).
	 */
	public static function api_update_credentials( $data, $user_id ) {
		if ( empty( $user_id ) ) {
			return $data;
		}

		$user_id = self::maybe_map_user_to_blog( $user_id );
		if ( ! self::current_user_owns_actor( $user_id ) ) {
			return $data;
		}

		$user = Actors::get_by_id( $user_id );
		if ( ! $user || \is_wp_error( $user ) ) {
			return $data;
		}

		// User::update_icon and other update_* methods check data validity, so we don't need to do it here.
		if ( isset( $data['avatar'] ) && $user->update_icon( $data['avatar'] ) ) {
			// Unset the avatar so it doesn't get saved again by other plugins.
			// Ditto for all other fields below.
			unset( $data['avatar'] );
		}

		if ( isset( $data['header'] ) && $user->update_header( $data['header'] ) ) {
			unset( $data['header'] );
		}

		if ( isset( $data['display_name'] ) && $user->update_name( $data['display_name'] ) ) {
			unset( $data['display_name'] );
		}

		if ( isset( $data['note'] ) && $user->update_summary( $data['note'] ) ) {
			unset( $data['note'] );
		}

		if ( isset( $data['fields_attributes'] ) ) {
			self::set_extra_fields( $user_id, $data['fields_attributes'] );
			unset( $data['fields_attributes'] );
		}

		return $data;
	}

	/**
	 * Get extra fields for Mastodon API.
	 *
	 * @param int $user_id The user id to act on.
	 * @return array The extra fields.
	 */
	private static function get_extra_fields( $user_id ) {
		$ret    = array();
		$fields = Extra_Fields::get_actor_fields( $user_id );

		foreach ( $fields as $field ) {
			$ret[] = array(
				'name'  => $field->post_title,
				'value' => Extra_Fields::get_formatted_content( $field ),
			);
		}

		return $ret;
	}

	/**
	 * Set extra fields for Mastodon API.
	 *
	 * @param int   $user_id The user id to act on.
	 * @param array $fields The fields to set. It is assumed to be the entire set of desired fields.
	 *
	 * @return void
	 */
	private static function set_extra_fields( $user_id, $fields ) {
		// The Mastodon API submits a simple hash for every field.
		// We can reasonably assume a similar order for our operations below.
		$ids       = \wp_list_pluck( Extra_Fields::get_actor_fields( $user_id ), 'ID' );
		$is_blog   = Actors::BLOG_USER_ID === $user_id;
		$post_type = $is_blog ? Extra_Fields::BLOG_POST_TYPE : Extra_Fields::USER_POST_TYPE;

		foreach ( $fields as $i => $field ) {
			$post_id  = $ids[ $i ] ?? null;
			$has_post = $post_id && \get_post( $post_id );
			$args     = array(
				'post_title'   => $field['name'],
				'post_content' => Extra_Fields::make_paragraph_block( $field['value'] ),
			);

			if ( $has_post ) {
				$args['ID'] = $ids[ $i ];
				\wp_update_post( $args );
			} else {
				$args['post_type']   = $post_type;
				$args['post_status'] = 'publish';
				if ( ! $is_blog ) {
					$args['post_author'] = $user_id;
				}
				\wp_insert_post( $args );
			}
		}

		// Delete any remaining fields.
		if ( \count( $fields ) < \count( $ids ) ) {
			$to_delete = \array_slice( $ids, \count( $fields ) );
			foreach ( $to_delete as $id ) {
				\wp_delete_post( $id, true );
			}
		}
	}

	/**
	 * Validate ap_actor post IDs as valid Mastodon API users.
	 *
	 * @param bool       $is_valid Whether the user is valid.
	 * @param string|int $user_id  The user ID to check.
	 *
	 * @return bool True if the user ID is a valid ap_actor post.
	 */
	public static function is_ap_actor( $is_valid, $user_id ) {
		if ( $is_valid ) {
			return $is_valid;
		}

		if ( \is_numeric( $user_id ) && Remote_Actors::POST_TYPE === \get_post_type( (int) $user_id ) ) {
			return true;
		}

		return $is_valid;
	}

	/**
	 * Add followers to Mastodon API.
	 *
	 * @param array  $followers An array of followers.
	 * @param string $user_id   The user id.
	 *
	 * @return array The filtered followers
	 */
	public static function api_account_followers( $followers, $user_id ) {
		$user_id = self::maybe_map_user_to_blog( $user_id );

		// A hidden social graph is only shown to the owner of the actor.
		if ( ! Actors::show_social_graph( $user_id ) && ! self::current_user_owns_actor( $user_id ) ) {
			return $followers;
		}

		$activitypub_followers = Followers::get_many( $user_id, 40 );
		$mastodon_followers    = array();

		foreach ( $activitypub_followers as $follower ) {
			$actor = Remote_Actors::get_actor( $follower );
			if ( ! $actor || \is_wp_error( $actor ) ) {
				continue;
			}

			$account = self::actor_to_account( $actor, $follower->ID );

			$account->followers_count = 0;
			$account->following_count = 0;
			$account->statuses_count  = 0;
			$account->bot             = false;
			$account->locked          = false;
			$account->group           = false;
			$account->discoverable    = false;
			$account->noindex         = false;
			$account->fields          = array();
			$account->emojis          = array();

			$mastodon_followers[] = $account;
		}

		return \array_merge( $mastodon_followers, $followers );
	}

	/**
	 * Resolve a remote commenter's stored actor through EMA's account filter.
	 *
	 * The comment context avoids repeating URL and WebFinger lookups. Leave the
	 * remaining account filters to resolve comments without a usable stored actor.
	 *
	 * @since unreleased
	 *
	 * @param Account|null     $account The account from earlier filters.
	 * @param string|int       $user_id The requested account identifier.
	 * @param object|null      $request Optional EMA request.
	 * @param \WP_Comment|null $comment Original comment, when EMA provides context.
	 * @return Account|null The remote account or the unmodified input.
	 */
	public static function api_account_comment( $account, $user_id, $request = null, $comment = null ) {
		if ( $account || ! $comment instanceof \WP_Comment || $comment->user_id || $user_id !== $comment->comment_author_url ) {
			return $account;
		}
		$actor_id = (int) \get_comment_meta( $comment->comment_ID, '_activitypub_remote_actor_id', true );
		if ( ! $actor_id || Remote_Actors::POST_TYPE !== \get_post_type( $actor_id ) ) {
			return $account;
		}
		$actor = Remote_Actors::get_actor( $actor_id );
		if ( ! $actor || \is_wp_error( $actor ) ) {
			return $account;
		}
		return self::actor_to_account( $actor, $actor_id );
	}

	/**
	 * Resolve external accounts for Mastodon API
	 *
	 * @param Account|null $user_data The user data.
	 * @param string       $user_id   The user id.
	 *
	 * @return Account|null The filtered Account.
	 */
	public static function api_account_external( $user_data, $user_id ) {
		if ( ! $user_data && \is_numeric( $user_id ) && Remote_Actors::POST_TYPE === \get_post_type( (int) $user_id ) ) {
			$actor = Remote_Actors::get_actor( (int) $user_id );
			if ( $actor && ! \is_wp_error( $actor ) ) {
				return self::actor_to_account( $actor, (int) $user_id );
			}
		}

		if ( $user_data || ( \is_numeric( $user_id ) && $user_id ) ) {
			// Only augment.
			return $user_data;
		}

		$user = Actors::get_by_various( $user_id );

		if ( $user && ! \is_wp_error( $user ) ) {
			return $user_data;
		}

		$uri = Webfinger_Util::resolve( $user_id );

		if ( ! $uri || \is_wp_error( $uri ) ) {
			return $user_data;
		}

		$account = self::get_account_for_actor( $uri );
		if ( $account ) {
			return $account;
		}

		return $user_data;
	}

	/**
	 * Resolve internal accounts for Mastodon API
	 *
	 * @param Account|null $user_data The user data.
	 * @param string       $user_id   The user id.
	 *
	 * @return Account|null The filtered Account.
	 */
	public static function api_account_internal( $user_data, $user_id ) {
		$user_id_to_use = self::maybe_map_user_to_blog( $user_id );
		$user           = Actors::get_by_id( $user_id_to_use );

		if ( ! $user || \is_wp_error( $user ) ) {
			return $user_data;
		}

		// Convert user to account.
		$account = new Account();
		// Even if we have a blog user, maintain the provided user_id so as not to confuse clients.
		$account->id             = (int) $user_id;
		$account->username       = $user->get_preferred_username();
		$account->acct           = $account->username;
		$account->display_name   = $user->get_name();
		$account->note           = $user->get_summary();
		$account->source['note'] = \wp_strip_all_tags( $account->note, true );
		$account->url            = $user->get_url();

		$icon                   = $user->get_icon();
		$account->avatar        = $icon['url'];
		$account->avatar_static = $account->avatar;

		$header = $user->get_image();
		if ( $header ) {
			$account->header        = $header['url'];
			$account->header_static = $account->header;
		}

		$account->created_at = new \DateTime( $user->get_published() );

		$post_types = \get_option( 'activitypub_support_post_types', array( 'post' ) );
		$query_args = array(
			'post_type'        => $post_types,
			'posts_per_page'   => 1,
			'post_status'      => 'publish',
			'suppress_filters' => true,
		);
		if ( $user_id > 0 ) {
			$query_args['author'] = $user_id;
		}
		$query                   = new \WP_Query( $query_args );
		$posts                   = $query->posts;
		$account->statuses_count = (int) $query->found_posts;
		$account->last_status_at = ! empty( $posts ) ? new \DateTime( $posts[0]->post_date_gmt ) : $account->created_at;

		$account->fields = self::get_extra_fields( $user_id_to_use );
		// Now do it in source['fields'] with stripped tags.
		$account->source['fields'] = \array_map(
			static function ( $field ) {
				$field['value'] = \wp_strip_all_tags( $field['value'], true );
				return $field;
			},
			$account->fields
		);

		// Count the followers of the actor shown, and only where its social graph may be seen.
		$account->followers_count = 0;
		if ( Actors::show_social_graph( $user_id_to_use ) || self::current_user_owns_actor( $user_id_to_use ) ) {
			$account->followers_count = Followers::count( $user_id_to_use );
		}

		return $account;
	}

	/**
	 * Use our representation of posts to power each status item.
	 * Includes proper referencing of 3rd party comments that arrived via federation.
	 *
	 * @param null|Status $status The status, typically null to allow later filters their shot.
	 * @param int         $post_id The post ID.
	 * @return Status|null The status.
	 */
	public static function api_status( $status, $post_id ) {
		$post = \get_post( $post_id );
		if ( ! $post || Remote_Posts::POST_TYPE === $post->post_type ) {
			return $status;
		}

		return self::api_post_status( $post_id );
	}

	/**
	 * Transforms a WordPress post into a Mastodon-compatible status object.
	 *
	 * Takes a post ID, transforms it into an ActivityPub object, and converts
	 * it to a Mastodon API status format including the author's account info.
	 *
	 * @param int $post_id The WordPress post ID to transform.
	 * @return Status|null The Mastodon API status object, or null if the post is not found
	 */
	private static function api_post_status( $post_id ) {
		$post = Factory::get_transformer( \get_post( $post_id ) );
		if ( \is_wp_error( $post ) ) {
			return null;
		}

		$data    = $post->to_object()->to_array();
		$account = self::api_account_internal( null, \get_post_field( 'post_author', $post_id ) );

		return self::activity_to_status( $data, $account, $post_id );
	}

	/**
	 * Get account for actor.
	 *
	 * @param string|Actor $actor_or_uri The Actor object or URI.
	 *
	 * @return Account|null The account.
	 */
	private static function get_account_for_actor( $actor_or_uri ) {
		// If it's already an Actor object, use it directly.
		if ( $actor_or_uri instanceof Actor ) {
			return self::actor_to_account( $actor_or_uri );
		}

		if ( ! \is_string( $actor_or_uri ) || empty( $actor_or_uri ) ) {
			return null;
		}

		// Fetch actor from cache or remote.
		$actor_post = Remote_Actors::fetch_by_uri( $actor_or_uri );
		if ( ! $actor_post || \is_wp_error( $actor_post ) ) {
			return null;
		}

		$actor = Remote_Actors::get_actor( $actor_post );
		if ( ! $actor || \is_wp_error( $actor ) ) {
			return null;
		}

		return self::actor_to_account( $actor, $actor_post->ID );
	}

	/**
	 * Convert an Actor object to an Account.
	 *
	 * @param Actor    $actor   The actor object.
	 * @param int|null $post_id Optional WordPress post ID for the actor.
	 *
	 * @return Account The account.
	 */
	private static function actor_to_account( $actor, $post_id = null ) {
		$account = new Account();

		$actor_id = $post_id ? $post_id : $actor->get__id();
		if ( ! $actor_id ) {
			$actor_id = $actor->get_id();
		}

		// Clients show these as received, so remote values get the same cleaning as on the site.
		$account->id           = \strval( $actor_id );
		$account->username     = $actor->get_preferred_username();
		$account->acct         = $actor->get_webfinger();
		$account->display_name = \wp_strip_all_tags( (string) $actor->get_name() );
		$account->url          = \sanitize_url( (string) $actor->get_url(), array( 'http', 'https' ) );
		$account->created_at   = new \DateTime( 'now' );

		$icon   = $actor->get_icon();
		$avatar = null;
		if ( $icon ) {
			if ( \is_array( $icon ) && isset( $icon['url'] ) ) {
				$avatar = $icon['url'];
			} elseif ( \is_string( $icon ) ) {
				$avatar = $icon;
			}
		}
		$avatar = \is_string( $avatar ) ? \sanitize_url( $avatar, array( 'http', 'https' ) ) : '';
		if ( $avatar ) {
			$account->avatar        = $avatar;
			$account->avatar_static = $avatar;
		}

		$summary = $actor->get_summary();
		if ( $summary && \is_string( $summary ) ) {
			$account->note = Sanitize::content( $summary );
		}

		$image  = $actor->get_image();
		$header = null;
		if ( $image ) {
			if ( \is_array( $image ) && isset( $image['url'] ) ) {
				$header = $image['url'];
			} elseif ( \is_string( $image ) ) {
				$header = $image;
			}
		}
		$header = \is_string( $header ) ? \sanitize_url( $header, array( 'http', 'https' ) ) : '';
		if ( $header ) {
			$account->header        = $header;
			$account->header_static = $header;
		}

		$published = date_to_timestamp( $actor->get_published() );
		if ( $published ) {
			$account->created_at = new \DateTime( '@' . $published );
		}

		return $account;
	}

	/**
	 * Fetch a status by its remote URL.
	 *
	 * @param Status|null $status The current status.
	 * @param string      $url The remote URL of the status.
	 *
	 * @return Status|null The status, or null if it could not be fetched.
	 */
	public static function api_status_by_url( $status, $url ) {
		if ( $status ) {
			return $status;
		}

		$object = Proxy::get( $url );
		if ( \is_wp_error( $object ) || ! isset( $object['attributedTo'] ) ) {
			return null;
		}

		$account = self::get_account_for_actor( $object['attributedTo'] );
		if ( ! $account ) {
			return null;
		}

		return self::activity_to_status( $object, $account );
	}

	/**
	 * Search by URL for Mastodon API.
	 *
	 * @param array  $search_data The search data.
	 * @param object $request     The request object.
	 *
	 * @return array The filtered search data.
	 */
	public static function api_search_by_url( $search_data, $request ) {
		$p = \wp_parse_url( $request->get_param( 'q' ) );
		if ( ! $p || ! isset( $p['host'] ) ) {
			return $search_data;
		}

		$status = \apply_filters( 'mastodon_api_status_by_url', null, $request->get_param( 'q' ) );
		if ( $status ) {
			$search_data['statuses'][] = $status;
		}

		return $search_data;
	}

	/**
	 * Search for Mastodon API.
	 *
	 * @param array  $search_data The search data.
	 * @param object $request     The request object.
	 *
	 * @return array The filtered search data.
	 */
	public static function api_search( $search_data, $request ) {
		$user_id = \get_current_user_id();
		if ( ! $user_id ) {
			return $search_data;
		}

		$q = $request->get_param( 'q' );
		if ( ! $q ) {
			return $search_data;
		}
		$q = \sanitize_text_field( \wp_unslash( $q ) );

		$followers = Followers::get_many( $user_id, 40, null, array( 's' => $q ) );
		if ( ! $followers ) {
			return $search_data;
		}

		foreach ( $followers as $follower ) {
			$actor = Remote_Actors::get_actor( $follower );
			if ( ! $actor || \is_wp_error( $actor ) ) {
				continue;
			}

			$account = self::actor_to_account( $actor, $follower->ID );

			$account->uri = $actor->get_id();

			$search_data['accounts'][] = $account;
		}

		return $search_data;
	}

	/**
	 * Get posts query args for Mastodon API.
	 *
	 * @param array $args The query arguments.
	 *
	 * @return array The filtered args.
	 */
	public static function api_get_posts_query_args( $args ) {
		if ( isset( $args['author'] ) && \is_string( $args['author'] ) ) {
			$uri = Webfinger_Util::resolve( $args['author'] );
			if ( $uri && ! \is_wp_error( $uri ) ) {
				$args['activitypub'] = $uri;
				unset( $args['author'] );
			}
		}

		return $args;
	}

	/**
	 * Convert an activity to a status.
	 *
	 * @param array   $item    The activity.
	 * @param Account $account The account.
	 * @param int     $post_id The post ID. Optional, but will be preferred in the Status.
	 *
	 * @return Status|null The status.
	 */
	private static function activity_to_status( $item, $account, $post_id = null ) {
		if ( isset( $item['object'] ) ) {
			$object = $item['object'];
		} else {
			$object = $item;
		}

		if ( ! isset( $object['type'] ) || ! \in_array( $object['type'], array( 'Article', 'Note' ), true ) || ! $account ) {
			return null;
		}

		$status             = new Status();
		$status->id         = $post_id ?? object_to_id( $object );
		$status->created_at = new \DateTime( '@' . ( date_to_timestamp( $object['published'] ?? null ) ?: \time() ) );
		$status->content    = \is_string( $object['content'] ?? null ) ? $object['content'] : '';
		$status->account    = $account;

		// A local post comes with its post ID and its content from the transformer; only remote content is cleaned.
		if ( ! $post_id ) {
			$status->content = Sanitize::content( $status->content );
		}

		if ( ! empty( $object['inReplyTo'] ) ) {
			$status->in_reply_to_id = $object['inReplyTo'];
		}

		if ( ! empty( $object['visibility'] ) ) {
			$status->visibility = $object['visibility'];
		}
		$url = \is_string( $object['url'] ?? null ) ? \sanitize_url( $object['url'], array( 'http', 'https' ) ) : '';
		if ( $url ) {
			$status->url = $url;
			$status->uri = $url;
		} else {
			$status->uri = \sanitize_url( (string) object_to_id( $object ), array( 'http', 'https' ) );
		}

		if ( ! empty( $object['attachment'] ) && \is_array( $object['attachment'] ) ) {
			$status->media_attachments = \array_map(
				static function ( $attachment ) {
					$default_attachment = array(
						'url'       => null,
						'mediaType' => null,
						'name'      => null,
						'width'     => 0,
						'height'    => 0,
						'blurhash'  => null,
					);

					$attachment = \array_merge( $default_attachment, $attachment );
					$url        = \sanitize_url( $attachment['url'], array( 'http', 'https' ) );

					$media_attachment              = new Media_Attachment();
					$media_attachment->id          = $url;
					$media_attachment->type        = \strtok( $attachment['mediaType'], '/' );
					$media_attachment->url         = $url;
					$media_attachment->preview_url = $url;
					$media_attachment->description = \is_string( $attachment['name'] ) ? \wp_strip_all_tags( $attachment['name'] ) : null;
					if ( $attachment['blurhash'] ) {
						$media_attachment->blurhash = $attachment['blurhash'];
					}
					if ( \is_numeric( $attachment['width'] ) && \is_numeric( $attachment['height'] ) && $attachment['width'] > 0 && $attachment['height'] > 0 ) {
						$media_attachment->meta = array(
							'original' => array(
								'width'  => $attachment['width'],
								'height' => $attachment['height'],
								'size'   => $attachment['width'] . 'x' . $attachment['height'],
								'aspect' => $attachment['width'] / $attachment['height'],
							),
						);}
					return $media_attachment;
				},
				\array_values(
					\array_filter(
						$object['attachment'],
						static function ( $attachment ) {
							return ! empty( $attachment['url'] ) && \is_string( $attachment['url'] ) && ! empty( $attachment['mediaType'] ) && \is_string( $attachment['mediaType'] )
								&& \in_array( \strtok( $attachment['mediaType'], '/' ), array( 'image', 'video', 'audio' ), true );
						}
					)
				)
			);
		}

		return $status;
	}

	/**
	 * Get posts for Mastodon API.
	 *
	 * @param array $statuses The statuses.
	 * @param array $args     The arguments.
	 *
	 * @return array The filtered statuses.
	 */
	public static function api_statuses_external( $statuses, $args ) {
		if ( ! isset( $args['activitypub'] ) ) {
			return $statuses;
		}

		$data = get_remote_metadata_by_actor( $args['activitypub'] );

		if ( ! $data || \is_wp_error( $data ) || ! isset( $data['outbox'] ) ) {
			return $statuses;
		}

		$outbox = Proxy::get( $data['outbox'] );
		if ( \is_wp_error( $outbox ) || ! isset( $outbox['first'] ) ) {
			return $statuses;
		}

		$account = self::get_account_for_actor( $args['activitypub'] );
		if ( ! $account ) {
			return $statuses;
		}
		$limit = 10;
		if ( isset( $args['posts_per_page'] ) ) {
			$limit = $args['posts_per_page'];
		}
		if ( $limit > 40 ) {
			$limit = 40;
		}
		$activitypub_statuses = array();
		$url                  = $outbox['first'];
		$tries                = 0;
		while ( $url ) {
			if ( ++$tries > 3 ) {
				break;
			}

			$posts = Proxy::get( $url );
			if ( \is_wp_error( $posts ) || ! \is_array( $posts['orderedItems'] ?? null ) ) {
				return $statuses;
			}

			$new_statuses         = \array_map(
				static function ( $item ) use ( $account, $args ) {
					if ( $args['exclude_replies'] ) {
						if ( isset( $item['object']['inReplyTo'] ) && $item['object']['inReplyTo'] ) {
							return null;
						}
					}
					return self::activity_to_status( $item, $account );
				},
				$posts['orderedItems']
			);
			$activitypub_statuses = \array_merge( $activitypub_statuses, \array_filter( $new_statuses ) );
			$url                  = $posts['next'] ?? null;

			if ( \count( $activitypub_statuses ) >= $limit ) {
				break;
			}
		}

		return \array_slice( $activitypub_statuses, 0, $limit );
	}

	/**
	 * Maximum number of tags.pub items to resolve per request.
	 *
	 * Each outbox item requires multiple HTTP round-trips to resolve
	 * (Announce activity → original post → author actor), so we ignore
	 * the client-requested limit and use this small batch size instead.
	 * Results are cached, so subsequent requests are fast.
	 */
	const TAGS_PUB_BATCH_SIZE = 5;

	/**
	 * Supplement tag timeline with posts from tags.pub outbox.
	 *
	 * Fetches the outbox of the corresponding tags.pub actor (e.g. @wordpress@tags.pub)
	 * and resolves Announce activities to their original posts.
	 *
	 * @param \WP_REST_Response|null $statuses The current statuses (WP_REST_Response with Status[] data).
	 * @param \WP_REST_Request       $request  The request object.
	 *
	 * @return \WP_REST_Response|null The statuses including remote ones.
	 */
	public static function api_tag_timeline_tags_pub( $statuses, $request ) {
		$hashtag = \strtolower( $request->get_param( 'hashtag' ) );
		if ( ! $hashtag ) {
			return $statuses;
		}

		$remote_statuses = self::fetch_tags_pub_outbox( $hashtag, self::TAGS_PUB_BATCH_SIZE );
		if ( empty( $remote_statuses ) ) {
			return $statuses;
		}

		if ( ! $statuses instanceof \WP_REST_Response ) {
			return $statuses;
		}

		$merged = \array_merge( $statuses->data, $remote_statuses );

		// Deduplicate by status ID to prevent client crashes (e.g. Tusky).
		$seen   = array();
		$merged = \array_values(
			\array_filter(
				$merged,
				function ( $status ) use ( &$seen ) {
					if ( isset( $seen[ $status->id ] ) ) {
						return false;
					}
					$seen[ $status->id ] = true;
					return true;
				}
			)
		);

		// Sort by created_at descending.
		\usort(
			$merged,
			function ( $a, $b ) {
				$a_ts = isset( $a->created_at ) ? $a->created_at->getTimestamp() : 0;
				$b_ts = isset( $b->created_at ) ? $b->created_at->getTimestamp() : 0;
				return $b_ts - $a_ts;
			}
		);

		$limit          = $request->get_param( 'limit' ) ?: 20;
		$statuses->data = \array_slice( $merged, 0, $limit );

		return $statuses;
	}

	/**
	 * Fetch posts from the tags.pub outbox for a given hashtag.
	 *
	 * Resolved ActivityPub objects are cached as plain arrays in a transient
	 * to avoid storing PHP objects (which is brittle across deployments).
	 * Status entities are built fresh from the cached data on each request.
	 *
	 * @param string $hashtag The hashtag name (without #).
	 * @param int    $limit   Maximum number of posts to return.
	 *
	 * @return Status[] Array of Status entities.
	 */
	private static function fetch_tags_pub_outbox( $hashtag, $limit = 20 ) {
		$transient_key = 'activitypub_tags_pub_' . \md5( $hashtag );
		$cached        = \get_transient( $transient_key );

		if ( false === $cached ) {
			$cached = self::resolve_tags_pub_items( $hashtag, $limit );
			$ttl    = empty( $cached ) ? 5 * \MINUTE_IN_SECONDS : 15 * \MINUTE_IN_SECONDS;
			\set_transient( $transient_key, $cached, $ttl );
		}

		// Build Status entities from the cached ActivityPub data.
		$statuses = array();
		foreach ( $cached as $entry ) {
			$account = self::get_account_for_actor( $entry['actor_uri'] );
			if ( $account ) {
				$status = self::activity_to_status( $entry['object'], $account );
				if ( $status ) {
					$statuses[] = $status;
				}
			}
		}

		return $statuses;
	}

	/**
	 * Fetch and resolve tags.pub outbox items to cacheable arrays.
	 *
	 * Each item requires multiple HTTP round-trips (Announce → original
	 * post → author actor), so results are cached by the caller.
	 *
	 * @param string $hashtag The hashtag name (without #).
	 * @param int    $limit   Maximum number of items to resolve.
	 *
	 * @return array[] Array of arrays with 'object' and 'actor_uri' keys.
	 */
	private static function resolve_tags_pub_items( $hashtag, $limit ) {
		/**
		 * Filters the tags.pub base URL for tag timeline lookups.
		 *
		 * @since 8.1.0
		 *
		 * @param string $base_url The base URL. Default 'https://tags.pub'.
		 */
		$base_url   = \apply_filters( 'activitypub_tags_pub_base_url', 'https://tags.pub' );
		$outbox_url = \trailingslashit( $base_url ) . 'user/' . \rawurlencode( $hashtag ) . '/outbox';
		$outbox     = Proxy::get( $outbox_url );

		if ( \is_wp_error( $outbox ) || empty( $outbox['first'] ) ) {
			return array();
		}

		$page = Proxy::get( $outbox['first'] );
		if ( \is_wp_error( $page ) ) {
			return array();
		}

		$items   = $page['orderedItems'] ?? $page['items'] ?? array();
		$results = array();

		foreach ( $items as $item ) {
			if ( \count( $results ) >= $limit ) {
				break;
			}

			$resolved = self::resolve_tags_pub_item( $item );
			if ( $resolved ) {
				$results[] = $resolved;
			}
		}

		return $results;
	}

	/**
	 * Resolve a tags.pub outbox item (Announce activity) to cacheable data.
	 *
	 * @param string|array $item The outbox item (URI string or activity object).
	 *
	 * @return array|null Array with 'object' and 'actor_uri' keys, or null on failure.
	 */
	private static function resolve_tags_pub_item( $item ) {
		// Resolve item to an activity object.
		if ( \is_string( $item ) ) {
			$activity = Proxy::get( $item );
			if ( \is_wp_error( $activity ) ) {
				return null;
			}
		} elseif ( \is_array( $item ) ) {
			$activity = $item;
		} else {
			return null;
		}

		$type = $activity['type'] ?? '';
		if ( 'Announce' !== $type ) {
			return null;
		}

		// Get the original post URL from the Announce.
		$object_url = \is_string( $activity['object'] ) ? $activity['object'] : ( $activity['object']['id'] ?? null );
		if ( ! $object_url ) {
			return null;
		}

		$object = Proxy::get( $object_url );
		if ( \is_wp_error( $object ) ) {
			return null;
		}

		$actor_uri = $object['attributedTo'] ?? '';
		if ( ! $actor_uri ) {
			return null;
		}

		return array(
			'object'    => $object,
			'actor_uri' => $actor_uri,
		);
	}

	/**
	 * Get replies for Mastodon API.
	 *
	 * @param array  $context The context.
	 * @param int    $post_id The post id.
	 * @param string $url     The URL.
	 *
	 * @return array The filtered context.
	 */
	public static function api_get_replies( $context, $post_id, $url ) {
		$meta = Proxy::get( $url );
		if ( \is_wp_error( $meta ) || ! isset( $meta['replies']['first']['next'] ) ) {
			return $context;
		}

		if ( ! empty( $meta['replies']['first']['items'] ) ) {
			$replies = $meta['replies']['first'];
		} elseif ( isset( $meta['replies']['first']['next'] ) ) {
			$replies_url = $meta['replies']['first']['next'];
			$replies     = Proxy::get( $replies_url );
			if ( \is_wp_error( $replies ) || ! isset( $replies['items'] ) ) {
				return $context;
			}
		} else {
			return $context;
		}

		foreach ( $replies['items'] as $reply ) {
			if ( isset( $reply['id'] ) && \is_string( $reply['id'] ) && isset( $reply['content'] ) && \is_string( $reply['content'] ) ) {
				$status = $reply;
			} else {
				if ( \is_string( $reply ) ) {
					$url = $reply;
				} elseif ( isset( $reply['url'] ) && \is_string( $reply['url'] ) ) {
					$url = $reply['url'];
				} else {
					continue;
				}
				$response = Http::get( $url, array(), true );
				if ( \is_wp_error( $response ) || \wp_remote_retrieve_response_code( $response ) !== 200 ) {
					continue;
				}
				$status = \json_decode( \wp_remote_retrieve_body( $response ), true );
				if ( ! $status || \is_wp_error( $status ) ) {
					continue;
				}
			}

			$account = self::get_account_for_actor( $status['attributedTo'] );
			$status  = self::activity_to_status( $status, $account );
			if ( $status ) {
				$context['descendants'][ $status->id ] = $status;
			}
		}

		return $context;
	}

	/**
	 * Add repost, like, and follow notifications from ActivityPub data.
	 *
	 * @param array       $notifications The notifications array.
	 * @param object      $request       The request object.
	 * @param int|null    $limit         Max number of notifications per page.
	 * @param string|null $before_date   MySQL datetime; only return notifications before this date.
	 * @param string|null $after_date    MySQL datetime; only return notifications after this date.
	 *
	 * @return array The filtered notifications.
	 */
	public static function api_notifications_get( $notifications, $request, $limit = null, $before_date = null, $after_date = null ) {
		$types         = $request->get_param( 'types' );
		$exclude_types = $request->get_param( 'exclude_types' );

		$include_reblog    = ( ! \is_array( $types ) || \in_array( 'reblog', $types, true ) ) &&
							( ! \is_array( $exclude_types ) || ! \in_array( 'reblog', $exclude_types, true ) );
		$include_favourite = ( ! \is_array( $types ) || \in_array( 'favourite', $types, true ) ) &&
							( ! \is_array( $exclude_types ) || ! \in_array( 'favourite', $exclude_types, true ) );
		$include_follow    = ( ! \is_array( $types ) || \in_array( 'follow', $types, true ) ) &&
							( ! \is_array( $exclude_types ) || ! \in_array( 'follow', $exclude_types, true ) );

		if ( ! $include_reblog && ! $include_favourite && ! $include_follow ) {
			return $notifications;
		}

		$user_id = \get_current_user_id();
		if ( ! $user_id ) {
			return $notifications;
		}

		if ( ! \class_exists( Notification::class ) ) {
			return $notifications;
		}

		if ( null === $limit ) {
			$limit = $request->get_param( 'limit' ) ? $request->get_param( 'limit' ) : self::DEFAULT_NOTIFICATION_LIMIT;
		}

		// Get reblog/favourite notifications from comments.
		if ( $include_reblog || $include_favourite ) {
			$comment_types = array();
			if ( $include_reblog ) {
				$comment_types[] = 'repost';
			}
			if ( $include_favourite ) {
				$comment_types[] = 'like';
			}

			$post_types = \get_option( 'activitypub_support_post_types', array( 'post' ) );

			$comment_args = array(
				'post_author' => $user_id,
				'post_type'   => $post_types,
				'type__in'    => $comment_types,
				'number'      => $limit,
				'orderby'     => 'comment_date',
				'order'       => 'DESC',
			);

			$date_query = self::build_date_query( $before_date, $after_date, 'comment_date' );
			if ( $date_query ) {
				$comment_args['date_query'] = $date_query;
			}

			$comments = \get_comments( $comment_args );

			foreach ( $comments as $comment ) {
				$type = 'repost' === $comment->comment_type ? 'reblog' : 'favourite';

				$account = self::get_account_for_comment( $comment );
				if ( ! $account ) {
					continue;
				}

				$status = self::api_post_status( (int) $comment->comment_post_ID );
				if ( ! $status ) {
					continue;
				}

				$notification             = new Notification();
				$notification->id         = \strval( $comment->comment_ID );
				$notification->type       = $type;
				$notification->created_at = \mysql2date( 'Y-m-d\TH:i:s.000P', $comment->comment_date, false );
				$notification->account    = $account;
				$notification->status     = $status;

				$notifications[] = $notification;
			}
		}

		// Get follow notifications from followers.
		if ( $include_follow ) {
			$notifications = self::add_follow_notifications( $notifications, $user_id, $limit, $before_date, $after_date );
		}

		return $notifications;
	}

	/**
	 * Build a WP_Query/WP_Comment_Query date_query array from optional date bounds.
	 *
	 * @param string|null $before_date MySQL datetime upper bound (exclusive).
	 * @param string|null $after_date  MySQL datetime lower bound (exclusive).
	 * @param string|null $column      Optional date column name (e.g. 'comment_date'). Omit for default.
	 *
	 * @return array|null date_query array, or null when no bounds are set.
	 */
	private static function build_date_query( $before_date, $after_date, $column = null ) {
		if ( ! $before_date && ! $after_date ) {
			return null;
		}

		$date_query = array();
		if ( $before_date ) {
			$clause = array(
				'before'    => $before_date,
				'inclusive' => false,
			);
			if ( $column ) {
				$clause['column'] = $column;
			}
			$date_query[] = $clause;
		}
		if ( $after_date ) {
			$clause = array(
				'after'     => $after_date,
				'inclusive' => false,
			);
			if ( $column ) {
				$clause['column'] = $column;
			}
			$date_query[] = $clause;
		}

		return $date_query;
	}

	/**
	 * Add follow notifications from ActivityPub followers.
	 *
	 * @param array       $notifications The notifications array.
	 * @param int         $user_id       The user ID.
	 * @param int         $limit         Max number of followers to fetch.
	 * @param string|null $before_date   MySQL datetime; only return followers added before this date.
	 * @param string|null $after_date    MySQL datetime; only return followers added after this date.
	 *
	 * @return array The notifications array with follow notifications added.
	 */
	private static function add_follow_notifications( $notifications, $user_id, $limit = self::DEFAULT_NOTIFICATION_LIMIT, $before_date = null, $after_date = null ) {
		$user_id = self::maybe_map_user_to_blog( $user_id );
		if ( ! self::current_user_owns_actor( $user_id ) ) {
			return $notifications;
		}

		$follower_args = array(
			'orderby' => 'post_date',
			'order'   => 'DESC',
		);

		$date_query = self::build_date_query( $before_date, $after_date );
		if ( $date_query ) {
			$follower_args['date_query'] = $date_query;
		}

		$followers = Followers::get_many(
			$user_id,
			$limit,
			null,
			$follower_args
		);

		foreach ( $followers as $follower ) {
			$actor = Remote_Actors::get_actor( $follower );
			if ( ! $actor || \is_wp_error( $actor ) ) {
				continue;
			}

			$account = self::actor_to_account( $actor, $follower->ID );
			if ( ! $account ) {
				continue;
			}

			$notification             = new Notification();
			$notification->id         = \strval( $follower->ID );
			$notification->type       = 'follow';
			$notification->created_at = \mysql2date( 'Y-m-d\TH:i:s.000P', $follower->post_date, false );
			$notification->account    = $account;

			$notifications[] = $notification;
		}

		return $notifications;
	}

	/**
	 * Get account for a comment from cached data.
	 *
	 * @param object $comment The comment object.
	 *
	 * @return Account|null The account.
	 */
	private static function get_account_for_comment( $comment ) {
		$default_avatar = \get_avatar_url( $comment->comment_author_email ?: '', array( 'size' => 96 ) );

		// Try to get cached remote actor data.
		$remote_actor_id = \get_comment_meta( $comment->comment_ID, '_activitypub_remote_actor_id', true );
		if ( $remote_actor_id ) {
			$actor = Remote_Actors::get_actor( $remote_actor_id );
			if ( $actor && ! \is_wp_error( $actor ) ) {
				$account = self::actor_to_account( $actor );

				// Use remote actor post ID as account ID.
				$account->id = \strval( $remote_actor_id );

				// Use default avatar if actor has none.
				if ( empty( $account->avatar ) ) {
					$account->avatar        = $default_avatar;
					$account->avatar_static = $default_avatar;
				}

				return $account;
			}
		}

		// Fallback to comment author data.
		if ( empty( $comment->comment_author_url ) ) {
			return null;
		}

		$account                = new Account();
		$account->id            = $comment->comment_author_url;
		$account->username      = $comment->comment_author;
		$account->acct          = $comment->comment_author_email ?: $comment->comment_author;
		$account->display_name  = $comment->comment_author;
		$account->url           = $comment->comment_author_url;
		$account->avatar        = $default_avatar;
		$account->avatar_static = $default_avatar;
		$account->created_at    = new \DateTime( $comment->comment_date );

		return $account;
	}
}
