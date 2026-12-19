<?php
/**
 * Test file for WebFinger integration.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Integration;

use Activitypub\Application;
use Activitypub\Collection\Actors;
use Activitypub\Integration\Webfinger;

/**
 * Test class for WebFinger integration.
 *
 * @coversDefaultClass \Activitypub\Integration\Webfinger
 */
class Test_Webfinger extends \WP_UnitTestCase {
	/**
	 * Test user IDs.
	 *
	 * @var array
	 */
	protected static $user_ids = array();

	/**
	 * Create fake data before tests run.
	 *
	 * @param \WP_UnitTest_Factory $factory Helper that creates fake data.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		// Create test users with different roles.
		self::$user_ids['author'] = $factory->user->create(
			array(
				'role'         => 'author',
				'user_login'   => 'testauthor',
				'display_name' => 'Test Author',
			)
		);

		self::$user_ids['admin'] = $factory->user->create(
			array(
				'role'         => 'administrator',
				'user_login'   => 'testadmin',
				'display_name' => 'Test Admin',
			)
		);

		// Give users activitypub capability.
		$author = get_user_by( 'id', self::$user_ids['author'] );
		$author->add_cap( 'activitypub' );

		$admin = get_user_by( 'id', self::$user_ids['admin'] );
		$admin->add_cap( 'activitypub' );
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down() {
		// Remove filters that may have been added during tests.
		\remove_filter( 'webfinger_user_data', array( Webfinger::class, 'add_user_discovery' ), 1 );
		\remove_filter( 'webfinger_data', array( Webfinger::class, 'add_pseudo_user_discovery' ), 1 );
		\remove_filter( 'webfinger_user_data', array( Webfinger::class, 'add_interaction_links' ), 1 );
		\remove_filter( 'webfinger_data', array( Webfinger::class, 'add_interaction_links' ), 1 );
		\remove_filter( 'webfinger_data', array( Application::class, 'add_webfinger_discovery' ), 2 );
		\remove_filter( 'webfinger_user_query', array( Webfinger::class, 'skip_blog_handle' ) );
		\delete_option( 'activitypub_actor_mode' );
		\delete_option( 'activitypub_blog_identifier' );

		parent::tear_down();
	}

	/**
	 * Test init method registers hooks correctly.
	 *
	 * @covers ::init
	 */
	public function test_init_registers_hooks() {
		// Initialize WebFinger integration.
		Webfinger::init();

		// Check that hooks are registered.
		$this->assertNotFalse( has_filter( 'webfinger_user_data', array( Webfinger::class, 'add_user_discovery' ) ) );
		$this->assertNotFalse( has_filter( 'webfinger_data', array( Webfinger::class, 'add_pseudo_user_discovery' ) ) );
		$this->assertNotFalse( has_filter( 'webfinger_data', array( Webfinger::class, 'add_interaction_links' ) ) );
		$this->assertNotFalse( has_filter( 'webfinger_user_query', array( Webfinger::class, 'skip_blog_handle' ) ) );
	}

	/**
	 * Data for test_skip_blog_handle.
	 *
	 * @return array[] Actor mode, resource, scheme and whether the user query is kept.
	 */
	public function data_skip_blog_handle() {
		$host = \wp_parse_url( \home_url(), PHP_URL_HOST );

		return array(
			'blog handle in blog mode'        => array( ACTIVITYPUB_BLOG_MODE, 'acct:kitchen@' . $host, 'acct', false ),
			'blog handle with user actors'    => array( ACTIVITYPUB_ACTOR_AND_BLOG_MODE, 'acct:kitchen@' . $host, 'acct', false ),
			'user handle'                     => array( ACTIVITYPUB_ACTOR_AND_BLOG_MODE, 'acct:testauthor@' . $host, 'acct', true ),
			'blog handle with blog actor off' => array( ACTIVITYPUB_ACTOR_MODE, 'acct:kitchen@' . $host, 'acct', true ),
			'_ handle with blog actor off'    => array( ACTIVITYPUB_ACTOR_MODE, 'acct:_@' . $host, 'acct', true ),
			'_ handle in blog mode'           => array( ACTIVITYPUB_BLOG_MODE, 'acct:_@' . $host, 'acct', false ),
			'blog URL, not an acct handle'    => array( ACTIVITYPUB_BLOG_MODE, \home_url( '/@kitchen' ), 'https', true ),
		);
	}

	/**
	 * A user the WebFinger plugin would find by the blog handle, through a custom WebFinger name,
	 * login or nicename, does not take the handle over: the blog profile answers for it.
	 *
	 * @dataProvider data_skip_blog_handle
	 * @covers ::skip_blog_handle
	 *
	 * @param string $mode   The actor mode.
	 * @param string $uri    The WebFinger resource.
	 * @param string $scheme The scheme of the resource.
	 * @param bool   $kept   Whether the user query is kept.
	 */
	public function test_skip_blog_handle( $mode, $uri, $scheme, $kept ) {
		\update_option( 'activitypub_actor_mode', $mode );
		\update_option( 'activitypub_blog_identifier', 'kitchen' );

		$args = array(
			'search'         => 'kitchen',
			'search_columns' => array( 'user_nicename', 'user_login' ),
		);

		$this->assertSame( $kept ? $args : array(), Webfinger::skip_blog_handle( $args, $uri, $scheme ) );
	}

	/**
	 * Test add_user_discovery method.
	 *
	 * @covers ::add_user_discovery
	 */
	public function test_add_user_discovery() {
		$user        = get_user_by( 'id', self::$user_ids['author'] );
		$actor       = Actors::get_by_id( $user->ID );
		$uri         = 'acct:' . $user->user_login . '@' . wp_parse_url( home_url(), PHP_URL_HOST );
		$initial_jrd = array(
			'subject' => $uri,
			'aliases' => array(),
			'links'   => array(),
		);

		$result = Webfinger::add_user_discovery( $initial_jrd, $uri, $user );

		// Check subject is set correctly.
		$this->assertArrayHasKey( 'subject', $result );
		$this->assertStringContainsString( 'acct:', $result['subject'] );
		$this->assertStringContainsString( $user->user_login, $result['subject'] );

		// Check aliases are added.
		$this->assertArrayHasKey( 'aliases', $result );
		$this->assertIsArray( $result['aliases'] );
		$this->assertContains( $actor->get_id(), $result['aliases'] );
		$this->assertContains( $actor->get_url(), $result['aliases'] );

		// Check that aliases are unique.
		$this->assertCount( count( $result['aliases'] ), array_unique( $result['aliases'] ) );

		// Check that ActivityPub self link is added.
		$self_link = null;
		foreach ( $result['links'] as $link ) {
			if ( 'self' === $link['rel'] && 'application/activity+json' === $link['type'] ) {
				$self_link = $link;
				break;
			}
		}
		$this->assertNotNull( $self_link, 'Should have ActivityPub self link' );
		$this->assertEquals( $actor->get_id(), $self_link['href'] );
	}

	/**
	 * Test add_user_discovery with invalid user.
	 *
	 * @covers ::add_user_discovery
	 */
	public function test_add_user_discovery_with_invalid_user() {
		$user = get_user_by( 'id', 99999 ); // Non-existent user.
		if ( ! $user ) {
			$user = new \WP_User();
		}

		$initial_jrd = array(
			'subject' => 'acct:invalid@example.com',
			'aliases' => array(),
			'links'   => array(),
		);

		$result = Webfinger::add_user_discovery( $initial_jrd, 'acct:invalid@example.com', $user );

		// Should return original jrd unchanged.
		$this->assertEquals( $initial_jrd, $result );
	}

	/**
	 * Test add_pseudo_user_discovery method.
	 *
	 * @covers ::add_pseudo_user_discovery
	 */
	public function test_add_pseudo_user_discovery() {
		$user = get_user_by( 'id', self::$user_ids['author'] );
		$uri  = 'acct:' . $user->user_login . '@' . wp_parse_url( home_url(), PHP_URL_HOST );

		$initial_jrd = array(
			'subject' => $uri,
			'aliases' => array(),
			'links'   => array(),
		);

		$result = Webfinger::add_pseudo_user_discovery( $initial_jrd, $uri );

		// Check that result is an array (not WP_Error).
		$this->assertIsArray( $result );

		// Check subject is set.
		$this->assertArrayHasKey( 'subject', $result );
		$this->assertStringContainsString( 'acct:', $result['subject'] );

		// Check aliases are set.
		$this->assertArrayHasKey( 'aliases', $result );
		$this->assertIsArray( $result['aliases'] );
		$this->assertGreaterThan( 0, count( $result['aliases'] ) );

		// Check links are set.
		$this->assertArrayHasKey( 'links', $result );
		$this->assertIsArray( $result['links'] );
		$this->assertGreaterThan( 0, count( $result['links'] ) );

		// Check for ActivityPub self link.
		$has_activitypub_link = false;
		foreach ( $result['links'] as $link ) {
			if ( 'self' === $link['rel'] && 'application/activity+json' === $link['type'] ) {
				$has_activitypub_link = true;
				break;
			}
		}
		$this->assertTrue( $has_activitypub_link, 'Should have ActivityPub self link' );

		// Check for profile page link.
		$has_profile_link = false;
		foreach ( $result['links'] as $link ) {
			if ( 'http://webfinger.net/rel/profile-page' === $link['rel'] ) {
				$has_profile_link = true;
				break;
			}
		}
		$this->assertTrue( $has_profile_link, 'Should have profile page link' );
	}

	/**
	 * On an internationalized domain the `acct:` subject uses the A-label.
	 *
	 * @covers ::add_user_discovery
	 * @covers ::add_pseudo_user_discovery
	 */
	public function test_subject_uses_a_label() {
		$set_home = static function () {
			return 'https://café.example';
		};
		\add_filter( 'pre_option_home', $set_home );

		$user    = get_user_by( 'id', self::$user_ids['author'] );
		$subject = 'acct:' . $user->user_login . '@xn--caf-dma.example';

		$user_jrd   = Webfinger::add_user_discovery( array(), $subject, $user );
		$pseudo_jrd = Webfinger::add_pseudo_user_discovery( array(), $subject );

		\remove_filter( 'pre_option_home', $set_home );

		$this->assertSame( $subject, $user_jrd['subject'] );
		$this->assertSame( $subject, $pseudo_jrd['subject'] );
	}

	/**
	 * The blog subject on an internationalized domain resolves back to the blog.
	 *
	 * @covers ::add_pseudo_user_discovery
	 */
	public function test_blog_subject_resolves_on_idn_domain() {
		$set_home = static function () {
			return 'https://café.example';
		};
		\add_filter( 'pre_option_home', $set_home );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );

		$jrd = Webfinger::add_pseudo_user_discovery( array(), 'https://café.example' );

		$this->assertSame( Actors::BLOG_USER_ID, Actors::get_id_by_resource( $jrd['subject'] ) );

		\remove_filter( 'pre_option_home', $set_home );
		\delete_option( 'activitypub_actor_mode' );
	}

	/**
	 * Without `www.` in the handles, a lookup in either form answers with the short handle.
	 *
	 * Mastodon looks up the handle on the host of the profile, then checks the subject it gets
	 * on the host of that subject. Both lookups have to agree on the subject.
	 *
	 * @covers ::add_pseudo_user_discovery
	 */
	public function test_subject_without_www() {
		$set_home = static function () {
			return 'https://www.example.org';
		};
		\add_filter( 'pre_option_home', $set_home );
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
		\update_option( 'activitypub_blog_identifier', 'news' );
		\update_option( 'activitypub_webfinger_without_www', '1' );

		$long  = Webfinger::add_pseudo_user_discovery( array(), 'acct:news@www.example.org' );
		$short = Webfinger::add_pseudo_user_discovery( array(), 'acct:news@example.org' );

		\remove_filter( 'pre_option_home', $set_home );
		\delete_option( 'activitypub_webfinger_without_www' );

		$this->assertSame( 'acct:news@example.org', $long['subject'] );
		$this->assertSame( 'acct:news@example.org', $short['subject'] );
		$this->assertSame( $long['links'][0]['href'], $short['links'][0]['href'] );
	}

	/**
	 * Test add_pseudo_user_discovery with invalid resource.
	 *
	 * @covers ::add_pseudo_user_discovery
	 */
	public function test_add_pseudo_user_discovery_with_invalid_resource() {
		$initial_jrd = array(
			'subject' => 'acct:invalid@invalid.example',
			'aliases' => array(),
			'links'   => array(),
		);

		$result = Webfinger::add_pseudo_user_discovery( $initial_jrd, 'acct:invalid@invalid.example' );

		// Should return WP_Error for invalid resource.
		$this->assertInstanceOf( 'WP_Error', $result );
	}

	/**
	 * Test add_interaction_links method.
	 *
	 * @covers ::add_interaction_links
	 */
	public function test_add_interaction_links() {
		$user = get_user_by( 'id', self::$user_ids['author'] );
		$uri  = 'acct:' . $user->user_login . '@' . wp_parse_url( home_url(), PHP_URL_HOST );

		$initial_jrd = array(
			'subject' => $uri,
			'aliases' => array(),
			'links'   => array(),
		);

		$result = Webfinger::add_interaction_links( $initial_jrd );

		// Check that links were added.
		$this->assertArrayHasKey( 'links', $result );
		$this->assertIsArray( $result['links'] );

		// Count interaction links added.
		$interaction_link_count = 0;
		$found_rels             = array();

		foreach ( $result['links'] as $link ) {
			if ( isset( $link['template'] ) ) {
				++$interaction_link_count;
				$found_rels[] = $link['rel'];
			}
		}

		// Should have added 3 interaction links.
		$this->assertEquals( 3, $interaction_link_count );

		// Check for OStatus subscribe link.
		$this->assertContains( 'http://ostatus.org/schema/1.0/subscribe', $found_rels );

		// Check for FEP-3b86 Create link.
		$this->assertContains( 'https://w3id.org/fep/3b86/Create', $found_rels );

		// Check for FEP-3b86 Follow link.
		$this->assertContains( 'https://w3id.org/fep/3b86/Follow', $found_rels );
	}

	/**
	 * Test interaction links have correct templates.
	 *
	 * @covers ::add_interaction_links
	 */
	public function test_add_interaction_links_templates() {
		$initial_jrd = array( 'links' => array() );
		$result      = Webfinger::add_interaction_links( $initial_jrd );

		// Check templates contain required placeholders.
		foreach ( $result['links'] as $link ) {
			if ( ! isset( $link['template'] ) ) {
				continue;
			}

			$this->assertIsString( $link['template'] );
			$this->assertStringContainsString( 'interactions', $link['template'] );

			// Check that template has the right placeholder based on rel.
			if ( 'http://ostatus.org/schema/1.0/subscribe' === $link['rel'] ) {
				$this->assertStringContainsString( '{uri}', $link['template'] );
			} elseif ( 'https://w3id.org/fep/3b86/Create' === $link['rel'] ) {
				$this->assertStringContainsString( '{inReplyTo}', $link['template'] );
				$this->assertStringContainsString( 'intent=create', $link['template'] );
			} elseif ( 'https://w3id.org/fep/3b86/Follow' === $link['rel'] ) {
				$this->assertStringContainsString( '{object}', $link['template'] );
				$this->assertStringContainsString( 'intent=follow', $link['template'] );
			}
		}
	}

	/**
	 * Test that Application WebFinger filter overrides the WP_Error from
	 * add_pseudo_user_discovery for the application resource.
	 *
	 * Integration\Webfinger::add_pseudo_user_discovery (priority 1) returns
	 * WP_Error for 'application' because it is not in the Actors collection.
	 * Application::add_webfinger_discovery (priority 2) must run afterward
	 * and replace the error with valid JRD data.
	 *
	 * @covers \Activitypub\Application::add_webfinger_discovery
	 */
	public function test_application_webfinger_overrides_pseudo_user_error() {
		// Register both filters as they would be in production.
		Webfinger::init();
		Application::init();

		$uri = 'acct:' . Application::USERNAME . '@' . \wp_parse_url( \home_url(), PHP_URL_HOST );
		$jrd = array(
			'subject' => $uri,
			'aliases' => array(),
			'links'   => array(),
		);

		$result = \apply_filters( 'webfinger_data', $jrd, $uri );

		// Must be an array (not WP_Error) with the correct subject.
		$this->assertIsArray( $result, 'Application WebFinger should return valid JRD, not WP_Error.' );
		$this->assertArrayHasKey( 'subject', $result );
		$this->assertStringContainsString( Application::USERNAME, $result['subject'] );

		// Must have an ActivityPub self link pointing to the Application ID.
		$self_link = null;
		foreach ( $result['links'] as $link ) {
			if ( 'self' === $link['rel'] && 'application/activity+json' === $link['type'] ) {
				$self_link = $link;
				break;
			}
		}
		$this->assertNotNull( $self_link, 'Should have ActivityPub self link.' );
		$this->assertEquals( Application::get_id(), $self_link['href'] );
	}

	/**
	 * Test that methods are static.
	 *
	 * @covers ::init
	 * @covers ::add_user_discovery
	 * @covers ::add_pseudo_user_discovery
	 * @covers ::add_interaction_links
	 */
	public function test_methods_are_static() {
		$reflection = new \ReflectionClass( Webfinger::class );

		$methods = array( 'init', 'add_user_discovery', 'add_pseudo_user_discovery', 'add_interaction_links' );

		foreach ( $methods as $method_name ) {
			$method = $reflection->getMethod( $method_name );
			$this->assertTrue( $method->isStatic(), "Method {$method_name} should be static" );
		}
	}

	/**
	 * Test integration with actual WordPress hooks.
	 *
	 * @covers ::init
	 * @covers ::add_user_discovery
	 * @covers ::add_pseudo_user_discovery
	 * @covers ::add_interaction_links
	 */
	public function test_integration_with_hooks() {
		// Initialize the integration.
		Webfinger::init();

		$user = get_user_by( 'id', self::$user_ids['author'] );
		$uri  = 'acct:' . $user->user_login . '@' . wp_parse_url( home_url(), PHP_URL_HOST );

		$initial_jrd = array(
			'subject' => $uri,
			'aliases' => array(),
			'links'   => array(),
		);

		// Test webfinger_user_data filter.
		$user_data = apply_filters( 'webfinger_user_data', $initial_jrd, $uri, $user );
		$this->assertArrayHasKey( 'subject', $user_data );
		$this->assertArrayHasKey( 'aliases', $user_data );
		$this->assertArrayHasKey( 'links', $user_data );

		// Test webfinger_data filter.
		$data = apply_filters( 'webfinger_data', $initial_jrd, $uri );
		if ( ! is_wp_error( $data ) ) {
			$this->assertArrayHasKey( 'links', $data );
		}
	}
}
