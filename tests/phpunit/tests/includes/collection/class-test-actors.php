<?php
/**
 * Test file for Activitypub Actors Collection.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Collection;

use Activitypub\Collection\Actors;

/**
 * Class Test_Actors
 *
 * @coversDefaultClass \Activitypub\Collection\Actors
 */
class Test_Actors extends \WP_UnitTestCase {
	/**
	 * Set up the test.
	 */
	public function set_up() {
		parent::set_up();

		update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
		add_option( 'activitypub_blog_identifier', 'blog' );
		add_user_meta( 1, 'activitypub_user_identifier', 'admin' );
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		parent::tear_down();

		\delete_option( 'activitypub_keypair_for_0' );
		\delete_option( 'activitypub_keypair_for_admin' );
		\delete_option( 'activitypub_blog_user_public_key' );
		\delete_option( 'activitypub_blog_user_private_key' );
		\delete_option( 'activitypub_actor_mode' );
		\delete_user_meta( 1, 'magic_sig_public_key' );
		\delete_user_meta( 1, 'magic_sig_private_key' );
	}

	/**
	 * Test get_by_id.
	 *
	 * @covers ::get_by_id
	 */
	public function test_get_by_id() {
		// External user.
		$user_id = 'obenland@mastodon.social';

		$actor = Actors::get_by_id( $user_id );
		$this->assertWPError( $actor );
	}

	/**
	 * The former Application id (-1) is no longer an actor and must not resolve.
	 *
	 * @covers ::get_by_id
	 */
	public function test_get_by_id_application_id_is_not_resolved() {
		$this->assertWPError( Actors::get_by_id( -1 ), 'The former Application id (-1) must not resolve to an actor.' );
	}

	/**
	 * The 'application' reservation must hold regardless of casing.
	 *
	 * The user lookups in get_id_by_username are case-insensitive, so a cased
	 * variant must not slip past the reservation and resolve to a real user.
	 *
	 * @covers ::get_id_by_username
	 */
	public function test_application_username_reservation_is_case_insensitive() {
		$user_id = self::factory()->user->create( array( 'user_login' => 'application' ) );

		$this->assertWPError( Actors::get_id_by_username( 'application' ) );
		$this->assertWPError( Actors::get_id_by_username( 'Application' ), 'Cased variants must not resolve to a real user named "application".' );

		\wp_delete_user( $user_id );
	}

	/**
	 * Test get_by_various.
	 *
	 * @dataProvider the_resource_provider
	 * @covers ::get_by_various
	 *
	 * @param string $item     The resource.
	 * @param string $expected The expected class.
	 */
	public function test_get_by_various( $item, $expected ) {
		$path = wp_parse_url( $item, PHP_URL_PATH ) ?? '';

		if ( str_starts_with( $path, '/blog/' ) ) {
			$host = wp_parse_url( $item, PHP_URL_HOST );
			add_filter(
				'home_url',
				// phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable, Generic.CodeAnalysis.UnusedFunctionParameter.Found
				function ( $url ) use ( $host ) {
					return 'http://' . $host . '/blog/';
				}
			);
		}

		$actors = Actors::get_by_resource( $item );
		$this->assertInstanceOf( $expected, $actors );
	}

	/**
	 * A blog identifier that was stored percent-encoded still resolves.
	 *
	 * @covers ::get_id_by_resource
	 */
	public function test_get_id_by_resource_with_encoded_blog_identifier() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
		\update_option( 'activitypub_blog_identifier', 'test-blog-%e2%9d%a4%ef%b8%8f' );

		$this->assertSame( Actors::BLOG_USER_ID, Actors::get_id_by_resource( 'acct:test-blog-%e2%9d%a4%ef%b8%8f@' . \wp_parse_url( \home_url(), \PHP_URL_HOST ) ) );
		// Remote clients encode with uppercase hex.
		$this->assertSame( Actors::BLOG_USER_ID, Actors::get_id_by_resource( 'acct:test-blog-%E2%9D%A4%EF%B8%8F@' . \wp_parse_url( \home_url(), \PHP_URL_HOST ) ) );
		// And some send the userpart unencoded.
		$this->assertSame( Actors::BLOG_USER_ID, Actors::get_id_by_resource( 'acct:test-blog-❤️@' . \wp_parse_url( \home_url(), \PHP_URL_HOST ) ) );

		\delete_option( 'activitypub_blog_identifier' );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * A user whose login is the encoded userpart without `%` does not take the blog's subject.
	 *
	 * @covers ::get_id_by_resource
	 */
	public function test_get_id_by_resource_decodes_before_user_lookup() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
		\update_option( 'activitypub_blog_identifier', 'renée' );
		$user_id = self::factory()->user->create( array( 'user_login' => 'renC3A9e' ) );
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );

		$this->assertSame( Actors::BLOG_USER_ID, Actors::get_id_by_resource( 'acct:ren%C3%A9e@' . \wp_parse_url( \home_url(), \PHP_URL_HOST ) ) );

		\delete_option( 'activitypub_blog_identifier' );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * An `acct:` resource whose host folds to nothing does not match the blog.
	 *
	 * @covers ::get_id_by_resource
	 */
	public function test_get_id_by_resource_rejects_empty_host() {
		\delete_option( 'activitypub_old_host' );

		foreach ( array( 'acct:*@.', 'acct:*@[]', 'acct:*@' ) as $webfinger_resource ) {
			$this->assertWPError( Actors::get_id_by_resource( $webfinger_resource ), $webfinger_resource );
		}
	}

	/**
	 * An `acct:` resource matches the blog host in its Unicode form, as A-label and in any case.
	 *
	 * @covers ::get_id_by_resource
	 * @dataProvider idn_resource_provider
	 *
	 * @param string $home               The home URL.
	 * @param string $webfinger_resource The WebFinger resource.
	 */
	public function test_get_id_by_resource_on_idn_domain( $home, $webfinger_resource ) {
		$set_home = static function () use ( $home ) {
			return $home;
		};
		\add_filter( 'pre_option_home', $set_home );

		$user_id = Actors::get_id_by_resource( $webfinger_resource );

		\remove_filter( 'pre_option_home', $set_home );

		$this->assertEquals( 1, $user_id );
	}

	/**
	 * Home URLs and resources on an internationalized domain.
	 *
	 * @return array[]
	 */
	public function idn_resource_provider() {
		return array(
			'unicode home, unicode resource' => array( 'https://café.example', 'acct:admin@café.example' ),
			'unicode home, a-label resource' => array( 'https://café.example', 'acct:admin@xn--caf-dma.example' ),
			'a-label home, unicode resource' => array( 'https://xn--caf-dma.example', 'acct:admin@café.example' ),
			'a-label home, upper case'       => array( 'https://xn--caf-dma.example', 'acct:admin@XN--CAF-DMA.example' ),
			'ascii home, upper case'         => array( 'https://example.org', 'acct:admin@EXAMPLE.ORG' ),
		);
	}

	/**
	 * Resource provider.
	 *
	 * @return array[]
	 */
	public function the_resource_provider() {
		$home_url       = \home_url();
		$home_host      = \wp_parse_url( $home_url, PHP_URL_HOST );
		$https_home_url = \str_replace( 'http://', 'https://', $home_url );

		return array(
			array( $home_url . '/?author=1', 'Activitypub\Model\User' ),
			array( $https_home_url . '/?author=1', 'Activitypub\Model\User' ),
			array( \rtrim( $https_home_url, '/' ) . '?author=1', 'Activitypub\Model\User' ),
			array( $home_url . '/?author=7', 'WP_Error' ),
			array( 'acct:admin@' . $home_host, 'Activitypub\Model\User' ),
			array( 'acct:blog@' . $home_host, 'Activitypub\Model\Blog' ),
			array( 'acct:*@' . $home_host, 'Activitypub\Model\Blog' ),
			array( 'acct:_@' . $home_host, 'Activitypub\Model\Blog' ),
			array( 'acct:aksd@' . $home_host, 'WP_Error' ),
			array( 'acct:application@' . $home_host, 'WP_Error' ),
			array( 'admin@' . $home_host, 'Activitypub\Model\User' ),
			array( $home_url . '/@admin', 'Activitypub\Model\User' ),
			array( $home_url . '/@blog', 'Activitypub\Model\Blog' ),
			array( $https_home_url . '/@blog', 'Activitypub\Model\Blog' ),
			array( $home_url . '/@blog/', 'Activitypub\Model\Blog' ),
			array( $home_url . '/blog/@blog', 'Activitypub\Model\Blog' ),
			array( $home_url . '/blog/@blog/', 'Activitypub\Model\Blog' ),
			array( $home_url . '/error/@blog', 'WP_Error' ),
			array( $home_url . '/error/@blog/', 'WP_Error' ),
			array( $home_url . '/', 'Activitypub\Model\Blog' ),
			array( \rtrim( $home_url, '/' ), 'Activitypub\Model\Blog' ),
			array( $https_home_url . '/', 'Activitypub\Model\Blog' ),
			array( \rtrim( $https_home_url, '/' ), 'Activitypub\Model\Blog' ),
			array( $home_url . '/@blog/s', 'WP_Error' ),
			array( $home_url . '/@blogs/', 'WP_Error' ),
			array( 'https://remote.example/@admin', 'WP_Error' ),
			array( 'https://remote.example/@blog', 'WP_Error' ),
		);
	}

	/**
	 * The WordPress address does not resolve to the blog actor.
	 *
	 * @covers ::get_id_by_resource
	 */
	public function test_get_id_by_resource_ignores_site_url() {
		$site_url = function () {
			return 'https://shared.example/site';
		};
		\add_filter( 'site_url', $site_url );

		$result = Actors::get_id_by_resource( 'https://shared.example/site' );

		\remove_filter( 'site_url', $site_url );

		$this->assertWPError( $result );
	}

	/**
	 * Test get_type_by_id()
	 *
	 * @covers ::get_type_by_id
	 */
	public function test_get_type_by_id() {
		$this->assertSame( 'blog', Actors::get_type_by_id( Actors::BLOG_USER_ID ) );
		$this->assertSame( 'user', Actors::get_type_by_id( 1 ) );
		$this->assertSame( 'user', Actors::get_type_by_id( 2 ) );
	}

	/**
	 * Test if Actor mode will be respected properly
	 *
	 * @covers ::get_type_by_id
	 */
	public function test_disabled_blog_profile() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$resource = \home_url( '/@blog' );

		$this->assertEquals( 'Activitypub\Model\Blog', get_class( Actors::get_by_resource( $resource ) ) );

		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_MODE );

		$this->assertWPError( Actors::get_by_resource( $resource ) );
	}

	/**
	 * Test signature creation.
	 *
	 * @covers ::get_keypair
	 * @covers ::get_public_key
	 * @covers ::get_private_key
	 */
	public function test_signature_creation() {
		$key_pair    = Actors::get_keypair( 1 );
		$public_key  = Actors::get_public_key( 1 );
		$private_key = Actors::get_private_key( 1 );

		$this->assertNotEmpty( $key_pair );
		$this->assertEquals( $key_pair['public_key'], $public_key );
		$this->assertEquals( $key_pair['private_key'], $private_key );
	}

	/**
	 * Test signature legacy.
	 *
	 * @covers ::get_keypair
	 */
	public function test_signature_legacy() {
		$public_key  = 'public key 1';
		$private_key = 'private key 1';

		\update_user_meta( 1, 'magic_sig_public_key', $public_key );
		\update_user_meta( 1, 'magic_sig_private_key', $private_key );

		$key_pair = Actors::get_keypair( 1 );

		$this->assertNotEmpty( $key_pair );
		$this->assertEquals( $key_pair['public_key'], $public_key );
		$this->assertEquals( $key_pair['private_key'], $private_key );

		// Check blog user.
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
		\delete_option( 'activitypub_actor_mode' );

		$public_key  = 'public key ' . Actors::BLOG_USER_ID;
		$private_key = 'private key ' . Actors::BLOG_USER_ID;

		\delete_option( 'activitypub_keypair_for_0' );

		\add_option( 'activitypub_blog_user_public_key', $public_key );
		\add_option( 'activitypub_blog_user_private_key', $private_key );

		$key_pair = Actors::get_keypair( Actors::BLOG_USER_ID );

		$this->assertNotEmpty( $key_pair );
		$this->assertEquals( $key_pair['public_key'], $public_key );
		$this->assertEquals( $key_pair['private_key'], $private_key );
	}

	/**
	 * Test signature consistency.
	 *
	 * @covers ::get_keypair
	 */
	public function test_signature_consistency() {
		$public_key  = 'public key 1';
		$private_key = 'private key 1';

		\update_user_meta( 1, 'magic_sig_public_key', $public_key );
		\update_user_meta( 1, 'magic_sig_private_key', $private_key );

		$key_pair = Actors::get_keypair( 1 );

		$this->assertNotEmpty( $key_pair );
		$this->assertEquals( $key_pair['public_key'], $public_key );
		$this->assertEquals( $key_pair['private_key'], $private_key );

		\update_user_meta( 1, 'magic_sig_public_key', $public_key . '-update' );
		\update_user_meta( 1, 'magic_sig_private_key', $private_key . '-update' );

		$key_pair = Actors::get_keypair( 1 );

		$this->assertNotEmpty( $key_pair );
		$this->assertEquals( $key_pair['public_key'], $public_key );
		$this->assertEquals( $key_pair['private_key'], $private_key );
	}

	/**
	 * Test signature consistency 2.
	 *
	 * @covers ::get_keypair
	 */
	public function test_signature_consistency2() {
		$key_pair    = Actors::get_keypair( 1 );
		$public_key  = Actors::get_public_key( 1 );
		$private_key = Actors::get_private_key( 1 );

		$this->assertNotEmpty( $key_pair );
		$this->assertEquals( $key_pair['public_key'], $public_key );
		$this->assertEquals( $key_pair['private_key'], $private_key );

		\update_user_meta( 1, 'magic_sig_public_key', 'test' );
		\update_user_meta( 1, 'magic_sig_private_key', 'test' );

		$key_pair = Actors::get_keypair( 1 );

		$this->assertNotEmpty( $key_pair );
		$this->assertEquals( $key_pair['public_key'], $public_key );
		$this->assertEquals( $key_pair['private_key'], $private_key );
	}

	/**
	 * Test activitypub_pre_get_by_id filter.
	 *
	 * @covers ::get_by_id
	 */
	public function test_pre_get_by_id_filter() {
		$custom_id = -1000001;

		// Without filter, the custom ID should return a WP_Error.
		$result = Actors::get_by_id( $custom_id );
		$this->assertWPError( $result );

		// With filter, we can return a custom actor.
		$filter = function ( $pre, $user_id ) use ( $custom_id ) {
			if ( $custom_id === $user_id ) {
				return new \Activitypub\Model\Blog();
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_get_by_id', $filter, 10, 2 );

		$result = Actors::get_by_id( $custom_id );
		$this->assertInstanceOf( 'Activitypub\Model\Blog', $result );

		// Ensure non-matching IDs still work normally.
		$result = Actors::get_by_id( Actors::BLOG_USER_ID );
		$this->assertInstanceOf( 'Activitypub\Model\Blog', $result );

		\remove_filter( 'activitypub_pre_get_by_id', $filter );
	}

	/**
	 * Test show_social_graph for blog user.
	 *
	 * @covers ::show_social_graph
	 */
	public function test_show_social_graph_blog_user() {
		// Default should be to show social graph.
		$this->assertTrue( Actors::show_social_graph( Actors::BLOG_USER_ID ) );

		// Test with option set to hide social graph.
		\update_option( 'activitypub_hide_social_graph', '1' );
		$this->assertFalse( Actors::show_social_graph( Actors::BLOG_USER_ID ) );

		// Test with option set to show social graph explicitly.
		\update_option( 'activitypub_hide_social_graph', '0' );
		$this->assertTrue( Actors::show_social_graph( Actors::BLOG_USER_ID ) );

		// Clean up.
		\delete_option( 'activitypub_hide_social_graph' );
	}

	/**
	 * Test show_social_graph for regular user.
	 *
	 * @covers ::show_social_graph
	 */
	public function test_show_social_graph_regular_user() {
		$user_id = 1;

		// Default should be to show social graph.
		$this->assertTrue( Actors::show_social_graph( $user_id ) );

		// Test with user option set to hide social graph.
		\update_user_option( $user_id, 'activitypub_hide_social_graph', '1' );
		$this->assertFalse( Actors::show_social_graph( $user_id ) );

		// Test with user option set to show social graph explicitly.
		\update_user_option( $user_id, 'activitypub_hide_social_graph', '0' );
		$this->assertTrue( Actors::show_social_graph( $user_id ) );

		// Clean up.
		\delete_user_option( $user_id, 'activitypub_hide_social_graph' );
	}

	/**
	 * Test show_social_graph with various user IDs.
	 *
	 * @covers ::show_social_graph
	 */
	public function test_show_social_graph_various_users() {
		// Test with blog user as integer.
		$this->assertTrue( Actors::show_social_graph( 0 ) );

		// Test with blog user and hide option set.
		\update_option( 'activitypub_hide_social_graph', '1' );
		$this->assertFalse( Actors::show_social_graph( 0 ) );

		// Test that regular user is not affected by blog option.
		$user_id = 1;
		$this->assertTrue( Actors::show_social_graph( $user_id ) );

		// Test that blog user is not affected by user option.
		\update_user_option( $user_id, 'activitypub_hide_social_graph', '1' );
		\update_option( 'activitypub_hide_social_graph', '0' );
		$this->assertTrue( Actors::show_social_graph( Actors::BLOG_USER_ID ) );
		$this->assertFalse( Actors::show_social_graph( $user_id ) );

		// Clean up.
		\delete_option( 'activitypub_hide_social_graph' );
		\delete_user_option( $user_id, 'activitypub_hide_social_graph' );
	}

	/**
	 * Test that the number of users can be limited, and that all are returned by default.
	 *
	 * @covers ::get_collection
	 */
	public function test_get_collection_number() {
		self::factory()->user->create_many( 3, array( 'role' => 'author' ) );

		$this->assertCount( 2, Actors::get_collection( 2 ) );
		$this->assertGreaterThanOrEqual( 3, \count( Actors::get_collection() ) );
	}
}
