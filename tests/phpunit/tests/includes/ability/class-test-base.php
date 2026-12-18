<?php
/**
 * Test the base class for abilities.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Ability;

use Activitypub\Ability\Base;
use Activitypub\Collection\Actors;

/**
 * Test the base class for abilities.
 *
 * @coversDefaultClass \Activitypub\Ability\Base
 */
class Test_Base extends \WP_UnitTestCase {

	/**
	 * An ability class that hands out what the base decides.
	 *
	 * @var Base
	 */
	private $abilities;

	/**
	 * Set up the ability class and the actor mode.
	 */
	public function set_up() {
		parent::set_up();

		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$this->abilities = new class() extends Base {
			/**
			 * No abilities: only the decisions of the base are tested.
			 *
			 * @return array No abilities.
			 */
			protected static function get_abilities() {
				return array();
			}

			/**
			 * Which local actor an input acts as.
			 *
			 * @param array $input The input of an ability.
			 *
			 * @return int|\WP_Error The user ID of the actor, or an error.
			 */
			public static function actor_id( $input ) {
				return self::get_actor_id( $input );
			}
		};
	}

	/**
	 * Reset the actor mode.
	 */
	public function tear_down() {
		\delete_option( 'activitypub_actor_mode' );
		\remove_filter( 'activitypub_user_can_act_as_blog', '__return_true' );
		parent::tear_down();
	}

	/**
	 * Without a user ID, an author acts as themselves.
	 *
	 * @covers ::get_actor_id
	 */
	public function test_default_is_the_current_user() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\wp_set_current_user( $user_id );

		$this->assertSame( $user_id, $this->abilities::actor_id( array() ) );
	}

	/**
	 * Without a user ID and without a profile of their own, an administrator acts as the blog.
	 *
	 * @covers ::get_actor_id
	 */
	public function test_default_falls_back_to_the_blog() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_BLOG_MODE );
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( Actors::BLOG_USER_ID, $this->abilities::actor_id( array() ) );
	}

	/**
	 * Without a user ID and without a profile of their own, an author who may not act as the blog acts as nobody.
	 *
	 * @covers ::get_actor_id
	 */
	public function test_default_does_not_give_the_blog_to_everyone() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_BLOG_MODE );
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$result = $this->abilities::actor_id( array() );

		$this->assertWPError( $result );
		$this->assertSame( 'activitypub_no_actor', $result->get_error_code() );
	}

	/**
	 * Logged out, the current user ID is `0`, which is not taken for the blog.
	 *
	 * @covers ::get_actor_id
	 */
	public function test_logged_out_is_not_the_blog() {
		\wp_set_current_user( 0 );

		foreach ( array( array(), array( 'user_id' => 0 ) ) as $input ) {
			$this->assertWPError( $this->abilities::actor_id( $input ) );
		}
	}

	/**
	 * Nobody acts as another author, an administrator included.
	 *
	 * @covers ::get_actor_id
	 */
	public function test_nobody_acts_as_another_author() {
		$other_id = self::factory()->user->create( array( 'role' => 'author' ) );

		foreach ( array( 'author', 'administrator' ) as $role ) {
			$user_id = self::factory()->user->create( array( 'role' => $role ) );
			\wp_set_current_user( $user_id );

			$result = $this->abilities::actor_id( array( 'user_id' => $other_id ) );
			$this->assertWPError( $result, $role );
			$this->assertSame( 'activitypub_forbidden', $result->get_error_code(), $role );

			$this->assertSame( $user_id, $this->abilities::actor_id( array( 'user_id' => $user_id ) ), $role );
		}
	}

	/**
	 * The blog is acted as by who `user_can_act_as_blog()` allows.
	 *
	 * @covers ::get_actor_id
	 */
	public function test_the_blog_needs_the_right_to_act_as_it() {
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$result = $this->abilities::actor_id( array( 'user_id' => 0 ) );
		$this->assertWPError( $result );
		$this->assertSame( 'activitypub_forbidden', $result->get_error_code() );

		\add_filter( 'activitypub_user_can_act_as_blog', '__return_true' );
		$this->assertSame( Actors::BLOG_USER_ID, $this->abilities::actor_id( array( 'user_id' => 0 ) ) );
	}

	/**
	 * A user ID that is not the current user is refused, whether it exists or not.
	 *
	 * @covers ::get_actor_id
	 */
	public function test_unknown_user_ids() {
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		// `-1` is not read as user 1.
		foreach ( array( 99999, -1 ) as $user_id ) {
			$result = $this->abilities::actor_id( array( 'user_id' => $user_id ) );
			$this->assertSame( 'activitypub_forbidden', $result->get_error_code() );
		}
	}

	/**
	 * An actor the site has turned off is refused after the permission check.
	 *
	 * @covers ::get_actor_id
	 */
	public function test_a_disabled_actor_is_invalid() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$result = $this->abilities::actor_id( array( 'user_id' => 0 ) );
		$this->assertSame( 'activitypub_invalid_user_id', $result->get_error_code() );
	}
}
