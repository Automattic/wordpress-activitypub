<?php
/**
 * Test the registration of the abilities.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

/**
 * Test the registration of the abilities.
 *
 * @coversDefaultClass \Activitypub\Abilities
 */
class Test_Abilities extends \WP_UnitTestCase {

	/**
	 * Skip on WordPress versions without the Abilities API.
	 */
	public function set_up() {
		parent::set_up();

		if ( ! \function_exists( 'wp_get_abilities' ) ) {
			$this->markTestSkipped( 'The Abilities API is not available in this WordPress version.' );
		}
	}

	/**
	 * The abilities of the plugin.
	 *
	 * @return \WP_Ability[] The abilities.
	 */
	private function get_abilities() {
		return \array_filter(
			\wp_get_abilities(),
			static function ( $ability ) {
				return 0 === \strpos( $ability->get_name(), 'activitypub/' );
			}
		);
	}

	/**
	 * An input that has every required value.
	 *
	 * @param \WP_Ability $ability The ability.
	 *
	 * @return array The input.
	 */
	private function get_input( $ability ) {
		$input = array();

		foreach ( $ability->get_input_schema()['required'] ?? array() as $name ) {
			$input[ $name ] = 'https://remote.example/users/alice';
		}

		return $input;
	}

	/**
	 * The plugin registers its abilities.
	 *
	 * @covers ::register_abilities
	 * @covers ::register_categories
	 */
	public function test_abilities_are_registered() {
		$names = \array_keys( $this->get_abilities() );
		\sort( $names );

		$this->assertSame( array( 'activitypub/follow', 'activitypub/get-following', 'activitypub/get-profile', 'activitypub/unfollow' ), $names );
	}

	/**
	 * Every ability says what it takes, what it does and where it belongs.
	 *
	 * @covers ::register_abilities
	 * @covers ::register_categories
	 */
	public function test_every_ability_is_described() {
		foreach ( $this->get_abilities() as $name => $ability ) {
			$input_schema = $ability->get_input_schema();
			$annotations  = $ability->get_meta_item( 'annotations', array() );

			$this->assertTrue( \wp_has_ability_category( $ability->get_category() ), $name );
			$this->assertFalse( $input_schema['additionalProperties'], $name );
			$this->assertArrayHasKey( 'user_id', $input_schema['properties'], $name );
			$this->assertNotEmpty( $ability->get_output_schema(), $name );
			$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ), $name );
			$this->assertTrue( $ability->get_meta_item( 'public' ), $name );

			foreach ( array( 'readonly', 'destructive', 'idempotent' ) as $annotation ) {
				$this->assertIsBool( $annotations[ $annotation ] ?? null, \sprintf( '%s: %s', $name, $annotation ) );
			}
		}
	}

	/**
	 * No ability runs for a visitor or for a user without the `activitypub` capability.
	 *
	 * @covers ::register_abilities
	 */
	public function test_every_ability_needs_the_capability() {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		foreach ( $this->get_abilities() as $name => $ability ) {
			foreach ( array( 0, $subscriber ) as $user_id ) {
				\wp_set_current_user( $user_id );

				$result = $ability->execute( $this->get_input( $ability ) );

				$this->assertWPError( $result, $name );
				$this->assertSame( 'ability_invalid_permissions', $result->get_error_code(), $name );
			}
		}
	}

	/**
	 * No ability lets an author act as another author or as the blog, or an administrator as another author.
	 *
	 * @covers ::register_abilities
	 */
	public function test_no_ability_acts_as_someone_else() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
		\update_option( 'activitypub_following_ui', '1' );

		$other_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		foreach ( $this->get_abilities() as $name => $ability ) {
			foreach ( array( $other_id, 0 ) as $user_id ) {
				$result = $ability->execute( \array_merge( $this->get_input( $ability ), array( 'user_id' => $user_id ) ) );

				$this->assertWPError( $result, $name );
				$this->assertSame( 'activitypub_forbidden', $result->get_error_code(), $name );
			}
		}

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		foreach ( $this->get_abilities() as $name => $ability ) {
			$result = $ability->execute( \array_merge( $this->get_input( $ability ), array( 'user_id' => $other_id ) ) );

			$this->assertWPError( $result, $name );
			$this->assertSame( 'activitypub_forbidden', $result->get_error_code(), $name );
		}

		\delete_option( 'activitypub_actor_mode' );
		\delete_option( 'activitypub_following_ui' );
	}
}
