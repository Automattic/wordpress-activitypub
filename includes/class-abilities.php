<?php
/**
 * Abilities API integration.
 *
 * @package Activitypub
 * @since unreleased
 */

namespace Activitypub;

use Activitypub\Ability\Following;
use Activitypub\Ability\Profile;

/**
 * Abilities class.
 *
 * Handles registration of ActivityPub ability categories and abilities
 * for the WordPress Abilities API (WP 6.9+).
 *
 * @since unreleased
 */
class Abilities {

	/**
	 * Register ActivityPub ability categories.
	 *
	 * Hooked into `wp_abilities_api_categories_init`.
	 *
	 * @since unreleased
	 *
	 * @return void
	 */
	public static function register_categories() {
		\wp_register_ability_category(
			'activitypub-profile',
			array(
				'label'       => \__( 'Profile', 'activitypub' ),
				'description' => \__( 'The Fediverse profile of this site and its authors.', 'activitypub' ),
			)
		);

		\wp_register_ability_category(
			'activitypub-social',
			array(
				'label'       => \__( 'Social', 'activitypub' ),
				'description' => \__( 'The accounts this site and its authors follow on the Fediverse.', 'activitypub' ),
			)
		);
	}

	/**
	 * Register all ActivityPub abilities.
	 *
	 * Hooked into `wp_abilities_api_init`.
	 *
	 * @since unreleased
	 *
	 * @return void
	 */
	public static function register_abilities() {
		Following::register();
		Profile::register();
	}
}
