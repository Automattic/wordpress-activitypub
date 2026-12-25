<?php
/**
 * Test file for Feature Request handler.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Handler;

use Activitypub\Application;
use Activitypub\Collection\Actors;
use Activitypub\Collection\Followers;
use Activitypub\Collection\Inbox;
use Activitypub\Collection\Outbox;
use Activitypub\Handler\Feature_Request;
use Activitypub\Tests\ActivityPub_Outbox_TestCase;
use Activitypub\Tests\Uri_Test_Cases;

use function Activitypub\is_activity_public;

/**
 * Test class for Feature Request Handler.
 *
 * @coversDefaultClass \Activitypub\Handler\Feature_Request
 *
 * @group activitypub
 */
class Test_Feature_Request extends ActivityPub_Outbox_TestCase {
	use Uri_Test_Cases;

	/**
	 * Set up each test.
	 */
	public function set_up() {
		parent::set_up();
		Feature_Request::init();

		// The featured collection of the sample request belongs to the requesting actor.
		\add_filter( 'activitypub_pre_http_get_remote_object', array( self::class, 'mock_instrument' ), 10, 2 );
	}

	/**
	 * Serve the featured collections used in these tests.
	 *
	 * @param mixed  $pre The pre-filtered value.
	 * @param string $id  The requested ID.
	 *
	 * @return mixed The collection, or the pre-filtered value for other IDs.
	 */
	public static function mock_instrument( $pre, $id ) {
		// An alias that resolves to the requesting actor's own collection.
		if ( 'https://remote.example.com/users/curator/featured/alias' === $id ) {
			return self::mock_instrument( $pre, 'https://remote.example.com/users/curator/featured/42' );
		}

		$owners = array(
			'https://remote.example.com/users/curator/featured/42' => 'https://remote.example.com/users/curator',
			'https://remote.example.com/users/other/featured/1'    => 'https://remote.example.com/users/other',
			'https://remote.example.com/users/curator/featured/gone' => 410,
			'https://remote.example.com/users/curator/featured/slow' => 0,
		);

		if ( ! \array_key_exists( $id, $owners ) ) {
			return $pre;
		}

		if ( \is_int( $owners[ $id ] ) ) {
			// A network error, like a timeout, carries no status.
			return new \WP_Error( 'activitypub_http_error', 'Error', $owners[ $id ] ? array( 'status' => $owners[ $id ] ) : null );
		}

		return array(
			'id'           => $id,
			'type'         => 'FeaturedCollection',
			'attributedTo' => $owners[ $id ],
		);
	}

	/**
	 * Build a sample FeatureRequest activity targeting the test user.
	 *
	 * @param string $actor_uri The remote actor URI.
	 * @return array The activity array.
	 */
	private function create_feature_request_activity( $actor_uri = 'https://remote.example.com/users/curator' ) {
		return array(
			'id'         => 'https://remote.example.com/activities/feat-1',
			'type'       => 'FeatureRequest',
			'actor'      => $actor_uri,
			'object'     => Actors::get_by_id( self::$user_id )->get_id(),
			'instrument' => 'https://remote.example.com/users/curator/featured/42',
		);
	}

	/**
	 * Test that validate_object accepts a well-formed FeatureRequest.
	 *
	 * @covers ::validate_object
	 */
	public function test_validate_object_passes_for_valid_feature_request() {
		$activity = $this->create_feature_request_activity();

		$request = new \WP_REST_Request( 'POST', '/inbox' );
		$request->set_body( wp_json_encode( $activity ) );
		$request->set_header( 'Content-Type', 'application/json' );

		$valid = Feature_Request::validate_object( true, 'object', $request );
		$this->assertTrue( $valid );
	}

	/**
	 * Test that validate_object rejects a FeatureRequest missing required keys.
	 *
	 * @covers ::validate_object
	 */
	public function test_validate_object_fails_for_missing_instrument() {
		$activity = $this->create_feature_request_activity();
		unset( $activity['instrument'] );

		$request = new \WP_REST_Request( 'POST', '/inbox' );
		$request->set_body( wp_json_encode( $activity ) );
		$request->set_header( 'Content-Type', 'application/json' );

		$valid = Feature_Request::validate_object( true, 'object', $request );
		$this->assertFalse( $valid );
	}

	/**
	 * Test that validate_object rejects an instrument hosted off the actor's domain.
	 *
	 * @covers ::validate_object
	 */
	public function test_validate_object_fails_for_cross_host_instrument() {
		$activity               = $this->create_feature_request_activity();
		$activity['instrument'] = 'https://victim.example/users/alice/featured/1';

		$request = new \WP_REST_Request( 'POST', '/inbox' );
		$request->set_body( wp_json_encode( $activity ) );
		$request->set_header( 'Content-Type', 'application/json' );

		$valid = Feature_Request::validate_object( true, 'object', $request );
		$this->assertFalse( $valid );
	}

	/**
	 * Test that validate_object passes through unrelated activity types unchanged.
	 *
	 * @covers ::validate_object
	 */
	public function test_validate_object_passes_through_other_types() {
		$activity = array(
			'type'   => 'Follow',
			'actor'  => 'https://x',
			'object' => 'https://y',
		);

		$request = new \WP_REST_Request( 'POST', '/inbox' );
		$request->set_body( wp_json_encode( $activity ) );
		$request->set_header( 'Content-Type', 'application/json' );

		$valid = Feature_Request::validate_object( true, 'object', $request );
		$this->assertTrue( $valid );
	}

	/**
	 * Test the blocked-request path emits a Reject for FeatureRequest activities.
	 *
	 * @covers ::handle_blocked_request
	 */
	public function test_handle_blocked_request_rejects_feature_request() {
		$activity = $this->create_feature_request_activity();

		Feature_Request::handle_blocked_request( $activity, self::$user_id, 'FeatureRequest' );

		$outbox = get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				'author'      => self::$user_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'   => '_activitypub_activity_type',
						'value' => 'Reject',
					),
				),
			)
		);
		$this->assertNotEmpty( $outbox, 'Reject activity should be queued for blocked FeatureRequest.' );
	}

	/**
	 * Test the blocked-request path ignores unrelated activity types.
	 *
	 * @covers ::handle_blocked_request
	 */
	public function test_handle_blocked_request_ignores_other_types() {
		$activity = $this->create_feature_request_activity();

		Feature_Request::handle_blocked_request( $activity, self::$user_id, 'Follow' );

		$outbox = get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				'author'      => self::$user_id,
			)
		);
		$this->assertEmpty( $outbox, 'No outbox activity should be created for unrelated types.' );
	}

	/**
	 * Test that the snake_case 'feature_request' type alias is accepted.
	 *
	 * The inbox dispatcher snake-cases activity types before firing per-type
	 * actions, so handle_blocked_request must accept both spellings.
	 *
	 * @covers ::handle_blocked_request
	 */
	public function test_handle_blocked_request_accepts_snake_case_alias() {
		$activity = $this->create_feature_request_activity();

		Feature_Request::handle_blocked_request( $activity, self::$user_id, 'feature_request' );

		$outbox = get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				'author'      => self::$user_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'   => '_activitypub_activity_type',
						'value' => 'Reject',
					),
				),
			)
		);
		$this->assertNotEmpty( $outbox, 'Reject activity should be queued when dispatcher uses snake_case type.' );
	}

	/**
	 * Test that queue_reject creates a private Reject activity addressed to the requester.
	 *
	 * @covers ::queue_reject
	 */
	public function test_queue_reject_emits_minimal_private_activity() {
		$activity = $this->create_feature_request_activity();

		Feature_Request::queue_reject( $activity, self::$user_id );

		$outbox = get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				'author'      => self::$user_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'   => '_activitypub_activity_type',
						'value' => 'Reject',
					),
				),
			)
		);
		$this->assertNotEmpty( $outbox, 'Reject activity should be created.' );

		$payload    = json_decode( $outbox[0]->post_content, true );
		$visibility = get_post_meta( $outbox[0]->ID, 'activitypub_content_visibility', true );

		$this->assertSame( 'Reject', $payload['type'] );
		$this->assertSame( 'private', $visibility );
		$this->assertContains( $activity['actor'], $payload['to'] );

		// Object payload should be trimmed to a stable allow-list.
		$expected_keys = array( 'id', 'type', 'object', 'actor', 'instrument' );
		$actual_keys   = array_keys( $payload['object'] );
		$this->assertEmpty( array_diff( $expected_keys, $actual_keys ), 'All expected keys should be present.' );
		$this->assertEmpty( array_diff( $actual_keys, $expected_keys ), 'No unexpected keys should be present.' );
	}

	/**
	 * Data provider for policy tests.
	 *
	 * @return array Test cases keyed by name.
	 */
	public function policy_test_data() {
		return array(
			'default (me) - reject'                      => array( '', null, 'Reject' ),
			'me policy - reject'                         => array( ACTIVITYPUB_INTERACTION_POLICY_ME, null, 'Reject' ),
			'anyone policy - accept'                     => array( ACTIVITYPUB_INTERACTION_POLICY_ANYONE, null, 'Accept' ),
			'followers policy with follower - accept'    => array(
				ACTIVITYPUB_INTERACTION_POLICY_FOLLOWERS,
				'add_follower',
				'Accept',
			),
			'followers policy without follower - reject' => array(
				ACTIVITYPUB_INTERACTION_POLICY_FOLLOWERS,
				null,
				'Reject',
			),
		);
	}

	/**
	 * Test handle_feature_request branches.
	 *
	 * @dataProvider policy_test_data
	 * @covers ::handle_feature_request
	 *
	 * @param string      $policy        Site policy to set, or '' to leave default.
	 * @param string|null $setup         Optional setup callback name.
	 * @param string      $expected_type Activity type expected in the outbox.
	 */
	public function test_handle_feature_request_policies( $policy, $setup, $expected_type ) {
		if ( '' !== $policy ) {
			update_option( 'activitypub_default_feature_policy', $policy );
		} else {
			delete_option( 'activitypub_default_feature_policy' );
		}

		$activity = $this->create_feature_request_activity();
		$actor    = $activity['actor'];

		$pre = function () use ( $actor ) {
			return array(
				'id'                => $actor,
				'type'              => 'Person',
				'preferredUsername' => 'follower',
				'inbox'             => str_replace( '/users/', '/inbox/', $actor ),
			);
		};
		add_filter( 'pre_get_remote_metadata_by_actor', $pre );

		if ( 'add_follower' === $setup ) {
			$follower_id = Followers::add( self::$user_id, $actor );
			$this->assertNotFalse( $follower_id );
		}

		Feature_Request::handle_feature_request( $activity, self::$user_id );

		$outbox = get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				'author'      => self::$user_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'   => '_activitypub_activity_type',
						'value' => $expected_type,
					),
				),
			)
		);
		$this->assertNotEmpty( $outbox, "{$expected_type} activity should be queued." );

		remove_filter( 'pre_get_remote_metadata_by_actor', $pre );
	}

	/**
	 * A request in another actor's inbox did not ask the featured actor, so that actor declines it.
	 *
	 * @covers ::handle_feature_request
	 */
	public function test_handle_feature_request_rejects_request_not_sent_to_target() {
		\update_option( 'activitypub_default_feature_policy', ACTIVITYPUB_INTERACTION_POLICY_ANYONE );
		$recipient = self::factory()->user->create( array( 'role' => 'author' ) );

		Feature_Request::handle_feature_request( $this->create_feature_request_activity(), $recipient, null, Inbox::CONTEXT_INBOX );

		$outbox = \get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'     => '_activitypub_activity_type',
						'value'   => array( 'Accept', 'Reject' ),
						'compare' => 'IN',
					),
				),
			)
		);

		$this->assertCount( 1, $outbox );
		$this->assertSame( 'Reject', \json_decode( $outbox[0]->post_content, true )['type'] );
		$this->assertSame( $recipient, (int) $outbox[0]->post_author );
		$this->assertEmpty( \get_user_meta( self::$user_id, Feature_Request::get_stamp_key(), false ), 'No stamp is stored for the featured actor.' );

		\delete_option( 'activitypub_default_feature_policy' );
	}

	/**
	 * The shared inbox runs the handler once per recipient; only the featured actor answers.
	 *
	 * @covers ::handle_feature_request
	 */
	public function test_handle_feature_request_shared_inbox_answers_once() {
		\update_option( 'activitypub_default_feature_policy', ACTIVITYPUB_INTERACTION_POLICY_ANYONE );
		$recipient = self::factory()->user->create( array( 'role' => 'author' ) );
		$activity  = $this->create_feature_request_activity();

		\do_action( 'activitypub_inbox_feature_request', $activity, $recipient, null, Inbox::CONTEXT_SHARED_INBOX );
		\do_action( 'activitypub_inbox_feature_request', $activity, self::$user_id, null, Inbox::CONTEXT_SHARED_INBOX );

		$outbox = \get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'     => '_activitypub_activity_type',
						'value'   => array( 'Accept', 'Reject' ),
						'compare' => 'IN',
					),
				),
			)
		);

		$this->assertCount( 1, $outbox );
		$this->assertSame( 'Accept', \json_decode( $outbox[0]->post_content, true )['type'] );
		$this->assertSame( self::$user_id, (int) $outbox[0]->post_author );

		\delete_option( 'activitypub_default_feature_policy' );
	}

	/**
	 * A request for the blog in the blog's inbox is answered by the blog.
	 *
	 * @covers ::handle_feature_request
	 */
	public function test_handle_feature_request_accepts_request_to_blog() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
		\update_option( 'activitypub_default_feature_policy', ACTIVITYPUB_INTERACTION_POLICY_ANYONE );

		$activity           = $this->create_feature_request_activity();
		$activity['object'] = Actors::get_by_id( Actors::BLOG_USER_ID )->get_id();

		Feature_Request::handle_feature_request( $activity, Actors::BLOG_USER_ID );

		$outbox = \get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'     => '_activitypub_activity_type',
						'value'   => array( 'Accept', 'Reject' ),
						'compare' => 'IN',
					),
				),
			)
		);

		$this->assertCount( 1, $outbox );
		$this->assertSame( 'Accept', \json_decode( $outbox[0]->post_content, true )['type'] );
		$this->assertSame( Actors::BLOG_USER_ID, (int) $outbox[0]->post_author );

		\delete_option( 'activitypub_default_feature_policy' );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * Featured collections of the requesting actor, of someone else, and ones that cannot be fetched.
	 *
	 * @return array Test cases.
	 */
	public function instrument_owner_data() {
		return array(
			'own collection'             => array( 'https://remote.example.com/users/curator/featured/42', 'Accept' ),
			'collection of someone else' => array( 'https://remote.example.com/users/other/featured/1', 'Reject' ),
			'alias of own collection'    => array( 'https://remote.example.com/users/curator/featured/alias', 'Reject' ),
			'collection is gone'         => array( 'https://remote.example.com/users/curator/featured/gone', null ),
			'timeout'                    => array( 'https://remote.example.com/users/curator/featured/slow', null ),
		);
	}

	/**
	 * A feature is only approved for the requesting actor's own collection.
	 *
	 * The instrument only has to share the actor's host to pass validation, so another account on
	 * that host could otherwise get an approval for a collection that is not theirs.
	 *
	 * @dataProvider instrument_owner_data
	 * @covers ::handle_feature_request
	 *
	 * @param string      $instrument The featured collection.
	 * @param string|null $expected   The expected response type, or null for no answer.
	 */
	public function test_handle_feature_request_requires_instrument_owner( $instrument, $expected ) {
		\update_option( 'activitypub_default_feature_policy', ACTIVITYPUB_INTERACTION_POLICY_ANYONE );

		$activity               = $this->create_feature_request_activity();
		$activity['instrument'] = $instrument;

		Feature_Request::handle_feature_request( $activity, self::$user_id );

		$outbox = \get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				'author'      => self::$user_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'     => '_activitypub_activity_type',
						'value'   => array( 'Accept', 'Reject' ),
						'compare' => 'IN',
					),
				),
			)
		);

		if ( null === $expected ) {
			$this->assertEmpty( $outbox, 'A collection that cannot be fetched is not answered.' );
			return;
		}

		$this->assertCount( 1, $outbox );
		$this->assertSame( $expected, \json_decode( $outbox[0]->post_content, true )['type'] );

		$featured_by = \get_user_meta( self::$user_id, Feature_Request::get_stamp_key(), false );
		if ( 'Accept' === $expected ) {
			$this->assertSame( array( $instrument ), $featured_by );
		} else {
			$this->assertEmpty( $featured_by );
		}
	}

	/**
	 * A policy that rejects decides without the collection, so a failed fetch cannot drop it.
	 *
	 * @covers ::handle_feature_request
	 */
	public function test_handle_feature_request_policy_reject_skips_fetch() {
		\update_option( 'activitypub_default_feature_policy', ACTIVITYPUB_INTERACTION_POLICY_ME );

		$activity               = $this->create_feature_request_activity();
		$activity['instrument'] = 'https://remote.example.com/users/curator/featured/slow';

		Feature_Request::handle_feature_request( $activity, self::$user_id );

		$outbox = \get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				'author'      => self::$user_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'     => '_activitypub_activity_type',
						'value'   => array( 'Accept', 'Reject' ),
						'compare' => 'IN',
					),
				),
			)
		);

		$this->assertCount( 1, $outbox );
		$this->assertSame( 'Reject', \json_decode( $outbox[0]->post_content, true )['type'] );
	}

	/**
	 * Test that queue_accept stores a stamp and emits an Accept with the stamp URL.
	 *
	 * @covers ::queue_accept
	 */
	public function test_queue_accept_stores_stamp_and_emits_result() {
		$activity = $this->create_feature_request_activity();

		Feature_Request::queue_accept( $activity, self::$user_id );

		// Verify usermeta row was created.
		$stored = get_user_meta( self::$user_id, Feature_Request::get_stamp_key(), false );
		$this->assertContains( $activity['instrument'], $stored, 'Instrument URL should be recorded in user meta.' );

		// Verify Accept activity in outbox carries a `result` URL containing actor and stamp params.
		$outbox = get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				'author'      => self::$user_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'   => '_activitypub_activity_type',
						'value' => 'Accept',
					),
				),
			)
		);
		$this->assertNotEmpty( $outbox );
		$payload = json_decode( $outbox[0]->post_content, true );
		$this->assertSame( 'Accept', $payload['type'] );
		$this->assertNotEmpty( $payload['result'] );
		$this->assertStringContainsString( 'actor=' . self::$user_id, $payload['result'] );
		$this->assertStringContainsString( 'stamp=', $payload['result'] );
	}

	/**
	 * Test that queue_accept is idempotent: calling it twice with the same instrument
	 * reuses the existing usermeta row and does not duplicate stamps.
	 *
	 * @covers ::queue_accept
	 */
	public function test_queue_accept_idempotent() {
		$activity = $this->create_feature_request_activity();

		Feature_Request::queue_accept( $activity, self::$user_id );
		Feature_Request::queue_accept( $activity, self::$user_id );

		$stored = get_user_meta( self::$user_id, Feature_Request::get_stamp_key(), false );
		$this->assertCount( 1, $stored, 'Duplicate FeatureRequests for the same instrument must not produce multiple stamps.' );
	}

	/**
	 * Test that an unresolvable target (no local actor matches the activity object)
	 * still produces a Reject so the curator gets a definitive answer.
	 *
	 * @covers ::handle_feature_request
	 */
	public function test_handle_feature_request_rejects_unresolvable_target() {
		update_option( 'activitypub_default_feature_policy', ACTIVITYPUB_INTERACTION_POLICY_ANYONE );

		$activity           = $this->create_feature_request_activity();
		$activity['object'] = 'https://this-host-does-not-host.example/users/ghost';

		Feature_Request::handle_feature_request( $activity, self::$user_id );

		$outbox = get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				'author'      => self::$user_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'   => '_activitypub_activity_type',
						'value' => 'Reject',
					),
				),
			)
		);
		$this->assertNotEmpty( $outbox, 'Unresolvable target should still produce a Reject activity.' );
	}

	/**
	 * Test that queue_accept stores a stamp for the blog actor in the option store.
	 *
	 * The blog actor has no users-table row, so its stamps cannot live in
	 * user meta.
	 *
	 * @covers ::queue_accept
	 * @covers ::add_stamp
	 */
	public function test_queue_accept_stores_stamp_for_blog_actor() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$blog_actor         = Actors::get_by_id( Actors::BLOG_USER_ID );
		$activity           = $this->create_feature_request_activity();
		$activity['object'] = $blog_actor->get_id();

		Feature_Request::queue_accept( $activity, Actors::BLOG_USER_ID );

		// The stamp is persisted and resolvable for the blog actor. Re-adding the
		// same instrument is idempotent and returns its existing stamp ID.
		$stamp_id = Feature_Request::add_stamp( Actors::BLOG_USER_ID, $activity['instrument'] );
		$this->assertSame(
			$activity['instrument'],
			Feature_Request::get_stamp( Actors::BLOG_USER_ID, $stamp_id ),
			'Instrument URL should be resolvable for the blog actor.'
		);

		// The Accept carries a resolvable stamp URL for actor 0.
		$outbox = get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'   => '_activitypub_activity_type',
						'value' => 'Accept',
					),
				),
			)
		);
		$this->assertNotEmpty( $outbox, 'Accept activity should be queued for the blog actor.' );

		$payload = json_decode( $outbox[0]->post_content, true );
		$this->assertSame( $blog_actor->get_id(), $payload['actor'], 'The Accept should be sent by the blog actor.' );
		$this->assertStringContainsString( 'actor=0', $payload['result'] );
		$this->assertStringContainsString( 'stamp=' . $stamp_id, $payload['result'] );
	}

	/**
	 * Test that blog-actor stamps are idempotent: a second FeatureRequest with the
	 * same instrument reuses the existing stamp.
	 *
	 * @covers ::queue_accept
	 * @covers ::add_stamp
	 */
	public function test_queue_accept_idempotent_for_blog_actor() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$activity           = $this->create_feature_request_activity();
		$activity['object'] = Actors::get_by_id( Actors::BLOG_USER_ID )->get_id();

		Feature_Request::queue_accept( $activity, Actors::BLOG_USER_ID );
		Feature_Request::queue_accept( $activity, Actors::BLOG_USER_ID );

		// The duplicate reuses the first slot and never allocates a second.
		$this->assertSame( $activity['instrument'], Feature_Request::get_stamp( Actors::BLOG_USER_ID, 1 ), 'The first blog stamp slot holds the instrument.' );
		$this->assertNull( Feature_Request::get_stamp( Actors::BLOG_USER_ID, 2 ), 'Duplicate FeatureRequests for the same instrument must not produce a second blog stamp.' );
	}

	/**
	 * Test that distinct instruments get distinct, resolvable blog stamp IDs and
	 * that re-adding an instrument is idempotent.
	 *
	 * @covers ::add_stamp
	 * @covers ::get_stamp
	 */
	public function test_add_stamp_allocates_distinct_ids_for_blog_actor() {
		$first  = Feature_Request::add_stamp( Actors::BLOG_USER_ID, 'https://remote.example.com/featured/1' );
		$second = Feature_Request::add_stamp( Actors::BLOG_USER_ID, 'https://remote.example.com/featured/2' );

		$this->assertNotSame( $first, $second, 'Distinct instruments must not reuse the same blog stamp ID.' );

		// Each ID resolves back to its own instrument.
		$this->assertSame( 'https://remote.example.com/featured/1', Feature_Request::get_stamp( Actors::BLOG_USER_ID, $first ) );
		$this->assertSame( 'https://remote.example.com/featured/2', Feature_Request::get_stamp( Actors::BLOG_USER_ID, $second ) );

		// Re-adding the first instrument reuses its slot.
		$this->assertSame( $first, Feature_Request::add_stamp( Actors::BLOG_USER_ID, 'https://remote.example.com/featured/1' ), 'Re-adding an instrument must reuse its stamp ID.' );
	}

	/**
	 * Test that FeatureRequests targeting the Application actor are rejected
	 * and never accepted, regardless of the site policy.
	 *
	 * @covers ::handle_feature_request
	 */
	public function test_handle_feature_request_rejects_application_actor() {
		update_option( 'activitypub_default_feature_policy', ACTIVITYPUB_INTERACTION_POLICY_ANYONE );

		$activity           = $this->create_feature_request_activity();
		$activity['object'] = Application::get_id();

		Feature_Request::handle_feature_request( $activity, self::$user_id );

		/*
		 * The Application actor is not resolvable as a FeatureRequest target
		 * (Actors::get_by_resource() has no branch for it), so the request
		 * takes the unresolvable-target path and is rejected.
		 */
		$rejects = get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'   => '_activitypub_activity_type',
						'value' => 'Reject',
					),
				),
			)
		);
		$this->assertNotEmpty( $rejects, 'FeatureRequests targeting the Application actor should be rejected.' );

		$accepts = get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'   => '_activitypub_activity_type',
						'value' => 'Accept',
					),
				),
			)
		);
		$this->assertEmpty( $accepts, 'The Application actor must never accept FeatureRequests, regardless of policy.' );
	}

	/**
	 * Test that a stamp is reused only for its exact instrument.
	 *
	 * @covers ::add_stamp
	 * @dataProvider lookalike_uri_provider
	 *
	 * @param string $stored    The instrument of another stamp.
	 * @param string $requested The instrument of this stamp.
	 */
	public function test_add_stamp_reuses_exact_instrument( $stored, $requested ) {
		$other_id = \add_user_meta( self::$user_id, Feature_Request::get_stamp_key(), $stored );
		$stamp_id = \add_user_meta( self::$user_id, Feature_Request::get_stamp_key(), $requested );

		$this->assertSame( $stamp_id, Feature_Request::add_stamp( self::$user_id, $requested ) );
		$this->assertSame( $other_id, Feature_Request::add_stamp( self::$user_id, $stored ) );

		\delete_user_meta( self::$user_id, Feature_Request::get_stamp_key() );
	}

	/**
	 * Test that a stamp only exists on the site that issued it.
	 *
	 * @covers ::get_stamp
	 * @covers ::get_stamp_key
	 */
	public function test_get_stamp_is_bound_to_the_site() {
		$instrument = 'https://remote.example/collections/1';
		$stamp_id   = Feature_Request::add_stamp( self::$user_id, $instrument );

		$this->assertSame( $instrument, Feature_Request::get_stamp( self::$user_id, $stamp_id ) );

		// The same user's stamps under the key of another site, and without a site.
		$other_site = \add_user_meta( self::$user_id, 'other_' . Feature_Request::STAMP_META_KEY, $instrument );
		$no_site    = \add_user_meta( self::$user_id, Feature_Request::STAMP_META_KEY, $instrument );

		$this->assertNull( Feature_Request::get_stamp( self::$user_id, $other_site ) );
		$this->assertNull( Feature_Request::get_stamp( self::$user_id, $no_site ) );
		$this->assertSame( $stamp_id, Feature_Request::add_stamp( self::$user_id, $instrument ), 'Only the stamp of this site is reused.' );
	}

	/**
	 * Test that every response to a FeatureRequest is addressed only to the requester.
	 *
	 * @dataProvider response_methods
	 * @covers ::queue_accept
	 * @covers ::queue_reject
	 *
	 * @param string $method The responder.
	 * @param string $type   The response type.
	 */
	public function test_response_addresses_only_the_requester( $method, $type ) {
		$activity           = $this->create_feature_request_activity();
		$activity['object'] = array(
			'id'        => Actors::get_by_id( self::$user_id )->get_id(),
			'type'      => 'Person',
			'to'        => array( 'https://one.example/users/a' ),
			'cc'        => array( 'https://www.w3.org/ns/activitystreams#Public', 'https://two.example/users/b' ),
			'bto'       => array( 'https://four.example/users/d' ),
			'bcc'       => array( 'https://five.example/users/e' ),
			'audience'  => array( 'https://six.example/groups/f' ),
			'inReplyTo' => 'https://seven.example/notes/g',
		);

		if ( 'queue_accept' === $method ) {
			Feature_Request::queue_accept( $activity, self::$user_id );
		} else {
			Feature_Request::queue_reject( $activity, self::$user_id );
		}

		$outbox = get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				'author'      => self::$user_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'   => '_activitypub_activity_type',
						'value' => $type,
					),
				),
			)
		);
		$this->assertCount( 1, $outbox );

		$response = json_decode( $outbox[0]->post_content, true );
		$this->assertSame( array( $activity['actor'] ), $response['to'] );
		foreach ( array( 'cc', 'bto', 'bcc', 'audience', 'inReplyTo' ) as $property ) {
			$this->assertArrayNotHasKey( $property, $response, \sprintf( 'The %s must not carry a %s.', $type, $property ) );
			$this->assertArrayNotHasKey( $property, $response['object'], \sprintf( 'The answered activity must not carry a %s.', $property ) );
		}
		$this->assertFalse( is_activity_public( $response ), 'A response is never public.' );
		$this->assertSame( $activity['id'], $response['object']['id'] );
	}

	/**
	 * Every responder of the handler.
	 *
	 * @return array[]
	 */
	public function response_methods() {
		return array(
			'accept' => array( 'queue_accept', 'Accept' ),
			'reject' => array( 'queue_reject', 'Reject' ),
		);
	}
}
