<?php
/**
 * Unit tests for the Activitypub Following collection.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Collection;

use Activitypub\Collection\Following;
use Activitypub\Collection\Outbox;
use Activitypub\Collection\Remote_Actors;
use Activitypub\Handler\Accept;
use Activitypub\Tests\Uri_Test_Cases;

use function Activitypub\follow;

/**
 * Class Test_Following
 *
 * @coversDefaultClass \Activitypub\Collection\Following
 */
class Test_Following extends \WP_UnitTestCase {
	use Uri_Test_Cases;

	/**
	 * Test the accept() method with a valid follow request.
	 *
	 * @covers ::accept
	 */
	public function test_accept_valid_follow_request() {
		// Create a test post (remote actor).
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Test Remote Actor',
				'post_status' => 'publish',
				'post_type'   => Remote_Actors::POST_TYPE,
			)
		);

		$user_id = 1; // WordPress default user.

		// First, create a pending follow request.
		\add_post_meta( $post_id, Following::PENDING_META_KEY, $user_id );

		\clean_post_cache( $post_id );

		// Verify the pending request exists.
		$pending_followers = \get_post_meta( $post_id, Following::PENDING_META_KEY, false );
		$this->assertContains( (string) $user_id, $pending_followers );

		// Accept the follow request.
		$result = Following::accept( $post_id, $user_id );

		// Verify the result is a WP_Post object.
		$this->assertInstanceOf( '\WP_Post', $result );
		$this->assertEquals( $post_id, $result->ID );

		// Verify the user is now in the following list.
		$following = \get_post_meta( $post_id, Following::FOLLOWING_META_KEY, false );
		$this->assertContains( (string) $user_id, $following );

		// Verify the user is removed from pending list.
		$pending_followers = \get_post_meta( $post_id, Following::PENDING_META_KEY, false );
		$this->assertNotContains( (string) $user_id, $pending_followers );
	}

	/**
	 * Tests accept method with non-existent post.
	 *
	 * @covers ::accept
	 */
	public function test_accept_non_existent_post() {
		$non_existent_post_id = 99999;
		$user_id              = 1;

		$result = Following::accept( $non_existent_post_id, $user_id );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_remote_actor_not_found', $result->get_error_code() );
		$this->assertEquals( 'Remote actor not found', $result->get_error_message() );
	}

	/**
	 * Tests accept method with non-existent follow request.
	 *
	 * @covers ::accept
	 */
	public function test_accept_non_existent_follow_request() {
		// Create a test post (remote actor).
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Test Remote Actor',
				'post_status' => 'publish',
				'post_type'   => Remote_Actors::POST_TYPE,
			)
		);

		$user_id = 1;

		// Try to accept a follow request that doesn't exist.
		$result = Following::accept( $post_id, $user_id );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_following_not_found', $result->get_error_code() );
		$this->assertEquals( 'Follow request not found', $result->get_error_message() );
	}

	/**
	 * Tests accept method with empty pending followers array.
	 *
	 * @covers ::accept
	 */
	public function test_accept_empty_pending_followers() {
		// Create a test post (remote actor).
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Test Remote Actor',
				'post_status' => 'publish',
				'post_type'   => Remote_Actors::POST_TYPE,
			)
		);

		$user_id = 1;

		// Add an empty array to pending meta (simulating no pending followers).
		\add_post_meta( $post_id, Following::PENDING_META_KEY, array() );

		// Try to accept a follow request.
		$result = Following::accept( $post_id, $user_id );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_following_not_found', $result->get_error_code() );
		$this->assertEquals( 'Follow request not found', $result->get_error_message() );
	}

	/**
	 * Tests accept method with different user ID than pending request.
	 *
	 * @covers ::accept
	 */
	public function test_accept_different_user_id() {
		// Create a test post (remote actor).
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Test Remote Actor',
				'post_status' => 'publish',
				'post_type'   => Remote_Actors::POST_TYPE,
			)
		);

		$pending_user_id   = 1;
		$different_user_id = 2;

		// Add a pending follow request for user 1.
		\add_post_meta( $post_id, Following::PENDING_META_KEY, $pending_user_id );

		// Try to accept with user 2.
		$result = Following::accept( $post_id, $different_user_id );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_following_not_found', $result->get_error_code() );
		$this->assertEquals( 'Follow request not found', $result->get_error_message() );

		// Verify the original pending request is still there.
		$pending_followers = \get_post_meta( $post_id, Following::PENDING_META_KEY, false );
		$this->assertContains( (string) $pending_user_id, $pending_followers );
	}

	/**
	 * Tests accept method with WP_Post object instead of post ID.
	 *
	 * @covers ::accept
	 */
	public function test_accept_with_post_object() {
		// Create a test post (remote actor).
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Test Remote Actor',
				'post_status' => 'publish',
				'post_type'   => Remote_Actors::POST_TYPE,
			)
		);

		$post    = \get_post( $post_id );
		$user_id = 1;

		// Add a pending follow request.
		\add_post_meta( $post_id, Following::PENDING_META_KEY, $user_id );

		// Accept using the post object.
		$result = Following::accept( $post, $user_id );

		// Verify the result is a WP_Post object.
		$this->assertInstanceOf( '\WP_Post', $result );
		$this->assertEquals( $post_id, $result->ID );

		// Verify the user is now in the following list.
		$following = \get_post_meta( $post_id, Following::FOLLOWING_META_KEY, false );
		$this->assertContains( (string) $user_id, $following );
	}

	/**
	 * Tests accept method with multiple pending requests.
	 *
	 * @covers ::accept
	 */
	public function test_accept_with_multiple_pending_requests() {
		// Create a test post (remote actor).
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Test Remote Actor',
				'post_status' => 'publish',
				'post_type'   => Remote_Actors::POST_TYPE,
			)
		);

		$user_id_1 = 1;
		$user_id_2 = 2;

		// Add multiple pending follow requests.
		\add_post_meta( $post_id, Following::PENDING_META_KEY, $user_id_1 );
		\add_post_meta( $post_id, Following::PENDING_META_KEY, $user_id_2 );

		// Accept only user 1's request.
		$result = Following::accept( $post_id, $user_id_1 );

		// Verify the result is a WP_Post object.
		$this->assertInstanceOf( '\WP_Post', $result );

		// Verify user 1 is now in the following list.
		$following = \get_post_meta( $post_id, Following::FOLLOWING_META_KEY, false );
		$this->assertContains( (string) $user_id_1, $following );

		// Verify user 1 is removed from pending list.
		$pending_followers = \get_post_meta( $post_id, Following::PENDING_META_KEY, false );
		$this->assertNotContains( (string) $user_id_1, $pending_followers );

		// Verify user 2 is still in pending list.
		$this->assertContains( (string) $user_id_2, $pending_followers );
	}

	/**
	 * Tests accept method with non-array pending meta value.
	 *
	 * @covers ::accept
	 */
	public function test_accept_with_non_array_pending_meta() {
		// Create a test post (remote actor).
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Test Remote Actor',
				'post_status' => 'publish',
				'post_type'   => Remote_Actors::POST_TYPE,
			)
		);

		$user_id = 1;

		// Add a non-array value to pending meta (simulating corrupted data).
		\update_post_meta( $post_id, Following::PENDING_META_KEY, 'invalid_value' );

		// Try to accept a follow request.
		$result = Following::accept( $post_id, $user_id );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_following_not_found', $result->get_error_code() );
		$this->assertEquals( 'Follow request not found', $result->get_error_message() );
	}

	/**
	 * Test follow returns existing outbox activity when already following.
	 *
	 * @covers ::follow
	 */
	public function test_follow_returns_existing_activity_when_already_following() {
		\add_filter( 'activitypub_pre_http_get_remote_object', array( $this, 'mock_remote_actor' ), 10, 2 );

		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );

		// First follow creates the relationship and outbox activity.
		$first_result = follow( 'https://example.com/actor/1', $user_id );
		$this->assertIsInt( $first_result, 'First follow should return an outbox activity ID' );

		// Second follow should return the same outbox activity ID.
		$second_result = follow( 'https://example.com/actor/1', $user_id );
		$this->assertIsInt( $second_result, 'Second follow should return an outbox activity ID' );
		$this->assertEquals( $first_result, $second_result, 'Should return the same outbox activity ID' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', array( $this, 'mock_remote_actor' ) );
	}

	/**
	 * Test follow returns error when metadata exists but outbox activity is missing.
	 *
	 * @covers ::follow
	 */
	public function test_follow_returns_error_on_inconsistent_state() {
		// Create a remote actor post.
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Test Remote Actor',
				'post_status' => 'publish',
				'post_type'   => Remote_Actors::POST_TYPE,
			)
		);

		// Manually add metadata to simulate following without an outbox activity.
		\add_post_meta( $post_id, Following::PENDING_META_KEY, '1' );

		// Attempt to follow should return an error due to inconsistent state.
		$result = Following::follow( $post_id, 1 );

		$this->assertWPError( $result, 'Should return WP_Error for inconsistent state' );
		$this->assertEquals( 'activitypub_already_following', $result->get_error_code() );
	}

	/**
	 * Test unfollow removes user from following list.
	 *
	 * @covers ::unfollow
	 */
	public function test_unfollow_removes_user() {
		// Create a test post (remote actor).
		$post_id = self::factory()->post->create(
			array(
				'guid'        => 'https://example.com/users/unfollow-test',
				'post_title'  => 'Test Remote Actor',
				'post_status' => 'publish',
				'post_type'   => Remote_Actors::POST_TYPE,
			)
		);

		$user_id = self::factory()->user->create();
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );

		// Use global follow() function to add a follow request.
		$remote_actor_url = \get_post( $post_id )->guid;
		$follow_outbox_id = follow( $remote_actor_url, $user_id );
		// Publish the Follow outbox item so unfollow's meta query (which defaults to publish-only) can find it.
		\wp_publish_post( $follow_outbox_id );
		\clean_post_cache( $post_id );

		// Verify user is in following list (pending or following).
		$following = \get_post_meta( $post_id, Following::FOLLOWING_META_KEY, false );
		$pending   = \get_post_meta( $post_id, Following::PENDING_META_KEY, false );
		$this->assertTrue( in_array( (string) $user_id, $following, true ) || in_array( (string) $user_id, $pending, true ) );

		// Remove following.
		$result = Following::unfollow( $post_id, $user_id );

		\clean_post_cache( $post_id );

		// Should return the ID of the newly created Undo outbox item.
		$this->assertIsInt( $result );
		$this->assertGreaterThan( 0, $result );
		$this->assertSame( 'Undo', \get_post_meta( $result, '_activitypub_activity_type', true ) );

		// User should no longer be in following list.
		$following = \get_post_meta( $post_id, Following::FOLLOWING_META_KEY, false );
		$pending   = \get_post_meta( $post_id, Following::PENDING_META_KEY, false );

		$this->assertNotContains( (string) $user_id, $following );
		$this->assertNotContains( (string) $user_id, $pending );
	}

	/**
	 * Blocking a remote actor removes it from the following collection.
	 *
	 * @covers ::remove_blocked_actors
	 */
	public function test_remove_blocked_actor_removes_remote_following() {
		$actor_uri       = 'https://remote.example/@admin';
		$remote_actor_id = Remote_Actors::upsert(
			array(
				'id'                => $actor_uri,
				'type'              => 'Person',
				'inbox'             => 'https://remote.example/inbox',
				'name'              => 'Remote Admin',
				'preferredUsername' => 'admin',
			)
		);

		$this->assertIsInt( $remote_actor_id );
		\add_post_meta( $remote_actor_id, Following::FOLLOWING_META_KEY, 1 );
		$this->assertSame( Following::ACCEPTED, Following::check_status( 1, $remote_actor_id ) );

		Following::remove_blocked_actors( $actor_uri, 'actor', 1 );

		$this->assertFalse( Following::check_status( 1, $remote_actor_id ) );
	}

	/**
	 * Tests unfollow method.
	 *
	 * @covers ::unfollow
	 */
	public function test_unfollow() {
		\add_filter( 'activitypub_pre_http_get_remote_object', array( $this, 'mock_remote_actor' ), 10, 2 );

		$user_ids = self::factory()->user->create_many( 3 );
		foreach ( $user_ids as $user_id ) {
			\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );
		}

		$outbox_item_1 = \get_post( follow( 'https://example.com/actor/1', $user_ids[0] ) );
		$outbox_item_2 = \get_post( follow( 'https://example.com/actor/1', $user_ids[1] ) );
		$outbox_item_3 = \get_post( follow( 'https://example.com/actor/1', $user_ids[2] ) );
		$outbox_item_4 = \get_post( follow( 'https://example.com/actor/1', 0 ) );

		\wp_publish_post( $outbox_item_1 );
		\wp_publish_post( $outbox_item_2 );
		\wp_publish_post( $outbox_item_3 );
		\wp_publish_post( $outbox_item_4 );

		$accept_1 = array(
			'actor'  => 'https://example.com/actor/1',
			'object' => array(
				'id'     => $outbox_item_1->guid,
				'object' => 'https://example.com/actor/1',
			),
		);
		$accept_2 = array(
			'actor'  => 'https://example.com/actor/1',
			'object' => array(
				'id'     => $outbox_item_2->guid,
				'object' => 'https://example.com/actor/1',
			),
		);
		$accept_3 = array(
			'actor'  => 'https://example.com/actor/1',
			'object' => array(
				'id'     => $outbox_item_3->guid,
				'object' => 'https://example.com/actor/1',
			),
		);
		$accept_4 = array(
			'actor'  => 'https://example.com/actor/1',
			'object' => array(
				'id'     => $outbox_item_4->guid,
				'object' => 'https://example.com/actor/1',
			),
		);
		Accept::handle_accept( $accept_1, $user_ids[0] );
		Accept::handle_accept( $accept_2, $user_ids[1] );
		Accept::handle_accept( $accept_3, $user_ids[2] );
		Accept::handle_accept( $accept_4, 0 );

		// User 1 follows https://example.com/actor/1.
		$following = Following::query( $user_ids[0] );
		$this->assertCount( 1, $following['following'] );
		$this->assertSame( 1, $following['total'] );

		// User 3 unfollows https://example.com/actor/1.
		Following::unfollow( Remote_Actors::get_by_uri( 'https://example.com/actor/1' ), $user_ids[2] );

		// User 3 unfollows https://example.com/actor/1.
		Following::unfollow( Remote_Actors::get_by_uri( 'https://example.com/actor/1' ), 0 );

		$following = Following::query( 0 );
		$this->assertCount( 0, $following['following'] );
		$this->assertSame( 0, $following['total'] );

		// User 1 still follows https://example.com/actor/1.
		$posts = get_posts(
			array(
				'post_type'   => 'ap_outbox',
				'post_status' => 'any',
				'author'      => $user_ids[2],
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => '_activitypub_object_id',
						'value' => 'https://example.com/actor/1',
					),
					array(
						'key'   => '_activitypub_activity_type',
						'value' => 'Undo',
					),
				),
			)
		);

		// There should be an Undo post for user 3.
		$this->assertCount( 1, $posts );
	}

	/**
	 * Test get_follower_ids method.
	 *
	 * @covers ::get_follower_ids
	 */
	public function test_get_follower_ids() {
		\add_filter( 'activitypub_pre_http_get_remote_object', array( $this, 'mock_remote_actor' ), 10, 2 );

		// Create a remote actor by fetching (which will use the mock).
		$remote_actor = Remote_Actors::fetch_by_uri( 'https://example.com/actor/1' );
		$this->assertNotWPError( $remote_actor );

		// Test with no followers.
		$user_ids = Following::get_follower_ids( 'https://example.com/actor/1' );
		$this->assertIsArray( $user_ids );
		$this->assertEmpty( $user_ids );

		// Add some followers.
		$user_id_1 = 1;
		$user_id_2 = 2;
		$user_id_3 = 3;

		\add_post_meta( $remote_actor->ID, Following::FOLLOWING_META_KEY, $user_id_1 );
		\add_post_meta( $remote_actor->ID, Following::FOLLOWING_META_KEY, $user_id_2 );
		\add_post_meta( $remote_actor->ID, Following::FOLLOWING_META_KEY, $user_id_3 );

		// Get user IDs.
		$user_ids = Following::get_follower_ids( 'https://example.com/actor/1' );
		$this->assertIsArray( $user_ids );
		$this->assertCount( 3, $user_ids );
		$this->assertContains( $user_id_1, $user_ids );
		$this->assertContains( $user_id_2, $user_ids );
		$this->assertContains( $user_id_3, $user_ids );

		// Test with non-existent actor URL.
		$user_ids = Following::get_follower_ids( 'https://example.com/actor/nonexistent' );
		$this->assertIsArray( $user_ids );
		$this->assertEmpty( $user_ids );

		\remove_filter( 'activitypub_pre_http_get_remote_object', array( $this, 'mock_remote_actor' ) );
	}

	/**
	 * Mock remote actor.
	 *
	 * @param array  $response The response.
	 * @param string $url      The URL.
	 *
	 * @return array
	 */
	public function mock_remote_actor( $response, $url ) {
		if ( 'https://example.com/actor/1' === $url ) {
			$response = array(
				'id'                => $url,
				'type'              => 'Person',
				'preferredUsername' => 'john',
				'url'               => $url,
				'name'              => 'John Doe',
				'inbox'             => 'https://example.com/inbox',
			);
		}

		return $response;
	}

	/**
	 * Test that follow and unfollow only use the Follow of the exact actor.
	 *
	 * @covers ::follow
	 * @covers ::unfollow
	 * @dataProvider lookalike_uri_provider
	 *
	 * @param string $stored    The ID of another followed actor.
	 * @param string $requested The ID of this actor.
	 */
	public function test_follow_and_unfollow_match_exact_actor( $stored, $requested ) {
		$user_id = self::factory()->user->create();
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );

		$actor_id = Remote_Actors::create( $this->actor_for_uri( $requested ) );
		$other_id = Remote_Actors::create( $this->actor_for_uri( 'https://example.com/uri-test/other' ) );

		// The Follow of the other actor is the newer one, and it is stored under the lookalike ID.
		$follow_id = Following::follow( $actor_id, $user_id );
		$this->assertIsInt( $follow_id );
		$other_follow_id = Following::follow( $other_id, $user_id );
		$this->assertIsInt( $other_follow_id );
		\update_post_meta( $other_follow_id, '_activitypub_object_id', $stored );
		\wp_update_post(
			array(
				'ID'            => $other_follow_id,
				'post_date'     => \gmdate( 'Y-m-d H:i:s', \time() + HOUR_IN_SECONDS ),
				'post_date_gmt' => \gmdate( 'Y-m-d H:i:s', \time() + HOUR_IN_SECONDS ),
			)
		);

		// Following again returns the existing Follow.
		$this->assertSame( $follow_id, Following::follow( $actor_id, $user_id ) );

		// Unfollowing undoes that Follow.
		$undo_id = Following::unfollow( $actor_id, $user_id );
		$this->assertIsInt( $undo_id );
		$undo = \json_decode( \get_post( $undo_id )->post_content, true );
		$this->assertStringEndsWith( 'p=' . $follow_id, $undo['object']['id'] );
	}

	/**
	 * The Follow carries the actor's ID, not its escaped guid.
	 *
	 * @covers ::follow
	 */
	public function test_follow_sends_unescaped_actor_id() {
		$uri     = 'https://example.com/uri-test/?a=1&b=2';
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );

		$post_id = Remote_Actors::create( $this->actor_for_uri( $uri ) );
		$this->with_rewritten_guid(
			function () use ( $post_id, $uri ): void {
				Remote_Actors::update( $post_id, $this->actor_for_uri( $uri ) );
			}
		);

		$outbox_id = Following::follow( $post_id, $user_id );
		$this->assertIsInt( $outbox_id );

		$activity = \json_decode( \get_post_field( 'post_content', $outbox_id ), true );
		$this->assertSame( $uri, $activity['object'] );
		$this->assertSame( $uri, \get_post_meta( $outbox_id, '_activitypub_object_id', true ) );
	}

	/**
	 * The Follow carries the actor's ID when the actor was last updated in wp-admin.
	 *
	 * @covers ::follow
	 */
	public function test_follow_sends_unescaped_actor_id_after_update_in_admin() {
		$uri     = "https://example.com/uri-test/o'brien?a=1&b=2";
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );

		$actor   = $this->actor_for_uri( $uri );
		$post_id = Remote_Actors::create( $actor );
		$this->with_admin_guid_filters(
			static function () use ( $post_id, $actor ): void {
				Remote_Actors::update( $post_id, $actor );
			}
		);

		$outbox_id = Following::follow( $post_id, $user_id );
		$this->assertIsInt( $outbox_id );

		$activity = \json_decode( \get_post_field( 'post_content', $outbox_id ), true );
		$this->assertSame( $uri, $activity['object'] );
		$this->assertSame( $uri, \get_post_meta( $outbox_id, '_activitypub_object_id', true ) );
		$this->assertSame( $outbox_id, Following::follow( $post_id, $user_id ), 'Following again must find the existing Follow.' );
	}

	/**
	 * A Follow sent before the ID was unescaped, with the escaped guid as object, is still found.
	 *
	 * @covers ::follow
	 */
	public function test_follow_finds_follow_sent_with_escaped_id() {
		$uri     = 'https://example.com/uri-test/?a=1&b=2';
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );

		$post_id = Remote_Actors::create( $this->actor_for_uri( $uri ) );
		$this->with_rewritten_guid(
			function () use ( $post_id, $uri ): void {
				Remote_Actors::update( $post_id, $this->actor_for_uri( $uri ) );
			}
		);
		\add_post_meta( $post_id, Following::PENDING_META_KEY, (string) $user_id );

		$old_follow = self::factory()->post->create(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				'post_author' => $user_id,
				'meta_input'  => array(
					'_activitypub_object_id'     => \get_post_field( 'guid', $post_id, 'raw' ),
					'_activitypub_activity_type' => 'Follow',
				),
			)
		);

		$this->assertSame( $old_follow, Following::follow( $post_id, $user_id ) );
	}

	/**
	 * Data provider for the methods that change follow state.
	 *
	 * @return array[]
	 */
	public function follow_state_method_provider() {
		return array(
			'follow'   => array( 'follow' ),
			'accept'   => array( 'accept' ),
			'reject'   => array( 'reject' ),
			'unfollow' => array( 'unfollow' ),
		);
	}

	/**
	 * Follow state is only changed on a cached remote actor, not on any other post.
	 *
	 * @dataProvider follow_state_method_provider
	 * @covers ::follow
	 * @covers ::accept
	 * @covers ::reject
	 * @covers ::unfollow
	 *
	 * @param string $method The Following method.
	 */
	public function test_follow_state_only_on_remote_actors( $method ) {
		$user_id = self::factory()->user->create();
		$post_id = self::factory()->post->create( array( 'post_status' => 'private' ) );

		$result = Following::$method( $post_id, $user_id );

		$this->assertWPError( $result );
		$this->assertSame( 'activitypub_remote_actor_not_found', $result->get_error_code() );
		$this->assertEmpty( \get_post_meta( $post_id, Following::PENDING_META_KEY, false ) );
		$this->assertEmpty( \get_post_meta( $post_id, Following::FOLLOWING_META_KEY, false ) );
	}

	/**
	 * A post that does not exist is not found, even with a remote actor as the global post.
	 *
	 * @dataProvider follow_state_method_provider
	 * @covers ::follow
	 * @covers ::accept
	 * @covers ::reject
	 * @covers ::unfollow
	 *
	 * @param string $method The Following method.
	 */
	public function test_follow_state_ignores_global_post( $method ) {
		$user_id         = self::factory()->user->create();
		$GLOBALS['post'] = self::factory()->post->create_and_get( array( 'post_type' => Remote_Actors::POST_TYPE ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$result = Following::$method( 999999, $user_id );
		unset( $GLOBALS['post'] );

		$this->assertWPError( $result );
		$this->assertSame( 'activitypub_remote_actor_not_found', $result->get_error_code() );
	}

	/**
	 * Test that get_by_authority() only returns actors whose inbox is on the host of the authority.
	 *
	 * @covers ::get_by_authority
	 */
	public function test_get_by_authority_matches_the_host_of_the_inbox() {
		// Inbox of the actor, and whether it is on `foo.example`.
		$inboxes = array(
			'https://foo.example/inbox'                   => true,
			'https://FOO.example/users/b/inbox'           => true,
			'https://foo.example:8443/inbox'              => true,
			'https://foo.examples.example/inbox'          => false,
			'https://foo.example.other.example/inbox'     => false,
			'https://other.example/https://foo.example/c' => false,
			'https://foo.example@other.example/inbox'     => false,
			'https://foó.example/inbox'                   => false,
		);

		$expected = array();
		foreach ( $inboxes as $inbox => $matches ) {
			$post_id = self::factory()->post->create(
				array(
					'post_type'   => Remote_Actors::POST_TYPE,
					'post_status' => 'publish',
				)
			);
			\add_post_meta( $post_id, '_activitypub_inbox', $inbox );
			\add_post_meta( $post_id, Following::FOLLOWING_META_KEY, 1 );
			\add_post_meta( $post_id, Following::PENDING_META_KEY, 2 );

			if ( $matches ) {
				$expected[] = $post_id;
			}
		}

		foreach ( array( array( 1, Following::FOLLOWING_META_KEY ), array( 2, Following::PENDING_META_KEY ) ) as list( $user_id, $state ) ) {
			$found = \wp_list_pluck( Following::get_by_authority( $user_id, 'https://foo.example', $state ), 'ID' );
			\sort( $found );

			$this->assertSame( $expected, $found, $state );
		}
	}
}
