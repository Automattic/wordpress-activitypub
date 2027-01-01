<?php
/**
 * Test file for Actors_Inbox_Controller.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Rest;

use Activitypub\Application;
use Activitypub\Collection\Actors;
use Activitypub\Collection\Followers;
use Activitypub\Collection\Inbox as Inbox_Collection;
use Activitypub\Collection\Outbox;
use Activitypub\Handler\Feature_Request;
use Activitypub\OAuth\Scope;
use Activitypub\Rest\Server;
use Activitypub\Tests\OAuth_Token_Stub;

use function Activitypub\get_authority;

/**
 * Test class for Actors_Inbox_Controller.
 *
 * @group rest
 * @coversDefaultClass \Activitypub\Rest\Actors_Inbox_Controller
 */
class Test_Actors_Inbox_Controller extends \Activitypub\Tests\Test_REST_Controller_Testcase {
	use OAuth_Token_Stub;

	/**
	 * Test user ID.
	 *
	 * @var int
	 */
	protected static $user_id;

	/**
	 * Editor user ID.
	 *
	 * @var int
	 */
	protected static $editor_id;

	/**
	 * Post ID.
	 *
	 * @var int
	 */
	protected static $post_id;

	/**
	 * Create fake data before tests run.
	 */
	public static function set_up_before_class() {
		self::$user_id   = self::factory()->user->create( array( 'role' => 'author' ) );
		self::$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		self::$post_id   = self::factory()->post->create(
			array(
				'post_author'  => self::$user_id,
				'post_title'   => 'Test Post',
				'post_content' => 'Test Content',
				'post_status'  => 'publish',
			)
		);
	}

	/**
	 * Set up the test.
	 */
	public function set_up() {
		parent::set_up();

		\add_option( 'permalink_structure', '/%postname%/' );

		Server::init();
	}

	/**
	 * Tear down the test.
	 */
	public function tear_down() {
		$this->set_oauth_current_token( null );
		\delete_option( 'permalink_structure' );

		parent::tear_down();
	}

	/**
	 * Test the inbox signature issue.
	 */
	public function test_inbox_signature_issue() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_false' );

		$json = array(
			'id'     => 'https://remote.example/@id',
			'type'   => 'Follow',
			'actor'  => 'https://remote.example/@test',
			'object' => 'https://local.example/@test',
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/1/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );

		$this->assertEquals( 401, $response->get_status() );
		$this->assertEquals( 'activitypub_signature_verification', $response->get_data()['code'] );
	}

	/**
	 * A delivery can address only the actor in the matched URL.
	 */
	public function test_inbox_recipient_comes_from_the_path() {
		$body = array(
			'id'     => 'https://remote.example/offer',
			'type'   => 'Offer',
			'actor'  => 'https://remote.example/alice',
			'object' => 'https://remote.example/item',
		);

		$recipients = array();
		$received   = static function ( $data, $recipient ) use ( &$recipients ) {
			$recipients[] = (int) $recipient;
		};
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\add_action( 'activitypub_inbox_offer', $received, 10, 2 );
		foreach ( array( false, true ) as $collision ) {
			$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/' . self::$user_id . '/inbox' );
			if ( $collision ) {
				$body['user_id'] = self::$editor_id;
			}
			$request->set_header( 'Content-Type', 'application/activity+json' );
			$request->set_body( \wp_json_encode( $body ) );
			$request->set_body_params( array( 'user_id' => self::$editor_id ) );
			$response = \rest_do_request( $request );
			$this->assertSame( $collision ? 400 : 202, $response->get_status() );
		}
		$this->assertSame( array( self::$user_id ), $recipients );
		\remove_action( 'activitypub_inbox_offer', $received );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
	}

	/**
	 * Test missing attribute.
	 */
	public function test_missing_attribute() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$json = array(
			'id'    => 'https://remote.example/@id',
			'type'  => 'Follow',
			'actor' => 'https://remote.example/@test',
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/1/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'rest_missing_callback_param', $response->get_data()['code'] );
		$this->assertEquals( 'object', $response->get_data()['data']['params'][0] );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
	}

	/**
	 * Test that activity types that are not text are rejected.
	 *
	 * @covers ::register_routes
	 */
	public function test_create_item_rejects_activity_type_that_is_not_text() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		foreach ( array( array( array( 'Create' ) ), array( 'name' => 'Create' ), 1 ) as $type ) {
			$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/1/inbox' );
			$request->set_header( 'Content-Type', 'application/activity+json' );
			$request->set_body(
				\wp_json_encode(
					array(
						'id'     => 'https://remote.example/@id',
						'type'   => $type,
						'actor'  => 'https://remote.example/@test',
						'object' => array(
							'id'      => 'https://remote.example/post/test',
							'type'    => 'Note',
							'content' => 'Hi.',
						),
					)
				)
			);

			$response = \rest_do_request( $request );

			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		}

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
	}

	/**
	 * Data provider for actors that cannot be read.
	 *
	 * @return array[] Test cases: [ actor ].
	 */
	public function data_unreadable_actor() {
		return array(
			'object without id' => array( array( 'type' => 'Person' ) ),
			'empty object'      => array( new \stdClass() ),
			'empty list'        => array( array() ),
			'empty string'      => array( '' ),
			'list without ids'  => array( array( array( 'type' => 'Person' ) ) ),
		);
	}

	/**
	 * A delivery whose actor cannot be read is rejected, whatever its type.
	 *
	 * @dataProvider data_unreadable_actor
	 * @covers ::register_routes
	 *
	 * @param mixed $actor The actor value.
	 */
	public function test_unreadable_actor_is_rejected( $actor ) {
		$types = array( 'Create', 'Update', 'Delete', 'Undo', 'Follow', 'Like', 'Announce', 'Accept', 'Reject', 'Move', 'QuoteRequest', 'FeatureRequest' );

		foreach ( $types as $type ) {
			$json = array(
				'id'         => 'https://remote.example/activities/1',
				'type'       => $type,
				'actor'      => $actor,
				'object'     => array(
					'id'      => 'https://other.example/notes/1',
					'type'    => 'Note',
					'content' => 'Hello',
				),
				// Only a QuoteRequest and a FeatureRequest need it.
				'instrument' => 'https://remote.example/notes/2',
			);

			$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/1/inbox' );
			$request->set_header( 'Content-Type', 'application/activity+json' );
			$request->set_body( \wp_json_encode( $json ) );

			$response = \rest_do_request( $request );

			// Some types check their object first, before the sender is checked.
			$this->assertSame( 400, $response->get_status(), $type );
			$this->assertContains( $response->get_data()['code'], array( 'activitypub_actor_without_id', 'rest_invalid_param' ), $type );
		}
	}

	/**
	 * An inbox activity that omits `actor` but is signed (e.g. Mastodon's FeatureRequest,
	 * FEP-7aa9) must be accepted: the actor is backfilled from the signature keyId, the
	 * activity is stored, and the handler can respond.
	 *
	 * Without the backfill this 400s as a missing `actor` parameter and never reaches the
	 * inbox or the handler, so no Accept is ever sent.
	 */
	public function test_actorless_signed_feature_request_is_stored_and_accepted() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_default_feature_policy', ACTIVITYPUB_INTERACTION_POLICY_ANYONE );
		Feature_Request::init();

		$object_uri = Actors::get_by_id( self::$user_id )->get_id();
		$actor_uri  = 'https://remote.example/users/curator';
		$json       = array(
			'id'         => 'https://remote.example/activities/feat-1',
			'type'       => 'FeatureRequest',
			'object'     => $object_uri,
			'instrument' => 'https://remote.example/users/curator/featured',
		);

		// The featured collection belongs to the curator, so the request can be approved.
		$collection = static function ( $pre, $id ) use ( $json, $actor_uri ) {
			if ( $json['instrument'] !== $id ) {
				return $pre;
			}

			return array(
				'id'           => $id,
				'type'         => 'FeaturedCollection',
				'attributedTo' => $actor_uri,
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $collection, 10, 2 );

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/' . self::$user_id . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_header( 'Signature', \sprintf( 'keyId="%s#main-key",algorithm="rsa-sha256",headers="(request-target) host date digest",signature="abc"', $actor_uri ) );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );

		$this->assertEquals( 202, $response->get_status(), 'Signed actor-less FeatureRequest should be accepted, not rejected as a missing parameter.' );

		// The activity was stored with the signature-derived actor.
		$inbox_item = Inbox_Collection::get_by_guid( 'https://remote.example/activities/feat-1' );
		$this->assertInstanceOf( \WP_Post::class, $inbox_item );
		$this->assertSame( $actor_uri, \get_post_meta( $inbox_item->ID, '_activitypub_activity_remote_actor', true ) );

		// An Accept was queued, addressed to the keyId-derived curator.
		$outbox = \get_posts(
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
		$this->assertNotEmpty( $outbox, 'An Accept should be queued for the FeatureRequest.' );

		$payload = \json_decode( $outbox[0]->post_content, true );
		$this->assertContains( $actor_uri, (array) $payload['to'], 'The Accept must be addressed to the requesting curator.' );

		\delete_option( 'activitypub_default_feature_policy' );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $collection, 10 );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\remove_action( 'activitypub_inbox_feature_request', array( Feature_Request::class, 'handle_feature_request' ) );
		\remove_action( 'activitypub_rest_inbox_disallowed', array( Feature_Request::class, 'handle_blocked_request' ) );
		\remove_filter( 'activitypub_validate_object', array( Feature_Request::class, 'validate_object' ) );
	}

	/**
	 * Test follow request.
	 */
	public function test_follow_request() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$json = array(
			'id'     => 'https://remote.example/@id',
			'type'   => 'Follow',
			'actor'  => 'https://remote.example/@test',
			'object' => 'https://local.example/@test',
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/1/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		// Dispatch the request.
		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
	}

	/**
	 * A Follow of another server's actor, delivered to a local inbox, adds no follower.
	 *
	 * @covers ::create_item
	 */
	public function test_follow_of_other_actor_adds_no_follower() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$actor_url              = 'https://example.com/users/alice';
		$mock_metadata_callback = function () use ( $actor_url ) {
			return array(
				'id'                => $actor_url,
				'type'              => 'Person',
				'preferredUsername' => 'alice',
				'inbox'             => 'https://example.com/inbox',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $mock_metadata_callback );

		$json = array(
			'id'     => 'https://example.com/activities/follow-bob',
			'type'   => 'Follow',
			'actor'  => $actor_url,
			'object' => 'https://remote.example/actors/1',
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/' . self::$user_id . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );

		\remove_filter( 'pre_get_remote_metadata_by_actor', $mock_metadata_callback );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$this->assertEquals( 202, $response->get_status() );
		$this->assertCount( 0, Followers::get_many( self::$user_id ), 'A Follow of another actor should not add a follower.' );
	}

	/**
	 * Test that deliveries to the retired Application actor's inbox are handled by the shared inbox.
	 *
	 * Remote servers that cached the pre-extraction Application actor document still
	 * deliver to /actors/-1/inbox; those requests must not 404.
	 *
	 * @covers ::create_item
	 * @covers ::validate_inbox_user_id
	 */
	public function test_legacy_application_inbox_delegates_to_shared_inbox() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\add_filter( 'pre_http_request', array( $this, 'mock_remote_404' ) );

		$shared_follows = \did_action( 'activitypub_inbox_shared_follow' );

		$json = array(
			'id'     => 'https://remote.example/activities/follow-app',
			'type'   => 'Follow',
			'actor'  => 'https://remote.example/users/alice',
			'object' => Application::get_id(),
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/-1/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );

		$this->assertEquals( 202, $response->get_status(), 'The retired Application inbox should still accept deliveries.' );
		$this->assertSame( $shared_follows + 1, \did_action( 'activitypub_inbox_shared_follow' ), 'The delivery should be handled by the shared inbox, which rejects Follows aimed at the Application.' );

		\remove_filter( 'pre_http_request', array( $this, 'mock_remote_404' ) );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
	}

	/**
	 * Short-circuit remote requests with a 404 response.
	 *
	 * @return array A mocked 404 response.
	 */
	public function mock_remote_404() {
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 404,
				'message' => 'Not Found',
			),
		);
	}

	/**
	 * Test that the legacy Application inbox is write-only.
	 *
	 * @covers ::validate_inbox_user_id
	 */
	public function test_legacy_application_inbox_is_not_readable() {
		$request  = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/-1/inbox' );
		$response = \rest_do_request( $request );

		$this->assertGreaterThanOrEqual( 400, $response->get_status(), 'The retired Application inbox should not be readable.' );
	}

	/**
	 * Test create request with a remote actor.
	 */
	public function test_create_request() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		// Invalid request, because of an invalid object.
		$json = array(
			'id'     => 'https://remote.example/@id',
			'type'   => 'Create',
			'actor'  => 'https://remote.example/@test',
			'object' => 'https://local.example/@test',
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/1/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		// Dispatch the request.
		$response = \rest_do_request( $request );
		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'rest_invalid_param', $response->get_data()['code'] );

		// Valid request, because of a valid object.
		$json['object'] = array(
			'id'        => 'https://remote.example/post/test',
			'type'      => 'Note',
			'content'   => 'Hello, World!',
			'inReplyTo' => 'https://local.example/post/test',
			'published' => '2020-01-01T00:00:00Z',
		);
		$request        = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/1/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		// Dispatch the request.
		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		// Image-only replies must pass the same REST validation as text replies.
		\update_option( 'activitypub_allow_comment_images', '1' );
		unset( $json['object']['content'] );
		$json['id']                  .= '/image';
		$json['object']['id']        .= '/image';
		$json['object']['attachment'] = array(
			'type' => 'Image',
			'url'  => 'https://example.com/photo.jpg',
		);
		$request                      = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/1/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );
		$this->assertSame( 202, \rest_do_request( $request )->get_status() );
		foreach ( array(
			42,
			true,
			array(
				'type' => 'Image',
				'url'  => 42,
			),
			'/photo.jpg',
			'//remote.example/photo.jpg',
		) as $url ) {
			$json['object']['attachment']['url'] = $url;
			$request->set_body( \wp_json_encode( $json ) );
			$this->assertSame( 400, \rest_do_request( $request )->get_status() );
		}
		\delete_option( 'activitypub_allow_comment_images' );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
	}

	/**
	 * Test update request.
	 */
	public function test_update_request() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$json = array(
			'id'     => 'https://remote.example/@id',
			'type'   => 'Update',
			'actor'  => 'https://remote.example/@test',
			'object' => array(
				'id'        => 'https://remote.example/post/test',
				'type'      => 'Note',
				'content'   => 'Hello, World!',
				'inReplyTo' => 'https://local.example/post/test',
				'published' => '2020-01-01T00:00:00Z',
			),
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/1/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		// Dispatch the request.
		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
	}

	/**
	 * Test like request.
	 */
	public function test_like_request() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$json = array(
			'id'     => 'https://remote.example/@id',
			'type'   => 'Like',
			'actor'  => 'https://remote.example/@test',
			'object' => 'https://local.example/post/test',
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/1/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		// Dispatch the request.
		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
	}

	/**
	 * Test announce request.
	 */
	public function test_announce_request() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$json = array(
			'id'     => 'https://remote.example/@id',
			'type'   => 'Announce',
			'actor'  => 'https://remote.example/@test',
			'object' => 'https://local.example/post/test',
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/1/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		// Dispatch the request.
		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
	}

	/**
	 * Test create_item verification.
	 *
	 * @covers ::create_item
	 */
	public function test_user_inbox_post_verification() {
		// The test sends the request to the inbox path, which needs pretty permalinks.
		$this->set_permalink_structure( '/%postname%/' );

		$remote_object_filter = function ( $json, $actor ) {
			$public_key = Actors::get_public_key( self::$user_id );

			// The key is fetched by its keyId; like a real server, answer with the actor's id without the fragment.
			$actor = \strip_fragment_from_url( $actor );

			// Return ActivityPub Profile with signature.
			return array(
				'id'        => $actor,
				'type'      => 'Person',
				'publicKey' => array(
					'id'           => $actor . '#main-key',
					'owner'        => $actor,
					'publicKeyPem' => $public_key,
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		// Get the post object.
		$post = get_post( self::$post_id );

		// Test valid request.
		$actor    = Actors::get_by_id( self::$user_id );
		$object   = \Activitypub\Transformer\Post::transform( $post )->to_object();
		$activity = new \Activitypub\Activity\Activity();
		$activity->from_array(
			array(
				'id'     => $actor->get_id() . '#activity-1',
				'type'   => 'Like',
				'actor'  => $actor->get_id(),
				'object' => $object->get_id(),
			)
		);

		// Mock remote actor URL.
		$activity->add_cc( $actor->get_id() );

		$signature = new \Activitypub\Signature\Http_Signature_Draft();
		$args      = $signature->sign(
			array(
				'method'      => 'POST',
				'body'        => $activity->to_json(),
				'key_id'      => $actor->get_id() . '#main-key',
				'private_key' => Actors::get_private_key( self::$user_id ),
				'headers'     => array(
					'Content-Type' => 'application/activity+json',
					'Date'         => \gmdate( 'D, d M Y H:i:s T' ),
					'Host'         => get_authority( $actor->get_inbox() ),
				),
			),
			$actor->get_inbox()
		);

		$this->assertMatchesRegularExpression(
			'/keyId="' . preg_quote( $actor->get_id(), '/' ) . '#main-key",algorithm="rsa-sha256",headers="\(request-target\) host date digest",signature="[^"]*"/',
			$args['headers']['Signature']
		);

		// Signed headers.
		$route = \wp_parse_url( $actor->get_inbox(), PHP_URL_PATH );

		$request = new \WP_REST_Request( 'POST', str_replace( '/wp-json', '', $route ) );
		$request->set_body( $args['body'] );
		$request->set_headers( $args['headers'] );

		// Signature verification reads the query string from the actual HTTP request URI.
		$server                 = $_SERVER;
		$_SERVER['REQUEST_URI'] = $route;
		$response               = \rest_do_request( $request );
		$_SERVER                = $server;
		$this->assertEquals( 202, $response->get_status() );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );
	}

	/**
	 * Test schema.
	 *
	 * @covers ::get_item_schema
	 */
	public function test_get_item_schema() {
		$request  = new \WP_REST_Request( 'OPTIONS', '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/1/inbox' );
		$response = rest_get_server()->dispatch( $request );
		$schema   = $response->get_data()['schema'];

		$this->assertIsArray( $schema );
		$this->assertEquals( 'object', $schema['type'] );
		$this->assertArrayHasKey( 'properties', $schema );
	}

	/**
	 * Test that the Followers response matches its schema.
	 *
	 * @covers ::get_items
	 * @covers ::get_item_schema
	 */
	public function test_response_matches_schema() {
		add_filter(
			'activitypub_rest_inbox_array',
			function ( $inbox ) {
				$inbox['totalItems'] = 1;

				return $inbox;
			}
		);

		$request  = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/1/inbox' );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();
		$schema   = ( new \Activitypub\Rest\Actors_Inbox_Controller() )->get_item_schema();

		$valid = \rest_validate_value_from_schema( $data, $schema );
		$this->assertNotWPError( $valid, 'Response failed schema validation: ' . ( \is_wp_error( $valid ) ? $valid->get_error_message() : '' ) );
	}

	/**
	 * Test disallow list block.
	 *
	 * @covers ::create_item
	 */
	public function test_disallow_list_block() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		// Add a keyword that will be in our test content.
		\update_option( 'disallowed_keys', 'https://remote.example/@test' );

		// Set up mock action.
		$inbox_action = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox_action, 'action' ) );

		// Create a valid request with content that contains the disallowed keyword.
		$json = array(
			'id'     => 'https://remote.example/@id',
			'type'   => 'Create',
			'actor'  => 'https://remote.example/@test',
			'object' => array(
				'id'        => 'https://remote.example/post/test',
				'type'      => 'Note',
				'content'   => 'Hello, World!',
				'inReplyTo' => 'https://local.example/post/test',
				'published' => '2020-01-01T00:00:00Z',
			),
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/' . self::$user_id . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		// Dispatch the request.
		$response = \rest_do_request( $request );

		$this->assertEquals( 202, $response->get_status() );

		// Verify that the hooks were not called.
		$this->assertEquals( 0, $inbox_action->get_call_count(), 'activitypub_inbox hook should not be called when content is disallowed' );

		// Clean up.
		\delete_option( 'disallowed_keys' );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\remove_action( 'activitypub_inbox', array( $inbox_action, 'action' ) );
	}

	/**
	 * Test get_item method.
	 *
	 * @doesNotPerformAssertions
	 */
	public function test_get_item() {
		// Controller does not implement get_item().
	}

	/**
	 * Test context parameter is passed correctly to inbox action hook.
	 *
	 * @covers ::create_item
	 */
	public function test_inbox_context_parameter() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$captured_context = null;

		$inbox_action = function ( $data, $user_id, $type, $activity, $context ) use ( &$captured_context ) {
			$captured_context = $context;
		};
		\add_action( 'activitypub_inbox', $inbox_action, 10, 5 );

		$json = array(
			'id'     => 'https://remote.example/@id-context',
			'type'   => 'Create',
			'actor'  => 'https://remote.example/@test',
			'object' => array(
				'id'        => 'https://remote.example/post/context',
				'type'      => 'Note',
				'content'   => 'Testing context parameter',
				'published' => '2020-01-01T00:00:00Z',
			),
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/' . self::$user_id . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		// Verify context parameter was passed correctly as inbox context.
		$this->assertEquals( Inbox_Collection::CONTEXT_INBOX, $captured_context );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\remove_action( 'activitypub_inbox', $inbox_action );
	}

	/**
	 * Test process_inbox_activity method processes deduplicated inbox items.
	 *
	 * @covers \Activitypub\Scheduler::process_inbox_activity
	 */
	public function test_process_create_item_with_deduplication() {
		$activity_id = 'https://remote.example/@activity-deduplicate';

		// Create inbox items manually to simulate batching.
		$activity_data = array(
			'id'     => $activity_id,
			'type'   => 'Create',
			'actor'  => 'https://remote.example/@test',
			'object' => array(
				'id'           => 'https://remote.example/post/deduplicate',
				'type'         => 'Note',
				'content'      => 'Test deduplication',
				'attributedTo' => 'https://remote.example/@test',
			),
		);

		$activity = \Activitypub\Activity\Activity::init_from_array( $activity_data );

		// Create duplicate inbox posts manually to simulate race condition.
		// Using wp_insert_post directly to bypass the duplicate detection in Inbox::add().
		$inbox_item_data = array(
			'post_type'    => Inbox_Collection::POST_TYPE,
			'post_title'   => '[Create] Test deduplication',
			'post_content' => wp_slash( $activity->to_json() ),
			'post_author'  => 0,
			'post_status'  => 'publish',
			'guid'         => $activity_id,
		);

		$has_kses = false !== \has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $has_kses ) {
			\kses_remove_filters();
		}

		// Create first duplicate with user_id.
		$post_id_1 = \wp_insert_post( $inbox_item_data );
		\add_post_meta( $post_id_1, '_activitypub_user_id', self::$user_id );

		// Create second duplicate with editor_id.
		$post_id_2 = \wp_insert_post( $inbox_item_data );
		\add_post_meta( $post_id_2, '_activitypub_user_id', self::$editor_id );

		if ( $has_kses ) {
			\kses_init_filters();
		}

		$handled_count    = 0;
		$handled_user_ids = array();

		$handled_inbox_action = function ( $data, $user_ids ) use ( &$handled_count, &$handled_user_ids ) {
			++$handled_count;
			$handled_user_ids = $user_ids;
		};
		\add_action( 'activitypub_handled_inbox', $handled_inbox_action, 10, 2 );

		// Process the activity.
		\Activitypub\Scheduler::process_inbox_activity( $activity_id );

		// Should fire handled hook once with all user IDs.
		$this->assertEquals( 1, $handled_count );
		$this->assertCount( 2, $handled_user_ids );
		$this->assertContains( self::$user_id, $handled_user_ids );
		$this->assertContains( self::$editor_id, $handled_user_ids );

		// Verify only one inbox item remains after deduplication.
		$inbox_items = \get_posts(
			array(
				'post_type'      => Inbox_Collection::POST_TYPE,
				'guid'           => $activity_id,
				'posts_per_page' => -1,
			)
		);
		$this->assertCount( 1, $inbox_items );

		\remove_action( 'activitypub_handled_inbox', $handled_inbox_action );
	}

	/**
	 * Test process_inbox_activity handles non-existent activity gracefully.
	 *
	 * @covers \Activitypub\Scheduler::process_inbox_activity
	 */
	public function test_process_create_item_with_non_existent_activity() {
		$handled_count = 0;

		$handled_inbox_action = function () use ( &$handled_count ) {
			++$handled_count;
		};
		\add_action( 'activitypub_handled_inbox', $handled_inbox_action );

		// Process non-existent activity.
		\Activitypub\Scheduler::process_inbox_activity( 'https://remote.example/@non-existent' );

		// Should not fire handled hook.
		$this->assertEquals( 0, $handled_count );

		\remove_action( 'activitypub_handled_inbox', $handled_inbox_action );
	}

	/**
	 * Test process_inbox_activity fires type-specific hooks.
	 *
	 * @covers \Activitypub\Scheduler::process_inbox_activity
	 */
	public function test_process_create_item_fires_type_specific_hooks() {
		$activity_id = 'https://remote.example/@activity-type-hook';

		$activity_data = array(
			'id'     => $activity_id,
			'type'   => 'Like',
			'actor'  => 'https://remote.example/@test',
			'object' => 'https://example.org/@user/post/1',
		);

		$activity = \Activitypub\Activity\Activity::init_from_array( $activity_data );
		Inbox_Collection::add( $activity, array( self::$user_id ) );

		$generic_hook_fired = false;
		$type_hook_fired    = false;

		$generic_hook_action = function () use ( &$generic_hook_fired ) {
			$generic_hook_fired = true;
		};
		\add_action( 'activitypub_handled_inbox', $generic_hook_action );

		$type_hook_action = function () use ( &$type_hook_fired ) {
			$type_hook_fired = true;
		};
		\add_action( 'activitypub_handled_inbox_like', $type_hook_action );

		\Activitypub\Scheduler::process_inbox_activity( $activity_id );

		$this->assertTrue( $generic_hook_fired, 'Generic handled_inbox hook should fire' );
		$this->assertTrue( $type_hook_fired, 'Type-specific handled_inbox_like hook should fire' );

		\remove_action( 'activitypub_handled_inbox', $generic_hook_action );
		\remove_action( 'activitypub_handled_inbox_like', $type_hook_action );
	}

	/**
	 * One queued event hands the activity to the handlers exactly once.
	 *
	 * The controller used to register a second, near-identical dispatcher on the same event, so
	 * every handler ran twice in any request where the REST routes had been registered.
	 *
	 * @covers \Activitypub\Scheduler::process_inbox_activity
	 */
	public function test_a_queued_event_dispatches_once() {
		$activity_id = 'https://remote.example/@activity-dispatched-once';

		$activity = \Activitypub\Activity\Activity::init_from_array(
			array(
				'id'     => $activity_id,
				'type'   => 'Like',
				'actor'  => 'https://remote.example/@test',
				'object' => 'https://example.org/@user/post/1',
			)
		);
		Inbox_Collection::add( $activity, array( self::$user_id ) );

		$dispatches = 0;
		$counter    = function () use ( &$dispatches ) {
			++$dispatches;
		};
		\add_action( 'activitypub_handled_inbox_like', $counter );

		\do_action( 'activitypub_inbox_create_item', $activity_id );

		\remove_action( 'activitypub_handled_inbox_like', $counter );

		$this->assertEquals( 1, $dispatches, 'The queued event must reach the handlers exactly once.' );
	}

	/**
	 * Test inbox request schedules delayed processing.
	 *
	 * @covers \Activitypub\Rest\Actors_Inbox_Controller::create_item
	 */
	public function test_inbox_request_schedules_processing() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$activity_id = 'https://remote.example/@activity-scheduled';

		$json = array(
			'id'     => $activity_id,
			'type'   => 'Create',
			'actor'  => 'https://remote.example/@test',
			'object' => array(
				'id'        => 'https://remote.example/post/scheduled',
				'type'      => 'Note',
				'content'   => 'Test scheduling',
				'published' => '2020-01-01T00:00:00Z',
			),
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/' . self::$user_id . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		// Verify activity was added to inbox collection.
		$inbox_item = Inbox_Collection::get_by_guid( $activity_id );
		$this->assertInstanceOf( \WP_Post::class, $inbox_item );

		// Verify scheduled action exists.
		$scheduled = \wp_next_scheduled( 'activitypub_inbox_create_item', array( $activity_id ) );
		$this->assertNotFalse( $scheduled, 'Should schedule activitypub_inbox_create_item action' );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
	}

	/**
	 * Test skip inbox storage filter prevents inbox persistence.
	 *
	 * @covers \Activitypub\Rest\Actors_Inbox_Controller::create_item
	 */
	public function test_skip_inbox_storage_filter() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\add_filter( 'activitypub_skip_inbox_storage', '__return_true' );

		$activity_id = 'https://remote.example/@activity-skipped';

		$json = array(
			'id'     => $activity_id,
			'type'   => 'Delete',
			'actor'  => 'https://remote.example/@test',
			'object' => 'https://remote.example/post/deleted',
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/' . self::$user_id . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		// Verify activity was NOT added to inbox collection.
		$inbox_item = Inbox_Collection::get_by_guid( $activity_id );
		$this->assertWPError( $inbox_item );

		// Verify no scheduled action exists.
		$scheduled = \wp_next_scheduled( 'activitypub_inbox_create_item', array( $activity_id ) );
		$this->assertFalse( $scheduled, 'Should not schedule action when storage is skipped' );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\remove_filter( 'activitypub_skip_inbox_storage', '__return_true' );
	}

	/**
	 * One activity delivered to several per-actor inboxes must collect every recipient.
	 *
	 * Senders that do not use the shared inbox POST the same activity once per actor, so the
	 * second and third delivery land on the entry the first one created.
	 *
	 * @covers ::create_item
	 */
	public function test_same_activity_delivered_to_each_actor_inbox_collects_recipients() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$activity_id = 'https://remote.example/activities/fanned-out';
		$activity    = array(
			'id'     => $activity_id,
			'type'   => 'Create',
			'actor'  => 'https://remote.example/users/alice',
			'object' => array(
				'id'      => 'https://remote.example/objects/fanned-out',
				'type'    => 'Note',
				'content' => 'Hello you three',
			),
		);

		$recipients = array( 1, self::$user_id, self::$editor_id );

		foreach ( $recipients as $user_id ) {
			$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/users/' . $user_id . '/inbox' );
			$request->set_header( 'Content-Type', 'application/activity+json' );
			$request->set_body( \wp_json_encode( $activity ) );

			$response = \rest_do_request( $request );

			$this->assertSame( 202, $response->get_status() );
		}

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$inbox_item = Inbox_Collection::get_by_guid( $activity_id );
		$this->assertInstanceOf( 'WP_Post', $inbox_item );

		$stored = Inbox_Collection::get_recipients( $inbox_item->ID );
		$this->assertCount( 3, $stored, 'Every actor the sender delivered to must be a recipient.' );
		foreach ( $recipients as $user_id ) {
			$this->assertContains( $user_id, $stored );
		}
	}

	/**
	 * A sender that omits the date must not leave the item date-less: the listing reports when the
	 * activity arrived, and a date the sender did send is left alone.
	 *
	 * @covers ::prepare_item_for_response
	 */
	public function test_get_items_reports_the_received_date() {
		// A UTC site cannot tell a converted date from an unconverted one.
		\update_option( 'timezone_string', 'Europe/Berlin' );

		$sent = '2026-01-02T03:04:05Z';

		foreach ( array( null, $sent ) as $published ) {
			$activity = array(
				'id'     => 'https://remote.example.com/activities/' . \wp_generate_uuid4(),
				'type'   => 'Create',
				'actor'  => 'https://remote.example.com/users/testuser',
				'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
				'object' => array(
					'id'      => 'https://remote.example.com/objects/' . \wp_generate_uuid4(),
					'type'    => 'Note',
					'content' => 'Hello',
				),
			);

			if ( $published ) {
				$activity['published'] = $published;
			}

			$id = Inbox_Collection::add( \Activitypub\Activity\Activity::init_from_array( $activity ), self::$user_id );
			$this->assertIsInt( $id );

			\add_filter( 'activitypub_oauth_check_permission', '__return_true' );
			\wp_set_current_user( self::$user_id );

			$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/' . self::$user_id . '/inbox' );
			$request->set_param( 'page', 1 );

			$response = \rest_do_request( $request );

			\remove_filter( 'activitypub_oauth_check_permission', '__return_true' );

			$items = \wp_list_filter( $response->get_data()['orderedItems'], array( 'id' => $activity['id'] ) );
			$item  = \reset( $items );

			$this->assertNotEmpty( $item, 'The stored activity must be listed.' );

			if ( $published ) {
				$this->assertSame( $published, $item['published'], 'A date the sender sent must be left alone.' );
			} else {
				$expected = \gmdate( ACTIVITYPUB_DATE_TIME_RFC3339, \strtotime( \get_post( $id )->post_date_gmt . ' GMT' ) );
				$this->assertSame( $expected, $item['published'], 'A missing date must be reported as the arrival date, in UTC.' );
			}
		}

		\delete_option( 'timezone_string' );
	}

	/**
	 * The inbox listing must not disclose the blind audience the row stores for addressing, and it
	 * carries the JSON-LD context on the collection rather than on every item.
	 *
	 * @covers ::prepare_item_for_response
	 */
	public function test_get_items_strips_the_blind_audience() {
		$activity = \Activitypub\Activity\Activity::init_from_array(
			array(
				'@context' => 'https://www.w3.org/ns/activitystreams',
				'id'       => 'https://remote.example.com/activities/' . \wp_generate_uuid4(),
				'type'     => 'Create',
				'actor'    => 'https://remote.example.com/users/testuser',
				'to'       => array( 'https://www.w3.org/ns/activitystreams#Public' ),
				'bto'      => array( 'https://remote.example.com/users/hidden' ),
				'bcc'      => array( 'https://remote.example.com/users/also-hidden' ),
				'object'   => array(
					'id'      => 'https://remote.example.com/objects/' . \wp_generate_uuid4(),
					'type'    => 'Note',
					'content' => 'Hello',
				),
			)
		);

		$this->assertIsInt( Inbox_Collection::add( $activity, self::$user_id ) );

		\add_filter( 'activitypub_oauth_check_permission', '__return_true' );
		\wp_set_current_user( self::$user_id );

		// A Collection request only returns links, so ask for the first page to get the items.
		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/' . self::$user_id . '/inbox' );
		$request->set_param( 'page', 1 );

		$response = \rest_do_request( $request );

		\remove_filter( 'activitypub_oauth_check_permission', '__return_true' );

		$this->assertSame( 200, $response->get_status() );

		$items = $response->get_data()['orderedItems'];
		$this->assertNotEmpty( $items );

		foreach ( $items as $item ) {
			$this->assertArrayNotHasKey( 'bto', $item, 'The blind audience must not be disclosed.' );
			$this->assertArrayNotHasKey( 'bcc', $item, 'The blind audience must not be disclosed.' );
			$this->assertArrayNotHasKey( '@context', $item, 'The collection carries the context, not each item.' );
		}
	}

	/**
	 * Test that the paged inbox needs the read scope.
	 *
	 * @covers ::register_routes
	 */
	public function test_get_items_requires_read_scope() {
		\wp_set_current_user( self::$user_id );

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/' . self::$user_id . '/inbox' );

		foreach ( array( Scope::PUSH, Scope::WRITE ) as $scope ) {
			$this->set_oauth_current_token( $this->mock_oauth_token( array( $scope ), self::$user_id ) );
			$response = \rest_get_server()->dispatch( $request );

			$this->assertSame( 403, $response->get_status(), "A $scope token must not read the inbox." );
			$this->assertSame( 'activitypub_insufficient_scope', $response->get_data()['code'] );
		}

		$this->set_oauth_current_token( $this->mock_oauth_token( array( Scope::READ ), self::$user_id ) );
		$this->assertSame( 200, \rest_get_server()->dispatch( $request )->get_status(), 'A read token reads the inbox.' );
	}
}
