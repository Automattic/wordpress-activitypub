<?php
/**
 * Test Profile abilities.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Ability;

use Activitypub\Collection\Actors;
use Activitypub\Collection\Followers;

/**
 * Test Profile abilities.
 *
 * @coversDefaultClass \Activitypub\Ability\Profile
 */
class Test_Profile extends \WP_UnitTestCase {

	/**
	 * Turn both kinds of actors on.
	 */
	public function set_up() {
		parent::set_up();

		if ( ! \function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API is not available in this WordPress version.' );
		}

		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
	}

	/**
	 * Reset the actor mode.
	 */
	public function tear_down() {
		\delete_option( 'activitypub_actor_mode' );
		parent::tear_down();
	}

	/**
	 * Without input, an author gets their own profile.
	 *
	 * @covers ::get_abilities
	 */
	public function test_profile_of_the_current_author() {
		$user_id = self::factory()->user->create(
			array(
				'role'         => 'author',
				'display_name' => 'Alice Author',
			)
		);
		\wp_set_current_user( $user_id );

		$actor  = Actors::get_by_id( $user_id );
		$result = \wp_get_ability( 'activitypub/get-profile' )->execute();

		$this->assertSame(
			array(
				'kind'            => 'author',
				'handle'          => $actor->get_webfinger(),
				'id'              => $actor->get_id(),
				'url'             => $actor->get_url(),
				'name'            => 'Alice Author',
				'followers_count' => 0,
				'following_count' => 0,
			),
			$result
		);
		$this->assertStringContainsString( '@', $result['handle'] );
	}

	/**
	 * An administrator gets the profile of the blog, by its ID or when authors have no profiles.
	 *
	 * @covers ::get_abilities
	 */
	public function test_profile_of_the_blog() {
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$blog   = Actors::get_by_id( Actors::BLOG_USER_ID );
		$result = \wp_get_ability( 'activitypub/get-profile' )->execute( array( 'user_id' => 0 ) );

		$this->assertSame( 'blog', $result['kind'] );
		$this->assertSame( $blog->get_webfinger(), $result['handle'] );
		$this->assertSame( $blog->get_id(), $result['id'] );

		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_BLOG_MODE );

		$this->assertSame( $result, \wp_get_ability( 'activitypub/get-profile' )->execute() );
	}

	/**
	 * The profile counts the followers of its actor.
	 *
	 * @covers ::get_abilities
	 */
	public function test_profile_counts_followers() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\wp_set_current_user( $user_id );

		$actor = static function () {
			return array(
				'id'                => 'https://remote.example/users/bob',
				'type'              => 'Person',
				'name'              => 'Bob',
				'preferredUsername' => 'bob',
				'inbox'             => 'https://remote.example/users/bob/inbox',
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $actor );
		Followers::add( $user_id, 'https://remote.example/users/bob' );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $actor );

		$result = \wp_get_ability( 'activitypub/get-profile' )->execute();

		$this->assertSame( 1, $result['followers_count'] );
		$this->assertSame( 0, $result['following_count'] );
	}
}
