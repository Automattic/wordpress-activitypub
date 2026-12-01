<?php
/**
 * Test file for OAuth Client class.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\OAuth;

use Activitypub\Http;
use Activitypub\OAuth\Client;
use Activitypub\OAuth\Scope;
use Activitypub\OAuth\Token;
use Activitypub\Post_Types;

/**
 * Test class for OAuth Client.
 *
 * @coversDefaultClass \Activitypub\OAuth\Client
 *
 * @group activitypub
 * @group oauth
 */
class Test_Client extends \WP_UnitTestCase {

	/**
	 * Created client IDs for cleanup.
	 *
	 * @var array
	 */
	protected $created_clients = array();

	/**
	 * Set up the test.
	 */
	public function set_up() {
		parent::set_up();

		// Register OAuth post types.
		Post_Types::register_oauth_post_types();
	}

	/**
	 * Tear down the test.
	 */
	public function tear_down() {
		// Clean up created clients.
		foreach ( $this->created_clients as $client_id ) {
			Client::delete( $client_id );
		}
		$this->created_clients = array();

		parent::tear_down();
	}

	/**
	 * Helper to create a client and track it for cleanup.
	 *
	 * @param array $data Client registration data.
	 * @return array|WP_Error Client credentials.
	 */
	protected function create_client( $data ) {
		$result = Client::register( $data );
		if ( ! is_wp_error( $result ) ) {
			$this->created_clients[] = $result['client_id'];
		}
		return $result;
	}

	/**
	 * Test generate_client_id produces UUID v4 format.
	 *
	 * @covers ::generate_client_id
	 */
	public function test_generate_client_id() {
		$client_id = Client::generate_client_id();

		// UUID v4 format: xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx.
		$this->assertMatchesRegularExpression(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
			$client_id
		);
	}

	/**
	 * Test generate_client_secret.
	 *
	 * @covers ::generate_client_secret
	 */
	public function test_generate_client_secret() {
		$secret = Client::generate_client_secret();

		// Should be 64 hex characters (32 bytes).
		$this->assertEquals( 64, strlen( $secret ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]+$/', $secret );
	}

	/**
	 * Test register method creates public client.
	 *
	 * @covers ::register
	 */
	public function test_register_public_client() {
		$result = $this->create_client(
			array(
				'name'          => 'Test Public Client',
				'redirect_uris' => array( 'https://example.com/callback' ),
				'is_public'     => true,
			)
		);

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'client_id', $result );
		$this->assertArrayNotHasKey( 'client_secret', $result );
	}

	/**
	 * Test register method creates confidential client.
	 *
	 * @covers ::register
	 */
	public function test_register_confidential_client() {
		$result = $this->create_client(
			array(
				'name'          => 'Test Confidential Client',
				'redirect_uris' => array( 'https://example.com/callback' ),
				'is_public'     => false,
			)
		);

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'client_id', $result );
		$this->assertArrayHasKey( 'client_secret', $result );
	}

	/**
	 * Test that the client link only uses http(s) URLs with a host.
	 *
	 * @covers ::get_link_url
	 */
	public function test_get_link_url_only_returns_http_urls() {
		$result = $this->create_client(
			array(
				'name'          => 'Link Client',
				'redirect_uris' => array( 'https://app.example/callback' ),
			)
		);
		$client = Client::get( $result['client_id'] );

		$cases = array(
			'https://app.example/about'        => 'https://app.example/about',
			'javascript:alert(1)'              => '',
			'data:text/html,x'                 => '',
			'//app.example/'                   => '',
			'https:///path'                    => '',
			'https://example.com@app.example/' => '',
			'https://user:pass@app.example/'   => '',
		);

		foreach ( $cases as $stored => $expected ) {
			\update_post_meta( $client->get_post_id(), '_activitypub_client_uri', $stored );
			$this->assertSame( $expected, $client->get_link_url(), $stored );
		}

		// Without a client URI, the link falls back to the redirect URI's origin, but not to a custom scheme.
		\delete_post_meta( $client->get_post_id(), '_activitypub_client_uri' );
		$this->assertSame( 'https://app.example/', $client->get_link_url() );

		\update_post_meta( $client->get_post_id(), '_activitypub_redirect_uris', array( 'myapp://callback/path' ) );
		$this->assertSame( '', $client->get_link_url() );
	}

	/**
	 * Test register method requires name.
	 *
	 * @covers ::register
	 */
	public function test_register_requires_name() {
		$result = Client::register(
			array(
				'redirect_uris' => array( 'https://example.com/callback' ),
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertEquals( 'activitypub_missing_client_name', $result->get_error_code() );
	}

	/**
	 * Test register method requires redirect_uris.
	 *
	 * @covers ::register
	 */
	public function test_register_requires_redirect_uris() {
		$result = Client::register(
			array(
				'name' => 'Test Client',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertEquals( 'activitypub_missing_redirect_uri', $result->get_error_code() );
	}

	/**
	 * Test register method validates redirect URI format.
	 *
	 * @covers ::register
	 */
	public function test_register_validates_redirect_uri_https() {
		$result = Client::register(
			array(
				'name'          => 'Test Client',
				'redirect_uris' => array( 'http://example.com/callback' ),
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertEquals( 'activitypub_invalid_redirect_uri', $result->get_error_code() );
	}

	/**
	 * Test register method allows http for loopback IP (RFC 8252).
	 *
	 * @covers ::register
	 */
	public function test_register_allows_loopback_http() {
		$result = $this->create_client(
			array(
				'name'          => 'Loopback Client',
				'redirect_uris' => array( 'http://127.0.0.1:3000/callback' ),
			)
		);

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'client_id', $result );
	}

	/**
	 * Test register method rejects http for non-loopback hosts.
	 *
	 * @covers ::register
	 */
	public function test_register_rejects_http_non_loopback() {
		$result = $this->create_client(
			array(
				'name'          => 'Remote Client',
				'redirect_uris' => array( 'http://example.com/callback' ),
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
	}

	/**
	 * Test register method allows http localhost.
	 *
	 * @covers ::register
	 */
	public function test_register_allows_http_localhost() {
		$result = $this->create_client(
			array(
				'name'          => 'Localhost Client',
				'redirect_uris' => array( 'http://localhost:8080/callback' ),
			)
		);

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'client_id', $result );
	}

	/**
	 * Test register method allows http for localhost subdomains (RFC 6761).
	 *
	 * @covers ::register
	 */
	public function test_register_allows_http_localhost_subdomain() {
		$result = $this->create_client(
			array(
				'name'          => 'Localhost Subdomain Client',
				'redirect_uris' => array( 'http://calypso.localhost:3000/callback' ),
			)
		);

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'client_id', $result );
	}

	/**
	 * Test register method accepts every legitimate loopback form.
	 *
	 * @covers ::register
	 * @dataProvider loopback_host_provider
	 *
	 * @param string $host Host portion of the redirect URI.
	 */
	public function test_register_allows_loopback_variants( $host ) {
		$result = $this->create_client(
			array(
				'name'          => 'Loopback Variant Client',
				'redirect_uris' => array( 'http://' . $host . ':3000/callback' ),
			)
		);

		$this->assertIsArray( $result, \sprintf( 'Loopback host %s should be accepted.', $host ) );
		$this->assertArrayHasKey( 'client_id', $result );
	}

	/**
	 * Data provider for loopback hosts that must be treated as loopback.
	 *
	 * @return array[]
	 */
	public function loopback_host_provider() {
		return array(
			'IPv4 loopback literal'       => array( '127.0.0.1' ),
			'IPv4 loopback upper range'   => array( '127.0.0.2' ),
			'IPv4 loopback high address'  => array( '127.255.255.254' ),
			'IPv6 loopback shorthand'     => array( '[::1]' ),
			'IPv6 loopback full form'     => array( '[0:0:0:0:0:0:0:1]' ),
			'IPv6 loopback leading zeros' => array( '[::0001]' ),
			'IPv4-mapped IPv6 loopback'   => array( '[::ffff:127.0.0.1]' ),
		);
	}

	/**
	 * Test register method rejects reserved addresses that are not loopback.
	 *
	 * Guards against treating reserved or otherwise non-loopback hosts as
	 * loopback for the `http://` redirect URI allowance during registration.
	 *
	 * @covers ::register
	 * @dataProvider non_loopback_host_provider
	 *
	 * @param string $host Host portion of the redirect URI.
	 */
	public function test_register_rejects_non_loopback_reserved_hosts( $host ) {
		$result = $this->create_client(
			array(
				'name'          => 'Non-loopback Reserved Client',
				'redirect_uris' => array( 'http://' . $host . ':3000/callback' ),
			)
		);

		$this->assertInstanceOf(
			\WP_Error::class,
			$result,
			\sprintf( 'Host %s must not be treated as loopback.', $host )
		);
	}

	/**
	 * Data provider for reserved or external hosts that must not be loopback.
	 *
	 * @return array[]
	 */
	public function non_loopback_host_provider() {
		return array(
			'unspecified IPv4'           => array( '0.0.0.0' ),
			'link-local cloud metadata'  => array( '169.254.169.254' ),
			'link-local generic'         => array( '169.254.1.1' ),
			'multicast'                  => array( '224.0.0.1' ),
			'reserved future use'        => array( '240.0.0.1' ),
			'TEST-NET-1'                 => array( '192.0.2.1' ),
			'TEST-NET-2'                 => array( '198.51.100.1' ),
			'TEST-NET-3'                 => array( '203.0.113.1' ),
			'private 10/8'               => array( '10.0.0.5' ),
			'private 172.16/12'          => array( '172.20.0.7' ),
			'private 192.168/16'         => array( '192.168.1.1' ),
			'public host'                => array( '8.8.8.8' ),
			'IPv4-mapped public address' => array( '[::ffff:8.8.8.8]' ),
			'IPv4-mapped link-local'     => array( '[::ffff:169.254.169.254]' ),
		);
	}

	/**
	 * Test register method allows http for non-loopback when filter permits.
	 *
	 * @covers ::register
	 */
	public function test_register_allows_http_with_filter() {
		\add_filter( 'activitypub_oauth_allow_http_redirect_uri', '__return_true' );

		$result = $this->create_client(
			array(
				'name'          => 'Localhost Client',
				'redirect_uris' => array( 'http://localhost:8080/callback' ),
			)
		);

		\remove_filter( 'activitypub_oauth_allow_http_redirect_uri', '__return_true' );

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'client_id', $result );
	}

	/**
	 * Test get method retrieves client.
	 *
	 * @covers ::get
	 */
	public function test_get_client() {
		$result = $this->create_client(
			array(
				'name'          => 'Test Client',
				'redirect_uris' => array( 'https://example.com/callback' ),
			)
		);

		$client = Client::get( $result['client_id'] );

		$this->assertInstanceOf( Client::class, $client );
		$this->assertEquals( 'Test Client', $client->get_name() );
	}

	/**
	 * Test get method returns error for non-existent client.
	 *
	 * @covers ::get
	 */
	public function test_get_nonexistent_client() {
		$result = Client::get( 'nonexistent-client-id' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertEquals( 'activitypub_client_not_found', $result->get_error_code() );
	}

	/**
	 * Test get method returns error for an empty client ID, even when clients exist.
	 *
	 * @covers ::get
	 */
	public function test_get_empty_client_id() {
		$this->create_client(
			array(
				'name'          => 'Test Client',
				'redirect_uris' => array( 'https://example.com/callback' ),
			)
		);

		$result = Client::get( '' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertEquals( 'activitypub_client_not_found', $result->get_error_code() );
	}

	/**
	 * An unknown client is not discovered outside a REST request, a discovered one still loads.
	 *
	 * The consent form on wp-login.php is not rate-limited, so it must not fetch client metadata.
	 * It shows clients that the REST authorize route already discovered.
	 *
	 * @covers ::get
	 */
	public function test_get_outside_rest_makes_no_request() {
		$requests = 0;
		$count    = static function ( $response ) use ( &$requests ) {
			++$requests;
			return $response;
		};
		\add_filter( 'pre_http_request', $count );

		$unknown = Client::get( 'https://app.example.com/client.json' );

		\wp_insert_post(
			array(
				'post_type'   => Client::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Discovered App',
				'meta_input'  => array(
					'_activitypub_client_id'     => 'https://discovered.example.com/client.json',
					'_activitypub_redirect_uris' => array( 'https://discovered.example.com/callback' ),
					'_activitypub_discovered'    => true,
				),
			)
		);
		$discovered = Client::get( 'https://discovered.example.com/client.json' );

		\remove_filter( 'pre_http_request', $count );

		$this->assertSame( 'activitypub_client_not_found', $unknown->get_error_code() );
		$this->assertInstanceOf( Client::class, $discovered );
		$this->assertSame( 'Discovered App', $discovered->get_name() );
		$this->assertSame( 0, $requests );
	}

	/**
	 * Test validate method for public client.
	 *
	 * @covers ::validate
	 */
	public function test_validate_public_client() {
		$result = $this->create_client(
			array(
				'name'          => 'Public Client',
				'redirect_uris' => array( 'https://example.com/callback' ),
				'is_public'     => true,
			)
		);

		// Public clients don't need a secret.
		$this->assertTrue( Client::validate( $result['client_id'] ) );
		$this->assertTrue( Client::validate( $result['client_id'], null ) );
	}

	/**
	 * Test validate method for confidential client.
	 *
	 * @covers ::validate
	 */
	public function test_validate_confidential_client() {
		$result = $this->create_client(
			array(
				'name'          => 'Confidential Client',
				'redirect_uris' => array( 'https://example.com/callback' ),
				'is_public'     => false,
			)
		);

		// Valid secret should pass.
		$this->assertTrue( Client::validate( $result['client_id'], $result['client_secret'] ) );

		// No secret should fail.
		$this->assertFalse( Client::validate( $result['client_id'] ) );

		// Wrong secret should fail.
		$this->assertFalse( Client::validate( $result['client_id'], 'wrong_secret' ) );
	}

	/**
	 * Test validate method for non-existent client.
	 *
	 * @covers ::validate
	 */
	public function test_validate_nonexistent_client() {
		$this->assertFalse( Client::validate( 'nonexistent-client-id' ) );
	}

	/**
	 * Test that a loopback redirect URI may only differ in its port.
	 *
	 * @covers ::is_valid_redirect_uri
	 */
	public function test_is_valid_redirect_uri_loopback_only_ignores_port() {
		$result = $this->create_client(
			array(
				'name'          => 'Native App',
				'redirect_uris' => array( 'http://127.0.0.1/callback' ),
			)
		);
		$client = Client::get( $result['client_id'] );

		$this->assertTrue( $client->is_valid_redirect_uri( 'http://127.0.0.1:51234/callback' ), 'The port may differ.' );
		$this->assertFalse( $client->is_valid_redirect_uri( 'http://127.0.0.1:51234/callback?next=x' ), 'An extra query is refused.' );
		$this->assertFalse( $client->is_valid_redirect_uri( 'http://127.0.0.1/callback#x' ), 'An extra fragment is refused.' );
		$this->assertFalse( $client->is_valid_redirect_uri( 'http://127.0.0.1/other' ), 'Another path is refused.' );
		$this->assertFalse( $client->is_valid_redirect_uri( 'http://user@127.0.0.1:51234/callback' ), 'A user name is refused.' );

		// Only the port may differ, so empty components and a trailing slash count as a different URI.
		$this->assertFalse( $client->is_valid_redirect_uri( 'http://@127.0.0.1:51234/callback' ), 'An empty user name is refused.' );
		$this->assertFalse( $client->is_valid_redirect_uri( 'http://127.0.0.1:51234/callback?' ), 'An empty query is refused.' );
		$this->assertFalse( $client->is_valid_redirect_uri( 'http://127.0.0.1:51234/callback#' ), 'An empty fragment is refused.' );
		$this->assertFalse( $client->is_valid_redirect_uri( 'http://127.0.0.1:51234/callback/' ), 'A trailing slash is refused.' );

		$result = $this->create_client(
			array(
				'name'          => 'Native App IPv6',
				'redirect_uris' => array( 'http://[::1]/callback' ),
			)
		);
		$client = Client::get( $result['client_id'] );

		$this->assertTrue( $client->is_valid_redirect_uri( 'http://[::1]:51234/callback' ), 'The port may differ for IPv6 too.' );
		$this->assertFalse( $client->is_valid_redirect_uri( 'http://[::1]:51234/callback?x' ), 'An extra query is refused for IPv6 too.' );

		$result = $this->create_client(
			array(
				'name'          => 'Native App With Port',
				'redirect_uris' => array( 'http://127.0.0.1:080/callback' ),
			)
		);
		$client = Client::get( $result['client_id'] );

		$this->assertTrue( $client->is_valid_redirect_uri( 'http://127.0.0.1:51234/callback' ), 'A port with leading zeros is still only a port.' );
	}

	/**
	 * Test is_valid_redirect_uri method.
	 *
	 * @covers ::is_valid_redirect_uri
	 */
	public function test_is_valid_redirect_uri() {
		$result = $this->create_client(
			array(
				'name'          => 'Test Client',
				'redirect_uris' => array(
					'https://example.com/callback',
					'https://example.com/oauth',
				),
			)
		);

		$client = Client::get( $result['client_id'] );

		$this->assertTrue( $client->is_valid_redirect_uri( 'https://example.com/callback' ) );
		$this->assertTrue( $client->is_valid_redirect_uri( 'https://example.com/oauth' ) );
		$this->assertFalse( $client->is_valid_redirect_uri( 'https://example.com/other' ) );
		$this->assertFalse( $client->is_valid_redirect_uri( 'https://other.com/callback' ) );
	}

	/**
	 * Test get_redirect_uris method.
	 *
	 * @covers ::get_redirect_uris
	 */
	public function test_get_redirect_uris() {
		$uris   = array(
			'https://example.com/callback',
			'https://example.com/oauth',
		);
		$result = $this->create_client(
			array(
				'name'          => 'Test Client',
				'redirect_uris' => $uris,
			)
		);

		$client = Client::get( $result['client_id'] );

		$this->assertEquals( $uris, $client->get_redirect_uris() );
	}

	/**
	 * Test get_allowed_scopes method.
	 *
	 * @covers ::get_allowed_scopes
	 */
	public function test_get_allowed_scopes() {
		$scopes = array( Scope::READ, Scope::WRITE );
		$result = $this->create_client(
			array(
				'name'          => 'Test Client',
				'redirect_uris' => array( 'https://example.com/callback' ),
				'scopes'        => $scopes,
			)
		);

		$client = Client::get( $result['client_id'] );

		$this->assertEquals( $scopes, $client->get_allowed_scopes() );
	}

	/**
	 * Test get_allowed_scopes defaults to all scopes.
	 *
	 * @covers ::get_allowed_scopes
	 */
	public function test_get_allowed_scopes_default() {
		$result = $this->create_client(
			array(
				'name'          => 'Test Client',
				'redirect_uris' => array( 'https://example.com/callback' ),
			)
		);

		$client = Client::get( $result['client_id'] );

		$this->assertEquals( Scope::ALL, $client->get_allowed_scopes() );
	}

	/**
	 * Test is_public method.
	 *
	 * @covers ::is_public
	 */
	public function test_is_public() {
		$public_result = $this->create_client(
			array(
				'name'          => 'Public Client',
				'redirect_uris' => array( 'https://example.com/callback' ),
				'is_public'     => true,
			)
		);

		$confidential_result = $this->create_client(
			array(
				'name'          => 'Confidential Client',
				'redirect_uris' => array( 'https://other.com/callback' ),
				'is_public'     => false,
			)
		);

		$public_client       = Client::get( $public_result['client_id'] );
		$confidential_client = Client::get( $confidential_result['client_id'] );

		$this->assertTrue( $public_client->is_public() );
		$this->assertFalse( $confidential_client->is_public() );
	}

	/**
	 * Test filter_scopes method.
	 *
	 * @covers ::filter_scopes
	 */
	public function test_filter_scopes() {
		$result = $this->create_client(
			array(
				'name'          => 'Limited Client',
				'redirect_uris' => array( 'https://example.com/callback' ),
				'scopes'        => array( Scope::READ, Scope::WRITE ),
			)
		);

		$client = Client::get( $result['client_id'] );

		$filtered = $client->filter_scopes( array( Scope::READ, Scope::PUSH, Scope::WRITE ) );
		$this->assertEquals( array( Scope::READ, Scope::WRITE ), $filtered );

		$filtered = $client->filter_scopes( array( Scope::PUSH ) );
		$this->assertEquals( array(), $filtered );
	}

	/**
	 * Test delete method.
	 *
	 * @covers ::delete
	 */
	public function test_delete() {
		$result    = Client::register(
			array(
				'name'          => 'Delete Test Client',
				'redirect_uris' => array( 'https://example.com/callback' ),
			)
		);
		$client_id = $result['client_id'];

		// Create a token for this client.
		$user_id = $this->factory->user->create();
		Token::create( $user_id, $client_id, array( Scope::READ ) );

		// Delete the client.
		$delete_result = Client::delete( $client_id );
		$this->assertTrue( $delete_result );

		// Client should no longer exist.
		$get_result = Client::get( $client_id );
		$this->assertInstanceOf( \WP_Error::class, $get_result );
	}

	/**
	 * Test that deleting all clients also revokes their tokens.
	 *
	 * @covers ::delete_all
	 */
	public function test_delete_all_revokes_tokens() {
		$client  = Client::register(
			array(
				'name'          => 'Delete All Test Client',
				'redirect_uris' => array( 'https://example.com/callback' ),
			)
		);
		$user_id = $this->factory->user->create( array( 'role' => 'editor' ) );
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );
		$token = Token::create( $user_id, $client['client_id'], array( Scope::READ ) );

		$this->assertNotWPError( Token::validate( $token['access_token'] ) );

		Client::delete_all();

		$this->assertSame( array(), Token::get_all_for_user( $user_id ) );
	}

	/**
	 * Test delete method with non-existent client.
	 *
	 * @covers ::delete
	 */
	public function test_delete_nonexistent() {
		$result = Client::delete( 'nonexistent-client-id' );
		$this->assertFalse( $result );
	}

	/**
	 * Test get_description method.
	 *
	 * @covers ::get_description
	 */
	public function test_get_description() {
		$result = $this->create_client(
			array(
				'name'          => 'Test Client',
				'redirect_uris' => array( 'https://example.com/callback' ),
				'description'   => 'Test client description',
			)
		);

		$client = Client::get( $result['client_id'] );

		$this->assertEquals( 'Test client description', $client->get_description() );
	}

	/**
	 * Test register method allows custom URI schemes for native apps.
	 *
	 * @covers ::register
	 */
	public function test_register_allows_custom_scheme() {
		$result = $this->create_client(
			array(
				'name'          => 'Native App',
				'redirect_uris' => array( 'com.example.app:/oauth/callback' ),
			)
		);

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'client_id', $result );
	}

	/**
	 * Test register method allows custom URI schemes with double slashes.
	 *
	 * @covers ::register
	 */
	public function test_register_allows_custom_scheme_double_slash() {
		$result = $this->create_client(
			array(
				'name'          => 'Native App',
				'redirect_uris' => array( 'myapp://callback' ),
			)
		);

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'client_id', $result );
	}

	/**
	 * Test register method allows scheme-only redirect URI.
	 *
	 * @covers ::register
	 */
	public function test_register_allows_scheme_only_redirect_uri() {
		$result = $this->create_client(
			array(
				'name'          => 'Native App',
				'redirect_uris' => array( 'activitypress://' ),
			)
		);

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'client_id', $result );

		$client = Client::get( $result['client_id'] );
		$this->assertTrue( $client->is_valid_redirect_uri( 'activitypress://' ) );
	}

	/**
	 * Test register method rejects dangerous schemes.
	 *
	 * @covers ::register
	 */
	public function test_register_rejects_dangerous_schemes() {
		$dangerous = array( 'javascript:alert(1)', 'data:text/html,test', 'vbscript:test' );

		foreach ( $dangerous as $uri ) {
			$result = Client::register(
				array(
					'name'          => 'Bad Client',
					'redirect_uris' => array( $uri ),
				)
			);

			$this->assertInstanceOf( \WP_Error::class, $result, "Should reject: $uri" );
		}
	}

	/**
	 * Test is_valid_redirect_uri works with custom schemes.
	 *
	 * @covers ::is_valid_redirect_uri
	 */
	public function test_is_valid_redirect_uri_custom_scheme() {
		$result = $this->create_client(
			array(
				'name'          => 'Native App',
				'redirect_uris' => array( 'com.example.app:/oauth/callback' ),
			)
		);

		$client = Client::get( $result['client_id'] );

		$this->assertTrue( $client->is_valid_redirect_uri( 'com.example.app:/oauth/callback' ) );
		$this->assertFalse( $client->is_valid_redirect_uri( 'com.other.app:/oauth/callback' ) );
	}


	/**
	 * Test custom scheme redirect URIs are stored and retrieved correctly.
	 *
	 * @covers ::get_redirect_uris
	 */
	public function test_custom_scheme_redirect_uris_roundtrip() {
		$uris   = array(
			'com.example.app:/oauth/callback',
			'https://example.com/callback',
		);
		$result = $this->create_client(
			array(
				'name'          => 'Hybrid App',
				'redirect_uris' => $uris,
			)
		);

		$this->assertIsArray( $result );

		$client = Client::get( $result['client_id'] );
		$stored = $client->get_redirect_uris();

		$this->assertCount( 2, $stored );
		$this->assertContains( 'com.example.app:/oauth/callback', $stored );
		$this->assertContains( 'https://example.com/callback', $stored );
	}

	/**
	 * Test get_client_id method.
	 *
	 * @covers ::get_client_id
	 */
	public function test_get_client_id() {
		$result = $this->create_client(
			array(
				'name'          => 'Test Client',
				'redirect_uris' => array( 'https://example.com/callback' ),
			)
		);

		$client = Client::get( $result['client_id'] );

		$this->assertEquals( $result['client_id'], $client->get_client_id() );
	}

	/**
	 * Test normalize_client_metadata with CIMD format.
	 *
	 * @covers ::normalize_client_metadata
	 */
	public function test_normalize_client_metadata_cimd_format() {
		$data = array(
			'client_id'     => 'https://example.com/client',
			'client_name'   => 'CIMD Client',
			'redirect_uris' => array( 'https://example.com/callback' ),
			'logo_uri'      => 'https://example.com/logo.png',
			'client_uri'    => 'https://example.com/',
		);

		$metadata = $this->call_normalize_client_metadata( $data );

		$this->assertEquals( 'https://example.com/client', $metadata['client_id'] );
		$this->assertEquals( 'CIMD Client', $metadata['client_name'] );
		$this->assertEquals( array( 'https://example.com/callback' ), $metadata['redirect_uris'] );
		$this->assertEquals( 'https://example.com/logo.png', $metadata['logo_uri'] );
		$this->assertEquals( 'https://example.com/', $metadata['client_uri'] );
		$this->assertArrayNotHasKey( 'is_actor', $metadata );
	}

	/**
	 * Test normalize_client_metadata with ActivityStreams vocabulary (no type).
	 *
	 * Client ID Metadata Documents may use ActivityStreams context with
	 * fields like "id", "name", and "redirectURI" instead of CIMD fields.
	 *
	 * @covers ::normalize_client_metadata
	 */
	public function test_normalize_client_metadata_activitystreams_vocabulary() {
		$data = array(
			'id'          => 'https://checkin.example.com/client.jsonld',
			'name'        => 'Checkin Sample App',
			'summary'     => 'A sample client for geosocial activities',
			'redirectURI' => 'https://checkin.example.com/',
		);

		$metadata = $this->call_normalize_client_metadata( $data );

		$this->assertEquals( 'https://checkin.example.com/client.jsonld', $metadata['client_id'] );
		$this->assertEquals( 'Checkin Sample App', $metadata['client_name'] );
		$this->assertEquals( array( 'https://checkin.example.com/' ), $metadata['redirect_uris'] );
		$this->assertArrayNotHasKey( 'is_actor', $metadata );
	}

	/**
	 * Test normalize_client_metadata with ActivityPub actor format.
	 *
	 * @covers ::normalize_client_metadata
	 */
	public function test_normalize_client_metadata_actor_format() {
		$data = array(
			'type'              => 'Application',
			'id'                => 'https://app.example.com/actor',
			'name'              => 'AP App',
			'preferredUsername' => 'app',
			'redirectURI'       => 'https://app.example.com/callback',
			'icon'              => array( 'url' => 'https://app.example.com/icon.png' ),
			'url'               => 'https://app.example.com/',
		);

		$metadata = $this->call_normalize_client_metadata( $data );

		$this->assertEquals( 'https://app.example.com/actor', $metadata['client_id'] );
		$this->assertEquals( 'AP App', $metadata['client_name'] );
		$this->assertEquals( array( 'https://app.example.com/callback' ), $metadata['redirect_uris'] );
		$this->assertEquals( 'https://app.example.com/icon.png', $metadata['logo_uri'] );
		$this->assertEquals( 'https://app.example.com/', $metadata['client_uri'] );
		$this->assertTrue( $metadata['is_actor'] );
	}

	/**
	 * Test CIMD fields take precedence over ActivityStreams fields.
	 *
	 * @covers ::normalize_client_metadata
	 */
	public function test_normalize_client_metadata_cimd_takes_precedence() {
		$data = array(
			'client_id'     => 'https://example.com/cimd-client',
			'client_name'   => 'CIMD Name',
			'redirect_uris' => array( 'https://example.com/cimd-callback' ),
			'id'            => 'https://example.com/as-id',
			'name'          => 'AS Name',
			'redirectURI'   => 'https://example.com/as-callback',
		);

		$metadata = $this->call_normalize_client_metadata( $data );

		$this->assertEquals( 'https://example.com/cimd-client', $metadata['client_id'] );
		$this->assertEquals( 'CIMD Name', $metadata['client_name'] );
		$this->assertEquals( array( 'https://example.com/cimd-callback' ), $metadata['redirect_uris'] );
	}

	/**
	 * The client metadata document is fetched with a size limit, because its name and redirect URIs are stored.
	 *
	 * @covers ::fetch_client_metadata
	 */
	public function test_fetch_client_metadata_limits_the_response_size() {
		$limit   = null;
		$resolve = static function () {
			return array(
				'ipv4' => array( '93.184.216.34' ),
				'ipv6' => array(),
			);
		};
		$capture = static function ( $pre, $args ) use ( &$limit ) {
			$limit = $args['limit_response_size'] ?? null;

			return array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => '{"client_id":"https://app.example/client.json"}',
			);
		};

		$method = new \ReflectionMethod( Client::class, 'fetch_client_metadata' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		\add_filter( 'activitypub_pre_resolve_public_host', $resolve );
		\add_filter( 'pre_http_request', $capture, 10, 2 );
		$metadata = $method->invoke( null, 'https://app.example/client.json' );
		\remove_filter( 'pre_http_request', $capture, 10 );
		\remove_filter( 'activitypub_pre_resolve_public_host', $resolve );

		$this->assertSame( Http::SMALL_RESPONSE_SIZE, $limit );
		$this->assertSame( 'https://app.example/client.json', $metadata['client_id'] );
	}

	/**
	 * Data provider for client ids that storage would change.
	 *
	 * @return array[]
	 */
	public function changed_by_storage_provider() {
		return array(
			'percent-encoded octet' => array( 'https://app.example/app%41.json' ),
			'backslash'             => array( 'https://app.example/app\.json' ),
		);
	}

	/**
	 * A client id that would be stored differently is not registered.
	 *
	 * The id is stored unslashed and through sanitize_text_field(), which removes percent-encoded
	 * octets, so a lookup for the requested id would not find it, and another id would.
	 *
	 * @dataProvider changed_by_storage_provider
	 * @covers ::discover_and_register
	 *
	 * @param string $client_id The requested client id.
	 */
	public function test_discover_refuses_an_id_that_would_be_stored_differently( $client_id ) {
		$resolve = static function () {
			return array(
				'ipv4' => array( '93.184.216.34' ),
				'ipv6' => array(),
			);
		};
		$respond = static function () use ( $client_id ) {
			return array(
				'response' => array( 'code' => 200 ),
				'headers'  => array( 'content-type' => 'application/json' ),
				'body'     => \wp_json_encode(
					array(
						'client_id'     => $client_id,
						'client_name'   => 'App',
						'redirect_uris' => array( 'https://app.example/callback' ),
					)
				),
			);
		};

		$method = new \ReflectionMethod( Client::class, 'discover_and_register' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		\add_filter( 'activitypub_pre_resolve_public_host', $resolve );
		\add_filter( 'pre_http_request', $respond );
		$result = $method->invoke( null, $client_id );
		\remove_filter( 'pre_http_request', $respond );
		\remove_filter( 'activitypub_pre_resolve_public_host', $resolve );

		$this->assertWPError( $result );
		$this->assertSame( 'activitypub_client_id_mismatch', $result->get_error_code() );
		$this->assertWPError( Client::get( 'https://app.example/app.json' ), 'No client is stored under the shortened id.' );
	}

	/**
	 * Helper to call the private normalize_client_metadata method.
	 *
	 * @param array $data The raw metadata.
	 * @return array Normalized metadata.
	 */
	private function call_normalize_client_metadata( $data ) {
		$method = new \ReflectionMethod( Client::class, 'normalize_client_metadata' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		return $method->invoke( null, $data );
	}
}
