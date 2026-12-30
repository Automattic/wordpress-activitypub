<?php
/**
 * Test file for Activitypub Rest Inbox.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Rest;

use Activitypub\Activity\Activity;
use Activitypub\Collection\Actors;
use Activitypub\Collection\Followers;
use Activitypub\Collection\Inbox as Inbox_Collection;
use Activitypub\Collection\Remote_Posts;
use Activitypub\Moderation;

use function Activitypub\snake_to_camel_case;

/**
 * Test class for Activitypub Rest Inbox.
 *
 * @group rest
 * @coversDefaultClass \Activitypub\Rest\Inbox_Controller
 */
class Test_Inbox_Controller extends \Activitypub\Tests\Test_REST_Controller_Testcase {
	/**
	 * User ID.
	 *
	 * @var int
	 */
	protected static $user_id;

	/**
	 * Inbox Controller instance for testing.
	 *
	 * @var \Activitypub\Rest\Inbox_Controller
	 */
	private $inbox_controller;

	/**
	 * Create fake data before tests run.
	 */
	public static function set_up_before_class() {
		self::$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
	}

	/**
	 * Set up the test.
	 */
	public function set_up() {
		parent::set_up();

		$this->inbox_controller = new \Activitypub\Rest\Inbox_Controller();
	}

	/**
	 * Serve the profile of remote actors without a request.
	 *
	 * @param string ...$urls The actor URLs.
	 *
	 * @return callable The filter, to remove it again.
	 */
	private function serve_remote_actors( ...$urls ) {
		$profile = static function ( $response, $url ) use ( $urls ) {
			return \in_array( $url, $urls, true ) ? array(
				'id'                => $url,
				'type'              => 'Person',
				'preferredUsername' => 'sender',
				'inbox'             => $url . '/inbox',
			) : $response;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $profile, 10, 2 );

		return $profile;
	}

	/**
	 * Send an activity to the shared inbox.
	 *
	 * @param array $json The activity.
	 */
	private function post_to_shared_inbox( $json ) {
		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$this->assertSame( 202, \rest_do_request( $request )->get_status() );
	}

	/**
	 * Test follow request global inbox.
	 *
	 * @covers ::get_items
	 */
	public function test_get_items() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$json = array(
			'id'     => 'https://remote.example/@id',
			'type'   => 'Follow',
			'actor'  => 'https://remote.example/@test',
			'object' => 'https://local.example/@test',
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		// Dispatch the request.
		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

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
		$types = array( 'Create', 'Update', 'Delete', 'Undo', 'Follow', 'Like', 'Dislike', 'Announce', 'Accept', 'Reject', 'Move', 'QuoteRequest', 'FeatureRequest' );

		foreach ( $types as $type ) {
			$json = array(
				'id'     => 'https://remote.example/activities/1',
				'type'   => $type,
				'actor'  => $actor,
				'object' => array(
					'id'      => 'https://other.example/notes/1',
					'type'    => 'Note',
					'content' => 'Hello',
				),
			);

			$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
			$request->set_header( 'Content-Type', 'application/activity+json' );
			$request->set_body( \wp_json_encode( $json ) );

			$response = \rest_do_request( $request );

			// Some types check their object first, before the sender is checked.
			$this->assertSame( 400, $response->get_status(), $type );
			$this->assertContains( $response->get_data()['code'], array( 'activitypub_actor_without_id', 'rest_invalid_param' ), $type );
		}
	}

	/**
	 * Test create request global inbox.
	 *
	 * @covers ::create_item
	 */
	public function test_create_item() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		// Invalid request, because of an invalid object.
		$json = array(
			'id'     => 'https://remote.example/@id',
			'type'   => 'Create',
			'actor'  => 'https://remote.example/@test',
			'object' => 'https://local.example/@test',
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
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
		$request        = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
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
		$request                      = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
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
	 * A Public-only Delete on the shared inbox reaches the Delete handler even when no local
	 * recipient can be resolved from its addressing.
	 *
	 * This is the shape of a real Mastodon reply-delete: addressed only to Public, from an actor
	 * the site does not follow. Nothing in `to`/`cc`/followers names a local user, so the shared
	 * inbox's per-recipient loop never runs — the handler has to fire on the shared hook instead.
	 *
	 * @covers ::create_item
	 */
	public function test_shared_inbox_handles_public_only_delete() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		// Keep the Tombstone existence re-fetch off the network.
		$no_http = static function () {
			return new \WP_Error( 'no_http', 'blocked in test' );
		};
		\add_filter( 'pre_http_request', $no_http );

		$handled = new \MockAction();
		\add_action( 'activitypub_handled_delete', array( $handled, 'action' ) );

		$json = array(
			'id'     => 'https://remote.example/users/alice/statuses/9#delete',
			'type'   => 'Delete',
			'actor'  => 'https://remote.example/users/alice',
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => array(
				'id'   => 'https://remote.example/users/alice/statuses/9',
				'type' => 'Tombstone',
			),
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );

		\remove_action( 'activitypub_handled_delete', array( $handled, 'action' ) );
		\remove_filter( 'pre_http_request', $no_http );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( 1, $handled->get_call_count(), 'The Delete handler must run for a Public-only delete on the shared inbox.' );
	}

	/**
	 * The Delete handler runs exactly once when a local recipient resolves.
	 *
	 * With a resolvable recipient the shared inbox fires both the per-recipient hook and the
	 * shared hook, so without a guard the handler would run twice.
	 *
	 * @covers ::create_item
	 */
	public function test_shared_inbox_handles_delete_once_when_recipient_resolves() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		$no_http = static function () {
			return new \WP_Error( 'no_http', 'blocked in test' );
		};
		\add_filter( 'pre_http_request', $no_http );

		$user_id = self::factory()->user->create();
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );
		$actor_uri = Actors::get_by_id( $user_id )->get_id();

		$handled = new \MockAction();
		\add_action( 'activitypub_handled_delete', array( $handled, 'action' ) );

		$json = array(
			'id'     => 'https://remote.example/users/bob/statuses/7#delete',
			'type'   => 'Delete',
			'actor'  => 'https://remote.example/users/bob',
			'to'     => array( $actor_uri ),
			'object' => array(
				'id'   => 'https://remote.example/users/bob/statuses/7',
				'type' => 'Tombstone',
			),
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );

		\remove_action( 'activitypub_handled_delete', array( $handled, 'action' ) );
		\remove_filter( 'pre_http_request', $no_http );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( 1, $handled->get_call_count(), 'The Delete handler must run exactly once even when a recipient resolves.' );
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

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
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
	 * An owner's block stops every activity that targets their content, before any handler runs.
	 *
	 * The activity also goes to another local user who has not blocked the actor, so a handler
	 * would run for that recipient if only recipients decided.
	 *
	 * @dataProvider data_owner_blocked_activities
	 * @covers ::create_item
	 * @covers \Activitypub\Moderation::activity_is_blocked_by_content_owner
	 *
	 * @param string $type     The activity type.
	 * @param string $target   Where the activity points: `post`, `comment`, `remote comment`, `remote post` or `comment on remote post`.
	 * @param string $property How it points there: `object`, `inReplyTo` or `quote`.
	 * @param bool   $blocked  Whether the owner's block stops it.
	 * @param bool   $as_object Whether an object names the target, by its id, with a url elsewhere.
	 */
	public function test_owner_block_stops_activity( $type, $target, $property, $blocked = true, $as_object = false ) {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$actor     = 'https://remote.example/@test';
		$owner     = self::factory()->user->create( array( 'role' => 'author' ) );
		$other     = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id   = self::factory()->post->create( array( 'post_author' => 'comment' === $target ? $other : $owner ) );
		$target_id = \get_permalink( $post_id );
		if ( \in_array( $target, array( 'remote post', 'comment on remote post' ), true ) ) {
			// A cached remote object, here with an author, which does not make it that user's content.
			$target_id = 'https://elsewhere.example/post/1';
			$post_id   = self::factory()->post->create(
				array(
					'post_type'   => Remote_Posts::POST_TYPE,
					'post_author' => $owner,
					'guid'        => $target_id,
				)
			);
		}
		if ( 'comment on remote post' === $target ) {
			$target = 'comment';
		}
		if ( 'comment' === $target ) {
			$comment_id = self::factory()->comment->create(
				array(
					'comment_post_ID' => $post_id,
					'user_id'         => $owner,
				)
			);
			$target_id  = \add_query_arg( 'c', $comment_id, \home_url( '/' ) );
		}
		if ( 'remote comment' === $target ) {
			// A reply received earlier, so it has no local author and the post's author decides.
			$target_id = 'https://elsewhere.example/reply/1';
			self::factory()->comment->create(
				array(
					'comment_post_ID' => $post_id,
					'comment_meta'    => array(
						'source_id' => $target_id,
						'protocol'  => 'activitypub',
					),
				)
			);
		}

		if ( $as_object ) {
			// The block check has to find the target the way the handlers do: by its id, not its url.
			$target_id = array(
				'id'   => $target_id,
				'type' => 'Image',
				'url'  => 'https://elsewhere.example/file.jpg',
			);
		}

		$object = array(
			'id'        => 'https://remote.example/post/' . $type,
			'type'      => 'Note',
			'content'   => 'Hello',
			'published' => '2020-01-01T00:00:00Z',
		);
		if ( 'object' !== $property ) {
			$object[ $property ] = $target_id;
		}

		$json = array(
			'id'     => 'https://remote.example/activity/' . $type,
			'type'   => $type,
			'actor'  => $actor,
			'object' => 'object' === $property ? $target_id : $object,
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public', Actors::get_by_id( $other )->get_id() ),
		);
		if ( 'QuoteRequest' === $type ) {
			$json['instrument'] = $object;
		}

		// Blocking an actor stores its profile, so serve one without a request.
		$profile = static function ( $response, $url ) use ( $actor ) {
			return $actor === $url ? array(
				'id'                => $actor,
				'type'              => 'Person',
				'preferredUsername' => 'sender',
				'inbox'             => $actor . '/inbox',
			) : $response;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $profile, 10, 2 );

		$fired  = array();
		$record = static function ( $hook ) use ( &$fired ) {
			if ( \preg_match( '/^activitypub_(handled_)?inbox(_|$)/', $hook ) && 'activitypub_inbox_create_item' !== $hook ) {
				$fired[] = $hook;
			}
		};

		$send = function () use ( $json, $record, &$fired ) {
			$fired   = array();
			$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
			$request->set_header( 'Content-Type', 'application/activity+json' );
			$request->set_body( \wp_json_encode( $json ) );

			\add_action( 'all', $record );
			$this->assertSame( 202, \rest_do_request( $request )->get_status() );
			\remove_action( 'all', $record );

			return $fired;
		};

		// Without the block the activity reaches the handlers, so the test below is not passing by accident.
		$this->assertNotEmpty( $send(), 'The activity should reach the handlers without a block.' );

		$this->assertTrue( Moderation::add_user_block( $owner, Moderation::TYPE_ACTOR, $actor ) );
		if ( $blocked ) {
			$this->assertSame( array(), $send(), 'No handler may see an activity the content owner blocked.' );
		} else {
			$this->assertNotEmpty( $send(), 'A cached remote object has no owner whose block stops the activity.' );
		}

		\remove_filter( 'activitypub_pre_http_get_remote_object', $profile, 10 );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * How an activity that names no recipient finds one, for every hook that runs once per recipient.
	 *
	 * A handler on such a hook never runs when the shared inbox finds no recipient, and some servers
	 * (Pixelfed, for a Like, a Follow and the Undo of each) send to the shared inbox without `to`
	 * or `cc`.
	 *
	 * - `owner`:  the owner of the post or comment of this site that the activity targets. Only for
	 *             a reaction: nothing is sent back for one.
	 * - `named`:  nobody. The type is answered and asks the owner of a post, and the owner lookup
	 *             is not used for a type that is answered, so it has to name who it asks.
	 * - `actor`:  the actor of this site in `object`.
	 * - `undone`: whoever received what it takes back, read from the stored activity, whether the
	 *             Undo carries it or names its id. A Follow that is no longer stored: the actor it
	 *             followed.
	 * - `follow`: the actor of the Follow that the activity answers.
	 * - `once`:   the type is also handled once per activity, on a hook that needs no recipient.
	 *
	 * @var string[]
	 */
	const RECIPIENT_WITHOUT_ADDRESSING = array(
		'like'            => 'owner',
		'dislike'         => 'owner',
		'announce'        => 'owner',
		'undo'            => 'undone',
		'quote_request'   => 'named',
		'follow'          => 'actor',
		'feature_request' => 'actor',
		'accept'          => 'follow',
		'reject'          => 'follow',
		'create'          => 'once',
		'delete'          => 'once',
		'move'            => 'once',
	);

	/**
	 * Every hook that runs once per recipient is decided for activities that name no recipient.
	 *
	 * A handler added on a new `activitypub_inbox_{type}` hook fails here until it is added to
	 * RECIPIENT_WITHOUT_ADDRESSING, and an `owner` there is sent through the shared inbox below.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_every_recipient_hook_is_decided_for_activities_without_addressing() {
		global $wp_filter;

		$hooks = \preg_grep( '/^activitypub_inbox_(?!shared(_|$)|purge$|create_item$)/', \array_keys( $wp_filter ) );
		$types = \preg_replace( '/^activitypub_inbox_/', '', $hooks );

		$this->assertContains( 'like', $types, 'The handlers should be registered.' );
		$this->assertSame(
			array(),
			\array_values( \array_diff( $types, \array_keys( self::RECIPIENT_WITHOUT_ADDRESSING ) ) ),
			'Decide how these activity types find a recipient when the sender names none.'
		);
	}

	/**
	 * Activity types whose recipient is the owner of the content they target, for an author and for the blog.
	 *
	 * The Undo of a reaction is sent here too, in both forms; the Undo of a Follow has its own test below.
	 *
	 * @return array[] Hook suffix of the type, whether the blog is the only actor, whether an Undo only names the id.
	 */
	public function data_activities_without_addressing() {
		$data = array();
		foreach ( \array_merge( \array_keys( self::RECIPIENT_WITHOUT_ADDRESSING, 'owner', true ), array( 'undo' ) ) as $hook ) {
			$data[ $hook . ' on an author\'s post' ]           = array( $hook, false );
			$data[ $hook . ' on a post the blog answers for' ] = array( $hook, true );
		}
		$data['undo that names the Like by its id'] = array( 'undo', false, true );

		return $data;
	}

	/**
	 * An activity that names no recipient reaches the owner of the content it targets.
	 *
	 * Sent the way Pixelfed sends a Like: to the shared inbox, with nothing but `id`, `type`,
	 * `actor` and `object`, from an account no user of this site follows. This worked before and
	 * was lost again, because the tests handed the recipient to the handler instead of sending the
	 * activity.
	 *
	 * @dataProvider data_activities_without_addressing
	 * @covers ::create_item
	 * @covers ::get_local_recipients
	 * @covers \Activitypub\Moderation::get_content_owners
	 *
	 * @param string $hook    The hook suffix of the activity type.
	 * @param bool   $blog    Whether the blog is the only actor, so it answers for the author.
	 * @param bool   $id_only Whether an Undo names what it takes back by its id instead of carrying it.
	 */
	public function test_activity_without_addressing_reaches_the_content_owner( $hook, $blog, $id_only = false ) {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_actor_mode', $blog ? ACTIVITYPUB_BLOG_MODE : ACTIVITYPUB_ACTOR_MODE );

		$actor   = 'https://pixelfed.example/users/sender';
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id = self::factory()->post->create( array( 'post_author' => $author ) );
		$profile = $this->serve_remote_actors( $actor );

		$recipients = array();
		$record     = static function ( $data, $user_id ) use ( &$recipients ) {
			$recipients[] = $user_id;
		};
		\add_action( 'activitypub_inbox_' . $hook, $record, 10, 2 );

		$likes = static function () use ( $post_id ) {
			return \get_comments(
				array(
					'post_id' => $post_id,
					'type'    => 'like',
					'count'   => true,
				)
			);
		};

		$json = array(
			'id'     => $actor . '#' . $hook . '/1',
			'type'   => \ucfirst( snake_to_camel_case( $hook ) ),
			'actor'  => $actor,
			'object' => \get_permalink( $post_id ),
		);
		if ( 'undo' === $hook ) {
			// What an Undo takes back has to be here first.
			$like = array(
				'id'   => $actor . '#likes/1',
				'type' => 'Like',
			) + $json;
			$this->post_to_shared_inbox( $like );
			$this->assertSame( 1, $likes(), 'The Like should be stored before it is taken back.' );
			$json['object'] = $id_only ? $like['id'] : $like;
		}

		$this->post_to_shared_inbox( $json );

		$this->assertSame( array( $blog ? Actors::BLOG_USER_ID : $author ), $recipients, 'The owner of the post is the recipient.' );
		if ( 'like' === $hook ) {
			$this->assertSame( 1, $likes(), 'The Like should show on the post.' );
		}
		if ( 'undo' === $hook ) {
			$this->assertSame( 0, $likes(), 'The Like should be gone from the post.' );
		}

		\remove_action( 'activitypub_inbox_' . $hook, $record, 10 );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $profile, 10 );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * The actor mode when the Like arrives, and when its Undo arrives.
	 *
	 * @return array[] The two modes.
	 */
	public function data_actor_mode_changes() {
		return array(
			'from authors to the blog' => array( ACTIVITYPUB_ACTOR_MODE, ACTIVITYPUB_BLOG_MODE ),
			'from the blog to authors' => array( ACTIVITYPUB_BLOG_MODE, ACTIVITYPUB_ACTOR_MODE ),
		);
	}

	/**
	 * An Undo that names no recipient takes a Like back, also when whoever received it has no actor anymore.
	 *
	 * @dataProvider data_actor_mode_changes
	 * @covers ::create_item
	 * @covers ::get_local_recipients
	 *
	 * @param string $before The actor mode when the Like arrives.
	 * @param string $after  The actor mode when the Undo arrives.
	 */
	public function test_undo_without_addressing_works_after_the_actor_mode_changed( $before, $after ) {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_actor_mode', $before );

		$actor   = 'https://pixelfed.example/users/sender';
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id = self::factory()->post->create( array( 'post_author' => $author ) );
		$profile = $this->serve_remote_actors( $actor );
		$query   = array(
			'post_id' => $post_id,
			'type'    => 'like',
			'count'   => true,
		);

		$like = array(
			'id'     => $actor . '#likes/1',
			'type'   => 'Like',
			'actor'  => $actor,
			'object' => \get_permalink( $post_id ),
		);
		$this->post_to_shared_inbox( $like );
		$this->assertSame( 1, \get_comments( $query ), 'The Like should be stored.' );

		\update_option( 'activitypub_actor_mode', $after );
		$this->post_to_shared_inbox(
			array(
				'id'     => $actor . '#likes/1/undo',
				'type'   => 'Undo',
				'actor'  => $actor,
				'object' => $like,
			)
		);
		$this->assertSame( 0, \get_comments( $query ), 'The Like should be gone from the post.' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $profile, 10 );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * A public boost that does not name the author is stored, one without addressing is not public and is not.
	 *
	 * @covers ::create_item
	 * @covers ::get_local_recipients
	 */
	public function test_public_boost_that_does_not_name_the_author_is_stored() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$actor   = 'https://pixelfed.example/users/sender';
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id = self::factory()->post->create( array( 'post_author' => $author ) );
		$profile = $this->serve_remote_actors( $actor );
		$query   = array(
			'post_id' => $post_id,
			'type'    => 'repost',
			'count'   => true,
		);

		$boost = array(
			'id'     => $actor . '#boosts/1',
			'type'   => 'Announce',
			'actor'  => $actor,
			'object' => \get_permalink( $post_id ),
		);
		$this->post_to_shared_inbox( $boost );
		$this->assertSame( 0, \get_comments( $query ), 'A boost without addressing is not public.' );

		$boost['id'] = $actor . '#boosts/2';
		$boost['to'] = array( 'https://www.w3.org/ns/activitystreams#Public' );
		$this->post_to_shared_inbox( $boost );
		$this->assertSame( 1, \get_comments( $query ), 'A public boost should show on the post.' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $profile, 10 );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * An Undo only takes back what its sender sent, also when it finds its recipient through the stored activity.
	 *
	 * @covers ::create_item
	 * @covers ::get_local_recipients
	 */
	public function test_undo_without_addressing_from_another_actor_takes_nothing_back() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$actor   = 'https://pixelfed.example/users/sender';
		$other   = 'https://elsewhere.example/users/other';
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id = self::factory()->post->create( array( 'post_author' => $author ) );
		$profile = $this->serve_remote_actors( $actor, $other );

		$send = function ( $json ) use ( $post_id ) {
			$this->post_to_shared_inbox( $json );

			return \get_comments(
				array(
					'post_id' => $post_id,
					'type'    => 'like',
					'count'   => true,
				)
			);
		};

		$like = array(
			'id'     => $actor . '#likes/1',
			'type'   => 'Like',
			'actor'  => $actor,
			'object' => \get_permalink( $post_id ),
		);
		$this->assertSame( 1, $send( $like ), 'The Like should be stored.' );

		$undo = array(
			'id'     => $other . '#undo/1',
			'type'   => 'Undo',
			'actor'  => $other,
			'object' => $like['id'],
		);
		$this->assertSame( 1, $send( $undo ), 'Another actor cannot take the Like back.' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $profile, 10 );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * The forms an unfollow that names no recipient arrives in.
	 *
	 * @return array[] Whether the Undo only names the id of the Follow, whether the Follow is still stored.
	 */
	public function data_unfollows_without_addressing() {
		return array(
			'carries the Follow, as Pixelfed sends it'  => array( false, true ),
			'names the Follow by its id'                => array( true, true ),
			'carries a Follow that is no longer stored' => array( false, false ),
		);
	}

	/**
	 * An unfollow that names no recipient reaches the actor that was followed.
	 *
	 * The Follow and its Undo go to the shared inbox without `to` and `cc`. The Undo finds its
	 * recipient through the stored Follow, or, when the inbox no longer has it, in the Follow it
	 * carries, where the actor of this site is one level deeper.
	 *
	 * @dataProvider data_unfollows_without_addressing
	 * @covers ::create_item
	 * @covers ::get_local_recipients
	 *
	 * @param bool $id_only Whether the Undo names the Follow by its id instead of carrying it.
	 * @param bool $stored  Whether the Follow is still in the inbox when the Undo arrives.
	 */
	public function test_unfollow_without_addressing_removes_the_follower( $id_only, $stored ) {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$actor   = 'https://pixelfed.example/users/sender';
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$profile = $this->serve_remote_actors( $actor );

		$follow = array(
			'id'     => $actor . '#follows/1',
			'type'   => 'Follow',
			'actor'  => $actor,
			'object' => Actors::get_by_id( $user_id )->get_id(),
		);

		$this->post_to_shared_inbox( $follow );
		$this->assertNotWPError( Followers::get_by_uri( $user_id, $actor ), 'The Follow should add the follower.' );

		if ( ! $stored ) {
			\wp_delete_post( Inbox_Collection::get_by_guid( $follow['id'] )->ID, true );
		}

		$this->post_to_shared_inbox(
			array(
				'id'     => $actor . '#follow/1/undo',
				'type'   => 'Undo',
				'actor'  => $actor,
				'object' => $id_only ? $follow['id'] : $follow,
			)
		);
		$this->assertWPError( Followers::get_by_uri( $user_id, $actor ), 'The Undo should remove the follower.' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $profile, 10 );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * The owner of the targeted content is only the recipient when nothing else names one.
	 *
	 * @covers ::get_local_recipients
	 * @covers \Activitypub\Moderation::get_content_owners
	 */
	public function test_content_owner_is_the_last_resort_for_recipients() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$actor   = 'https://pixelfed.example/users/sender';
		$owner   = self::factory()->user->create( array( 'role' => 'author' ) );
		$other   = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id = self::factory()->post->create( array( 'post_author' => $owner ) );
		$cached  = 'https://elsewhere.example/post/1';
		self::factory()->post->create(
			array(
				'post_type'   => Remote_Posts::POST_TYPE,
				'post_author' => $owner,
				'guid'        => $cached,
			)
		);

		$method = new \ReflectionMethod( $this->inbox_controller, 'get_local_recipients' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$recipients = $method->getClosure( $this->inbox_controller );
		$like       = array(
			'id'     => $actor . '#likes/1',
			'type'   => 'Like',
			'actor'  => $actor,
			'object' => \get_permalink( $post_id ),
		);

		$this->assertSame( array( $owner ), $recipients( $like ), 'Without addressing the owner of the post is the recipient.' );
		$this->assertSame(
			array( $owner ),
			$recipients(
				array(
					'object' => array(
						'id'   => \get_permalink( $post_id ),
						'type' => 'Note',
					),
				) + $like
			),
			'A post that is named as an object is found by its id.'
		);
		$this->assertSame(
			array(),
			$recipients(
				array(
					'id'     => $actor . '#likes/1/undo',
					'type'   => 'Undo',
					'object' => $like,
				) + $like
			),
			'An Undo of a reaction that was never stored has nothing to take back, so it reaches nobody.'
		);
		$this->assertSame(
			array( $other ),
			$recipients( $like + array( 'to' => array( Actors::get_by_id( $other )->get_id() ) ) ),
			'An activity that names a recipient stays with that recipient.'
		);
		$this->assertSame(
			array(),
			$recipients( array( 'type' => 'QuoteRequest' ) + $like ),
			'A request that names nobody reaches nobody, so nothing answers it.'
		);
		$this->assertSame(
			array(),
			$recipients( array( 'type' => 'Quote' ) + $like ),
			'A type registered as a comment type is not a reaction for that reason alone.'
		);

		$add_type = static function ( $types ) {
			return \array_merge( $types, array( 'EmojiReact' ) );
		};
		\add_filter( 'activitypub_reaction_activity_types', $add_type );
		$this->assertSame(
			array( $owner ),
			$recipients( array( 'type' => 'EmojiReact' ) + $like ),
			'A reaction type that was added on purpose reaches the owner.'
		);
		\remove_filter( 'activitypub_reaction_activity_types', $add_type );
		$this->assertSame(
			array(),
			$recipients( array( 'object' => $cached ) + $like ),
			'A cached remote object has no owner, whoever its author is.'
		);
		$this->assertSame(
			array(),
			$recipients(
				array(
					'id'     => $actor . '/create/1',
					'type'   => 'Create',
					'actor'  => $actor,
					'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
					'object' => array(
						'id'      => 'https://pixelfed.example/p/sender/1',
						'type'    => 'Note',
						'content' => 'Hello',
					),
				)
			),
			'A public post of an account nobody follows reaches nobody.'
		);

		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * The owner's block also stops an activity that reaches the owner only as the content owner.
	 *
	 * @covers ::create_item
	 * @covers \Activitypub\Moderation::activity_is_blocked_by_content_owner
	 */
	public function test_owner_block_stops_activity_without_addressing() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$actor   = 'https://pixelfed.example/users/sender';
		$owner   = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id = self::factory()->post->create( array( 'post_author' => $owner ) );
		$profile = $this->serve_remote_actors( $actor );

		$handled = new \MockAction();
		\add_action( 'activitypub_inbox_like', array( $handled, 'action' ) );

		$send = function ( $id ) use ( $actor, $post_id ) {
			$this->post_to_shared_inbox(
				array(
					'id'     => $actor . '#likes/' . $id,
					'type'   => 'Like',
					'actor'  => $actor,
					'object' => \get_permalink( $post_id ),
				)
			);

			return \get_comments(
				array(
					'post_id' => $post_id,
					'count'   => true,
				)
			);
		};

		// Without the block the Like arrives, so the test below is not passing by accident.
		$this->assertSame( 1, $send( 1 ), 'The Like should be stored without a block.' );
		$this->assertSame( 1, $handled->get_call_count() );

		$this->assertTrue( Moderation::add_user_block( $owner, Moderation::TYPE_ACTOR, $actor ) );

		$this->assertSame( 1, $send( 2 ), 'Nothing more is stored on the post.' );
		$this->assertSame( 1, $handled->get_call_count(), 'No handler may see a Like the owner of the post blocked.' );

		\remove_action( 'activitypub_inbox_like', array( $handled, 'action' ) );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $profile, 10 );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * No block stops a sender from taking back what it sent.
	 *
	 * @dataProvider data_retractions
	 * @covers ::create_item
	 * @covers \Activitypub\Moderation::activity_is_blocked
	 *
	 * @param string $type The retracting activity type.
	 */
	public function test_blocks_do_not_stop_retractions( $type ) {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$actor     = 'https://remote.example/@test';
		$recipient = self::factory()->user->create( array( 'role' => 'author' ) );
		$profile   = static function ( $response, $url ) use ( $actor ) {
			return $actor === $url ? array(
				'id'                => $actor,
				'type'              => 'Person',
				'preferredUsername' => 'sender',
				'inbox'             => $actor . '/inbox',
			) : $response;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $profile, 10, 2 );

		// Blocked site-wide and by the only recipient.
		$this->assertTrue( Moderation::add_site_block( Moderation::TYPE_ACTOR, $actor ) );
		$this->assertTrue( Moderation::add_user_block( $recipient, Moderation::TYPE_ACTOR, $actor ) );

		$fired  = array();
		$record = static function ( $hook ) use ( &$fired ) {
			if ( \preg_match( '/^activitypub_(handled_)?inbox_(shared_)?(delete|undo|reject)$/', $hook ) ) {
				$fired[] = $hook;
			}
		};

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body(
			\wp_json_encode(
				array(
					'id'     => 'https://remote.example/activity/' . $type,
					'type'   => $type,
					'actor'  => $actor,
					// A Reject answers our Follow, so it carries that Follow.
					'object' => 'Reject' === $type ? array(
						'id'     => \home_url( '/?follow=1' ),
						'type'   => 'Follow',
						'actor'  => Actors::get_by_id( $recipient )->get_id(),
						'object' => $actor,
					) : 'https://remote.example/post/1',
					'to'     => array( 'https://www.w3.org/ns/activitystreams#Public', Actors::get_by_id( $recipient )->get_id() ),
				)
			)
		);

		\add_action( 'all', $record );
		$this->assertSame( 202, \rest_do_request( $request )->get_status() );
		\remove_action( 'all', $record );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $profile, 10 );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\delete_option( 'activitypub_actor_mode' );

		$this->assertNotEmpty( $fired, 'A block must not keep a retraction from its handler.' );
	}

	/**
	 * Activity types that change or remove a comment they find by its ID.
	 *
	 * @return array[] Activity type.
	 */
	public function data_comment_changing_activities() {
		return array(
			'Create' => array( 'Create' ),
			'Update' => array( 'Update' ),
			'Delete' => array( 'Delete' ),
			'Undo'   => array( 'Undo' ),
		);
	}

	/**
	 * An activity only changes or removes a comment that was received over ActivityPub.
	 *
	 * A comment of this site can carry the ID it had on another server, for example after an
	 * import. A new activity type that finds comments by their ID belongs in the data provider.
	 *
	 * @dataProvider data_comment_changing_activities
	 * @covers ::create_item
	 * @covers \Activitypub\Collection\Interactions::update_comment
	 * @covers \Activitypub\Collection\Inbox::undo
	 *
	 * @param string $type The activity type.
	 */
	public function test_activities_only_change_received_comments( $type ) {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$actor   = 'https://remote.example/@test';
		$post_id = self::factory()->post->create( array( 'post_author' => self::$user_id ) );

		$profile = static function ( $response, $url ) use ( $actor ) {
			return $actor === $url ? array(
				'id'                => $actor,
				'type'              => 'Person',
				'preferredUsername' => 'sender',
				'inbox'             => $actor . '/inbox',
			) : $response;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $profile, 10, 2 );

		// The other server reports the object as gone, which is what confirms a Delete.
		$gone = static function () {
			return array(
				'response' => array( 'code' => 410 ),
				'body'     => '',
			);
		};
		\add_filter( 'pre_http_request', $gone );

		// The received comment shows that the activity reaches the comment, so the other case is not passing by accident.
		foreach ( array( true, false ) as $received ) {
			$source_id  = \sprintf( 'https://remote.example/notes/%s-%d', \strtolower( $type ), $received );
			$comment_id = self::factory()->comment->create(
				array(
					'comment_post_ID' => $post_id,
					'comment_content' => 'Original',
					'comment_meta'    => \array_filter(
						array(
							'source_id' => $source_id,
							'protocol'  => $received ? 'activitypub' : '',
						)
					),
				)
			);

			$object = array(
				'id'           => $source_id,
				'type'         => 'Note',
				'attributedTo' => $actor,
				'content'      => 'Edited',
				'inReplyTo'    => \get_permalink( $post_id ),
				'published'    => '2020-01-01T00:00:00Z',
			);

			if ( 'Delete' === $type ) {
				$object = array(
					'id'   => $source_id,
					'type' => 'Tombstone',
				);
			}

			if ( 'Undo' === $type ) {
				// Here the comment stands for the one a Like is stored as, under the ID of the Like.
				$like = new Activity();
				$like->set_id( $source_id );
				$like->set_type( 'Like' );
				$like->set_actor( $actor );
				$like->set_object( \get_permalink( $post_id ) );
				$this->assertIsInt( Inbox_Collection::add( $like, self::$user_id ) );

				$object = array(
					'id'     => $source_id,
					'type'   => 'Like',
					'actor'  => $actor,
					'object' => \get_permalink( $post_id ),
				);
			}

			$json = array(
				'id'     => $source_id . '#' . $type,
				'type'   => $type,
				'actor'  => $actor,
				'object' => $object,
				'to'     => array( 'https://www.w3.org/ns/activitystreams#Public', Actors::get_by_id( self::$user_id )->get_id() ),
			);

			$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
			$request->set_header( 'Content-Type', 'application/activity+json' );
			$request->set_body( \wp_json_encode( $json ) );
			$this->assertSame( 202, \rest_do_request( $request )->get_status() );

			$comment = \get_comment( $comment_id );
			$changed = ! $comment || 'Original' !== $comment->comment_content;

			if ( $received ) {
				$this->assertTrue( $changed, 'The activity should change a comment that was received.' );
			} else {
				$this->assertFalse( $changed, 'No activity may change a comment that was not received.' );
			}
		}

		\remove_filter( 'pre_http_request', $gone );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $profile, 10 );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
	}

	/**
	 * Retracting activity types.
	 *
	 * @return array[] Activity type.
	 */
	public function data_retractions() {
		return array(
			'Delete' => array( 'Delete' ),
			'Undo'   => array( 'Undo' ),
			'Reject' => array( 'Reject' ),
		);
	}

	/**
	 * Activities that target a local post or comment.
	 *
	 * @return array[] Activity type, target and the property that points there.
	 */
	public function data_owner_blocked_activities() {
		return array(
			'reply to a post'                     => array( 'Create', 'post', 'inReplyTo' ),
			'edited reply'                        => array( 'Update', 'post', 'inReplyTo' ),
			'quote of a post'                     => array( 'Create', 'post', 'quote' ),
			'like of a post'                      => array( 'Like', 'post', 'object' ),
			'dislike of a post'                   => array( 'Dislike', 'post', 'object' ),
			'repost of a post'                    => array( 'Announce', 'post', 'object' ),
			'quote request'                       => array( 'QuoteRequest', 'post', 'object' ),
			'reply to a comment'                  => array( 'Create', 'comment', 'inReplyTo' ),
			'like of a comment'                   => array( 'Like', 'comment', 'object' ),
			'dislike of a comment'                => array( 'Dislike', 'comment', 'object' ),
			'reply to a remote comment'           => array( 'Create', 'remote comment', 'inReplyTo' ),
			'reply to a remote post'              => array( 'Create', 'remote post', 'inReplyTo', false ),
			'reply to a comment on a remote post' => array( 'Create', 'comment on remote post', 'inReplyTo' ),
			'deleting its own reply'              => array( 'Delete', 'remote comment', 'object', false ),
			'undoing its own reaction'            => array( 'Undo', 'remote comment', 'object', false ),
			'like named by an object'             => array( 'Like', 'post', 'object', true, true ),
			'reply named by an object'            => array( 'Create', 'post', 'inReplyTo', true, true ),
			'quote named by an object'            => array( 'Create', 'post', 'quote', true, true ),
			'quote request named by an object'    => array( 'QuoteRequest', 'post', 'object', true, true ),
		);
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
	 * Test get_item_schema method.
	 *
	 * @doesNotPerformAssertions
	 */
	public function test_get_item_schema() {
		// Controller does not implement get_item_schema().
	}

	/**
	 * Test creating an inbox item with blog user context.
	 *
	 * @covers ::create_item
	 */
	public function test_create_item_with_blog_user() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_BLOG_MODE );

		$blog_actor = \Activitypub\Collection\Actors::get_by_id( \Activitypub\Collection\Actors::BLOG_USER_ID );

		// Set up mock action.
		$inbox_action = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox_action, 'action' ) );

		$json = array(
			'id'     => 'https://remote.example/@id',
			'type'   => 'Create',
			'actor'  => 'https://remote.example/@test',
			'object' => array(
				'id'        => 'https://remote.example/post/test',
				'type'      => 'Note',
				'content'   => 'Hello, World!',
				'to'        => array( $blog_actor->get_id() ),
				'published' => '2020-01-01T00:00:00Z',
			),
			'to'     => array( $blog_actor->get_id() ),
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		// Verify the action was triggered for the blog user.
		// With shared inbox support, activitypub_inbox fires for each recipient.
		$this->assertGreaterThanOrEqual( 1, $inbox_action->get_call_count() );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * Test creating an inbox item with multiple recipients.
	 *
	 * @covers ::create_item
	 */
	public function test_create_item_with_multiple_recipients() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$user_actor = \Activitypub\Collection\Actors::get_by_id( self::$user_id );
		$blog_actor = \Activitypub\Collection\Actors::get_by_id( \Activitypub\Collection\Actors::BLOG_USER_ID );

		// Set up mock action.
		$inbox_action = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox_action, 'action' ) );

		$json = array(
			'id'     => 'https://remote.example/@id',
			'type'   => 'Create',
			'actor'  => 'https://remote.example/@test',
			'object' => array(
				'id'        => 'https://remote.example/post/test',
				'type'      => 'Note',
				'content'   => 'Hello, World!',
				'to'        => array( $user_actor->get_id(), $blog_actor->get_id() ),
				'published' => '2020-01-01T00:00:00Z',
			),
			'to'     => array( $user_actor->get_id(), $blog_actor->get_id() ),
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		// Verify the action was triggered for each recipient.
		// With shared inbox support, activitypub_inbox fires once per recipient.
		$this->assertGreaterThanOrEqual( 2, $inbox_action->get_call_count() );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * Test creating an inbox item with multiple recipients and invalid recipient.
	 *
	 * @covers ::create_item
	 */
	public function test_create_item_with_multiple_recipients_and_invalid_recipient() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$user_actor = \Activitypub\Collection\Actors::get_by_id( self::$user_id );
		$blog_actor = \Activitypub\Collection\Actors::get_by_id( \Activitypub\Collection\Actors::BLOG_USER_ID );

		// Set up mock action.
		$inbox_action = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox_action, 'action' ) );

		$json = array(
			'id'     => 'https://remote.example/@id',
			'type'   => 'Create',
			'actor'  => 'https://remote.example/@test',
			'object' => array(
				'id'        => 'https://remote.example/post/test',
				'type'      => 'Note',
				'content'   => 'Hello, World!',
				'to'        => array( $user_actor->get_id(), $blog_actor->get_id() ),
				'published' => '2020-01-01T00:00:00Z',
			),
			'to'     => array( $user_actor->get_id(), $blog_actor->get_id(), 'https://invalid.example/@test' ),
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		// Verify the action was triggered for each valid recipient.
		// With shared inbox support, activitypub_inbox fires once per recipient.
		$this->assertGreaterThanOrEqual( 2, $inbox_action->get_call_count() );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * Test creating an inbox item with multiple recipients and inactive recipient.
	 *
	 * @covers ::create_item
	 */
	public function test_create_item_with_multiple_recipients_and_inactive_recipient() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$user_actor = \Activitypub\Collection\Actors::get_by_id( self::$user_id );
		$blog_actor = \Activitypub\Collection\Actors::get_by_id( \Activitypub\Collection\Actors::BLOG_USER_ID );

		// Set up mock action.
		$inbox_action = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox_action, 'action' ) );

		$json = array(
			'id'     => 'https://remote.example/@id',
			'type'   => 'Create',
			'actor'  => 'https://remote.example/@test',
			'object' => array(
				'id'        => 'https://remote.example/post/test',
				'type'      => 'Note',
				'content'   => 'Hello, World!',
				'to'        => array( $user_actor->get_id(), $blog_actor->get_id() ),
				'published' => '2020-01-01T00:00:00Z',
			),
			'to'     => array( $user_actor->get_id(), $blog_actor->get_id() ),
		);

		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		// Verify the action was triggered for active recipient only.
		// With shared inbox support, activitypub_inbox fires once per recipient.
		$this->assertGreaterThanOrEqual( 1, $inbox_action->get_call_count() );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * Test creating an inbox item with different activity types.
	 *
	 * @covers ::create_item
	 */
	public function test_create_item_with_different_activity_types() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$user_actor     = \Activitypub\Collection\Actors::get_by_id( self::$user_id );
		$activity_types = array( 'Update', 'Delete', 'Follow', 'Accept', 'Reject', 'Announce', 'Like', 'Dislike' );

		foreach ( $activity_types as $type ) {
			// Set up mock action.
			$inbox_action = new \MockAction();
			\add_action( 'activitypub_inbox', array( $inbox_action, 'action' ) );

			$json = array(
				'id'     => 'https://remote.example/@id',
				'type'   => $type,
				'actor'  => 'https://remote.example/@test',
				'object' => array(
					'id'        => 'https://remote.example/post/test',
					'type'      => 'Note',
					'content'   => 'Hello, World!',
					'to'        => array( $user_actor->get_id() ),
					'published' => '2020-01-01T00:00:00Z',
				),
				'to'     => array( $user_actor->get_id() ),
			);

			// `Accept` and `Reject` need an `object` with `actor` and `object`.
			if ( 'Accept' === $type || 'Reject' === $type ) {
				$json['object']['actor']  = 'https://remote.example/@test';
				$json['object']['object'] = 'https://remote.example/post/test';
			}

			$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
			$request->set_header( 'Content-Type', 'application/activity+json' );
			$request->set_body( \wp_json_encode( $json ) );

			$response = \rest_do_request( $request );
			$this->assertEquals( 202, $response->get_status(), "Failed for activity type: {$type}" );

			// Verify the action was triggered for the recipient.
			// With shared inbox support, activitypub_inbox fires once per recipient.
			$this->assertGreaterThanOrEqual( 1, $inbox_action->get_call_count(), "Failed for activity type: {$type}" );
		}

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * Test that a crafted activity type is sanitized so it can't pollute action hook names.
	 *
	 * @covers ::create_item
	 */
	public function test_create_item_sanitizes_activity_type() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$user_actor    = \Activitypub\Collection\Actors::get_by_id( self::$user_id );
		$captured_type = null;

		$capture = function ( $data, $user_id, $type ) use ( &$captured_type ) {
			$captured_type = $type;
		};
		\add_action( 'activitypub_inbox', $capture, 10, 3 );

		try {
			$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
			$request->set_header( 'Content-Type', 'application/activity+json' );
			$request->set_body(
				\wp_json_encode(
					array(
						'id'     => 'https://remote.example/@id',
						'type'   => 'Create/../evil',
						'actor'  => 'https://remote.example/@test',
						'object' => array(
							'id'        => 'https://remote.example/post/test',
							'type'      => 'Note',
							'content'   => 'Hi.',
							'to'        => array( $user_actor->get_id() ),
							'published' => '2020-01-01T00:00:00Z',
						),
						'to'     => array( $user_actor->get_id() ),
					)
				)
			);

			\rest_do_request( $request );

			$this->assertNotNull( $captured_type, 'activitypub_inbox should fire' );
			$this->assertSame( 'createevil', $captured_type, 'Crafted activity types should be normalized to the expected canonical value' );
		} finally {
			\remove_action( 'activitypub_inbox', $capture, 10 );
			\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
			\delete_option( 'activitypub_actor_mode' );
		}
	}

	/**
	 * Test that activity types that sanitize to an empty string are rejected.
	 *
	 * @covers ::create_item
	 */
	public function test_create_item_rejects_empty_sanitized_activity_type() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$user_actor   = \Activitypub\Collection\Actors::get_by_id( self::$user_id );
		$inbox_action = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox_action, 'action' ) );

		try {
			$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
			$request->set_header( 'Content-Type', 'application/activity+json' );
			$request->set_body(
				\wp_json_encode(
					array(
						'id'     => 'https://remote.example/@id',
						'type'   => '!!!',
						'actor'  => 'https://remote.example/@test',
						'object' => array(
							'id'        => 'https://remote.example/post/test',
							'type'      => 'Note',
							'content'   => 'Hi.',
							'to'        => array( $user_actor->get_id() ),
							'published' => '2020-01-01T00:00:00Z',
						),
						'to'     => array( $user_actor->get_id() ),
					)
				)
			);

			$response = \rest_do_request( $request );

			$this->assertSame( 400, $response->get_status(), 'A type that sanitizes to empty must be rejected' );
			$this->assertSame( 0, $inbox_action->get_call_count(), 'No inbox hook may fire for a rejected request' );
		} finally {
			\remove_action( 'activitypub_inbox', array( $inbox_action, 'action' ) );
			\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
			\delete_option( 'activitypub_actor_mode' );
		}
	}

	/**
	 * Test that activity types that are not text are rejected.
	 *
	 * @covers ::create_item
	 */
	public function test_create_item_rejects_activity_type_that_is_not_text() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		foreach ( array( array( 'Create' ), array( 'name' => 'Create' ), 1 ) as $type ) {
			$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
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
	 * Test creating an inbox item with invalid request.
	 *
	 * @covers ::create_item
	 */
	public function test_create_item_with_invalid_request() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		// Test with missing required fields.
		$json = array(
			'type' => 'Create',
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );
		$this->assertEquals( 400, $response->get_status() );

		// Test with invalid content type.
		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );
		$this->assertEquals( 400, $response->get_status() );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
	}

	/**
	 * Test get_local_recipients method with no recipients.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_no_recipients() {
		// Enable actor mode to allow user actors.
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		// Create a remote actor and make a user follow them.
		$remote_actor_url = 'https://example.com/actor/no-recipients';

		// Mock the remote actor fetch.
		$remote_object_filter = function ( $pre, $url ) use ( $remote_actor_url ) {
			if ( $url === $remote_actor_url ) {
				return array(
					'@context'          => 'https://www.w3.org/ns/activitystreams',
					'id'                => $remote_actor_url,
					'type'              => 'Person',
					'preferredUsername' => 'testactor',
					'name'              => 'Test Actor',
					'inbox'             => 'https://example.com/actor/1/inbox',
				);
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		$remote_actor = \Activitypub\Collection\Remote_Actors::fetch_by_uri( $remote_actor_url );

		// Make test user follow the remote actor.
		\add_post_meta( $remote_actor->ID, '_activitypub_followed_by', self::$user_id );

		$activity = array(
			'type'  => 'Create',
			'actor' => $remote_actor_url,
		);

		// Use reflection to test the private method.
		$reflection = new \ReflectionClass( $this->inbox_controller );
		$method     = $reflection->getMethod( 'get_local_recipients' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$result = $method->invoke( $this->inbox_controller, $activity );
		// Activities with no recipients are treated as private per spec.
		$this->assertEmpty( $result, 'Should return no recipients when no addressing is specified' );

		// Clean up.
		\delete_option( 'activitypub_actor_mode' );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );
	}

	/**
	 * Test get_local_recipients with external recipients only.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_external_only() {
		$activity = array(
			'type'   => 'Create',
			'object' => 'https://external.example.com/post/123',
			'to'     => array( 'https://external.example.com/user/123' ),
			'cc'     => array( 'https://another.example.com/user/456' ),
		);

		// Use reflection to test the private method.
		$reflection = new \ReflectionClass( $this->inbox_controller );
		$method     = $reflection->getMethod( 'get_local_recipients' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$result = $method->invoke( $this->inbox_controller, $activity );
		$this->assertEmpty( $result, 'Should return empty array for external recipients only' );
	}

	/**
	 * Test get_local_recipients with actual local actor.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_with_local_actor() {
		// Get the actual actor ID for the user.
		$actor    = Actors::get_by_id( self::$user_id );
		$actor_id = $actor->get_id();

		$activity = array(
			'type' => 'Create',
			'to'   => array( $actor_id ),
			'cc'   => array( 'https://external.example.com/user/123' ),
		);

		// Use reflection to test the private method.
		$reflection = new \ReflectionClass( $this->inbox_controller );
		$method     = $reflection->getMethod( 'get_local_recipients' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$result = $method->invoke( $this->inbox_controller, $activity );
		$this->assertContains( self::$user_id, $result, 'Should contain local user ID' );
		$this->assertCount( 1, $result, 'Should contain exactly one recipient' );
	}

	/**
	 * Test get_local_recipients handles malformed actor URLs.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_with_malformed_urls() {
		$activity = array(
			'type'   => 'Create',
			'object' => 'https://external.example.com/post/123',
			'to'     => array(
				'not-a-valid-url',
				get_home_url() . '/invalid-actor-path',
			),
			'cc'     => array(),
		);

		// Use reflection to test the private method.
		$reflection = new \ReflectionClass( $this->inbox_controller );
		$method     = $reflection->getMethod( 'get_local_recipients' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$result = $method->invoke( $this->inbox_controller, $activity );
		$this->assertEmpty( $result, 'Should handle malformed URLs gracefully' );
	}

	/**
	 * Test get_local_recipients with public activity.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_public_activity() {
		// Enable actor mode to allow user actors.
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		// Create additional test users (authors have activitypub capability by default).
		$user_id_1 = self::factory()->user->create( array( 'role' => 'author' ) );
		$user_id_2 = self::factory()->user->create( array( 'role' => 'author' ) );
		$user_id_3 = self::factory()->user->create( array( 'role' => 'editor' ) );

		// Create a remote actor and make our users follow them.
		$remote_actor_url = 'https://example.com/actor/1';

		// Mock the remote actor fetch.
		$remote_object_filter = function ( $pre, $url ) use ( $remote_actor_url ) {
			if ( $url === $remote_actor_url ) {
				return array(
					'@context'          => 'https://www.w3.org/ns/activitystreams',
					'id'                => $remote_actor_url,
					'type'              => 'Person',
					'preferredUsername' => 'testactor',
					'name'              => 'Test Actor',
					'inbox'             => 'https://example.com/actor/1/inbox',
				);
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		$remote_actor = \Activitypub\Collection\Remote_Actors::fetch_by_uri( $remote_actor_url );

		// Make users follow the remote actor.
		\add_post_meta( $remote_actor->ID, '_activitypub_followed_by', self::$user_id );
		\add_post_meta( $remote_actor->ID, '_activitypub_followed_by', $user_id_1 );
		\add_post_meta( $remote_actor->ID, '_activitypub_followed_by', $user_id_2 );
		\add_post_meta( $remote_actor->ID, '_activitypub_followed_by', $user_id_3 );

		// Public activity with "to" containing the public collection.
		$activity = array(
			'type'  => 'Create',
			'actor' => $remote_actor_url,
			'to'    => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'cc'    => array( 'https://external.example.com/followers' ),
		);

		// Use reflection to test the private method.
		$reflection = new \ReflectionClass( $this->inbox_controller );
		$method     = $reflection->getMethod( 'get_local_recipients' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$result = $method->invoke( $this->inbox_controller, $activity );

		// Should return users who follow the remote actor.
		$this->assertNotEmpty( $result, 'Should return users for public activity' );
		$this->assertContains( self::$user_id, $result, 'Should contain test user' );
		$this->assertContains( $user_id_1, $result, 'Should contain user 1' );
		$this->assertContains( $user_id_2, $result, 'Should contain user 2' );
		$this->assertContains( $user_id_3, $result, 'Should contain user 3' );

		// Verify it returns exactly the followers we added.
		// Note: May include blog user (0) if blog mode is enabled.
		$this->assertGreaterThanOrEqual( 4, count( $result ), 'Should return at least 4 followers' );
		$this->assertLessThanOrEqual( 5, count( $result ), 'Should return at most 5 followers (4 users + optional blog)' );

		// Clean up.
		\delete_option( 'activitypub_actor_mode' );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );
	}

	/**
	 * Test get_local_recipients with public activity using "cc" field.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_public_activity_in_cc() {
		// Enable actor mode to allow user actors.
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		// Create a test user (authors have activitypub capability by default).
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );

		// Create a remote actor and make our users follow them.
		$remote_actor_url = 'https://example.com/actor/1';

		// Mock the remote actor fetch.
		$remote_object_filter = function ( $pre, $url ) use ( $remote_actor_url ) {
			if ( $url === $remote_actor_url ) {
				return array(
					'@context'          => 'https://www.w3.org/ns/activitystreams',
					'id'                => $remote_actor_url,
					'type'              => 'Person',
					'preferredUsername' => 'testactor',
					'name'              => 'Test Actor',
					'inbox'             => 'https://example.com/actor/1/inbox',
				);
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		$remote_actor = \Activitypub\Collection\Remote_Actors::fetch_by_uri( $remote_actor_url );

		// Make users follow the remote actor.
		\add_post_meta( $remote_actor->ID, '_activitypub_followed_by', self::$user_id );
		\add_post_meta( $remote_actor->ID, '_activitypub_followed_by', $user_id );

		// Public activity with "cc" containing the public collection.
		$activity = array(
			'type'  => 'Create',
			'actor' => $remote_actor_url,
			'to'    => array( 'https://external.example.com/user/specific' ),
			'cc'    => array( 'https://www.w3.org/ns/activitystreams#Public' ),
		);

		// Use reflection to test the private method.
		$reflection = new \ReflectionClass( $this->inbox_controller );
		$method     = $reflection->getMethod( 'get_local_recipients' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$result = $method->invoke( $this->inbox_controller, $activity );

		// Should return users who follow the remote actor because activity is public.
		$this->assertNotEmpty( $result, 'Should return users for public activity in cc' );
		$this->assertContains( self::$user_id, $result, 'Should contain original test user' );
		$this->assertContains( $user_id, $result, 'Should contain new test user' );

		// Verify it returns exactly the followers we added.
		// Note: May include blog user (0) if blog mode is enabled.
		$this->assertGreaterThanOrEqual( 2, count( $result ), 'Should return at least 2 followers' );
		$this->assertLessThanOrEqual( 3, count( $result ), 'Should return at most 3 followers (2 users + optional blog)' );

		// Clean up.
		\delete_option( 'activitypub_actor_mode' );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );
	}

	/**
	 * Test context parameter is passed to action hooks for shared inbox.
	 *
	 * @covers ::create_item
	 */
	public function test_shared_inbox_context_parameter() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$user_actor = \Activitypub\Collection\Actors::get_by_id( self::$user_id );
		$blog_actor = \Activitypub\Collection\Actors::get_by_id( \Activitypub\Collection\Actors::BLOG_USER_ID );

		$captured_context = null;

		$inbox_shared_action = function ( $data, $user_ids, $type, $activity, $context ) use ( &$captured_context ) {
			$captured_context = $context;
		};
		\add_action( 'activitypub_inbox_shared', $inbox_shared_action, 10, 5 );

		$json = array(
			'id'     => 'https://remote.example/@id-context',
			'type'   => 'Create',
			'actor'  => 'https://remote.example/@test',
			'object' => array(
				'id'        => 'https://remote.example/post/context',
				'type'      => 'Note',
				'content'   => 'Testing context parameter',
				'to'        => array( $user_actor->get_id(), $blog_actor->get_id() ),
				'published' => '2020-01-01T00:00:00Z',
			),
			'to'     => array( $user_actor->get_id(), $blog_actor->get_id() ),
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		// Verify context parameter was passed correctly.
		$this->assertEquals( Inbox_Collection::CONTEXT_SHARED_INBOX, $captured_context );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\remove_action( 'activitypub_inbox_shared', $inbox_shared_action );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * Test shared inbox action hook fires with multiple recipients.
	 *
	 * @covers ::create_item
	 */
	public function test_shared_inbox_action_hook_fires() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$user_actor = \Activitypub\Collection\Actors::get_by_id( self::$user_id );
		$blog_actor = \Activitypub\Collection\Actors::get_by_id( \Activitypub\Collection\Actors::BLOG_USER_ID );

		$shared_inbox_fired  = false;
		$captured_recipients = null;

		$inbox_shared_action = function ( $data, $user_ids ) use ( &$shared_inbox_fired, &$captured_recipients ) {
			$shared_inbox_fired  = true;
			$captured_recipients = $user_ids;
		};
		\add_action( 'activitypub_inbox_shared', $inbox_shared_action, 10, 2 );

		$json = array(
			'id'     => 'https://remote.example/@id-shared',
			'type'   => 'Create',
			'actor'  => 'https://remote.example/@test',
			'object' => array(
				'id'        => 'https://remote.example/post/shared',
				'type'      => 'Note',
				'content'   => 'Testing shared inbox',
				'to'        => array( $user_actor->get_id(), $blog_actor->get_id() ),
				'published' => '2020-01-01T00:00:00Z',
			),
			'to'     => array( $user_actor->get_id(), $blog_actor->get_id() ),
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		// Verify shared inbox action fired.
		$this->assertTrue( $shared_inbox_fired, 'Shared inbox action should fire' );
		$this->assertIsArray( $captured_recipients, 'Recipients should be an array' );
		$this->assertCount( 2, $captured_recipients, 'Should have 2 recipients' );
		$this->assertContains( self::$user_id, $captured_recipients );
		$this->assertContains( Actors::BLOG_USER_ID, $captured_recipients );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\remove_action( 'activitypub_inbox_shared', $inbox_shared_action );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * Test inbox persistence with shared inbox.
	 *
	 * @covers ::create_item
	 */
	public function test_inbox_persistence_with_shared_inbox() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$user_actor = \Activitypub\Collection\Actors::get_by_id( self::$user_id );
		$blog_actor = \Activitypub\Collection\Actors::get_by_id( \Activitypub\Collection\Actors::BLOG_USER_ID );

		$inbox_id = null;

		$handled_inbox_action = function ( $data, $user_ids, $type, $activity, $item_id ) use ( &$inbox_id ) {
			$inbox_id = $item_id;
		};
		\add_action( 'activitypub_handled_inbox', $handled_inbox_action, 10, 5 );

		$json = array(
			'id'     => 'https://remote.example/@id-persist',
			'type'   => 'Create',
			'actor'  => 'https://remote.example/@test',
			'object' => array(
				'id'        => 'https://remote.example/post/persist',
				'type'      => 'Note',
				'content'   => 'Testing inbox persistence',
				'to'        => array( $user_actor->get_id(), $blog_actor->get_id() ),
				'published' => '2020-01-01T00:00:00Z',
			),
			'to'     => array( $user_actor->get_id(), $blog_actor->get_id() ),
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		// Verify inbox item was created.
		$this->assertIsInt( $inbox_id, 'Inbox item should be created' );
		$this->assertGreaterThan( 0, $inbox_id, 'Inbox item ID should be positive' );

		// Verify both recipients are stored.
		$recipients = Inbox_Collection::get_recipients( $inbox_id );
		$this->assertCount( 2, $recipients, 'Should have 2 recipients' );
		$this->assertContains( self::$user_id, $recipients );
		$this->assertContains( Actors::BLOG_USER_ID, $recipients );

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\remove_action( 'activitypub_handled_inbox', $handled_inbox_action );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * Test regular inbox action hook fires with shared inbox context on fallback.
	 *
	 * @covers ::create_item
	 */
	public function test_regular_inbox_action_with_shared_inbox_context() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$user_actor = \Activitypub\Collection\Actors::get_by_id( self::$user_id );
		$blog_actor = \Activitypub\Collection\Actors::get_by_id( \Activitypub\Collection\Actors::BLOG_USER_ID );

		$inbox_contexts = array();

		$inbox_action = function ( $data, $user_id, $type, $activity, $context ) use ( &$inbox_contexts ) {
			$inbox_contexts[] = $context;
		};
		\add_action( 'activitypub_inbox', $inbox_action, 10, 5 );

		$json = array(
			'id'     => 'https://remote.example/@id-fallback',
			'type'   => 'Create',
			'actor'  => 'https://remote.example/@test',
			'object' => array(
				'id'        => 'https://remote.example/post/fallback',
				'type'      => 'Note',
				'content'   => 'Testing fallback context',
				'to'        => array( $user_actor->get_id(), $blog_actor->get_id() ),
				'published' => '2020-01-01T00:00:00Z',
			),
			'to'     => array( $user_actor->get_id(), $blog_actor->get_id() ),
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		// Verify inbox action was called for each recipient with shared_inbox context.
		$this->assertGreaterThanOrEqual( 2, count( $inbox_contexts ), 'Should fire inbox action for each recipient' );
		foreach ( $inbox_contexts as $context ) {
			$this->assertEquals( Inbox_Collection::CONTEXT_SHARED_INBOX, $context, 'Context should be shared_inbox' );
		}

		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\remove_action( 'activitypub_inbox', $inbox_action );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * Test get_local_recipients combines followers and explicit recipients for public activities.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_public_activity_with_explicit_recipients() {
		// Enable actor mode to allow user actors.
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		// Create test users (authors have activitypub capability by default).
		$follower_user_id  = self::factory()->user->create( array( 'role' => 'author' ) );
		$mentioned_user_id = self::factory()->user->create( array( 'role' => 'author' ) );

		// Get actor IDs.
		$mentioned_actor    = Actors::get_by_id( $mentioned_user_id );
		$mentioned_actor_id = $mentioned_actor->get_id();

		// Create a remote actor and make follower_user follow them.
		$remote_actor_url = 'https://example.com/actor/combined-test';

		// Mock the remote actor fetch.
		$remote_object_filter = function ( $pre, $url ) use ( $remote_actor_url ) {
			if ( $url === $remote_actor_url ) {
				return array(
					'@context'          => 'https://www.w3.org/ns/activitystreams',
					'id'                => $remote_actor_url,
					'type'              => 'Person',
					'preferredUsername' => 'testactor',
					'name'              => 'Test Actor',
					'inbox'             => 'https://example.com/actor/combined-test/inbox',
				);
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		$remote_actor = \Activitypub\Collection\Remote_Actors::fetch_by_uri( $remote_actor_url );

		// Make follower_user follow the remote actor.
		\add_post_meta( $remote_actor->ID, '_activitypub_followed_by', $follower_user_id );

		// Public activity that explicitly addresses mentioned_user (who is NOT a follower).
		$activity = array(
			'type'  => 'Create',
			'actor' => $remote_actor_url,
			'to'    => array(
				'https://www.w3.org/ns/activitystreams#Public',
				$mentioned_actor_id,
			),
		);

		// Use reflection to test the private method.
		$reflection = new \ReflectionClass( $this->inbox_controller );
		$method     = $reflection->getMethod( 'get_local_recipients' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$result = $method->invoke( $this->inbox_controller, $activity );

		// Should return BOTH the follower AND the explicitly mentioned user.
		$this->assertNotEmpty( $result, 'Should return recipients for public activity with explicit addressing' );
		$this->assertContains( $follower_user_id, $result, 'Should contain follower' );
		$this->assertContains( $mentioned_user_id, $result, 'Should contain explicitly mentioned user' );

		// Verify no duplicates if someone is both a follower and explicitly mentioned.
		$this->assertEquals( count( $result ), count( array_unique( $result ) ), 'Should not contain duplicate user IDs' );

		// Clean up.
		\delete_option( 'activitypub_actor_mode' );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );
	}

	/**
	 * Test get_local_recipients deduplicates when user is both follower and explicit recipient.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_deduplicates_follower_and_explicit() {
		// Enable actor mode to allow user actors.
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		// Create test user (author has activitypub capability by default).
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );

		// Get actor ID.
		$user_actor    = Actors::get_by_id( $user_id );
		$user_actor_id = $user_actor->get_id();

		// Create a remote actor and make user follow them.
		$remote_actor_url = 'https://example.com/actor/dedup-test';

		// Mock the remote actor fetch.
		$remote_object_filter = function ( $pre, $url ) use ( $remote_actor_url ) {
			if ( $url === $remote_actor_url ) {
				return array(
					'@context'          => 'https://www.w3.org/ns/activitystreams',
					'id'                => $remote_actor_url,
					'type'              => 'Person',
					'preferredUsername' => 'testactor',
					'name'              => 'Test Actor',
					'inbox'             => 'https://example.com/actor/dedup-test/inbox',
				);
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		$remote_actor = \Activitypub\Collection\Remote_Actors::fetch_by_uri( $remote_actor_url );

		// Make user follow the remote actor.
		\add_post_meta( $remote_actor->ID, '_activitypub_followed_by', $user_id );

		// Public activity that ALSO explicitly addresses the same user.
		$activity = array(
			'type'  => 'Create',
			'actor' => $remote_actor_url,
			'to'    => array(
				'https://www.w3.org/ns/activitystreams#Public',
				$user_actor_id,  // User is both follower AND explicitly addressed.
			),
		);

		// Use reflection to test the private method.
		$reflection = new \ReflectionClass( $this->inbox_controller );
		$method     = $reflection->getMethod( 'get_local_recipients' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$result = $method->invoke( $this->inbox_controller, $activity );

		// Should return the user only once (no duplicates).
		$this->assertContains( $user_id, $result, 'Should contain user' );

		// Count occurrences of user_id in result.
		$occurrences = count( array_keys( $result, $user_id, true ) );
		$this->assertEquals( 1, $occurrences, 'User should appear exactly once in result' );

		// Clean up.
		\delete_option( 'activitypub_actor_mode' );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );
	}

	/**
	 * Test get_local_recipients for non-public activity with followers.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_non_public_activity_ignores_followers() {
		// Enable actor mode to allow user actors.
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		// Create test users.
		$follower_user_id  = self::factory()->user->create( array( 'role' => 'author' ) );
		$mentioned_user_id = self::factory()->user->create( array( 'role' => 'author' ) );

		// Get actor ID for mentioned user.
		$mentioned_actor    = Actors::get_by_id( $mentioned_user_id );
		$mentioned_actor_id = $mentioned_actor->get_id();

		// Create a remote actor and make follower_user follow them.
		$remote_actor_url = 'https://example.com/actor/non-public-test';

		// Mock the remote actor fetch.
		$remote_object_filter = function ( $pre, $url ) use ( $remote_actor_url ) {
			if ( $url === $remote_actor_url ) {
				return array(
					'@context'          => 'https://www.w3.org/ns/activitystreams',
					'id'                => $remote_actor_url,
					'type'              => 'Person',
					'preferredUsername' => 'testactor',
					'name'              => 'Test Actor',
					'inbox'             => 'https://example.com/actor/non-public-test/inbox',
				);
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		$remote_actor = \Activitypub\Collection\Remote_Actors::fetch_by_uri( $remote_actor_url );

		// Make follower_user follow the remote actor.
		\add_post_meta( $remote_actor->ID, '_activitypub_followed_by', $follower_user_id );

		// Non-public activity (direct message) that explicitly addresses only mentioned_user.
		$activity = array(
			'type'  => 'Create',
			'actor' => $remote_actor_url,
			'to'    => array( $mentioned_actor_id ),  // Only mentioned user, NOT public.
		);

		// Use reflection to test the private method.
		$reflection = new \ReflectionClass( $this->inbox_controller );
		$method     = $reflection->getMethod( 'get_local_recipients' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$result = $method->invoke( $this->inbox_controller, $activity );

		// Should return ONLY the mentioned user, NOT the follower.
		$this->assertNotEmpty( $result, 'Should return explicitly addressed recipient' );
		$this->assertContains( $mentioned_user_id, $result, 'Should contain mentioned user' );
		$this->assertNotContains( $follower_user_id, $result, 'Should NOT contain follower for non-public activity' );

		// Clean up.
		\delete_option( 'activitypub_actor_mode' );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );
	}

	/**
	 * Test get_local_recipients for Follow activity without audience fields.
	 *
	 * Some ActivityPub implementations like Pixelfed do not set audience fields
	 * (to/cc/bcc) for Follow activities, even when sent to the shared inbox.
	 * The recipient should be determined from the object field instead.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_follow_without_audience() {
		// Enable actor mode to allow user actors.
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		// Get actor ID for the test user.
		$user_actor    = Actors::get_by_id( self::$user_id );
		$user_actor_id = $user_actor->get_id();

		// Follow activity without any audience fields (to/cc/bcc).
		// The object field contains the actor being followed.
		$activity = array(
			'id'     => 'https://pixelfed.example/follow/123',
			'type'   => 'Follow',
			'actor'  => 'https://pixelfed.example/users/remoteuser',
			'object' => $user_actor_id,
		);

		// Use reflection to test the private method.
		$reflection = new \ReflectionClass( $this->inbox_controller );
		$method     = $reflection->getMethod( 'get_local_recipients' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$result = $method->invoke( $this->inbox_controller, $activity );

		// Should return the user from the object field.
		$this->assertNotEmpty( $result, 'Should return recipient from object field when no audience' );
		$this->assertContains( self::$user_id, $result, 'Should contain user referenced in object field' );

		// Clean up.
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * Test get_local_recipients for Accept activity wrapping a Follow.
	 *
	 * Some servers address Accept activities only through the embedded Follow
	 * object. In that case, the local recipient is the Follow actor.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_accept_follow_uses_object_actor() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$user_actor    = Actors::get_by_id( self::$user_id );
		$user_actor_id = $user_actor->get_id();
		$fetched_urls  = array();

		$remote_object_filter = function ( $pre, $url ) use ( &$fetched_urls ) {
			$fetched_urls[] = $url;
			return new \WP_Error( 'test', 'Simulated error' );
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		$activity = array(
			'id'     => 'https://remote.example/users/news#accepts/follows/',
			'type'   => 'Accept',
			'actor'  => 'https://remote.example/users/news',
			'object' => array(
				'id'     => 'https://local.example/?post_type=ap_outbox&p=123',
				'type'   => 'Follow',
				'actor'  => $user_actor_id,
				'object' => 'https://remote.example/users/news',
				'to'     => 'https://remote.example/users/news',
			),
		);

		$reflection = new \ReflectionClass( $this->inbox_controller );
		$method     = $reflection->getMethod( 'get_local_recipients' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$result = $method->invoke( $this->inbox_controller, $activity );

		\delete_option( 'activitypub_actor_mode' );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );

		$this->assertContains( self::$user_id, $result, 'Should contain user referenced as embedded Follow actor' );
		$this->assertContains( 'https://remote.example/users/news', $fetched_urls );
	}

	/**
	 * Test get_local_recipients skips public audience identifiers without fetching them.
	 *
	 * This tests the fix for issue #2793 where public audience identifiers like
	 * https://www.w3.org/ns/activitystreams#Public were being passed to Http::get_remote_object(),
	 * causing unnecessary HTTP requests to the W3C namespace URL.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_skips_public_audience_identifiers() {
		// Enable actor mode to allow user actors.
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		// Track which URLs are being fetched.
		$fetched_urls = array();

		$track_fetches = function ( $pre, $url ) use ( &$fetched_urls ) {
			$fetched_urls[] = $url;
			// Return WP_Error for non-local URLs to simulate failed fetch.
			return new \WP_Error( 'test', 'Simulated error' );
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $track_fetches, 10, 2 );

		// Activity with multiple public audience identifiers that should all be skipped.
		$activity = array(
			'type'   => 'Create',
			'actor'  => 'https://example.com/actor/test',
			'object' => 'https://example.com/post/123',
			'to'     => array(
				'https://www.w3.org/ns/activitystreams#Public',
				'as:Public',
			),
			'cc'     => array(
				'Public',
				'https://example.com/actor/test/followers',
			),
		);

		// Use reflection to test the private method.
		$reflection = new \ReflectionClass( $this->inbox_controller );
		$method     = $reflection->getMethod( 'get_local_recipients' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$method->invoke( $this->inbox_controller, $activity );

		// Verify that public audience identifiers were NOT fetched.
		$this->assertNotContains(
			'https://www.w3.org/ns/activitystreams#Public',
			$fetched_urls,
			'Should NOT fetch https://www.w3.org/ns/activitystreams#Public'
		);
		$this->assertNotContains(
			'as:Public',
			$fetched_urls,
			'Should NOT fetch as:Public'
		);
		$this->assertNotContains(
			'Public',
			$fetched_urls,
			'Should NOT fetch Public'
		);

		// Verify that other external URLs ARE still fetched (like the followers collection).
		$this->assertContains(
			'https://example.com/actor/test/followers',
			$fetched_urls,
			'Should still fetch legitimate external URLs'
		);

		// Clean up.
		\delete_option( 'activitypub_actor_mode' );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $track_fetches );
	}

	/**
	 * Test that language maps in the object are normalized by the sanitize callback.
	 *
	 * Verifies that the Language_Map trait's sanitize_callback on the `object`
	 * arg resolves language maps to plain strings before activity processing.
	 *
	 * @covers ::create_item
	 */
	public function test_language_map_normalization_in_inbox() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		$locale_callback = function () {
			return 'de_DE';
		};
		\add_filter( 'locale', $locale_callback );

		$captured_data = null;

		$capture_action = function ( $data ) use ( &$captured_data ) {
			$captured_data = $data;
		};
		\add_action( 'activitypub_inbox_shared', $capture_action, 10, 1 );

		$json = array(
			'id'     => 'https://remote.example/@id-langmap',
			'type'   => 'Create',
			'actor'  => 'https://remote.example/@test',
			'object' => array(
				'id'         => 'https://remote.example/post/langmap',
				'type'       => 'Note',
				'content'    => 'Hello',
				'contentMap' => array(
					'en' => 'Hello',
					'de' => 'Hallo',
				),
				'summary'    => 'English summary',
				'summaryMap' => array(
					'en' => 'English summary',
					'de' => 'Deutsche Zusammenfassung',
				),
				'published'  => '2020-01-01T00:00:00Z',
			),
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		/* Verify the object was normalized before reaching the hook. */
		$this->assertNotNull( $captured_data, 'Shared inbox action should have fired.' );
		$this->assertSame( 'Hallo', $captured_data['object']['content'], 'Language map in content should resolve to site locale.' );
		$this->assertSame( 'Deutsche Zusammenfassung', $captured_data['object']['summary'], 'summaryMap should resolve to site locale.' );

		\remove_filter( 'locale', $locale_callback );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\remove_action( 'activitypub_inbox_shared', $capture_action );
	}

	/**
	 * Test Follow request without audience fields via REST endpoint.
	 *
	 * This simulates how Pixelfed sends Follow activities to the shared inbox
	 * without setting audience fields.
	 *
	 * @covers ::create_item
	 */
	public function test_follow_request_without_audience_via_rest() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		// Get actor ID for the test user.
		$user_actor    = Actors::get_by_id( self::$user_id );
		$user_actor_id = $user_actor->get_id();

		// Set up mock action.
		$inbox_action = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox_action, 'action' ) );

		// Follow activity without any audience fields - simulating Pixelfed behavior.
		$json = array(
			'@context' => 'https://www.w3.org/ns/activitystreams',
			'id'       => 'https://pixelfed.example/follow/456',
			'type'     => 'Follow',
			'actor'    => 'https://pixelfed.example/users/remoteuser',
			'object'   => $user_actor_id,
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( $json ) );

		$response = \rest_do_request( $request );
		$this->assertEquals( 202, $response->get_status() );

		// Verify the action was triggered for the user.
		$this->assertGreaterThanOrEqual( 1, $inbox_action->get_call_count(), 'activitypub_inbox hook should be called' );

		// Clean up.
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );
		\remove_action( 'activitypub_inbox', array( $inbox_action, 'action' ) );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * Test get_local_recipients detects actor's followers collection URL without fetching it.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_detects_followers_url_without_fetch() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$remote_actor_url     = 'https://example.com/actor/followers-detect';
		$remote_followers_url = 'https://example.com/actor/followers-detect/followers';

		// Mock the remote actor fetch so the cached metadata includes a followers field.
		$remote_object_filter = function ( $pre, $url ) use ( $remote_actor_url, $remote_followers_url ) {
			if ( $url === $remote_actor_url ) {
				return array(
					'@context'          => 'https://www.w3.org/ns/activitystreams',
					'id'                => $remote_actor_url,
					'type'              => 'Person',
					'preferredUsername' => 'testfollowersdetect',
					'name'              => 'Test Actor',
					'inbox'             => $remote_actor_url . '/inbox',
					'followers'         => $remote_followers_url,
				);
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		// Create the cached remote actor.
		$remote_actor = \Activitypub\Collection\Remote_Actors::fetch_by_uri( $remote_actor_url );

		// Make test user follow the remote actor.
		\add_post_meta( $remote_actor->ID, '_activitypub_followed_by', self::$user_id );

		// Track which URLs are fetched via Http::get_remote_object.
		$fetched_urls  = array();
		$track_fetches = function ( $pre, $url ) use ( &$fetched_urls ) {
			$fetched_urls[] = $url;
			return new \WP_Error( 'test', 'Simulated error' );
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $track_fetches, 5, 2 );

		try {
			// Activity where the followers URL is in cc.
			$activity = array(
				'type'  => 'Create',
				'actor' => $remote_actor_url,
				'to'    => array( 'https://example.com/some-other-actor' ),
				'cc'    => array( $remote_followers_url ),
			);

			$reflection = new \ReflectionClass( $this->inbox_controller );
			$method     = $reflection->getMethod( 'get_local_recipients' );
			if ( \PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}

			$result = $method->invoke( $this->inbox_controller, $activity );

			// The followers URL should NOT have been fetched via HTTP.
			$this->assertNotContains(
				$remote_followers_url,
				$fetched_urls,
				'Should NOT fetch the actor followers URL via HTTP when it matches cached metadata'
			);

			// But the followers should still be resolved.
			$this->assertContains( self::$user_id, $result, 'Should resolve followers without HTTP fetch' );
		} finally {
			\delete_option( 'activitypub_actor_mode' );
			\remove_filter( 'activitypub_pre_http_get_remote_object', $track_fetches, 5 );
			\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );
		}
	}

	/**
	 * Test get_local_recipients still caps remote fetches for non-followers URLs.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_remote_fetch_cap_with_followers_detection() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$remote_actor_url     = 'https://example.com/actor/cap-test';
		$remote_followers_url = 'https://example.com/actor/cap-test/followers';

		$remote_object_filter = function ( $pre, $url ) use ( $remote_actor_url, $remote_followers_url ) {
			if ( $url === $remote_actor_url ) {
				return array(
					'@context'          => 'https://www.w3.org/ns/activitystreams',
					'id'                => $remote_actor_url,
					'type'              => 'Person',
					'preferredUsername' => 'captest',
					'name'              => 'Cap Test',
					'inbox'             => $remote_actor_url . '/inbox',
					'followers'         => $remote_followers_url,
				);
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		$remote_actor = \Activitypub\Collection\Remote_Actors::fetch_by_uri( $remote_actor_url );

		// Make test user follow the remote actor.
		\add_post_meta( $remote_actor->ID, '_activitypub_followed_by', self::$user_id );

		// Track fetches.
		$fetched_urls  = array();
		$track_fetches = function ( $pre, $url ) use ( &$fetched_urls ) {
			$fetched_urls[] = $url;
			return new \WP_Error( 'test', 'Simulated error' );
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $track_fetches, 5, 2 );

		// Set cap to 3 for easier testing.
		$cap_filter = function () {
			return 3;
		};
		\add_filter( 'activitypub_max_remote_recipient_fetches', $cap_filter );

		try {
			// 6 non-followers remote URLs + the followers URL.
			$activity = array(
				'type'  => 'Create',
				'actor' => $remote_actor_url,
				'to'    => array(
					'https://other.example.com/user/1',
					'https://other.example.com/user/2',
					'https://other.example.com/user/3',
					'https://other.example.com/user/4',
				),
				'cc'    => array(
					'https://other.example.com/user/5',
					'https://other.example.com/user/6',
					$remote_followers_url,
				),
			);

			$reflection = new \ReflectionClass( $this->inbox_controller );
			$method     = $reflection->getMethod( 'get_local_recipients' );
			if ( \PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}

			$result = $method->invoke( $this->inbox_controller, $activity );

			// Only 3 remote URLs should have been fetched (the cap).
			$this->assertCount( 3, $fetched_urls, 'Should only fetch up to the cap limit' );

			// The followers URL should NOT be in the fetched list (detected from cache).
			$this->assertNotContains(
				$remote_followers_url,
				$fetched_urls,
				'Followers URL should be handled without consuming a fetch slot'
			);

			// Followers should still be resolved despite the cap.
			$this->assertContains( self::$user_id, $result, 'Should resolve followers even when cap is exceeded' );
		} finally {
			\delete_option( 'activitypub_actor_mode' );
			\remove_filter( 'activitypub_max_remote_recipient_fetches', $cap_filter );
			\remove_filter( 'activitypub_pre_http_get_remote_object', $track_fetches, 5 );
			\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );
		}
	}

	/**
	 * Test get_local_recipients detects followers URL even on a different domain.
	 *
	 * Some platforms (e.g., WordPress.com) may host actors and their collections
	 * on different domains.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_cross_domain_followers_url() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$remote_actor_url = 'https://actor-domain.example.com/actor/cross';
		// Followers on a DIFFERENT domain than the actor.
		$remote_followers_url = 'https://collections-domain.example.com/actor/cross/followers';

		$remote_object_filter = function ( $pre, $url ) use ( $remote_actor_url, $remote_followers_url ) {
			if ( $url === $remote_actor_url ) {
				return array(
					'@context'          => 'https://www.w3.org/ns/activitystreams',
					'id'                => $remote_actor_url,
					'type'              => 'Person',
					'preferredUsername' => 'crossdomain',
					'name'              => 'Cross Domain Actor',
					'inbox'             => $remote_actor_url . '/inbox',
					'followers'         => $remote_followers_url,
				);
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		$remote_actor = \Activitypub\Collection\Remote_Actors::fetch_by_uri( $remote_actor_url );

		\add_post_meta( $remote_actor->ID, '_activitypub_followed_by', self::$user_id );

		// Track fetches.
		$fetched_urls  = array();
		$track_fetches = function ( $pre, $url ) use ( &$fetched_urls ) {
			$fetched_urls[] = $url;
			return new \WP_Error( 'test', 'Simulated error' );
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $track_fetches, 5, 2 );

		try {
			$activity = array(
				'type'  => 'Create',
				'actor' => $remote_actor_url,
				'to'    => array( 'https://someone-else.example.com/user/1' ),
				'cc'    => array( $remote_followers_url ),
			);

			$reflection = new \ReflectionClass( $this->inbox_controller );
			$method     = $reflection->getMethod( 'get_local_recipients' );
			if ( \PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}

			$result = $method->invoke( $this->inbox_controller, $activity );

			// Cross-domain followers URL should NOT have been fetched.
			$this->assertNotContains(
				$remote_followers_url,
				$fetched_urls,
				'Should detect cross-domain followers URL from cached metadata without fetch'
			);

			// But followers should still be resolved.
			$this->assertContains( self::$user_id, $result, 'Should resolve followers for cross-domain collection URL' );
		} finally {
			\delete_option( 'activitypub_actor_mode' );
			\remove_filter( 'activitypub_pre_http_get_remote_object', $track_fetches, 5 );
			\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );
		}
	}

	/**
	 * Test that the cap-reached action fires exactly once per activity, even with many over-cap recipients.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_fires_cap_reached_action_once() {
		$cap_filter = function () {
			return 2;
		};
		\add_filter( 'activitypub_max_remote_recipient_fetches', $cap_filter );

		$track_fetches = function () {
			return new \WP_Error( 'test', 'Simulated error' );
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $track_fetches, 5 );

		$cap_action = new \MockAction();
		\add_action( 'activitypub_remote_recipient_fetch_cap_reached', array( $cap_action, 'action' ), 10, 3 );

		try {
			// 5 unknown remote recipients, cap of 2 -> 3 should be skipped, but action fires only once.
			$activity = array(
				'type'  => 'Create',
				'actor' => 'https://example.com/actor/cap-action',
				'to'    => array(
					'https://other.example.com/user/1',
					'https://other.example.com/user/2',
					'https://other.example.com/user/3',
					'https://other.example.com/user/4',
					'https://other.example.com/user/5',
				),
			);

			$reflection = new \ReflectionClass( $this->inbox_controller );
			$method     = $reflection->getMethod( 'get_local_recipients' );
			if ( \PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}

			$method->invoke( $this->inbox_controller, $activity );

			$this->assertSame( 1, $cap_action->get_call_count(), 'Cap-reached action should fire exactly once per activity' );

			$args = $cap_action->get_args();
			$this->assertSame( $activity, $args[0][0], 'First action arg should be the activity data' );
			$this->assertSame( 'https://other.example.com/user/3', $args[0][1], 'Second action arg should be the first over-cap recipient' );
			$this->assertSame( 2, $args[0][2], 'Third action arg should be the configured cap' );
		} finally {
			\remove_action( 'activitypub_remote_recipient_fetch_cap_reached', array( $cap_action, 'action' ), 10 );
			\remove_filter( 'activitypub_pre_http_get_remote_object', $track_fetches, 5 );
			\remove_filter( 'activitypub_max_remote_recipient_fetches', $cap_filter );
		}
	}

	/**
	 * Test that an `actor` serialized as an inline object (not a string IRI) is normalized to a URI.
	 *
	 * Some peers send `"actor": { "id": "https://...", "type": "Person" }` rather than a string.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_with_inline_actor_object() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$remote_actor_url     = 'https://example.com/actor/inline-actor';
		$remote_followers_url = 'https://example.com/actor/inline-actor/followers';

		$remote_object_filter = function ( $pre, $url ) use ( $remote_actor_url, $remote_followers_url ) {
			if ( $url === $remote_actor_url ) {
				return array(
					'@context'          => 'https://www.w3.org/ns/activitystreams',
					'id'                => $remote_actor_url,
					'type'              => 'Person',
					'preferredUsername' => 'inlineactor',
					'name'              => 'Inline Actor',
					'inbox'             => $remote_actor_url . '/inbox',
					'followers'         => $remote_followers_url,
				);
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		$remote_actor = \Activitypub\Collection\Remote_Actors::fetch_by_uri( $remote_actor_url );
		\add_post_meta( $remote_actor->ID, '_activitypub_followed_by', self::$user_id );

		$fetched_urls  = array();
		$track_fetches = function ( $pre, $url ) use ( &$fetched_urls ) {
			$fetched_urls[] = $url;
			return new \WP_Error( 'test', 'Simulated error' );
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $track_fetches, 5, 2 );

		try {
			$activity = array(
				'type'  => 'Create',
				'actor' => array(
					'id'   => $remote_actor_url,
					'type' => 'Person',
				),
				'to'    => array( 'https://other.example.com/user/1' ),
				'cc'    => array( $remote_followers_url ),
			);

			$reflection = new \ReflectionClass( $this->inbox_controller );
			$method     = $reflection->getMethod( 'get_local_recipients' );
			if ( \PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}

			$result = $method->invoke( $this->inbox_controller, $activity );

			$this->assertNotContains(
				$remote_followers_url,
				$fetched_urls,
				'Should resolve followers from cached actor when actor is supplied as an inline object'
			);
			$this->assertContains( self::$user_id, $result, 'Should resolve followers for inline actor object' );
		} finally {
			\delete_option( 'activitypub_actor_mode' );
			\remove_filter( 'activitypub_pre_http_get_remote_object', $track_fetches, 5 );
			\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );
		}
	}

	/**
	 * Test that a cached actor with `followers` stored as an inline object resolves correctly.
	 *
	 * The cached actor JSON may serialize `followers` as `{ "id": "...", "type": "OrderedCollection" }`
	 * rather than a bare string. `get_cached_followers_url()` must normalize this through `object_to_uri()`.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_with_inline_followers_object_in_cache() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$remote_actor_url     = 'https://example.com/actor/inline-followers';
		$remote_followers_url = 'https://example.com/actor/inline-followers/followers';

		// Bypass fetch_by_uri() so we control the exact stored JSON shape (followers as inline object).
		$actor_json = \wp_json_encode(
			array(
				'@context'          => 'https://www.w3.org/ns/activitystreams',
				'id'                => $remote_actor_url,
				'type'              => 'Person',
				'preferredUsername' => 'inlinefollowers',
				'name'              => 'Inline Followers',
				'inbox'             => $remote_actor_url . '/inbox',
				'followers'         => array(
					'id'   => $remote_followers_url,
					'type' => 'OrderedCollection',
				),
			)
		);

		$post_id = \wp_insert_post(
			array(
				'guid'         => $remote_actor_url,
				'post_title'   => 'Inline Followers',
				'post_author'  => 0,
				'post_type'    => \Activitypub\Collection\Remote_Actors::POST_TYPE,
				'post_content' => \wp_slash( $actor_json ),
				'post_status'  => 'publish',
			)
		);
		$this->assertIsInt( $post_id, 'Should create remote actor post' );

		\add_post_meta( $post_id, '_activitypub_followed_by', self::$user_id );

		$fetched_urls  = array();
		$track_fetches = function ( $pre, $url ) use ( &$fetched_urls ) {
			$fetched_urls[] = $url;
			return new \WP_Error( 'test', 'Simulated error' );
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $track_fetches, 5, 2 );

		try {
			$activity = array(
				'type'  => 'Create',
				'actor' => $remote_actor_url,
				'to'    => array( 'https://other.example.com/user/1' ),
				'cc'    => array( $remote_followers_url ),
			);

			$reflection = new \ReflectionClass( $this->inbox_controller );
			$method     = $reflection->getMethod( 'get_local_recipients' );
			if ( \PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}

			$result = $method->invoke( $this->inbox_controller, $activity );

			$this->assertNotContains(
				$remote_followers_url,
				$fetched_urls,
				'Should detect followers URL when stored as an inline object in cached actor JSON'
			);
			$this->assertContains( self::$user_id, $result, 'Should resolve followers when cached followers is an inline object' );
		} finally {
			\delete_option( 'activitypub_actor_mode' );
			\remove_filter( 'activitypub_pre_http_get_remote_object', $track_fetches, 5 );
			\wp_delete_post( $post_id, true );
		}
	}

	/**
	 * Test that the legacy `_activitypub_actor_json` postmeta fallback is honored when post_content is empty.
	 *
	 * Mirrors `Remote_Actors::get_actor()`'s storage fallback so cached actors migrated from older
	 * versions still resolve their followers collection without an HTTP fetch.
	 *
	 * @covers ::get_local_recipients
	 */
	public function test_get_local_recipients_uses_legacy_actor_json_postmeta() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$remote_actor_url     = 'https://example.com/actor/legacy-meta';
		$remote_followers_url = 'https://example.com/actor/legacy-meta/followers';

		// Legacy actor stored its JSON in post meta with empty post_content.
		$actor_json = \wp_json_encode(
			array(
				'@context'          => 'https://www.w3.org/ns/activitystreams',
				'id'                => $remote_actor_url,
				'type'              => 'Person',
				'preferredUsername' => 'legacymeta',
				'name'              => 'Legacy Meta',
				'inbox'             => $remote_actor_url . '/inbox',
				'followers'         => $remote_followers_url,
			)
		);

		$post_id = \wp_insert_post(
			array(
				'guid'         => $remote_actor_url,
				'post_title'   => 'Legacy Meta',
				'post_author'  => 0,
				'post_type'    => \Activitypub\Collection\Remote_Actors::POST_TYPE,
				'post_content' => '',
				'post_status'  => 'publish',
			)
		);
		$this->assertIsInt( $post_id, 'Should create remote actor post' );
		\add_post_meta( $post_id, '_activitypub_actor_json', $actor_json );
		\add_post_meta( $post_id, '_activitypub_followed_by', self::$user_id );

		$fetched_urls  = array();
		$track_fetches = function ( $pre, $url ) use ( &$fetched_urls ) {
			$fetched_urls[] = $url;
			return new \WP_Error( 'test', 'Simulated error' );
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $track_fetches, 5, 2 );

		try {
			$activity = array(
				'type'  => 'Create',
				'actor' => $remote_actor_url,
				'to'    => array( 'https://other.example.com/user/1' ),
				'cc'    => array( $remote_followers_url ),
			);

			$reflection = new \ReflectionClass( $this->inbox_controller );
			$method     = $reflection->getMethod( 'get_local_recipients' );
			if ( \PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}

			$result = $method->invoke( $this->inbox_controller, $activity );

			$this->assertNotContains(
				$remote_followers_url,
				$fetched_urls,
				'Should read followers URL from legacy _activitypub_actor_json postmeta when post_content is empty'
			);
			$this->assertContains( self::$user_id, $result, 'Should resolve followers via legacy postmeta fallback' );
		} finally {
			\delete_option( 'activitypub_actor_mode' );
			\remove_filter( 'activitypub_pre_http_get_remote_object', $track_fetches, 5 );
			\wp_delete_post( $post_id, true );
		}
	}

	/**
	 * The shared inbox must guard the activity id the same way the per-actor inbox does.
	 *
	 * Deliveries here name their own recipients in the addressing, so an activity filed under
	 * another host's id would be the cheapest way to reach many local actors at once.
	 *
	 * @covers ::verify_activity_id
	 */
	public function test_shared_inbox_rejects_activity_id_on_a_foreign_host() {
		$request = new \WP_REST_Request( 'POST', '/activitypub/1.0/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body(
			\wp_json_encode(
				array(
					'id'    => 'https://victim.example/activities/known-id',
					'type'  => 'Create',
					'actor' => 'https://attacker.example/users/mallory',
					'to'    => array( Actors::get_by_id( self::$user_id )->get_id() ),
				)
			)
		);

		$method = new \ReflectionMethod( $this->inbox_controller, 'verify_activity_id' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$result = $method->invoke( $this->inbox_controller, $request );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_activity_id_mismatch', $result->get_error_code() );
	}

	/**
	 * The shared inbox POST route must run the signature checks that carry the id guard.
	 */
	public function test_shared_inbox_post_route_verifies_signature() {
		$routes    = \rest_get_server()->get_routes();
		$callbacks = array();

		foreach ( $routes[ '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' ] as $handler ) {
			if ( empty( $handler['methods']['POST'] ) ) {
				continue;
			}

			// A closure would carry no method name to compare, so record it as-is rather than indexing into it.
			$callback    = $handler['permission_callback'];
			$callbacks[] = \is_array( $callback ) ? $callback[1] : $callback;
		}

		$this->assertSame( array( 'verify_signature' ), $callbacks );
	}

	/**
	 * Every route that takes an actor reads it by its id, as the signature checks do.
	 *
	 * The sanitized value is what the permission callback and the handlers read, so an actor
	 * sent as an object has to become its id, not the url it names. Loops over every route in
	 * the namespace, so a new route with an actor argument is covered as soon as it is added.
	 *
	 * @coversNothing
	 */
	public function test_actor_arguments_are_read_by_their_id() {
		$actor = array(
			'id'   => 'https://remote.example/users/alice',
			'type' => 'Image',
			'url'  => 'https://cdn.example/users/bob',
		);

		$checked = 0;
		foreach ( \rest_get_server()->get_routes( ACTIVITYPUB_REST_NAMESPACE ) as $route => $handlers ) {
			foreach ( $handlers as $handler ) {
				if ( empty( $handler['args']['actor']['sanitize_callback'] ) ) {
					continue;
				}

				$request = new \WP_REST_Request( 'POST', $route );
				$value   = \call_user_func( $handler['args']['actor']['sanitize_callback'], $actor, $request, 'actor' );

				$this->assertSame( 'https://remote.example/users/alice', $value, $route );
				++$checked;
			}
		}

		$this->assertGreaterThan( 0, $checked );
	}
}
