<?php
/**
 * Test file for Activitypub Webfinger.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

use Activitypub\Activity\Actor;
use Activitypub\Http;
use Activitypub\Webfinger;

/**
 * Test class for Activitypub Webfinger.
 *
 * @coversDefaultClass \Activitypub\Webfinger
 */
class Test_Webfinger extends \WP_UnitTestCase {
	/**
	 * Test the webfinger endpoint.
	 *
	 * @dataProvider the_cache_key_provider
	 * @covers ::generate_cache_key
	 *
	 * @param string $uri The URI to generate the cache key for.
	 * @param string $hash The expected hash.
	 */
	public function test_generate_cache_key( $uri, $hash ) {
		$cache_key = Webfinger::generate_cache_key( $uri );

		$this->assertEquals( $cache_key, 'webfinger_' . $hash );
	}

	/**
	 * Cache key provider.
	 *
	 * @return array[]
	 */
	public function the_cache_key_provider() {
		return array(
			array( 'http://example.org/?author=1', md5( 'http://example.org/?author=1' ) ),
			array( '@author@example.org', md5( 'acct:author@example.org' ) ),
			array( 'author@example.org', md5( 'acct:author@example.org' ) ),
			array( 'acct:author@example.org', md5( 'acct:author@example.org' ) ),
			array( 'https://example.org', md5( 'https://example.org' ) ),
		);
	}

	/**
	 * Test the get_identifier_and_host method.
	 *
	 * @dataProvider the_identifier_and_host_provider
	 * @covers ::get_identifier_and_host
	 *
	 * @param string $uri        The URI to generate the identifier and host for.
	 * @param string $identifier The expected identifier.
	 * @param string $host       The expected host.
	 */
	public function test_get_identifier_and_host( $uri, $identifier, $host ) {
		$this->assertEquals(
			array( $identifier, $host ),
			Webfinger::get_identifier_and_host( $uri )
		);
	}

	/**
	 * Identifier and host provider.
	 *
	 * @return array[]
	 */
	public function the_identifier_and_host_provider() {
		return array(
			array( 'author@example.org', 'acct:author@example.org', 'example.org' ),
			array( 'acct:author@example.org', 'acct:author@example.org', 'example.org' ),
			// Schemes are case-insensitive, so this must not fall through to URL parsing.
			array( 'ACCT:author@EXAMPLE.org', 'ACCT:author@EXAMPLE.org', 'example.org' ),
			// The host is after the last `@`, not the first.
			array( 'acct:a@b@example.org', 'acct:a@b@example.org', 'example.org' ),
			array( 'https://example.org/@pfefferle', 'https://example.org/@pfefferle', 'example.org' ),
			array( 'mailto:pfefferle@example.org', 'mailto:pfefferle@example.org', 'example.org' ),
			array( 'xmpp:pfefferle@example.com', 'xmpp:pfefferle@example.com', 'example.com' ),
			// A handle's port is kept for the lookup URL.
			array( 'author@example.org:8443', 'acct:author@example.org:8443', 'example.org:8443' ),
			array( '//example.org/@pfefferle', '//example.org/@pfefferle', 'example.org' ),
			// Brackets are kept: this host is also used to build WebFinger and intent URLs.
			array( 'https://[2001:db8::1]/@pfefferle', 'https://[2001:db8::1]/@pfefferle', '[2001:db8::1]' ),
			array( 'ftp://example.org/@pfefferle', 'ftp://example.org/@pfefferle', 'example.org' ),
			// A digit or hyphen in the scheme must not make this read as a handle.
			array( 'web3://example.org/@pfefferle', 'web3://example.org/@pfefferle', 'example.org' ),
			array( 'view-source://example.org/x', 'view-source://example.org/x', 'example.org' ),
			// Internationalized handles: the userpart is percent-encoded and the host is the A-label.
			array( 'ελπίδα@ఉదాహరణ.example', 'acct:%CE%B5%CE%BB%CF%80%CE%AF%CE%B4%CE%B1@xn--noc6ci4b4b3a.example', 'xn--noc6ci4b4b3a.example' ),
			array( 'acct:小明@example.中国', 'acct:%E5%B0%8F%E6%98%8E@example.xn--fiqs8s', 'example.xn--fiqs8s' ),
			array( 'user1@café.example', 'acct:user1@xn--caf-dma.example', 'xn--caf-dma.example' ),
			// Already in that form, or ASCII that is allowed as it is: unchanged.
			array( 'acct:ren%C3%A9e@xn--d5b6ci4b4b3a.example', 'acct:ren%C3%A9e@xn--d5b6ci4b4b3a.example', 'xn--d5b6ci4b4b3a.example' ),
			array( "anne.o'neill+notes@example.org", "acct:anne.o'neill+notes@example.org", 'example.org' ),
			array( 'https://ఉదాహరణ.example/@user1', 'https://ఉదాహరణ.example/@user1', 'xn--noc6ci4b4b3a.example' ),
		);
	}

	/**
	 * Test that get_host() folds a host for comparison.
	 *
	 * @covers ::get_host
	 */
	public function test_get_host_folds_for_comparison() {
		$this->assertSame( 'example.org', Webfinger::get_host( 'https://EXAMPLE.org/@pfefferle' ) );
		$this->assertSame( 'example.org', Webfinger::get_host( 'https://example.org./@pfefferle' ) );
		$this->assertSame( 'example.org', Webfinger::get_host( 'acct:pfefferle@Example.org.' ) );
		$this->assertSame( '2001:db8::1', Webfinger::get_host( 'https://[2001:db8::1]/@pfefferle' ) );
		$this->assertSame( '', Webfinger::get_host( '' ) );
	}

	/**
	 * Test the get_data method.
	 *
	 * @dataProvider the_get_data_provider
	 * @covers ::get_data
	 *
	 * @param string $uri      The URI to get data for.
	 * @param array  $data     The data to return.
	 * @param array  $expected The expected data.
	 */
	public function test_get_data( $uri, $data, $expected ) {
		$filter = function () use ( $data ) {
			return $data;
		};
		\add_filter( 'pre_http_request', $filter );

		$data = Webfinger::get_data( $uri );

		$this->assertEquals( $expected, $data );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * Data provider for test_get_data.
	 *
	 * @return array[]
	 */
	public function the_get_data_provider() {
		return array(
			array(
				'http://example.org/?author=1',
				array(
					'response' => array(
						'code' => 200,
					),
					'body'     => '{ "subject": "acct:pfefferle@example.org", "aliases": [ "https://example.org/?author=1" ] }',
				),
				array(
					'subject' => 'acct:pfefferle@example.org',
					'aliases' => array( 'https://example.org/?author=1' ),
				),
			),
			array(
				'http://example.org/?author=1',
				array(
					'response' => array(
						'code' => 400,
					),
					'body'     => 'error',
				),
				new \WP_Error(
					400,
					__( 'Failed HTTP Request', 'activitypub' ),
					array( 'status' => 400 )
				),
			),
			array(
				'test@example.org',
				array(
					'response' => array(
						'code' => 404,
					),
					'body'     => '{"type":"about:blank","title":"activitypub_wrong_host"}',
				),
				new \WP_Error(
					404,
					__( 'Failed HTTP Request', 'activitypub' ),
					array( 'status' => 404 )
				),
			),
		);
	}

	/**
	 * Test the resolve method.
	 *
	 * @dataProvider the_resolve_provider
	 * @covers ::resolve
	 *
	 * @param string $uri      The URI to resolve.
	 * @param array  $data     The data to return.
	 * @param mixed  $expected The expected result.
	 */
	public function test_resolve( $uri, $data, $expected ) {
		$filter = function () use ( $data ) {
			return $data;
		};
		\add_filter( 'pre_http_request', $filter );

		$data = Webfinger::resolve( $uri );

		$this->assertEquals( $expected, $data );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * Data provider for test_resolve.
	 *
	 * @return array[]
	 */
	public function the_resolve_provider() {
		return array(
			array(
				'http://example.org/?author=1',
				array(
					'response' => array(
						'code' => 200,
					),
					'body'     => '{ "subject": "acct:test@example.org", "aliases": [ "https://example.org/?author=1" ] }',
				),
				new \WP_Error(
					'webfinger_missing_links',
					__( 'No valid Link elements found.', 'activitypub' ),
					array( 'status' => 400 )
				),
			),
			array(
				'http://example.org/?author=1',
				array(
					'response' => array(
						'code' => 200,
					),
					'body'     => '{ "subject": "acct:test@example.org", "aliases": [ "https://example.org/?author=1" ], "links": [] }',
				),
				new \WP_Error(
					'webfinger_missing_links',
					__( 'No valid Link elements found.', 'activitypub' ),
					array( 'status' => 400 )
				),
			),
			array(
				'http://example.org/?author=1',
				array(
					'response' => array(
						'code' => 200,
					),
					'body'     => '{ "subject": "acct:test@example.org", "aliases": [ "https://example.org/?author=1" ], "links": [ { "rel": "http://webfinger.net/rel/profile-page", "href": "https://example.org/?author=1" } ] }',
				),
				new \WP_Error(
					'webfinger_url_no_activitypub',
					__( 'The Site supports WebFinger but not ActivityPub', 'activitypub' ),
					array( 'status' => 400 )
				),
			),
			array(
				'http://example.org/?author=1',
				array(
					'response' => array(
						'code' => 200,
					),
					'body'     => '{ "subject": "acct:test@example.org", "aliases": [ "https://example.org/?author=1" ], "links": [ { "rel": "self", "type": "application/activity+json", "href": "https://example.org/?author=1" } ] }',
				),
				'https://example.org/?author=1',
			),
		);
	}

	/**
	 * Test the guess method.
	 *
	 * @dataProvider the_guess_provider
	 * @covers ::guess
	 *
	 * @param string $actor_or_uri The Actor or URI.
	 * @param string $expected     The expected result.
	 */
	public function test_guess( $actor_or_uri, $expected ) {
		$this->assertEquals( $expected, Webfinger::guess( $actor_or_uri ) );
	}

	/**
	 * Guess provider.
	 *
	 * @return array[]
	 */
	public function the_guess_provider() {
		return array(
			array(
				array(
					'id'                => 'https://example.org/users/alice%40victim.example',
					'preferredUsername' => 'alice%40victim.example',
				),
				'example.org@example.org',
			),
			array(
				array( 'id' => 'https://example.org/users/ren%C3%A9e' ),
				'renée@example.org',
			),
			array(
				array(
					'id'                => 'https://example.org/users/42',
					'preferredUsername' => '@alice',
				),
				'42@example.org',
			),
			array(
				array(
					'id'                => 'https://example.org/users/42',
					'preferredUsername' => 'alïce',
				),
				'alïce@example.org',
			),
			array(
				array(
					'id'                => 'https://example.org/users/42',
					'preferredUsername' => 'alice',
				),
				'alice@example.org',
			),
			array(
				'http://example.org/?author=1',
				'example.org@example.org',
			),
			array(
				'https://example.org/@author',
				'author@example.org',
			),
			array(
				'https://example.org/users/author',
				'author@example.org',
			),
			array(
				Actor::init_from_array(
					array(
						'id'                => 'https://example.org/users/author',
						'preferredUsername' => 'author',
					)
				),
				'author@example.org',
			),
			array(
				Actor::init_from_array(
					array(
						'id'   => 'https://example.org/users/author',
						'name' => 'john',
					)
				),
				'author@example.org',
			),
		);
	}

	/**
	 * Test get_intent_endpoint with FEP-3b86 link.
	 *
	 * @covers ::get_intent_endpoint
	 */
	public function test_get_intent_endpoint_fep3b86() {
		$filter = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode(
					array(
						'subject' => 'acct:user@example.com',
						'links'   => array(
							array(
								'rel'      => 'https://w3id.org/fep/3b86/like',
								'template' => 'https://example.com/intent/like?object={object}',
							),
						),
					)
				),
			);
		};
		\add_filter( 'pre_http_request', $filter );

		$result = Webfinger::get_intent_endpoint( 'user@example.com', 'like' );

		$this->assertEquals( 'https://example.com/intent/like?object={object}', $result );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * Test get_intent_endpoint falls back to OStatus subscribe.
	 *
	 * @covers ::get_intent_endpoint
	 */
	public function test_get_intent_endpoint_ostatus_fallback() {
		$filter = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode(
					array(
						'subject' => 'acct:user@example.com',
						'links'   => array(
							array(
								'rel'      => 'http://ostatus.org/schema/1.0/subscribe',
								'template' => 'https://example.com/authorize_interaction?uri={uri}',
							),
						),
					)
				),
			);
		};
		\add_filter( 'pre_http_request', $filter );

		$result = Webfinger::get_intent_endpoint( 'user@example.com', 'like', true );

		$this->assertEquals( 'https://example.com/authorize_interaction?uri={uri}', $result );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * Data provider for failed lookups of the remote host.
	 *
	 * @return array[]
	 */
	public function failed_lookup_provider() {
		return array(
			'transport error' => array( 'refused.example', new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to refused.example port 443' ) ),
			'not found'       => array(
				'missing.example',
				array(
					'response' => array( 'code' => 404 ),
					'headers'  => array(),
					'body'     => 'Not Found',
				),
			),
		);
	}

	/**
	 * A failed lookup gives visitors a fixed error, not the details of the request to the other host.
	 *
	 * @dataProvider failed_lookup_provider
	 * @covers ::get_intent_endpoint
	 *
	 * @param string          $host     The host of the looked up account.
	 * @param array|\WP_Error $response The response of the other host.
	 */
	public function test_get_intent_endpoint_hides_lookup_details( $host, $response ) {
		$filter = static function () use ( $response ) {
			return $response;
		};
		\add_filter( 'pre_http_request', $filter );

		$result = Webfinger::get_intent_endpoint( 'user@' . $host, 'follow', true );

		\remove_filter( 'pre_http_request', $filter );

		$this->assertWPError( $result );
		$this->assertSame( 'webfinger_lookup_failed', $result->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );

		$invalid = Webfinger::get_intent_endpoint( 'not an identifier', 'follow', true );
		$this->assertSame( 'webfinger_invalid_identifier', $invalid->get_error_code(), 'The input check is still passed on.' );
	}

	/**
	 * Test get_intent_endpoint without fallback returns error.
	 *
	 * @covers ::get_intent_endpoint
	 */
	public function test_get_intent_endpoint_no_fallback_returns_error() {
		$filter = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode(
					array(
						'subject' => 'acct:user@example.com',
						'links'   => array(
							array(
								'rel'      => 'http://ostatus.org/schema/1.0/subscribe',
								'template' => 'https://example.com/authorize_interaction?uri={uri}',
							),
						),
					)
				),
			);
		};
		\add_filter( 'pre_http_request', $filter );

		$result = Webfinger::get_intent_endpoint( 'user@example.com', 'like', false );

		$this->assertWPError( $result );
		$this->assertEquals( 'webfinger_missing_intent_endpoint', $result->get_error_code() );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * Test get_intent_endpoint falls back to the FEP-3b86 Object Intent link.
	 *
	 * The generic Object Intent acts as a "paste the URL into my home server"
	 * link and is preferred over the last-resort Mastodon-style URL when
	 * advertised by the remote actor.
	 *
	 * @covers ::get_intent_endpoint
	 */
	public function test_get_intent_endpoint_object_intent_fallback() {
		$filter = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode(
					array(
						'subject' => 'acct:user@example.com',
						'links'   => array(
							array(
								'rel'      => 'https://w3id.org/fep/3b86/Object',
								'template' => 'https://example.com/intent/object?uri={uri}',
							),
						),
					)
				),
			);
		};
		\add_filter( 'pre_http_request', $filter );

		// No `like` intent advertised, no OStatus subscribe link — should fall
		// back to the Object Intent rather than the Mastodon-style last-resort URL.
		$result = Webfinger::get_intent_endpoint( 'user@example.com', 'like', true );

		$this->assertEquals( 'https://example.com/intent/object?uri={uri}', $result );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * Test get_intent_endpoint prefers OStatus subscribe over the Object Intent.
	 *
	 * @covers ::get_intent_endpoint
	 */
	public function test_get_intent_endpoint_ostatus_preferred_over_object_intent() {
		$filter = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode(
					array(
						'subject' => 'acct:user@example.com',
						'links'   => array(
							array(
								'rel'      => 'http://ostatus.org/schema/1.0/subscribe',
								'template' => 'https://example.com/authorize_interaction?uri={uri}',
							),
							array(
								'rel'      => 'https://w3id.org/fep/3b86/Object',
								'template' => 'https://example.com/intent/object?uri={uri}',
							),
						),
					)
				),
			);
		};
		\add_filter( 'pre_http_request', $filter );

		$result = Webfinger::get_intent_endpoint( 'user@example.com', 'like', true );

		$this->assertEquals( 'https://example.com/authorize_interaction?uri={uri}', $result );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * Test get_intent_endpoint last-resort Mastodon-compatible URL for handle.
	 *
	 * @covers ::get_intent_endpoint
	 */
	public function test_get_intent_endpoint_mastodon_fallback_from_handle() {
		// Provide links that don't match any intent or OStatus template.
		$filter = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode(
					array(
						'subject' => 'acct:user@mastodon.social',
						'links'   => array(
							array(
								'rel'  => 'self',
								'type' => 'application/activity+json',
								'href' => 'https://mastodon.social/users/user',
							),
						),
					)
				),
			);
		};
		\add_filter( 'pre_http_request', $filter );

		$result = Webfinger::get_intent_endpoint( 'user@mastodon.social', 'like', true );

		$this->assertEquals( 'https://mastodon.social/authorize_interaction?uri={uri}', $result );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * Test get_intent_endpoint with missing links returns error.
	 *
	 * @covers ::get_intent_endpoint
	 */
	public function test_get_intent_endpoint_missing_links() {
		$filter = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode(
					array(
						'subject' => 'acct:user@example.com',
					)
				),
			);
		};
		\add_filter( 'pre_http_request', $filter );

		$result = Webfinger::get_intent_endpoint( 'user@example.com', 'like' );

		$this->assertWPError( $result );
		$this->assertEquals( 'webfinger_missing_links', $result->get_error_code() );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * Test get_intent_endpoint with a full URL intent.
	 *
	 * @covers ::get_intent_endpoint
	 */
	public function test_get_intent_endpoint_full_url_intent() {
		$filter = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode(
					array(
						'subject' => 'acct:user@example.com',
						'links'   => array(
							array(
								'rel'      => 'https://custom.example/intent/share',
								'template' => 'https://example.com/share?url={uri}',
							),
						),
					)
				),
			);
		};
		\add_filter( 'pre_http_request', $filter );

		$result = Webfinger::get_intent_endpoint( 'user@example.com', 'https://custom.example/intent/share' );

		$this->assertEquals( 'https://example.com/share?url={uri}', $result );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * Test that WebFinger 4xx failures are cached (longer duration).
	 *
	 * @covers ::get_data
	 */
	public function test_get_data_caches_4xx_failure() {
		$webfinger_url = 'https://unreachable.example/.well-known/webfinger?resource=acct%3Afailure-test-4xx%40unreachable.example';

		// Clear Http cache.
		\delete_transient( Http::generate_cache_key( $webfinger_url ) );

		// Mock a 404 HTTP response.
		$request_count = 0;
		$filter        = function () use ( &$request_count ) {
			++$request_count;
			return array(
				'response' => array(
					'code' => 404,
				),
				'body'     => 'Not Found',
			);
		};
		\add_filter( 'pre_http_request', $filter );

		// First call should make an HTTP request and return an error.
		$result = Webfinger::get_data( 'failure-test-4xx@unreachable.example' );

		$this->assertWPError( $result );
		$this->assertEquals( 404, $result->get_error_code() );
		$this->assertEquals( 1, $request_count, 'First call should make one HTTP request' );

		// Second call should return cached error without making another HTTP request.
		$result = Webfinger::get_data( 'failure-test-4xx@unreachable.example' );

		$this->assertWPError( $result );
		$this->assertEquals( 404, $result->get_error_code() );
		$this->assertEquals( 1, $request_count, 'Second call should use cache, not make another HTTP request' );

		\remove_filter( 'pre_http_request', $filter );

		// Clean up.
		\delete_transient( Http::generate_cache_key( $webfinger_url ) );
	}

	/**
	 * Test that WebFinger 5xx failures are cached (shorter duration).
	 *
	 * @covers ::get_data
	 */
	public function test_get_data_caches_5xx_failure() {
		$webfinger_url = 'https://unreachable.example/.well-known/webfinger?resource=acct%3Afailure-test-5xx%40unreachable.example';

		// Clear Http cache.
		\delete_transient( Http::generate_cache_key( $webfinger_url ) );

		// Mock a 503 HTTP response.
		$request_count = 0;
		$filter        = function () use ( &$request_count ) {
			++$request_count;
			return array(
				'response' => array(
					'code' => 503,
				),
				'body'     => 'Service Unavailable',
			);
		};
		\add_filter( 'pre_http_request', $filter );

		// First call should make an HTTP request and return an error.
		$result = Webfinger::get_data( 'failure-test-5xx@unreachable.example' );

		$this->assertWPError( $result );
		$this->assertEquals( 503, $result->get_error_code() );
		$this->assertEquals( 1, $request_count, 'First call should make one HTTP request' );

		// Second call should return cached error without making another HTTP request.
		$result = Webfinger::get_data( 'failure-test-5xx@unreachable.example' );

		$this->assertWPError( $result );
		$this->assertEquals( 503, $result->get_error_code() );
		$this->assertEquals( 1, $request_count, 'Second call should use cache, not make another HTTP request' );

		\remove_filter( 'pre_http_request', $filter );

		// Clean up.
		\delete_transient( Http::generate_cache_key( $webfinger_url ) );
	}

	/**
	 * Test that WebFinger timeout failures are cached (shorter duration).
	 *
	 * @covers ::get_data
	 */
	public function test_get_data_caches_timeout_failure() {
		$webfinger_url = 'https://unreachable.example/.well-known/webfinger?resource=acct%3Afailure-test-timeout%40unreachable.example';

		// Clear Http cache.
		\delete_transient( Http::generate_cache_key( $webfinger_url ) );

		// Mock a timeout (WP_Error).
		$request_count = 0;
		$filter        = function () use ( &$request_count ) {
			++$request_count;
			return new \WP_Error( 'http_request_failed', 'Connection timed out' );
		};
		\add_filter( 'pre_http_request', $filter );

		// First call should make an HTTP request and return an error.
		$result = Webfinger::get_data( 'failure-test-timeout@unreachable.example' );

		$this->assertWPError( $result );
		$this->assertEquals( 1, $request_count, 'First call should make one HTTP request' );

		// Second call should return cached error without making another HTTP request.
		$result = Webfinger::get_data( 'failure-test-timeout@unreachable.example' );

		$this->assertWPError( $result );
		$this->assertEquals( 1, $request_count, 'Second call should use cache, not make another HTTP request' );

		\remove_filter( 'pre_http_request', $filter );

		// Clean up.
		\delete_transient( Http::generate_cache_key( $webfinger_url ) );
	}

	/**
	 * Test that WebFinger successes are still cached properly.
	 *
	 * @covers ::get_data
	 */
	public function test_get_data_caches_success() {
		$uri = 'success-test@reachable.example';

		// Clear any existing cache.
		$transient_key = Webfinger::generate_cache_key( $uri );
		\delete_transient( $transient_key );

		// Mock a successful HTTP response.
		$request_count = 0;
		$filter        = function () use ( &$request_count ) {
			++$request_count;
			return array(
				'response' => array(
					'code' => 200,
				),
				'body'     => '{ "subject": "acct:success-test@reachable.example", "links": [] }',
			);
		};
		\add_filter( 'pre_http_request', $filter );

		// First call should make an HTTP request.
		$result = Webfinger::get_data( $uri );

		$this->assertIsArray( $result );
		$this->assertEquals( 'acct:success-test@reachable.example', $result['subject'] );
		$this->assertEquals( 1, $request_count, 'First call should make one HTTP request' );

		// Second call should use cache.
		$result = Webfinger::get_data( $uri );

		$this->assertIsArray( $result );
		$this->assertEquals( 'acct:success-test@reachable.example', $result['subject'] );
		$this->assertEquals( 1, $request_count, 'Second call should use cache, not make another HTTP request' );

		\remove_filter( 'pre_http_request', $filter );

		// Clean up.
		\delete_transient( $transient_key );
	}

	/**
	 * A username that starts with `@` keeps it in the `acct:` URI.
	 *
	 * @covers ::get_acct
	 */
	public function test_get_acct_keeps_leading_at_in_username() {
		$this->assertSame( 'acct:@alice@example.org', Webfinger::get_acct( '@alice@example.org' ) );
	}

	/**
	 * Test that valid acct identifiers are recognized.
	 *
	 * @covers ::is_acct
	 * @dataProvider data_valid_accts
	 *
	 * @param string $value The value under test.
	 */
	public function test_is_acct_valid( $value ) {
		$this->assertTrue( Webfinger::is_acct( $value ) );
	}

	/**
	 * Provider for valid acct identifiers.
	 *
	 * @return array
	 */
	public function data_valid_accts() {
		return array(
			'plain acct'          => array( 'user@example.com' ),
			'leading at'          => array( '@user@example.com' ),
			'acct uri'            => array( 'acct:user@example.com' ),
			'multi-segment host'  => array( 'user@subdomain.example.com' ),
			'numeric local part'  => array( 'user42@example.com' ),
			'dots in local part'  => array( 'first.last@example.com' ),
			'underscore in local' => array( 'first_last@example.com' ),
			'dash in local'       => array( 'first-last@example.com' ),
			'plus in local'       => array( 'anne.notes+news@example.com' ),
			'accented local'      => array( 'renée@example.com' ),
			'cyrillic local'      => array( 'иван@example.com' ),
			'greek local'         => array( 'ελπίδα@example.com' ),
			'chinese local'       => array( '小明@example.com' ),
			'devanagari local'    => array( 'किरण@example.com' ),
			'arabic local'        => array( 'ليلى@example.com' ),
			'encoded local'       => array( 'ren%C3%A9e@example.com' ),
			'unicode host'        => array( 'user1@ఉదాహరణ.example' ),
			'unicode tld'         => array( 'user1@example.中国' ),
			'a-label host'        => array( 'user1@xn--caf-dma.example' ),
			'a-label tld'         => array( 'user1@example.xn--fiqs8s' ),
			'mixed-script tld'    => array( 'user1@example.vermögensberater' ),
		);
	}

	/**
	 * Test that non-acct values are rejected.
	 *
	 * @covers ::is_acct
	 * @dataProvider data_invalid_accts
	 *
	 * @param mixed $value The value under test.
	 */
	public function test_is_acct_invalid( $value ) {
		$this->assertFalse( Webfinger::is_acct( $value ) );
	}

	/**
	 * Provider for non-acct values.
	 *
	 * @return array
	 */
	public function data_invalid_accts() {
		return array(
			'cjk after tld'   => array( 'user@example.com今日は' ),
			'kana after tld'  => array( 'user@example.comです' ),
			'trailing hyphen' => array( 'user@example.com-' ),
			'empty string'    => array( '' ),
			'plain word'      => array( 'user' ),
			'url'             => array( 'https://example.com/users/user' ),
			'mailto uri'      => array( 'mailto:user@example.com' ),
			'host only'       => array( '@example.com' ),
			'no tld'          => array( 'user@host' ),
			'trailing slash'  => array( 'user@example.com/' ),
			'trailing line'   => array( "user@example.com\n" ),
			'null'            => array( null ),
			'integer'         => array( 42 ),
			'array'           => array( array( 'user@example.com' ) ),
		);
	}

	/**
	 * Test that a handle's host stops at a path, query or fragment.
	 *
	 * The host is taken off the string itself for `acct:`-style identifiers, so without cutting
	 * there `acct:user@example.com#x` carries `#x` into the host and misses a domain block on
	 * `example.com`.
	 *
	 * @covers ::get_host
	 *
	 * @dataProvider handle_host_suffix_provider
	 *
	 * @param string $identifier The identifier.
	 * @param string $expected   The expected host.
	 */
	public function test_get_host_cuts_handle_suffixes( $identifier, $expected ) {
		$this->assertSame( $expected, Webfinger::get_host( $identifier ) );
	}

	/**
	 * Data provider for handle hosts with a path, query or fragment.
	 *
	 * @return array<string, array{0:string, 1:string}>
	 */
	public function handle_host_suffix_provider() {
		return array(
			'path'          => array( 'acct:user@example.com/x', 'example.com' ),
			'path, query'   => array( 'user@example.com/x?a=1', 'example.com' ),
			// An `@` after the host starts the host that is looked up, so that is the one checked.
			'@ in path'     => array( 'acct:user@example.com/@evil.com', 'evil.com' ),
			'@ in fragment' => array( 'acct:user@example.com#@evil.com', 'evil.com' ),
			'# in local'    => array( 'acct:user#x@evil.com', 'evil.com' ),
			'authority'     => array( 'xmpp://guest@example.com', 'example.com' ),
			'fragment'      => array( 'acct:user@example.com#x', 'example.com' ),
			'query'         => array( 'user@example.com?a=1', 'example.com' ),
			'both'          => array( 'acct:user@example.com?a=1#x', 'example.com' ),
			'plain'         => array( 'acct:user@example.com', 'example.com' ),
			'nothing left'  => array( 'user@#x', '' ),
		);
	}

	/**
	 * Test that non-string members of a remote document do not fatal.
	 *
	 * `str_starts_with()` on an array is a TypeError on PHP 8.
	 *
	 * @covers ::uri_to_acct
	 */
	public function test_uri_to_acct_ignores_non_string_members() {
		$filter = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode(
					array(
						'subject' => array( 'acct:user@example.com' ),
						'aliases' => array( array( 'acct:user@example.com' ), 'acct:real@example.com' ),
					)
				),
			);
		};

		\add_filter( 'pre_http_request', $filter );

		$result = Webfinger::uri_to_acct( 'https://example.com/user' );

		\remove_filter( 'pre_http_request', $filter );

		$this->assertSame( 'acct:real@example.com', $result );
	}

	/**
	 * Test that unexpected `links` shapes do not warn or fatal.
	 *
	 * @covers ::resolve
	 *
	 * @dataProvider unexpected_links_provider
	 *
	 * @param mixed  $links The `links` member the remote server returns.
	 * @param string $code  The expected error code.
	 */
	public function test_resolve_ignores_unexpected_links( $links, $code ) {
		$filter = function () use ( $links ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode(
					array(
						'subject' => 'acct:user@example.com',
						'links'   => $links,
					)
				),
			);
		};

		\add_filter( 'pre_http_request', $filter );

		$result = Webfinger::resolve( 'user@example.com' );

		\remove_filter( 'pre_http_request', $filter );

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	/**
	 * Data provider for unexpected `links` shapes.
	 *
	 * @return array[] Test parameters.
	 */
	public function unexpected_links_provider() {
		return array(
			'not an array'       => array( 'not-an-array', 'webfinger_missing_links' ),
			// `isset()` on a string offset is false rather than fatal, so each entry is skipped.
			'list of non-arrays' => array( array( 'x', 5, null ), 'webfinger_url_no_activitypub' ),
			'self link no href'  => array(
				array(
					array(
						'rel'  => 'self',
						'type' => 'application/activity+json',
					),
				),
				'webfinger_url_no_activitypub',
			),
		);
	}

	/**
	 * Test that non-string link members do not fatal.
	 *
	 * `strtolower()` on an array is a TypeError on PHP 8, and a non-string template would reach
	 * `str_replace()` in the REST controllers.
	 *
	 * @covers ::get_intent_endpoint
	 */
	public function test_get_intent_endpoint_ignores_non_string_members() {
		$filter = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode(
					array(
						'subject' => 'acct:user@example.com',
						'links'   => array(
							array(
								'rel'      => array( 'http://ostatus.org/schema/1.0/subscribe' ),
								'template' => 'https://example.com/a?uri={uri}',
							),
							array(
								'rel'      => 'http://ostatus.org/schema/1.0/subscribe',
								'template' => array( 'https://example.com/b?uri={uri}' ),
							),
						),
					)
				),
			);
		};

		\add_filter( 'pre_http_request', $filter );

		$result = Webfinger::get_intent_endpoint( 'user@example.com', 'like' );

		\remove_filter( 'pre_http_request', $filter );

		$this->assertWPError( $result );
	}

	/**
	 * Mock a WebFinger response carrying the given links.
	 *
	 * @param array $links The `links` array the remote server returns.
	 *
	 * @return callable The filter callback, for `remove_filter()`.
	 */
	private function mock_webfinger_links( $links ) {
		$filter = function () use ( $links ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => \wp_json_encode(
					array(
						'subject' => 'acct:user@example.com',
						'links'   => $links,
					)
				),
			);
		};

		\add_filter( 'pre_http_request', $filter );

		return $filter;
	}

	/**
	 * Test that intent templates with an unsafe scheme are rejected.
	 *
	 * @covers ::get_intent_endpoint
	 *
	 * @dataProvider unsafe_intent_template_provider
	 *
	 * @param string $template The template returned by the remote WebFinger server.
	 */
	public function test_get_intent_endpoint_rejects_unsafe_scheme( $template ) {
		$filter = $this->mock_webfinger_links(
			array(
				array(
					'rel'      => 'https://w3id.org/fep/3b86/like',
					'template' => $template,
				),
			)
		);

		$result = Webfinger::get_intent_endpoint( 'user@example.com', 'like' );

		\remove_filter( 'pre_http_request', $filter );

		$this->assertWPError( $result );
		$this->assertSame( 'webfinger_missing_intent_endpoint', $result->get_error_code() );
	}

	/**
	 * Data provider for unsafe intent templates.
	 *
	 * @return array[] Test parameters.
	 */
	public function unsafe_intent_template_provider() {
		return array(
			'javascript scheme'           => array( 'javascript:alert(1)//{uri}' ),
			'javascript scheme uppercase' => array( 'JavaScript:alert(1)//{uri}' ),
			'javascript scheme padded'    => array( "  \tjavascript:alert(1)//{uri}" ),
			'data scheme'                 => array( 'data:text/html;base64,PHNjcmlwdD48L3NjcmlwdD4=' ),
			'blob scheme'                 => array( 'blob:https://example.com/1234' ),
			'vbscript scheme'             => array( 'vbscript:msgbox(1)' ),
			'entity encoded scheme'       => array( 'java&#115;cript:alert(1)//{uri}' ),
			'entity encoded first char'   => array( '&#106;avascript:alert(1)//{uri}' ),
			'entity encoded colon'        => array( 'javascript&colon;alert(1)//{uri}' ),
			'tab inside scheme'           => array( "jav\tascript:alert(1)//{uri}" ),
			'null byte inside scheme'     => array( "java\0script:alert(1)//{uri}" ),
			'file scheme'                 => array( 'file:///etc/passwd' ),
			'protocol relative'           => array( '//example.com/intent?uri={uri}' ),
			'relative path'               => array( '/intent/follow?uri={uri}' ),
			'scheme without host'         => array( 'https:///intent?uri={uri}' ),
			'bad scheme with authority'   => array( 'javascript://example.com/%0aalert(1)' ),
			'unsupported scheme'          => array( 'ftp://example.com/intent?uri={uri}' ),
			'empty template'              => array( '' ),
			'whitespace only'             => array( '   ' ),
		);
	}

	/**
	 * Test that safe intent templates are returned untouched.
	 *
	 * @covers ::get_intent_endpoint
	 *
	 * @dataProvider safe_intent_template_provider
	 *
	 * @param string $template The template returned by the remote WebFinger server.
	 */
	public function test_get_intent_endpoint_accepts_safe_scheme( $template ) {
		$filter = $this->mock_webfinger_links(
			array(
				array(
					'rel'      => 'https://w3id.org/fep/3b86/like',
					'template' => $template,
				),
			)
		);

		$result = Webfinger::get_intent_endpoint( 'user@example.com', 'like' );

		\remove_filter( 'pre_http_request', $filter );

		$this->assertSame( $template, $result );
	}

	/**
	 * Data provider for safe intent templates.
	 *
	 * Schemes are case-insensitive, so an uppercase one must survive the protocol check.
	 *
	 * @return array[] Test parameters.
	 */
	public function safe_intent_template_provider() {
		return array(
			'https scheme'      => array( 'https://example.com/intent/like?object={object}' ),
			'http scheme'       => array( 'http://example.com/intent/like?object={object}' ),
			'uppercase scheme'  => array( 'HTTPS://example.com/intent/like?object={object}' ),
			'mixed case scheme' => array( 'Https://example.com/intent/like?object={object}' ),
			'non standard port' => array( 'https://example.com:8443/intent?uri={uri}' ),
			'punycode host'     => array( 'https://xn--80ak6aa92e.com/intent?uri={uri}' ),
		);
	}

	/**
	 * Test that a valid link still wins when a sibling has non-string members.
	 *
	 * `test_get_intent_endpoint_ignores_non_string_members()` covers the all-bad case; this one
	 * pins that skipping a bad entry does not abandon the rest of the list.
	 *
	 * @covers ::get_intent_endpoint
	 */
	public function test_get_intent_endpoint_returns_valid_sibling_of_non_string_members() {
		$filter = $this->mock_webfinger_links(
			array(
				array(
					'rel'      => array( 'https://w3id.org/fep/3b86/like' ),
					'template' => 'https://example.com/nope?uri={uri}',
				),
				array(
					'rel'      => 'https://w3id.org/fep/3b86/like',
					'template' => array( 'https://example.com/nope?uri={uri}' ),
				),
				array(
					'rel'      => 'https://w3id.org/fep/3b86/like',
					'template' => 'https://example.com/yes?uri={uri}',
				),
			)
		);

		$result = Webfinger::get_intent_endpoint( 'user@example.com', 'like' );

		\remove_filter( 'pre_http_request', $filter );

		$this->assertSame( 'https://example.com/yes?uri={uri}', $result );
	}

	/**
	 * Test that an unsafe OStatus template falls through to the last-resort URL.
	 *
	 * A template with a disallowed scheme is dropped, but a broken remote server should not break
	 * the flow either: the Mastodon-compatible fallback wins.
	 *
	 * @covers ::get_intent_endpoint
	 */
	public function test_get_intent_endpoint_unsafe_ostatus_falls_back() {
		$filter = $this->mock_webfinger_links(
			array(
				array(
					'rel'      => 'http://ostatus.org/schema/1.0/subscribe',
					'template' => 'javascript:alert(1)//{uri}',
				),
			)
		);

		$result = Webfinger::get_intent_endpoint( 'user@example.com', 'like', true );

		\remove_filter( 'pre_http_request', $filter );

		$this->assertSame( 'https://example.com/authorize_interaction?uri={uri}', $result );
	}

	/**
	 * Test that a safe template is still returned when a sibling link is unsafe.
	 *
	 * @covers ::get_intent_endpoint
	 */
	public function test_get_intent_endpoint_keeps_safe_sibling_template() {
		$filter = $this->mock_webfinger_links(
			array(
				array(
					'rel'      => 'http://ostatus.org/schema/1.0/subscribe',
					'template' => 'javascript:alert(1)//{uri}',
				),
				array(
					'rel'      => 'https://w3id.org/fep/3b86/object',
					'template' => 'https://example.com/intent/object?uri={uri}',
				),
			)
		);

		$result = Webfinger::get_intent_endpoint( 'user@example.com', 'like', true );

		\remove_filter( 'pre_http_request', $filter );

		$this->assertSame( 'https://example.com/intent/object?uri={uri}', $result );
	}

	/**
	 * Test that a lookup refusing the remote document hands on its status and nothing of the document.
	 *
	 * Every lookup that checks the document is listed here, so a new one has to decide what its
	 * error carries.
	 *
	 * @dataProvider the_refused_document_provider
	 * @covers ::resolve
	 * @covers ::uri_to_acct
	 * @covers ::get_intent_endpoint
	 * @covers ::get_remote_follow_endpoint
	 *
	 * @param callable $lookup The lookup to run.
	 * @param string   $body   The document the remote server answers with.
	 */
	public function test_refused_document_carries_only_the_status( $lookup, $body ) {
		$filter = static function () use ( $body ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => $body,
			);
		};
		\add_filter( 'pre_http_request', $filter );

		try {
			$result = $lookup();
		} finally {
			\remove_filter( 'pre_http_request', $filter );
		}

		$this->assertWPError( $result );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
	}

	/**
	 * Every lookup that checks the document, with one that is not what it asked for.
	 *
	 * @return array[]
	 */
	public function the_refused_document_provider() {
		$document   = \wp_json_encode( array( 'key' => 'value' ) );
		$no_ap_link = \wp_json_encode(
			array(
				'subject' => 'https://remote.example/users/a',
				'links'   => array(
					array(
						'rel'  => 'http://webfinger.net/rel/profile-page',
						'href' => 'https://remote.example/@a',
					),
				),
			)
		);

		return array(
			'resolve, no links'                => array( static fn() => Webfinger::resolve( 'a@remote.example' ), $document ),
			'resolve, no ActivityPub link'     => array( static fn() => Webfinger::resolve( 'b@remote.example' ), $no_ap_link ),
			'uri_to_acct, no acct'             => array( static fn() => Webfinger::uri_to_acct( 'c@remote.example' ), $document ),
			'intent endpoint, no links'        => array( static fn() => Webfinger::get_intent_endpoint( 'd@remote.example', 'like' ), $document ),
			'intent endpoint, no intent'       => array( static fn() => Webfinger::get_intent_endpoint( 'e@remote.example', 'like' ), $no_ap_link ),
			'remote follow endpoint, no links' => array( static fn() => Webfinger::get_remote_follow_endpoint( 'f@remote.example' ), $document ),
		);
	}

	/**
	 * A WebFinger lookup asks for a small document and keeps the response for a day.
	 *
	 * @covers ::get_data
	 */
	public function test_get_data_limits_the_response_size() {
		$limit   = null;
		$lookup  = null;
		$capture = static function ( $pre, $args, $url ) use ( &$limit, &$lookup ) {
			if ( \str_contains( $url, '/.well-known/webfinger' ) ) {
				$limit  = $args['limit_response_size'] ?? null;
				$lookup = $url;

				return array(
					'response' => array( 'code' => 200 ),
					'headers'  => array(),
					'body'     => '{}',
				);
			}

			return $pre;
		};
		\add_filter( 'pre_http_request', $capture, 10, 3 );

		Webfinger::get_data( 'acct:alice@remote.example' );

		\remove_filter( 'pre_http_request', $capture, 10 );

		$this->assertSame( Http::SMALL_RESPONSE_SIZE, $limit );

		$expires = (int) \get_option( '_transient_timeout_' . Http::generate_cache_key( $lookup ) );
		$this->assertEqualsWithDelta( \time() + DAY_IN_SECONDS, $expires, 5 );
	}
}
