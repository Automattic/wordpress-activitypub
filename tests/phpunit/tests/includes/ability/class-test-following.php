<?php
/**
 * Test Following abilities.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Ability;

use Activitypub\Collection\Following;
use Activitypub\Collection\Outbox;
use Activitypub\Collection\Remote_Actors;

/**
 * Test Following abilities.
 *
 * @coversDefaultClass \Activitypub\Ability\Following
 */
class Test_Following extends \WP_UnitTestCase {

	/**
	 * Turn the Following feature on and act as an author.
	 */
	public function set_up() {
		parent::set_up();

		if ( ! \function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API is not available in this WordPress version.' );
		}

		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
		\update_option( 'activitypub_following_ui', '1' );
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
	}

	/**
	 * Reset the options.
	 */
	public function tear_down() {
		\delete_option( 'activitypub_actor_mode' );
		\delete_option( 'activitypub_following_ui' );
		\remove_filter( 'activitypub_pre_http_get_remote_object', array( $this, 'remote_actor' ) );
		parent::tear_down();
	}

	/**
	 * Answer the request for the remote account.
	 *
	 * @return array The remote account.
	 */
	public function remote_actor() {
		return array(
			'id'                => 'https://remote.example/users/alice',
			'type'              => 'Person',
			'name'              => 'Alice',
			'preferredUsername' => 'alice',
			'inbox'             => 'https://remote.example/users/alice/inbox',
		);
	}

	/**
	 * Run an ability the way every caller does.
	 *
	 * @param string $name  The name of the ability.
	 * @param array  $input The input.
	 *
	 * @return mixed|\WP_Error The result.
	 */
	private function run_ability( $name, $input = null ) {
		return \wp_get_ability( $name )->execute( $input );
	}

	/**
	 * The list works without any input and is empty for a new author.
	 *
	 * @covers ::get_abilities
	 */
	public function test_get_following_without_input() {
		$result = $this->run_ability( 'activitypub/get-following' );

		$this->assertSame(
			array(
				'following' => array(),
				'total'     => 0,
			),
			$result
		);
	}

	/**
	 * An administrator reads the list of the blog.
	 *
	 * @covers ::get_abilities
	 */
	public function test_get_following_of_the_blog() {
		$result = $this->run_ability( 'activitypub/get-following', array( 'user_id' => 0 ) );
		$this->assertSame( 'activitypub_forbidden', $result->get_error_code() );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$result = $this->run_ability( 'activitypub/get-following', array( 'user_id' => 0 ) );
		$this->assertSame( array( 'following', 'total' ), \array_keys( $result ) );
	}

	/**
	 * A follow creates an outbox item of the current user and is pending.
	 *
	 * @covers ::get_abilities
	 */
	public function test_follow() {
		\add_filter( 'activitypub_pre_http_get_remote_object', array( $this, 'remote_actor' ) );

		$result = $this->run_ability( 'activitypub/follow', array( 'actor' => 'https://remote.example/users/alice' ) );

		$this->assertSame( 'pending', $result['status'] );
		$this->assertSame( Outbox::POST_TYPE, \get_post_type( $result['outbox_item_id'] ) );
		$this->assertSame( \get_current_user_id(), (int) \get_post( $result['outbox_item_id'] )->post_author );
		$this->assertSame(
			array(
				'id'   => 'https://remote.example/users/alice',
				'name' => 'Alice',
			),
			$result['actor']
		);
	}

	/**
	 * An account is followed and unfollowed by its handle, without knowing its address.
	 *
	 * @covers ::get_abilities
	 */
	public function test_follow_and_unfollow_by_handle() {
		$webfinger = static function ( $response, $args, $url ) {
			if ( false === \strpos( $url, 'https://remote.example/.well-known/webfinger' ) ) {
				return $response;
			}

			return array(
				'response' => array( 'code' => 200 ),
				'headers'  => array( 'content-type' => 'application/jrd+json' ),
				'body'     => \wp_json_encode(
					array(
						'subject' => 'acct:alice@remote.example',
						'links'   => array(
							array(
								'rel'  => 'self',
								'type' => 'application/activity+json',
								'href' => 'https://remote.example/users/alice',
							),
						),
					)
				),
			);
		};
		\add_filter( 'pre_http_request', $webfinger, 10, 3 );
		\add_filter( 'activitypub_pre_http_get_remote_object', array( $this, 'remote_actor' ) );

		$input  = array( 'actor' => 'alice@remote.example' );
		$result = $this->run_ability( 'activitypub/follow', $input );

		$this->assertNotWPError( $result );
		$this->assertSame( 'https://remote.example/users/alice', $result['actor']['id'] );
		$this->assertSame( 1, $this->run_ability( 'activitypub/get-following' )['total'] );

		$this->assertSame( array( 'success' => true ), $this->run_ability( 'activitypub/unfollow', $input ) );
		$this->assertSame( 0, $this->run_ability( 'activitypub/get-following' )['total'] );

		\remove_filter( 'pre_http_request', $webfinger, 10 );
	}

	/**
	 * A follow shows up in the list right away, and both say whether the other server accepted it.
	 *
	 * @covers ::get_abilities
	 */
	public function test_follow_and_list_tell_the_state() {
		\add_filter( 'activitypub_pre_http_get_remote_object', array( $this, 'remote_actor' ) );

		$input = array( 'actor' => 'https://remote.example/users/alice' );
		$this->run_ability( 'activitypub/follow', $input );

		$list = $this->run_ability( 'activitypub/get-following' );
		$this->assertNotWPError( $list );
		$this->assertSame( 1, $list['total'] );
		$this->assertSame( 'https://remote.example/users/alice', $list['following'][0]['id'] );
		$this->assertSame( 'pending', $list['following'][0]['status'] );

		Following::accept( Remote_Actors::get_by_uri( 'https://remote.example/users/alice' ), \get_current_user_id() );

		$this->assertSame( 'accepted', $this->run_ability( 'activitypub/follow', $input )['status'] );
		$this->assertSame( 'accepted', $this->run_ability( 'activitypub/get-following' )['following'][0]['status'] );
	}

	/**
	 * An unfollow removes the account from the list, and fails when the account is not followed.
	 *
	 * @covers ::get_abilities
	 */
	public function test_unfollow() {
		$input = array( 'actor' => 'https://remote.example/users/alice' );

		// An account the site does not know is not followed, and is not requested to find that out.
		$requests = 0;
		$count    = static function ( $response ) use ( &$requests ) {
			++$requests;

			return $response;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $count );

		$result = $this->run_ability( 'activitypub/unfollow', $input );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $count );

		$this->assertWPError( $result );
		$this->assertSame( 'activitypub_not_following', $result->get_error_code() );
		$this->assertSame( 0, $requests );

		\add_filter( 'activitypub_pre_http_get_remote_object', array( $this, 'remote_actor' ) );
		$this->run_ability( 'activitypub/follow', $input );

		$this->assertSame( array( 'success' => true ), $this->run_ability( 'activitypub/unfollow', $input ) );
		$this->assertSame( 0, $this->run_ability( 'activitypub/get-following' )['total'] );
	}

	/**
	 * An account whose document has other types than expected is still followed and listed.
	 *
	 * @covers ::get_abilities
	 */
	public function test_an_account_with_unexpected_types() {
		$remote_actor = function () {
			return \array_merge(
				$this->remote_actor(),
				array(
					'name'      => array( 'en' => '<b>Alice</b>' ),
					'icon'      => 'HTTPS://remote.example/alice.png',
					'followers' => array( 'https://remote.example/users/alice/followers' ),
					'following' => 'not an address',
				)
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_actor );

		$result = $this->run_ability( 'activitypub/follow', array( 'actor' => 'https://remote.example/users/alice' ) );
		$list   = $this->run_ability( 'activitypub/get-following' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_actor );

		$this->assertNotWPError( $result );
		$this->assertSame(
			array(
				'id'   => 'https://remote.example/users/alice',
				'name' => 'alice',
			),
			$result['actor']
		);

		$this->assertNotWPError( $list );
		$this->assertSame(
			array(
				'id'                => 'https://remote.example/users/alice',
				'type'              => 'Person',
				'name'              => 'alice',
				'preferredUsername' => 'alice',
				'icon'              => 'https://remote.example/alice.png',
				'status'            => 'pending',
			),
			$list['following'][0]
		);
	}

	/**
	 * A caller follows a limited number of accounts per minute.
	 *
	 * @covers ::get_abilities
	 */
	public function test_follow_is_limited() {
		\add_filter( 'activitypub_pre_http_get_remote_object', array( $this, 'remote_actor' ) );

		$limit = static function ( $limit, $bucket ) {
			return 'follow' === $bucket ? 1 : $limit;
		};
		\add_filter( 'activitypub_rate_limit', $limit, 10, 2 );

		$input = array( 'actor' => 'https://remote.example/users/alice' );
		$this->assertNotWPError( $this->run_ability( 'activitypub/follow', $input ) );

		$result = $this->run_ability( 'activitypub/follow', $input );

		\remove_filter( 'activitypub_rate_limit', $limit );

		$this->assertWPError( $result );
		$this->assertSame( 'activitypub_rate_limited', $result->get_error_code() );
		$this->assertGreaterThan( 0, $result->get_error_data()['retry_after'] );
		$this->assertLessThanOrEqual( MINUTE_IN_SECONDS, $result->get_error_data()['retry_after'] );
	}

	/**
	 * Follow and unfollow need the Following feature.
	 *
	 * @covers ::get_abilities
	 */
	public function test_follow_and_unfollow_need_the_feature() {
		\update_option( 'activitypub_following_ui', '0' );

		foreach ( array( 'activitypub/follow', 'activitypub/unfollow' ) as $name ) {
			$result = $this->run_ability( $name, array( 'actor' => 'https://remote.example/users/alice' ) );

			$this->assertWPError( $result );
			$this->assertSame( 'activitypub_following_disabled', $result->get_error_code(), $name );
		}
	}

	/**
	 * Follow and unfollow take an address or a handle, not the ID of a stored account.
	 *
	 * @covers ::get_abilities
	 */
	public function test_follow_and_unfollow_refuse_a_number() {
		foreach ( array( 'activitypub/follow', 'activitypub/unfollow' ) as $name ) {
			foreach ( array( '123', ' 123 ', '' ) as $actor ) {
				$result = $this->run_ability( $name, array( 'actor' => $actor ) );

				$this->assertWPError( $result );
				$this->assertSame( 'activitypub_invalid_actor_identifier', $result->get_error_code(), $name );
			}
		}
	}
}
