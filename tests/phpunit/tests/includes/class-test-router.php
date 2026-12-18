<?php
/**
 * Test file for Router.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

use Activitypub\Collection\Actors;
use Activitypub\Collection\Outbox;
use Activitypub\Moderation;
use Activitypub\Query;
use Activitypub\Router;
use Activitypub\Tombstone;

/**
 * Test class for Router.
 *
 * @coversDefaultClass \Activitypub\Router
 */
class Test_Router extends \WP_UnitTestCase {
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
		\add_post_type_support( 'post', 'activitypub' );

		self::$user_id = $factory->user->create(
			array(
				'role' => 'author',
			)
		);
	}

	/**
	 * Set up test environment.
	 */
	public function setUp(): void {
		parent::setUp();
		Router::init();
	}

	/**
	 * Tear down test environment.
	 */
	public function tear_down(): void {
		// Clean up common state that may be left by tests.
		unset( $_SERVER['HTTP_ACCEPT'], $_SERVER['HTTP_DATE'], $_SERVER['HTTP_SIGNATURE'] );
		\set_query_var( 'preview', null );
		\set_query_var( 'term_id', null );
		Query::get_instance()->__destruct();
		\get_user_by( 'id', self::$user_id )->remove_cap( 'activitypub' );

		parent::tear_down();
	}

	/**
	 * Test that ActivityPub requests for custom post types return 200.
	 *
	 * @covers ::render_activitypub_template
	 */
	public function test_custom_post_type_returns_200() {
		// Register a custom post type.
		register_post_type(
			'test_cpt',
			array(
				'public' => true,
				'label'  => 'Test CPT',
			)
		);

		\add_post_type_support( 'test_cpt', 'activitypub' );

		// Create a post with the custom post type.
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'test_cpt',
				'post_status' => 'publish',
				'post_author' => self::$user_id,
			)
		);

		global $wp_query;

		// Mock the Accept header.
		$_SERVER['HTTP_ACCEPT'] = 'application/activity+json';

		// Use the ugly post-url instead.
		$this->go_to( '/?p=' . $post_id );

		// Test the template response.
		$template = Router::render_activitypub_template( 'index.php' );
		$this->assertStringContainsString( 'activitypub-json.php', $template );
		$this->assertFalse( $wp_query->is_404 );

		// Clean up.
		unset( $_SERVER['HTTP_ACCEPT'] );
		_unregister_post_type( 'test_cpt' );
	}

	/**
	 * Test that ActivityPub requests for custom post types with built-in ActivityPub support return 200.
	 *
	 * This specifically tests custom post types registered with 'supports' => array( 'activitypub' ).
	 *
	 * @covers ::render_activitypub_template
	 */
	public function test_custom_post_type_with_support_returns_200() {
		// Register a custom post type with ActivityPub support.
		register_post_type(
			'test_cpt_supported',
			array(
				'public'   => true,
				'label'    => 'Test CPT Supported',
				'supports' => array( 'activitypub' ),
			)
		);

		// Create a post with the custom post type.
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'test_cpt_supported',
				'post_status' => 'publish',
				'post_author' => self::$user_id,
			)
		);

		global $wp_query;

		// Mock the Accept header.
		$_SERVER['HTTP_ACCEPT'] = 'application/activity+json';

		// Set up the query for the custom post type.
		$this->go_to( '/?p=' . $post_id );

		// Test the template response.
		$template = Router::render_activitypub_template( 'index.php' );
		$this->assertStringContainsString( 'activitypub-json.php', $template );
		$this->assertFalse( $wp_query->is_404 );

		// Clean up.
		unset( $_SERVER['HTTP_ACCEPT'] );
		_unregister_post_type( 'test_cpt_supported' );
	}

	/**
	 * A previously-federated post that has been moved to a non-public status
	 * must not expose its current ActivityPub representation via content
	 * negotiation, even before the Delete activity has fired.
	 *
	 * @dataProvider data_non_public_status_transitions
	 *
	 * @covers ::render_activitypub_template
	 *
	 * @param string $new_status Target post status.
	 */
	public function test_non_public_status_does_not_render_activitypub_template( $new_status ) {
		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_author'  => self::$user_id,
				'post_content' => 'PRE-TRANSITION-CONTENT',
			)
		);

		// Simulate the post being federated before the status transition.
		\Activitypub\set_wp_object_state( \get_post( $post_id ), ACTIVITYPUB_OBJECT_STATE_FEDERATED );

		\wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => $new_status,
			)
		);

		$_SERVER['HTTP_ACCEPT'] = 'application/activity+json';
		$this->go_to( '/?p=' . $post_id );

		$template = Router::render_activitypub_template( 'index.php' );

		$this->assertStringNotContainsString(
			'activitypub-json.php',
			$template,
			"publish -> {$new_status} must not render the ActivityPub JSON template."
		);
	}

	/**
	 * Data provider: non-public statuses that should not render AP JSON.
	 *
	 * @return array[]
	 */
	public function data_non_public_status_transitions() {
		return array(
			'draft'   => array( 'draft' ),
			'pending' => array( 'pending' ),
			'private' => array( 'private' ),
		);
	}

	/**
	 * Test 406/404 response for non-ActivityPub requests to Outbox post type.
	 *
	 * @covers ::render_activitypub_template
	 */
	public function test_outbox_post_type_non_activitypub_request_returns_406() {
		$data    = array(
			'@context' => 'https://www.w3.org/ns/activitystreams',
			'id'       => 'https://example.com/' . self::$user_id,
			'type'     => 'Note',
			'content'  => '<p>This is a note</p>',
		);
		$post_id = \Activitypub\add_to_outbox( $data, 'Create', self::$user_id );

		$_SERVER['HTTP_ACCEPT'] = 'application/activity+json';
		$this->go_to( '/?p=' . $post_id );
		$template = Router::render_activitypub_template( 'index.php' );
		$this->assertStringContainsString( 'activitypub-json.php', $template );

		Query::get_instance()->__destruct();

		$status = null;
		add_filter(
			'status_header',
			function ( $status_header ) use ( &$status ) {
				$status = $status_header;
				return $status_header;
			},
			100
		);

		unset( $_SERVER['HTTP_ACCEPT'] );
		$this->go_to( '/?p=' . $post_id );
		$template = Router::render_activitypub_template( 'index.php' );
		$this->assertStringContainsString( 'index.php', $template );
		$this->assertStringContainsString( '406', $status );
	}

	/**
	 * With signed requests required, a signer that is blocked for the whole site gets no document.
	 *
	 * @covers ::render_activitypub_template
	 */
	public function test_authorized_fetch_refuses_a_blocked_signer() {
		\update_option( 'activitypub_rfc9421_signature', '0' );
		\add_filter( 'activitypub_use_authorized_fetch', '__return_true' );

		$actor   = 'https://remote.example/users/reader';
		$keys    = Actors::get_keypair( self::$user_id );
		$post_id = self::factory()->post->create( array( 'post_author' => self::$user_id ) );

		\add_filter(
			'activitypub_pre_http_get_remote_object',
			static function () use ( $actor, $keys ) {
				return array(
					'id'                => $actor,
					'type'              => 'Person',
					'preferredUsername' => 'signer',
					'inbox'             => $actor . '/inbox',
					'publicKey'         => array(
						'id'           => $actor . '#main-key',
						'owner'        => $actor,
						'publicKeyPem' => $keys['public_key'],
					),
				);
			}
		);

		$status = null;
		\add_filter(
			'status_header',
			static function ( $status_header, $code ) use ( &$status ) {
				$status = $code;

				return $status_header;
			},
			10,
			2
		);

		$path = '/?p=' . $post_id;
		$args = \apply_filters(
			'http_request_args',
			array(
				'method'      => 'GET',
				'key_id'      => $actor . '#main-key',
				'private_key' => $keys['private_key'],
				'headers'     => array( 'Date' => \gmdate( 'D, d M Y H:i:s T' ) ),
			),
			\home_url( $path )
		);

		$_SERVER['HTTP_ACCEPT']    = 'application/activity+json';
		$_SERVER['HTTP_DATE']      = $args['headers']['Date'];
		$_SERVER['HTTP_SIGNATURE'] = $args['headers']['Signature'];
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$this->go_to( $path );
		$template = Router::render_activitypub_template( 'index.php' );
		$this->assertStringContainsString( 'activitypub-json.php', $template, 'A signer that is not blocked gets the document.' );

		$blocks = array(
			Moderation::TYPE_ACTOR  => $actor,
			Moderation::TYPE_DOMAIN => 'remote.example',
		);

		foreach ( $blocks as $type => $value ) {
			$status = null;
			Moderation::add_site_block( $type, $value );

			$this->go_to( $path );
			$template = Router::render_activitypub_template( 'index.php' );
			$this->assertSame( 'index.php', $template, $type );
			$this->assertSame( 403, $status, $type );

			Moderation::remove_site_block( $type, $value );
		}
	}

	/**
	 * Get the wp_head output, which includes the link tags added by add_headers() on send_headers.
	 *
	 * @return string The output.
	 */
	private function get_head_links() {
		\ob_start();
		\do_action( 'wp_head' );

		return \ob_get_clean();
	}

	/**
	 * Test that the posts index links to the Blog actor.
	 *
	 * @covers ::add_headers
	 */
	public function test_add_headers_posts_index_links_blog_actor() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
		$this->go_to( \home_url( '/' ) );

		$blog_id = Actors::get_by_id( Actors::BLOG_USER_ID )->get_id();
		$output  = $this->get_head_links();

		$this->assertSame( 1, \substr_count( $output, 'application/activity+json' ) );
		$this->assertStringContainsString( 'href="' . \esc_url( $blog_id ) . '"', $output );
	}

	/**
	 * Test that a static front page keeps only its own link.
	 *
	 * @covers ::add_headers
	 */
	public function test_add_headers_static_front_page_keeps_own_link() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		\add_post_type_support( 'page', 'activitypub' );
		\update_option( 'show_on_front', 'page' );
		\update_option( 'page_on_front', $page_id );
		$this->go_to( \home_url( '/' ) );

		$blog_id = Actors::get_by_id( Actors::BLOG_USER_ID )->get_id();
		$output  = $this->get_head_links();

		$this->assertSame( 1, \substr_count( $output, 'application/activity+json' ) );
		$this->assertStringContainsString( 'p=' . $page_id, $output );
		$this->assertStringNotContainsString( \esc_url( $blog_id ), $output );

		\remove_post_type_support( 'page', 'activitypub' );
	}

	/**
	 * Test that a static front page without an object of its own links to the Blog actor.
	 *
	 * @covers ::add_headers
	 */
	public function test_add_headers_static_front_page_without_object_links_blog_actor() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		\update_option( 'show_on_front', 'page' );
		\update_option( 'page_on_front', $page_id );
		$this->go_to( \home_url( '/' ) );

		$blog_id = Actors::get_by_id( Actors::BLOG_USER_ID )->get_id();
		$output  = $this->get_head_links();

		$this->assertSame( 1, \substr_count( $output, 'application/activity+json' ) );
		$this->assertStringContainsString( 'href="' . \esc_url( $blog_id ) . '"', $output );
	}

	/**
	 * Test that the posts page links to the Blog actor.
	 *
	 * @covers ::add_headers
	 */
	public function test_add_headers_posts_page_links_blog_actor() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$front_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$posts_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		\update_option( 'show_on_front', 'page' );
		\update_option( 'page_on_front', $front_id );
		\update_option( 'page_for_posts', $posts_id );
		$this->go_to( \get_permalink( $posts_id ) );

		$blog_id = Actors::get_by_id( Actors::BLOG_USER_ID )->get_id();
		$output  = $this->get_head_links();

		$this->assertSame( 1, \substr_count( $output, 'application/activity+json' ) );
		$this->assertStringContainsString( 'href="' . \esc_url( $blog_id ) . '"', $output );
	}

	/**
	 * Test that nothing is added on the front page when the Blog actor is disabled.
	 *
	 * @covers ::add_headers
	 */
	public function test_add_headers_blog_actor_disabled() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );
		$this->go_to( \home_url( '/' ) );

		$this->assertStringNotContainsString( 'application/activity+json', $this->get_head_links() );
	}

	/**
	 * Test that an inner page does not link to the Blog actor.
	 *
	 * @covers ::add_headers
	 */
	public function test_add_headers_inner_page_has_no_blog_actor() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$post_id = self::factory()->post->create( array( 'post_author' => self::$user_id ) );
		$this->go_to( \get_permalink( $post_id ) );

		$blog_id = Actors::get_by_id( Actors::BLOG_USER_ID )->get_id();

		$this->assertStringNotContainsString( \esc_url( $blog_id ), $this->get_head_links() );
	}

	/**
	 * Test no_trailing_redirect method.
	 *
	 * @covers ::no_trailing_redirect
	 */
	public function test_no_trailing_redirect() {
		// Test case 1: When actor query var is set, it should return the requested URL.
		set_query_var( 'actor', 'testuser' );
		$requested_url = 'https://example.org/@testuser';
		$redirect_url  = 'https://example.org/@testuser/';

		$result = Router::no_trailing_redirect( $redirect_url, $requested_url );
		$this->assertEquals( $requested_url, $result, 'Should return requested URL when actor query var is set.' );

		// Test case 2: When actor query var is not set, it should return the redirect URL.
		set_query_var( 'actor', '' );
		$requested_url = 'https://example.org/some-page';
		$redirect_url  = 'https://example.org/some-page/';

		$result = Router::no_trailing_redirect( $redirect_url, $requested_url );
		$this->assertEquals( $redirect_url, $result, 'Should return redirect URL when actor query var is not set.' );

		// Clean up.
		set_query_var( 'actor', null );
	}

	/**
	 * Test activitypub_preview_template filter.
	 *
	 * @covers ::render_activitypub_template
	 */
	public function test_preview_template_filter() {
		Query::get_instance()->__destruct();

		// Create a test post.
		$post_id = self::factory()->post->create(
			array(
				'post_author' => 1,
			)
		);
		$this->go_to( get_permalink( $post_id ) );

		// Simulate ActivityPub request and preview mode.
		$_SERVER['HTTP_ACCEPT'] = 'application/activity+json';
		\set_query_var( 'preview', true );

		// Save callback to variable for proper removal.
		$preview_template_callback = function () {
			return '/custom/template.php';
		};

		// Add filter before testing.
		\add_filter( 'activitypub_preview_template', $preview_template_callback );

		// Test that the filter is applied.
		$template = Router::render_activitypub_template( 'original.php' );
		$this->assertEquals( '/custom/template.php', $template, 'Custom preview template should be used when filter is applied.' );

		// Clean up.
		\remove_filter( 'activitypub_preview_template', $preview_template_callback );
	}

	/**
	 * A soft-deleted draft is buried in the tombstone registry, but its author
	 * must still be able to use the Fediverse Preview: the tombstone branch
	 * defers to is_post_publicly_queryable(), which treats an authorized
	 * `?preview=true` request on a draft as queryable.
	 *
	 * @covers ::render_activitypub_template
	 */
	public function test_authorized_preview_of_soft_deleted_draft_is_not_tombstoned() {
		Query::get_instance()->__destruct();

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_author' => self::$user_id,
			)
		);
		\Activitypub\set_wp_object_state( \get_post( $post_id ), ACTIVITYPUB_OBJECT_STATE_FEDERATED );

		// Soft-delete to a draft and bury it, as the scheduler + Delete::maybe_bury() would.
		\wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
		Tombstone::bury( \home_url( '?p=' . $post_id ), \get_permalink( $post_id ) );

		// The author previews their own draft.
		\wp_set_current_user( self::$user_id );
		$_SERVER['HTTP_ACCEPT'] = 'application/activity+json';
		$this->go_to( '/?p=' . $post_id );
		\set_query_var( 'preview', true );

		$template = Router::render_activitypub_template( 'index.php' );

		$this->assertStringContainsString( 'post-preview.php', $template, 'Author preview of a soft-deleted draft must render the preview.' );
		$this->assertStringNotContainsString( 'tombstone-json.php', $template, 'Author preview must not be short-circuited by the tombstone registry.' );

		// A public (unauthorized, non-preview) request to the same buried URL still gets the Tombstone.
		Query::get_instance()->__destruct();
		\wp_set_current_user( 0 );
		$this->go_to( '/?p=' . $post_id );

		$template = Router::render_activitypub_template( 'index.php' );
		$this->assertStringContainsString( 'tombstone-json.php', $template, 'A public request to a soft-deleted post still returns the Tombstone.' );
	}

	/**
	 * A normal ActivityPub fetch of a tombstoned URL must keep returning the
	 * Tombstone even when that URL now resolves to a fresh, publicly queryable
	 * post (for example, a hard-deleted post's slug was later reused). Remote
	 * servers were told that id is gone, so only an authorized `?preview=true`
	 * request may bypass the registry.
	 *
	 * @covers ::render_activitypub_template
	 */
	public function test_tombstoned_url_reused_by_public_post_still_serves_tombstone() {
		Query::get_instance()->__destruct();

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_author' => self::$user_id,
			)
		);

		// The URL is in the registry, but the post itself is live and public.
		Tombstone::bury( \home_url( '?p=' . $post_id ), \get_permalink( $post_id ) );

		$_SERVER['HTTP_ACCEPT'] = 'application/activity+json';
		$this->go_to( '/?p=' . $post_id );

		$template = Router::render_activitypub_template( 'index.php' );
		$this->assertStringContainsString( 'tombstone-json.php', $template, 'A publicly queryable post at a tombstoned URL must still serve the Tombstone for a non-preview fetch.' );
	}

	/**
	 * Only an approved comment is served, whatever the URL looks like.
	 *
	 * The tombstone only matches the exact URL, so an extra query argument used to reach the
	 * comment itself.
	 *
	 * @dataProvider data_comment_statuses
	 *
	 * @covers ::render_activitypub_template
	 *
	 * @param string $status The comment status.
	 * @param bool   $served Whether the comment is served.
	 */
	public function test_comment_is_served_only_when_approved( $status, $served ) {
		$comment_id = $this->create_federated_comment();
		\wp_update_comment(
			array(
				'comment_ID'       => $comment_id,
				'comment_approved' => $status,
			)
		);

		$_SERVER['HTTP_ACCEPT'] = 'application/activity+json';
		$this->go_to( '/?c=' . $comment_id . '&x=1' );
		$template = Router::render_activitypub_template( 'index.php' );

		if ( $served ) {
			$this->assertNotSame( 'index.php', $template );
		} else {
			$this->assertSame( 'index.php', $template );
		}
	}

	/**
	 * Comment statuses and whether the comment is served.
	 *
	 * @return array[]
	 */
	public function data_comment_statuses() {
		return array(
			'approved' => array( '1', true ),
			'pending'  => array( '0', false ),
			'spam'     => array( 'spam', false ),
			'trash'    => array( 'trash', false ),
		);
	}

	/**
	 * A federated comment stays reachable when its post becomes non-public.
	 *
	 * It is an object of its own; hiding it would delete it on servers that refetch it.
	 *
	 * @covers ::render_activitypub_template
	 */
	public function test_comment_on_a_post_made_private_is_served() {
		$comment_id = $this->create_federated_comment();
		\wp_update_post(
			array(
				'ID'          => \get_comment( $comment_id )->comment_post_ID,
				'post_status' => 'private',
			)
		);

		$_SERVER['HTTP_ACCEPT'] = 'application/activity+json';
		$this->go_to( '/?c=' . $comment_id );

		$this->assertNotSame( 'index.php', Router::render_activitypub_template( 'index.php' ) );
	}

	/**
	 * A trashed comment still gets its Tombstone at the URL that was buried.
	 *
	 * @covers ::render_activitypub_template
	 */
	public function test_trashed_comment_serves_its_tombstone() {
		$comment_id = $this->create_federated_comment();
		\wp_trash_comment( $comment_id );
		Tombstone::bury( \home_url( '/?c=' . $comment_id ) );

		$_SERVER['HTTP_ACCEPT'] = 'application/activity+json';
		$this->go_to( '/?c=' . $comment_id );

		$this->assertStringContainsString( 'tombstone-json.php', Router::render_activitypub_template( 'index.php' ) );
	}

	/**
	 * Create an approved comment that was federated, by a user who can federate.
	 *
	 * @return int The comment ID.
	 */
	private function create_federated_comment() {
		\get_user_by( 'id', self::$user_id )->add_cap( 'activitypub' );
		$post_id    = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_author' => self::$user_id,
			)
		);
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'user_id'          => self::$user_id,
				'comment_approved' => '1',
			)
		);
		\Activitypub\set_wp_object_state( \get_comment( $comment_id ), ACTIVITYPUB_OBJECT_STATE_FEDERATED );

		return $comment_id;
	}

	/**
	 * The Fediverse Preview template refuses to render for logged-out visitors.
	 *
	 * Defense-in-depth backstop independent of how the request routed here: a
	 * soft-deleted draft's preview must never reach the public, even via a
	 * direct include. The exception message is pinned to the login guard so the
	 * assertion can't be satisfied by the template's later transformer 404 if
	 * the guard were ever removed.
	 */
	public function test_preview_template_requires_logged_in_user() {
		\wp_set_current_user( 0 );

		$this->expectException( \WPDieException::class );
		$this->expectExceptionMessage( 'You need to be logged in to preview this post.' );

		require ACTIVITYPUB_PLUGIN_DIR . 'templates/post-preview.php';
	}

	/**
	 * Test that an ActivityPub request for a post is served before other code can redirect it.
	 *
	 * @covers ::init
	 * @covers ::get_post_template_before_redirects
	 */
	public function test_post_is_served_before_redirects() {
		Query::get_instance()->__destruct();

		$post_id = self::factory()->post->create( array( 'post_author' => self::$user_id ) );

		$_SERVER['HTTP_ACCEPT'] = 'application/activity+json';
		$this->go_to( '/?p=' . $post_id );

		$this->assertStringContainsString( 'activitypub-json.php', Router::get_post_template_before_redirects() );
		$this->assertSame( 0, \has_action( 'template_redirect', array( Router::class, 'serve_post_before_redirects' ) ), 'Must run before the default priority, where other code redirects.' );
	}

	/**
	 * Test that a request that is not an ActivityPub request is left alone.
	 *
	 * @covers ::get_post_template_before_redirects
	 */
	public function test_non_activitypub_request_is_not_served_before_redirects() {
		Query::get_instance()->__destruct();

		$post_id = self::factory()->post->create( array( 'post_author' => self::$user_id ) );

		unset( $_SERVER['HTTP_ACCEPT'] );
		$this->go_to( '/?p=' . $post_id );

		$this->assertSame( '', Router::get_post_template_before_redirects() );
	}

	/**
	 * Test that a post that is not public is not served early.
	 *
	 * @covers ::get_post_template_before_redirects
	 */
	public function test_private_post_is_not_served_before_redirects() {
		Query::get_instance()->__destruct();

		$post_id = self::factory()->post->create(
			array(
				'post_author' => self::$user_id,
				'post_status' => 'private',
			)
		);

		$_SERVER['HTTP_ACCEPT'] = 'application/activity+json';
		$this->go_to( '/?p=' . $post_id );

		$this->assertSame( '', Router::get_post_template_before_redirects() );
	}

	/**
	 * Request a term URL, the way the router is reached in production.
	 *
	 * The term branch reads `term_id` off the parsed request, so a bare set_query_var() no
	 * longer stands in for a request that names one.
	 *
	 * @param int|string $term_id The term ID to put on the request.
	 */
	private function request_term_url( $term_id ) {
		$this->go_to( \add_query_arg( 'term_id', $term_id, \home_url( '/' ) ) );
		Query::get_instance()->__destruct();
	}

	/**
	 * Test that the activitypub_supported_taxonomies filter has correct defaults.
	 *
	 * @covers ::template_redirect
	 */
	public function test_supported_taxonomies_filter_defaults() {
		$supported = \apply_filters( 'activitypub_supported_taxonomies', array( 'category', 'post_tag' ) );

		$this->assertContains( 'category', $supported, 'Category should be a supported taxonomy by default.' );
		$this->assertContains( 'post_tag', $supported, 'Post tag should be a supported taxonomy by default.' );
		$this->assertCount( 2, $supported, 'Should have exactly 2 default supported taxonomies.' );
	}

	/**
	 * Test that the activitypub_supported_taxonomies filter can be modified.
	 *
	 * @covers ::template_redirect
	 */
	public function test_supported_taxonomies_filter_can_be_modified() {
		\add_filter(
			'activitypub_supported_taxonomies',
			function ( $taxonomies ) {
				$taxonomies[] = 'custom_taxonomy';
				return $taxonomies;
			}
		);

		$supported = \apply_filters( 'activitypub_supported_taxonomies', array( 'category', 'post_tag' ) );

		$this->assertContains( 'custom_taxonomy', $supported, 'Custom taxonomy should be added via filter.' );
		$this->assertCount( 3, $supported, 'Should have 3 taxonomies after adding custom one.' );

		// Clean up.
		\remove_all_filters( 'activitypub_supported_taxonomies' );
	}

	/**
	 * Test that unsupported taxonomy terms don't trigger redirects.
	 *
	 * This test verifies the fix for #2730 (Polylang conflict) and #2725 (posts page redirect).
	 * When a term_id belongs to an unsupported taxonomy, the router should return early
	 * without redirecting. The unsupported taxonomy check happens before the ActivityPub
	 * request check, so no HTTP_ACCEPT header is needed.
	 *
	 * @covers ::template_redirect
	 */
	public function test_unsupported_taxonomy_does_not_redirect() {
		// Register a custom taxonomy (simulating Polylang's language taxonomy).
		\register_taxonomy(
			'language',
			'post',
			array(
				'public' => true,
				'label'  => 'Language',
			)
		);

		// Create a term in the custom taxonomy.
		$term = \wp_insert_term( 'English', 'language' );
		$this->assertNotWPError( $term, 'Term creation should succeed.' );

		$term_id = $term['term_id'];

		$this->request_term_url( $term_id );

		global $wp_query;

		// Call template_redirect - it should return early for unsupported taxonomy.
		// Note: No HTTP_ACCEPT header needed because the taxonomy check happens first.
		Router::template_redirect();

		// The query should not be set to 404 for valid but unsupported taxonomy terms.
		$this->assertFalse( $wp_query->is_404(), 'Should not set 404 for valid unsupported taxonomy terms.' );

		// Clean up.
		\set_query_var( 'term_id', null );
		\wp_delete_term( $term_id, 'language' );
		\unregister_taxonomy( 'language' );
	}

	/**
	 * Test that supported taxonomy terms are handled correctly for ActivityPub requests.
	 *
	 * @covers ::template_redirect
	 */
	public function test_supported_taxonomy_activitypub_request_no_redirect() {
		// Create a category term.
		$term = \wp_insert_term( 'Test Category', 'category' );
		$this->assertNotWPError( $term, 'Term creation should succeed.' );

		$term_id = $term['term_id'];

		$this->request_term_url( $term_id );

		// Simulate an ActivityPub request - should return early without redirect.
		$_SERVER['HTTP_ACCEPT'] = 'application/activity+json';

		global $wp_query;

		// Call template_redirect - it should return early for ActivityPub requests.
		Router::template_redirect();

		// The query should not be set to 404 for valid category terms.
		$this->assertFalse( $wp_query->is_404(), 'Should not set 404 for valid category terms.' );

		// Clean up.
		unset( $_SERVER['HTTP_ACCEPT'] );
		\set_query_var( 'term_id', null );
		\wp_delete_term( $term_id, 'category' );
	}

	/**
	 * Test that invalid term_id sets 404.
	 *
	 * @covers ::template_redirect
	 */
	public function test_invalid_term_id_sets_404() {
		$this->request_term_url( 999999 );

		global $wp_query;

		// Call template_redirect - it should set 404 for invalid term.
		Router::template_redirect();

		$this->assertTrue( $wp_query->is_404(), 'Should set 404 for invalid term_id.' );

		// Clean up.
		\set_query_var( 'term_id', null );
		$wp_query->is_404 = false;
	}

	/**
	 * Test that supported taxonomy terms trigger redirects for non-ActivityPub requests.
	 *
	 * This verifies the core redirect functionality still works after the taxonomy filtering fix.
	 * Uses an exception in the wp_redirect filter to intercept before exit() is called.
	 *
	 * @covers ::template_redirect
	 *
	 * @throws \Exception If a non-redirect exception is caught during template_redirect.
	 */
	public function test_supported_taxonomy_triggers_redirect() {
		// Create a category term.
		$term = \wp_insert_term( 'Redirect Test Category', 'category' );
		$this->assertNotWPError( $term, 'Term creation should succeed.' );

		$term_id   = $term['term_id'];
		$term_link = \get_term_link( $term_id, 'category' );

		$this->request_term_url( $term_id );

		// Save callback to variable for proper removal.
		$redirect_callback = function ( $location ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new \Exception( 'REDIRECT:' . $location );
		};

		// Use exception to intercept redirect before exit() is called.
		\add_filter( 'wp_redirect', $redirect_callback );

		$redirect_location = null;
		try {
			Router::template_redirect();
		} catch ( \Exception $e ) {
			if ( 0 === strpos( $e->getMessage(), 'REDIRECT:' ) ) {
				$redirect_location = substr( $e->getMessage(), 9 );
			} else {
				throw $e;
			}
		}

		// Verify redirect was attempted to the correct term link.
		$this->assertNotNull( $redirect_location, 'Should attempt redirect for supported taxonomy term.' );
		$this->assertEquals( $term_link, $redirect_location, 'Should redirect to the term link.' );

		// Clean up.
		\remove_filter( 'wp_redirect', $redirect_callback );
		\wp_delete_term( $term_id, 'category' );
	}

	/**
	 * A `term_id` WP_Query derived from a tax query does not redirect the request.
	 *
	 * Polylang filters every request by its language term's term_taxonomy_id, and WP_Query
	 * copies that number into `term_id` verbatim, so it can be the term ID of a real category
	 * or tag. Only a term the URL itself names is ours to act on.
	 *
	 * @covers ::template_redirect
	 *
	 * @throws \Exception If a non-redirect exception is caught during template_redirect.
	 */
	public function test_derived_term_id_does_not_redirect() {
		$term = \wp_insert_term( 'Colliding Category', 'category' );
		$this->assertNotWPError( $term, 'Term creation should succeed.' );

		// A search, carrying a term ID the way WP_Query derives one from a tax query.
		$this->go_to( \home_url( '/?s=hello' ) );
		Query::get_instance()->__destruct();
		\set_query_var( 'term_id', $term['term_id'] );

		$redirect_callback = function ( $location ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new \Exception( 'REDIRECT:' . $location );
		};
		\add_filter( 'wp_redirect', $redirect_callback );

		global $wp_query;
		$redirect_location = null;

		try {
			Router::template_redirect();
		} catch ( \Exception $e ) {
			if ( 0 === strpos( $e->getMessage(), 'REDIRECT:' ) ) {
				$redirect_location = substr( $e->getMessage(), 9 );
			} else {
				throw $e;
			}
		}

		\remove_filter( 'wp_redirect', $redirect_callback );
		\wp_delete_term( $term['term_id'], 'category' );

		$this->assertNull( $redirect_location, 'A term ID the URL did not name must not redirect the request.' );
		$this->assertFalse( $wp_query->is_404(), 'A term ID the URL did not name must not 404 the request.' );
	}

	/**
	 * Test that the authorize_interaction rewrite rule is registered.
	 *
	 * @covers ::add_rewrite_rules
	 */
	public function test_authorize_interaction_rewrite_rule() {
		$this->set_permalink_structure( '/%postname%/' );

		Router::add_rewrite_rules();
		\flush_rewrite_rules();

		$rules = get_option( 'rewrite_rules' );

		$this->assertArrayHasKey( '^authorize_interaction/?$', $rules );
		$this->assertSame(
			'index.php?rest_route=/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions',
			$rules['^authorize_interaction/?$']
		);
	}

	/**
	 * Test that the webfinger rewrite rule is registered when no Webfinger plugin is active.
	 *
	 * @covers ::add_rewrite_rules
	 */
	public function test_webfinger_rewrite_rule() {
		$this->set_permalink_structure( '/%postname%/' );

		Router::add_rewrite_rules();
		\flush_rewrite_rules();

		$rules = get_option( 'rewrite_rules' );

		$this->assertArrayHasKey( '^\.well-known/webfinger/?$', $rules );
		$this->assertSame(
			'index.php?rest_route=/' . ACTIVITYPUB_REST_NAMESPACE . '/webfinger',
			$rules['^\.well-known/webfinger/?$']
		);
		$this->assertNotSame( $rules['^\.well-known/webfinger/?$'], $this->resolve_rewrite( $rules, '.well-known/webfinger/suffix' ) );
	}

	/**
	 * Test that the nodeinfo rewrite rule is registered when blog is public.
	 *
	 * @covers ::add_rewrite_rules
	 */
	public function test_nodeinfo_rewrite_rule() {
		$this->set_permalink_structure( '/%postname%/' );
		\update_option( 'blog_public', 1 );

		Router::add_rewrite_rules();
		\flush_rewrite_rules();

		$rules = get_option( 'rewrite_rules' );

		$this->assertArrayHasKey( '^\.well-known/nodeinfo/?$', $rules );
		$this->assertSame(
			'index.php?rest_route=/' . ACTIVITYPUB_REST_NAMESPACE . '/nodeinfo',
			$rules['^\.well-known/nodeinfo/?$']
		);
		$this->assertNotSame( $rules['^\.well-known/nodeinfo/?$'], $this->resolve_rewrite( $rules, '.well-known/nodeinfo/suffix' ) );
	}

	/**
	 * Test that the OAuth metadata rewrite rule only matches the bare well-known path.
	 *
	 * @covers ::add_rewrite_rules
	 */
	public function test_oauth_authorization_server_rewrite_rule() {
		$this->set_permalink_structure( '/%postname%/' );
		\update_option( 'activitypub_api', '1' );

		Router::add_rewrite_rules();
		\flush_rewrite_rules();

		$rules    = get_option( 'rewrite_rules' );
		$metadata = 'index.php?rest_route=/' . ACTIVITYPUB_REST_NAMESPACE . '/oauth/authorization-server-metadata';

		$this->assertSame( $metadata, $this->resolve_rewrite( $rules, '.well-known/oauth-authorization-server' ) );
		$this->assertSame( $metadata, $this->resolve_rewrite( $rules, '.well-known/oauth-authorization-server/' ) );
		$this->assertNotSame( $metadata, $this->resolve_rewrite( $rules, '.well-known/oauth-authorization-server/wp-api/indieauth/1.0' ) );
	}

	/**
	 * Test that the client configuration discovery is mapped to its REST route.
	 *
	 * @covers ::add_rewrite_rules
	 */
	public function test_client_config_rewrite_rule() {
		$this->set_permalink_structure( '/%postname%/' );
		\update_option( 'activitypub_api', '1' );

		Router::add_rewrite_rules();
		\flush_rewrite_rules();

		$rules     = get_option( 'rewrite_rules' );
		$discovery = 'index.php?rest_route=/' . ACTIVITYPUB_REST_NAMESPACE . '/client-config';

		$this->assertSame( $discovery, $this->resolve_rewrite( $rules, '.well-known/activitypub-client-config' ) );
		$this->assertSame( $discovery, $this->resolve_rewrite( $rules, '.well-known/activitypub-client-config/' ) );
		$this->assertNotSame( $discovery, $this->resolve_rewrite( $rules, '.well-known/activitypub-client-config/suffix' ) );
	}

	/**
	 * Test that the well-known API paths are no rewrite rules when the API is disabled.
	 *
	 * @covers ::add_rewrite_rules
	 */
	public function test_api_rewrite_rules_need_the_api() {
		global $wp_rewrite;

		$this->set_permalink_structure( '/%postname%/' );
		\delete_option( 'activitypub_api' );

		// Drop the two rules other tests added in this process, and keep all others.
		unset(
			$wp_rewrite->extra_rules_top['^\.well-known/oauth-authorization-server/?$'],
			$wp_rewrite->extra_rules_top['^\.well-known/activitypub-client-config/?$']
		);

		Router::add_rewrite_rules();
		\flush_rewrite_rules();

		$rules = get_option( 'rewrite_rules' );

		$this->assertArrayNotHasKey( '^\.well-known/oauth-authorization-server/?$', $rules );
		$this->assertArrayNotHasKey( '^\.well-known/activitypub-client-config/?$', $rules );
	}

	/**
	 * Test that turning the API on or off clears the stored rewrite rules.
	 *
	 * @covers ::init
	 * @covers ::reset_rewrite_rules
	 */
	public function test_api_option_change_resets_rewrite_rules() {
		$this->set_permalink_structure( '/%postname%/' );
		\delete_option( 'activitypub_api' );
		$this->assertNotEmpty( \get_option( 'rewrite_rules' ) );

		// The first save adds the option.
		\update_option( 'activitypub_api', '1' );
		$this->assertFalse( \get_option( 'rewrite_rules' ) );

		\flush_rewrite_rules();
		$this->assertNotEmpty( \get_option( 'rewrite_rules' ) );

		\update_option( 'activitypub_api', '0' );
		$this->assertFalse( \get_option( 'rewrite_rules' ) );
	}

	/**
	 * Return the query of the first rewrite rule matching a request path, the way WP::parse_request() matches.
	 *
	 * @param array  $rules   The rewrite rules.
	 * @param string $request The request path, relative to the home URL.
	 *
	 * @return string|null The matched query, or null if no rule matches.
	 */
	private function resolve_rewrite( $rules, $request ) {
		foreach ( $rules as $match => $query ) {
			if ( preg_match( "#^$match#", $request ) ) {
				return $query;
			}
		}

		return null;
	}

	/**
	 * Test that the actor rewrite rule is registered.
	 *
	 * @covers ::add_rewrite_rules
	 */
	public function test_actor_rewrite_rule() {
		$this->set_permalink_structure( '/%postname%/' );

		Router::add_rewrite_rules();
		\flush_rewrite_rules();

		$rules = get_option( 'rewrite_rules' );

		$this->assertArrayHasKey( '^@([\w\-\.]+)\/?$', $rules );
		$this->assertSame( 'index.php?actor=$matches[1]', $rules['^@([\w\-\.]+)\/?$'] );
	}

	/**
	 * Test that the activitypub_supported_taxonomies filter is actually used by the Router.
	 *
	 * This verifies that adding a custom taxonomy via the filter allows redirects for that taxonomy.
	 *
	 * @covers ::template_redirect
	 *
	 * @throws \Exception If a non-redirect exception is caught during template_redirect.
	 */
	public function test_filter_adds_custom_taxonomy_to_redirects() {
		// Register a custom taxonomy.
		\register_taxonomy(
			'custom_tax',
			'post',
			array(
				'public' => true,
				'label'  => 'Custom Tax',
			)
		);

		// Create a term in the custom taxonomy.
		$term = \wp_insert_term( 'Custom Term', 'custom_tax' );
		$this->assertNotWPError( $term, 'Term creation should succeed.' );

		$term_id   = $term['term_id'];
		$term_link = \get_term_link( $term_id, 'custom_tax' );

		$this->request_term_url( $term_id );

		// Save callbacks to variables for proper removal.
		$taxonomy_callback = function ( $taxonomies ) {
			$taxonomies[] = 'custom_tax';
			return $taxonomies;
		};
		$redirect_callback = function ( $location ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new \Exception( 'REDIRECT:' . $location );
		};

		// Add custom taxonomy to supported list via filter.
		\add_filter( 'activitypub_supported_taxonomies', $taxonomy_callback );

		// Use exception to intercept redirect before exit() is called.
		\add_filter( 'wp_redirect', $redirect_callback );

		$redirect_location = null;
		try {
			Router::template_redirect();
		} catch ( \Exception $e ) {
			if ( 0 === strpos( $e->getMessage(), 'REDIRECT:' ) ) {
				$redirect_location = substr( $e->getMessage(), 9 );
			} else {
				throw $e;
			}
		}

		// Verify redirect was attempted.
		$this->assertNotNull( $redirect_location, 'Should attempt redirect for custom taxonomy added via filter.' );
		$this->assertEquals( $term_link, $redirect_location, 'Should redirect to the custom taxonomy term link.' );

		// Clean up.
		\remove_filter( 'wp_redirect', $redirect_callback );
		\remove_filter( 'activitypub_supported_taxonomies', $taxonomy_callback );
		\wp_delete_term( $term_id, 'custom_tax' );
		\unregister_taxonomy( 'custom_tax' );
	}

	/**
	 * Test that ?actor=ID&stamp=ID URLs do not 404 in template_redirect.
	 *
	 * Stamp URLs use a numeric actor ID that does not match any username,
	 * so without a guard the router would 404 every FeatureAuthorization
	 * stamp before content negotiation runs.
	 *
	 * @covers ::template_redirect
	 */
	public function test_template_redirect_passes_through_stamp_urls() {
		\set_query_var( 'actor', '2' );
		\set_query_var( 'stamp', '47' );

		global $wp_query;
		$wp_query->is_404 = false;

		Router::template_redirect();

		$this->assertFalse( $wp_query->is_404(), 'Stamp URLs must not be 404\'d by the actor branch.' );

		\set_query_var( 'actor', null );
		\set_query_var( 'stamp', null );
	}
}
