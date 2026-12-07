<?php
/**
 * Test Update Handler.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Handler;

use Activitypub\Activity\Actor;
use Activitypub\Collection\Followers;
use Activitypub\Collection\Interactions;
use Activitypub\Collection\Remote_Actors;
use Activitypub\Handler\Create;
use Activitypub\Handler\Update;
use Activitypub\Proxy;
use Activitypub\Tests\Remote_Request_Stub;

use function Activitypub\object_to_id;

/**
 * Update Handler Test Class.
 *
 * @coversDefaultClass \Activitypub\Handler\Update
 */
class Test_Update extends \WP_UnitTestCase {
	use Remote_Request_Stub;


	/**
	 * Test that the activitypub_handled_create fallback is triggered.
	 */
	public function test_activitypub_inbox_create_fallback() {
		\update_option( 'activitypub_create_posts', true );

		// Initialize Update handler to register hooks.
		Update::init();

		$called     = false;
		$test_actor = 'https://example.com/users/fallback';
		$activity   = array(
			'id'     => 'https://example.com/activities/12345',
			'type'   => 'Update',
			'actor'  => $test_actor,
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => array(
				'id'           => 'https://example.com/objects/12345',
				'type'         => 'Note',
				'content'      => 'Test note',
				'attributedTo' => $test_actor,
			),
		);

		// Add a fallback handler for the action.
		$create_fallback_callback = function ( $activity_data ) use ( &$called, $test_actor ) {
			if ( isset( $activity_data['actor'] ) && $activity_data['actor'] === $test_actor ) {
				$called = true;
			}
		};
		\add_action( 'activitypub_handled_create', $create_fallback_callback, 10, 4 );

		// Call the handler via the handled_inbox_update hook.
		\do_action( 'activitypub_handled_inbox_update', $activity, array( $this->user_id ), null );

		$this->assertTrue( $called, 'The fallback activitypub_handled_create action should be triggered.' );

		// Clean up by removing the action.
		\remove_action( 'activitypub_handled_create', $create_fallback_callback );
		\delete_option( 'activitypub_create_posts' );
	}

	/**
	 * User ID.
	 *
	 * @var int
	 */
	public $user_id;

	/**
	 * Set up the test.
	 */
	public function set_up() {
		parent::set_up();

		$this->user_id = self::factory()->user->create();
	}

	/**
	 * Test updating an actor with various scenarios.
	 *
	 * @dataProvider update_actor_provider
	 * @covers ::update_actor
	 *
	 * @param array  $activity_data    The activity data.
	 * @param mixed  $http_response    The HTTP response to mock.
	 * @param string $expected_outcome The expected test outcome.
	 * @param string $description      Description of the test case.
	 */
	public function test_update_actor( $activity_data, $http_response, $expected_outcome, $description ) {
		$actor_url = $activity_data['actor'];

		$fake_request = function () use ( $http_response ) {
			if ( is_wp_error( $http_response ) ) {
				return $http_response;
			}
			return $http_response;
		};

		// Mock HTTP request.
		\add_filter( 'activitypub_pre_http_get_remote_object', $fake_request, 10, 2 );

		// Execute the update_actor method.
		Update::update_actor( $activity_data, 1 );

		// Verify results based on expected outcome.
		if ( 'error' === $expected_outcome ) {
			$follower = Remote_Actors::get_by_uri( $actor_url );
			$this->assertWPError( $follower, $description );
		} else {
			// For successful updates, add follower first then test update.
			Followers::add( $this->user_id, $actor_url );

			$follower = Remote_Actors::get_by_uri( $actor_url );
			$this->assertNotNull( $follower, $description );

			$follower_actor = Remote_Actors::get_actor( $follower );
			$this->assertInstanceOf( Actor::class, $follower_actor, $description );

			if ( isset( $http_response['name'] ) ) {
				$this->assertEquals( $http_response['name'], $follower_actor->get_name(), $description );
			}
		}

		\remove_filter( 'activitypub_pre_http_get_remote_object', $fake_request );
	}

	/**
	 * Test that update_actor stores the actor's own document, not the copy inside the activity.
	 *
	 * The copy is whatever the sender put there; the document at the actor's id is the actor's.
	 *
	 * @covers ::update_actor
	 */
	public function test_update_actor_uses_the_actors_own_document() {
		$actor_url = 'https://example.com/users/embedded';

		$original_actor = array(
			'type'              => 'Person',
			'id'                => $actor_url,
			'name'              => 'Original Name',
			'preferredUsername' => 'embedded',
			'inbox'             => $actor_url . '/inbox',
			'outbox'            => $actor_url . '/outbox',
			'followers'         => $actor_url . '/followers',
			'following'         => $actor_url . '/following',
			'publicKey'         => array(
				'id'           => $actor_url . '#main-key',
				'owner'        => $actor_url,
				'publicKeyPem' => "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQE\n-----END PUBLIC KEY-----",
			),
		);

		// Store the actor locally first, simulating a cached copy.
		Remote_Actors::upsert( $original_actor );

		$post = Remote_Actors::get_by_uri( $actor_url );
		$this->assertNotWPError( $post, 'Actor should be stored locally.' );

		// The activity carries one copy, the actor's own URL serves another.
		$activity = array(
			'type'   => 'Update',
			'actor'  => $actor_url,
			'object' => \array_merge( $original_actor, array( 'name' => 'Name in the activity' ) ),
		);

		$own_document = function () use ( $original_actor ) {
			return \array_merge( $original_actor, array( 'name' => 'Updated Name' ) );
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $own_document );

		Update::update_actor( $activity, array( $this->user_id ) );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $own_document );

		$post  = Remote_Actors::get_by_uri( $actor_url );
		$actor = Remote_Actors::get_actor( $post );
		$this->assertEquals( 'Updated Name', $actor->get_name() );
	}

	/**
	 * Test that update_actor refuses to overwrite a different actor than the one sending the activity.
	 *
	 * Regression: an Update whose object.id points at another host's cached actor must not
	 * overwrite it — an actor may only update itself.
	 *
	 * @covers ::update_actor
	 */
	public function test_update_actor_rejects_cross_actor_overwrite() {
		$victim_url   = 'https://victim.example/users/alice';
		$attacker_url = 'https://attacker.example/users/evil';

		$victim_actor = array(
			'type'              => 'Person',
			'id'                => $victim_url,
			'name'              => 'Alice',
			'preferredUsername' => 'alice',
			'inbox'             => $victim_url . '/inbox',
			'outbox'            => $victim_url . '/outbox',
			'followers'         => $victim_url . '/followers',
			'following'         => $victim_url . '/following',
			'publicKey'         => array(
				'id'           => $victim_url . '#main-key',
				'owner'        => $victim_url,
				'publicKeyPem' => "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQE\n-----END PUBLIC KEY-----",
			),
		);

		// Cache the victim's actor.
		Remote_Actors::upsert( $victim_actor );
		$this->assertNotWPError( Remote_Actors::get_by_uri( $victim_url ), 'Victim actor should be cached.' );

		// Attacker sends an Update whose object points at the victim's actor.
		$activity = array(
			'type'   => 'Update',
			'actor'  => $attacker_url,
			'object' => \array_merge( $victim_actor, array( 'name' => 'Hacked' ) ),
		);

		// The other actor's own document is served, so only the check of the object stops the Update.
		$fetch = static function () use ( $victim_actor, $attacker_url ) {
			return \array_merge( $victim_actor, array( 'id' => $attacker_url ) );
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $fetch );

		$state    = null;
		$listener = static function ( $activity, $user_ids, $result ) use ( &$state ) {
			$state = $result;
		};
		\add_action( 'activitypub_handled_update', $listener, 10, 3 );

		Update::update_actor( $activity, array( $this->user_id ) );

		\remove_action( 'activitypub_handled_update', $listener );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch );

		$this->assertWPError( $state, 'An Update of another actor is not a successful update.' );

		// The victim's cached actor must be unchanged.
		$post  = Remote_Actors::get_by_uri( $victim_url );
		$actor = Remote_Actors::get_actor( $post );
		$this->assertEquals( 'Alice', $actor->get_name(), 'A remote actor must not be overwritable by a different actor.' );
	}

	/**
	 * Test that update_actor falls back to remote fetch when object is a string IRI.
	 *
	 * @covers ::update_actor
	 */
	public function test_update_actor_fetches_remotely_for_string_iri() {
		$actor_url = 'https://example.com/users/iri-test';

		$remote_actor = array(
			'type'              => 'Person',
			'id'                => $actor_url,
			'name'              => 'Fetched Remotely',
			'preferredUsername' => 'iritest',
			'inbox'             => $actor_url . '/inbox',
			'outbox'            => $actor_url . '/outbox',
			'followers'         => $actor_url . '/followers',
			'following'         => $actor_url . '/following',
			'publicKey'         => array(
				'id'           => $actor_url . '#main-key',
				'owner'        => $actor_url,
				'publicKeyPem' => "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQE\n-----END PUBLIC KEY-----",
			),
		);

		// Activity with string IRI instead of embedded object.
		$activity = array(
			'type'   => 'Update',
			'actor'  => $actor_url,
			'object' => $actor_url,
		);

		// Mock HTTP to return valid actor data.
		$mock_response = function () use ( $remote_actor ) {
			return $remote_actor;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_response );

		Update::update_actor( $activity, array( $this->user_id ) );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_response );

		$post  = Remote_Actors::get_by_uri( $actor_url );
		$actor = Remote_Actors::get_actor( $post );
		$this->assertEquals( 'Fetched Remotely', $actor->get_name(), 'Should fetch remotely when object is a string IRI.' );
	}

	/**
	 * Test that update_actor fires activitypub_handled_update with WP_Error when fetch fails.
	 *
	 * @covers ::update_actor
	 */
	public function test_update_actor_fires_error_on_failed_fetch() {
		$activity = array(
			'type'   => 'Update',
			'actor'  => 'https://example.com/users/missing',
			'object' => 'https://example.com/users/missing',
		);

		// Mock HTTP to return an error.
		$mock_error = function () {
			return new \WP_Error( 'http_error', 'Could not fetch' );
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_error );

		$state    = null;
		$listener = function ( $act, $uids, $s ) use ( &$state ) {
			$state = $s;
		};
		\add_action( 'activitypub_handled_update', $listener, 10, 3 );

		Update::update_actor( $activity, array( $this->user_id ) );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_error );
		\remove_action( 'activitypub_handled_update', $listener );

		$this->assertWPError( $state, 'Should fire activitypub_handled_update with WP_Error when remote fetch fails.' );
		$this->assertEquals( 'activitypub_update_failed', $state->get_error_code() );
	}

	/**
	 * Test that update_actor always fires activitypub_handled_update exactly once.
	 *
	 * @covers ::update_actor
	 */
	public function test_update_actor_fires_action_exactly_once() {
		$actor_url = 'https://example.com/users/action-count';

		$actor_data = array(
			'type'              => 'Person',
			'id'                => $actor_url,
			'name'              => 'Action Counter',
			'preferredUsername' => 'actioncount',
			'inbox'             => $actor_url . '/inbox',
			'outbox'            => $actor_url . '/outbox',
			'followers'         => $actor_url . '/followers',
			'following'         => $actor_url . '/following',
			'publicKey'         => array(
				'id'           => $actor_url . '#main-key',
				'owner'        => $actor_url,
				'publicKeyPem' => "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQE\n-----END PUBLIC KEY-----",
			),
		);

		$fire_count = 0;
		$listener   = function () use ( &$fire_count ) {
			++$fire_count;
		};
		\add_action( 'activitypub_handled_update', $listener );

		// Test the success path: the actor's own document is fetched and stored.
		$activity = array(
			'type'   => 'Update',
			'actor'  => $actor_url,
			'object' => $actor_data,
		);

		$own_document = static function () use ( $actor_data ) {
			return $actor_data;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $own_document );

		Update::update_actor( $activity, array( $this->user_id ) );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $own_document );
		$this->assertSame( 1, $fire_count, 'Action should fire exactly once on success.' );

		// Test with failed fetch (error path).
		$fire_count = 0;
		$mock_error = function () {
			return new \WP_Error( 'http_error', 'fail' );
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_error );

		$activity['object'] = 'https://example.com/users/nonexistent';
		Update::update_actor( $activity, array( $this->user_id ) );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_error );
		\remove_action( 'activitypub_handled_update', $listener );

		$this->assertSame( 1, $fire_count, 'Action should fire exactly once on error.' );
	}

	/**
	 * An Update for a reply whose post is no longer federated must not recurse.
	 *
	 * `persist()` refuses to write to a disabled post and returns false. The Update handler
	 * read that as "no comment to update" and fell back to Create, which found the comment and
	 * dispatched back to Update, until the stack ran out. Note the handled-update action only
	 * fires once a handler returns, so on a regression this test times out rather than tripping
	 * the depth guard; the guard still bounds any re-dispatch shape that does return.
	 *
	 * @covers ::update_object
	 */
	public function test_update_object_does_not_recurse_when_post_is_disabled() {
		$post_id = self::factory()->post->create();
		$id      = 'https://remote.example/notes/1';
		$actor   = 'https://remote.example/users/bob';

		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => '1',
				'comment_content'  => 'original',
			)
		);
		\add_comment_meta( $comment_id, 'source_id', $id );
		\add_comment_meta( $comment_id, 'protocol', 'activitypub' );

		// The post stops federating after the reply was cached.
		\update_post_meta( $post_id, 'activitypub_content_visibility', ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL );

		$metadata = function () use ( $actor ) {
			return array(
				'id'                => $actor,
				'type'              => 'Person',
				'name'              => 'bob',
				'preferredUsername' => 'bob',
				'inbox'             => $actor . '/inbox',
				'url'               => $actor,
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata );

		$depth = 0;
		$guard = function () use ( &$depth ) {
			if ( ++$depth > 3 ) {
				throw new \RuntimeException( 'Update and Create are dispatching to each other.' );
			}
		};
		\add_action( 'activitypub_handled_update', $guard );

		$activity = array(
			'type'   => 'Update',
			'actor'  => $actor,
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => array(
				'id'           => $id,
				'type'         => 'Note',
				'content'      => 'edited',
				'inReplyTo'    => \get_permalink( $post_id ),
				'attributedTo' => $actor,
				'to'           => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			),
		);

		$caught = null;
		try {
			Update::handle_update( $activity, array( 1 ), null );
		} catch ( \RuntimeException $e ) {
			$caught = $e->getMessage();
		}

		\remove_action( 'activitypub_handled_update', $guard );
		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata );

		$this->assertNull( $caught );
		$this->assertSame( 1, $depth, 'The Update has to be handled exactly once.' );
		$this->assertSame( 'original', \get_comment( $comment_id )->comment_content, 'A disabled post must not be written to.' );
	}

	/**
	 * Update falls back to Create at most once per activity, for every object type it handles.
	 *
	 * Create hands an object it already knows to Update, and Update hands an object it cannot
	 * find to Create, so both have to find it the same way: under the identifier it is stored
	 * under, and in the same collection. Every object type Update routes to update_object() is
	 * sent as a reply and as a quote, with and without remote posts, entering through Update and
	 * through Create; each has to be handled exactly once.
	 *
	 * @covers ::update_object
	 */
	public function test_update_object_falls_back_to_create_once() {
		$post_id = self::factory()->post->create();
		$actor   = 'https://remote.example/users/bob';

		$metadata = function () use ( $actor ) {
			return array(
				'id'                => $actor,
				'type'              => 'Person',
				'name'              => 'bob',
				'preferredUsername' => 'bob',
				'inbox'             => \sprintf( '%s/inbox', $actor ),
				'url'               => $actor,
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata );

		// Both handlers look the object up on every pass, so a missing bound ends here instead of in a fatal error.
		$lookups = 0;
		$bound   = function () use ( &$lookups ) {
			if ( ++$lookups > 50 ) {
				throw new \RuntimeException( 'Update and Create are dispatching to each other.' );
			}
		};
		\add_action( 'pre_get_comments', $bound );

		$handled = new \MockAction();
		\add_action( 'activitypub_handled_update', array( $handled, 'action' ) );

		$types   = array( 'Note', 'Article', 'Image', 'Audio', 'Video', 'Event', 'Document' );
		$shapes  = array( 'inReplyTo', 'quote' );
		$entries = array( array( Update::class, 'handle_update' ), array( Create::class, 'handle_create' ) );
		$number  = 0;

		foreach ( $types as $type ) {
			foreach ( $shapes as $shape ) {
				foreach ( array( false, true ) as $create_posts ) {
					foreach ( $entries as $entry ) {
						++$number;
						\update_option( 'activitypub_create_posts', $create_posts );

						$id       = \sprintf( 'https://remote.example/objects/%d', $number );
						$activity = array(
							'type'   => 'Update',
							'actor'  => $actor,
							'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							'object' => array(
								'id'           => $id,
								'type'         => $type,
								'url'          => \sprintf( 'https://remote.example/media/%d', $number ),
								'content'      => 'edited',
								$shape         => \get_permalink( $post_id ),
								'attributedTo' => $actor,
								'to'           => array( 'https://www.w3.org/ns/activitystreams#Public' ),
							),
						);

						// Stored the way Interactions stores it.
						$comment_id = self::factory()->comment->create(
							array(
								'comment_post_ID'  => $post_id,
								'comment_approved' => '1',
								'comment_content'  => 'original',
							)
						);
						\add_comment_meta( $comment_id, 'source_id', \esc_url_raw( object_to_id( $activity['object'] ) ) );
						\add_comment_meta( $comment_id, 'protocol', 'activitypub' );

						$lookups = 0;
						$before  = $handled->get_call_count();
						$label   = \sprintf( '%s %s, remote posts %s, entering through %s', $type, $shape, $create_posts ? 'on' : 'off', $entry[0] );

						$caught = null;
						try {
							\call_user_func( $entry, $activity, array( 1 ), null );
						} catch ( \RuntimeException $e ) {
							$caught = $e->getMessage();
						}

						$this->assertNull( $caught, $label );
						$this->assertSame( 1, $handled->get_call_count() - $before, \sprintf( 'The Update has to be handled exactly once: %s.', $label ) );
					}
				}
			}
		}

		\remove_action( 'activitypub_handled_update', array( $handled, 'action' ) );
		\remove_action( 'pre_get_comments', $bound );
		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata );
		\delete_option( 'activitypub_create_posts' );
	}

	/**
	 * A media object is looked up by its id in Update and in Create, not by the url of its file.
	 *
	 * The file lives on another host, as on a CDN. Both handlers find the comment stored under the
	 * object's id and update it, so they do not hand the activity back and forth.
	 *
	 * @covers ::update_object
	 */
	public function test_media_object_is_looked_up_by_id_in_both_handlers() {
		$post_id = self::factory()->post->create();
		$actor   = 'https://remote.example/users/bob';

		$metadata = function () use ( $actor ) {
			return array(
				'id'                => $actor,
				'type'              => 'Person',
				'name'              => 'bob',
				'preferredUsername' => 'bob',
				'inbox'             => \sprintf( '%s/inbox', $actor ),
				'url'               => $actor,
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata );

		// A missing bound ends here instead of in a fatal error.
		$lookups = 0;
		$bound   = function () use ( &$lookups ) {
			if ( ++$lookups > 50 ) {
				throw new \RuntimeException( 'Update and Create are dispatching to each other.' );
			}
		};
		\add_action( 'pre_get_comments', $bound );

		$entries = array( array( Update::class, 'handle_update' ), array( Create::class, 'handle_create' ) );
		$number  = 0;

		foreach ( array( 'Image', 'Audio', 'Video', 'Document' ) as $type ) {
			foreach ( $entries as $entry ) {
				++$number;

				$id         = \sprintf( 'https://remote.example/objects/media-%d', $number );
				$comment_id = self::factory()->comment->create(
					array(
						'comment_post_ID'  => $post_id,
						'comment_approved' => '1',
						'comment_content'  => 'original',
					)
				);
				\add_comment_meta( $comment_id, 'source_id', $id );
				\add_comment_meta( $comment_id, 'protocol', 'activitypub' );

				$activity = array(
					'type'   => 'Update',
					'actor'  => $actor,
					'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
					'object' => array(
						'id'           => $id,
						'type'         => $type,
						'url'          => \sprintf( 'https://cdn.example/media/%d', $number ),
						'content'      => 'edited',
						'inReplyTo'    => \get_permalink( $post_id ),
						'attributedTo' => $actor,
						'to'           => array( 'https://www.w3.org/ns/activitystreams#Public' ),
					),
				);

				$lookups = 0;
				$caught  = null;
				try {
					\call_user_func( $entry, $activity, array( 1 ), null );
				} catch ( \RuntimeException $e ) {
					$caught = $e->getMessage();
				}

				$this->assertNull( $caught, \sprintf( '%s entering through %s', $type, $entry[0] ) );
				$this->assertSame( 'edited', \get_comment( $comment_id )->comment_content, \sprintf( '%s entering through %s', $type, $entry[0] ) );
			}
		}

		\remove_action( 'pre_get_comments', $bound );
		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata );
	}

	/**
	 * A foreign actor's comment Update is handled but reported as unsuccessful, so relay mode
	 * does not re-announce it, and it does not fall back to Create.
	 *
	 * Regression: update_comment() returned the unchanged comment array on actor mismatch, which
	 * update_object() read as a successful update — firing activitypub_handled_update with
	 * $success = true and letting Relay::handle_activity() re-announce the rejected Update.
	 *
	 * @covers ::update_object
	 */
	public function test_update_object_foreign_actor_is_not_successful() {
		$owner_uri    = 'https://example.com/users/owner';
		$attacker_uri = 'https://attacker.example/users/evil';

		$metadata_filter = static function ( $pre, $actor ) use ( $owner_uri, $attacker_uri ) {
			if ( $owner_uri === $actor ) {
				return array(
					'id'                => $owner_uri,
					'url'               => $owner_uri,
					'name'              => 'Owner',
					'preferredUsername' => 'owner',
				);
			}
			if ( $attacker_uri === $actor ) {
				return array(
					'id'                => $attacker_uri,
					'url'               => $attacker_uri,
					'name'              => 'Evil',
					'preferredUsername' => 'evil',
				);
			}
			return $pre;
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter, 10, 2 );

		$post_id   = self::factory()->post->create();
		$permalink = \get_permalink( $post_id );

		// Cache the owner so the created comment maps to it via _activitypub_remote_actor_id.
		Remote_Actors::upsert(
			array(
				'id'                => $owner_uri,
				'type'              => 'Person',
				'preferredUsername' => 'owner',
				'name'              => 'Owner',
				'inbox'             => $owner_uri . '/inbox',
			)
		);

		$comment_id = Interactions::add_comment(
			array(
				'actor'  => $owner_uri,
				'id'     => 'https://example.com/activities/own-comment',
				'object' => array(
					'id'        => 'https://example.com/notes/owned',
					'content'   => 'Original content',
					'inReplyTo' => $permalink,
				),
			)
		);
		$this->assertIsInt( $comment_id );

		// The attacker sends an Update targeting the owner's note.
		$attack = array(
			'type'   => 'Update',
			'actor'  => $attacker_uri,
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => array(
				'id'        => 'https://example.com/notes/owned',
				'type'      => 'Note',
				'content'   => 'HACKED content',
				'inReplyTo' => $permalink,
			),
		);

		$captured        = array();
		$update_listener = function ( $activity, $user_ids, $success ) use ( &$captured ) {
			$captured[] = $success;
		};
		\add_action( 'activitypub_handled_update', $update_listener, 10, 3 );

		$create_called   = false;
		$create_listener = function () use ( &$create_called ) {
			$create_called = true;
		};
		\add_action( 'activitypub_handled_create', $create_listener );

		Update::update_object( $attack, null, null );

		\remove_action( 'activitypub_handled_update', $update_listener );
		\remove_action( 'activitypub_handled_create', $create_listener );
		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter, 10 );

		$this->assertCount( 1, $captured, 'activitypub_handled_update should fire exactly once.' );
		$this->assertFalse( $captured[0], 'A rejected foreign-actor Update must not be reported as successful.' );
		$this->assertFalse( $create_called, 'A rejected Update must not fall back to Create.' );
		$this->assertStringContainsString(
			'Original content',
			\get_comment( $comment_id )->comment_content,
			'The comment must be left unchanged.'
		);
	}

	/**
	 * While replies are off, an Update of a reply that is not stored creates none, and an
	 * Update of a stored reply still applies.
	 *
	 * The setting is turned off the way `ACTIVITYPUB_DISABLE_INCOMING_INTERACTIONS` turns it off.
	 *
	 * @covers ::update_object
	 */
	public function test_update_object_with_replies_off() {
		$actor           = 'https://example.com/users/replier';
		$metadata_filter = static function () use ( $actor ) {
			return array(
				'id'                => $actor,
				'url'               => $actor,
				'name'              => 'Replier',
				'preferredUsername' => 'replier',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );

		$permalink = \get_permalink( self::factory()->post->create() );
		$update    = static function ( $object_id, $content ) use ( $actor, $permalink ) {
			return array(
				'type'   => 'Update',
				'actor'  => $actor,
				'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
				'object' => array(
					'id'        => $object_id,
					'type'      => 'Note',
					'content'   => $content,
					'inReplyTo' => $permalink,
				),
			);
		};

		$stored = $update( 'https://example.com/notes/stored', 'Original content' );
		$this->assertIsInt( Interactions::add_comment( $stored ) );

		$off = static function () {
			return '0';
		};
		\add_filter( 'pre_option_activitypub_allow_replies', $off );

		Update::update_object( $update( 'https://example.com/notes/unknown', 'New reply' ), array( $this->user_id ), null );
		Update::update_object( $update( 'https://example.com/notes/stored', 'Edited content' ), array( $this->user_id ), null );

		\remove_filter( 'pre_option_activitypub_allow_replies', $off );
		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );

		$this->assertEmpty( Interactions::get_by_id( 'https://example.com/notes/unknown' ), 'No reply is created.' );

		$comments = Interactions::get_by_id( 'https://example.com/notes/stored' );
		$this->assertCount( 1, $comments );
		$this->assertStringContainsString( 'Edited content', $comments[0]->comment_content, 'The stored reply is updated.' );
	}

	/**
	 * Data provider for update_actor tests.
	 *
	 * @return array Test cases with activity data, HTTP response, expected outcome, and description.
	 */
	public function update_actor_provider() {
		$valid_actor_object = array(
			'type'              => 'Person',
			'id'                => 'https://example.com/users/testuser',
			'name'              => 'Test User',
			'preferredUsername' => 'testuser',
			'inbox'             => 'https://example.com/users/testuser/inbox',
			'outbox'            => 'https://example.com/users/testuser/outbox',
			'followers'         => 'https://example.com/users/testuser/followers',
			'following'         => 'https://example.com/users/testuser/following',
			'publicKey'         => array(
				'id'           => 'https://example.com/users/testuser#main-key',
				'owner'        => 'https://example.com/users/testuser',
				'publicKeyPem' => '-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA0Rdj53hR4AdsiRcqt1Fd\nF8YWepMN9K/B8xwKRI7P4x4w6c+4S8FRRvJOyJr3xhXvCgFNSM+a2v1rYMRLKIAa\nPJUZ1jPKGrPDv/zc25eFoMB1YqSq1FozYh+zdsEtiXj4Nd4o0rn3OnFAHYeYiroJ\nQkEYy4pV3CCXZODhYwvwPmJUZ4/uJVWJHlN6Og==\n-----END PUBLIC KEY-----',
			),
		);

		return array(
			'valid_actor_update' => array(
				array(
					'type'   => 'Update',
					'actor'  => 'https://example.com/users/testuser',
					'object' => $valid_actor_object,
				),
				$valid_actor_object,
				'success',
				'Should successfully update valid actor',
			),
			'updated_name'       => array(
				array(
					'type'   => 'Update',
					'actor'  => 'https://example.com/users/testuser2',
					'object' => array_merge(
						$valid_actor_object,
						array(
							'id'   => 'https://example.com/users/testuser2',
							'name' => 'Updated Name',
						)
					),
				),
				array_merge(
					$valid_actor_object,
					array(
						'id'   => 'https://example.com/users/testuser2',
						'name' => 'Updated Name',
					)
				),
				'success',
				'Should successfully update actor name',
			),
			'nonexistent_actor'  => array(
				array(
					'type'   => 'Update',
					'actor'  => 'https://example.com/nonexistent',
					'object' => array( 'type' => 'Person' ),
				),
				new \WP_Error( 'not_found', 'Actor not found' ),
				'error',
				'Should handle non-existent actor gracefully',
			),
		);
	}

	/**
	 * An Update drops the cached copy of its object, however the object is given.
	 *
	 * @dataProvider update_object_provider
	 * @covers ::handle_update
	 *
	 * @param string|array $update_object The `object` of the Update.
	 * @param string|array $actor         The actor sending the Update.
	 */
	public function test_handle_update_drops_the_cached_object( $update_object, $actor = 'https://example.com/users/alice' ) {
		$this->stub_remote_requests();
		$id                     = 'https://example.com/notes/1';
		$this->responses[ $id ] = array(
			'id'   => $id,
			'type' => 'Note',
		);

		Proxy::get( $id );
		Update::handle_update(
			array(
				'type'   => 'Update',
				'actor'  => $actor,
				'object' => $update_object,
			),
			array( 1 ),
			null
		);
		$before = $this->requests;
		Proxy::get( $id );
		$this->unstub_remote_requests();

		$this->assertSame( $before + 1, $this->requests, 'The object is fetched again after the Update.' );
	}

	/**
	 * The shapes an Update's object arrives in.
	 *
	 * @return array[]
	 */
	public function update_object_provider() {
		return array(
			'inline actor' => array(
				'https://example.com/notes/1',
				array(
					'id'   => 'https://example.com/users/alice',
					'type' => 'Person',
				),
			),
			'bare id'      => array( 'https://example.com/notes/1' ),
			'inlined'      => array(
				array(
					'id'   => 'https://example.com/notes/1',
					'type' => 'Note',
				),
			),
		);
	}

	/**
	 * An Update from an actor on another host than the object does not touch the cache.
	 *
	 * @covers ::handle_update
	 */
	public function test_handle_update_from_a_foreign_actor_keeps_the_cached_object() {
		$this->stub_remote_requests();
		$id                     = 'https://example.com/notes/1';
		$this->responses[ $id ] = array(
			'id'   => $id,
			'type' => 'Note',
		);

		Proxy::get( $id );
		Update::handle_update(
			array(
				'type'   => 'Update',
				'actor'  => 'https://example.org/users/mallory',
				'object' => $id,
			),
			array( 1 ),
			null
		);
		$before = $this->requests;
		Proxy::get( $id );
		$this->unstub_remote_requests();

		$this->assertSame( $before, $this->requests, 'The object is still served from the cache.' );
	}
}
