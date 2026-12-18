<?php
/**
 * Profile abilities.
 *
 * @package Activitypub
 * @since unreleased
 */

namespace Activitypub\Ability;

use Activitypub\Collection\Actors;
use Activitypub\Collection\Followers;
use Activitypub\Collection\Following;

/**
 * Profile ability class.
 *
 * The Fediverse profile of a local actor: who it is and how to follow it.
 *
 * @since unreleased
 */
class Profile extends Base {

	/**
	 * The abilities of this class.
	 *
	 * @since unreleased
	 *
	 * @return array The arguments for `wp_register_ability()`, keyed by the name of the ability.
	 */
	protected static function get_abilities() {
		return array(
			'activitypub/get-profile' => array(
				'label'            => \__( 'Get Profile', 'activitypub' ),
				'description'      => \__( 'Shows the Fediverse profile of this site or the current author: the handle people use to follow it, its address, and how many accounts follow it and are followed by it. An answer also means that the site is on the Fediverse.', 'activitypub' ),
				'category'         => 'activitypub-profile',
				'execute_callback' => static function ( $input = array() ) {
					return self::get_profile( (array) $input );
				},
				'input_schema'     => array(
					'type'                 => 'object',
					'properties'           => array(
						'user_id' => self::user_id_schema(),
					),
					'default'              => array(),
					'additionalProperties' => false,
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'kind'            => array(
							'type'        => 'string',
							'enum'        => array( 'blog', 'author' ),
							'description' => \__( '`blog` for the profile of the whole site, `author` for the profile of one author.', 'activitypub' ),
						),
						'handle'          => array(
							'type'        => 'string',
							'description' => \__( 'The handle, like `user@example.com`. People search for it on Mastodon and other Fediverse apps to follow the profile.', 'activitypub' ),
						),
						'id'              => array(
							'type'        => 'string',
							'description' => \__( 'The address that identifies the profile on the Fediverse.', 'activitypub' ),
						),
						'url'             => array(
							'type'        => 'string',
							'description' => \__( 'The page of the profile on this site.', 'activitypub' ),
						),
						'name'            => array(
							'type' => 'string',
						),
						'followers_count' => array(
							'type'        => 'integer',
							'description' => \__( 'How many accounts follow the profile.', 'activitypub' ),
						),
						'following_count' => array(
							'type'        => 'integer',
							'description' => \__( 'How many accounts the profile follows. Follows the other server has not accepted yet are not counted.', 'activitypub' ),
						),
					),
				),
				'meta'             => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			),
		);
	}

	/**
	 * Read the profile of a local actor.
	 *
	 * @since unreleased
	 *
	 * @param array $input The input of the ability.
	 *
	 * @return array|\WP_Error The profile, or an error.
	 */
	private static function get_profile( $input ) {
		$user_id = self::get_actor_id( $input );
		if ( \is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$actor = Actors::get_by_id( $user_id );
		if ( \is_wp_error( $actor ) ) {
			return $actor;
		}

		return array(
			'kind'            => Actors::BLOG_USER_ID === $user_id ? 'blog' : 'author',
			'handle'          => (string) $actor->get_webfinger(),
			'id'              => (string) $actor->get_id(),
			'url'             => (string) $actor->get_url(),
			'name'            => (string) $actor->get_name(),
			'followers_count' => (int) Followers::count( $user_id ),
			'following_count' => (int) Following::count( $user_id ),
		);
	}
}
