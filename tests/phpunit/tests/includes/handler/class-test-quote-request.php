<?php
/**
 * Test file for Quote Request handler.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Handler;

use Activitypub\Activity\Activity;
use Activitypub\Collection\Actors;
use Activitypub\Collection\Followers;
use Activitypub\Collection\Inbox;
use Activitypub\Collection\Outbox;
use Activitypub\Handler\Quote_Request;
use Activitypub\Tests\ActivityPub_Outbox_TestCase;
use Activitypub\Tests\Uri_Test_Cases;

use function Activitypub\is_activity_public;

/**
 * Test class for Quote Request Handler.
 *
 * @coversDefaultClass \Activitypub\Handler\Quote_Request
 */
class Test_Quote_Request extends ActivityPub_Outbox_TestCase {
	use Uri_Test_Cases;

	/**
	 * Test post ID.
	 *
	 * @var int
	 */
	protected static $post_id;

	/**
	 * Test remote actor.
	 *
	 * @var object
	 */
	protected static $remote_actor;

	/**
	 * Set up the test case.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		// Mock remote actor.
		self::$remote_actor = (object) array(
			'ID'       => 999,
			'user_url' => 'https://remote.example.com/users/remote_user',
		);
	}

	/**
	 * Set up each test.
	 */
	public function set_up() {
		parent::set_up();

		// Create a fresh post for each test since parent::tear_down() deletes all posts.
		self::$post_id = self::factory()->post->create(
			array(
				'post_author'  => self::$user_id,
				'post_content' => 'Test post content',
				'post_title'   => 'Test Post',
				'post_status'  => 'publish',
			)
		);

		// Initialize the Quote Request handler.
		Quote_Request::init();

		// The quote post of the sample request belongs to the requesting actor.
		\add_filter( 'activitypub_pre_http_get_remote_object', array( self::class, 'mock_instrument' ), 10, 2 );
	}

	/**
	 * Serve the quote posts used in these tests.
	 *
	 * @param mixed  $pre The pre-filtered value.
	 * @param string $id  The requested ID.
	 *
	 * @return mixed The quote post, or the pre-filtered value for other IDs.
	 */
	public static function mock_instrument( $pre, $id ) {
		// An alias that resolves to the requesting actor's own post.
		if ( 'https://remote.example.com/posts/alias' === $id ) {
			return self::mock_instrument( $pre, 'https://remote.example.com/posts/456' );
		}

		// The requesting actor's own post, requested with a trailing slash.
		if ( 'https://remote.example.com/posts/456/' === $id ) {
			return self::mock_instrument( $pre, 'https://remote.example.com/posts/456' );
		}

		// A video, whose `url` is its watch page rather than its id.
		if ( 'https://remote.example.com/videos/1' === $id ) {
			return array(
				'id'           => $id,
				'type'         => 'Video',
				'url'          => 'https://remote.example.com/w/1',
				'attributedTo' => 'https://remote.example.com/users/remote_user',
			);
		}

		$authors = array(
			'https://remote.example.com/posts/456'  => 'https://remote.example.com/users/remote_user',
			'https://remote.example.com/posts/b'    => 'https://remote.example.com/users/b',
			'https://remote.example.com/posts/gone' => 410,
			'https://remote.example.com/posts/none' => 404,
			'https://remote.example.com/posts/down' => 503,
			'https://remote.example.com/posts/slow' => 0,
		);

		if ( ! \array_key_exists( $id, $authors ) ) {
			return $pre;
		}

		if ( \is_int( $authors[ $id ] ) ) {
			// A network error, like a timeout, carries no status.
			return new \WP_Error( 'activitypub_http_error', 'Error', $authors[ $id ] ? array( 'status' => $authors[ $id ] ) : null );
		}

		return array(
			'id'           => $id,
			'type'         => 'Note',
			'attributedTo' => $authors[ $id ],
		);
	}

	/**
	 * A quote is only approved for the requesting actor's own post.
	 *
	 * The instrument only has to share the actor's host to pass validation, so another account on
	 * that host could otherwise get an approval for a post that is not theirs.
	 *
	 * @dataProvider instrument_owner_data
	 * @covers ::handle_quote_request
	 *
	 * @param string      $instrument The quote post.
	 * @param string|null $expected   The expected response type, or null for no answer.
	 */
	public function test_handle_quote_request_requires_instrument_owner( $instrument, $expected ) {
		$activity               = $this->create_quote_request_activity();
		$activity['instrument'] = $instrument;

		Quote_Request::handle_quote_request( $activity, self::$user_id );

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
			$this->assertEmpty( $outbox, 'A quote post that cannot be fetched is not answered.' );
			return;
		}

		$this->assertCount( 1, $outbox );
		$this->assertSame( $expected, \json_decode( $outbox[0]->post_content, true )['type'] );

		$quoted_by = \get_post_meta( self::$post_id, '_activitypub_quoted_by', false );
		if ( 'Accept' === $expected ) {
			$this->assertSame( array( $instrument ), $quoted_by );
		} else {
			$this->assertEmpty( $quoted_by );
		}
	}

	/**
	 * A request in another actor's inbox did not ask the post author, so that actor declines it.
	 *
	 * @covers ::handle_quote_request
	 */
	public function test_handle_quote_request_rejects_request_not_sent_to_author() {
		$recipient = self::factory()->user->create( array( 'role' => 'author' ) );

		Quote_Request::handle_quote_request( $this->create_quote_request_activity(), $recipient, null, Inbox::CONTEXT_INBOX );

		$outbox = $this->get_quote_responses();
		$this->assertCount( 1, $outbox );
		$this->assertSame( 'Reject', \json_decode( $outbox[0]->post_content, true )['type'] );
		$this->assertSame( $recipient, (int) $outbox[0]->post_author );
		$this->assertEmpty( \get_post_meta( self::$post_id, '_activitypub_quoted_by', false ) );
	}

	/**
	 * The shared inbox runs the handler once per recipient; only the author answers.
	 *
	 * @covers ::handle_quote_request
	 */
	public function test_handle_quote_request_shared_inbox_answers_once() {
		$recipient = self::factory()->user->create( array( 'role' => 'author' ) );
		$activity  = $this->create_quote_request_activity();

		\do_action( 'activitypub_inbox_quote_request', $activity, $recipient, null, Inbox::CONTEXT_SHARED_INBOX );
		\do_action( 'activitypub_inbox_quote_request', $activity, self::$user_id, null, Inbox::CONTEXT_SHARED_INBOX );

		$outbox = $this->get_quote_responses();
		$this->assertCount( 1, $outbox );
		$this->assertSame( 'Accept', \json_decode( $outbox[0]->post_content, true )['type'] );
		$this->assertSame( self::$user_id, (int) $outbox[0]->post_author );
	}

	/**
	 * In blog mode the blog answers for the author's post, so a request in its inbox is accepted.
	 *
	 * @covers ::handle_quote_request
	 */
	public function test_handle_quote_request_accepts_request_to_blog_for_author() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_BLOG_MODE );

		Quote_Request::handle_quote_request( $this->create_quote_request_activity(), Actors::BLOG_USER_ID );

		$outbox = $this->get_quote_responses();
		$this->assertCount( 1, $outbox );
		$this->assertSame( 'Accept', \json_decode( $outbox[0]->post_content, true )['type'] );
		$this->assertSame( Actors::BLOG_USER_ID, (int) $outbox[0]->post_author );

		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * The quoted post is found by the object's id, as the block check finds it, not by its url.
	 *
	 * @covers ::handle_quote_request
	 */
	public function test_handle_quote_request_finds_the_post_by_its_id() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_BLOG_MODE );
		$other_id = self::factory()->post->create();

		$activity           = $this->create_quote_request_activity();
		$activity['object'] = array(
			'id'   => \get_permalink( self::$post_id ),
			'type' => 'Image',
			'url'  => \get_permalink( $other_id ),
		);

		Quote_Request::handle_quote_request( $activity, Actors::BLOG_USER_ID );

		$this->assertNotEmpty( \get_post_meta( self::$post_id, '_activitypub_quoted_by', false ) );
		$this->assertEmpty( \get_post_meta( $other_id, '_activitypub_quoted_by', false ) );

		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * A post that is not public is answered like a post that does not exist.
	 *
	 * The request goes to the post's author, with a policy that accepts anyone, so only the
	 * visibility of the post decides. A published post is the control case and is accepted.
	 *
	 * @dataProvider non_public_post_data
	 * @covers ::handle_quote_request
	 *
	 * @param array  $post_args Arguments for the quoted post.
	 * @param array  $post_meta Meta for the quoted post.
	 * @param string $expected  The type of the answer.
	 */
	public function test_handle_quote_request_rejects_non_public_post( $post_args, $post_meta, $expected ) {
		\update_option( 'activitypub_default_quote_policy', ACTIVITYPUB_INTERACTION_POLICY_ANYONE );

		$post_id = self::factory()->post->create(
			\array_merge(
				array(
					'post_author' => self::$user_id,
					'post_status' => 'publish',
					'meta_input'  => $post_meta,
				),
				$post_args
			)
		);

		$activity           = $this->create_quote_request_activity();
		$activity['object'] = \add_query_arg( 'p', $post_id, \home_url( '/' ) );

		Quote_Request::handle_quote_request( $activity, self::$user_id, null, Inbox::CONTEXT_INBOX );

		\delete_option( 'activitypub_default_quote_policy' );

		$outbox = $this->get_quote_responses();
		$this->assertCount( 1, $outbox );
		$this->assertSame( $expected, \json_decode( $outbox[0]->post_content, true )['type'] );

		if ( 'Reject' === $expected ) {
			$this->assertEmpty( \get_post_meta( $post_id, '_activitypub_quoted_by', false ) );
		}
	}

	/**
	 * Posts that are not public, and a published post as the control case.
	 *
	 * @return array[] Post arguments, post meta and the type of the answer.
	 */
	public function non_public_post_data() {
		return array(
			'published'          => array( array(), array(), 'Accept' ),
			'draft'              => array( array( 'post_status' => 'draft' ), array(), 'Reject' ),
			'pending'            => array( array( 'post_status' => 'pending' ), array(), 'Reject' ),
			'scheduled'          => array(
				array(
					'post_status' => 'future',
					'post_date'   => \gmdate( 'Y-m-d H:i:s', \time() + DAY_IN_SECONDS ),
				),
				array(),
				'Reject',
			),
			'private'            => array( array( 'post_status' => 'private' ), array(), 'Reject' ),
			'trashed'            => array( array( 'post_status' => 'trash' ), array(), 'Reject' ),
			'password protected' => array( array( 'post_password' => 'secret' ), array(), 'Reject' ),
			'local visibility'   => array( array(), array( 'activitypub_content_visibility' => ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL ), 'Reject' ),
			'private visibility' => array( array(), array( 'activitypub_content_visibility' => ACTIVITYPUB_CONTENT_VISIBILITY_PRIVATE ), 'Reject' ),
			// A type no test enables, post type support is global and outlives a test.
			'not federated type' => array( array( 'post_type' => 'ap_not_federated' ), array(), 'Reject' ),
			'cached remote post' => array( array( 'post_type' => 'ap_post' ), array(), 'Reject' ),
		);
	}

	/**
	 * A URL with query arguments the site does not know does not name the static front page.
	 *
	 * @covers ::handle_quote_request
	 */
	public function test_handle_quote_request_unknown_query_is_not_front_page() {
		\update_option( 'show_on_front', 'page' );
		\update_option( 'page_on_front', self::$post_id );

		$activity           = $this->create_quote_request_activity();
		$activity['object'] = \add_query_arg( 'unknown', '1', \home_url( '/' ) );

		Quote_Request::handle_quote_request( $activity, self::$user_id, null, Inbox::CONTEXT_INBOX );

		$outbox = $this->get_quote_responses();
		$this->assertCount( 1, $outbox );
		$this->assertSame( 'Reject', \json_decode( $outbox[0]->post_content, true )['type'] );
		$this->assertEmpty( \get_post_meta( self::$post_id, '_activitypub_quoted_by', false ) );

		\delete_option( 'show_on_front' );
		\delete_option( 'page_on_front' );
	}

	/**
	 * Get the queued Accept and Reject responses.
	 *
	 * @return \WP_Post[] The outbox items.
	 */
	private function get_quote_responses() {
		return \get_posts(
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
	}

	/**
	 * A policy that rejects decides without the quote post, so a failed fetch cannot drop it.
	 *
	 * @covers ::handle_quote_request
	 */
	public function test_handle_quote_request_policy_reject_skips_fetch() {
		\update_post_meta( self::$post_id, 'activitypub_interaction_policy_quote', ACTIVITYPUB_INTERACTION_POLICY_ME );

		$activity               = $this->create_quote_request_activity();
		$activity['instrument'] = 'https://remote.example.com/posts/slow';

		Quote_Request::handle_quote_request( $activity, self::$user_id );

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
	 * Rejecting a quote post by someone else is reported like any other rejection.
	 *
	 * @covers ::handle_quote_request
	 */
	public function test_handle_quote_request_owner_reject_fires_action() {
		$states = array();
		$record = static function ( $activity, $user_ids, $state ) use ( &$states ) {
			$states[] = $state;
		};
		\add_action( 'activitypub_handled_quote_request', $record, 10, 3 );

		$activity               = $this->create_quote_request_activity();
		$activity['instrument'] = 'https://remote.example.com/posts/b';

		Quote_Request::handle_quote_request( $activity, self::$user_id );

		\remove_action( 'activitypub_handled_quote_request', $record, 10 );

		$this->assertSame( array( false ), $states );
	}

	/**
	 * A follower is only approved for their own quote post, too.
	 *
	 * @covers ::handle_quote_request
	 */
	public function test_handle_quote_request_follower_requires_instrument_owner() {
		\update_post_meta( self::$post_id, 'activitypub_interaction_policy_quote', ACTIVITYPUB_INTERACTION_POLICY_FOLLOWERS );

		$activity               = $this->create_quote_request_activity();
		$activity['instrument'] = 'https://remote.example.com/posts/b';
		$actor_url              = $activity['actor'];

		$metadata = static function () use ( $actor_url ) {
			return array(
				'id'                => $actor_url,
				'type'              => 'Person',
				'preferredUsername' => 'follower',
				'inbox'             => str_replace( '/users/', '/inbox/', $actor_url ),
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata );

		$remote_actor_id = Followers::add( self::$user_id, $actor_url );
		$this->assertNotFalse( $remote_actor_id, 'Should successfully add follower' );

		Quote_Request::handle_quote_request( $activity, self::$user_id );

		\wp_delete_post( $remote_actor_id, true );
		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata );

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
		$this->assertEmpty( \get_post_meta( self::$post_id, '_activitypub_quoted_by', false ) );
	}

	/**
	 * Quote posts by the requesting actor, by someone else, and ones that cannot be fetched.
	 *
	 * @return array Test cases.
	 */
	public function instrument_owner_data() {
		return array(
			'own post'             => array( 'https://remote.example.com/posts/456', 'Accept' ),
			'post by someone else' => array( 'https://remote.example.com/posts/b', 'Reject' ),
			'alias of own post'    => array( 'https://remote.example.com/posts/alias', 'Reject' ),
			'own post with slash'  => array( 'https://remote.example.com/posts/456/', 'Reject' ),
			'own video'            => array( 'https://remote.example.com/videos/1', 'Accept' ),
			'post is gone'         => array( 'https://remote.example.com/posts/gone', null ),
			'post cannot be found' => array( 'https://remote.example.com/posts/none', null ),
			'server error'         => array( 'https://remote.example.com/posts/down', null ),
			'timeout'              => array( 'https://remote.example.com/posts/slow', null ),
		);
	}

	/**
	 * Create a sample QuoteRequest activity.
	 *
	 * @param string $actor_uri The actor URI.
	 * @return array The activity array.
	 */
	private function create_quote_request_activity( $actor_uri = 'https://remote.example.com/users/remote_user' ) {
		return array(
			'id'         => 'https://remote.example.com/activities/123',
			'type'       => 'QuoteRequest',
			'actor'      => $actor_uri,
			'object'     => \get_permalink( self::$post_id ),
			'instrument' => 'https://remote.example.com/posts/456',
		);
	}

	/**
	 * Data provider for quote request policy tests.
	 *
	 * @return array Test cases with policy, setup callback, and expected response type.
	 */
	public function policy_test_data() {
		return array(
			'default (no policy) - should accept' => array(
				'policy'          => '',
				'setup_callback'  => null,
				'expected_type'   => 'Accept',
				'expected_result' => true,
			),
			'anyone policy - should accept'       => array(
				'policy'          => ACTIVITYPUB_INTERACTION_POLICY_ANYONE,
				'setup_callback'  => null,
				'expected_type'   => 'Accept',
				'expected_result' => true,
			),
			'me policy - should reject'           => array(
				'policy'          => ACTIVITYPUB_INTERACTION_POLICY_ME,
				'setup_callback'  => null,
				'expected_type'   => 'Reject',
				'expected_result' => true,
			),
			'followers policy with follower - should accept' => array(
				'policy'          => ACTIVITYPUB_INTERACTION_POLICY_FOLLOWERS,
				'setup_callback'  => 'add_follower',
				'expected_type'   => 'Accept',
				'expected_result' => true,
			),
			'followers policy with non-follower - should reject' => array(
				'policy'          => ACTIVITYPUB_INTERACTION_POLICY_FOLLOWERS,
				'setup_callback'  => null,
				'expected_type'   => 'Reject',
				'expected_result' => true,
			),
			'followers policy with actor error - should reject' => array(
				'policy'          => ACTIVITYPUB_INTERACTION_POLICY_FOLLOWERS,
				'setup_callback'  => 'mock_actor_error',
				'expected_type'   => 'Reject',
				'expected_result' => true,
			),
		);
	}

	/**
	 * Test QuoteRequest handling with various policies.
	 *
	 * @dataProvider policy_test_data
	 * @covers ::handle_quote_request
	 *
	 * @param string      $policy          The interaction policy to set.
	 * @param string|null $setup_callback  Optional setup callback method name.
	 * @param string      $expected_type   Expected activity type (Accept/Reject).
	 * @param bool        $expected_result Expected test result.
	 */
	public function test_handle_quote_request_policies( $policy, $setup_callback, $expected_type, $expected_result ) {
		// Set policy if provided.
		if ( ! empty( $policy ) ) {
			update_post_meta( self::$post_id, 'activitypub_interaction_policy_quote', $policy );
		}

		$activity  = $this->create_quote_request_activity();
		$actor_url = $activity['actor'];

		// Mock HTTP requests for actor metadata.
		$pre_get_remote_metadata_callback = function () use ( $actor_url ) {
			return array(
				'id'                => $actor_url,
				'actor'             => $actor_url,
				'type'              => 'Person',
				'preferredUsername' => 'follower',
				'inbox'             => str_replace( '/users/', '/inbox/', $actor_url ),
			);
		};
		add_filter( 'pre_get_remote_metadata_by_actor', $pre_get_remote_metadata_callback );

		$remote_actor_id = false;

		// Run setup callback if provided.
		if ( 'add_follower' === $setup_callback ) {
			$remote_actor_id = Followers::add( self::$user_id, $actor_url );
			$this->assertNotFalse( $remote_actor_id, 'Should successfully add follower' );
		} elseif ( 'mock_actor_error' === $setup_callback ) {
			// Override the actor metadata filter to return an error.
			remove_filter( 'pre_get_remote_metadata_by_actor', $pre_get_remote_metadata_callback );
			$pre_get_remote_metadata_error_callback = function () {
				return new \WP_Error( 'not_found', 'Actor not found' );
			};
			add_filter( 'pre_get_remote_metadata_by_actor', $pre_get_remote_metadata_error_callback );
		}

		// Handle the quote request.
		Quote_Request::handle_quote_request( $activity, self::$user_id );

		// Check outbox for expected response.
		$outbox_posts = get_posts(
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

		if ( $expected_result ) {
			$this->assertNotEmpty( $outbox_posts, "{$expected_type} activity should be queued" );

			$outbox_post   = $outbox_posts[0];
			$activity_json = json_decode( $outbox_post->post_content, true );

			$this->assertEquals( $expected_type, $activity_json['type'] );
			$this->assertContains( $activity['actor'], $activity_json['to'] );
		} else {
			$this->assertEmpty( $outbox_posts, "No {$expected_type} activity should be queued" );
		}

		// Clean up follower if created.
		if ( $remote_actor_id ) {
			wp_delete_post( $remote_actor_id, true );
		}

		// Clean up filters.
		remove_filter( 'pre_get_remote_metadata_by_actor', $pre_get_remote_metadata_callback );
		if ( isset( $pre_get_remote_metadata_error_callback ) ) {
			remove_filter( 'pre_get_remote_metadata_by_actor', $pre_get_remote_metadata_error_callback );
		}
	}

	/**
	 * In blog mode the followers of a post are the followers of the blog, not of its author.
	 *
	 * @dataProvider blog_followers_policy_data
	 * @covers ::handle_quote_request
	 *
	 * @param bool   $follows_blog Whether the requesting actor follows the blog.
	 * @param string $expected     The expected response type.
	 */
	public function test_handle_quote_request_followers_policy_in_blog_mode( $follows_blog, $expected ) {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_BLOG_MODE );
		\update_post_meta( self::$post_id, 'activitypub_interaction_policy_quote', ACTIVITYPUB_INTERACTION_POLICY_FOLLOWERS );

		$activity = $this->create_quote_request_activity();
		$metadata = static function () use ( $activity ) {
			return array(
				'id'                => $activity['actor'],
				'type'              => 'Person',
				'preferredUsername' => 'follower',
				'inbox'             => 'https://remote.example.com/inbox/remote_user',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata );

		// The control case follows the author instead, so the requesting actor is known in both cases.
		$this->assertIsInt( Followers::add( $follows_blog ? Actors::BLOG_USER_ID : self::$user_id, $activity['actor'] ) );

		Quote_Request::handle_quote_request( $activity, Actors::BLOG_USER_ID );

		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata );
		\delete_option( 'activitypub_actor_mode' );

		$outbox = $this->get_quote_responses();
		$this->assertCount( 1, $outbox );
		$this->assertSame( $expected, \json_decode( $outbox[0]->post_content, true )['type'] );
		$this->assertSame( Actors::BLOG_USER_ID, (int) $outbox[0]->post_author );
	}

	/**
	 * Data provider for the followers policy in blog mode.
	 *
	 * @return array[] Whether the actor follows the blog, and the expected response type.
	 */
	public function blog_followers_policy_data() {
		return array(
			'follows the blog'        => array( true, 'Accept' ),
			'follows only the author' => array( false, 'Reject' ),
		);
	}

	/**
	 * Test handling of blocked QuoteRequest activities.
	 *
	 * @covers ::handle_blocked_request
	 */
	public function test_handle_blocked_request() {
		$activity = $this->create_quote_request_activity();

		Quote_Request::handle_blocked_request( $activity, self::$user_id, 'quote_request' );

		// Check outbox for Reject response.
		$outbox_posts = get_posts(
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

		$this->assertNotEmpty( $outbox_posts, 'Reject activity should be queued for blocked request' );

		$outbox_post   = $outbox_posts[0];
		$activity_json = json_decode( $outbox_post->post_content, true );

		$this->assertEquals( 'Reject', $activity_json['type'] );
	}

	/**
	 * Test that non-QuoteRequest types are ignored by handle_blocked_request.
	 *
	 * @covers ::handle_blocked_request
	 */
	public function test_handle_blocked_request_ignores_other_types() {
		$activity = $this->create_quote_request_activity();

		Quote_Request::handle_blocked_request( $activity, self::$user_id, 'Follow' );

		// Check that no outbox activity was created.
		$outbox_posts = get_posts(
			array(
				'post_type'   => Outbox::POST_TYPE,
				'post_status' => 'pending',
				'author'      => self::$user_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'   => '_activitypub_activity_type',
						'value' => 'Follow',
					),
				),
			)
		);

		$this->assertEmpty( $outbox_posts, 'Should not handle non-QuoteRequest activities' );
	}

	/**
	 * Test queue_accept method creates correct Accept activity.
	 *
	 * @covers ::queue_accept
	 */
	public function test_queue_accept() {
		$activity = $this->create_quote_request_activity();

		Quote_Request::queue_accept( $activity, self::$user_id, self::$post_id );

		// Check outbox for Accept response.
		$outbox_posts = get_posts(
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

		$this->assertNotEmpty( $outbox_posts, 'Accept activity should be created' );

		$outbox_post   = $outbox_posts[0];
		$activity_json = json_decode( $outbox_post->post_content, true );
		$visibility    = get_post_meta( $outbox_post->ID, 'activitypub_content_visibility', true );

		$this->assertEquals( 'Accept', $activity_json['type'] );
		$this->assertEquals( 'private', $visibility );
		$this->assertContains( $activity['actor'], $activity_json['to'] );

		// Check that the activity object contains only minimal data.
		$expected_keys = array( 'id', 'type', 'object', 'actor', 'instrument' );
		$actual_keys   = array_keys( $activity_json['object'] );
		$this->assertEmpty( array_diff( $expected_keys, $actual_keys ), 'All expected keys should be present' );
		$this->assertEmpty( array_diff( $actual_keys, $expected_keys ), 'No unexpected keys should be present' );
	}

	/**
	 * Test queue_reject method creates correct Reject activity.
	 *
	 * @covers ::queue_reject
	 */
	public function test_queue_reject() {
		$activity = $this->create_quote_request_activity();

		Quote_Request::queue_reject( $activity, self::$user_id );

		// Check outbox for Reject response.
		$outbox_posts = get_posts(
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

		$this->assertNotEmpty( $outbox_posts, 'Reject activity should be created' );

		$outbox_post   = $outbox_posts[0];
		$activity_json = json_decode( $outbox_post->post_content, true );
		$visibility    = get_post_meta( $outbox_post->ID, 'activitypub_content_visibility', true );

		$this->assertEquals( 'Reject', $activity_json['type'] );
		$this->assertEquals( 'private', $visibility );
		$this->assertContains( $activity['actor'], $activity_json['to'] );

		// Check that the activity object contains only minimal data.
		$expected_keys = array( 'id', 'type', 'object', 'actor', 'instrument' );
		$actual_keys   = array_keys( $activity_json['object'] );
		$this->assertEmpty( array_diff( $expected_keys, $actual_keys ), 'All expected keys should be present' );
		$this->assertEmpty( array_diff( $actual_keys, $expected_keys ), 'No unexpected keys should be present' );
	}

	/**
	 * Test validate_object with valid QuoteRequest.
	 *
	 * @covers ::validate_object
	 */
	public function test_validate_object_valid_quote_request() {
		$request_data = array(
			'type'       => 'QuoteRequest',
			'actor'      => 'https://remote.example.com/users/remote_user',
			'object'     => get_permalink( self::$post_id ),
			'instrument' => 'https://remote.example.com/posts/456',
		);

		$request = new \WP_REST_Request();
		$request->set_body( \wp_json_encode( $request_data ) );
		$request->set_header( 'content-type', 'application/json' );

		$result = Quote_Request::validate_object( true, 'object', $request );

		$this->assertTrue( $result, 'Valid QuoteRequest should pass validation' );
	}

	/**
	 * Test validate_object rejects an instrument hosted off the actor's domain.
	 *
	 * @covers ::validate_object
	 */
	public function test_validate_object_fails_for_cross_host_instrument() {
		$request_data = array(
			'type'       => 'QuoteRequest',
			'actor'      => 'https://remote.example.com/users/remote_user',
			'object'     => get_permalink( self::$post_id ),
			'instrument' => 'https://victim.example/posts/456',
		);

		$request = new \WP_REST_Request();
		$request->set_body( \wp_json_encode( $request_data ) );
		$request->set_header( 'content-type', 'application/json' );

		$result = Quote_Request::validate_object( true, 'object', $request );

		$this->assertFalse( $result, 'QuoteRequest with a cross-host instrument should fail validation' );
	}

	/**
	 * Test validate_object with missing required attributes.
	 *
	 * @covers ::validate_object
	 */
	public function test_validate_object_missing_required_attributes() {
		$request_data = array(
			'type'  => 'QuoteRequest',
			'actor' => 'https://remote.example.com/users/remote_user',
			// Missing 'object' and 'instrument'.
		);

		$request = new \WP_REST_Request();
		$request->set_body( \wp_json_encode( $request_data ) );
		$request->set_header( 'content-type', 'application/json' );

		$result = Quote_Request::validate_object( true, 'object', $request );

		$this->assertFalse( $result, 'QuoteRequest missing required attributes should fail validation' );
	}

	/**
	 * Test validate_object with non-QuoteRequest type.
	 *
	 * @covers ::validate_object
	 */
	public function test_validate_object_non_quote_request_type() {
		$request_data = array(
			'type'   => 'Follow',
			'actor'  => 'https://remote.example.com/users/remote_user',
			'object' => get_permalink( self::$post_id ),
		);

		$request = new \WP_REST_Request();
		$request->set_body( \wp_json_encode( $request_data ) );
		$request->set_header( 'content-type', 'application/json' );

		$result = Quote_Request::validate_object( true, 'object', $request );

		$this->assertTrue( $result, 'Non-QuoteRequest types should pass through unchanged' );
	}

	/**
	 * Test validate_object with no type specified.
	 *
	 * @covers ::validate_object
	 */
	public function test_validate_object_no_type() {
		$request_data = array(
			'actor'  => 'https://remote.example.com/users/remote_user',
			'object' => get_permalink( self::$post_id ),
		);

		$request = new \WP_REST_Request();
		$request->set_body( \wp_json_encode( $request_data ) );
		$request->set_header( 'content-type', 'application/json' );

		$result = Quote_Request::validate_object( true, 'object', $request );

		$this->assertFalse( $result, 'Request without type should fail validation' );
	}

	/**
	 * Test that init method properly registers hooks.
	 *
	 * @covers ::init
	 */
	public function test_init_registers_hooks() {
		// Call init.
		Quote_Request::init();

		// Check that hooks are registered.
		$this->assertTrue( has_action( 'activitypub_inbox_quote_request' ) );
		$this->assertTrue( has_action( 'activitypub_rest_inbox_disallowed' ) );
		$this->assertFalse( \has_filter( 'activitypub_validate_object', array( Quote_Request::class, 'validate_object' ) ) );
	}

	/**
	 * Test that deleting a quote comment sends a Reject activity.
	 *
	 * @covers ::handle_quote_delete
	 */
	public function test_delete_quote_comment_sends_reject() {
		$actor_url      = 'https://mastodon.example/users/alice';
		$instrument_url = 'https://mastodon.example/users/alice/statuses/123';

		// Create a quote comment (simulating an accepted QuoteRequest).
		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'    => self::$post_id,
				'comment_author'     => 'Alice',
				'comment_author_url' => $actor_url,
				'comment_content'    => 'Quote comment content',
				'comment_type'       => 'quote',
				'comment_approved'   => 1,
				'user_id'            => 0,
			)
		);

		$this->assertIsInt( $comment_id, 'Quote comment should be created' );

		// Add metadata that would be set when quote is accepted.
		\add_comment_meta( $comment_id, 'source_url', $instrument_url );
		\add_comment_meta( $comment_id, 'source_id', $instrument_url );
		\add_post_meta( self::$post_id, '_activitypub_quoted_by', $instrument_url );

		// Verify metadata is set.
		$quoted_by_meta = \get_post_meta( self::$post_id, '_activitypub_quoted_by', false );
		$this->assertContains( $instrument_url, $quoted_by_meta, 'Instrument URL should be in quoted_by meta' );

		// Track outbox activities.
		$outbox_activities     = array();
		$track_outbox_callback = function ( $outbox_id, $activity, $user_id, $visibility ) use ( &$outbox_activities ) {
			$outbox_activities[] = array(
				'outbox_id'  => $outbox_id,
				'activity'   => $activity,
				'user_id'    => $user_id,
				'visibility' => $visibility,
			);
		};
		\add_action( 'post_activitypub_add_to_outbox', $track_outbox_callback, 10, 4 );

		// Delete the quote comment.
		wp_delete_comment( $comment_id, true );

		// Verify Reject activity was queued.
		$this->assertNotEmpty( $outbox_activities, 'A Reject activity should be queued' );

		$reject_activity = null;
		foreach ( $outbox_activities as $item ) {
			if ( isset( $item['activity'] ) && $item['activity'] instanceof Activity ) {
				$activity_array = $item['activity']->to_array();
				if ( 'Reject' === $activity_array['type'] ) {
					$reject_activity = $activity_array;
					break;
				}
			}
		}

		$this->assertNotNull( $reject_activity, 'A Reject activity should be created' );

		// Verify the Reject activity has correct structure.
		$this->assertEquals( 'Reject', $reject_activity['type'] );
		$this->assertIsArray( $reject_activity['object'] );
		$this->assertEquals( 'QuoteRequest', $reject_activity['object']['type'] );
		$this->assertEquals( $actor_url, $reject_activity['object']['actor'] );
		$this->assertEquals( $instrument_url, $reject_activity['object']['instrument'] );

		// Verify metadata was removed.
		$quoted_by_after = \get_post_meta( self::$post_id, '_activitypub_quoted_by', false );
		$this->assertNotContains( $instrument_url, $quoted_by_after, 'Instrument URL should be removed from quoted_by meta' );

		// Clean up action.
		\remove_action( 'post_activitypub_add_to_outbox', $track_outbox_callback );
	}

	/**
	 * Test that deleting a non-quote comment doesn't send Reject.
	 *
	 * @covers ::handle_quote_delete
	 */
	public function test_delete_regular_comment_no_reject() {
		// Create a regular comment.
		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'    => self::$post_id,
				'comment_author'     => 'Bob',
				'comment_author_url' => 'https://example.com/users/bob',
				'comment_content'    => 'Regular comment',
				'comment_type'       => 'comment',
				'comment_approved'   => 1,
			)
		);

		// Track outbox activities.
		$reject_sent           = false;
		$track_reject_callback = function ( $outbox_id, $activity ) use ( &$reject_sent ) {
			if ( $activity instanceof Activity ) {
				$activity_array = $activity->to_array();
				if ( 'Reject' === $activity_array['type'] ) {
					$reject_sent = true;
				}
			}
		};
		\add_action( 'post_activitypub_add_to_outbox', $track_reject_callback, 10, 2 );

		// Delete the regular comment.
		wp_delete_comment( $comment_id, true );

		// Verify no Reject activity was sent.
		$this->assertFalse( $reject_sent, 'Reject should not be sent for non-quote comments' );

		// Clean up action.
		\remove_action( 'post_activitypub_add_to_outbox', $track_reject_callback );
	}

	/**
	 * Test that deleting quote comment without metadata handles gracefully.
	 *
	 * @covers ::handle_quote_delete
	 */
	public function test_delete_quote_comment_without_metadata() {
		// Create a quote comment without metadata.
		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_author'   => 'Carol',
				'comment_content'  => 'Quote without metadata',
				'comment_type'     => 'quote',
				'comment_approved' => 1,
			)
		);

		// This should not throw an error or send Reject.
		$exception_thrown = false;
		try {
			wp_delete_comment( $comment_id, true );
		} catch ( \Exception $e ) {
			$exception_thrown = true;
		}

		$this->assertFalse( $exception_thrown, 'Deleting quote without metadata should not throw exception' );
	}

	/**
	 * Test that deletion retrieves original QuoteRequest from inbox.
	 *
	 * @covers ::handle_quote_delete
	 */
	public function test_delete_uses_inbox_item() {
		$actor_url        = 'https://mastodon.example/users/dave';
		$instrument_url   = 'https://mastodon.example/users/dave/statuses/456';
		$quote_request_id = 'https://mastodon.example/users/dave/activities/789';

		// Create a full QuoteRequest activity and store it in inbox.
		$quote_request_activity = array(
			'@context'   => 'https://www.w3.org/ns/activitystreams',
			'id'         => $quote_request_id,
			'type'       => 'QuoteRequest',
			'actor'      => $actor_url,
			'object'     => \get_permalink( self::$post_id ),
			'instrument' => $instrument_url,
			'published'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);

		// Create Activity object and set properties.
		$activity = new Activity();
		$activity->from_array( $quote_request_activity );
		// Ensure the ID is explicitly set.
		$activity->set_id( $quote_request_id );

		// Store the activity in the inbox.
		$inbox_id = Inbox::add( $activity, array( self::$user_id ) );
		$this->assertIsInt( $inbox_id, 'QuoteRequest should be stored in inbox' );

		// Verify the QuoteRequest was stored correctly in the inbox.
		$stored_object_id = \get_post_meta( $inbox_id, '_activitypub_object_id', true );
		$this->assertEquals( $instrument_url, $stored_object_id, 'Inbox should store instrument URL as object_id for QuoteRequest' );

		// Simulate accepting the quote request (what queue_accept does).
		\add_post_meta( self::$post_id, '_activitypub_quoted_by', $instrument_url );

		// Create the quote comment.
		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'    => self::$post_id,
				'comment_author'     => 'Dave',
				'comment_author_url' => $actor_url,
				'comment_content'    => 'Quote comment',
				'comment_type'       => 'quote',
				'comment_approved'   => 1,
			)
		);
		\add_comment_meta( $comment_id, 'source_id', $instrument_url );

		// Track outbox activities.
		$outbox_activities               = array();
		$track_outbox_for_inbox_callback = function ( $outbox_id, $activity, $user_id, $visibility ) use ( &$outbox_activities ) {
			$outbox_activities[] = array(
				'outbox_id'  => $outbox_id,
				'activity'   => $activity,
				'user_id'    => $user_id,
				'visibility' => $visibility,
			);
		};
		\add_action( 'post_activitypub_add_to_outbox', $track_outbox_for_inbox_callback, 10, 4 );

		// Delete the quote comment.
		wp_delete_comment( $comment_id, true );

		// Verify Reject activity uses original QuoteRequest data.
		$this->assertNotEmpty( $outbox_activities, 'A Reject activity should be queued' );

		$reject_activity = null;
		foreach ( $outbox_activities as $item ) {
			if ( isset( $item['activity'] ) && $item['activity'] instanceof Activity ) {
				$activity_array = $item['activity']->to_array();
				if ( 'Reject' === $activity_array['type'] ) {
					$reject_activity = $activity_array;
					break;
				}
			}
		}

		$this->assertNotNull( $reject_activity, 'A Reject activity should be created' );

		// Verify the Reject uses the original activity data (proof it came from inbox).
		$this->assertArrayHasKey( 'object', $reject_activity );

		// The key test: verify the reject object is a QuoteRequest with proper structure.
		$this->assertEquals( 'QuoteRequest', $reject_activity['object']['type'], 'Should have QuoteRequest type' );

		// Verify it has an ID field. If it was reconstructed via fallback, it wouldn't have an 'id' at all.
		// The ID value should be the exact value from the original QuoteRequest activity stored in the inbox ($quote_request_id), not auto-generated.
		$this->assertArrayHasKey( 'id', $reject_activity['object'], 'Should have ID from inbox (fallback reconstruction has no ID)' );
		$this->assertEquals( $quote_request_id, $reject_activity['object']['id'], 'ID should match the original QuoteRequest activity from inbox' );

		// Verify the minimal required fields are present.
		$this->assertEquals( $actor_url, $reject_activity['object']['actor'] );
		$this->assertEquals( \get_permalink( self::$post_id ), $reject_activity['object']['object'] );
		$this->assertEquals( $instrument_url, $reject_activity['object']['instrument'] );

		// Clean up action.
		\remove_action( 'post_activitypub_add_to_outbox', $track_outbox_for_inbox_callback );
	}

	/**
	 * Test that deleting a quote comment only removes its own instrument from the quoted post.
	 *
	 * @covers ::handle_quote_delete
	 * @dataProvider lookalike_uri_provider
	 *
	 * @param string $stored    The instrument of another quote.
	 * @param string $requested The instrument of the deleted quote.
	 */
	public function test_delete_quote_comment_removes_exact_instrument( $stored, $requested ) {
		\add_post_meta( self::$post_id, '_activitypub_quoted_by', $stored );
		\add_post_meta( self::$post_id, '_activitypub_quoted_by', $requested );

		$comment_id = \wp_insert_comment(
			array(
				'comment_post_ID'    => self::$post_id,
				'comment_author'     => 'Alice',
				'comment_author_url' => 'https://mastodon.example/users/alice',
				'comment_content'    => 'Quote comment content',
				'comment_type'       => 'quote',
				'comment_approved'   => 1,
			)
		);
		\add_comment_meta( $comment_id, 'source_url', $requested );
		\add_comment_meta( $comment_id, 'source_id', $requested );

		\wp_delete_comment( $comment_id, true );

		$this->assertSame( array( $stored ), \get_post_meta( self::$post_id, '_activitypub_quoted_by', false ) );

		\delete_post_meta( self::$post_id, '_activitypub_quoted_by' );
	}

	/**
	 * Test that deleting a quote comment finds its instrument by the ID, not by the web URL.
	 *
	 * @covers ::handle_quote_delete
	 */
	public function test_delete_quote_comment_uses_source_id() {
		$instrument_id = 'https://mastodon.example/users/alice/statuses/123';
		$other_id      = 'https://other.example/users/bob/statuses/456';

		\add_post_meta( self::$post_id, '_activitypub_quoted_by', $instrument_id );
		\add_post_meta( self::$post_id, '_activitypub_quoted_by', $other_id );

		$comment_id = \wp_insert_comment(
			array(
				'comment_post_ID'    => self::$post_id,
				'comment_author'     => 'Alice',
				'comment_author_url' => 'https://mastodon.example/users/alice',
				'comment_content'    => 'Quote comment content',
				'comment_type'       => 'quote',
				'comment_approved'   => 1,
			)
		);
		\add_comment_meta( $comment_id, 'source_id', $instrument_id );
		\add_comment_meta( $comment_id, 'source_url', $other_id );

		$instruments = array();
		$callback    = function ( $deleted_id, $post_id, $instrument ) use ( &$instruments ) {
			$instruments[] = $instrument;
		};
		\add_action( 'activitypub_quote_comment_deleted', $callback, 10, 3 );

		\wp_delete_comment( $comment_id, true );

		\remove_action( 'activitypub_quote_comment_deleted', $callback );

		$this->assertSame( array( $instrument_id ), $instruments );
		$this->assertSame( array( $other_id ), \get_post_meta( self::$post_id, '_activitypub_quoted_by', false ) );

		\delete_post_meta( self::$post_id, '_activitypub_quoted_by' );
	}

	/**
	 * Test that every response to a QuoteRequest is addressed only to the requester.
	 *
	 * @dataProvider response_methods
	 * @covers ::queue_accept
	 * @covers ::queue_reject
	 *
	 * @param string $method The responder.
	 * @param string $type   The response type.
	 */
	public function test_response_addresses_only_the_requester( $method, $type ) {
		$activity           = $this->create_quote_request_activity();
		$activity['object'] = array(
			'id'        => \get_permalink( self::$post_id ),
			'type'      => 'Note',
			'to'        => array( 'https://one.example/users/a' ),
			'cc'        => array( 'https://www.w3.org/ns/activitystreams#Public', 'https://two.example/users/b' ),
			'bto'       => array( 'https://four.example/users/d' ),
			'bcc'       => array( 'https://five.example/users/e' ),
			'audience'  => array( 'https://six.example/groups/f' ),
			'inReplyTo' => 'https://seven.example/notes/g',
		);

		if ( 'queue_accept' === $method ) {
			Quote_Request::queue_accept( $activity, self::$user_id, self::$post_id );
		} else {
			Quote_Request::queue_reject( $activity, self::$user_id );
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
