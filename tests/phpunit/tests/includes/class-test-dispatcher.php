<?php
/**
 * Test Dispatcher Class.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

use Activitypub\Activity\Activity;
use Activitypub\Collection\Actors;
use Activitypub\Collection\Followers;
use Activitypub\Collection\Outbox;
use Activitypub\Dispatcher;

use function Activitypub\is_same_domain;

/**
 * Test class for Activitypub Dispatcher.
 *
 * @coversDefaultClass \Activitypub\Dispatcher
 */
class Test_Dispatcher extends ActivityPub_Outbox_TestCase {

	/**
	 * Set up the test case.
	 */
	public function set_up() {
		parent::set_up();

		\add_filter( 'pre_get_remote_metadata_by_actor', array( $this, 'add_follower' ), 10, 2 );
	}

	/**
	 * Tear down the test case.
	 */
	public function tear_down() {
		\delete_option( 'activitypub_actor_mode' );
		\remove_filter( 'pre_get_remote_metadata_by_actor', array( $this, 'add_follower' ) );

		parent::tear_down();
	}

	/**
	 * Tests send_to_followers.
	 *
	 * @covers ::send_to_followers
	 */
	public function test_send_to_followers() {
		$post_id     = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$outbox_item = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );

		Followers::add( self::$user_id, 'https://example.org/users/username' );
		Followers::add( self::$user_id, 'https://example.com/users/username' );

		$result = Dispatcher::send_to_followers( $outbox_item->ID, 1 );

		$this->assertEquals( array( $outbox_item->ID, 1, 1 ), $result );
	}

	/**
	 * Test process_outbox.
	 *
	 * @covers ::process_outbox
	 */
	public function test_process_outbox() {
		$post_id = self::factory()->post->create( array( 'post_author' => self::$user_id ) );

		$test_callback = function ( $send, $activity ) {
			$this->assertInstanceOf( Activity::class, $activity );
			$this->assertEquals( 'Create', $activity->get_type() );

			return $send;
		};
		add_filter( 'activitypub_send_activity_to_followers', $test_callback, 10, 2 );

		$outbox_item = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );

		Dispatcher::process_outbox( $outbox_item->ID );

		$this->assertEquals( 'publish', \get_post( $outbox_item->ID )->post_status );

		\remove_filter( 'activitypub_send_activity_to_followers', $test_callback );
	}

	/**
	 * An outbox row whose stored activity cannot be read must be retired, not dereferenced.
	 *
	 * The cron worker would otherwise call Activity getters on a WP_Error and take the whole run
	 * down with it, so one unreadable row would stop every activity queued behind it.
	 *
	 * @covers ::process_outbox
	 */
	public function test_process_outbox_retires_an_unreadable_row() {
		$post_id     = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$outbox_item = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );

		// Corrupt the stored activity the way a truncated write would.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->posts, array( 'post_content' => '{not valid json' ), array( 'ID' => $outbox_item->ID ) );
		\clean_post_cache( $outbox_item->ID );

		$this->assertInstanceOf( 'WP_Error', Outbox::get_activity( $outbox_item->ID ) );

		\update_post_meta( $outbox_item->ID, '_activitypub_outbox_offset', 100 );

		Dispatcher::process_outbox( $outbox_item->ID );

		$this->assertEquals( 'publish', \get_post( $outbox_item->ID )->post_status, 'The row must not be retried.' );
		$this->assertEmpty( \get_post_meta( $outbox_item->ID, '_activitypub_outbox_offset', true ), 'The batch offset must not outlive the row.' );
	}

	/**
	 * A row that becomes unreadable between batches must be retired there too.
	 *
	 * Every stage reads the row again, so a row that goes bad after the first one would otherwise stay
	 * pending forever, with the offset of the batch it never finished.
	 *
	 * @covers ::send_to_followers
	 */
	public function test_send_to_followers_retires_an_unreadable_row() {
		$outbox_item = $this->get_unreadable_outbox_item();

		\update_post_meta( $outbox_item->ID, '_activitypub_outbox_offset', 100 );

		Dispatcher::send_to_followers( $outbox_item->ID );

		$this->assertEquals( 'publish', \get_post( $outbox_item->ID )->post_status, 'The row must not be retried.' );
		$this->assertEmpty( \get_post_meta( $outbox_item->ID, '_activitypub_outbox_offset', true ), 'The batch offset must not outlive the row.' );
	}

	/**
	 * A retry of a row that has become unreadable must retire it instead of resending it.
	 *
	 * @covers ::retry_send_to_followers
	 */
	public function test_retry_retires_an_unreadable_row() {
		$outbox_item = $this->get_unreadable_outbox_item();

		\update_post_meta( $outbox_item->ID, '_activitypub_outbox_offset', 100 );

		$transient_key = 'activitypub_retry_' . \wp_generate_password( 12, false );
		\set_transient( $transient_key, array( 'https://example.com/inbox' ), WEEK_IN_SECONDS );

		Dispatcher::retry_send_to_followers( $transient_key, $outbox_item->ID );

		$this->assertEquals( 'publish', \get_post( $outbox_item->ID )->post_status, 'The row must not be retried.' );
		$this->assertEmpty( \get_post_meta( $outbox_item->ID, '_activitypub_outbox_offset', true ), 'The batch offset must not outlive the row.' );
	}

	/**
	 * Queue an activity and corrupt its stored copy the way a truncated write would.
	 *
	 * @return \WP_Post The outbox item.
	 */
	private function get_unreadable_outbox_item() {
		$post_id     = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$outbox_item = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->posts, array( 'post_content' => '{not valid json' ), array( 'ID' => $outbox_item->ID ) );
		\clean_post_cache( $outbox_item->ID );

		return $outbox_item;
	}

	/**
	 * A retry for a row that has been deleted must not publish whatever post happens to be global.
	 *
	 * @covers ::retry_send_to_followers
	 */
	public function test_retry_does_not_publish_the_global_post() {
		$draft_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );

		$post_id     = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$outbox_item = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );
		\wp_delete_post( $outbox_item->ID, true );

		$transient_key = 'activitypub_retry_' . \wp_generate_password( 12, false );
		\set_transient( $transient_key, array( 'https://example.com/inbox' ), WEEK_IN_SECONDS );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the point of the test is what a stray global post does.
		$GLOBALS['post'] = \get_post( $draft_id );

		Dispatcher::retry_send_to_followers( $transient_key, $outbox_item->ID );

		unset( $GLOBALS['post'] );

		$this->assertEquals( 'draft', \get_post_status( $draft_id ), 'An unrelated post must not be published.' );
	}

	/**
	 * Data provider for test_send_to_inboxes.
	 *
	 * @return array
	 */
	public function data_provider_send_to_inboxes() {
		$inboxes = array( 'https://example.com/inbox1', 'https://example.com/inbox2' );

		return array(
			array( 503, 'Service Unavailable', $inboxes, $inboxes ),
			array( 404, 'Not Found', $inboxes, array() ),
		);
	}

	/**
	 * Test send_to_inboxes schedules retry for failed requests.
	 *
	 * @dataProvider data_provider_send_to_inboxes
	 * @covers ::send_to_inboxes
	 *
	 * @param int    $code HTTP response code.
	 * @param string $message HTTP response message.
	 * @param array  $inboxes Inboxes to send to.
	 * @param array  $expected Expected inboxes to be scheduled for retry.
	 *
	 * @throws \ReflectionException If the method does not exist.
	 */
	public function test_send_to_inboxes_schedules_retry( $code, $message, $inboxes, $expected ) {
		$post_id     = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$outbox_item = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );

		// Mock safe_remote_post to simulate a failed request.
		$mock_callback = function () use ( $code, $message ) {
			return new \WP_Error( $code, $message );
		};
		\add_filter( 'pre_http_request', $mock_callback, 10, 3 );

		$send_to_inboxes = new \ReflectionMethod( Dispatcher::class, 'send_to_inboxes' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$send_to_inboxes->setAccessible( true );
		}

		// Invoke the method.
		try {
			$retries = $send_to_inboxes->invoke( null, $inboxes, $outbox_item->ID ); // null for static methods.
		} catch ( \Exception $e ) {
			$this->fail( 'Invoke failed: ' . $e->getMessage() );
		}

		$this->assertSame( $expected, $retries, 'Expected all inboxes to be scheduled for retry' );

		\remove_filter( 'pre_http_request', $mock_callback );
	}

	/**
	 * A retry runs through the delivery filter too, so an Activity stopped there is not sent.
	 *
	 * @covers ::retry_send_to_followers
	 */
	public function test_retry_respects_delivery_inboxes_filter() {
		$post_id       = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$outbox_item   = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );
		$transient_key = 'activitypub_retry_' . \wp_generate_password( 12, false );
		\set_transient( $transient_key, array( 'https://example.com/inbox' ), WEEK_IN_SECONDS );

		$requests      = 0;
		$count_request = function () use ( &$requests ) {
			++$requests;
			return new \WP_Error( 'test', 'test' );
		};
		\add_filter( 'pre_http_request', $count_request );
		\add_filter( 'activitypub_delivery_inboxes', '__return_empty_array' );

		Dispatcher::retry_send_to_followers( $transient_key, $outbox_item->ID );

		\remove_filter( 'activitypub_delivery_inboxes', '__return_empty_array' );
		\remove_filter( 'pre_http_request', $count_request );

		$this->assertSame( 0, $requests );
	}

	/**
	 * Test send_to_additional_inboxes.
	 *
	 * @covers ::send_to_additional_inboxes
	 */
	public function test_send_to_relays() {
		global $wp_actions;

		$post_id      = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$outbox_item  = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );
		$fake_request = function () {
			return new \WP_Error( 'test', 'test' );
		};

		\add_filter( 'pre_http_request', $fake_request, 10, 3 );

		// Make `Dispatcher::send_to_additional_inboxes` a public method.
		$send_to_additional_inboxes = new \ReflectionMethod( Dispatcher::class, 'send_to_additional_inboxes' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$send_to_additional_inboxes->setAccessible( true );
		}

		try {
			$send_to_additional_inboxes->invoke( null, $this->get_activity_mock(), Actors::get_by_id( self::$user_id ), $outbox_item );
		} catch ( \Exception $e ) {
			$this->fail( 'Invoke failed: ' . $e->getMessage() );
		}

		// Test how often the request was sent.
		$this->assertEquals( 0, did_action( 'activitypub_sent_to_inbox' ) );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_actions = null;

		// Add a relay.
		$relays = array( 'https://relay1.example.com/inbox' );
		update_option( 'activitypub_relays', $relays );

		try {
			$send_to_additional_inboxes->invoke( null, $this->get_activity_mock(), Actors::get_by_id( self::$user_id ), $outbox_item );
		} catch ( \Exception $e ) {
			$this->fail( 'Invoke failed: ' . $e->getMessage() );
		}

		// Test how often the request was sent.
		$this->assertEquals( 1, did_action( 'activitypub_sent_to_inbox' ) );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_actions = null;

		// Add a relay.
		$relays = array( 'https://relay1.example.com/inbox', 'https://relay2.example.com/inbox' );
		update_option( 'activitypub_relays', $relays );

		try {
			$send_to_additional_inboxes->invoke( null, $this->get_activity_mock(), Actors::get_by_id( self::$user_id ), $outbox_item );
		} catch ( \Exception $e ) {
			$this->fail( 'Invoke failed: ' . $e->getMessage() );
		}

		// Test how often the request was sent.
		$this->assertEquals( 2, did_action( 'activitypub_sent_to_inbox' ) );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_actions = null;

		$private_activity = new Activity();
		$private_activity->set_type( 'Create' );
		$private_activity->set_to( array() );
		$private_activity->set_cc( array() );

		try {
			$send_to_additional_inboxes->invoke( null, $private_activity, Actors::get_by_id( self::$user_id ), $outbox_item );
		} catch ( \Exception $e ) {
			$this->fail( 'Invoke failed: ' . $e->getMessage() );
		}

		// Test how often the request was sent.
		$this->assertEquals( 0, did_action( 'activitypub_sent_to_inbox' ) );

		\remove_filter( 'pre_http_request', $fake_request );

		\delete_option( 'activitypub_relays' );
	}

	/**
	 * Test whether an activity should be sent to followers.
	 *
	 * @covers ::should_send_to_followers
	 */
	public function test_should_send_to_followers() {
		$post_id     = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$outbox_item = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );
		$activity    = Outbox::get_activity( $outbox_item );

		$should_send = new \ReflectionMethod( Dispatcher::class, 'should_send_to_followers' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$should_send->setAccessible( true );
		}

		// No followers, so should not send.
		try {
			$result = $should_send->invoke( null, $activity, Actors::get_by_id( self::$user_id ), $outbox_item );
		} catch ( \Exception $e ) {
			$this->fail( 'Invoke failed: ' . $e->getMessage() );
		}
		$this->assertFalse( $result );

		// Add a follower.
		Followers::add( self::$user_id, 'https://example.org/users/username' );

		try {
			$result = $should_send->invoke( null, $activity, Actors::get_by_id( self::$user_id ), $outbox_item );
		} catch ( \Exception $e ) {
			$this->fail( 'Invoke failed: ' . $e->getMessage() );
		}
		$this->assertTrue( $result );
	}

	/**
	 * Data provider for `test_should_send_to_followers_with_addressing`.
	 *
	 * @return array[]
	 */
	public function data_should_send_to_followers_addressing() {
		return array(
			'to addresses followers'  => array( 'set_to' ),
			'cc addresses followers'  => array( 'set_cc' ),
			'bto addresses followers' => array( 'set_bto' ),
			'bcc addresses followers' => array( 'set_bcc' ),
		);
	}

	/**
	 * Test that `to`, `cc`, `bto`, and `bcc` all count when addressing followers.
	 *
	 * @covers ::should_send_to_followers
	 *
	 * @dataProvider data_should_send_to_followers_addressing
	 *
	 * @param string $setter The audience setter method to populate with the followers URL.
	 */
	public function test_should_send_to_followers_with_addressing( $setter ) {
		Followers::add( self::$user_id, 'https://example.org/users/username' );

		$actor = Actors::get_by_id( self::$user_id );

		$activity = new Activity();
		$activity->set_type( 'Create' );
		$activity->set_actor( $actor->get_id() );
		$activity->set_to( array() );
		$activity->set_cc( array() );
		$activity->{$setter}( array( $actor->get_followers() ) );

		$outbox_item = (object) array(
			'ID'          => 0,
			'post_author' => self::$user_id,
		);

		$should_send = new \ReflectionMethod( Dispatcher::class, 'should_send_to_followers' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$should_send->setAccessible( true );
		}

		try {
			$result = $should_send->invoke( null, $activity, $actor, $outbox_item );
		} catch ( \Exception $e ) {
			$this->fail( 'Invoke failed: ' . $e->getMessage() );
		}

		$this->assertTrue( $result, 'Activity addressed via ' . $setter . ' should be sent to followers.' );
	}

	/**
	 * Test that an activity without any follower addressing is not sent to followers.
	 *
	 * @covers ::should_send_to_followers
	 */
	public function test_should_not_send_to_followers_when_no_addressing_matches() {
		Followers::add( self::$user_id, 'https://example.org/users/username' );

		$actor = Actors::get_by_id( self::$user_id );

		$activity = new Activity();
		$activity->set_type( 'Create' );
		$activity->set_actor( $actor->get_id() );
		$activity->set_to( array( 'https://example.com/users/other' ) );
		$activity->set_cc( array() );

		$outbox_item = (object) array(
			'ID'          => 0,
			'post_author' => self::$user_id,
		);

		$should_send = new \ReflectionMethod( Dispatcher::class, 'should_send_to_followers' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$should_send->setAccessible( true );
		}

		try {
			$result = $should_send->invoke( null, $activity, $actor, $outbox_item );
		} catch ( \Exception $e ) {
			$this->fail( 'Invoke failed: ' . $e->getMessage() );
		}

		$this->assertFalse( $result, 'Activity with no matching addressing should not be sent to followers.' );
	}

	/**
	 * A public Delete fans out to followers; a private Delete does not.
	 *
	 * A soft-deleted post's Tombstone is addressed to the public collection, so
	 * it broadcasts (get_inboxes_for_activity() then expands it to every known
	 * remote inbox). A Delete that is only addressed to a mentioned actor — a
	 * private/direct activity torn down via Outbox::undo() — must NOT enter the
	 * follower fan-out, or it would leak the object URI to servers that never
	 * received the original.
	 *
	 * @covers ::should_send_to_followers
	 */
	public function test_delete_fan_out_respects_audience() {
		Followers::add( self::$user_id, 'https://example.org/users/username' );

		$actor       = Actors::get_by_id( self::$user_id );
		$outbox_item = (object) array(
			'ID'          => 0,
			'post_author' => self::$user_id,
		);

		$should_send = new \ReflectionMethod( Dispatcher::class, 'should_send_to_followers' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$should_send->setAccessible( true );
		}

		// Public Delete (post Tombstone): broadcasts.
		$public_delete = new Activity();
		$public_delete->set_type( 'Delete' );
		$public_delete->set_actor( $actor->get_id() );
		$public_delete->set_to( array( 'https://www.w3.org/ns/activitystreams#Public' ) );
		$public_delete->set_cc( array() );

		// Private Delete (e.g. a direct activity undone): addressed only to a mention.
		$private_delete = new Activity();
		$private_delete->set_type( 'Delete' );
		$private_delete->set_actor( $actor->get_id() );
		$private_delete->set_to( array( 'https://remote.example/users/bob' ) );
		$private_delete->set_cc( array() );

		try {
			$public_result  = $should_send->invoke( null, $public_delete, $actor, $outbox_item );
			$private_result = $should_send->invoke( null, $private_delete, $actor, $outbox_item );
		} catch ( \Exception $e ) {
			$this->fail( 'Invoke failed: ' . $e->getMessage() );
		}

		$this->assertTrue( $public_result, 'A public Delete must fan out to remote inboxes.' );
		$this->assertFalse( $private_result, 'A private/direct Delete must not be broadcast to all inboxes.' );
	}

	/**
	 * Returns a mocked Activity object.
	 *
	 * @return Activity
	 */
	private function get_activity_mock() {
		$activity = new Activity();
		$activity->set_type( 'Create' );
		$activity->set_to( array( 'https://www.w3.org/ns/activitystreams#Public' ) );
		$activity->set_cc( array() );

		return $activity;
	}

	/**
	 * Add a follower for testing.
	 *
	 * @param array  $pre   The pre metadata.
	 * @param string $actor The actor ID.
	 * @return array
	 */
	public function add_follower( $pre, $actor ) {
		return array(
			'id'                => $actor,
			'type'              => 'Person',
			'url'               => $actor,
			'inbox'             => $actor . '/inbox',
			'name'              => 'username',
			'preferredUsername' => 'username',
			'endpoints'         => array( 'sharedInbox' => 'https://example.org/sharedInbox' ),
		);
	}

	/**
	 * Test that in_reply_to URLs from the same domain are ignored.
	 *
	 * @covers ::add_inboxes_of_replied_urls
	 */
	public function test_ignore_same_domain_in_reply_to() {
		// Create a test activity with in_reply_to pointing to same domain.
		$activity = new Activity();
		$activity->set_type( 'Create' );
		$activity->set_id( 'https://example.com/test-id' );
		$activity->set_in_reply_to( 'https://example.com/post/123' );

		// Create a test actor.
		$actor_id = self::$user_id;

		// Get inboxes for the activity.
		$inboxes = Dispatcher::add_inboxes_of_replied_urls( array(), $actor_id, $activity );

		// Verify that no inboxes were added since the in_reply_to is from same domain.
		$this->assertEmpty( $inboxes, 'Inboxes should be empty for same domain in_reply_to URLs' );
	}

	/**
	 * Test that in_reply_to URLs from different domains are processed.
	 *
	 * @covers ::add_inboxes_of_replied_urls
	 */
	public function test_process_different_domain_in_reply_to() {
		// Create a test activity with in_reply_to pointing to different domain.
		$activity = new Activity();
		$activity->set_type( 'Create' );
		$activity->set_id( 'https://example.com/test-id' );
		$activity->set_in_reply_to( 'https://mastodon.social/@user/123456789' );

		// Create a test actor.
		$actor_id = self::$user_id;

		$callback = function ( $pre, $url_or_object ) {
			$url = \Activitypub\object_to_uri( $url_or_object );
			if ( 'https://mastodon.social/@user/123456789' === $url ) {
				return array(
					'type'         => 'Note',
					'id'           => 'https://mastodon.social/@user/123456789',
					'attributedTo' => 'https://mastodon.social/@user',
				);
			}

			if ( 'https://mastodon.social/@user' === $url ) {
				return array(
					'type'  => 'Person',
					'id'    => 'https://mastodon.social/@user',
					'inbox' => 'https://mastodon.social/inbox',
				);
			}

			return $pre;
		};

		// Mock the HTTP response for the remote object.
		\add_filter( 'activitypub_pre_http_get_remote_object', $callback, 10, 2 );

		// Get inboxes for the activity.
		$inboxes = Dispatcher::add_inboxes_of_replied_urls( array(), $actor_id, $activity );

		// Verify that the inbox was added.
		$this->assertContains( 'https://mastodon.social/inbox', $inboxes, 'Inbox should be added for different domain in_reply_to URLs' );

		// Clean up.
		\remove_filter( 'activitypub_pre_http_get_remote_object', $callback );
	}

	/**
	 * Test send_immediate_accept sends Accept activities immediately.
	 *
	 * @covers ::send_immediate_accept
	 */
	public function test_send_immediate_accept() {
		global $wp_actions;

		// Create an Accept activity.
		$accept_activity = new Activity();
		$accept_activity->set_type( 'Accept' );
		$accept_activity->set_id( 'https://example.com/accept/123' );
		$accept_activity->set_actor( 'https://example.com/users/testuser' );
		$accept_activity->set_object(
			array(
				'type'  => 'Follow',
				'id'    => 'https://mastodon.social/users/follower#follow/1',
				'actor' => 'https://mastodon.social/users/follower',
			)
		);
		$accept_activity->set_to( array( 'https://mastodon.social/users/follower' ) );

		// Create an outbox item with the activity content.
		$outbox_id = wp_insert_post(
			array(
				'post_type'    => 'ap_outbox',
				'post_status'  => 'pending',
				'post_author'  => self::$user_id,
				'post_content' => \wp_json_encode( $accept_activity->to_array() ),
			)
		);

		// Mock the HTTP request to prevent actual sending.
		$fake_request = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '',
			);
		};
		\add_filter( 'pre_http_request', $fake_request, 10, 3 );

		// Reset action counter.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_actions = null;

		// Call send_immediate_accept.
		Dispatcher::send_immediate_accept( $outbox_id, $accept_activity );

		// Verify that the activity was sent (activitypub_sent_to_inbox action was called).
		$this->assertTrue( \did_action( 'activitypub_sent_to_inbox' ) > 0, 'Accept activity should be sent immediately' );

		// Clean up.
		\remove_filter( 'pre_http_request', $fake_request );
	}

	/**
	 * Test send_immediate_accept ignores non-Accept activities.
	 *
	 * @covers ::send_immediate_accept
	 */
	public function test_send_immediate_accept_ignores_non_accept() {
		global $wp_actions;

		// Create a Create activity (not an Accept).
		$create_activity = new Activity();
		$create_activity->set_type( 'Create' );
		$create_activity->set_id( 'https://example.com/create/123' );

		// Create an outbox item.
		$outbox_id = wp_insert_post(
			array(
				'post_type'   => 'ap_outbox',
				'post_status' => 'pending',
				'post_author' => self::$user_id,
			)
		);

		// Reset action counter.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_actions = null;

		// Call send_immediate_accept.
		Dispatcher::send_immediate_accept( $outbox_id, $create_activity );

		// Verify that no activity was sent.
		$this->assertSame( 0, did_action( 'activitypub_sent_to_inbox' ), 'Non-Accept activities should not be sent immediately' );
	}

	/**
	 * Test send_immediate_accept handles invalid outbox ID.
	 *
	 * @covers ::send_immediate_accept
	 */
	public function test_send_immediate_accept_invalid_outbox() {
		global $wp_actions;

		// Create an Accept activity.
		$accept_activity = new Activity();
		$accept_activity->set_type( 'Accept' );

		// Reset action counter.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_actions = null;

		// Call with invalid outbox ID.
		Dispatcher::send_immediate_accept( 99999, $accept_activity );

		// Verify that no activity was sent.
		$this->assertSame( 0, \did_action( 'activitypub_sent_to_inbox' ), 'Should handle invalid outbox ID gracefully' );
	}

	/**
	 * Test send_to_inboxes separates local and remote inboxes.
	 *
	 * @covers ::send_to_inboxes
	 */
	public function test_send_to_inboxes_separates_local_and_remote() {
		$post_id     = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$outbox_item = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );

		// Track which inboxes were sent to and via which method.
		$sent_inboxes = array();
		$http_called  = false;

		// Mock HTTP requests to track remote inbox delivery.
		$http_callback = function ( $preempt, $args, $url ) use ( &$sent_inboxes, &$http_called ) {
			$http_called    = true;
			$sent_inboxes[] = $url;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '',
			);
		};
		\add_filter( 'pre_http_request', $http_callback, 10, 3 );

		// Track local inbox deliveries.
		$inbox_callback = function ( $result, $inbox ) use ( &$sent_inboxes ): void {
			if ( is_same_domain( $inbox ) ) {
				$sent_inboxes[] = $inbox;
			}
		};
		\add_action( 'activitypub_sent_to_inbox', $inbox_callback, 10, 2 );

		// Create mixed list of local and remote inboxes.
		$local_inbox  = \rest_url( sprintf( '/%s/users/%d/inbox', ACTIVITYPUB_REST_NAMESPACE, self::$user_id ) );
		$remote_inbox = 'https://remote.example/inbox';
		$inboxes      = array( $local_inbox, $remote_inbox );

		// Make the method accessible.
		$send_to_inboxes = new \ReflectionMethod( Dispatcher::class, 'send_to_inboxes' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$send_to_inboxes->setAccessible( true );
		}

		// Invoke the method.
		try {
			$send_to_inboxes->invoke( null, $inboxes, $outbox_item->ID );
		} catch ( \Exception $e ) {
			$this->fail( 'Invoke failed: ' . $e->getMessage() );
		}

		// Verify both inboxes were processed.
		$this->assertCount( 2, $sent_inboxes, 'Both inboxes should be processed' );
		$this->assertContains( $local_inbox, $sent_inboxes, 'Local inbox should be processed' );
		$this->assertContains( $remote_inbox, $sent_inboxes, 'Remote inbox should be processed' );
		$this->assertTrue( $http_called, 'HTTP should be called for remote inbox' );

		// Clean up.
		\remove_filter( 'pre_http_request', $http_callback );
		\remove_action( 'activitypub_sent_to_inbox', $inbox_callback );
	}

	/**
	 * A local inbox only gets an activity in the name of the actor the outbox row is sent as.
	 *
	 * The local inbox skips the signature check, so a row whose activity names another actor
	 * must not reach it.
	 *
	 * @covers ::send_to_inboxes
	 */
	public function test_local_inbox_only_takes_the_rows_own_actor() {
		$post_id     = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$outbox_item = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );
		$local_inbox = \rest_url( sprintf( '/%s/users/%d/inbox', ACTIVITYPUB_REST_NAMESPACE, self::$user_id ) );

		$results  = array();
		$callback = static function ( $result ) use ( &$results ): void {
			$results[] = $result;
		};
		\add_action( 'activitypub_sent_to_inbox', $callback );

		$send_to_inboxes = new \ReflectionMethod( Dispatcher::class, 'send_to_inboxes' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$send_to_inboxes->setAccessible( true );
		}

		// The row as the plugin wrote it reaches the local inbox.
		$send_to_inboxes->invoke( null, array( $local_inbox ), $outbox_item->ID );

		// The same row in another actor's name does not.
		$activity          = \json_decode( $outbox_item->post_content, true );
		$activity['actor'] = 'https://remote.example/users/someone';
		\wp_update_post(
			array(
				'ID'           => $outbox_item->ID,
				'post_content' => \wp_slash( \wp_json_encode( $activity ) ),
			)
		);
		$send_to_inboxes->invoke( null, array( $local_inbox ), $outbox_item->ID );

		// An actor is identified by its id, not by a url that names the sender.
		$sender            = \json_decode( $outbox_item->post_content, true )['actor'];
		$activity['actor'] = array(
			'type' => 'Image',
			'id'   => 'https://remote.example/users/someone',
			'url'  => $sender,
		);
		\wp_update_post(
			array(
				'ID'           => $outbox_item->ID,
				'post_content' => \wp_slash( \wp_json_encode( $activity ) ),
			)
		);
		$send_to_inboxes->invoke( null, array( $local_inbox ), $outbox_item->ID );

		\remove_action( 'activitypub_sent_to_inbox', $callback );

		$this->assertCount( 3, $results );
		// The inbox may still refuse it for its own reasons, but not for the actor.
		$this->assertFalse( \is_wp_error( $results[0] ) && 'activitypub_actor_mismatch' === $results[0]->get_error_code(), 'The row in its own actor\'s name has to be delivered.' );
		$this->assertWPError( $results[1] );
		$this->assertSame( 'activitypub_actor_mismatch', $results[1]->get_error_code() );
		$this->assertWPError( $results[2] );
		$this->assertSame( 'activitypub_actor_mismatch', $results[2]->get_error_code() );
	}

	/**
	 * A row reaches a local inbox even when its user no longer resolves, as for a deleted user.
	 *
	 * The actor is recorded when the row is queued, so the check does not depend on whether
	 * the user can still use ActivityPub when the row is sent.
	 *
	 * @covers ::send_to_inboxes
	 * @covers \Activitypub\Collection\Outbox::add
	 */
	public function test_local_inbox_takes_a_row_whose_user_no_longer_resolves() {
		$post_id     = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$outbox_item = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );
		$local_inbox = \rest_url( sprintf( '/%s/users/%d/inbox', ACTIVITYPUB_REST_NAMESPACE, self::$user_id ) );

		$this->assertNotEmpty( \get_post_meta( $outbox_item->ID, '_activitypub_activity_actor_id', true ) );

		$results  = array();
		$callback = static function ( $result ) use ( &$results ): void {
			$results[] = $result;
		};
		\add_action( 'activitypub_sent_to_inbox', $callback );
		\get_user_by( 'id', self::$user_id )->remove_cap( 'activitypub' );

		$send_to_inboxes = new \ReflectionMethod( Dispatcher::class, 'send_to_inboxes' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$send_to_inboxes->setAccessible( true );
		}
		$send_to_inboxes->invoke( null, array( $local_inbox ), $outbox_item->ID );

		\get_user_by( 'id', self::$user_id )->add_cap( 'activitypub' );
		\remove_action( 'activitypub_sent_to_inbox', $callback );

		$this->assertCount( 1, $results );
		$this->assertFalse( \is_wp_error( $results[0] ) && 'activitypub_actor_mismatch' === $results[0]->get_error_code() );
	}

	/**
	 * Test that local inboxes do not trigger HTTP requests.
	 *
	 * @covers ::send_to_inboxes
	 */
	public function test_local_inboxes_skip_http() {
		$post_id     = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$outbox_item = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );

		$http_called = false;

		// Mock HTTP requests to verify they're not called for local inboxes.
		$http_callback = function () use ( &$http_called ) {
			$http_called = true;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '',
			);
		};
		\add_filter( 'pre_http_request', $http_callback );

		// Only local inboxes.
		$local_inbox = \rest_url( sprintf( '/%s/users/%d/inbox', ACTIVITYPUB_REST_NAMESPACE, self::$user_id ) );
		$inboxes     = array( $local_inbox );

		// Make the method accessible.
		$send_to_inboxes = new \ReflectionMethod( Dispatcher::class, 'send_to_inboxes' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$send_to_inboxes->setAccessible( true );
		}

		// Invoke the method.
		try {
			$send_to_inboxes->invoke( null, $inboxes, $outbox_item->ID );
		} catch ( \Exception $e ) {
			$this->fail( 'Invoke failed: ' . $e->getMessage() );
		}

		// Verify HTTP was not called.
		$this->assertFalse( $http_called, 'HTTP should not be called for local inboxes' );

		// Clean up.
		\remove_filter( 'pre_http_request', $http_callback );
	}

	/**
	 * Test that a local delivery only reaches the shared inbox and actor inboxes.
	 *
	 * The inbox URL comes from a remote actor document, and signature verification is deferred
	 * for local deliveries, so any other route on this site must not be dispatched.
	 *
	 * @dataProvider data_local_inbox_installs
	 * @covers ::send_to_inboxes
	 * @covers ::send_to_local_inbox
	 *
	 * @param string $structure The permalink structure.
	 * @param string $home_path The path WordPress is installed under.
	 */
	public function test_local_delivery_only_reaches_inbox_routes( $structure, $home_path ) {
		$this->set_permalink_structure( $structure );
		// The test config sets WP_HOME, which core applies on `option_home`, so filter after it.
		$home = static function ( $url ) use ( $home_path ) {
			return $url . $home_path;
		};
		\add_filter( 'option_home', $home, 11 );

		$post_id     = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$outbox_item = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );

		$inboxes = array(
			\rest_url( \sprintf( '/%s/inbox', ACTIVITYPUB_REST_NAMESPACE ) ),
			\rest_url( \sprintf( '/%s/actors/%d/inbox', ACTIVITYPUB_REST_NAMESPACE, self::$user_id ) ),
		);
		$others  = array(
			\rest_url( \sprintf( '/%s/outbox', ACTIVITYPUB_REST_NAMESPACE ) ),
			\rest_url( \sprintf( '/%s/actors/%d/collections/inbox', ACTIVITYPUB_REST_NAMESPACE, self::$user_id ) ),
			\rest_url( '/wp/v2/posts' ),
		);

		$dispatched = array();
		$record     = function ( $result, $server, $request ) use ( &$dispatched ) {
			$dispatched[] = $request->get_route();

			return $result;
		};
		\add_filter( 'rest_pre_dispatch', $record, 10, 3 );

		$results = array();
		$collect = function ( $result, $inbox ) use ( &$results ): void {
			$results[ $inbox ] = $result;
		};
		\add_action( 'activitypub_sent_to_inbox', $collect, 10, 2 );

		$send_to_inboxes = new \ReflectionMethod( Dispatcher::class, 'send_to_inboxes' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$send_to_inboxes->setAccessible( true );
		}
		$send_to_inboxes->invoke( null, \array_merge( $inboxes, $others ), $outbox_item->ID );

		\remove_filter( 'rest_pre_dispatch', $record );
		\remove_action( 'activitypub_sent_to_inbox', $collect );
		\remove_filter( 'option_home', $home, 11 );

		$this->assertCount( 2, $dispatched, 'Only the two inboxes should be dispatched.' );

		foreach ( $others as $other ) {
			$this->assertWPError( $results[ $other ], $other . ' must not be reached.' );
			$this->assertSame( 'activitypub_invalid_inbox', $results[ $other ]->get_error_code() );
		}
	}

	/**
	 * Permalink settings and install paths that change the shape of a REST URL.
	 *
	 * @return array[] Permalink structure and install path.
	 */
	public function data_local_inbox_installs() {
		return array(
			'pretty permalinks' => array( '/%postname%/', '' ),
			'plain permalinks'  => array( '', '' ),
			'index.php'         => array( '/index.php/%postname%/', '' ),
			'subdirectory'      => array( '/%postname%/', '/blog' ),
		);
	}

	/**
	 * Test that remote inboxes still use HTTP.
	 *
	 * @covers ::send_to_inboxes
	 */
	public function test_remote_inboxes_use_http() {
		$post_id     = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$outbox_item = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );

		$http_called = false;

		// Mock HTTP requests to verify they're called for remote inboxes.
		$http_callback = function () use ( &$http_called ) {
			$http_called = true;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '',
			);
		};
		\add_filter( 'pre_http_request', $http_callback );

		// Only remote inboxes.
		$remote_inbox = 'https://remote.example/inbox';
		$inboxes      = array( $remote_inbox );

		// Make the method accessible.
		$send_to_inboxes = new \ReflectionMethod( Dispatcher::class, 'send_to_inboxes' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$send_to_inboxes->setAccessible( true );
		}

		// Invoke the method.
		try {
			$send_to_inboxes->invoke( null, $inboxes, $outbox_item->ID );
		} catch ( \Exception $e ) {
			$this->fail( 'Invoke failed: ' . $e->getMessage() );
		}

		// Verify HTTP was called.
		$this->assertTrue( $http_called, 'HTTP should be called for remote inboxes' );

		// Clean up.
		\remove_filter( 'pre_http_request', $http_callback );
	}

	/**
	 * Test that bto and bcc are stripped during actual delivery.
	 *
	 * @covers ::send_to_inboxes
	 */
	public function test_send_to_inboxes_strips_bto_bcc() {
		// Create a post and outbox item.
		$post_id     = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$outbox_item = $this->get_latest_outbox_item( \add_query_arg( 'p', $post_id, \home_url( '/' ) ) );

		// Add bto and bcc to the stored activity.
		$activity_data        = \json_decode( $outbox_item->post_content, true );
		$activity_data['bto'] = array( 'https://example.com/users/secret' );
		$activity_data['bcc'] = array( 'https://example.com/users/hidden' );
		\wp_update_post(
			array(
				'ID'           => $outbox_item->ID,
				'post_content' => \wp_json_encode( $activity_data ),
			)
		);

		// Capture the JSON that gets sent.
		$sent_json = null;
		$callback  = function ( $preempt, $args ) use ( &$sent_json ) {
			$sent_json = $args['body'];
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '',
			);
		};
		\add_filter( 'pre_http_request', $callback, 10, 2 );

		$send_to_inboxes = new \ReflectionMethod( Dispatcher::class, 'send_to_inboxes' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$send_to_inboxes->setAccessible( true );
		}

		try {
			$send_to_inboxes->invoke( null, array( 'https://remote.example/inbox' ), $outbox_item->ID );
		} catch ( \Exception $e ) {
			$this->fail( 'Invoke failed: ' . $e->getMessage() );
		}

		$this->assertNotNull( $sent_json, 'JSON should have been sent' );

		$sent_data = \json_decode( $sent_json, true );
		$this->assertArrayNotHasKey( 'bto', $sent_data, 'bto must be stripped before delivery' );
		$this->assertArrayNotHasKey( 'bcc', $sent_data, 'bcc must be stripped before delivery' );

		\remove_filter( 'pre_http_request', $callback );
	}

	/**
	 * Test that post_activitypub_add_to_outbox hook triggers send_immediate_accept.
	 *
	 * @covers ::send_immediate_accept
	 */
	public function test_post_activitypub_add_to_outbox_hook() {
		global $wp_actions;

		// Create an Accept activity.
		$accept_activity = new Activity();
		$accept_activity->set_type( 'Accept' );
		$accept_activity->set_id( 'https://example.com/accept/456' );
		$accept_activity->set_actor( 'https://example.com/users/testuser' );
		$accept_activity->set_object(
			array(
				'type'  => 'Follow',
				'id'    => 'https://mastodon.social/users/follower#follow/2',
				'actor' => 'https://mastodon.social/users/follower',
			)
		);
		$accept_activity->set_to( array( 'https://mastodon.social/users/follower' ) );

		// Create an outbox item with the activity content.
		$outbox_id = wp_insert_post(
			array(
				'post_type'    => 'ap_outbox',
				'post_status'  => 'pending',
				'post_author'  => self::$user_id,
				'post_content' => \wp_json_encode( $accept_activity->to_array() ),
			)
		);

		// Mock the HTTP request.
		$fake_request = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '',
			);
		};
		\add_filter( 'pre_http_request', $fake_request, 10, 3 );

		// Reset action counter.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_actions = null;

		// Trigger the hook (simulating what happens in the Outbox class).
		// Hook signature: do_action( 'post_activitypub_add_to_outbox', $outbox_activity_id, $activity, $user_id, $content_visibility ).
		\do_action( 'post_activitypub_add_to_outbox', $outbox_id, $accept_activity, self::$user_id, ACTIVITYPUB_CONTENT_VISIBILITY_PUBLIC );

		// Verify that send_immediate_accept was called via the hook.
		$this->assertTrue( \did_action( 'activitypub_sent_to_inbox' ) > 0, 'Hook should trigger immediate Accept sending' );

		// Clean up.
		\remove_filter( 'pre_http_request', $fake_request );
	}
}
