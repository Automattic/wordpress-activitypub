<?php
/**
 * Test file for Verification Trait.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Rest;

use Activitypub\OAuth\Scope;
use Activitypub\Rest\Verification;
use Activitypub\Signature\Http_Message_Signature;
use Activitypub\Signature\Http_Signature_Draft;
use Activitypub\Tests\OAuth_Token_Stub;
use Activitypub\Tests\Remote_Request_Stub;

/**
 * Test class for Verification Trait.
 *
 * @group rest
 * @coversDefaultClass \Activitypub\Rest\Verification
 */
class Test_Trait_Verification extends \WP_UnitTestCase {
	use OAuth_Token_Stub;
	use Remote_Request_Stub;


	/**
	 * The stub instance that uses the Verification trait.
	 *
	 * @var object
	 */
	protected $instance;

	/**
	 * Test user ID.
	 *
	 * @var int
	 */
	protected $user_id;

	/**
	 * Set up the test.
	 */
	public function set_up() {
		parent::set_up();

		$this->instance = new class() {
			use Verification;

			/**
			 * Expose the protected social-graph gate.
			 *
			 * @param \WP_REST_Request $request The request object.
			 * @return bool
			 */
			public function show_social_graph_public( $request ) {
				return $this->show_social_graph( $request );
			}
		};
		$this->user_id  = self::factory()->user->create(
			array(
				'role' => 'author',
			)
		);
	}

	/**
	 * Tear down the test.
	 */
	public function tear_down() {
		$this->unstub_remote_requests();
		$this->reset__SERVER();
		\wp_set_current_user( 0 );
		\remove_all_filters( 'activitypub_defer_signature_verification' );
		\remove_all_filters( 'activitypub_oauth_check_permission' );
		\remove_all_filters( 'activitypub_user_can_act_as_blog' );
		\delete_option( 'activitypub_actor_mode' );

		// Reset OAuth token state.
		$this->set_oauth_current_token( null );

		parent::tear_down();
	}

	/**
	 * Test HEAD request always returns true.
	 *
	 * @covers ::verify_signature
	 */
	public function test_verify_signature_head_returns_true() {
		$request = new \WP_REST_Request( 'HEAD', '/activitypub/1.0/users/1' );

		$this->assertTrue( $this->instance->verify_signature( $request ) );
	}

	/**
	 * Test GET request without authorized fetch returns true.
	 *
	 * @covers ::verify_signature
	 */
	public function test_verify_signature_get_without_authorized_fetch() {
		\delete_option( 'activitypub_authorized_fetch' );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/users/1' );

		$this->assertTrue( $this->instance->verify_signature( $request ) );
	}

	/**
	 * Test GET request with authorized fetch enabled requires signature.
	 *
	 * @covers ::verify_signature
	 */
	public function test_verify_signature_get_with_authorized_fetch() {
		\update_option( 'activitypub_authorized_fetch', '1' );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/users/1' );

		// Without a valid signature, this should return WP_Error.
		$result = $this->instance->verify_signature( $request );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_signature_verification', $result->get_error_code() );
		$this->assertEquals( 401, $result->get_error_data()['status'] );

		\delete_option( 'activitypub_authorized_fetch' );
	}

	/**
	 * Test POST request requires signature.
	 *
	 * @covers ::verify_signature
	 */
	public function test_verify_signature_post_requires_signature() {
		$request = new \WP_REST_Request( 'POST', '/activitypub/1.0/users/1/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( array( 'actor' => 'https://remote.example/users/alice' ) ) );

		$result = $this->instance->verify_signature( $request );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_signature_verification', $result->get_error_code() );
		$this->assertEquals( 401, $result->get_error_data()['status'] );
	}

	/**
	 * Key discovery must retain the authority used to authorize the signed activity.
	 *
	 * @dataProvider redirected_signing_key_provider
	 * @covers ::verify_signature
	 *
	 * @param string $format Signature format.
	 * @param bool   $same_host Whether the resolved actor belongs to the requested host.
	 */
	public function test_verify_signature_with_redirected_signing_key( $format, $same_host ) {
		$this->stub_remote_requests();
		$key_id   = 'https://example.com/key-discovery#main-key';
		$actor_id = $same_host ? 'https://example.com/actor' : 'https://example.org/actor';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$keys = \json_decode( \file_get_contents( AP_TESTS_DIR . '/data/fixtures/http-signature-keys.json' ), true )['rsa']['2048'];
		$this->responses['https://example.com/key-discovery'] = $this->redirected(
			$actor_id,
			array(
				'id'        => $actor_id,
				'type'      => 'Person',
				'publicKey' => array(
					'id'           => $actor_id . '#main-key',
					'owner'        => $actor_id,
					'publicKeyPem' => $keys['public_key'],
				),
			)
		);

		$route                     = '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox';
		$url                       = \set_url_scheme( 'http://' . \wp_parse_url( \home_url(), PHP_URL_HOST ) . \wp_parse_url( \home_url( '/' . \rest_get_url_prefix() . $route ), PHP_URL_PATH ) );
		$signer                    = 'draft' === $format ? new Http_Signature_Draft() : new Http_Message_Signature();
		$args                      = $signer->sign(
			array(
				'method'      => 'POST',
				'body'        => \wp_json_encode(
					array(
						'id'     => 'https://example.com/activities/1',
						'type'   => 'Create',
						'actor'  => 'https://example.com/actor',
						'object' => array(
							'type'    => 'Note',
							'content' => 'Test',
						),
					)
				),
				'headers'     => array(
					'Host'         => \wp_parse_url( $url, PHP_URL_HOST ),
					'Date'         => \gmdate( 'D, d M Y H:i:s T' ),
					'Content-Type' => 'application/activity+json',
				),
				'key_id'      => $key_id,
				'private_key' => \openssl_pkey_get_private( $keys['private_key'] ),
			),
			$url
		);
		$_SERVER['REQUEST_URI']    = \wp_parse_url( $url, PHP_URL_PATH );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_HOST']      = \wp_parse_url( $url, PHP_URL_HOST );
		$request                   = new \WP_REST_Request( 'POST', $route );
		$request->set_headers( $args['headers'] );
		$request->set_body( $args['body'] );

		$result = $this->instance->verify_signature( $request );
		if ( $same_host ) {
			$this->assertTrue( $result );
		} else {
			$this->assertWPError( $result );
			$this->assertSame( 'activitypub_signature_verification', $result->get_error_code() );
			$this->assertSame( 401, $result->get_error_data()['status'] );
		}
	}

	/**
	 * Signature formats and actor origins.
	 *
	 * @return array Test cases.
	 */
	public function redirected_signing_key_provider() {
		return array(
			'draft foreign actor'   => array( 'draft', false ),
			'draft local alias'     => array( 'draft', true ),
			'rfc9421 foreign actor' => array( 'rfc9421', false ),
			'rfc9421 local alias'   => array( 'rfc9421', true ),
		);
	}

	/**
	 * A key signs only for its own actor, not for another actor on the same host.
	 *
	 * @dataProvider signing_key_owner_provider
	 * @covers ::verify_signature
	 *
	 * @param string $format Signature format.
	 * @param string $actor  The actor the activity claims, on the signer's host.
	 * @param bool   $passes Whether the signature has to be accepted.
	 */
	public function test_verify_signature_binds_the_key_to_its_actor( $format, $actor, $passes ) {
		$this->stub_remote_requests();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$fixtures                   = \json_decode( \file_get_contents( AP_TESTS_DIR . '/data/fixtures/http-signature-keys.json' ), true )['rsa'];
		$keys                       = $fixtures['2048'];
		$signer                     = 'https://example.com/users/mallory';
		$this->responses[ $signer ] = array(
			'id'        => $signer,
			'type'      => 'Person',
			'publicKey' => array(
				'id'           => $signer . '#main-key',
				'owner'        => $signer,
				'publicKeyPem' => $keys['public_key'],
			),
		);
		$this->responses['https://example.com/users/alice'] = array(
			'id'        => 'https://example.com/users/alice',
			'type'      => 'Person',
			'publicKey' => array(
				'id'           => 'https://example.com/users/alice#main-key',
				'owner'        => 'https://example.com/users/alice',
				'publicKeyPem' => $fixtures['4096']['public_key'],
			),
		);

		$route  = '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox';
		$url    = \set_url_scheme( 'http://' . \wp_parse_url( \home_url(), PHP_URL_HOST ) . \wp_parse_url( \home_url( '/' . \rest_get_url_prefix() . $route ), PHP_URL_PATH ) );
		$method = 'draft' === $format ? new Http_Signature_Draft() : new Http_Message_Signature();
		$args   = $method->sign(
			array(
				'method'      => 'POST',
				'body'        => \wp_json_encode(
					array(
						'id'     => 'https://example.com/activities/1',
						'type'   => 'Update',
						'actor'  => $actor,
						'object' => array( 'id' => $actor ),
					)
				),
				'headers'     => array(
					'Host'         => \wp_parse_url( $url, PHP_URL_HOST ),
					'Date'         => \gmdate( 'D, d M Y H:i:s T' ),
					'Content-Type' => 'application/activity+json',
				),
				'key_id'      => $signer . '#main-key',
				'private_key' => \openssl_pkey_get_private( $keys['private_key'] ),
			),
			$url
		);

		$_SERVER['REQUEST_URI']    = \wp_parse_url( $url, PHP_URL_PATH );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_HOST']      = \wp_parse_url( $url, PHP_URL_HOST );
		$request                   = new \WP_REST_Request( 'POST', $route );
		$request->set_headers( $args['headers'] );
		$request->set_body( $args['body'] );

		$result = $this->instance->verify_signature( $request );

		if ( $passes ) {
			$this->assertTrue( $result );
		} else {
			$this->assertWPError( $result );
			$this->assertSame( 'activitypub_key_actor_mismatch', $result->get_error_code() );
			$this->assertSame( 400, $result->get_error_data()['status'] );
			$this->assertSame( 'https://w3id.org/fep/c180#principal-actor-mismatch', $result->get_error_data()['type'] );
		}
	}

	/**
	 * Signer and claimed actor on the same host, in both signature formats.
	 *
	 * @return array Test cases.
	 */
	public function signing_key_owner_provider() {
		return array(
			'draft own actor'     => array( 'draft', 'https://example.com/users/mallory', true ),
			'draft other actor'   => array( 'draft', 'https://example.com/users/alice', false ),
			'rfc9421 own actor'   => array( 'rfc9421', 'https://example.com/users/mallory', true ),
			'rfc9421 other actor' => array( 'rfc9421', 'https://example.com/users/alice', false ),
		);
	}

	/**
	 * Test defer filter bypasses signature verification.
	 *
	 * @covers ::verify_signature
	 */
	public function test_verify_signature_defer_filter() {
		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$request = new \WP_REST_Request( 'POST', '/activitypub/1.0/users/1/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( array( 'actor' => 'https://remote.example/users/alice' ) ) );

		$this->assertTrue( $this->instance->verify_signature( $request ) );
	}

	/**
	 * Test a `Delete` body cannot waive Authorized Fetch on a read request.
	 *
	 * The Delete carve-out is meant for inbox deliveries whose signing key may already
	 * be gone. Its trigger is the caller-controlled `type` in the body, so on a read it
	 * would hand anonymous callers the gated collections and the seek oracle.
	 *
	 * @covers ::verify_signature
	 */
	public function test_verify_signature_delete_body_does_not_defer_read() {
		\update_option( 'activitypub_authorized_fetch', '1' );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/actors/1/followers' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( array( 'type' => 'Delete' ) ) );
		$request->set_param( 'item', 'https://remote.example/users/alice' );

		$result = $this->instance->verify_signature( $request );

		\delete_option( 'activitypub_authorized_fetch' );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_signature_verification', $result->get_error_code() );
		$this->assertEquals( 401, $result->get_error_data()['status'] );
	}

	/**
	 * Test a `Delete` body cannot put a seek request back on the HEAD bypass.
	 *
	 * @covers ::verify_signature
	 */
	public function test_verify_signature_delete_body_does_not_defer_head_seek() {
		\update_option( 'activitypub_authorized_fetch', '1' );

		$request = new \WP_REST_Request( 'HEAD', '/activitypub/1.0/actors/1/followers' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body( \wp_json_encode( array( 'type' => 'Delete' ) ) );
		$request->set_param( 'item', 'https://remote.example/users/alice' );

		$result = $this->instance->verify_signature( $request );

		\delete_option( 'activitypub_authorized_fetch' );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_signature_verification', $result->get_error_code() );
		$this->assertEquals( 401, $result->get_error_data()['status'] );
	}

	/**
	 * Test a HEAD seek is answered like the GET of the same URL.
	 *
	 * The HEAD bypass is for bare probes; a seek answers with a Location, so it takes the read path
	 * instead. Without Authorized Fetch that Location is public, so no signature is required.
	 *
	 * @covers ::verify_signature
	 */
	public function test_verify_signature_head_seek_follows_the_read_rules() {
		\delete_option( 'activitypub_authorized_fetch' );

		$request = new \WP_REST_Request( 'HEAD', '/activitypub/1.0/actors/1/followers' );
		$request->set_param( 'item', 'https://remote.example/users/alice' );

		$this->assertTrue( $this->instance->verify_signature( $request ), 'A HEAD seek must be answered like a GET when Authorized Fetch is off.' );

		\update_option( 'activitypub_authorized_fetch', '1' );

		$result = $this->instance->verify_signature( $request );

		\delete_option( 'activitypub_authorized_fetch' );

		$this->assertWPError( $result, 'A HEAD seek must be challenged under Authorized Fetch.' );
		$this->assertEquals( 401, $result->get_error_data()['status'] );
	}

	/**
	 * Test a `Delete` delivered to the inbox still skips signature verification.
	 *
	 * A remote actor's deletion arrives after its keys are gone, so Mastodon's actor
	 * deletion only federates as long as this path stays deferred.
	 *
	 * @covers ::verify_signature
	 */
	public function test_verify_signature_delete_delivery_to_inbox_defers() {
		$request = new \WP_REST_Request( 'POST', '/activitypub/1.0/actors/1/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body(
			\wp_json_encode(
				array(
					'type'  => 'Delete',
					'actor' => 'https://remote.example/users/alice',
				)
			)
		);

		$this->assertTrue( $this->instance->verify_signature( $request ) );
	}

	/**
	 * Test GET request uses read scope.
	 *
	 * @covers ::verify_authentication
	 */
	public function test_verify_authentication_get_uses_read_scope() {
		$captured_scope = null;
		\add_filter(
			'activitypub_oauth_check_permission',
			function ( $result, $request, $scope ) use ( &$captured_scope ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
				$captured_scope = $scope;
				return true;
			},
			10,
			3
		);

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/users/1/outbox' );

		$this->instance->verify_authentication( $request );

		$this->assertEquals( 'read', $captured_scope );
	}

	/**
	 * Test POST request uses write scope.
	 *
	 * @covers ::verify_authentication
	 */
	public function test_verify_authentication_post_uses_write_scope() {
		$captured_scope = null;
		\add_filter(
			'activitypub_oauth_check_permission',
			function ( $result, $request, $scope ) use ( &$captured_scope ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
				$captured_scope = $scope;
				return true;
			},
			10,
			3
		);

		$request = new \WP_REST_Request( 'POST', '/activitypub/1.0/users/1/outbox' );

		$this->instance->verify_authentication( $request );

		$this->assertEquals( 'write', $captured_scope );
	}

	/**
	 * Test OAuth success proceeds to owner verification.
	 *
	 * @covers ::verify_authentication
	 */
	public function test_verify_authentication_oauth_success_without_user_id() {
		\add_filter(
			'activitypub_oauth_check_permission',
			function () {
				return true;
			}
		);

		// Request without user_id param skips owner verification.
		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/outbox' );

		$result = $this->instance->verify_authentication( $request );

		$this->assertTrue( $result );
	}

	/**
	 * Test OAuth failure with Bearer token does not fall back to App Passwords.
	 *
	 * @covers ::verify_authentication
	 */
	public function test_verify_authentication_oauth_failure_no_fallback() {
		// Simulate OAuth returning error (scope check fails).
		$oauth_error = new \WP_Error(
			'activitypub_insufficient_scope',
			'Insufficient scope.',
			array( 'status' => 403 )
		);
		\add_filter(
			'activitypub_oauth_check_permission',
			function () use ( $oauth_error ) {
				return $oauth_error;
			}
		);

		// Log in a user (would pass Application Passwords if fallback occurred).
		\wp_set_current_user( $this->user_id );

		// Simulate an OAuth request by setting a current token via reflection.
		$this->set_oauth_current_token( $this->mock_oauth_token( array(), 0 ) );

		$request = new \WP_REST_Request( 'POST', '/activitypub/1.0/users/1/outbox' );

		$result = $this->instance->verify_authentication( $request );

		// Should return the OAuth error, NOT fall back to Application Passwords.
		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_insufficient_scope', $result->get_error_code() );
	}

	/**
	 * Test no OAuth token returns error (Application Passwords not accepted directly).
	 *
	 * @covers ::verify_authentication
	 */
	public function test_verify_authentication_requires_oauth() {
		// OAuth returns error — no token present.
		\add_filter(
			'activitypub_oauth_check_permission',
			function () {
				return new \WP_Error( 'activitypub_oauth_required', 'OAuth required.' );
			}
		);

		// User is logged in via Application Passwords, but that's not enough.
		\wp_set_current_user( $this->user_id );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/outbox' );

		$result = $this->instance->verify_authentication( $request );

		// Should NOT fall back — OAuth is required.
		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_oauth_required', $result->get_error_code() );
	}

	/**
	 * Test request without user_id param skips owner verification.
	 *
	 * @covers ::verify_authentication
	 */
	public function test_verify_authentication_skips_owner_without_user_id() {
		\add_filter(
			'activitypub_oauth_check_permission',
			function () {
				return true;
			}
		);

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/outbox' );
		// No user_id param set.

		$result = $this->instance->verify_authentication( $request );

		$this->assertTrue( $result );
	}

	/**
	 * Test WordPress authenticated user matches user_id.
	 *
	 * @covers ::verify_owner
	 */
	public function test_verify_owner_wp_user_matches() {
		\wp_set_current_user( $this->user_id );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/users/' . $this->user_id . '/outbox' );
		$request->set_param( 'user_id', $this->user_id );

		$result = $this->instance->verify_owner( $request );

		$this->assertTrue( $result );
	}

	/**
	 * Test mismatched user returns WP_Error with 403.
	 *
	 * @covers ::verify_owner
	 */
	public function test_verify_owner_mismatch() {
		$other_user = self::factory()->user->create(
			array(
				'role' => 'author',
			)
		);

		\wp_set_current_user( $other_user );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/users/' . $this->user_id . '/outbox' );
		$request->set_param( 'user_id', $this->user_id );

		$result = $this->instance->verify_owner( $request );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_forbidden', $result->get_error_code() );
		$this->assertEquals( 403, $result->get_error_data()['status'] );
	}

	/**
	 * Test invalid user_id returns WP_Error.
	 *
	 * @covers ::verify_owner
	 */
	public function test_verify_owner_invalid_user_id() {
		\wp_set_current_user( $this->user_id );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/users/99999/outbox' );
		$request->set_param( 'user_id', 99999 );

		$result = $this->instance->verify_owner( $request );

		$this->assertWPError( $result );
	}

	/**
	 * Test OAuth token user matches user_id.
	 *
	 * @covers ::verify_owner
	 */
	public function test_verify_owner_oauth_token_matches() {
		$this->set_oauth_current_token( $this->mock_oauth_token( Scope::ALL, $this->user_id ) );
		// OAuth Server sets current user during authentication.
		\wp_set_current_user( $this->user_id );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/users/' . $this->user_id . '/outbox' );
		$request->set_param( 'user_id', $this->user_id );

		$result = $this->instance->verify_owner( $request );

		$this->assertTrue( $result );
	}

	/**
	 * Test unauthenticated requests cannot satisfy ownership for the blog actor.
	 *
	 * Guards against the pre-existing 0 === 0 path where `get_current_user_id()`
	 * for an anonymous request would equal `BLOG_USER_ID`.
	 *
	 * @covers ::verify_owner
	 */
	public function test_verify_owner_anonymous_cannot_act_as_blog() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
		\wp_set_current_user( 0 );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/actors/0/followers' );
		$request->set_param( 'user_id', 0 );

		$result = $this->instance->verify_owner( $request );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_forbidden', $result->get_error_code() );
		$this->assertEquals( 403, $result->get_error_data()['status'] );
	}

	/**
	 * Test administrators can act as the blog actor.
	 *
	 * @covers ::verify_owner
	 */
	public function test_verify_owner_admin_can_act_as_blog() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		\wp_set_current_user( $admin_id );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/actors/0/outbox' );
		$request->set_param( 'user_id', 0 );

		$result = $this->instance->verify_owner( $request );

		$this->assertTrue( $result );
	}

	/**
	 * Test non-administrators cannot act as the blog actor by default.
	 *
	 * @covers ::verify_owner
	 */
	public function test_verify_owner_non_admin_cannot_act_as_blog() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
		\wp_set_current_user( $this->user_id );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/actors/0/outbox' );
		$request->set_param( 'user_id', 0 );

		$result = $this->instance->verify_owner( $request );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_forbidden', $result->get_error_code() );
		$this->assertEquals( 403, $result->get_error_data()['status'] );
	}

	/**
	 * Test the `activitypub_user_can_act_as_blog` filter can grant access.
	 *
	 * @covers ::verify_owner
	 */
	public function test_verify_owner_blog_actor_filter_grants_access() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
		\wp_set_current_user( $this->user_id );
		\add_filter( 'activitypub_user_can_act_as_blog', '__return_true' );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/actors/0/outbox' );
		$request->set_param( 'user_id', 0 );

		$result = $this->instance->verify_owner( $request );

		\remove_filter( 'activitypub_user_can_act_as_blog', '__return_true' );

		$this->assertTrue( $result );
	}

	/**
	 * Test the `activitypub_user_can_act_as_blog` filter can revoke admin access.
	 *
	 * @covers ::verify_owner
	 */
	public function test_verify_owner_blog_actor_filter_revokes_admin_access() {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		\wp_set_current_user( $admin_id );
		\add_filter( 'activitypub_user_can_act_as_blog', '__return_false' );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/actors/0/outbox' );
		$request->set_param( 'user_id', 0 );

		$result = $this->instance->verify_owner( $request );

		\remove_filter( 'activitypub_user_can_act_as_blog', '__return_false' );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_forbidden', $result->get_error_code() );
	}

	/**
	 * Data provider for verify_key_id tests.
	 *
	 * @return array[] Test cases: [ verified key owner, actor, expected_pass ].
	 */
	public function data_verify_key_id() {
		return array(
			'own key'                 => array(
				'https://remote.example/users/alice',
				'https://remote.example/users/alice',
				true,
			),
			// A user on the same server who holds their own key must not sign for another user.
			'key of another actor'    => array(
				'https://remote.example/users/mallory',
				'https://remote.example/users/alice',
				false,
			),
			'key on another host'     => array(
				'https://evil.example/users/alice',
				'https://remote.example/users/alice',
				false,
			),
			'no actor in body'        => array(
				'https://remote.example/users/alice',
				null,
				true,
			),
			// No owner cannot be bound to the actor, so it must fail closed.
			'no key owner'            => array(
				null,
				'https://remote.example/users/alice',
				false,
			),
			'empty key owner'         => array(
				'',
				'https://remote.example/users/alice',
				false,
			),
			'acct actor cannot bind'  => array(
				'https://remote.example/users/alice',
				'acct:alice@remote.example',
				false,
			),
			// A hostless owner must not bind by matching a hostless actor, as the FeatureRequest fill could produce.
			'acct owner and actor'    => array(
				'acct:mallory@attacker.example',
				'acct:mallory@attacker.example',
				false,
			),
			'actor as object with id' => array(
				'https://remote.example/users/alice',
				array( 'id' => 'https://remote.example/users/alice' ),
				true,
			),
			'actor object mismatch'   => array(
				'https://remote.example/users/mallory',
				array( 'id' => 'https://remote.example/users/alice' ),
				false,
			),
			// An actor is bound by its id, whatever type it claims: the url is not the actor.
			'media actor by its id'   => array(
				'https://remote.example/users/alice',
				array(
					'id'   => 'https://remote.example/users/alice',
					'type' => 'Image',
					'url'  => 'https://cdn.example/users/bob',
				),
				true,
			),
			'media actor by its url'  => array(
				'https://cdn.example/users/bob',
				array(
					'id'   => 'https://remote.example/users/alice',
					'type' => 'Image',
					'url'  => 'https://cdn.example/users/bob',
				),
				false,
			),
		);
	}

	/**
	 * Test that verify_key_id requires the verified key's owner to be the actor.
	 *
	 * @dataProvider data_verify_key_id
	 * @covers ::verify_key_id
	 *
	 * @param string|null       $owner       The id of the actor that owns the verified key.
	 * @param string|array|null $actor       The actor value in the JSON body.
	 * @param bool              $should_pass Whether the check should pass.
	 */
	public function test_verify_key_id( $owner, $actor, $should_pass ) {
		$request = new \WP_REST_Request( 'POST', '/activitypub/1.0/inbox' );

		$body = array(
			'type' => 'Like',
			'id'   => 'https://remote.example/activity/1',
		);
		if ( null !== $actor ) {
			$body['actor'] = $actor;
		}
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( \wp_json_encode( $body ) );

		/*
		 * verify_key_id is private, so call it via reflection.
		 * This avoids coupling the test to the full verify_signature flow.
		 */
		$method = new \ReflectionMethod( $this->instance, 'verify_key_id' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$result = $method->invoke( $this->instance, $request, $owner );

		if ( $should_pass ) {
			$this->assertTrue( $result );
		} else {
			$this->assertWPError( $result );
			$this->assertEquals( 'activitypub_key_actor_mismatch', $result->get_error_code() );
			$this->assertEquals( 400, $result->get_error_data()['status'] );
		}
	}



	/**
	 * Data provider for verify_activity_id tests.
	 *
	 * @return array[] Test cases: [ activity_id, actor, expected_pass ].
	 */
	public function data_verify_activity_id() {
		return array(
			'matching hosts'             => array(
				'https://remote.example/activity/1',
				'https://remote.example/users/alice',
				true,
			),
			// The collision this guards: a valid signer filing an activity under another host's id.
			'id on a foreign host'       => array(
				'https://victim.example/activity/1',
				'https://attacker.example/users/mallory',
				false,
			),
			'case-insensitive hosts'     => array(
				'https://Remote.Example/activity/1',
				'https://remote.example/users/alice',
				true,
			),
			// An id with no parsable host cannot be tied to the actor, so it must fail closed.
			'hostless id'                => array(
				'urn:uuid:8f5d1c2e',
				'https://remote.example/users/alice',
				false,
			),
			// Nothing to bind: argument validation rejects an id-less inbox delivery later.
			'no id in body'              => array(
				null,
				'https://remote.example/users/alice',
				true,
			),
			// An authorized-fetch GET carries neither field.
			'no actor in body'           => array(
				'https://remote.example/activity/1',
				null,
				true,
			),
			'id as object with nested'   => array(
				array( 'id' => 'https://remote.example/activity/1' ),
				'https://remote.example/users/alice',
				true,
			),
			// The host of the actor's id counts, not the host of a url it names.
			'media actor url on id host' => array(
				'https://victim.example/activity/1',
				array(
					'id'   => 'https://attacker.example/users/mallory',
					'type' => 'Image',
					'url'  => 'https://victim.example/users/mallory',
				),
				false,
			),
		);
	}

	/**
	 * Test that verify_activity_id ties the activity id to the actor's host.
	 *
	 * @dataProvider data_verify_activity_id
	 * @covers ::verify_activity_id
	 *
	 * @param string|array|null $activity_id The id value in the JSON body.
	 * @param string|null       $actor       The actor value in the JSON body.
	 * @param bool              $should_pass Whether the check should pass.
	 */
	public function test_verify_activity_id( $activity_id, $actor, $should_pass ) {
		$request = new \WP_REST_Request( 'POST', '/activitypub/1.0/inbox' );

		$body = array( 'type' => 'Create' );
		if ( null !== $activity_id ) {
			$body['id'] = $activity_id;
		}
		if ( null !== $actor ) {
			$body['actor'] = $actor;
		}
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( \wp_json_encode( $body ) );

		/*
		 * verify_activity_id is private, so call it via reflection.
		 * This avoids coupling the test to the full verify_signature flow.
		 */
		$method = new \ReflectionMethod( $this->instance, 'verify_activity_id' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$result = $method->invoke( $this->instance, $request );

		if ( $should_pass ) {
			$this->assertTrue( $result );
		} else {
			$this->assertWPError( $result );
			$this->assertEquals( 'activitypub_activity_id_mismatch', $result->get_error_code() );
			$this->assertEquals( 403, $result->get_error_data()['status'] );
		}
	}

	/**
	 * Data provider for deliveries without a readable actor.
	 *
	 * @return array[] Test cases: [ actor, or the string 'missing' to leave it out ].
	 */
	public function data_delivery_without_actor() {
		return array(
			'object without id' => array( array( 'type' => 'Person' ) ),
			'object with a url' => array(
				array(
					'type' => 'Person',
					'url'  => 'https://remote.example/users/alice',
				),
			),
			'empty list'        => array( array() ),
			'list without ids'  => array( array( array( 'type' => 'Person' ) ) ),
			'empty string'      => array( '' ),
			'null'              => array( null ),
			'missing'           => array( 'missing' ),
		);
	}

	/**
	 * A delivery without a readable actor is rejected before anything else.
	 *
	 * The key binding would have nothing to bind, and the activity would take its actor from
	 * its object. Runs ahead of the deferral, so a deferred delivery is rejected too.
	 *
	 * @dataProvider data_delivery_without_actor
	 * @covers ::verify_signature
	 *
	 * @param mixed $actor The actor value, or 'missing'.
	 */
	public function test_verify_signature_rejects_delivery_without_actor( $actor ) {
		$body = array(
			'type' => 'Create',
			'id'   => 'https://remote.example/activity/1',
		);
		if ( 'missing' !== $actor ) {
			$body['actor'] = $actor;
		}

		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( \wp_json_encode( $body ) );

		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		$result = $this->instance->verify_signature( $request );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_actor_without_id', $result->get_error_code() );
		$this->assertEquals( 400, $result->get_error_data()['status'] );
	}

	/**
	 * A read has no body and no actor, and still passes.
	 *
	 * @covers ::verify_signature
	 */
	public function test_verify_signature_lets_reads_without_actor_pass() {
		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/1' );

		$this->assertTrue( $this->instance->verify_signature( $request ) );
	}

	/**
	 * A deferred request must still be turned away when its id names another host.
	 *
	 * Deferring skips the signature, not the body checks. `Delete` is the type we defer, and it
	 * reaches a tombstone lookup that fetches the named object, so the cheap check has to come
	 * first or a made-up activity buys an outbound request.
	 *
	 * @covers ::verify_signature
	 */
	public function test_verify_signature_checks_activity_id_before_deferring() {
		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body(
			\wp_json_encode(
				array(
					'id'     => 'https://victim.example/activities/known-id',
					'type'   => 'Delete',
					'actor'  => 'https://attacker.example/users/mallory',
					'object' => 'https://victim.example/objects/note',
				)
			)
		);

		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		$result = $this->instance->verify_signature( $request );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_activity_id_mismatch', $result->get_error_code() );
	}

	/**
	 * Deferring must still work for a body whose id and actor agree.
	 *
	 * @covers ::verify_signature
	 */
	public function test_verify_signature_still_defers_for_a_consistent_body() {
		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'Content-Type', 'application/activity+json' );
		$request->set_body(
			\wp_json_encode(
				array(
					'id'     => 'https://remote.example/activities/1#delete',
					'type'   => 'Delete',
					'actor'  => 'https://remote.example/users/alice',
					'object' => 'https://remote.example/objects/note',
				)
			)
		);

		\add_filter( 'activitypub_defer_signature_verification', '__return_true' );
		$result = $this->instance->verify_signature( $request );
		\remove_filter( 'activitypub_defer_signature_verification', '__return_true' );

		$this->assertTrue( $result );
	}

	/**
	 * Test that `$force_signature = true` makes a GET require a signature even
	 * when Authorized Fetch is disabled.
	 *
	 * @covers ::verify_signature
	 */
	public function test_verify_signature_force_requires_signature_on_get() {
		\delete_option( 'activitypub_authorized_fetch' );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/actors/1/followers/sync' );

		$result = $this->instance->verify_signature( $request, true );

		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_signature_verification', $result->get_error_code() );
		$this->assertEquals( 401, $result->get_error_data()['status'] );
	}

	/**
	 * Test that ownership is decided by identity alone, independent of OAuth scope.
	 *
	 * Scope is an authorization question and is checked separately by the callers that
	 * expose owner-only data. Folding it in here would make an ownership predicate answer
	 * "not the owner" when the truthful answer is "the owner, but not permitted".
	 *
	 * @covers ::verify_owner
	 */
	public function test_verify_owner_is_not_scope_sensitive() {
		$this->set_oauth_current_token( $this->mock_oauth_token( array( Scope::PUSH ), $this->user_id ) );
		\wp_set_current_user( $this->user_id );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/users/' . $this->user_id . '/outbox' );
		$request->set_param( 'user_id', $this->user_id );

		$this->assertTrue( $this->instance->verify_owner( $request ), 'verify_owner() answers identity only.' );
	}

	/**
	 * Test that a hidden social graph stays hidden from a token without the read scope.
	 *
	 * A client consented to `profile` is bound to the right WordPress user, so ownership
	 * alone would hand it a following collection the owner chose to hide.
	 *
	 * @covers ::show_social_graph
	 */
	public function test_show_social_graph_requires_read_scope() {
		\update_user_option( $this->user_id, 'activitypub_hide_social_graph', '1' );
		$this->set_oauth_current_token( $this->mock_oauth_token( array( Scope::PUSH ), $this->user_id ) );
		\wp_set_current_user( $this->user_id );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/users/' . $this->user_id . '/following' );
		$request->set_param( 'user_id', $this->user_id );

		$this->assertFalse( $this->instance->show_social_graph_public( $request ), 'A token without the read scope must not reveal a hidden social graph.' );
	}

	/**
	 * Test that a read-scoped token still sees the owner's hidden social graph.
	 *
	 * @covers ::show_social_graph
	 */
	public function test_show_social_graph_allows_read_scope() {
		\update_user_option( $this->user_id, 'activitypub_hide_social_graph', '1' );
		$this->set_oauth_current_token( $this->mock_oauth_token( array( Scope::READ ), $this->user_id ) );
		\wp_set_current_user( $this->user_id );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/users/' . $this->user_id . '/following' );
		$request->set_param( 'user_id', $this->user_id );

		$this->assertTrue( $this->instance->show_social_graph_public( $request ), 'A read-scoped token is the positive control.' );
	}

	/**
	 * Test that a cookie session is not scope-limited.
	 *
	 * @covers ::show_social_graph
	 */
	public function test_show_social_graph_cookie_session_is_not_scope_limited() {
		\update_user_option( $this->user_id, 'activitypub_hide_social_graph', '1' );
		$this->set_oauth_current_token( null );
		\wp_set_current_user( $this->user_id );

		$request = new \WP_REST_Request( 'GET', '/activitypub/1.0/users/' . $this->user_id . '/following' );
		$request->set_param( 'user_id', $this->user_id );

		$this->assertTrue( $this->instance->show_social_graph_public( $request ), 'A wp-admin session carries no token and is bounded by capabilities, not scope.' );
	}
}
