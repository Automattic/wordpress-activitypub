<?php
/**
 * Base class for abilities.
 *
 * @package Activitypub
 * @since unreleased
 */

namespace Activitypub\Ability;

use Activitypub\Collection\Actors;

use function Activitypub\user_can_act_as_blog;

/**
 * Base class for the abilities of one domain.
 *
 * A class that extends it returns its abilities from `get_abilities()`. The base registers
 * them, sets who may run them unless an ability says so itself, and decides which local actor
 * an ability acts as. Only
 * `register()` is public: the callbacks are closures, so an ability is run through the
 * Abilities API, which validates the input and checks the permission first.
 *
 * @since unreleased
 */
abstract class Base {

	/**
	 * The abilities of this class.
	 *
	 * @since unreleased
	 *
	 * @return array The arguments for `wp_register_ability()`, keyed by the name of the ability.
	 */
	abstract protected static function get_abilities();

	/**
	 * Register the abilities of this class.
	 *
	 * @since unreleased
	 *
	 * @return void
	 */
	public static function register() {
		foreach ( static::get_abilities() as $name => $args ) {
			$args += array(
				'permission_callback' => static function () {
					return \current_user_can( 'activitypub' );
				},
			);

			// `public` offers an ability to clients like agents (WordPress 7.1+), `show_in_rest` is its REST part for older versions.
			$args['meta'] = \array_merge(
				array(
					'public'       => true,
					'show_in_rest' => true,
				),
				$args['meta'] ?? array()
			);

			\wp_register_ability( $name, $args );
		}
	}

	/**
	 * The schema of the `user_id` input every ability takes.
	 *
	 * @since unreleased
	 *
	 * @return array The JSON schema.
	 */
	protected static function user_id_schema() {
		return array(
			'type'        => 'integer',
			'description' => \__( 'The author to act as, by user ID. `0` is the blog itself. Leave it out to act as the current user, or as the blog when the current user has no Fediverse profile. Nobody can act as another author.', 'activitypub' ),
		);
	}

	/**
	 * Decide which local actor an ability acts as.
	 *
	 * @since unreleased
	 *
	 * @param array $input The input of the ability.
	 *
	 * @return int|\WP_Error The user ID of the actor, `0` for the blog, or an error.
	 */
	protected static function get_actor_id( $input ) {
		if ( ! isset( $input['user_id'] ) ) {
			$user_id = \get_current_user_id();

			// Logged out, the user ID is `0`, which is the blog: never take it for the current user.
			if ( \is_user_logged_in() && ! \is_wp_error( Actors::get_by_id( $user_id ) ) ) {
				return $user_id;
			}

			if ( user_can_act_as_blog() && ! \is_wp_error( Actors::get_by_id( Actors::BLOG_USER_ID ) ) ) {
				return Actors::BLOG_USER_ID;
			}

			return new \WP_Error(
				'activitypub_no_actor',
				\__( 'The current user has no Fediverse profile on this site.', 'activitypub' ),
				array( 'status' => 403 )
			);
		}

		$user_id = (int) $input['user_id'];

		// The same rule as for a REST request: the user themselves, or the blog for who may act as it.
		if ( Actors::BLOG_USER_ID === $user_id ) {
			$allowed = user_can_act_as_blog();
		} else {
			$allowed = \get_current_user_id() === $user_id;
		}

		if ( ! $allowed ) {
			return new \WP_Error(
				'activitypub_forbidden',
				\__( 'You are not allowed to act as this author.', 'activitypub' ),
				array( 'status' => 403 )
			);
		}

		/*
		 * The actor lookup, not `absint()`, decides whether the ID is usable: `absint()` would
		 * read `-1` as user 1. It runs after the permission check, so the error cannot be used
		 * to find out which authors have a profile.
		 */
		if ( \is_wp_error( Actors::get_by_id( $user_id ) ) ) {
			return new \WP_Error(
				'activitypub_invalid_user_id',
				\__( 'Invalid user ID.', 'activitypub' ),
				array( 'status' => 400 )
			);
		}

		return $user_id;
	}
}
