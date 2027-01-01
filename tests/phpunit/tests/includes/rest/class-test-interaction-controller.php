<?php
/**
 * Interaction REST API endpoint test file.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Rest;

use Activitypub\Rest\Interaction_Controller;
use Activitypub\Tests\Test_REST_Controller_Testcase;

/**
 * Tests for Interaction REST API endpoint.
 *
 * @group rest
 * @coversDefaultClass \Activitypub\Rest\Interaction_Controller
 */
class Test_Interaction_Controller extends Test_REST_Controller_Testcase {

	/**
	 * Test route registration.
	 *
	 * @covers ::register_routes
	 */
	public function test_register_routes() {
		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions', $routes );
	}

	/**
	 * The route answers 429 with a Retry-After header once a caller has asked too often.
	 *
	 * @covers ::register_routes
	 */
	public function test_route_is_rate_limited() {
		\wp_set_current_user( 0 );

		// The address is process state that no test case restores, so it is put back afterwards.
		$remote_addr            = $_SERVER['REMOTE_ADDR'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Remembered only to be put back.
		$_SERVER['REMOTE_ADDR'] = '203.0.113.50';

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions' );
		$request->set_param( 'uri', 'https://example.org/note' );

		\add_filter( 'activitypub_rate_limit', '__return_zero' );

		try {
			// `rest_post_dispatch` is applied by `serve_request()`, not by `dispatch()`, so apply it here.
			$response = \apply_filters( 'rest_post_dispatch', \rest_get_server()->dispatch( $request ), \rest_get_server(), $request );
			$headers  = $response->get_headers();

			$this->assertSame( 429, $response->get_status() );
			$this->assertSame( 'activitypub_rate_limited', $response->get_data()['metadata']['code'] );
			$this->assertSame( 'https://w3id.org/fep/c180#rate-limit-exceeded', $response->get_data()['type'] );
			$this->assertSame( '0', $headers['RateLimit-Limit'], 'The answer states the allowance it was measured against.' );
			$this->assertSame( '0', $headers['RateLimit-Remaining'] );
			$this->assertArrayHasKey( 'Retry-After', $headers, 'The refusal says when to come back.' );

			/*
			 * The route used to be public to `Server::add_cache_headers()`, which leaves a public answer
			 * cacheable. Now that it answers per caller, the answer must not be stored by a shared cache
			 * and handed to the next caller.
			 */
			$this->assertStringContainsString( 'no-store', $headers['Cache-Control'] ?? '' );
		} finally {
			\remove_filter( 'activitypub_rate_limit', '__return_zero' );

			if ( null === $remote_addr ) {
				unset( $_SERVER['REMOTE_ADDR'] );
			} else {
				$_SERVER['REMOTE_ADDR'] = $remote_addr;
			}
		}
	}

	/**
	 * Test get_item with invalid URI.
	 *
	 * @covers ::get_item
	 */
	public function test_get_item_invalid_uri() {
		$this->expectException( \WPDieException::class );

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions' );
		$request->set_param( 'uri', 'invalid-uri' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'activitypub_invalid_object', $data['code'] );
	}

	/**
	 * Test get_item with Note object type.
	 *
	 * @covers ::get_item
	 */
	public function test_get_item() {
		$remote_object_filter = function () {
			return array(
				'type' => 'Note',
				'url'  => 'https://example.org/note',
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions' );
		$request->set_param( 'uri', 'https://example.org/note' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 302, $response->get_status() );
		$this->assertArrayHasKey( 'Location', $response->get_headers() );
		$this->assertStringContainsString( 'post-new.php?in_reply_to=', $response->get_headers()['Location'] );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );
	}

	/**
	 * Test get_item with custom follow URL filter.
	 *
	 * @covers ::get_item
	 */
	public function test_get_item_custom_follow_url() {
		$remote_object_filter = function () {
			return array(
				'type'  => 'Person',
				'url'   => 'https://example.org/person',
				'links' => array(
					array(
						'rel'  => 'self',
						'type' => 'application/activity+json',
						'href' => 'https://example.org/user/person',
					),
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		\add_filter( 'activitypub_interactions_follow_url', array( $this, 'follow_or_reply_url' ) );

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions' );
		$request->set_param( 'uri', 'https://example.org/person' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 302, $response->get_status() );
		$this->assertArrayHasKey( 'Location', $response->get_headers() );
		$this->assertEquals( $this->follow_or_reply_url(), $response->get_headers()['Location'] );

		\remove_filter( 'activitypub_interactions_follow_url', array( $this, 'follow_or_reply_url' ) );

		// Test with Webfinger.
		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions' );
		$request->set_param( 'uri', 'activitypub.blog@activitypub.blog' );

		$this->expectExceptionMessage( 'This Interaction type is not supported yet!' );

		rest_get_server()->dispatch( $request );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );
	}

	/**
	 * A follow link sends the visitor to the Following screen that exists for the site's actor mode.
	 *
	 * A browser visit to the route carries no REST nonce, so the current user is 0 (the blog actor's ID)
	 * even when the visitor is logged in to wp-admin.
	 *
	 * @covers ::get_item
	 *
	 * @dataProvider follow_screen_provider
	 *
	 * @param string $actor_mode The value of the `activitypub_actor_mode` option.
	 * @param bool   $logged_in  Whether the request is made by a known administrator (with a nonce).
	 * @param string $expected   The admin path the visitor is sent to.
	 */
	public function test_get_item_follow_screen( $actor_mode, $logged_in, $expected ) {
		$remote_object_filter = function () {
			return array(
				'type' => 'Person',
				'id'   => 'https://example.org/users/person',
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );
		\update_option( 'activitypub_actor_mode', $actor_mode );
		\update_option( 'activitypub_following_ui', '1' );
		\wp_set_current_user( $logged_in ? self::factory()->user->create( array( 'role' => 'administrator' ) ) : 0 );

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions' );
		$request->set_param( 'uri', 'https://example.org/users/person' );
		$request->set_param( 'intent', 'follow' );
		$response = \rest_get_server()->dispatch( $request );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );
		\delete_option( 'activitypub_actor_mode' );
		\delete_option( 'activitypub_following_ui' );

		$this->assertSame( 302, $response->get_status() );
		$this->assertSame(
			\admin_url( $expected . '&resource=' . \rawurlencode( 'https://example.org/users/person' ) ),
			$response->get_headers()['Location']
		);
	}

	/**
	 * Data provider for test_get_item_follow_screen().
	 *
	 * @return array[]
	 */
	public function follow_screen_provider() {
		$users = 'users.php?page=activitypub-following-list';
		$blog  = 'options-general.php?page=activitypub&tab=following';

		return array(
			'blog only, browser visit'      => array( ACTIVITYPUB_BLOG_MODE, false, $blog ),
			'blog only, known user'         => array( ACTIVITYPUB_BLOG_MODE, true, $blog ),
			'users only, browser visit'     => array( ACTIVITYPUB_ACTOR_MODE, false, $users ),
			'users only, known user'        => array( ACTIVITYPUB_ACTOR_MODE, true, $users ),
			'users and blog, browser visit' => array( ACTIVITYPUB_ACTOR_AND_BLOG_MODE, false, $users ),
			'users and blog, known user'    => array( ACTIVITYPUB_ACTOR_AND_BLOG_MODE, true, $users ),
		);
	}

	/**
	 * Test get_item with custom reply URL filter.
	 *
	 * @covers ::get_item
	 */
	public function test_get_item_custom_reply_url() {
		$remote_object_filter = function () {
			return array(
				'type' => 'Note',
				'url'  => 'https://example.org/note',
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		\add_filter( 'activitypub_interactions_reply_url', array( $this, 'follow_or_reply_url' ) );

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions' );
		$request->set_param( 'uri', 'https://example.org/note' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 302, $response->get_status() );
		$this->assertArrayHasKey( 'Location', $response->get_headers() );
		$this->assertEquals( $this->follow_or_reply_url(), $response->get_headers()['Location'] );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );
		\remove_filter( 'activitypub_interactions_reply_url', array( $this, 'follow_or_reply_url' ) );
	}

	/**
	 * Test get_item with WP_Error response from get_remote_object.
	 *
	 * @covers ::get_item
	 */
	public function test_get_item_wp_error() {
		$this->expectException( \WPDieException::class );

		$http_request_filter = function () {
			return new \WP_Error( 'http_request_failed', 'Connection failed.' );
		};
		\add_filter( 'pre_http_request', $http_request_filter );

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions' );
		$request->set_param( 'uri', 'https://example.org/person' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'activitypub_invalid_object', $data['code'] );
		$this->assertEquals( 'The URL is not supported!', $data['message'] );

		\remove_filter( 'pre_http_request', $http_request_filter );
	}

	/**
	 * Test get_item with invalid object without type.
	 *
	 * @covers ::get_item
	 */
	public function test_get_item_invalid_object() {
		$this->expectException( \WPDieException::class );

		$http_request_filter = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode(
					array(
						'url' => 'https://example.org/invalid',
					)
				),
			);
		};
		\add_filter( 'pre_http_request', $http_request_filter );

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions' );
		$request->set_param( 'uri', 'https://example.org/invalid' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( 'activitypub_invalid_object', $data['code'] );
		$this->assertEquals( 'The URL is not supported!', $data['message'] );

		\remove_filter( 'pre_http_request', $http_request_filter );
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
	 * Returns a valid follow URL.
	 */
	public function follow_or_reply_url() {
		return 'https://custom-follow-or-reply-url.com/?a=b&c=d';
	}

	/**
	 * Intent=quote_request redirects to the editor with quotation_of.
	 *
	 * @covers ::get_item
	 */
	public function test_get_item_quote_request_intent() {
		$remote_object_filter = function () {
			return array(
				'type' => 'Note',
				'url'  => 'https://example.org/note',
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions' );
		$request->set_param( 'uri', 'https://example.org/note' );
		$request->set_param( 'intent', 'quote_request' );
		$response = \rest_get_server()->dispatch( $request );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );

		$this->assertEquals( 302, $response->get_status() );
		$this->assertSame( \admin_url( 'post-new.php?quotation_of=' . \rawurlencode( 'https://example.org/note' ) ), $response->get_headers()['Location'] );
	}

	/**
	 * Intent=quote is a readable alias for quote_request and redirects the same way.
	 *
	 * @covers ::get_item
	 */
	public function test_get_item_quote_alias_intent() {
		$remote_object_filter = function () {
			return array(
				'type' => 'Note',
				'url'  => 'https://example.org/note',
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter, 10, 2 );

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions' );
		$request->set_param( 'uri', 'https://example.org/note' );
		$request->set_param( 'intent', 'quote' );
		$response = \rest_get_server()->dispatch( $request );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote_object_filter );

		$this->assertEquals( 302, $response->get_status() );
		$this->assertSame( \admin_url( 'post-new.php?quotation_of=' . \rawurlencode( 'https://example.org/note' ) ), $response->get_headers()['Location'] );
	}

	/**
	 * An intent value outside the enum is rejected before get_item() runs.
	 *
	 * @covers ::register_routes
	 */
	public function test_get_item_unknown_intent_rejected() {
		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions' );
		$request->set_param( 'uri', 'https://example.org/note' );
		$request->set_param( 'intent', 'boost' );
		$response = \rest_get_server()->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
	}

	/**
	 * The URI is taken from text shared with it, and every other form stays as it was.
	 *
	 * @covers ::sanitize_uri
	 *
	 * @dataProvider sanitize_uri_provider
	 *
	 * @param string $uri      The value of the `uri` parameter.
	 * @param string $expected The sanitized value.
	 */
	public function test_sanitize_uri( $uri, $expected ) {
		$controller = new Interaction_Controller();

		$this->assertSame( $expected, $controller->sanitize_uri( $uri ) );
	}

	/**
	 * Every scheme has an address that takes its link, and the link comes out as the HTTPS address.
	 *
	 * @covers ::get_protocol_handlers
	 * @covers ::sanitize_uri
	 */
	public function test_every_protocol_is_handled() {
		$this->set_permalink_structure( '/%postname%/' );

		$controller = new Interaction_Controller();
		$handlers   = Interaction_Controller::get_protocol_handlers();

		$this->assertSame( \array_keys( Interaction_Controller::PROTOCOLS ), \array_keys( $handlers ) );

		foreach ( Interaction_Controller::PROTOCOLS as $protocol => $intent ) {
			$query = array();
			\wp_parse_str( (string) \wp_parse_url( $handlers[ $protocol ], PHP_URL_QUERY ), $query );

			$this->assertStringStartsWith( \get_rest_url( null, '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions' ), $handlers[ $protocol ], $protocol );
			$this->assertStringEndsWith( 'uri=%s', $handlers[ $protocol ], $protocol );
			$this->assertSame( $intent, $query['intent'] ?? '', $protocol );
			$this->assertSame( 'https://remote.example/note/1', $controller->sanitize_uri( $protocol . ':remote.example/note/1' ), $protocol );

			// The intent of a scheme has to be one the route accepts.
			if ( $intent ) {
				$routes = \rest_get_server()->get_routes();

				$this->assertContains( $intent, $routes[ '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions' ][0]['args']['intent']['enum'], $protocol );
			}
		}
	}

	/**
	 * Data provider for test_sanitize_uri.
	 *
	 * @return array[]
	 */
	public function sanitize_uri_provider() {
		return array(
			'url'                       => array( 'https://remote.example/note/1', 'https://remote.example/note/1' ),
			'acct handle'               => array( 'acct:user@remote.example', 'user@remote.example' ),
			'handle with @'             => array( '@user@remote.example', 'user@remote.example' ),
			'handle'                    => array( 'user@remote.example', 'user@remote.example' ),
			'url after a space'         => array( ' https://remote.example/note/1', 'https://remote.example/note/1' ),
			'url with a space'          => array( 'https://remote.example/a b', 'https://remote.example/a%20b' ),
			'no url'                    => array( 'invalid-uri', 'http://invalid-uri' ),
			'text before the url'       => array( 'A post https://remote.example/note/1', 'https://remote.example/note/1' ),
			'title line before the url' => array( "A post\nhttps://remote.example/note/1?a=1&b=2", 'https://remote.example/note/1?a=1&b=2' ),
			'text around the url'       => array( 'Read https://remote.example/note/1 now', 'https://remote.example/note/1' ),
			'link without a scheme'     => array( 'web+activitypub:remote.example/note/1', 'https://remote.example/note/1' ),
			'link with slashes'         => array( 'web+share://remote.example/note/1', 'https://remote.example/note/1' ),
			'link with an intent'       => array( 'web+activitypub:remote.example/note/1?a=1&intent=follow', 'https://remote.example/note/1?a=1' ),
			'link with the same key'    => array( 'web+reply:remote.example/note/1?tag=a&tag=b', 'https://remote.example/note/1?tag=a&tag=b' ),
			'link to a dotted handle'   => array( 'web+follow:remote.example/@user.name', 'https://remote.example/@user.name' ),
			'link of another scheme'    => array( 'web+other:remote.example/note/1', '' ),
			'link with a url'           => array( 'web+reply:https://remote.example/note/1', 'https://remote.example/note/1' ),
			'link with a handle'        => array( 'web+follow:@user@remote.example', 'user@remote.example' ),
			'slash in the text'         => array( 'Rated 4/5.0 https://remote.example/note/1', 'https://remote.example/note/1' ),
			'text without a url'        => array( 'A post without a link', '' ),
		);
	}
}
