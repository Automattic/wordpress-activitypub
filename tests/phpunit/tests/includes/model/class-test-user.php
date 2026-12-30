<?php
/**
 * Test file for Activitypub User.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Model;

use Activitypub\Model\User;
use Activitypub\Move;

use function Activitypub\get_rest_url_by_path;

/**
 * Test class for Activitypub User.
 *
 * @coversDefaultClass \Activitypub\Model\User
 */
class Test_User extends \WP_UnitTestCase {

	/**
	 * Test the Blog constructor.
	 *
	 * @covers ::__construct
	 */
	public function test___construct() {
		$old_domain = home_url( '/' );
		$new_domain = 'http://newdomain.com';
		\remove_filter( 'option_home', '_config_wp_home' );

		\add_filter( 'update_option_home', array( Move::class, 'change_domain' ), 10, 2 );
		\update_option( 'home', $new_domain );
		\remove_filter( 'update_option_home', array( Move::class, 'change_domain' ) );

		// New domain is set.
		$this->assertSame( 'http://newdomain.com/?author=1', ( new User( 1 ) )->get_id() );

		// Set up the old host.
		$_SERVER['HTTP_HOST'] = \wp_parse_url( $old_domain, PHP_URL_HOST );

		// User now returns old user actor.
		\add_action( 'activitypub_construct_model_actor', array( Move::class, 'maybe_initiate_old_user' ) );
		$user = ( new User( 1 ) )->to_array();

		// The port might be lost due to HTTP_HOST manipulation, so check base URL structure.
		$this->assertStringContainsString( '/?author=1', $user['id'] );
		$this->assertStringStartsWith( 'http://' . \wp_parse_url( $old_domain, PHP_URL_HOST ), $user['id'] );

		\remove_action( 'activitypub_construct_model_actor', array( Move::class, 'maybe_initiate_old_user' ) );

		// Clean up.
		\delete_option( 'activitypub_old_host' );
		\delete_option( 'activitypub_blog_user_old_host_data' );
		\update_option( 'home', $old_domain );
		\add_filter( 'option_home', '_config_wp_home' );
	}

	/**
	 * Test the activitypub capability.
	 */
	public function test_activitypub_cap() {
		$userdata = array(
			'user_email' => 'subscriber@example.com',
			'first_name' => 'Max',
			'last_name'  => 'Mustermann',
			'user_login' => 'subscriber',
			'user_pass'  => 'subscriber',
			'role'       => 'subscriber',
		);

		$user_id = wp_insert_user( $userdata );
		$can     = user_can( $user_id, 'activitypub' );

		$this->assertFalse( $can );

		$userdata = array(
			'user_email' => 'editor@example.com',
			'first_name' => 'Max',
			'last_name'  => 'Mustermann',
			'user_login' => 'editor',
			'user_pass'  => 'editor',
			'role'       => 'editor',
		);

		$user_id = wp_insert_user( $userdata );
		$can     = user_can( $user_id, 'activitypub' );

		$this->assertTrue( $can );
	}

	/**
	 * Test that on attachment pages the user avatar is returned.
	 *
	 * @ticket https://github.com/Automattic/wordpress-activitypub/issues/1459
	 * @covers ::get_icon
	 */
	public function test_icon() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$user    = User::from_wp_user( $user_id );

		// Add attachment.
		$attachment_id = self::factory()->attachment->create_upload_object( AP_TESTS_DIR . '/data/assets/test.jpg' );

		// Navigate to attachment page.
		$this->go_to( get_attachment_link( $attachment_id ) );

		$icon = $user->get_icon();

		$this->assertArrayHasKey( 'url', $icon );
		$this->assertNotSame( wp_get_attachment_url( $attachment_id ), $icon['url'] );
	}

	/**
	 * Ampersands in avatar URLs must survive actor-JSON serialization intact.
	 *
	 * The esc_url() function HTML-encodes `&` to `&#038;`, which corrupts
	 * multi-parameter URLs (e.g. Photon/Gravatar) in the machine-readable actor
	 * document. The non-display esc_url_raw() variant keeps the ampersand as-is.
	 *
	 * @ticket https://github.com/Automattic/wordpress-activitypub/issues/3566
	 * @covers ::get_icon
	 */
	public function test_get_icon_preserves_ampersands() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$user    = User::from_wp_user( $user_id );

		$avatar_url = 'https://i0.wp.com/example.com/avatar.jpg?resize=215&ssl=1';
		$filter     = static function ( $args ) use ( $avatar_url ) {
			$args['url'] = $avatar_url;
			return $args;
		};
		\add_filter( 'get_avatar_data', $filter );

		$icon = $user->get_icon();

		\remove_filter( 'get_avatar_data', $filter );

		$this->assertStringContainsString( 'resize=215&ssl=1', $icon['url'], 'The ampersand must survive as a real separator.' );
		$this->assertStringNotContainsString( '&#0', $icon['url'], 'The ampersand must not be HTML-entity-encoded in JSON output.' );
	}

	/**
	 * Tests the get_moved_to method.
	 *
	 * @covers ::get_moved_to
	 */
	public function test_get_moved_to() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$user    = User::from_wp_user( $user_id );

		// No value => should not even be set.
		$this->assertArrayNotHasKey( 'movedTo', $user->to_array( false ) );

		// Set movedTo.
		\update_user_option( $user_id, 'activitypub_moved_to', 'https://example.com' );

		$user = User::from_wp_user( $user_id )->to_array( false );
		$this->assertArrayHasKey( 'movedTo', $user );
		$this->assertSame( 'https://example.com', $user['movedTo'] );
	}

	/**
	 * The handle of a user leaves out the `www.` of the site only when the site owner chose so.
	 *
	 * @covers ::get_webfinger
	 */
	public function test_get_webfinger_without_www() {
		$home = static function () {
			return 'https://www.example.org';
		};
		\add_filter( 'pre_option_home', $home );

		$user_id = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_login' => 'handleauthor',
			)
		);
		$user    = User::from_wp_user( $user_id );

		$this->assertSame( 'handleauthor@www.example.org', $user->get_webfinger() );

		\update_option( 'activitypub_webfinger_without_www', '1' );
		$this->assertSame( 'handleauthor@example.org', $user->get_webfinger() );

		\remove_filter( 'pre_option_home', $home );
		\delete_option( 'activitypub_webfinger_without_www' );
	}

	/**
	 * Test that email-based usernames are properly sanitized for ActivityPub handles.
	 *
	 * @covers ::get_preferred_username
	 * @covers ::get_webfinger
	 */
	public function test_email_username_sanitization() {
		// Test with email-based login (e.g., from Site Kit Google login).
		$user_id = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_login' => 'testuser123@gmail.com',
			)
		);
		$user    = User::from_wp_user( $user_id );

		// Preferred username should be sanitized.
		$this->assertSame( 'testuser123gmail-com', $user->get_preferred_username() );

		// Webfinger should not have double @.
		$expected_webfinger = 'testuser123gmail-com@' . \wp_parse_url( \home_url(), \PHP_URL_HOST );
		$this->assertSame( $expected_webfinger, $user->get_webfinger() );

		// Test another email format.
		$user_id2 = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_login' => 'admin@googlemail.com',
			)
		);
		$user2    = User::from_wp_user( $user_id2 );

		$this->assertSame( 'admingooglemail-com', $user2->get_preferred_username() );

		// Test normal username (no email) remains unchanged.
		$user_id3 = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_login' => 'normaluser',
			)
		);
		$user3    = User::from_wp_user( $user_id3 );

		$this->assertSame( 'normaluser', $user3->get_preferred_username() );
	}

	/**
	 * Test get_image ignores a stored non-image attachment id.
	 *
	 * @covers ::get_image
	 */
	public function test_get_image_ignores_non_image_attachment() {
		$user_id       = self::factory()->user->create( array( 'role' => 'author' ) );
		$attachment_id = self::factory()->attachment->create( array( 'post_mime_type' => 'text/plain' ) );

		\update_user_option( $user_id, 'activitypub_header_image', $attachment_id );

		$this->assertNull( User::from_wp_user( $user_id )->get_image() );
	}

	/**
	 * Test get_image falls back to the theme header image for a stale non-image attachment id.
	 *
	 * @covers ::get_image
	 */
	public function test_get_image_falls_back_to_theme_header() {
		$user_id       = self::factory()->user->create( array( 'role' => 'author' ) );
		$attachment_id = self::factory()->attachment->create( array( 'post_mime_type' => 'text/plain' ) );

		\update_user_option( $user_id, 'activitypub_header_image', $attachment_id );
		\set_theme_mod( 'header_image', 'http://example.com/header.jpg' );

		$this->assertSame( 'http://example.com/header.jpg', User::from_wp_user( $user_id )->get_image()['url'] );

		\remove_theme_mod( 'header_image' );
	}

	/**
	 * Test that the OAuth endpoints are only advertised when the API is enabled.
	 *
	 * @covers ::get_endpoints
	 */
	public function test_oauth_endpoints_need_the_api() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );

		$oauth = array( 'oauthAuthorizationEndpoint', 'oauthTokenEndpoint', 'oauthRegistrationEndpoint' );

		\delete_option( 'activitypub_api' );
		$endpoints = User::from_wp_user( $user_id )->get_endpoints();

		foreach ( $oauth as $key ) {
			$this->assertArrayNotHasKey( $key, $endpoints );
		}
		$this->assertArrayHasKey( 'sharedInbox', $endpoints );

		\update_option( 'activitypub_api', '1' );
		$endpoints = User::from_wp_user( $user_id )->get_endpoints();

		foreach ( $oauth as $key ) {
			$this->assertArrayHasKey( $key, $endpoints );
		}
		$this->assertSame( get_rest_url_by_path( 'oauth/authorize' ), $endpoints['oauthAuthorizationEndpoint'] );
	}
}
