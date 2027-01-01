<?php
/**
 * Unit tests for the Activitypub Accept handler.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Handler;

use Activitypub\Collection\Following;
use Activitypub\Collection\Remote_Actors;
use Activitypub\Handler\Accept;
use Activitypub\Handler\Reject;
use Activitypub\Proxy;
use Activitypub\Tests\Quote_Post_Fixtures;
use Activitypub\Tests\Remote_Request_Stub;
use Activitypub\Tests\Uri_Test_Cases;

use function Activitypub\get_object_id;
use function Activitypub\object_to_uri;

/**
 * Class Test_Accept
 *
 * @coversDefaultClass \Activitypub\Handler\Accept
 */
class Test_Accept extends \WP_UnitTestCase {
	use Quote_Post_Fixtures;
	use Remote_Request_Stub;
	use Uri_Test_Cases;

	/**
	 * Test user ID.
	 *
	 * @var int
	 */
	protected static $user_id;

	/**
	 * Create fake data before tests run.
	 *
	 * @param \WP_UnitTest_Factory $factory Helper that creates fake data.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::$user_id = $factory->user->create(
			array(
				'role' => 'author',
			)
		);
		\get_user_by( 'id', self::$user_id )->add_cap( 'activitypub' );
	}

	/**
	 * Mock the remote objects the quote tests fetch.
	 */
	public function set_up() {
		parent::set_up();

		$this->add_quoted_object_mock();
	}

	/**
	 * Remove the remote object mock.
	 */
	public function tear_down() {
		$this->remove_quoted_object_mock();
		parent::tear_down();
	}

	/**
	 * Test validate_object with various scenarios.
	 *
	 * @dataProvider validate_object_provider
	 * @covers ::validate_object
	 *
	 * @param array  $request_data     The request data to test.
	 * @param bool   $input_valid      The input valid state.
	 * @param bool   $expected_result  The expected validation result.
	 * @param string $description      Description of the test case.
	 */
	public function test_validate_object( $request_data, $input_valid, $expected_result, $description ) {
		$request = $this->createMock( 'WP_REST_Request' );
		$request->method( 'get_json_params' )->willReturn( $request_data );

		$result = Accept::validate_object( $input_valid, 'param', $request );

		$this->assertEquals( $expected_result, $result, $description );
	}

	/**
	 * Data provider for validate_object tests.
	 *
	 * @return array Test cases with request data, input valid state, expected result, and description.
	 */
	public function validate_object_provider() {
		return array(
			// Invalid cases.
			'missing_type'            => array(
				array(),
				true,
				false,
				'Should return false when type is missing',
			),
			'missing_required_fields' => array(
				array(
					'type'  => 'Accept',
					'actor' => 'foo',
				),
				true,
				false,
				'Should return false when required fields are missing',
			),
			// Valid cases - non-Accept type should pass through.
			'type_not_accept'         => array(
				array( 'type' => 'Follow' ),
				true,
				true,
				'Should return true when type is not Accept',
			),
			// Valid Accept activity.
			'valid_accept_activity'   => array(
				array(
					'type'   => 'Accept',
					'actor'  => 'foo',
					'object' => array(
						'id'     => 'bar',
						'actor'  => 'foo',
						'type'   => 'Follow',
						'object' => 'foo',
					),
				),
				true,
				true,
				'Should return true for valid Accept activity',
			),
			// Test with input_valid false.
			'input_valid_false'       => array(
				array( 'type' => 'Follow' ),
				false,
				false,
				'Should preserve input_valid when type is not Accept',
			),
		);
	}

	/**
	 * Functional test: handle_accept moves user from pending to following meta.
	 */
	public function test_handle_accept_moves_user_from_pending_to_following() {
		$user_id     = self::$user_id;
		$object_guid = 'https://example.com/actor/123';
		$outbox_guid = 'https://example.com/outbox/123';

		$outbox_post_id = self::factory()->post->create(
			array(
				'post_type'   => 'ap_outbox',
				'post_status' => 'publish',
				'guid'        => $outbox_guid,
			)
		);

		\add_post_meta( $outbox_post_id, '_activitypub_activity_type', 'Follow' );

		// Create remote actor post.
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => Remote_Actors::POST_TYPE,
				'post_status' => 'publish',
				'guid'        => $object_guid,
			)
		);

		// Add user to pending.
		\add_post_meta( $post_id, Following::PENDING_META_KEY, (string) $user_id );

		// Confirm precondition.
		$pending = \get_post_meta( $post_id, Following::PENDING_META_KEY, false );
		$this->assertContains( (string) $user_id, $pending );

		// Prepare accept array as expected by handle_accept, using the real outbox guid.
		$accept = array(
			'type'   => 'Accept',
			'actor'  => $object_guid,
			'object' => array(
				'id'     => $outbox_guid,
				'actor'  => 'https://example.com/actor/123',
				'type'   => 'Follow',
				'object' => $object_guid,
			),
		);

		// Call the handler.
		Accept::handle_accept( $accept, $user_id );

		\clean_post_cache( $post_id );

		// Assert: user_id is now in _activitypub_followed_by.
		$following = \get_post_meta( $post_id, Following::FOLLOWING_META_KEY, false );
		$this->assertContains( (string) $user_id, $following );

		// Assert: user_id is no longer in _activitypub_followed_by_pending.
		$pending = \get_post_meta( $post_id, Following::PENDING_META_KEY, false );
		$this->assertNotContains( (string) $user_id, $pending );
	}

	/**
	 * An Accept confirms a Follow that was sent from wp-admin.
	 *
	 * In wp-admin, the update in `Outbox::add()` writes the outbox guid back through
	 * `wp_kses_data()`, which writes `&` as `&#38;` since WordPress 7.2. The Accept names the
	 * Follow by the ID it was sent with, so the follow stayed pending.
	 *
	 * @covers ::handle_accept
	 */
	public function test_handle_accept_for_follow_sent_from_admin() {
		$actor_uri = 'https://example.com/users/followed';
		$actor_id  = Remote_Actors::create( $this->actor_for_uri( $actor_uri ) );
		$this->assertIsInt( $actor_id );

		$outbox_id = $this->with_admin_guid_filters(
			static function () use ( $actor_id ) {
				return Following::follow( $actor_id, self::$user_id );
			}
		);
		$this->assertIsInt( $outbox_id );
		$this->assertSame( Following::PENDING, Following::check_status( self::$user_id, $actor_id ) );

		// The Follow as it was sent, with the ID the remote server answers with.
		$follow = \json_decode( \get_post_field( 'post_content', $outbox_id ), true );

		Accept::handle_accept(
			array(
				'type'   => 'Accept',
				'actor'  => $actor_uri,
				'object' => array(
					'id'     => $follow['id'],
					'type'   => 'Follow',
					'actor'  => $follow['actor'],
					'object' => $actor_uri,
				),
			),
			self::$user_id
		);

		\clean_post_cache( $actor_id );
		$this->assertSame( Following::ACCEPTED, Following::check_status( self::$user_id, $actor_id ) );
	}

	/**
	 * An Accept whose sender is not the followed actor must be ignored.
	 *
	 * Guards against a same-instance actor accepting a Follow that targeted a
	 * different actor by referencing that pending Follow's outbox GUID.
	 */
	public function test_handle_accept_rejects_actor_object_mismatch() {
		$user_id     = self::$user_id;
		$object_guid = 'https://example.com/actor/123';
		$outbox_guid = 'https://example.com/outbox/123';

		$outbox_post_id = self::factory()->post->create(
			array(
				'post_type'   => 'ap_outbox',
				'post_status' => 'publish',
				'guid'        => $outbox_guid,
			)
		);
		\add_post_meta( $outbox_post_id, '_activitypub_activity_type', 'Follow' );

		$post_id = self::factory()->post->create(
			array(
				'post_type'   => Remote_Actors::POST_TYPE,
				'post_status' => 'publish',
				'guid'        => $object_guid,
			)
		);
		\add_post_meta( $post_id, Following::PENDING_META_KEY, (string) $user_id );

		// The Accept is sent by a different actor than the one that was followed.
		$accept = array(
			'type'   => 'Accept',
			'actor'  => 'https://example.com/actor/999',
			'object' => array(
				'id'     => $outbox_guid,
				'actor'  => 'https://example.com/actor/123',
				'type'   => 'Follow',
				'object' => $object_guid,
			),
		);

		Accept::handle_accept( $accept, $user_id );

		\clean_post_cache( $post_id );

		// The relationship must stay pending and must not be marked as followed.
		$this->assertNotContains( (string) $user_id, \get_post_meta( $post_id, Following::FOLLOWING_META_KEY, false ) );
		$this->assertContains( (string) $user_id, \get_post_meta( $post_id, Following::PENDING_META_KEY, false ) );
	}

	/**
	 * A non-Follow Accept (e.g. a quote request) is left untouched by the Follow logic.
	 *
	 * The sender/followed-actor guard is scoped to the Follow branch, so it must not
	 * affect other Accept types.
	 */
	public function test_handle_accept_ignores_non_follow_activity() {
		$user_id     = self::$user_id;
		$object_guid = 'https://example.com/actor/456';
		$outbox_guid = 'https://example.com/outbox/456';

		// The outbox item is a QuoteRequest, not a Follow.
		$outbox_post_id = self::factory()->post->create(
			array(
				'post_type'   => 'ap_outbox',
				'post_status' => 'publish',
				'guid'        => $outbox_guid,
			)
		);
		\add_post_meta( $outbox_post_id, '_activitypub_activity_type', 'QuoteRequest' );

		$post_id = self::factory()->post->create(
			array(
				'post_type'   => Remote_Actors::POST_TYPE,
				'post_status' => 'publish',
				'guid'        => $object_guid,
			)
		);
		\add_post_meta( $post_id, Following::PENDING_META_KEY, (string) $user_id );

		$accept = array(
			'type'   => 'Accept',
			'actor'  => $object_guid,
			'object' => array(
				'id'     => $outbox_guid,
				'type'   => 'QuoteRequest',
				'object' => $object_guid,
			),
		);

		Accept::handle_accept( $accept, $user_id );

		\clean_post_cache( $post_id );

		// A non-Follow Accept must not change the following state.
		$this->assertEmpty( \get_post_meta( $post_id, Following::FOLLOWING_META_KEY, false ) );
		$this->assertContains( (string) $user_id, \get_post_meta( $post_id, Following::PENDING_META_KEY, false ) );
	}

	/*
	 * ------------------------------------------------------------------
	 * Accepts of our own QuoteRequests (FEP-044f).
	 * ------------------------------------------------------------------
	 */

	/**
	 * A valid Accept stores the stamp and queues an Update.
	 *
	 * @covers ::accept_quote_request
	 */
	public function test_accept_stores_stamp_and_updates() {
		$post_id = $this->create_quote_post();
		$filter  = $this->mock_stamp( $post_id );
		$before  = $this->count_updates( $post_id );

		$authorized = array();
		$track      = function ( $accept, $user_ids, $success, $context ) use ( &$authorized ): void {
			if ( $success ) {
				$authorized[] = array( $context->ID, object_to_uri( $accept['result'] ?? '' ) );
			}
		};
		\add_action( 'activitypub_handled_accept', $track, 10, 4 );

		Accept::handle_accept( $this->build_accept( $post_id ), self::$user_id );

		\remove_action( 'activitypub_handled_accept', $track, 10 );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );

		$this->assertSame( 'https://remote.example/stamps/1', \get_post_meta( $post_id, '_activitypub_quote_authorization', true ) );
		$this->assertSame( $before + 1, $this->count_updates( $post_id ) );
		$this->assertSame( array( array( $post_id, 'https://remote.example/stamps/1' ) ), $authorized );
	}

	/**
	 * The one-shot stamp check does not populate the shared cache.
	 *
	 * @covers ::accept_quote_request
	 */
	public function test_accept_does_not_cache_the_stamp() {
		$this->stub_remote_requests();
		$id                            = 'https://example.com/stamps/1';
		$actor                         = 'https://example.com/users/alice';
		$quoted_id                     = 'https://example.com/notes/1';
		$this->responses[ $quoted_id ] = array(
			'id'           => $quoted_id,
			'type'         => 'Note',
			'attributedTo' => $actor,
		);
		$this->responses[ $actor ]     = array(
			'id'    => $actor,
			'type'  => 'Person',
			'inbox' => $actor . '/inbox',
		);
		$post_id                       = $this->create_quote_post( $quoted_id );
		$accept                        = $this->build_accept( $post_id, $id, $actor );
		$this->responses[ $id ]        = array(
			'id'                => $id,
			'type'              => 'QuoteAuthorization',
			'attributedTo'      => $accept['actor'],
			'interactingObject' => get_object_id( \get_post( $post_id ) ),
			'interactionTarget' => $quoted_id,
		);

		Accept::handle_accept( $accept, self::$user_id );
		$this->assertSame( $id, \get_post_meta( $post_id, '_activitypub_quote_authorization', true ) );
		$before                 = $this->requests;
		$this->responses[ $id ] = 410;
		$result                 = Proxy::get( $id );
		$this->unstub_remote_requests();

		$this->assertWPError( $result );
		$this->assertSame( $before + 1, $this->requests, 'The stamp is fetched again instead of serving the accepted copy.' );
	}

	/**
	 * An authorized quote reaches the handler's own action, the way every other Accept does.
	 *
	 * @covers ::accept_quote_request
	 */
	public function test_accept_quote_request_fires_the_handled_action() {
		$post_id = $this->create_quote_post();

		$handled = array();
		$track   = function ( $accept, $user_ids, $success, $context ) use ( &$handled ): void {
			$handled[] = array( $success, $context instanceof \WP_Post ? $context->ID : null );
		};
		\add_action( 'activitypub_handled_accept', $track, 10, 4 );

		$filter = $this->mock_stamp( $post_id );
		Accept::handle_accept( $this->build_accept( $post_id ), self::$user_id );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );

		\remove_action( 'activitypub_handled_accept', $track, 10 );

		$this->assertSame( array( array( true, $post_id ) ), $handled );
	}

	/**
	 * Accepts from the wrong actor, with a stamp that does not bind this post, or with a foreign stamp host are ignored.
	 *
	 * @covers ::accept_quote_request
	 */
	public function test_accept_ignored_when_sender_or_stamp_invalid() {
		$post_id = $this->create_quote_post();

		// A stamp that does not authorize the post is reported through the handler's own action.
		$invalid = 0;
		$track   = function ( $accept, $user_ids, $success ) use ( &$invalid ): void {
			if ( ! $success ) {
				++$invalid;
			}
		};
		\add_action( 'activitypub_handled_accept', $track, 10, 3 );

		// A sender who is not the quoted author is refused before the stamp is even looked at.
		$filter = $this->mock_stamp( $post_id );
		Accept::handle_accept( $this->build_accept( $post_id, 'https://remote.example/stamps/1', 'https://remote.example/users/mallory' ), self::$user_id );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );
		$this->assertEmpty( \get_post_meta( $post_id, '_activitypub_quote_authorization', true ) );
		$this->assertSame( 0, $invalid );

		$bad_stamps = array(
			array( 'interactingObject' => 'https://elsewhere.example/other' ),
			array( 'interactionTarget' => 'https://remote.example/notes/2' ),
			array( 'attributedTo' => 'https://remote.example/users/mallory' ),
			array( 'type' => 'Note' ),
		);

		foreach ( $bad_stamps as $i => $overrides ) {
			$filter = $this->mock_stamp( $post_id, $overrides );
			Accept::handle_accept( $this->build_accept( $post_id ), self::$user_id );
			\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );
			$this->assertEmpty( \get_post_meta( $post_id, '_activitypub_quote_authorization', true ), \key( $overrides ) );
			$this->assertSame( $i + 1, $invalid, \key( $overrides ) );
		}

		\remove_action( 'activitypub_handled_accept', $track, 10 );

		// A stamp on another host than the sender is never fetched.
		$fetched_urls = array();
		$fetched      = function ( $pre, $url ) use ( &$fetched_urls ) {
			$fetched_urls[] = $url;
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $fetched, 9, 2 );
		Accept::handle_accept( $this->build_accept( $post_id, 'https://other.example/stamps/1' ), self::$user_id );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $fetched, 9 );
		$this->assertEmpty( \get_post_meta( $post_id, '_activitypub_quote_authorization', true ) );
		$this->assertNotContains( 'https://other.example/stamps/1', $fetched_urls );
	}

	/**
	 * The stored block URL may differ from the stamp's canonical interactionTarget.
	 *
	 * The Quote block stores whatever URL the author pasted in, which is often a web URL
	 * rather than the canonical object id the QuoteAuthorization stamp names.
	 *
	 * @covers ::accept_quote_request
	 */
	public function test_accept_stores_stamp_when_block_url_is_not_canonical() {
		$block_url  = 'https://remote.example/@alice/1';
		$canonical  = 'https://remote.example/notes/1';
		$quoted_map = function ( $pre, $url ) use ( $block_url, $canonical ) {
			if ( $block_url === $url ) {
				return array(
					'id'           => $canonical,
					'type'         => 'Note',
					'attributedTo' => 'https://remote.example/users/alice',
				);
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $quoted_map, 10, 2 );

		$post_id = $this->create_quote_post( $block_url );
		$filter  = $this->mock_stamp( $post_id );
		$before  = $this->count_updates( $post_id );

		$authorized = array();
		$track      = function ( $accept, $user_ids, $success, $context ) use ( &$authorized ): void {
			if ( $success ) {
				$authorized[] = array( $context->ID, object_to_uri( $accept['result'] ?? '' ) );
			}
		};
		\add_action( 'activitypub_handled_accept', $track, 10, 4 );

		$requests = $this->get_quote_requests( $post_id );
		$accept   = array(
			'type'   => 'Accept',
			'actor'  => 'https://remote.example/users/alice',
			'object' => array(
				'id'         => $requests ? $requests[0]->guid : '',
				'type'       => 'QuoteRequest',
				'actor'      => \get_author_posts_url( self::$user_id ),
				'object'     => $block_url,
				'instrument' => get_object_id( \get_post( $post_id ) ),
			),
			'result' => 'https://remote.example/stamps/1',
		);

		Accept::handle_accept( $accept, self::$user_id );

		\remove_action( 'activitypub_handled_accept', $track, 10 );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $quoted_map );

		$this->assertSame( $block_url, \get_post_meta( $post_id, '_activitypub_quote_request', true ) );
		$this->assertSame( 'https://remote.example/stamps/1', \get_post_meta( $post_id, '_activitypub_quote_authorization', true ) );
		$this->assertSame( $before + 1, $this->count_updates( $post_id ) );
		$this->assertSame( array( array( $post_id, 'https://remote.example/stamps/1' ) ), $authorized );
	}


	/**
	 * An Accept for a request the post has since superseded is ignored.
	 *
	 * @covers ::accept_quote_request
	 */
	public function test_accept_for_superseded_url_ignored() {
		$post_id = $this->create_quote_post();
		$accept  = $this->build_accept( $post_id );
		\update_post_meta( $post_id, '_activitypub_quote_request', 'https://remote.example/notes/2' );
		$before = $this->count_updates( $post_id );

		$authorized = 0;
		$track      = function ( $accept, $user_ids, $success ) use ( &$authorized ): void {
			if ( $success ) {
				++$authorized;
			}
		};
		\add_action( 'activitypub_handled_accept', $track, 10, 3 );

		$filter = $this->mock_stamp( $post_id );
		Accept::handle_accept( $accept, self::$user_id );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );
		\remove_action( 'activitypub_handled_accept', $track, 10 );

		$this->assertEmpty( \get_post_meta( $post_id, '_activitypub_quote_authorization', true ) );
		$this->assertSame( 'https://remote.example/notes/2', \get_post_meta( $post_id, '_activitypub_quote_request', true ) );
		$this->assertSame( $before, $this->count_updates( $post_id ) );
		$this->assertSame( 0, $authorized );
	}

	/**
	 * An Accept after an earlier Reject clears the rejection.
	 *
	 * @covers ::accept_quote_request
	 */
	public function test_accept_after_reject_clears_rejected() {
		$post_id = $this->create_quote_post();

		Reject::handle_reject( $this->build_reject( $post_id ), self::$user_id );
		$this->assertSame( '1', \get_post_meta( $post_id, '_activitypub_quote_rejected', true ) );

		$filter = $this->mock_stamp( $post_id );
		Accept::handle_accept( $this->build_accept( $post_id ), self::$user_id );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );

		$this->assertSame( 'https://remote.example/stamps/1', \get_post_meta( $post_id, '_activitypub_quote_authorization', true ) );
		$this->assertEmpty( \get_post_meta( $post_id, '_activitypub_quote_rejected', true ) );
	}
}
