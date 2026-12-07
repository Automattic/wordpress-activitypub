<?php
/**
 * Test file for Activitypub Announce Handler.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Handler;

use Activitypub\Activity\Activity;
use Activitypub\Collection\Actors;
use Activitypub\Collection\Followers;
use Activitypub\Collection\Following;
use Activitypub\Collection\Outbox;
use Activitypub\Collection\Remote_Actors;
use Activitypub\Handler\Announce;
use Activitypub\Model\Blog;
use Activitypub\Moderation;

use function Activitypub\camel_to_snake_case;

/**
 * Test class for Activitypub Announce Handler.
 *
 * @coversDefaultClass \Activitypub\Handler\Announce
 */
class Test_Announce extends \WP_UnitTestCase {

	/**
	 * User ID.
	 *
	 * @var int
	 */
	public $user_id;

	/**
	 * Post ID.
	 *
	 * @var int
	 */
	public $post_id;

	/**
	 * Post permalink.
	 *
	 * @var string
	 */
	public $post_permalink;

	/**
	 * Set up the test.
	 */
	public function set_up() {
		parent::set_up();
		$this->user_id = 1;

		$this->post_id        = \wp_insert_post(
			array(
				'post_author'  => $this->user_id,
				'post_content' => 'test',
				'post_status'  => 'publish',
			)
		);
		$this->post_permalink = \get_permalink( $this->post_id );

		\add_filter( 'pre_get_remote_metadata_by_actor', array( $this, 'get_remote_metadata_by_actor' ), 0, 2 );

		// An announced activity is only handed on to recipients who follow the announcing actor.
		foreach ( array( 'https://booster.example/user', 'https://attacker.test/users/mallory', 'https://example.com/users/bob', 'https://chain.example/users/alice' ) as $actor ) {
			$this->follow( $actor );
		}
	}

	/**
	 * Let the test user follow a remote actor.
	 *
	 * @param string $actor The ID of the remote actor.
	 */
	private function follow( $actor ) {
		$actor_id = Remote_Actors::upsert(
			array(
				'id'                => $actor,
				'type'              => 'Group',
				'inbox'             => \sprintf( '%s/inbox', $actor ),
				'preferredUsername' => 'group',
			)
		);

		\add_post_meta( $actor_id, Following::FOLLOWING_META_KEY, (string) $this->user_id );
	}

	/**
	 * Tear down the test.
	 */
	public function tear_down() {
		\remove_filter( 'pre_get_remote_metadata_by_actor', array( $this, 'get_remote_metadata_by_actor' ) );
		parent::tear_down();
	}

	/**
	 * Get remote metadata by actor.
	 *
	 * @param string $value The value.
	 * @param string $actor The actor.
	 * @return array The metadata.
	 */
	public function get_remote_metadata_by_actor( $value, $actor ) {
		return array(
			'name' => 'Example User',
			'icon' => array(
				'url' => 'https://example.com/icon',
			),
			'url'  => $actor,
			'id'   => 'http://example.org/users/example',
		);
	}

	/**
	 * Create a test object.
	 *
	 * @return array The test object.
	 */
	public static function create_test_object() {
		return array(
			'actor'  => 'https://example.com/user',
			'type'   => 'Announce',
			'id'     => 'https://example.com/id/' . microtime( true ),
			'to'     => array( 'https://example.com/user' ),
			'cc'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => 'https://example.com/post/123',
		);
	}

	/**
	 * Test handle announce.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce() {
		$external_actor = 'https://example.com/users/testuser';

		$object = array(
			'actor'  => $external_actor,
			'type'   => 'Announce',
			'id'     => 'https://example.com/id/' . microtime( true ),
			'to'     => array( $external_actor ),
			'cc'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => $this->post_permalink,
		);

		Announce::handle_announce( $object, $this->user_id );

		$args = array(
			'type'    => 'repost',
			'post_id' => $this->post_id,
		);

		$query  = new \WP_Comment_Query( $args );
		$result = $query->comments;

		$this->assertInstanceOf( 'WP_Comment', $result[0] );
	}

	/**
	 * Test handle announces.
	 *
	 * @covers ::handle_announce
	 *
	 * @dataProvider data_handle_announces
	 *
	 * @param array  $announce  The announce.
	 * @param int    $recursion The recursion.
	 * @param string $message   The message.
	 */
	public function test_handle_announces( $announce, $recursion, $message ) {
		// Set up mock action.
		$inbox_action = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox_action, 'action' ) );

		$activity = Activity::init_from_array( $announce );
		Announce::handle_announce( $announce, $this->user_id, $activity );

		$this->assertEquals( $recursion, $inbox_action->get_call_count(), $message );
	}

	/**
	 * An announced activity that is fetchable from its id and attributed to an
	 * actor on that same host is relayed to the inbox handlers.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce_relays_origin_authentic_activity() {
		$activity_url = 'https://example.com/activities/like-1';
		$fetch        = function ( $pre, $url_or_object ) use ( $activity_url ) {
			if ( $activity_url !== $url_or_object ) {
				return $pre;
			}

			return array(
				'id'     => $activity_url,
				'type'   => 'Like',
				'actor'  => 'https://example.com/user',
				'object' => $this->post_permalink,
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10, 2 );

		$inbox = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox, 'action' ) );

		$announce = array(
			'actor'  => 'https://booster.example/user',
			'type'   => 'Announce',
			'id'     => 'https://booster.example/a/1',
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => $activity_url,
		);
		Announce::handle_announce( $announce, $this->user_id );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10 );

		$this->assertSame( 1, $inbox->get_call_count(), 'An origin-authentic announced activity must be relayed.' );
	}

	/**
	 * An announced activity is relayed on the hook the inbox uses for its type, and only the types groups relay are.
	 *
	 * Loops over every activity type. A new type is not relayed until it is added to the list in the handler.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce_relays_on_the_inbox_hook_name() {
		foreach ( Activity::TYPES as $type ) {
			// An announced Announce is a chain of its own, its relay is not a hook name question.
			if ( 'Announce' === $type ) {
				continue;
			}

			$activity_url = \sprintf( 'https://example.com/activities/%s', $type );
			$fetch        = function ( $pre, $url_or_object ) use ( $activity_url, $type ) {
				if ( $activity_url !== $url_or_object ) {
					return $pre;
				}

				// The inbox only takes a Create with an object that has an id and content.
				$note = array(
					'id'        => 'https://example.com/notes/1',
					'type'      => 'Note',
					'content'   => 'Hello',
					'inReplyTo' => $this->post_permalink,
				);

				return array(
					'id'     => $activity_url,
					'type'   => $type,
					'actor'  => 'https://example.com/user',
					'object' => 'Create' === $type ? $note : $this->post_permalink,
				);
			};
			\add_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10, 2 );

			$hook   = \sprintf( 'activitypub_inbox_%s', camel_to_snake_case( $type ) );
			$typed  = new \MockAction();
			$global = new \MockAction();
			\add_action( $hook, array( $typed, 'action' ), 0 );
			\add_action( 'activitypub_inbox', array( $global, 'action' ), 10, 4 );

			$announce = array(
				'actor'  => 'https://booster.example/user',
				'type'   => 'Announce',
				'id'     => \sprintf( 'https://booster.example/a/%s', $type ),
				'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
				'object' => $activity_url,
			);
			Announce::handle_announce( $announce, $this->user_id );

			\remove_action( $hook, array( $typed, 'action' ), 0 );
			\remove_action( 'activitypub_inbox', array( $global, 'action' ), 10 );
			\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10 );

			$expected = \in_array( $type, array( 'Create', 'Update', 'Delete', 'Like', 'Dislike' ), true ) ? 1 : 0;
			$this->assertSame( $expected, $typed->get_call_count(), \sprintf( 'Announced %s on %s.', $type, $hook ) );
			$this->assertSame( $expected, $global->get_call_count(), \sprintf( 'Announced %s on activitypub_inbox.', $type ) );

			if ( $expected ) {
				$this->assertSame( camel_to_snake_case( $type ), $global->get_args()[0][2], \sprintf( 'The type passed for an announced %s.', $type ) );
			}
		}
	}

	/**
	 * An announced Create is stored and handled like one delivered to the inbox.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce_hands_a_create_to_its_handler() {
		$activity_url = 'https://example.com/activities/create-1';
		$fetch        = function ( $pre, $url_or_object ) use ( $activity_url ) {
			if ( $activity_url !== $url_or_object ) {
				return $pre;
			}

			return array(
				'id'     => $activity_url,
				'type'   => 'Create',
				'actor'  => 'https://example.com/user',
				'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
				'object' => array(
					'id'        => 'https://example.com/notes/2',
					'type'      => 'Note',
					'content'   => 'A reply through a group',
					'inReplyTo' => $this->post_permalink,
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10, 2 );

		$handled = new \MockAction();
		\add_action( 'activitypub_handled_inbox_create', array( $handled, 'action' ) );

		$announce = array(
			'actor'  => 'https://booster.example/user',
			'type'   => 'Announce',
			'id'     => 'https://booster.example/a/create-1',
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => $activity_url,
		);
		Announce::handle_announce( $announce, $this->user_id );

		// The personal inbox stores the activity and hands it to the handlers from a scheduled event.
		$this->assertNotFalse( \wp_next_scheduled( 'activitypub_inbox_create_item', array( $activity_url ) ) );
		\do_action( 'activitypub_inbox_create_item', $activity_url );

		\remove_action( 'activitypub_handled_inbox_create', array( $handled, 'action' ) );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10 );

		$this->assertSame( 1, $handled->get_call_count() );
		$this->assertCount( 1, \get_comments( array( 'post_id' => $this->post_id ) ), 'The reply is stored as a comment.' );
	}

	/**
	 * An announced activity is not handed on to a recipient who does not follow the announcing actor.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce_only_relays_for_followers_of_the_announcer() {
		$activity_url = 'https://example.com/activities/like-unfollowed';
		$fetch        = function ( $pre, $url_or_object ) use ( $activity_url ) {
			if ( $activity_url !== $url_or_object ) {
				return $pre;
			}

			return array(
				'id'     => $activity_url,
				'type'   => 'Like',
				'actor'  => 'https://example.com/user',
				'object' => $this->post_permalink,
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10, 2 );

		$inbox = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox, 'action' ) );

		$announce = array(
			'actor'  => 'https://unfollowed.example/user',
			'type'   => 'Announce',
			'id'     => 'https://unfollowed.example/a/like-1',
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => $activity_url,
		);
		Announce::handle_announce( $announce, $this->user_id );
		$this->assertSame( 0, $inbox->get_call_count(), 'Nothing is handed on for an actor the recipient does not follow.' );

		$this->follow( 'https://unfollowed.example/user' );
		Announce::handle_announce( $announce, $this->user_id );

		\remove_action( 'activitypub_inbox', array( $inbox, 'action' ) );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10 );

		$this->assertSame( 1, $inbox->get_call_count(), 'The same activity is handed on once the recipient follows the actor.' );
	}

	/**
	 * An announced Undo is not relayed, whatever it undoes.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce_does_not_relay_an_undo() {
		foreach ( array( 'Like', 'Dislike', 'Follow', 'Block' ) as $type ) {
			$activity_url = \sprintf( 'https://example.com/activities/undo-%s', $type );
			$fetch        = function ( $pre, $url_or_object ) use ( $activity_url, $type ) {
				if ( $activity_url !== $url_or_object ) {
					return $pre;
				}

				return array(
					'id'     => $activity_url,
					'type'   => 'Undo',
					'actor'  => 'https://example.com/user',
					'object' => array(
						'id'     => \sprintf( 'https://example.com/activities/%s', $type ),
						'type'   => $type,
						'actor'  => 'https://example.com/user',
						'object' => $this->post_permalink,
					),
				);
			};
			\add_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10, 2 );

			$inbox = new \MockAction();
			\add_action( 'activitypub_inbox_undo', array( $inbox, 'action' ), 0 );

			$announce = array(
				'actor'  => 'https://booster.example/user',
				'type'   => 'Announce',
				'id'     => \sprintf( 'https://booster.example/a/undo-%s', $type ),
				'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
				'object' => $activity_url,
			);
			Announce::handle_announce( $announce, $this->user_id );

			\remove_action( 'activitypub_inbox_undo', array( $inbox, 'action' ), 0 );
			\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10 );

			$this->assertSame( 0, $inbox->get_call_count(), \sprintf( 'Announced Undo of a %s.', $type ) );
		}
	}

	/**
	 * An announced Follow, served by its actor's own server, neither adds a follower nor answers it.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce_of_a_follow_changes_nothing() {
		$follower     = 'https://example.com/users/follower';
		$activity_url = 'https://example.com/activities/follow-1';
		$profile      = array(
			'id'                => $follower,
			'type'              => 'Person',
			'preferredUsername' => 'follower',
			'inbox'             => 'https://example.com/users/follower/inbox',
		);
		$metadata     = static function ( $pre, $actor ) use ( $follower, $profile ) {
			return $follower === $actor ? $profile : $pre;
		};
		$fetch        = function ( $pre, $url_or_object ) use ( $follower, $profile, $activity_url ) {
			if ( $follower === $url_or_object ) {
				return $profile;
			}

			if ( $activity_url !== $url_or_object ) {
				return $pre;
			}

			return array(
				'id'     => $activity_url,
				'type'   => 'Follow',
				'actor'  => $follower,
				'object' => Actors::get_by_id( $this->user_id )->get_id(),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10, 2 );
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata, 10, 2 );

		$outbox = static function () {
			return \get_posts(
				array(
					'post_type'   => Outbox::POST_TYPE,
					'post_status' => 'any',
					'fields'      => 'ids',
					'numberposts' => -1,
				)
			);
		};

		$followers_before = Followers::count( $this->user_id );
		$outbox_before    = $outbox();

		$announce = array(
			'actor'  => 'https://booster.example/user',
			'type'   => 'Announce',
			'id'     => 'https://booster.example/a/follow-1',
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => $activity_url,
		);
		Announce::handle_announce( $announce, $this->user_id );

		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata, 10 );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10 );

		$this->assertSame( $followers_before, Followers::count( $this->user_id ), 'An announced Follow must not add a follower.' );
		$this->assertSame( $outbox_before, $outbox(), 'An announced Follow must not be answered.' );
	}

	/**
	 * An announced activity from an actor the post owner blocked is not relayed.
	 *
	 * The inbox checks blocks against the Announce, so an unblocked booster must not carry a
	 * blocked actor's Like past the owner's block.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce_does_not_relay_owner_blocked_activity() {
		$activity_url = 'https://example.com/activities/like-1';
		$fetch        = function ( $pre, $url_or_object ) use ( $activity_url ) {
			if ( 'https://example.com/user' === $url_or_object ) {
				return array(
					'id'                => 'https://example.com/user',
					'type'              => 'Person',
					'preferredUsername' => 'user',
					'inbox'             => 'https://example.com/user/inbox',
				);
			}

			if ( $activity_url !== $url_or_object ) {
				return $pre;
			}

			return array(
				'id'     => $activity_url,
				'type'   => 'Like',
				'actor'  => 'https://example.com/user',
				'object' => $this->post_permalink,
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10, 2 );
		$this->assertTrue( Moderation::add_user_block( $this->user_id, Moderation::TYPE_ACTOR, 'https://example.com/user' ) );

		$inbox = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox, 'action' ) );

		$announce = array(
			'actor'  => 'https://booster.example/user',
			'type'   => 'Announce',
			'id'     => 'https://booster.example/a/1',
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => $activity_url,
		);
		Announce::handle_announce( $announce, $this->user_id );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10 );

		$this->assertSame( 0, $inbox->get_call_count(), 'A Like the post owner blocked must not be relayed.' );
	}

	/**
	 * An announced activity is not relayed to a recipient who blocked its actor.
	 *
	 * The inbox checked the recipient's blocks against the booster, not against the actor whose
	 * activity the Announce carries.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce_does_not_relay_to_recipient_who_blocked_actor() {
		$activity_url = 'https://example.com/activities/like-2';
		$fetch        = function ( $pre, $url_or_object ) use ( $activity_url ) {
			if ( 'https://example.com/user' === $url_or_object ) {
				return array(
					'id'                => 'https://example.com/user',
					'type'              => 'Person',
					'preferredUsername' => 'user',
					'inbox'             => 'https://example.com/user/inbox',
				);
			}

			if ( $activity_url !== $url_or_object ) {
				return $pre;
			}

			// A remote target, so no content owner decides and only the recipient's block applies.
			return array(
				'id'     => $activity_url,
				'type'   => 'Like',
				'actor'  => 'https://example.com/user',
				'object' => 'https://elsewhere.example/post/1',
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10, 2 );
		$this->assertTrue( Moderation::add_user_block( $this->user_id, Moderation::TYPE_ACTOR, 'https://example.com/user' ) );

		$inbox = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox, 'action' ) );

		$announce = array(
			'actor'  => 'https://booster.example/user',
			'type'   => 'Announce',
			'id'     => 'https://booster.example/a/2',
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => $activity_url,
		);
		Announce::handle_announce( $announce, $this->user_id );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10 );

		$this->assertSame( 0, $inbox->get_call_count(), 'An activity from an actor the recipient blocked must not be relayed to them.' );
	}

	/**
	 * An announced activity that declares no id, or an empty one, is not relayed.
	 *
	 * An activity sent between servers has to have an id, and the inbox stores it under that id.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce_does_not_relay_activity_without_id() {
		foreach ( array( array(), array( 'id' => '' ) ) as $index => $id ) {
			$activity_url = \sprintf( 'https://example.com/activities/idless-%d', $index );
			$fetch        = function ( $pre, $url_or_object ) use ( $activity_url, $id ) {
				if ( $activity_url !== $url_or_object ) {
					return $pre;
				}

				return \array_merge(
					$id,
					array(
						'type'   => 'Like',
						'actor'  => 'https://example.com/user',
						'object' => $this->post_permalink,
					)
				);
			};
			\add_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10, 2 );

			$inbox = new \MockAction();
			\add_action( 'activitypub_inbox', array( $inbox, 'action' ) );

			$announce = array(
				'actor'  => 'https://booster.example/user',
				'type'   => 'Announce',
				'id'     => \sprintf( 'https://booster.example/a/idless-%d', $index ),
				'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
				'object' => $activity_url,
			);
			Announce::handle_announce( $announce, $this->user_id );

			\remove_action( 'activitypub_inbox', array( $inbox, 'action' ) );
			\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10 );

			$this->assertSame( 0, $inbox->get_call_count() );
		}
	}

	/**
	 * An announced activity whose own id is on a different host than the actor is not relayed.
	 *
	 * `Http::get_remote_object()` may return a document re-fetched from the id it declares, so the
	 * URL that was requested is not always the host that served the answer. The document's own id
	 * is, and an authentic activity always shares a host with its actor.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce_rejects_activity_whose_id_host_differs_from_actor() {
		$activity_url = 'https://example.com/activities/like-2';
		$fetch        = function ( $pre, $url_or_object ) use ( $activity_url ) {
			if ( $activity_url !== $url_or_object ) {
				return $pre;
			}

			// Requested from example.com, but the document belongs to attacker.test.
			return array(
				'id'     => 'https://attacker.test/activities/like-2',
				'type'   => 'Like',
				'actor'  => 'https://example.com/user',
				'object' => $this->post_permalink,
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10, 2 );

		$inbox = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox, 'action' ) );

		$announce = array(
			'actor'  => 'https://booster.example/user',
			'type'   => 'Announce',
			'id'     => 'https://booster.example/a/2',
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => $activity_url,
		);
		Announce::handle_announce( $announce, $this->user_id );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10 );

		$this->assertSame( 0, $inbox->get_call_count(), 'An activity whose id host differs from its actor must not be relayed.' );
	}

	/**
	 * An announced activity whose actor is on a different host than the origin it
	 * was fetched from is a forgery and must not be relayed, regardless of type.
	 * This is the core fix for the nested Announce -> Undo/Delete authority bypass.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce_rejects_cross_origin_activity() {
		$activity_url = 'https://attacker.test/activities/undo-1';
		$fetch        = function ( $pre, $url_or_object ) use ( $activity_url ) {
			if ( $activity_url !== $url_or_object ) {
				return $pre;
			}

			// Served by attacker.test but claims a victim actor on another host.
			return array(
				'id'     => $activity_url,
				'type'   => 'Like',
				'actor'  => 'https://victim.test/users/carol',
				'object' => 'https://victim.test/acts/reply-1',
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10, 2 );

		$inbox = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox, 'action' ) );

		$announce = array(
			'actor'  => 'https://attacker.test/users/mallory',
			'type'   => 'Announce',
			'id'     => 'https://attacker.test/a/1',
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => $activity_url,
		);
		Announce::handle_announce( $announce, $this->user_id );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10 );

		$this->assertSame( 0, $inbox->get_call_count(), 'A cross-origin (forged) announced activity must not be relayed.' );
	}

	/**
	 * The relay forbids redirects for the fetch of the announced activity, also when the
	 * announced URL carries a fragment.
	 *
	 * `Proxy::get()` strips the fragment before it fetches, so the guard has to recognize the
	 * request by the same normalized URL, or a redirect would be followed and the host check
	 * below would still see the trusted host.
	 *
	 * @dataProvider announced_url_provider
	 *
	 * @covers ::handle_announce
	 *
	 * @param string $object_url The URL the Announce names.
	 * @param string $message    Assertion message.
	 */
	public function test_handle_announce_forbids_redirects_for_the_announced_activity( $object_url, $message ) {
		$fetched  = 'https://example.com/activities/undo-1';
		$captured = array();

		$capture = function ( $args, $url ) use ( &$captured ) {
			$captured[ $url ] = $args['redirection'] ?? null;

			return $args;
		};
		$serve   = function ( $pre, $args, $url ) use ( $fetched ) {
			if ( $fetched !== $url ) {
				return $pre;
			}

			return array(
				'response' => array( 'code' => 200 ),
				'headers'  => array( 'content-type' => 'application/activity+json' ),
				'body'     => \wp_json_encode(
					array(
						'id'     => $fetched,
						'type'   => 'Undo',
						'actor'  => 'https://example.com/users/bob',
						'object' => 'https://example.com/acts/reply-1',
					)
				),
			);
		};

		\add_filter( 'http_request_args', $capture, 99, 2 );
		\add_filter( 'pre_http_request', $serve, 10, 3 );

		$announce = array(
			'actor'  => 'https://example.com/users/bob',
			'type'   => 'Announce',
			'id'     => 'https://example.com/a/1',
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => $object_url,
		);
		Announce::handle_announce( $announce, $this->user_id );

		\remove_filter( 'pre_http_request', $serve, 10 );
		\remove_filter( 'http_request_args', $capture, 99 );

		$this->assertSame( 0, $captured[ $fetched ] ?? null, $message );
	}

	/**
	 * An announced URL that hides its authority behind `user@host` is not fetched at all.
	 *
	 * RFC 9110 asks a recipient to treat userinfo in an http(s) URI as an error, so the proxy
	 * refuses the identifier instead of cleaning it up into a URL the sender never sent.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce_refuses_an_announced_url_with_userinfo() {
		$requested = array();
		$watch     = function ( $pre, $args, $url ) use ( &$requested ) {
			$requested[] = $url;

			return $pre;
		};
		\add_filter( 'pre_http_request', $watch, 10, 3 );

		$inbox = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox, 'action' ) );

		$announce = array(
			'actor'  => 'https://example.com/users/bob',
			'type'   => 'Announce',
			'id'     => 'https://example.com/a/1',
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => 'https://anything@example.com/activities/undo-1',
		);
		Announce::handle_announce( $announce, $this->user_id );

		\remove_filter( 'pre_http_request', $watch, 10 );

		$this->assertSame( array(), $requested, 'An identifier with userinfo is never requested.' );
		$this->assertSame( 0, $inbox->get_call_count(), 'Nothing is relayed for it.' );
	}

	/**
	 * URL spellings the announced activity may arrive as.
	 *
	 * @return array[]
	 */
	public function announced_url_provider() {
		return array(
			'plain'    => array( 'https://example.com/activities/undo-1', 'A plain URL is fetched without redirects.' ),
			'fragment' => array( 'https://example.com/activities/undo-1#x', 'A fragment must not lift the redirect ban.' ),
		);
	}

	/**
	 * A Like naming an actor on another host, embedded inline in the
	 * Announce, must never be dispatched from that inline copy. It is resolved from
	 * its id, and an unfetchable / unverifiable activity is dropped.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce_does_not_relay_embedded_activity() {
		$like_id = 'https://attacker.test/acts/like-2';
		$fetch   = function ( $pre, $url_or_object ) use ( $like_id ) {
			if ( $like_id !== $url_or_object ) {
				return $pre;
			}

			// The inline Like is not served at its id (transient activity).
			return new \WP_Error( 'http_request_failed', 'not found' );
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10, 2 );

		$inbox = new \MockAction();
		\add_action( 'activitypub_inbox_like', array( $inbox, 'action' ) );

		$announce = array(
			'actor'  => 'https://attacker.test/users/mallory',
			'type'   => 'Announce',
			'id'     => 'https://attacker.test/a/2',
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => array(
				'type'   => 'Like',
				'id'     => $like_id,
				'actor'  => 'https://victim.test/users/carol',
				'object' => 'https://victim.test/acts/reply-2',
			),
		);
		Announce::handle_announce( $announce, $this->user_id );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10 );

		$this->assertSame( 0, $inbox->get_call_count(), 'An embedded inner activity must not be dispatched from its inline copy.' );
	}

	/**
	 * An announced Announce is not fetched further or handed on.
	 *
	 * A chain of Announces, each pointing at the next, goes through the registered Announce
	 * handler. Only the first one is fetched, and nothing is relayed.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce_does_not_relay_an_announce() {
		$fetched = array();
		$fetch   = function ( $pre, $url_or_object ) use ( &$fetched ) {
			$prefix = 'https://chain.example/announces/';

			if ( ! \is_string( $url_or_object ) || 0 !== \strpos( $url_or_object, $prefix ) ) {
				return $pre;
			}

			$fetched[] = $url_or_object;
			$level     = (int) \substr( $url_or_object, \strlen( $prefix ) );

			// Ends the chain, so a missing bound fails the assertions below instead of the run.
			if ( $level > 10 ) {
				return new \WP_Error( 'http_request_failed', 'not found' );
			}

			return array(
				'id'     => $url_or_object,
				'type'   => 'Announce',
				'actor'  => 'https://chain.example/users/alice',
				'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
				'object' => \sprintf( '%s%d', $prefix, $level + 1 ),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10, 2 );

		$inbox = new \MockAction();
		\add_action( 'activitypub_inbox', array( $inbox, 'action' ) );

		$announce = array(
			'actor'  => 'https://booster.example/user',
			'type'   => 'Announce',
			'id'     => 'https://booster.example/a/1',
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => 'https://chain.example/announces/1',
		);
		\do_action( 'activitypub_inbox_announce', $announce, array( $this->user_id ), Activity::init_from_array( $announce ) );

		\remove_action( 'activitypub_inbox', array( $inbox, 'action' ) );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10 );

		$this->assertSame( array( 'https://chain.example/announces/1' ), $fetched, 'Only the announced Announce may be fetched.' );
		$this->assertSame( 0, $inbox->get_call_count(), 'An announced Announce must not be relayed.' );
	}

	/**
	 * Test maybe save announce.
	 *
	 * @covers ::maybe_save_announce
	 */
	public function test_maybe_save_announce() {
		$external_actor = 'https://example.com/users/testuser';

		$activity = array(
			'actor'  => $external_actor,
			'type'   => 'Announce',
			'id'     => 'https://example.com/id/' . microtime( true ),
			'to'     => array( $external_actor ),
			'object' => $this->post_permalink,
		);

		// Set up mock action.
		$inbox_action = new \MockAction();
		\add_action( 'activitypub_handled_announce', array( $inbox_action, 'action' ) );

		Announce::maybe_save_announce( $activity, $this->user_id );
		Announce::maybe_save_announce( $activity, $this->user_id );

		$activity['id'] = 'https://example.com/id/' . microtime( true );
		Announce::maybe_save_announce( $activity, $this->user_id );

		$this->assertEquals( 2, $inbox_action->get_call_count() );
	}

	/**
	 * Data provider for test_handle_announces.
	 *
	 * @return array The data provider.
	 */
	public static function data_handle_announces() {
		return array(
			array(
				'announce'  => self::create_test_object(),
				'recursion' => 0,
				'message'   => 'Simple Announce of an URL.',
			),
			array(
				'announce'  => array(
					'actor'  => 'https://example.com/user',
					'type'   => 'Announce',
					'id'     => 'https://example.com/id/' . microtime( true ),
					'to'     => array( 'https://example.com/user' ),
					'object' => array(
						'actor'   => 'https://example.com/user',
						'type'    => 'Note',
						'id'      => 'https://example.com/post/123',
						'to'      => array( 'https://example.com/user' ),
						'content' => 'text',
					),
				),
				'recursion' => 0,
				'message'   => 'Announce of a Note-Object.',
			),
			array(
				'announce'  => array(
					'actor'  => 'https://example.com/user',
					'type'   => 'Announce',
					'id'     => 'https://example.com/id/' . microtime( true ),
					'to'     => array( 'https://example.com/user' ),
					'object' => self::create_test_object(),
				),
				'recursion' => 0,
				'message'   => 'Embedded inner activity is not relayed without an origin-authenticated fetch.',
			),
		);
	}

	/**
	 * Test that announces from the blog actor are ignored.
	 *
	 * @covers ::handle_announce
	 */
	public function test_ignore_blog_actor_announce() {
		$blog     = new Blog();
		$blog_url = $blog->get_id();

		$object = array(
			'actor'  => $blog_url,
			'type'   => 'Announce',
			'id'     => 'https://example.com/id/' . microtime( true ),
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'cc'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => $this->post_permalink,
		);

		// Set up mock action to track whether the announce is handled (should be ignored).
		$handled_action = new \MockAction();
		\add_action( 'activitypub_handled_announce', array( $handled_action, 'action' ) );

		// Call with blog actor as sender - should be ignored.
		Announce::handle_announce( $object, $this->user_id );

		// Verify the announce was NOT handled.
		$this->assertEquals( 0, $handled_action->get_call_count() );

		// Verify no comment was created.
		$args = array(
			'type'    => 'repost',
			'post_id' => $this->post_id,
		);

		$query  = new \WP_Comment_Query( $args );
		$result = $query->comments;

		$this->assertEmpty( $result );

		\remove_action( 'activitypub_handled_announce', array( $handled_action, 'action' ) );
	}

	/**
	 * Test that announces from external actors are not ignored.
	 *
	 * @covers ::handle_announce
	 */
	public function test_external_actor_announce_not_ignored() {
		$external_actor = 'https://external.example.com/users/someone';

		$object = array(
			'actor'  => $external_actor,
			'type'   => 'Announce',
			'id'     => 'https://external.example.com/id/' . microtime( true ),
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'cc'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => $this->post_permalink,
		);

		// Set up mock action to verify the announce is handled.
		$handled_action = new \MockAction();
		\add_action( 'activitypub_handled_announce', array( $handled_action, 'action' ) );

		// Call with external actor - should be processed.
		Announce::handle_announce( $object, $this->user_id );

		// Verify the announce WAS handled.
		$this->assertEquals( 1, $handled_action->get_call_count() );

		// Verify comment was created.
		$args = array(
			'type'    => 'repost',
			'post_id' => $this->post_id,
		);

		$query  = new \WP_Comment_Query( $args );
		$result = $query->comments;

		$this->assertNotEmpty( $result );
		$this->assertInstanceOf( 'WP_Comment', $result[0] );

		\remove_action( 'activitypub_handled_announce', array( $handled_action, 'action' ) );
	}

	/**
	 * Test that announces from same domain but different actor are not ignored.
	 *
	 * @covers ::handle_announce
	 */
	public function test_same_domain_different_actor_not_ignored() {
		// Get a regular user actor URL (not the blog actor).
		$user_url = \get_author_posts_url( $this->user_id );

		$object = array(
			'actor'  => $user_url,
			'type'   => 'Announce',
			'id'     => \home_url( '/activity/' . microtime( true ) ),
			'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'cc'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => $this->post_permalink,
		);

		// Set up mock action to verify the announce is handled.
		$handled_action = new \MockAction();
		\add_action( 'activitypub_handled_announce', array( $handled_action, 'action' ) );

		// Call with same domain but user actor - should be processed.
		Announce::handle_announce( $object, $this->user_id );

		// Verify the announce WAS handled.
		$this->assertEquals( 1, $handled_action->get_call_count() );

		// Verify comment was created.
		$args = array(
			'type'    => 'repost',
			'post_id' => $this->post_id,
		);

		$query  = new \WP_Comment_Query( $args );
		$result = $query->comments;

		$this->assertNotEmpty( $result );
		$this->assertInstanceOf( 'WP_Comment', $result[0] );

		\remove_action( 'activitypub_handled_announce', array( $handled_action, 'action' ) );
	}

	/**
	 * An announced activity is handed on only with a string id, and with its actor read as an id, like at the inbox.
	 *
	 * @covers ::handle_announce
	 */
	public function test_handle_announce_relays_only_values_of_the_expected_type() {
		$activity_url = 'https://example.com/activities/types-1';
		$documents    = array(
			array(
				'id'     => array( $activity_url ),
				'type'   => 'Like',
				'actor'  => 'https://example.com/user',
				'object' => $this->post_permalink,
			),
			array(
				'id'     => $activity_url,
				'type'   => 'Like',
				'actor'  => array(
					'id'   => 'https://example.com/user',
					'type' => 'Person',
				),
				'object' => $this->post_permalink,
			),
		);

		$actors = array();
		$inbox  = static function ( $data ) use ( &$actors ) {
			$actors[] = $data['actor'];
		};
		\add_action( 'activitypub_inbox', $inbox );

		foreach ( $documents as $document ) {
			$fetch = static function ( $pre, $url_or_object ) use ( $activity_url, $document ) {
				return $activity_url === $url_or_object ? $document : $pre;
			};
			\add_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10, 2 );

			$announce = array(
				'actor'  => 'https://booster.example/user',
				'type'   => 'Announce',
				'id'     => 'https://booster.example/a/types',
				'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
				'object' => $activity_url,
			);
			Announce::handle_announce( $announce, $this->user_id, Activity::init_from_array( $announce ) );

			\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10 );
		}

		\remove_action( 'activitypub_inbox', $inbox );

		// Only the second document is handed on, with the actor as its id.
		$this->assertSame( array( 'https://example.com/user' ), $actors );
	}
}
