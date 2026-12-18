<?php
/**
 * Actor scheduler class file.
 *
 * @package Activitypub
 */

namespace Activitypub\Scheduler;

use Activitypub\Activity\Activity;
use Activitypub\Collection\Actors;
use Activitypub\Collection\Extra_Fields;
use Activitypub\Collection\Outbox;

use function Activitypub\add_to_outbox;
use function Activitypub\is_importing;
use function Activitypub\is_user_type_disabled;

/**
 * Post scheduler class.
 */
class Actor {
	/**
	 * Initialize the class, registering WordPress hooks.
	 *
	 * @return void
	 */
	public static function init() {
		// Profile updates for blog options.
		if ( ! is_user_type_disabled( 'blog' ) ) {
			\add_action( 'update_option_site_icon', array( self::class, 'blog_user_update' ) );
			\add_action( 'update_option_blogdescription', array( self::class, 'blog_user_update' ) );
			\add_action( 'update_option_blogname', array( self::class, 'blog_user_update' ) );
			\add_action( 'add_option_activitypub_header_image', array( self::class, 'blog_user_update' ) );
			\add_action( 'update_option_activitypub_header_image', array( self::class, 'blog_user_update' ) );
			\add_action( 'add_option_activitypub_blog_identifier', array( self::class, 'blog_user_update' ) );
			\add_action( 'update_option_activitypub_blog_identifier', array( self::class, 'blog_user_update' ) );
			\add_action( 'add_option_activitypub_blog_description', array( self::class, 'blog_user_update' ) );
			\add_action( 'update_option_activitypub_blog_description', array( self::class, 'blog_user_update' ) );
			\add_action( 'add_option_activitypub_blog_name', array( self::class, 'blog_user_update' ) );
			\add_action( 'update_option_activitypub_blog_name', array( self::class, 'blog_user_update' ) );
			\add_action( 'add_option_activitypub_blog_icon', array( self::class, 'blog_user_update' ) );
			\add_action( 'update_option_activitypub_blog_icon', array( self::class, 'blog_user_update' ) );
			\add_filter( 'pre_set_theme_mod_custom_logo', array( self::class, 'blog_user_update' ) );
			\add_filter( 'pre_set_theme_mod_header_image', array( self::class, 'blog_user_update' ) );
		}

		// Profile updates for user options.
		if ( ! is_user_type_disabled( 'user' ) ) {
			\add_action( 'profile_update', array( self::class, 'user_update' ) );
			\add_action( 'added_user_meta', array( self::class, 'user_meta_update' ), 10, 3 );
			\add_action( 'updated_user_meta', array( self::class, 'user_meta_update' ), 10, 3 );
			// @todo figure out a feasible way of updating the header image since it's not unique to any user.
		}

		\add_action( 'add_option_activitypub_actor_mode', array( self::class, 'blog_user_update' ) );
		\add_action( 'update_option_activitypub_actor_mode', array( self::class, 'blog_user_update' ) );

		// The Starter Kit policy is part of every actor profile.
		\add_action( 'add_option_activitypub_default_feature_policy', array( self::class, 'schedule_all_profile_updates' ) );
		\add_action( 'update_option_activitypub_default_feature_policy', array( self::class, 'schedule_all_profile_updates' ) );

		// The handle is part of every actor profile.
		\add_action( 'add_option_activitypub_webfinger_without_www', array( self::class, 'schedule_all_profile_updates' ) );
		\add_action( 'update_option_activitypub_webfinger_without_www', array( self::class, 'schedule_all_profile_updates' ) );

		\add_action( 'transition_post_status', array( self::class, 'schedule_post_activity' ), 33, 3 );
		// Not `deleted_post`: the post cache still holds the field then, and the update would list it.
		\add_action( 'after_delete_post', array( self::class, 'schedule_post_delete' ), 10, 2 );

		\add_action( 'post_stuck', array( self::class, 'sticky_post_update' ) );
		\add_action( 'post_unstuck', array( self::class, 'sticky_post_update' ) );

		// User deletion handling.
		\add_action( 'delete_user', array( self::class, 'schedule_user_delete' ), 10, 3 );
		\add_filter( 'post_types_to_delete_with_user', array( self::class, 'post_types_to_delete_with_user' ) );
	}

	/**
	 * Send a profile update when relevant user meta is updated.
	 *
	 * @param  int    $meta_id  Meta ID being updated.
	 * @param  int    $user_id  User ID being updated.
	 * @param  string $meta_key Meta key being updated.
	 *
	 * @return void
	 */
	public static function user_meta_update( $meta_id, $user_id, $meta_key ) {
		// Don't bother if the user can't publish.
		if ( ! \user_can( $user_id, 'activitypub' ) ) {
			return;
		}

		$blog_prefix = $GLOBALS['wpdb']->get_blog_prefix();

		// The user meta fields that affect a profile.
		$fields = array(
			$blog_prefix . 'activitypub_description',
			$blog_prefix . 'activitypub_header_image',
			$blog_prefix . 'activitypub_icon',
			'description',
			'display_name',
			'user_url',
		);

		if ( \in_array( $meta_key, $fields, true ) ) {
			self::schedule_profile_update( $user_id );
		}
	}

	/**
	 * Send a profile update when a user is updated.
	 *
	 * @param int $user_id User ID being updated.
	 *
	 * @return void
	 */
	public static function user_update( $user_id ) {
		// Don't bother if the user can't publish.
		if ( ! \user_can( $user_id, 'activitypub' ) ) {
			return;
		}

		self::schedule_profile_update( $user_id );
	}

	/**
	 * Theme mods only have a dynamic filter so we fudge it like this.
	 *
	 * @param mixed $value Optional. The value to be updated. Default null.
	 *
	 * @return mixed
	 */
	public static function blog_user_update( $value = null ) {
		self::schedule_profile_update( Actors::BLOG_USER_ID );
		return $value;
	}

	/**
	 * Schedule Activities.
	 *
	 * @param string   $new_status New post status.
	 * @param string   $old_status Old post status.
	 * @param \WP_Post $post       Post object.
	 *
	 * @return void
	 */
	public static function schedule_post_activity( $new_status, $old_status, $post ) {
		// Only a published field is on the profile, so only a change from or to it is one of the profile.
		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return;
		}

		if ( $post instanceof \WP_Post ) {
			if ( Extra_Fields::USER_POST_TYPE === $post->post_type ) {
				self::schedule_profile_update( (int) $post->post_author );
			} elseif ( Extra_Fields::BLOG_POST_TYPE === $post->post_type ) {
				self::schedule_profile_update( Actors::BLOG_USER_ID );
			}
		}
	}

	/**
	 * Send a profile update when a profile field is deleted without going through the trash.
	 *
	 * A delete is no status transition, so schedule_post_activity() does not see it.
	 *
	 * @since 9.5.0
	 *
	 * @param int      $post_id The post ID.
	 * @param \WP_Post $post    The deleted post.
	 *
	 * @return void
	 */
	public static function schedule_post_delete( $post_id, $post ) {
		self::schedule_post_activity( 'delete', $post->post_status, $post );
	}

	/**
	 * Send profile updates for all local actors.
	 *
	 * Used when a site-wide setting that is part of every actor profile
	 * changes, like the Starter Kit policy (FEP-7aa9 `canFeature`), so
	 * followers of the blog actor and of every author receive the change.
	 *
	 * @since 9.0.1
	 *
	 * @return void
	 */
	public static function schedule_all_profile_updates() {
		foreach ( Actors::get_all_ids() as $user_id ) {
			self::schedule_profile_update( $user_id );
		}
	}

	/**
	 * Send a profile update to all followers. Gets hooked into all relevant options/meta etc.
	 *
	 * @param int $user_id  The user ID to update (Could be 0 for Blog-User).
	 *
	 * @return void
	 */
	public static function schedule_profile_update( $user_id ) {
		if ( is_importing() ) {
			return;
		}

		$actor = Actors::get_by_id( $user_id );

		if ( ! $actor || \is_wp_error( $actor ) ) {
			return;
		}

		// While core deletes a user and their content, the actor whose Delete is queued gets no more updates.
		if ( \did_action( 'delete_user' ) > \did_action( 'deleted_user' ) ) {
			$delete = Outbox::get_by_object_id( $actor->get_id(), 'Delete' );
			if ( $delete && 'pending' === $delete->post_status ) {
				return;
			}
		}

		$actor->set_updated( \gmdate( ACTIVITYPUB_DATE_TIME_RFC3339, \time() ) );

		add_to_outbox( $actor, 'Update', $user_id );
	}

	/**
	 * Send a profile update when a post's sticky status changes.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return void
	 */
	public static function sticky_post_update( $post_id ) {
		$post = \get_post( $post_id );

		if ( ! $post ) {
			return;
		}

		self::schedule_profile_update( (int) $post->post_author );
	}

	/**
	 * Schedule a Delete activity when a user is deleted.
	 *
	 * @param int $user_id The user ID being deleted.
	 *
	 * @return void
	 */
	public static function schedule_user_delete( $user_id ) {
		// Get the actor before deletion to ensure we have the data.
		$actor = Actors::get_by_id( $user_id );
		if ( \is_wp_error( $actor ) ) {
			return;
		}

		$activity = new Activity();
		$activity->set_actor( $actor->get_id() );
		$activity->set_object( $actor->get_id() );
		$activity->set_type( 'Delete' );

		add_to_outbox( $activity, null, $user_id );
	}

	/**
	 * Remove outbox from post types to delete with user.
	 *
	 * Outbox items should not be deleted with the user, because we
	 * need to federate the `Delete` Activities.
	 *
	 * @param array $post_types The post types to delete with user.
	 *
	 * @return array The post types to delete with user without outbox.
	 */
	public static function post_types_to_delete_with_user( $post_types ) {
		return \array_diff( $post_types, array( Outbox::POST_TYPE ) );
	}
}
