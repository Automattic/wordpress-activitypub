<?php
/**
 * Test file for Delete handler.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Handler;

use Activitypub\Activity\Activity;
use Activitypub\Activity\Base_Object;
use Activitypub\Collection\Actors;
use Activitypub\Collection\Remote_Actors;
use Activitypub\Collection\Remote_Posts;
use Activitypub\Handler\Delete;
use Activitypub\Proxy;
use Activitypub\Tests\Quote_Post_Fixtures;
use Activitypub\Tests\Remote_Request_Stub;
use Activitypub\Tests\Uri_Test_Cases;
use Activitypub\Tombstone;

use function Activitypub\get_object_id;
use function Activitypub\home_host;
use function Activitypub\object_to_uri;

/**
 * Test class for Delete handler.
 *
 * @coversDefaultClass \Activitypub\Handler\Delete
 */
class Test_Delete extends \WP_UnitTestCase {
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
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		self::$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\get_user_by( 'id', self::$user_id )->add_cap( 'activitypub' );

		// Initialize Delete handler for all tests.
		Delete::init();
	}

	/**
	 * Set up the test.
	 */
	public function set_up() {
		parent::set_up();

		\add_filter( 'pre_get_remote_metadata_by_actor', array( self::class, 'get_remote_metadata_by_actor' ), 0, 2 );

		$this->add_quoted_object_mock();
	}

	/**
	 * Tear down the test.
	 */
	public function tear_down() {
		\remove_filter( 'pre_get_remote_metadata_by_actor', array( self::class, 'get_remote_metadata_by_actor' ) );
		$this->unstub_remote_requests();
		\delete_option( 'activitypub_rfc9421_signature' );
		$this->remove_quoted_object_mock();

		parent::tear_down();
	}

	/**
	 * Test delete interactions.
	 */
	public function test_delete_interactions() {
		self::factory()->comment->create_many(
			5,
			array(
				'author_url'   => get_author_posts_url( self::$user_id ),
				'comment_meta' => array( 'protocol' => 'activitypub' ),
			)
		);

		Delete::delete_interactions( get_author_posts_url( self::$user_id ) );

		$this->assertEmpty( get_comments( array( 'user_id' => self::$user_id ) ) );
	}

	/**
	 * Test delete_interactions action deletes comments from actor.
	 *
	 * @covers ::delete_interactions
	 */
	public function test_delete_actor_interactions() {
		// Create a test post.
		$post_id = self::factory()->post->create(
			array(
				'post_author' => self::$user_id,
			)
		);

		$actor_url = 'https://example.com/users/testactor';

		// Mock actor metadata.
		$http_get_filter = static function () use ( $actor_url ) {
			return array(
				'type'              => 'Person',
				'name'              => 'Test Actor',
				'preferredUsername' => 'testactor',
				'id'                => $actor_url,
				'url'               => 'https://example.com/@testactor',
				'inbox'             => $actor_url . '/inbox',
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $http_get_filter );

		$actor = \Activitypub\Collection\Remote_Actors::fetch_by_uri( $actor_url );

		// Create test comments with ActivityPub protocol metadata.
		$comment_ids = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$comment_id = self::factory()->comment->create(
				array(
					'comment_post_ID'    => $post_id,
					'comment_author'     => 'Test Actor',
					'comment_author_url' => $actor_url,
					'comment_content'    => "Test comment $i",
				)
			);
			// Add ActivityPub protocol metadata and remote actor reference.
			\add_comment_meta( $comment_id, 'protocol', 'activitypub' );
			\add_comment_meta( $comment_id, '_activitypub_remote_actor_id', $actor->ID );
			$comment_ids[] = $comment_id;
		}

		// Create a non-ActivityPub comment that should not be deleted.
		$other_comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_author'  => 'Other User',
				'comment_content' => 'Other comment',
			)
		);

		// Verify comments exist.
		foreach ( $comment_ids as $comment_id ) {
			$this->assertNotNull( \get_comment( $comment_id ), "Comment $comment_id should exist" );
		}
		$this->assertNotNull( \get_comment( $other_comment_id ), 'Other comment should exist' );

		// Trigger the delete_interactions action with remote actor ID.
		\do_action( 'activitypub_delete_remote_actor_interactions', $actor->ID );

		// Verify ActivityPub comments were deleted.
		foreach ( $comment_ids as $comment_id ) {
			$this->assertNull( \get_comment( $comment_id ), "Comment $comment_id should be deleted" );
		}

		// Verify non-ActivityPub comment still exists.
		$this->assertNotNull( \get_comment( $other_comment_id ), 'Other comment should not be deleted' );

		// Clean up.
		\remove_filter( 'activitypub_pre_http_get_remote_object', $http_get_filter );
	}

	/**
	 * Test delete_interactions with no comments returns false.
	 *
	 * @covers ::delete_interactions
	 */
	public function test_delete_actor_interactions_no_comments() {
		$nonexistent_actor_id = 999999;

		// Mock the return value to capture it.
		$result                     = null;
		$delete_interactions_action = static function ( $actor_id ) use ( &$result ): void {
			$result = Delete::delete_interactions( $actor_id );
		};
		\add_action( 'activitypub_delete_remote_actor_interactions', $delete_interactions_action, 5 );

		\do_action( 'activitypub_delete_remote_actor_interactions', $nonexistent_actor_id );

		// Verify it returns false when no comments exist.
		$this->assertFalse( $result, 'Should return false when no comments exist' );

		\remove_action( 'activitypub_delete_remote_actor_interactions', $delete_interactions_action, 5 );
	}

	/**
	 * Test delete_posts action deletes posts from actor.
	 *
	 * @covers ::delete_posts
	 */
	public function test_delete_actor_posts() {
		$actor_url = 'https://example.com/users/testactor';

		// Mock actor metadata.
		$http_get_filter = static function () use ( $actor_url ) {
			return array(
				'type'              => 'Person',
				'name'              => 'Test Actor',
				'preferredUsername' => 'testactor',
				'id'                => $actor_url,
				'url'               => 'https://example.com/@testactor',
				'inbox'             => $actor_url . '/inbox',
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $http_get_filter );

		$actor = \Activitypub\Collection\Remote_Actors::fetch_by_uri( $actor_url );

		// Create test posts attributed to the actor.
		$post_ids = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$post_id = self::factory()->post->create(
				array(
					'post_type'   => \Activitypub\Collection\Remote_Posts::POST_TYPE,
					'post_author' => $actor->ID,
					'post_title'  => "Test Post $i",
					'post_status' => 'publish',
				)
			);
			// Add the remote actor ID meta that Remote_Posts::get_by_remote_actor() looks for.
			\add_post_meta( $post_id, '_activitypub_remote_actor_id', $actor->ID );
			$post_ids[] = $post_id;
		}

		// Verify posts exist.
		foreach ( $post_ids as $post_id ) {
			$this->assertNotNull( \get_post( $post_id ), "Post $post_id should exist" );
		}

		// Trigger the delete_posts action with remote actor ID.
		\do_action( 'activitypub_delete_remote_actor_posts', $actor->ID );

		// Verify posts were deleted.
		foreach ( $post_ids as $post_id ) {
			$this->assertNull( \get_post( $post_id ), "Post $post_id should be deleted" );
		}

		// Clean up.
		\remove_filter( 'activitypub_pre_http_get_remote_object', $http_get_filter );
	}

	/**
	 * Test delete_posts with no posts returns false.
	 *
	 * @covers ::delete_posts
	 */
	public function test_delete_actor_posts_no_posts() {
		$nonexistent_actor_id = 999999;

		// Mock the return value to capture it.
		$result              = null;
		$delete_posts_action = static function ( $actor_id ) use ( &$result ): void {
			$result = Delete::delete_posts( $actor_id );
		};
		\add_action( 'activitypub_delete_remote_actor_posts', $delete_posts_action, 5 );

		\do_action( 'activitypub_delete_remote_actor_posts', $nonexistent_actor_id );

		// Verify it returns false when no posts exist.
		$this->assertFalse( $result, 'Should return false when no posts exist' );

		\remove_action( 'activitypub_delete_remote_actor_posts', $delete_posts_action, 5 );
	}

	/**
	 * Test delete_object with Tombstone type object having only an id.
	 *
	 * This tests the scenario where a Delete activity contains a Tombstone object
	 * with only an 'id' field, which is common in ActivityPub implementations.
	 *
	 * @covers ::delete_object
	 * @covers ::maybe_delete_interaction
	 * @covers ::maybe_delete_post
	 */
	public function test_delete_object_with_tombstone_id_only() {
		$post_id = self::factory()->post->create(
			array(
				'post_author' => self::$user_id,
			)
		);

		$actor_url  = 'https://example.com/users/testactor';
		$object_url = 'https://example.com/objects/123';

		// Create a comment (interaction) that will be deleted.
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'    => $post_id,
				'comment_type'       => 'like',
				'comment_author'     => 'Test Actor',
				'comment_author_url' => $actor_url,
				'comment_meta'       => array(
					'protocol'  => 'activitypub',
					'source_id' => $object_url,
				),
			)
		);

		// Create a Delete activity with Tombstone type and only an id.
		$activity = array(
			'type'   => 'Delete',
			'actor'  => $actor_url,
			'object' => array(
				'type' => 'Tombstone',
				'id'   => $object_url,
			),
		);

		// Mock HTTP request to return 410 Gone for the tombstone check.
		$filter = function ( $preempt, $args, $url ) use ( $object_url ) {
			if ( $url === $object_url ) {
				return array(
					'body'     => '',
					'response' => array( 'code' => 410 ),
				);
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		// Verify comment exists before delete.
		$this->assertInstanceOf( 'WP_Comment', \get_comment( $comment_id ), 'Comment should exist before delete' );

		// Call delete_object.
		Delete::delete_object( $activity, array( self::$user_id ) );

		// Verify comment was deleted.
		$this->assertNull( \get_comment( $comment_id ), 'Comment should be deleted after delete_object' );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * Test that a Tombstone only deletes interactions stored under its exact ID.
	 *
	 * @covers ::maybe_delete_interaction
	 * @dataProvider lookalike_uri_provider
	 *
	 * @param string $stored    The stored ID.
	 * @param string $requested The requested ID.
	 */
	public function test_maybe_delete_interaction_matches_exact_id( $stored, $requested ) {
		$post_id    = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => 'like',
				'comment_meta'    => array(
					'protocol'  => 'activitypub',
					'source_id' => \esc_url_raw( $stored ),
				),
			)
		);

		$filter = function ( $preempt, $args, $url ) use ( $requested ) {
			if ( $url === $requested ) {
				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array( 'code' => 410 ),
				);
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		$delete = array(
			'type'   => 'Delete',
			'actor'  => \sprintf( 'https://%s/users/author', \wp_parse_url( $requested, PHP_URL_HOST ) ),
			'object' => $requested,
		);

		$this->assertFalse( Delete::maybe_delete_interaction( $delete ) );
		$this->assertInstanceOf( 'WP_Comment', \get_comment( $comment_id ) );

		// The other host's own interaction is the one deleted.
		$other_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => 'like',
				'comment_meta'    => array(
					'protocol'  => 'activitypub',
					'source_id' => \esc_url_raw( $requested ),
				),
			)
		);

		$this->assertTrue( Delete::maybe_delete_interaction( $delete ) );
		$this->assertNull( \get_comment( $other_id ) );
		$this->assertInstanceOf( 'WP_Comment', \get_comment( $comment_id ) );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * A Delete of an actor that is gone only deletes the actor stored under exactly that ID.
	 *
	 * @covers ::maybe_delete_follower
	 * @dataProvider lookalike_uri_provider
	 * @dataProvider escaped_uri_provider
	 *
	 * @param string $stored    The stored actor ID.
	 * @param string $requested The ID that is gone.
	 */
	public function test_maybe_delete_follower_matches_exact_id( $stored, $requested ) {
		$actor_id = Remote_Actors::upsert( $this->actor_for_uri( $stored ) );
		$this->assertIsInt( $actor_id );

		$this->stub_remote_requests();
		$this->responses[ $requested ] = 410;

		$delete = array(
			'type'   => 'Delete',
			'actor'  => $requested,
			'object' => $requested,
		);

		$this->assertFalse( Delete::maybe_delete_follower( $delete ) );
		$this->assertInstanceOf( 'WP_Post', \get_post( $actor_id ), 'The stored actor must stay.' );

		$this->unstub_remote_requests();
	}

	/**
	 * A Delete of an object that is gone only deletes the reader post stored under exactly that ID.
	 *
	 * @covers ::maybe_delete_post
	 * @dataProvider lookalike_uri_provider
	 * @dataProvider escaped_uri_provider
	 *
	 * @param string $stored    The stored object ID.
	 * @param string $requested The ID that is gone.
	 */
	public function test_maybe_delete_post_matches_exact_id( $stored, $requested ) {
		$post_id = \wp_insert_post(
			array(
				'post_type'   => \Activitypub\Collection\Remote_Posts::POST_TYPE,
				'post_title'  => 'Note',
				'post_status' => 'publish',
				'guid'        => \esc_url_raw( $stored ),
			)
		);

		$this->stub_remote_requests();
		$this->responses[ $requested ] = 410;

		$delete = array(
			'type'   => 'Delete',
			'actor'  => \sprintf( 'https://%s/users/author', \wp_parse_url( $requested, PHP_URL_HOST ) ),
			'object' => $requested,
		);

		$this->assertFalse( Delete::maybe_delete_post( $delete ) );
		$this->assertInstanceOf( 'WP_Post', \get_post( $post_id ), 'The stored post must stay.' );

		$this->unstub_remote_requests();
	}

	/**
	 * Test delete_object with Tombstone type for post deletion.
	 *
	 * Tests deleting a post from the Posts collection using a Tombstone object.
	 *
	 * @covers ::delete_object
	 * @covers ::maybe_delete_post
	 */
	public function test_delete_object_tombstone_deletes_post() {
		$object_url = 'https://example.com/notes/456';
		$actor_url  = 'https://example.com/users/testactor';

		// Create a post in the Posts collection.
		$post_id = \wp_insert_post(
			array(
				'post_type'    => \Activitypub\Collection\Remote_Posts::POST_TYPE,
				'post_title'   => 'Test Note',
				'post_content' => 'Test content',
				'post_status'  => 'publish',
				'guid'         => $object_url,
			)
		);

		// Create Delete activity with Tombstone.
		$activity = array(
			'type'   => 'Delete',
			'actor'  => $actor_url,
			'object' => array(
				'type' => 'Tombstone',
				'id'   => $object_url,
			),
		);

		// Mock HTTP request to return 410 Gone for the tombstone check.
		$filter = function ( $preempt, $args, $url ) use ( $object_url ) {
			if ( $url === $object_url ) {
				return array(
					'body'     => '',
					'response' => array( 'code' => 410 ),
				);
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		// Verify post exists before delete.
		$this->assertInstanceOf( 'WP_Post', \get_post( $post_id ), 'Post should exist before delete' );

		// Call delete_object.
		Delete::delete_object( $activity, array( self::$user_id ) );

		// Verify post was deleted.
		$this->assertNull( \get_post( $post_id ), 'Post should be deleted after delete_object' );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * Test delete_object with Tombstone but no matching content.
	 *
	 * Verifies that delete_object handles gracefully when there's nothing to delete.
	 *
	 * @covers ::delete_object
	 * @covers ::maybe_delete_interaction
	 * @covers ::maybe_delete_post
	 */
	public function test_delete_object_tombstone_no_matching_content() {
		$object_url = 'https://example.com/nonexistent/789';
		$actor_url  = 'https://example.com/users/testactor';

		// Create Delete activity with Tombstone for non-existent content.
		$activity = array(
			'type'   => 'Delete',
			'actor'  => $actor_url,
			'object' => array(
				'type' => 'Tombstone',
				'id'   => $object_url,
			),
		);

		// Mock HTTP request to return 410 Gone for the tombstone check.
		$filter = function ( $preempt, $args, $url ) use ( $object_url ) {
			if ( $url === $object_url ) {
				return array(
					'body'     => '',
					'response' => array( 'code' => 410 ),
				);
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		// Track if the action was fired.
		$action_fired   = false;
		$action_success = null;

		$handled_delete_action = static function ( $act, $users, $success ) use ( &$action_fired, &$action_success ): void {
			$action_fired   = true;
			$action_success = $success;
		};
		\add_action( 'activitypub_handled_delete', $handled_delete_action, 10, 3 );

		// Call delete_object - should not throw errors.
		Delete::delete_object( $activity, array( self::$user_id ) );

		// Verify action was fired but success is false (nothing to delete).
		$this->assertTrue( $action_fired, 'activitypub_handled_delete action should fire' );
		$this->assertFalse( $action_success, 'Success should be false when nothing was deleted' );

		\remove_filter( 'pre_http_request', $filter );
		\remove_action( 'activitypub_handled_delete', $handled_delete_action, 10 );
	}

	/**
	 * Test delete_object with Tombstone as string ID.
	 *
	 * Tests the case where the object is just a string URL (without type field).
	 *
	 * @covers ::delete_object
	 * @covers ::maybe_delete_interaction
	 */
	public function test_delete_object_with_tombstone_string_id() {
		$post_id = self::factory()->post->create(
			array(
				'post_author' => self::$user_id,
			)
		);

		$actor_url  = 'https://example.com/users/testactor';
		$object_url = 'https://example.com/objects/string-test';

		// Create a comment.
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'    => $post_id,
				'comment_type'       => 'announce',
				'comment_author'     => 'Test Actor',
				'comment_author_url' => $actor_url,
				'comment_meta'       => array(
					'protocol'  => 'activitypub',
					'source_id' => $object_url,
				),
			)
		);

		// Create Delete activity with object as string (common pattern).
		$activity = array(
			'type'   => 'Delete',
			'actor'  => $actor_url,
			'object' => $object_url,
		);

		// Mock HTTP request to return 404 Not Found for the tombstone check.
		$filter = function ( $preempt, $args, $url ) use ( $object_url ) {
			if ( $url === $object_url ) {
				return array(
					'body'     => '',
					'response' => array( 'code' => 404 ),
				);
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		// Verify comment exists.
		$this->assertInstanceOf( 'WP_Comment', \get_comment( $comment_id ), 'Comment should exist before delete' );

		// Call delete_object.
		Delete::delete_object( $activity, array( self::$user_id ) );

		// Verify comment was deleted.
		$this->assertNull( \get_comment( $comment_id ), 'Comment should be deleted when object is string URL' );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * A Delete removes no comment whose object still resolves.
	 *
	 * Signature verification is deferred for Deletes, so the body is untrusted. An `id` that is not
	 * a string must not be used as a lookup value, and an inline Tombstone is no proof.
	 *
	 * @dataProvider unproven_comment_delete_provider
	 * @covers ::handle_delete
	 * @covers ::maybe_delete_interaction
	 *
	 * @param array|string $delete_object The Delete object.
	 */
	public function test_unproven_delete_keeps_comments( $delete_object ) {
		$post_id  = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$comments = array();

		$this->stub_remote_requests();

		foreach ( array( 'https://example.com/notes/1', 'https://example.com/notes/2' ) as $uri ) {
			$this->responses[ $uri ] = array(
				'id'   => $uri,
				'type' => 'Note',
			);

			$comments[] = self::factory()->comment->create(
				array(
					'comment_post_ID' => $post_id,
					'comment_meta'    => array(
						'protocol'  => 'activitypub',
						'source_id' => $uri,
					),
				)
			);
		}

		$comments[] = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );

		Delete::handle_delete(
			array(
				'id'     => 'https://example.org/activities/1',
				'type'   => 'Delete',
				'actor'  => 'https://example.org/users/mallory',
				'object' => $delete_object,
			),
			array( self::$user_id )
		);

		$this->unstub_remote_requests();

		foreach ( $comments as $comment_id ) {
			$this->assertInstanceOf( 'WP_Comment', \get_comment( $comment_id ) );
		}
	}

	/**
	 * Test that a Delete signed by the owner removes the object without fetching it.
	 *
	 * The remote server may still answer with a cached copy right after the deletion.
	 *
	 * @dataProvider signed_delete_provider
	 * @covers ::defer_signature_verification
	 * @covers ::maybe_delete_interaction
	 * @covers ::maybe_delete_post
	 *
	 * @param string $target  The local copy: 'comment', 'post' or 'both'.
	 * @param string $signer  The actor whose key signs the request.
	 * @param string $actor   The actor of the Delete.
	 * @param bool   $deleted Whether the local copy is deleted.
	 */
	public function test_signed_delete_by_owner( $target, $signer, $actor, $deleted ) {
		$note = 'https://example.com/users/alice/statuses/1';

		$this->stub_cached_note( $note );

		$owner_id = $this->store_signing_actor( 'https://example.com/users/alice' );
		$this->store_signing_actor( 'https://example.com/users/bob' );

		$comment_id = null;
		$post_id    = null;
		if ( 'post' !== $target ) {
			$comment_id = $this->create_owned_comment( $note, $owner_id );
		}
		if ( 'comment' !== $target ) {
			$post_id = self::factory()->post->create(
				array(
					'post_type'  => Remote_Posts::POST_TYPE,
					'guid'       => $note,
					'meta_input' => array( '_activitypub_remote_actor_id' => $owner_id ),
				)
			);
		}

		$delete = array(
			'id'     => $actor . '#delete',
			'type'   => 'Delete',
			'actor'  => $actor,
			'object' => array(
				'id'   => $note,
				'type' => 'Tombstone',
			),
		);

		$this->sign_delete( $delete, $signer );
		Delete::handle_delete( $delete, array( self::$user_id ) );

		if ( $comment_id ) {
			$this->assertSame( ! $deleted, \get_comment( $comment_id ) instanceof \WP_Comment );
		}
		if ( $post_id ) {
			$this->assertSame( ! $deleted, \get_post( $post_id ) instanceof \WP_Post );
		}
	}

	/**
	 * Test that the signature of a Delete is only checked for a local copy.
	 *
	 * @covers ::defer_signature_verification
	 * @covers ::delete_object
	 */
	public function test_signed_delete_without_local_copy_skips_the_signature() {
		$this->stub_remote_requests();

		$delete = array(
			'id'     => 'https://example.com/users/carol#delete',
			'type'   => 'Delete',
			'actor'  => 'https://example.com/users/carol',
			'object' => 'https://example.com/users/carol/statuses/1',
		);

		// The actor is not stored, so a signature check would have to fetch its key.
		$this->sign_delete( $delete, 'https://example.com/users/carol' );
		Delete::handle_delete( $delete, array( self::$user_id ) );

		// Nothing is stored or cached, so neither the key nor the object is fetched.
		$this->assertSame( 0, $this->requests );
	}

	/**
	 * Test that a Delete of something the site has no copy of sends no request.
	 *
	 * @dataProvider delete_without_a_local_copy_provider
	 * @covers ::handle_delete
	 * @covers ::maybe_delete_follower
	 * @covers ::maybe_delete_post
	 *
	 * @param string|array $object_data The object of the Delete.
	 */
	public function test_delete_without_a_local_copy_sends_no_request( $object_data ) {
		$this->stub_remote_requests();

		Delete::handle_delete(
			array(
				'id'     => 'https://remote.example/users/dave#delete',
				'type'   => 'Delete',
				'actor'  => 'https://remote.example/users/dave',
				'object' => $object_data,
			),
			array( self::$user_id )
		);

		$this->assertSame( 0, $this->requests );
	}

	/**
	 * Every kind of object the handler tells apart.
	 *
	 * @return array The objects.
	 */
	public function delete_without_a_local_copy_provider() {
		$objects = array(
			'the actor'              => array( 'https://remote.example/users/dave' ),
			'an id'                  => array( 'https://remote.example/users/dave/statuses/1' ),
			'an id on another host'  => array( 'https://other.example/notes/1' ),
			'an object without type' => array( array( 'id' => 'https://remote.example/users/dave/statuses/1' ) ),
		);

		$actor_types  = array( 'Person', 'Group', 'Organization', 'Service', 'Application' );
		$object_types = array( 'Note', 'Article', 'Image', 'Audio', 'Video', 'Event', 'Document', 'Tombstone' );

		foreach ( $actor_types as $type ) {
			$objects[ $type ] = array(
				array(
					'id'   => 'https://remote.example/users/dave',
					'type' => $type,
				),
			);
		}

		foreach ( $object_types as $type ) {
			$objects[ $type ] = array(
				array(
					'id'   => 'https://remote.example/users/dave/statuses/1',
					'type' => $type,
				),
			);
		}

		return $objects;
	}

	/**
	 * Test that a verified signature only counts for its own Delete.
	 *
	 * @covers ::handle_delete
	 */
	public function test_signature_does_not_carry_over_to_the_next_delete() {
		$note = 'https://example.com/users/alice/statuses/2';

		$this->stub_cached_note( $note );

		$owner_id   = $this->store_signing_actor( 'https://example.com/users/alice' );
		$comment_id = $this->create_owned_comment( $note, $owner_id );

		// A signed Delete of something else, then an unsigned Delete of the comment.
		$other = array(
			'id'     => 'https://example.com/users/alice#delete-1',
			'type'   => 'Delete',
			'actor'  => 'https://example.com/users/alice',
			'object' => 'https://example.com/users/alice/statuses/1',
		);
		$this->sign_delete( $other, 'https://example.com/users/alice' );
		Delete::handle_delete( $other, array( self::$user_id ) );

		Delete::handle_delete(
			array(
				'id'     => 'https://example.com/users/alice#delete-2',
				'type'   => 'Delete',
				'actor'  => 'https://example.com/users/alice',
				'object' => $note,
			),
			array( self::$user_id )
		);

		$this->assertInstanceOf( \WP_Comment::class, \get_comment( $comment_id ) );
	}

	/**
	 * Store a remote actor whose key signs the test requests.
	 *
	 * @param string $uri The actor URI.
	 *
	 * @return int The ID of the remote actor post.
	 */
	private function store_signing_actor( $uri ) {
		return Remote_Actors::upsert(
			\array_merge(
				$this->actor_for_uri( $uri ),
				array(
					'publicKey' => array(
						'id'           => $uri . '#main-key',
						'owner'        => $uri,
						'publicKeyPem' => Actors::get_keypair( 1 )['public_key'],
					),
				)
			)
		);
	}

	/**
	 * Answer remote requests, with a Note that still resolves like a cached copy.
	 *
	 * @param string $note The ID of the Note.
	 */
	private function stub_cached_note( $note ) {
		$this->stub_remote_requests();
		$this->responses[ $note ] = array(
			'id'   => $note,
			'type' => 'Note',
		);
	}

	/**
	 * Create a comment for a remote Note, owned by a remote actor.
	 *
	 * @param string $note     The ID of the Note.
	 * @param int    $owner_id The ID of the remote actor post.
	 *
	 * @return int The comment ID.
	 */
	private function create_owned_comment( $note, $owner_id ) {
		return self::factory()->comment->create(
			array(
				'comment_post_ID' => self::factory()->post->create(),
				'comment_meta'    => array(
					'protocol'                     => 'activitypub',
					'source_id'                    => $note,
					'_activitypub_remote_actor_id' => $owner_id,
				),
			)
		);
	}

	/**
	 * Pass a signed inbox request for a Delete through the signature deferral.
	 *
	 * @param array  $delete The Delete activity.
	 * @param string $signer The actor whose key signs the request.
	 */
	private function sign_delete( $delete, $signer ) {
		$this->assertTrue( Delete::defer_signature_verification( false, $this->build_signed_request( $delete, $signer ), false ) );
	}

	/**
	 * Build a signed shared inbox request for a Delete.
	 *
	 * @param array  $delete The Delete activity.
	 * @param string $signer The actor whose key signs the request.
	 *
	 * @return \WP_REST_Request The request.
	 */
	private function build_signed_request( $delete, $signer ) {
		\update_option( 'activitypub_rfc9421_signature', '0' );

		$args = \apply_filters(
			'http_request_args',
			array(
				'method'      => 'POST',
				'body'        => \wp_json_encode( $delete ),
				'key_id'      => $signer . '#main-key',
				'private_key' => Actors::get_private_key( 1 ),
				'user_id'     => 1,
				'headers'     => array(
					'Content-Type' => 'application/activity+json',
					'Date'         => \gmdate( 'D, d M Y H:i:s T' ),
					'Host'         => home_host(),
				),
			),
			\sprintf( 'https://%s/wp-json/activitypub/1.0/inbox', home_host() )
		);

		$request = new \WP_REST_Request( 'POST', '/activitypub/1.0/inbox' );
		$request->set_body( $args['body'] );
		$request->set_headers( $args['headers'] );

		return $request;
	}

	/**
	 * Test that a signed Delete through the shared inbox removes the owner's comment.
	 *
	 * The inbox runs the permission check first and the handler for every recipient, then once
	 * for the shared inbox, so the request has to survive until that call.
	 *
	 * @covers ::defer_signature_verification
	 * @covers ::handle_delete
	 */
	public function test_signed_delete_through_the_shared_inbox() {
		$note = 'https://example.com/users/alice/statuses/3';

		$this->stub_cached_note( $note );

		$owner_id   = $this->store_signing_actor( 'https://example.com/users/alice' );
		$comment_id = $this->create_owned_comment( $note, $owner_id );

		$delete = array(
			'id'     => $note . '#delete',
			'type'   => 'Delete',
			'actor'  => 'https://example.com/users/alice',
			'to'     => array( Actors::get_by_id( self::$user_id )->get_id() ),
			'object' => array(
				'id'   => $note,
				'type' => 'Tombstone',
			),
		);

		$response = \rest_do_request( $this->build_signed_request( $delete, 'https://example.com/users/alice' ) );

		$this->assertSame( 202, $response->get_status() );
		$this->assertNull( \get_comment( $comment_id ) );
	}

	/**
	 * Signed Deletes of a comment and a reader post.
	 *
	 * @return array[] Test cases: [ target, signer, actor, deleted ].
	 */
	public function signed_delete_provider() {
		$alice = 'https://example.com/users/alice';
		$bob   = 'https://example.com/users/bob';

		return array(
			'comment, signed by the owner'     => array( 'comment', $alice, $alice, true ),
			'comment, signed by another actor' => array( 'comment', $bob, $bob, false ),
			'comment, signer is not the actor' => array( 'comment', $bob, $alice, false ),
			'post, signed by the owner'        => array( 'post', $alice, $alice, true ),
			'post, signed by another actor'    => array( 'post', $bob, $bob, false ),
			'post, signer is not the actor'    => array( 'post', $bob, $alice, false ),
			'both, signed by the owner'        => array( 'both', $alice, $alice, true ),
			'both, signed by another actor'    => array( 'both', $bob, $bob, false ),
		);
	}

	/**
	 * Delete objects that do not prove a deletion.
	 *
	 * @return array Test cases.
	 */
	public function unproven_comment_delete_provider() {
		return array(
			'id is an inline tombstone' => array(
				array(
					'type' => 'Note',
					'id'   => array(
						'type'   => 'Tombstone',
						'target' => 'https://example.com/notes/1',
						'origin' => 'https://example.com/notes/2',
					),
				),
			),
			'object still resolves'     => array( 'https://example.com/notes/1' ),
		);
	}

	/**
	 * Get remote metadata by actor.
	 *
	 * @param string $value Value.
	 * @param string $actor Actor.
	 * @return array
	 */
	public static function get_remote_metadata_by_actor( $value, $actor ) {
		return array(
			'name' => 'Test Actor',
			'icon' => array(
				'url' => 'https://example.com/icon',
			),
			'url'  => $actor,
			'id'   => $actor,
		);
	}

	/**
	 * Test maybe_bury adds URL to tombstone registry for Delete activity with object.
	 *
	 * @covers ::maybe_bury
	 */
	public function test_maybe_bury_adds_url_for_delete_activity() {
		$object_url = 'https://example.com/posts/bury-test-' . time();

		// Create a mock activity object.
		$object = new Base_Object();
		$object->set_id( $object_url );
		$object->set_url( $object_url );
		$object->set_type( 'Note' );

		$activity = new Activity();
		$activity->set_type( 'Delete' );
		$activity->set_object( $object );

		// Verify URL is not in tombstone registry.
		$this->assertFalse( Tombstone::exists_local( $object_url ) );

		// Trigger maybe_bury.
		Delete::maybe_bury( 1, $activity );

		// Verify URL was added to tombstone registry.
		$this->assertTrue( Tombstone::exists_local( $object_url ) );

		// Clean up.
	}

	/**
	 * Test maybe_bury handles Delete activity with string object.
	 *
	 * @covers ::maybe_bury
	 */
	public function test_maybe_bury_handles_string_object() {
		$object_url = 'https://example.com/posts/string-object-' . time();

		$activity = new Activity();
		$activity->set_type( 'Delete' );
		$activity->set_object( $object_url );

		// Verify URL is not in tombstone registry.
		$this->assertFalse( Tombstone::exists_local( $object_url ) );

		// Trigger maybe_bury.
		Delete::maybe_bury( 1, $activity );

		// Verify URL was added to tombstone registry.
		$this->assertTrue( Tombstone::exists_local( $object_url ) );

		// Clean up.
	}

	/**
	 * Test maybe_bury ignores non-Delete activities.
	 *
	 * @covers ::maybe_bury
	 */
	public function test_maybe_bury_ignores_non_delete_activities() {
		$object_url = 'https://example.com/posts/non-delete-' . time();

		$object = new Base_Object();
		$object->set_id( $object_url );
		$object->set_url( $object_url );
		$object->set_type( 'Note' );

		// Test with Create activity.
		$activity = new Activity();
		$activity->set_type( 'Create' );
		$activity->set_object( $object );

		Delete::maybe_bury( 1, $activity );

		// URL should NOT be in tombstone registry.
		$this->assertFalse( Tombstone::exists_local( $object_url ) );

		// Test with Update activity.
		$activity->set_type( 'Update' );
		Delete::maybe_bury( 1, $activity );

		// URL should still NOT be in tombstone registry.
		$this->assertFalse( Tombstone::exists_local( $object_url ) );
	}

	/**
	 * Test maybe_bury handles Delete activity with null object.
	 *
	 * @covers ::maybe_bury
	 */
	public function test_maybe_bury_handles_null_object() {
		$activity = new Activity();
		$activity->set_type( 'Delete' );
		// Object is null/not set.

		// This should not throw any errors.
		Delete::maybe_bury( 1, $activity );

		// Just verify no exception was thrown.
		$this->assertTrue( true );
	}

	/**
	 * Test maybe_bury buries both ID and URL when they differ.
	 *
	 * @covers ::maybe_bury
	 */
	public function test_maybe_bury_buries_both_id_and_url() {
		$object_id  = 'https://example.com/posts/id-' . time();
		$object_url = 'https://example.com/@user/posts/url-' . time();

		$object = new Base_Object();
		$object->set_id( $object_id );
		$object->set_url( $object_url );
		$object->set_type( 'Note' );

		$activity = new Activity();
		$activity->set_type( 'Delete' );
		$activity->set_object( $object );

		Delete::maybe_bury( 1, $activity );

		// Both ID and URL should be in tombstone registry.
		$this->assertTrue( Tombstone::exists_local( $object_id ) );
		$this->assertTrue( Tombstone::exists_local( $object_url ) );

		// Clean up.
	}

	/**
	 * When a caller forces signature verification, the Delete carve-out
	 * must not override it. The default inbox path (force_signature=false)
	 * continues to defer for Delete activities.
	 *
	 * @covers ::defer_signature_verification
	 */
	public function test_defer_signature_verification_respects_force_signature() {
		$request = new \WP_REST_Request( 'POST', '/activitypub/1.0/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( array( 'type' => 'Delete' ) ) );
		$request->get_json_params();

		// Default path: Delete activity on the inbox defers signature verification.
		$this->assertTrue( Delete::defer_signature_verification( false, $request, false ) );

		// Forced-signature path (e.g. FEP-8fcf /followers/sync) must not be overridden.
		$this->assertFalse( Delete::defer_signature_verification( false, $request, true ) );
	}

	/**
	 * Data provider for the inbox-only scoping of the Delete carve-out.
	 *
	 * @return array[] Test cases: [ method, route, expected ].
	 */
	public function data_defer_signature_verification_scope() {
		return array(
			'shared inbox delivery'   => array( 'POST', '/activitypub/1.0/inbox', true ),
			'actor inbox delivery'    => array( 'POST', '/activitypub/1.0/actors/1/inbox', true ),
			'legacy user inbox'       => array( 'POST', '/activitypub/1.0/users/1/inbox', true ),
			'read of a collection'    => array( 'GET', '/activitypub/1.0/actors/1/followers', false ),
			'seek in a collection'    => array( 'GET', '/activitypub/1.0/seek', false ),
			'probe of a collection'   => array( 'HEAD', '/activitypub/1.0/actors/1/followers', false ),
			'non-inbox delivery'      => array( 'POST', '/activitypub/1.0/actors/1/outbox', false ),
			'inbox outside namespace' => array( 'POST', '/wp/v2/inbox', false ),
			'inbox stream'            => array( 'POST', '/activitypub/1.0/actors/1/inbox/stream', false ),
		);
	}

	/**
	 * The `type` in the body is caller-controlled, so the carve-out must only apply
	 * to POST deliveries to an inbox. Everywhere else — reads, seeks, HEAD probes,
	 * other routes — signature verification has to stay in place.
	 *
	 * @dataProvider data_defer_signature_verification_scope
	 * @covers ::defer_signature_verification
	 *
	 * @param string $method   The HTTP method of the request.
	 * @param string $route    The route of the request.
	 * @param bool   $expected Whether signature verification should be deferred.
	 */
	public function test_defer_signature_verification_scope( $method, $route, $expected ) {
		$request = new \WP_REST_Request( $method, $route );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( array( 'type' => 'Delete' ) ) );

		$this->assertSame( $expected, Delete::defer_signature_verification( false, $request, false ) );
	}

	/**
	 * Non-Delete activities pass through the filter unchanged regardless
	 * of force_signature, preserving whatever the incoming $defer value was.
	 *
	 * @covers ::defer_signature_verification
	 */
	public function test_defer_signature_verification_passthrough_for_non_delete() {
		$request = new \WP_REST_Request( 'POST', '/activitypub/1.0/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( array( 'type' => 'Create' ) ) );
		$request->get_json_params();

		$this->assertFalse( Delete::defer_signature_verification( false, $request, false ) );
		$this->assertTrue( Delete::defer_signature_verification( true, $request, false ) );
		$this->assertFalse( Delete::defer_signature_verification( false, $request, true ) );
	}

	/**
	 * A confirmed deletion drops the cached copy of the object.
	 *
	 * The Delete is not signed on this path, so the cached copy is retired only once the object
	 * is gone from its own host, the same confirmation the deletion itself waits for.
	 *
	 * @covers ::maybe_delete_post
	 */
	public function test_a_confirmed_delete_drops_the_cached_object() {
		$this->stub_remote_requests();
		$id                     = 'https://example.com/notes/1';
		$this->responses[ $id ] = array(
			'id'   => $id,
			'type' => 'Note',
		);

		Proxy::get( $id );

		// The object is gone now, which is what `Tombstone::exists()` asks the host.
		$this->responses[ $id ] = 410;
		Delete::maybe_delete_post(
			array(
				'type'   => 'Delete',
				'actor'  => 'https://example.com/users/alice',
				'object' => $id,
			)
		);

		$this->responses[ $id ] = array(
			'id'   => $id,
			'type' => 'Note',
		);
		$before                 = $this->requests;
		Proxy::get( $id );
		$this->unstub_remote_requests();

		$this->assertSame( $before + 1, $this->requests, 'The object is fetched again after the deletion was confirmed.' );
	}

	/**
	 * An unconfirmed Delete does not touch the cache, whoever sent it.
	 *
	 * The object still answers, so the Delete is unproven and nothing is retired. This is the
	 * protection that matters here, because the inbox waives signature verification for Deletes.
	 *
	 * @covers ::handle_delete
	 */
	public function test_an_unconfirmed_delete_keeps_the_cached_object() {
		$this->stub_remote_requests();
		$id                     = 'https://example.com/notes/1';
		$this->responses[ $id ] = array(
			'id'   => $id,
			'type' => 'Note',
		);

		Proxy::get( $id );
		Delete::handle_delete(
			array(
				'type'   => 'Delete',
				'actor'  => 'https://example.org/users/mallory',
				'object' => $id,
			),
			array( 1 )
		);
		$before = $this->requests;
		Proxy::get( $id );
		$this->unstub_remote_requests();

		$this->assertSame( $before, $this->requests, 'The object is still served from the cache.' );
	}

	/**
	 * Actor cache invalidation does not require a stored remote actor.
	 *
	 * @dataProvider cache_deletion_provider
	 * @covers ::maybe_delete_follower
	 *
	 * @param int  $status HTTP status returned by the actor.
	 * @param bool $purged Whether the cached actor should be removed.
	 */
	public function test_delete_actor_without_a_local_record( $status, $purged ) {
		$this->stub_remote_requests();
		$id                     = 'https://example.com/users/cached-only';
		$actor                  = array(
			'id'   => $id,
			'type' => 'Person',
		);
		$this->responses[ $id ] = $actor;
		$this->assertWPError( Remote_Actors::get_by_uri( $id ) );
		$this->assertSame( $actor, Proxy::get( $id ) );

		$this->responses[ $id ] = 200 === $status ? $actor : $status;
		Delete::handle_delete(
			array(
				'type'   => 'Delete',
				'actor'  => $id,
				'object' => $id,
			),
			array( self::$user_id )
		);

		$this->responses[ $id ] = $actor;
		$before                 = $this->requests;
		Proxy::get( $id );
		$this->unstub_remote_requests();

		$this->assertSame( $before + (int) $purged, $this->requests );
		$this->assertWPError( Remote_Actors::get_by_uri( $id ) );
	}

	/**
	 * Inline actor data cannot substitute for confirmation at the actor's URL.
	 *
	 * @dataProvider inline_actor_deletion_provider
	 * @covers ::maybe_delete_follower
	 *
	 * @param string $type   The inline actor's claimed type.
	 * @param int    $status The HTTP status at the actor's URL.
	 * @param bool   $purged Whether the cache should be cleared.
	 */
	public function test_delete_inline_actor_requires_remote_confirmation( $type, $status, $purged ) {
		$this->stub_remote_requests();
		$id                     = 'https://example.com/users/inline-delete';
		$actor                  = array(
			'id'   => $id,
			'type' => 'Person',
		);
		$this->responses[ $id ] = $actor;
		Proxy::get( $id );

		$this->responses[ $id ] = 200 === $status ? $actor : $status;
		Delete::handle_delete(
			array(
				'type'   => 'Delete',
				'actor'  => array(
					'id'   => $id,
					'type' => $type,
				),
				'object' => $actor,
			),
			array( self::$user_id )
		);
		$confirmed = $this->requests;

		$this->responses[ $id ] = $actor;
		Proxy::get( $id );
		$this->unstub_remote_requests();

		$this->assertSame( 2, $confirmed, 'The inline claim must be checked at the actor URL.' );
		$this->assertSame( $confirmed + (int) $purged, $this->requests );
	}

	/**
	 * Untrusted inline claims and confirmed actor deletions.
	 *
	 * @return array The inline actor and remote confirmation cases.
	 */
	public function inline_actor_deletion_provider() {
		return array(
			'forged tombstone' => array( 'Tombstone', 200, false ),
			'confirmed actor'  => array( 'Person', 410, true ),
		);
	}

	/**
	 * Confirmed and unconfirmed remote deletions.
	 *
	 * @return array Test cases.
	 */
	public function cache_deletion_provider() {
		return array(
			'confirmed'   => array( 410, true ),
			'unconfirmed' => array( 200, false ),
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Deletes of QuoteAuthorization stamps on our own quote posts (FEP-044f).
	 * ------------------------------------------------------------------
	 */

	/**
	 * Build the Delete for a stamp.
	 *
	 * @param string $actor Sender.
	 * @param string $stamp Stamp URI.
	 *
	 * @return array Delete activity.
	 */
	private function build_stamp_delete( $actor = 'https://remote.example/users/alice', $stamp = 'https://remote.example/stamps/1' ) {
		return array(
			'type'   => 'Delete',
			'actor'  => $actor,
			'object' => $stamp,
		);
	}

	/**
	 * Deleting the stamp clears it on our post and queues an Update once the stamp is gone.
	 *
	 * @covers ::revoke_quote_authorization
	 */
	public function test_stamp_delete_clears_authorization() {
		$post_id = $this->create_quote_post();
		\update_post_meta( $post_id, '_activitypub_quote_authorization', 'https://remote.example/stamps/1' );
		$before = $this->count_updates( $post_id );

		$gone = $this->mock_stamp_response( 404 );
		Delete::handle_delete( $this->build_stamp_delete(), self::$user_id );
		\remove_filter( 'pre_http_request', $gone );

		$this->assertEmpty( \get_post_meta( $post_id, '_activitypub_quote_authorization', true ) );
		$this->assertSame( $before + 1, $this->count_updates( $post_id ) );
	}

	/**
	 * Only a confirmed stamp revocation removes the shared cached copy.
	 *
	 * @dataProvider cache_deletion_provider
	 * @covers ::revoke_quote_authorization
	 *
	 * @param int  $status HTTP status returned by the stamp.
	 * @param bool $purged Whether the cached stamp should be removed.
	 */
	public function test_stamp_delete_invalidates_only_after_confirmation( $status, $purged ) {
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
		\update_post_meta( $post_id, '_activitypub_quote_authorization', $id );
		$stamp                  = array(
			'id'                => $id,
			'type'              => 'QuoteAuthorization',
			'attributedTo'      => $actor,
			'interactingObject' => get_object_id( \get_post( $post_id ) ),
			'interactionTarget' => $quoted_id,
		);
		$this->responses[ $id ] = $stamp;
		$this->assertSame( $stamp, Proxy::get( $id ) );

		$this->responses[ $id ] = 200 === $status ? $stamp : $status;
		Delete::handle_delete( $this->build_stamp_delete( $actor, $id ), self::$user_id );

		$this->responses[ $id ] = $stamp;
		$before                 = $this->requests;
		Proxy::get( $id );
		$this->unstub_remote_requests();

		$this->assertSame( $before + (int) $purged, $this->requests );
		$this->assertSame( $purged ? '' : $id, \get_post_meta( $post_id, '_activitypub_quote_authorization', true ) );
	}

	/**
	 * A revoked stamp is reported through the handler's own action, with the stamp in the activity.
	 *
	 * @covers ::revoke_quote_authorization
	 */
	public function test_stamp_delete_fires_the_revoked_and_handled_actions() {
		$post_id = $this->create_quote_post();
		\update_post_meta( $post_id, '_activitypub_quote_authorization', 'https://remote.example/stamps/1' );

		$handled = array();
		$track   = function ( $activity, $user_ids, $success, $context ) use ( &$handled ): void {
			$handled[] = array( $success, $context instanceof \WP_Post ? $context->ID : null, object_to_uri( $activity['object'] ?? '' ) );
		};
		\add_action( 'activitypub_handled_delete', $track, 10, 4 );

		$gone = $this->mock_stamp_response( 404 );
		Delete::handle_delete( $this->build_stamp_delete(), self::$user_id );
		\remove_filter( 'pre_http_request', $gone );

		\remove_action( 'activitypub_handled_delete', $track, 10 );

		$this->assertSame( array( array( true, $post_id, 'https://remote.example/stamps/1' ) ), $handled );
	}

	/**
	 * A Delete for a stamp from the wrong actor changes nothing.
	 *
	 * @covers ::revoke_quote_authorization
	 */
	public function test_stamp_delete_from_wrong_actor_ignored() {
		$post_id = $this->create_quote_post();
		\update_post_meta( $post_id, '_activitypub_quote_authorization', 'https://remote.example/stamps/1' );
		$before = $this->count_updates( $post_id );

		$gone = $this->mock_stamp_response( 404 );
		Delete::handle_delete( $this->build_stamp_delete( 'https://remote.example/users/mallory' ), self::$user_id );
		\remove_filter( 'pre_http_request', $gone );

		$this->assertSame( 'https://remote.example/stamps/1', \get_post_meta( $post_id, '_activitypub_quote_authorization', true ) );
		$this->assertSame( $before, $this->count_updates( $post_id ) );
	}

	/**
	 * A Delete signed by the quoted author revokes the stamp while it still resolves.
	 *
	 * @covers ::revoke_quote_authorization
	 */
	public function test_signed_stamp_delete_revokes_while_stamp_still_resolves() {
		$post_id = $this->create_quote_post();
		\update_post_meta( $post_id, '_activitypub_quote_authorization', 'https://remote.example/stamps/1' );
		$before = $this->count_updates( $post_id );

		$filter = $this->mock_stamp( $post_id );
		$alive  = $this->mock_stamp_response( 200, \wp_json_encode( array( 'type' => 'QuoteAuthorization' ) ) );
		$this->store_signing_actor( 'https://remote.example/users/alice' );

		$delete = $this->build_stamp_delete();
		$this->sign_delete( $delete, 'https://remote.example/users/alice' );
		Delete::handle_delete( $delete, self::$user_id );

		\remove_filter( 'pre_http_request', $alive );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );

		$this->assertSame( '', \get_post_meta( $post_id, '_activitypub_quote_authorization', true ) );
		$this->assertSame( $before + 1, $this->count_updates( $post_id ) );
	}

	/**
	 * An unsigned Delete is not trusted while the stamp still resolves.
	 *
	 * @covers ::revoke_quote_authorization
	 */
	public function test_stamp_delete_ignored_while_stamp_still_resolves() {
		$post_id = $this->create_quote_post();
		\update_post_meta( $post_id, '_activitypub_quote_authorization', 'https://remote.example/stamps/1' );
		$before = $this->count_updates( $post_id );

		$stamp  = array(
			'id'                => 'https://remote.example/stamps/1',
			'type'              => 'QuoteAuthorization',
			'attributedTo'      => 'https://remote.example/users/alice',
			'interactingObject' => get_object_id( \get_post( $post_id ) ),
			'interactionTarget' => 'https://remote.example/notes/1',
		);
		$filter = $this->mock_stamp( $post_id );
		$alive  = $this->mock_stamp_response( 200, \wp_json_encode( $stamp ) );
		Delete::handle_delete( $this->build_stamp_delete(), self::$user_id );
		\remove_filter( 'pre_http_request', $alive );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );

		$this->assertSame( 'https://remote.example/stamps/1', \get_post_meta( $post_id, '_activitypub_quote_authorization', true ) );
		$this->assertSame( $before, $this->count_updates( $post_id ) );
	}

	/**
	 * A Delete whose actor lives on another host than the stamp changes nothing.
	 *
	 * @covers ::revoke_quote_authorization
	 */
	public function test_stamp_delete_cross_host_actor_ignored() {
		$post_id = $this->create_quote_post();
		\update_post_meta( $post_id, '_activitypub_quote_authorization', 'https://remote.example/stamps/1' );
		$before = $this->count_updates( $post_id );

		$gone = $this->mock_stamp_response( 404 );
		Delete::handle_delete( $this->build_stamp_delete( 'https://other.example/users/alice' ), self::$user_id );
		\remove_filter( 'pre_http_request', $gone );

		$this->assertSame( 'https://remote.example/stamps/1', \get_post_meta( $post_id, '_activitypub_quote_authorization', true ) );
		$this->assertSame( $before, $this->count_updates( $post_id ) );
	}

	/**
	 * Stamps whose ID only differs in case or accents from the deleted one.
	 *
	 * @return array<string, string[]> Test cases: stored stamp ID.
	 */
	public function lookalike_stamp_provider() {
		return array(
			'case in host'   => array( 'https://REMOTE.example/stamps/1' ),
			'case in path'   => array( 'https://remote.example/STAMPS/1' ),
			'accent in path' => array( 'https://remote.example/stämps/1' ),
		);
	}

	/**
	 * A Delete for a stamp leaves stamps with another ID alone.
	 *
	 * @covers ::revoke_quote_authorization
	 * @dataProvider lookalike_stamp_provider
	 *
	 * @param string $stored The stamp ID of the other post.
	 */
	public function test_stamp_delete_matches_exact_id( $stored ) {
		$other_id = $this->create_quote_post();
		\update_post_meta( $other_id, '_activitypub_quote_authorization', $stored );

		$gone = $this->mock_stamp_response( 404 );
		Delete::handle_delete( $this->build_stamp_delete(), self::$user_id );

		$this->assertSame( $stored, \get_post_meta( $other_id, '_activitypub_quote_authorization', true ) );

		// The post with the exact stamp is the one cleared.
		$post_id = $this->create_quote_post();
		\update_post_meta( $post_id, '_activitypub_quote_authorization', 'https://remote.example/stamps/1' );

		Delete::handle_delete( $this->build_stamp_delete(), self::$user_id );
		\remove_filter( 'pre_http_request', $gone );

		$this->assertEmpty( \get_post_meta( $post_id, '_activitypub_quote_authorization', true ) );
		$this->assertSame( $stored, \get_post_meta( $other_id, '_activitypub_quote_authorization', true ) );
	}
}
