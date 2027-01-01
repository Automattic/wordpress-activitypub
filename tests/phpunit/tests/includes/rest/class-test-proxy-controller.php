<?php
/**
 * Test Proxy Controller.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Rest;

use Activitypub\Collection\Remote_Actors;
use Activitypub\OAuth\Scope;
use Activitypub\Rest\Proxy_Controller;
use Activitypub\Tests\OAuth_Token_Stub;
use Activitypub\Tests\Remote_Request_Stub;

/**
 * Test class for Proxy_Controller.
 *
 * @coversDefaultClass \Activitypub\Rest\Proxy_Controller
 */
class Test_Proxy_Controller extends \WP_UnitTestCase {
	use OAuth_Token_Stub;
	use Remote_Request_Stub;


	/**
	 * REST Server instance.
	 *
	 * @var \WP_REST_Server
	 */
	protected $server;

	/**
	 * User ID for testing.
	 *
	 * @var int
	 */
	protected static $user_id;

	/**
	 * Set up test resources.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		self::$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\get_user_by( 'id', self::$user_id )->add_cap( 'activitypub' );
	}

	/**
	 * Set up test fixtures.
	 */
	public function set_up() {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		$this->server   = $wp_rest_server;

		\do_action( 'rest_api_init' );
	}

	/**
	 * Clean up test resources.
	 */
	public static function tear_down_after_class() {
		\wp_delete_user( self::$user_id );
		parent::tear_down_after_class();
	}

	/**
	 * Test that the proxy route is registered.
	 *
	 * @covers ::register_routes
	 */
	public function test_route_registered() {
		$routes = $this->server->get_routes();
		$this->assertArrayHasKey( '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy', $routes );
	}

	/**
	 * A handle with a plus keeps it through validation and sanitization.
	 *
	 * @covers ::validate_url
	 * @covers ::sanitize_url
	 */
	public function test_plus_handle_keeps_plus() {
		$controller = new Proxy_Controller();

		$this->assertTrue( $controller->validate_url( 'renée+notes@café.example' ) );
		$this->assertSame( 'renée+notes@café.example', $controller->sanitize_url( 'renée+notes@café.example' ) );
	}

	/**
	 * Test that proxy rejects non-HTTPS URLs.
	 *
	 * @covers ::validate_url
	 */
	public function test_http_url_rejected() {
		// Mock OAuth authentication.
		$this->mock_oauth_auth();

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => 'http://example.com/users/test' ) );

		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'rest_invalid_param', $response->get_data()['code'] );

		$this->unmock_oauth_auth();
	}

	/**
	 * Test that proxy rejects private network URLs.
	 *
	 * Uses wp_http_validate_url() which blocks private IP ranges.
	 *
	 * @covers ::validate_url
	 */
	public function test_private_network_rejected() {
		// Mock OAuth authentication.
		$this->mock_oauth_auth();

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => 'https://192.168.1.1/users/test' ) );

		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'rest_invalid_param', $response->get_data()['code'] );

		$this->unmock_oauth_auth();
	}

	/**
	 * Test proxy requires authentication.
	 *
	 * @covers ::verify_authentication
	 */
	public function test_requires_authentication() {
		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => 'https://example.com/users/test' ) );

		$response = $this->server->dispatch( $request );

		// Should fail with 401 or similar since no OAuth token is provided.
		$this->assertNotEquals( 200, $response->get_status() );
	}

	/**
	 * Generic objects use the same cache as direct Proxy calls.
	 *
	 * @dataProvider cache_backend_provider
	 * @covers ::create_item
	 *
	 * @param bool $persistent Whether a persistent object cache is active.
	 */
	public function test_generic_objects_are_fetched_once( $persistent ) {
		$this->stub_remote_requests();
		$this->mock_oauth_auth();
		\wp_using_ext_object_cache( $persistent );
		$id                     = 'https://example.com/notes/cached';
		$this->responses[ $id ] = array(
			'id'      => $id,
			'type'    => 'Note',
			'content' => 'Cached content.',
		);
		$request                = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => $id ) );

		$first  = $this->server->dispatch( $request );
		$second = $this->server->dispatch( $request );
		$this->unstub_remote_requests();
		$this->unmock_oauth_auth();
		\wp_using_ext_object_cache( false );

		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( 200, $second->get_status() );
		$this->assertSame( 'Cached content.', $second->get_data()['content'] );
		$this->assertSame( 1, $this->requests, 'An actor lookup must not force another fetch for a Note.' );
	}

	/**
	 * WordPress cache backends supported by transients.
	 *
	 * @return array The cache backend modes.
	 */
	public function cache_backend_provider() {
		return array(
			'database'     => array( false ),
			'object cache' => array( true ),
		);
	}

	/**
	 * Existing actor records do not bypass the Proxy's current profile.
	 *
	 * @covers ::create_item
	 */
	public function test_actor_records_do_not_override_the_proxy_response() {
		$this->stub_remote_requests();
		$this->mock_oauth_auth();
		$id    = 'https://example.com/users/cached';
		$actor = array(
			'id'                => $id,
			'type'              => 'Person',
			'inbox'             => $id . '/inbox',
			'preferredUsername' => 'cached',
			'name'              => 'Old profile',
		);
		Remote_Actors::upsert( $actor );
		$actor['name']          = 'Current profile';
		$this->responses[ $id ] = $actor;
		$before                 = $this->requests;
		$request                = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => $id ) );

		$first  = $this->server->dispatch( $request );
		$second = $this->server->dispatch( $request );
		$this->unstub_remote_requests();
		$this->unmock_oauth_auth();

		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( 200, $second->get_status() );
		$this->assertSame( 'Current profile', $second->get_data()['name'] );
		$this->assertSame( $before + 1, $this->requests );
		$this->assertInstanceOf( 'WP_Post', Remote_Actors::get_by_uri( $id ), 'The persistent actor anchor remains available.' );
	}

	/**
	 * An unreachable origin is retried after the backoff rather than on every endpoint call.
	 *
	 * @covers ::create_item
	 */
	public function test_transport_failures_are_cached_between_endpoint_calls() {
		$this->stub_remote_requests();
		$this->mock_oauth_auth();
		$id                     = 'https://example.com/notes/unreachable';
		$this->responses[ $id ] = new \WP_Error( 'http_request_failed', 'Connection timed out.' );
		$request                = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => $id ) );

		$first  = $this->server->dispatch( $request );
		$second = $this->server->dispatch( $request );
		$this->unstub_remote_requests();
		$this->unmock_oauth_auth();

		$this->assertSame( 502, $first->get_status() );
		$this->assertSame( 502, $second->get_status() );
		$this->assertSame( 1, $this->requests );
	}

	/**
	 * Test successful proxy fetch of an actor.
	 *
	 * @covers ::create_item
	 */
	public function test_successful_actor_fetch() {
		// Mock OAuth authentication.
		$this->mock_oauth_auth();

		// Mock the HTTP response.
		$actor_data = array(
			'@context'          => 'https://www.w3.org/ns/activitystreams',
			'type'              => 'Person',
			'id'                => 'https://example.com/users/test',
			'inbox'             => 'https://example.com/users/test/inbox',
			'preferredUsername' => 'test',
			'name'              => 'Test User',
		);

		\add_filter(
			'pre_http_request',
			function () use ( $actor_data ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => \wp_json_encode( $actor_data ),
					'headers'  => array( 'content-type' => 'application/activity+json' ),
				);
			}
		);

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => 'https://example.com/users/test' ) );

		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertEquals( 'Person', $data['type'] );
		$this->assertEquals( 'https://example.com/users/test', $data['id'] );

		// The canonical actor was cached under its own id.
		$this->assertInstanceOf( 'WP_Post', Remote_Actors::get_by_uri( 'https://example.com/users/test' ) );

		$this->unmock_oauth_auth();
	}

	/**
	 * A proxied actor whose declared id is not the fetched URL must not be cached
	 * under that id, even though the object is still returned to the caller.
	 *
	 * @covers ::create_item
	 */
	public function test_proxy_does_not_cache_cross_host_actor_id() {
		$this->mock_oauth_auth();

		$fetched_url   = 'https://example.com/proxy-me';
		$mismatched_id = 'https://example.org/users/alice';

		$documents = array(
			// Served at $fetched_url, claims the canonical actor's id on another host.
			$fetched_url   => array(
				'@context'          => 'https://www.w3.org/ns/activitystreams',
				'type'              => 'Person',
				'id'                => $mismatched_id,
				'inbox'             => 'https://example.com/inbox',
				'preferredUsername' => 'alice',
			),
			// The other host's real server does not confirm the mismatched id.
			$mismatched_id => array(
				'@context' => 'https://www.w3.org/ns/activitystreams',
				'type'     => 'Person',
				'id'       => 'https://example.net/someone-else',
				'inbox'    => 'https://example.net/someone-else/inbox',
			),
		);

		$filter = function ( $pre, $args, $url ) use ( $documents ) {
			if ( ! \array_key_exists( $url, $documents ) ) {
				return $pre;
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode( $documents[ $url ] ),
				'headers'  => array( 'content-type' => 'application/activity+json' ),
			);
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => $fetched_url ) );

		$response = $this->server->dispatch( $request );

		\remove_filter( 'pre_http_request', $filter );

		// A document served under a mismatched cross-host id is rejected, not proxied...
		$this->assertEquals( 502, $response->get_status() );
		// ...and the mismatched id must NOT have been written to the actor cache.
		$this->assertWPError( Remote_Actors::get_by_uri( $mismatched_id ), 'A cross-host proxied actor id must not be cached.' );

		$this->unmock_oauth_auth();
	}

	/**
	 * Test that proxy accepts a WebFinger handle (`user@host`) and resolves it.
	 *
	 * @covers ::validate_url
	 * @covers ::sanitize_url
	 * @covers ::create_item
	 */
	public function test_successful_actor_fetch_by_handle() {
		$this->mock_oauth_auth();

		$actor_data = array(
			'@context'          => 'https://www.w3.org/ns/activitystreams',
			'type'              => 'Person',
			'id'                => 'https://example.com/users/test',
			'inbox'             => 'https://example.com/users/test/inbox',
			'preferredUsername' => 'test',
			'name'              => 'Test User',
		);

		$filter = function ( $preempt, $args, $url ) use ( $actor_data ) {
			if ( false !== \strpos( $url, '/.well-known/webfinger' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => \wp_json_encode(
						array(
							'subject' => 'acct:test@example.com',
							'links'   => array(
								array(
									'rel'  => 'self',
									'type' => 'application/activity+json',
									'href' => $actor_data['id'],
								),
							),
						)
					),
					'headers'  => array( 'content-type' => 'application/jrd+json' ),
				);
			}

			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode( $actor_data ),
				'headers'  => array( 'content-type' => 'application/activity+json' ),
			);
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => 'test@example.com' ) );

		$response = $this->server->dispatch( $request );

		\remove_filter( 'pre_http_request', $filter, 10 );
		$this->unmock_oauth_auth();

		$this->assertEquals( 200, $response->get_status(), \wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertEquals( 'Person', $data['type'] );
		$this->assertEquals( 'https://example.com/users/test', $data['id'] );
	}

	/**
	 * Test that proxy accepts an `acct:` URI and resolves it via WebFinger.
	 *
	 * @covers ::validate_url
	 * @covers ::sanitize_url
	 * @covers ::create_item
	 */
	public function test_successful_actor_fetch_by_acct_uri() {
		$this->mock_oauth_auth();

		$actor_data = array(
			'@context'          => 'https://www.w3.org/ns/activitystreams',
			'type'              => 'Person',
			'id'                => 'https://example.com/users/test',
			'inbox'             => 'https://example.com/users/test/inbox',
			'preferredUsername' => 'test',
			'name'              => 'Test User',
		);

		$filter = function ( $preempt, $args, $url ) use ( $actor_data ) {
			if ( false !== \strpos( $url, '/.well-known/webfinger' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => \wp_json_encode(
						array(
							'subject' => 'acct:test@example.com',
							'links'   => array(
								array(
									'rel'  => 'self',
									'type' => 'application/activity+json',
									'href' => $actor_data['id'],
								),
							),
						)
					),
					'headers'  => array( 'content-type' => 'application/jrd+json' ),
				);
			}

			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode( $actor_data ),
				'headers'  => array( 'content-type' => 'application/activity+json' ),
			);
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => 'acct:test@example.com' ) );

		$response = $this->server->dispatch( $request );

		\remove_filter( 'pre_http_request', $filter, 10 );
		$this->unmock_oauth_auth();

		$this->assertEquals( 200, $response->get_status(), \wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertEquals( 'Person', $data['type'] );
		$this->assertEquals( 'https://example.com/users/test', $data['id'] );
	}

	/**
	 * Test that proxy accepts a WebFinger handle with leading `@` and resolves it.
	 *
	 * @covers ::validate_url
	 * @covers ::sanitize_url
	 * @covers ::create_item
	 */
	public function test_successful_actor_fetch_by_handle_with_leading_at() {
		$this->mock_oauth_auth();

		$actor_data = array(
			'@context'          => 'https://www.w3.org/ns/activitystreams',
			'type'              => 'Person',
			'id'                => 'https://example.com/users/test',
			'inbox'             => 'https://example.com/users/test/inbox',
			'preferredUsername' => 'test',
			'name'              => 'Test User',
		);

		$filter = function ( $preempt, $args, $url ) use ( $actor_data ) {
			if ( false !== \strpos( $url, '/.well-known/webfinger' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => \wp_json_encode(
						array(
							'subject' => 'acct:test@example.com',
							'links'   => array(
								array(
									'rel'  => 'self',
									'type' => 'application/activity+json',
									'href' => $actor_data['id'],
								),
							),
						)
					),
					'headers'  => array( 'content-type' => 'application/jrd+json' ),
				);
			}

			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode( $actor_data ),
				'headers'  => array( 'content-type' => 'application/activity+json' ),
			);
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => '@test@example.com' ) );

		$response = $this->server->dispatch( $request );

		\remove_filter( 'pre_http_request', $filter, 10 );
		$this->unmock_oauth_auth();

		$this->assertEquals( 200, $response->get_status(), \wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertEquals( 'Person', $data['type'] );
		$this->assertEquals( 'https://example.com/users/test', $data['id'] );
	}

	/**
	 * Test that the stream sub-route also accepts acct identifiers.
	 *
	 * Guards against the `format => 'uri'` schema constraint that previously
	 * rejected handles before the validate_callback ran.
	 *
	 * @covers ::register_routes
	 * @covers ::get_stream
	 */
	public function test_stream_accepts_acct_identifier() {
		$this->mock_oauth_auth();

		$filter = function ( $preempt, $args, $url ) {
			if ( false !== \strpos( $url, '/.well-known/webfinger' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => \wp_json_encode(
						array(
							'subject' => 'acct:test@example.com',
							'links'   => array(
								array(
									'rel'  => 'self',
									'type' => 'application/activity+json',
									'href' => 'https://example.com/users/test',
								),
							),
						)
					),
					'headers'  => array( 'content-type' => 'application/jrd+json' ),
				);
			}

			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode(
					array(
						'type' => 'Person',
						'id'   => 'https://example.com/users/test',
					)
				),
				'headers'  => array( 'content-type' => 'application/activity+json' ),
			);
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy/stream' );
		$request->set_query_params( array( 'id' => 'test@example.com' ) );

		$response = $this->server->dispatch( $request );

		\remove_filter( 'pre_http_request', $filter, 10 );
		$this->unmock_oauth_auth();

		// The route accepts the handle, the webfinger lookup resolves, and
		// get_stream() reaches the "no eventStream" branch — returning 404
		// rather than the schema-level `rest_invalid_param` 400 it would
		// have produced with the previous `format => 'uri'` constraint.
		$this->assertEquals( 404, $response->get_status() );
		$this->assertEquals( 'activitypub_no_event_stream', $response->get_data()['code'] );
	}

	/**
	 * Test that proxy still rejects garbage input that is neither URL nor handle.
	 *
	 * @covers ::validate_url
	 */
	public function test_malformed_input_rejected() {
		$this->mock_oauth_auth();

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => 'not-a-url-or-handle' ) );

		$response = $this->server->dispatch( $request );

		$this->unmock_oauth_auth();

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'rest_invalid_param', $response->get_data()['code'] );
	}

	/**
	 * Mock OAuth authentication for testing.
	 */
	private function mock_oauth_auth() {
		\add_filter( 'activitypub_oauth_check_permission', '__return_true' );
	}

	/**
	 * A remote document cannot set the links of the response.
	 *
	 * Core dispatches the links of a response on `_embed`, so they must come from the plugin.
	 *
	 * @covers ::create_item
	 */
	public function test_remote_links_are_not_passed_on() {
		$this->stub_remote_requests();
		$this->mock_oauth_auth();
		$id                     = 'https://example.com/notes/links';
		$this->responses[ $id ] = array(
			'id'        => $id,
			'type'      => 'Note',
			'content'   => 'Content.',
			'_links'    => array(
				'author' => array(
					array(
						'href'       => \rest_url( 'wp/v2/users' ),
						'embeddable' => true,
					),
				),
			),
			'_embedded' => array( 'author' => array() ),
		);
		$request                = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => $id ) );

		$response = $this->server->dispatch( $request );
		$this->unstub_remote_requests();
		$this->unmock_oauth_auth();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Content.', $response->get_data()['content'] );
		$this->assertArrayNotHasKey( '_links', $response->get_data() );
		$this->assertArrayNotHasKey( '_embedded', $response->get_data() );
	}

	/**
	 * Test that the remote status reaches the client.
	 *
	 * A missing object and an unreachable host used to be indistinguishable, so a client could
	 * not tell whether to drop the request or replay it later.
	 *
	 * @covers ::create_item
	 */
	public function test_remote_status_is_passed_on() {
		$this->mock_oauth_auth();

		$respond = function () {
			return array(
				'response' => array( 'code' => 404 ),
				'body'     => '',
				'headers'  => array(),
			);
		};
		\add_filter( 'pre_http_request', $respond );

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => 'https://example.com/gone-forever' ) );

		$this->assertEquals( 404, $this->server->dispatch( $request )->get_status() );

		\remove_filter( 'pre_http_request', $respond );
		$this->unmock_oauth_auth();
	}

	/**
	 * Test that a failure with no response at all is still a gateway error.
	 *
	 * @covers ::create_item
	 */
	public function test_unreachable_host_is_a_gateway_error() {
		$this->mock_oauth_auth();

		$respond = function () {
			return new \WP_Error( 'http_request_failed', 'Connection timed out' );
		};
		\add_filter( 'pre_http_request', $respond );

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => 'https://example.com/unreachable' ) );

		$this->assertEquals( 502, $this->server->dispatch( $request )->get_status() );

		\remove_filter( 'pre_http_request', $respond );
		$this->unmock_oauth_auth();
	}

	/**
	 * Remove OAuth mock.
	 */
	private function unmock_oauth_auth() {
		\remove_filter( 'activitypub_oauth_check_permission', '__return_true' );
	}

	/**
	 * Test that the proxy is authorized as a read, not as a write.
	 *
	 * The endpoint is a POST because the target URL travels in the body, but it only fetches a
	 * remote object. Requiring `write` would mean a read-only client could not use it, and would
	 * make a client that only wants to read ask for permission to post.
	 *
	 * A bearer token logs its user in, so the token's user is the current user here too: the
	 * user's own capability must not stand in for the scope the token lacks.
	 *
	 * @covers ::register_routes
	 */
	public function test_proxy_requires_the_read_scope() {
		$respond = function () {
			return array(
				'response' => array( 'code' => 404 ),
				'body'     => '',
				'headers'  => array(),
			);
		};
		\add_filter( 'pre_http_request', $respond );

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => 'https://example.com/gone-forever' ) );

		\wp_set_current_user( self::$user_id );

		// A read-scoped token reaches the handler, which forwards the remote 404.
		$this->set_oauth_current_token( $this->mock_oauth_token( array( Scope::READ ), self::$user_id ) );
		$this->assertEquals( 404, $this->server->dispatch( $request )->get_status(), 'A read token may use the proxy.' );

		// A token without read does not, even though the request is a POST.
		$this->set_oauth_current_token( $this->mock_oauth_token( array( Scope::WRITE ), self::$user_id ) );
		$this->assertEquals( 403, $this->server->dispatch( $request )->get_status(), 'Write is not the authority to read a remote object.' );

		// Nor does a token that may only receive live updates.
		$this->set_oauth_current_token( $this->mock_oauth_token( array( Scope::PUSH ), self::$user_id ) );
		$this->assertEquals( 403, $this->server->dispatch( $request )->get_status(), 'Push is not the authority to read a remote object.' );

		\wp_set_current_user( 0 );
		\remove_filter( 'pre_http_request', $respond );
	}

	/**
	 * Test that the proxy stream needs the read scope.
	 *
	 * @covers ::get_stream_permissions_check
	 */
	public function test_proxy_stream_requires_the_read_scope() {
		$respond = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode(
					array(
						'type' => 'Person',
						'id'   => 'https://example.com/users/streamer',
					)
				),
				'headers'  => array( 'content-type' => 'application/activity+json' ),
			);
		};
		\add_filter( 'pre_http_request', $respond );

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy/stream' );
		$request->set_query_params( array( 'id' => 'https://example.com/users/streamer' ) );

		// A token without read is refused by the gate.
		$this->set_oauth_current_token( $this->mock_oauth_token( array( Scope::PUSH ), self::$user_id ) );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 403, $response->get_status(), 'A push-only token must not open the proxy stream.' );
		$this->assertEquals( 'activitypub_insufficient_scope', $response->get_data()['code'] );

		// A read token passes the gate and reaches the handler, which finds no eventStream on the mocked actor.
		$this->set_oauth_current_token( $this->mock_oauth_token( array( Scope::READ ), self::$user_id ) );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 'activitypub_no_event_stream', $response->get_data()['code'], 'A read token opens the proxy stream.' );

		\remove_filter( 'pre_http_request', $respond );
	}
	/**
	 * A logged-in user with the activitypub capability may use the proxy without OAuth.
	 *
	 * The block editor calls it with a cookie and a nonce rather than a token.
	 *
	 * @covers ::create_item
	 */
	public function test_logged_in_activitypub_user_allowed() {
		\wp_set_current_user( self::$user_id );

		$remote = function ( $pre, $url ) {
			return 'https://example.com/notes/1' === $url ? array(
				'id'   => $url,
				'type' => 'Note',
			) : $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote, 10, 2 );

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/proxy' );
		$request->set_body_params( array( 'id' => 'https://example.com/notes/1' ) );
		$response = $this->server->dispatch( $request );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote );
		\wp_set_current_user( 0 );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Note', $response->get_data()['type'] );
	}
}
