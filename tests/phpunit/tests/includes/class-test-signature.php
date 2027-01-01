<?php
/**
 * Test file for Activitypub Signature.
 *
 * @package Activitypub
 */

// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

namespace Activitypub\Tests;

use Activitypub\Collection\Actors;
use Activitypub\Collection\Remote_Actors;
use Activitypub\Http;
use Activitypub\Signature;

/**
 * Test class for Signature.
 *
 * @coversDefaultClass \Activitypub\Signature
 */
class Test_Signature extends \WP_UnitTestCase {
	/**
	 * Store test keys for HTTP signatures.
	 *
	 * @var array
	 */
	private static $test_keys = array();

	/**
	 * Set up before class.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		self::$test_keys = \json_decode( \file_get_contents( AP_TESTS_DIR . '/data/fixtures/http-signature-keys.json' ), true );
	}

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();

		// The fixtures sign their requests for example.org, so it is one of this site's hosts here.
		\add_filter(
			'activitypub_signature_original_hosts',
			function ( $hosts ) {
				$hosts[] = 'example.org';

				return $hosts;
			}
		);
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		$this->reset__SERVER();

		parent::tear_down();
	}

	/**
	 * Data provider for EC curve tests.
	 *
	 * @return array[][] Test data.
	 */
	public function provide_ec_curves() {
		return array(
			'prime256v1' => array( 'prime256v1', \OPENSSL_ALGO_SHA256 ), // aka secp256r1.
			'secp384r1'  => array( 'secp384r1', \OPENSSL_ALGO_SHA384 ),
			'secp521r1'  => array( 'secp521r1', \OPENSSL_ALGO_SHA512 ),
		);
	}

	/**
	 * Test valid hs2019 signatures for EC curves.
	 *
	 * @dataProvider provide_ec_curves
	 * @param string $curve The EC curve name.
	 * @param int    $algo  The OpenSSL algorithm constant.
	 */
	public function test_valid_hs2019_signatures_for_ec_curves( $curve, $algo ) {
		$public_key  = self::$test_keys['ec'][ $curve ]['public_key'];
		$private_key = \openssl_pkey_get_private( self::$test_keys['ec'][ $curve ]['private_key'] );

		$date           = \gmdate( 'D, d M Y H:i:s T' );
		$string_to_sign = "(request-target): post /wp-json/activitypub/1.0/inbox\nhost: example.org\ndate: {$date}";

		$signature = '';
		\openssl_sign( $string_to_sign, $signature, $private_key, $algo );

		$request = array(
			'REQUEST_METHOD' => 'POST',
			'REQUEST_URI'    => '/wp-json/activitypub/1.0/inbox',
			'HTTP_HOST'      => 'example.org',
			'HTTP_DATE'      => $date,
			'HTTP_SIGNATURE' => \sprintf(
				'keyId="https://example.com/users/test#main-key",algorithm="hs2019",headers="(request-target) host date",signature="%s"',
				\base64_encode( $signature )
			),
		);

		// Mock the remote key retrieval for this curve.
		$mock_remote_key_retrieval = function () use ( $public_key ) {
			return array(
				'id'        => 'https://example.com/users/test',
				'name'      => 'Test User',
				'url'       => 'https://example.com/users/test',
				'publicKey' => array(
					'id'           => 'https://example.com/users/test#main-key',
					'owner'        => 'https://example.com/users/test',
					'publicKeyPem' => $public_key,
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );

		$this->assertNotWPError( Signature::verify_http_signature( $request ), "Valid hs2019 signature for curve {$curve} should verify" );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
	}

	/**
	 * Test invalid hs2019 signatures for EC curves.
	 */
	public function test_invalid_hs2019_signatures_for_ec_curves() {
		$public_key  = self::$test_keys['ec']['prime256v1']['public_key'];
		$private_key = \openssl_pkey_get_private( self::$test_keys['ec']['prime256v1']['private_key'] );

		$date           = \gmdate( 'D, d M Y H:i:s T' );
		$string_to_sign = "(request-target): post /wp-json/activitypub/1.0/inbox\nhost: example.org\ndate: {$date}";

		$signature = '';
		\openssl_sign( $string_to_sign, $signature, $private_key, \OPENSSL_ALGO_SHA256 );

		// Create request with invalid signature (reversed).
		$request = array(
			'REQUEST_METHOD' => 'POST',
			'REQUEST_URI'    => '/wp-json/activitypub/1.0/inbox',
			'HTTP_HOST'      => 'example.org',
			'HTTP_DATE'      => $date,
			'HTTP_SIGNATURE' => \sprintf(
				'keyId="https://example.com/users/test#main-key",algorithm="hs2019",headers="(request-target) host date",signature="%s"',
				\base64_encode( \strrev( $signature ) )
			),
		);

		$mock_remote_key_retrieval = function () use ( $public_key ) {
			return array(
				'id'        => 'https://example.com/users/test',
				'name'      => 'Test User',
				'url'       => 'https://example.com/users/test',
				'publicKey' => array(
					'id'           => 'https://example.com/users/test#main-key',
					'owner'        => 'https://example.com/users/test',
					'publicKeyPem' => $public_key,
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
		$this->assertWPError( Signature::verify_http_signature( $request ), 'Invalid hs2019 signature for curve prime256v1 should fail' );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
	}

	/**
	 * Data provider for RSA key sizes.
	 *
	 * @return array[][] Test data.
	 */
	public function provide_rsa_sizes() {
		return array(
			'RSA 2048' => array( 2048, \OPENSSL_ALGO_SHA256 ),
			'RSA 3072' => array( 3072, \OPENSSL_ALGO_SHA384 ),
			'RSA 4096' => array( 4096, \OPENSSL_ALGO_SHA512 ),
		);
	}

	/**
	 * Test valid hs2019 signatures for RSA keys.
	 *
	 * @dataProvider provide_rsa_sizes
	 * @param int $bits The RSA key size in bits.
	 * @param int $algo The OpenSSL algorithm constant.
	 */
	public function test_valid_hs2019_signatures_for_rsa_sizes( $bits, $algo ) {
		$public_key  = self::$test_keys['rsa'][ $bits ]['public_key'];
		$private_key = \openssl_pkey_get_private( self::$test_keys['rsa'][ $bits ]['private_key'] );

		$date           = \gmdate( 'D, d M Y H:i:s T' );
		$string_to_sign = "(request-target): post /wp-json/activitypub/1.0/inbox\nhost: example.org\ndate: {$date}";

		$signature = '';
		\openssl_sign( $string_to_sign, $signature, $private_key, $algo );

		$request = array(
			'REQUEST_METHOD' => 'POST',
			'REQUEST_URI'    => '/wp-json/activitypub/1.0/inbox',
			'HTTP_HOST'      => 'example.org',
			'HTTP_DATE'      => $date,
			'HTTP_SIGNATURE' => \sprintf(
				'keyId="https://example.com/users/test#main-key",algorithm="hs2019",headers="(request-target) host date",signature="%s"',
				\base64_encode( $signature )
			),
		);

		$mock_remote_key_retrieval = function () use ( $public_key ) {
			return array(
				'id'        => 'https://example.com/users/test',
				'name'      => 'Test User',
				'url'       => 'https://example.com/users/test',
				'publicKey' => array(
					'id'           => 'https://example.com/users/test#main-key',
					'owner'        => 'https://example.com/users/test',
					'publicKeyPem' => $public_key,
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
		$this->assertNotWPError( Signature::verify_http_signature( $request ), "Valid hs2019 signature for RSA {$bits} bits should verify" );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
	}

	/**
	 * Test invalid hs2019 signatures for RSA keys.
	 */
	public function test_invalid_hs2019_signatures_for_rsa_sizes() {
		$public_key  = self::$test_keys['rsa'][2048]['public_key'];
		$private_key = \openssl_pkey_get_private( self::$test_keys['rsa'][2048]['private_key'] );

		$date           = \gmdate( 'D, d M Y H:i:s T' );
		$string_to_sign = "(request-target): post /wp-json/activitypub/1.0/inbox\nhost: example.org\ndate: {$date}";

		$signature = '';
		\openssl_sign( $string_to_sign, $signature, $private_key, \OPENSSL_ALGO_SHA256 );

		// Create request with invalid signature (reversed).
		$request = array(
			'REQUEST_METHOD' => 'POST',
			'REQUEST_URI'    => '/wp-json/activitypub/1.0/inbox',
			'HTTP_HOST'      => 'example.org',
			'HTTP_DATE'      => $date,
			'HTTP_SIGNATURE' => \sprintf(
				'keyId="https://example.com/users/test#main-key",algorithm="hs2019",headers="(request-target) host date",signature="%s"',
				\base64_encode( \strrev( $signature ) )
			),
		);

		$mock_remote_key_retrieval = function () use ( $public_key ) {
			return array(
				'id'        => 'https://example.com/users/test',
				'name'      => 'Test User',
				'url'       => 'https://example.com/users/test',
				'publicKey' => array(
					'id'           => 'https://example.com/users/test#main-key',
					'owner'        => 'https://example.com/users/test',
					'publicKeyPem' => $public_key,
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
		$this->assertWPError( Signature::verify_http_signature( $request ), 'Invalid hs2019 signature for RSA 2048 bits should fail' );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
	}

	/**
	 * Test unsupported EC curve for hs2019.
	 */
	public function test_unsupported_ec_curve_for_hs2019() {
		$public_key  = self::$test_keys['ec']['secp256k1']['public_key'];
		$private_key = \openssl_pkey_get_private( self::$test_keys['ec']['secp256k1']['private_key'] );
		$algo        = self::$test_keys['ec']['secp256k1']['algo'];

		$date           = \gmdate( 'D, d M Y H:i:s T' );
		$string_to_sign = "(request-target): post /wp-json/activitypub/1.0/inbox\nhost: example.org\ndate: {$date}";

		$signature = '';
		\openssl_sign( $string_to_sign, $signature, $private_key, $algo );

		$request = array(
			'REQUEST_METHOD' => 'POST',
			'REQUEST_URI'    => '/wp-json/activitypub/1.0/inbox',
			'HTTP_HOST'      => 'example.org',
			'HTTP_DATE'      => $date,
			'HTTP_SIGNATURE' => \sprintf(
				'keyId="https://example.com/users/test#main-key",algorithm="hs2019",headers="(request-target) host date",signature="%s"',
				\base64_encode( $signature )
			),
		);

		$mock_remote_key_retrieval = function () use ( $public_key ) {
			return array(
				'id'        => 'https://example.com/users/test',
				'name'      => 'Test User',
				'url'       => 'https://example.com/users/test',
				'publicKey' => array(
					'id'           => 'https://example.com/users/test#main-key',
					'owner'        => 'https://example.com/users/test',
					'publicKeyPem' => $public_key,
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );

		$this->assertWPError( Signature::verify_http_signature( $request ), 'Unsupported EC curve secp256k1 should fail' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
	}

	/**
	 * Test HTTP signature verification with digest.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_with_digest() {
		// Ensure Draft Cavage signature is used for this test.
		\update_option( 'activitypub_rfc9421_signature', '0' );

		// Create a user and get their keypair.
		$keys = Actors::get_keypair( 1 );

		$mock_remote_key_retrieval = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'name'      => 'Admin',
				'url'       => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );

		$args = \apply_filters(
			'http_request_args',
			array(
				'method'      => 'POST',
				'body'        => '{"type":"Create","actor":"https://example.org/author/admin","object":{"type":"Note","content":"Test content."}}',
				'key_id'      => 'https://example.org/author/admin#main-key',
				'private_key' => Actors::get_private_key( 1 ),
				'user_id'     => 1,
				'headers'     => array(
					'Content-Type' => 'application/activity+json',
					'Date'         => \gmdate( 'D, d M Y H:i:s T' ),
					'Host'         => 'example.org',
				),
			),
			'https://example.org/wp-json/activitypub/1.0/inbox'
		);

		$request = new \WP_REST_Request( 'POST', ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_body( $args['body'] );
		$request->set_headers( $args['headers'] );

		$this->assertNotWPError( Signature::verify_http_signature( $request ) );

		// Create a request with a modified body but the original digest.
		$request->set_body( '{"type":"Create","actor":"https://example.org/author/admin","object":{"type":"Note","content":"Modified content."}}' );

		// The verification should fail with a WP_Error.
		$result = Signature::verify_http_signature( $request );
		$this->assertWPError( $result );
		$this->assertEquals( 'digest_mismatch', $result->get_error_code() );

		// Request array without body.
		$request = array(
			'REQUEST_METHOD' => 'POST',
			'REQUEST_URI'    => '/wp-json/activitypub/1.0/inbox',
			'HTTP_HOST'      => 'example.org',
			'HTTP_DATE'      => $args['headers']['Date'],
			'HTTP_DIGEST'    => $args['headers']['Digest'],
			'HTTP_SIGNATURE' => $args['headers']['Signature'],
		);

		$this->assertNotWPError( Signature::verify_http_signature( $request ) );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
		\delete_option( 'activitypub_rfc9421_signature' );
	}

	/**
	 * Signatures whose Date is outside the clock-skew tolerance must be rejected.
	 *
	 * Asymmetric: up to 5 minutes into the future, up to 1 hour into the past.
	 * Values comfortably outside the window must fail, values comfortably
	 * inside it must verify.
	 *
	 * @covers ::verify_http_signature
	 * @covers \Activitypub\Signature\Http_Signature_Draft::get_signed_data
	 */
	public function test_verify_http_signature_rejects_out_of_window_date() {
		$keys = Actors::get_keypair( 1 );

		// Force Cavage signing regardless of any leaked option from an earlier test.
		$force_cavage = '__return_zero';
		\add_filter( 'pre_option_activitypub_rfc9421_signature', $force_cavage );

		$mock_remote_key_retrieval = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'name'      => 'Admin',
				'url'       => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );

		$sign = static function ( $date ) {
			$args = \apply_filters(
				'http_request_args',
				array(
					'method'      => 'POST',
					'body'        => '{"type":"Create","actor":"https://example.org/author/admin","object":{"type":"Note","content":"x"}}',
					'key_id'      => 'https://example.org/author/admin#main-key',
					'private_key' => Actors::get_private_key( 1 ),
					'user_id'     => 1,
					'headers'     => array(
						'Content-Type' => 'application/activity+json',
						'Date'         => $date,
						'Host'         => 'example.org',
					),
				),
				'https://example.org/wp-json/activitypub/1.0/inbox'
			);

			$request = new \WP_REST_Request( 'POST', ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
			$request->set_body( $args['body'] );
			$request->set_headers( $args['headers'] );

			return Signature::verify_http_signature( $request );
		};

		$far_past   = \gmdate( 'D, d M Y H:i:s T', \time() - ( 2 * HOUR_IN_SECONDS ) );
		$far_future = \gmdate( 'D, d M Y H:i:s T', \time() + ( 10 * MINUTE_IN_SECONDS ) );
		$within     = \gmdate( 'D, d M Y H:i:s T', \time() - ( 30 * MINUTE_IN_SECONDS ) );

		$this->assertWPError( $sign( $far_past ), 'Signatures more than an hour old must be rejected.' );
		$this->assertWPError( $sign( $far_future ), 'Signatures more than five minutes in the future must be rejected.' );
		$this->assertNotWPError( $sign( $within ), 'Signatures within the skew window must verify.' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
		\remove_filter( 'pre_option_activitypub_rfc9421_signature', $force_cavage );
	}

	/**
	 * A malformed Date header must reject the request gracefully rather than
	 * fatal on `setTimeZone()` of a `false` date object.
	 *
	 * @covers ::verify_http_signature
	 * @covers \Activitypub\Signature\Http_Signature_Draft::get_signed_data
	 */
	public function test_verify_http_signature_rejects_malformed_date() {
		$keys = Actors::get_keypair( 1 );

		$force_cavage = '__return_zero';
		\add_filter( 'pre_option_activitypub_rfc9421_signature', $force_cavage );

		$mock_remote_key_retrieval = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'name'      => 'Admin',
				'url'       => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );

		/*
		 * Sign with an unparseable Date string. The signing helper drops the
		 * literal value into the signed string without validating it, so the
		 * signature itself stays valid; the verifier then has to handle
		 * date_create() returning false on the same value.
		 */
		$args = \apply_filters(
			'http_request_args',
			array(
				'method'      => 'POST',
				'body'        => '{"type":"Create","actor":"https://example.org/author/admin","object":{"type":"Note","content":"x"}}',
				'key_id'      => 'https://example.org/author/admin#main-key',
				'private_key' => Actors::get_private_key( 1 ),
				'user_id'     => 1,
				'headers'     => array(
					'Content-Type' => 'application/activity+json',
					'Date'         => 'not a real date',
					'Host'         => 'example.org',
				),
			),
			'https://example.org/wp-json/activitypub/1.0/inbox'
		);

		$request = new \WP_REST_Request( 'POST', ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_body( $args['body'] );
		$request->set_headers( $args['headers'] );

		$result = Signature::verify_http_signature( $request );
		$this->assertWPError( $result, 'Malformed Date header must produce a WP_Error, not a fatal.' );
		$this->assertSame( 'invalid_signed_data', $result->get_error_code() );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
		\remove_filter( 'pre_option_activitypub_rfc9421_signature', $force_cavage );
	}

	/**
	 * A signed GET request whose URL contains a query string must verify.
	 *
	 * Draft Cavage peers (e.g. Mastodon) sign the full request-target
	 * including the query string. The REST branch of the verifier has to
	 * reconstruct the same value, otherwise endpoints that require query
	 * parameters — like FEP-8fcf's `/followers/sync?authority=…` — always
	 * fail with a 401.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_get_with_query_string() {
		$keys = Actors::get_keypair( 1 );

		$mock_remote_key_retrieval = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'name'      => 'Admin',
				'url'       => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );

		/*
		 * Sign the way Mastodon does: the request-target includes the query
		 * string. Forcing Cavage mode is not needed here, the verifier picks
		 * the draft verifier based on the plain `Signature` header.
		 */
		$date           = \gmdate( 'D, d M Y H:i:s T' );
		$target         = '/wp-json/activitypub/1.0/actors/0/followers/sync?authority=https://mastodon.example';
		$string_to_sign = "(request-target): get {$target}\nhost: example.org\ndate: {$date}";

		$signature = '';
		\openssl_sign( $string_to_sign, $signature, Actors::get_private_key( 1 ), \OPENSSL_ALGO_SHA256 );

		$_SERVER['REQUEST_URI'] = $target;

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/0/followers/sync' );
		$request->set_query_params( array( 'authority' => 'https://mastodon.example' ) );
		$request->set_headers(
			array(
				'Host'      => 'example.org',
				'Date'      => $date,
				'Signature' => \sprintf(
					'keyId="https://example.org/author/admin#main-key",algorithm="rsa-sha256",headers="(request-target) host date",signature="%s"',
					\base64_encode( $signature )
				),
			)
		);

		$this->assertNotWPError( Signature::verify_http_signature( $request ), 'Signed GET requests with a query string must verify.' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
	}

	/**
	 * A signature created by the plugin's own signer for a query-string URL
	 * must round-trip through the verifier.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_round_trip_with_query_string() {
		$keys = Actors::get_keypair( 1 );

		$force_cavage = '__return_zero';
		\add_filter( 'pre_option_activitypub_rfc9421_signature', $force_cavage );

		$mock_remote_key_retrieval = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'name'      => 'Admin',
				'url'       => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );

		$args = \apply_filters(
			'http_request_args',
			array(
				'method'      => 'GET',
				'key_id'      => 'https://example.org/author/admin#main-key',
				'private_key' => Actors::get_private_key( 1 ),
				'user_id'     => 1,
				'headers'     => array(
					'Date' => \gmdate( 'D, d M Y H:i:s T' ),
					'Host' => 'example.org',
				),
			),
			'https://example.org/wp-json/activitypub/1.0/actors/0/followers/sync?authority=https://mastodon.example'
		);

		// Only the verifier reads REQUEST_URI; the signer above works off the URL.
		$_SERVER['REQUEST_URI'] = '/wp-json/activitypub/1.0/actors/0/followers/sync?authority=https://mastodon.example';

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/0/followers/sync' );
		$request->set_query_params( array( 'authority' => 'https://mastodon.example' ) );
		$request->set_headers( $args['headers'] );

		$this->assertNotWPError( Signature::verify_http_signature( $request ), 'Signatures created by the plugin for query-string URLs must round-trip.' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
		\remove_filter( 'pre_option_activitypub_rfc9421_signature', $force_cavage );
	}

	/**
	 * A signed GET request without a query string must still verify.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_get_without_query_string() {
		$keys = Actors::get_keypair( 1 );

		$force_cavage = '__return_zero';
		\add_filter( 'pre_option_activitypub_rfc9421_signature', $force_cavage );

		$mock_remote_key_retrieval = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'name'      => 'Admin',
				'url'       => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );

		$args = \apply_filters(
			'http_request_args',
			array(
				'method'      => 'GET',
				'key_id'      => 'https://example.org/author/admin#main-key',
				'private_key' => Actors::get_private_key( 1 ),
				'user_id'     => 1,
				'headers'     => array(
					'Date' => \gmdate( 'D, d M Y H:i:s T' ),
					'Host' => 'example.org',
				),
			),
			'https://example.org/wp-json/activitypub/1.0/actors/0/outbox'
		);

		$_SERVER['REQUEST_URI'] = '/wp-json/activitypub/1.0/actors/0/outbox';

		$request = new \WP_REST_Request( 'GET', '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/0/outbox' );
		$request->set_headers( $args['headers'] );

		$this->assertNotWPError( Signature::verify_http_signature( $request ), 'Signed GET requests without a query string must still verify.' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
		\remove_filter( 'pre_option_activitypub_rfc9421_signature', $force_cavage );
	}

	/**
	 * Signed headers that include neither Date nor (created) must be rejected.
	 *
	 * A captured signed request with no time anchor can otherwise be
	 * replayed indefinitely because nothing in the signed base string
	 * bounds its freshness.
	 *
	 * @covers \Activitypub\Signature\Http_Signature_Draft::get_signed_data
	 */
	public function test_get_signed_data_requires_time_anchor() {
		$method = new \ReflectionMethod( \Activitypub\Signature\Http_Signature_Draft::class, 'get_signed_data' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$instance = new \Activitypub\Signature\Http_Signature_Draft();

		$result = $method->invoke(
			$instance,
			array( '(request-target)', 'host', 'digest' ),
			array(),
			array(
				'(request-target)' => array( 'post /inbox' ),
				'host'             => array( 'example.org' ),
				'digest'           => array( 'sha-256=abc' ),
			)
		);

		$this->assertFalse( $result, 'Signed headers without Date or (created) must fail verification.' );
	}

	/**
	 * The (created) pseudo-header must observe the same asymmetric window
	 * as the Date header: five minutes ahead, one hour behind.
	 *
	 * @covers \Activitypub\Signature\Http_Signature_Draft::get_signed_data
	 */
	public function test_get_signed_data_enforces_created_window() {
		$method = new \ReflectionMethod( \Activitypub\Signature\Http_Signature_Draft::class, 'get_signed_data' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$instance = new \Activitypub\Signature\Http_Signature_Draft();

		$now        = \time();
		$far_past   = $now - ( 2 * HOUR_IN_SECONDS );
		$far_future = $now + ( 10 * MINUTE_IN_SECONDS );
		$within     = $now - ( 30 * MINUTE_IN_SECONDS );

		$invoke = function ( $created ) use ( $method, $instance ) {
			return $method->invoke(
				$instance,
				array( '(request-target)', '(created)' ),
				array( '(created)' => (string) $created ),
				array(
					'(request-target)' => array( 'post /inbox' ),
				)
			);
		};

		$this->assertFalse( $invoke( $far_past ), '(created) more than an hour old must fail.' );
		$this->assertFalse( $invoke( $far_future ), '(created) more than five minutes in the future must fail.' );
		$this->assertNotFalse( $invoke( $within ), '(created) within the window must be accepted.' );
	}

	/**
	 * An empty or zero (created) value must not satisfy the time-anchor
	 * requirement, because the signed base string would then carry no
	 * freshness information.
	 *
	 * @covers \Activitypub\Signature\Http_Signature_Draft::get_signed_data
	 * @dataProvider empty_created_provider
	 *
	 * @param string $created Raw (created) value as it would be parsed from the signature header.
	 */
	public function test_get_signed_data_rejects_empty_or_zero_created( $created ) {
		$method = new \ReflectionMethod( \Activitypub\Signature\Http_Signature_Draft::class, 'get_signed_data' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$instance = new \Activitypub\Signature\Http_Signature_Draft();

		$result = $method->invoke(
			$instance,
			array( '(request-target)', '(created)' ),
			array( '(created)' => $created ),
			array(
				'(request-target)' => array( 'post /inbox' ),
			)
		);

		$this->assertFalse( $result, 'Empty or zero (created) value must not be treated as a valid time anchor.' );
	}

	/**
	 * Data provider for empty or zero (created) values.
	 *
	 * @return array[]
	 */
	public function empty_created_provider() {
		return array(
			'empty string' => array( '' ),
			'zero string'  => array( '0' ),
			'zero integer' => array( 0 ),
		);
	}

	/**
	 * If (expires) is in the signed headers list but the signature
	 * omitted the value, fail closed rather than accessing an undefined
	 * array key.
	 *
	 * @covers \Activitypub\Signature\Http_Signature_Draft::get_signed_data
	 */
	public function test_get_signed_data_rejects_missing_expires_value() {
		$method = new \ReflectionMethod( \Activitypub\Signature\Http_Signature_Draft::class, 'get_signed_data' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$instance = new \Activitypub\Signature\Http_Signature_Draft();

		$result = $method->invoke(
			$instance,
			array( '(request-target)', 'date', '(expires)' ),
			array(), // Signature header omitted expires=.
			array(
				'(request-target)' => array( 'post /inbox' ),
				'date'             => array( \gmdate( 'D, d M Y H:i:s T' ) ),
			)
		);

		$this->assertFalse( $result, '(expires) listed in signed headers without a value must fail.' );
	}

	/**
	 * The (expires) pseudo-header must reject already-expired values and
	 * absurdly-far-future values that neuter replay protection.
	 *
	 * @covers \Activitypub\Signature\Http_Signature_Draft::get_signed_data
	 */
	public function test_get_signed_data_enforces_expires_window() {
		$method = new \ReflectionMethod( \Activitypub\Signature\Http_Signature_Draft::class, 'get_signed_data' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$instance = new \Activitypub\Signature\Http_Signature_Draft();

		$now = \time();

		$invoke = function ( $expires ) use ( $method, $instance, $now ) {
			return $method->invoke(
				$instance,
				array( '(request-target)', 'date', '(expires)' ),
				array( '(expires)' => (string) $expires ),
				array(
					'(request-target)' => array( 'post /inbox' ),
					'date'             => array( \gmdate( 'D, d M Y H:i:s T', $now ) ),
				)
			);
		};

		$this->assertFalse( $invoke( $now - MINUTE_IN_SECONDS ), 'Already-expired (expires) must fail.' );
		$this->assertFalse( $invoke( $now + ( 7 * DAY_IN_SECONDS ) ), '(expires) absurdly far in the future must fail.' );
		$this->assertNotFalse( $invoke( $now + ( 30 * MINUTE_IN_SECONDS ) ), '(expires) within a day must be accepted.' );
	}

	/**
	 * A validated (expires) caps the signature's lifetime on its own, so
	 * it must satisfy the time-anchor requirement even without Date or
	 * (created).
	 *
	 * @covers \Activitypub\Signature\Http_Signature_Draft::get_signed_data
	 */
	public function test_get_signed_data_accepts_expires_as_time_anchor() {
		$method = new \ReflectionMethod( \Activitypub\Signature\Http_Signature_Draft::class, 'get_signed_data' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$instance = new \Activitypub\Signature\Http_Signature_Draft();

		$result = $method->invoke(
			$instance,
			array( '(request-target)', '(expires)' ),
			array( '(expires)' => (string) ( \time() + ( 30 * MINUTE_IN_SECONDS ) ) ),
			array(
				'(request-target)' => array( 'post /inbox' ),
			)
		);

		$this->assertNotFalse( $result, '(expires) within the cap must satisfy the time-anchor requirement on its own.' );
	}

	/**
	 * RFC-9421 signatures must reject `created` more than one hour in the
	 * past or more than one minute in the future.
	 *
	 * @covers ::verify_http_signature
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify_signature_label
	 */
	public function test_verify_http_signature_rfc9421_rejects_out_of_window_created() {
		\update_option( 'activitypub_rfc9421_signature', '1' );
		$keys = self::$test_keys['rsa']['4096'];

		$mock_remote_key_retrieval = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'name'      => 'Admin',
				'url'       => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );

		$sign = static function ( $date_offset_seconds ) use ( $keys ) {
			$date = \gmdate( 'D, d M Y H:i:s T', \time() + $date_offset_seconds );

			$args = \apply_filters(
				'http_request_args',
				array(
					'method'      => 'POST',
					'body'        => '{"type":"Create","actor":"https://example.org/author/admin","object":{"type":"Note","content":"x"}}',
					'headers'     => array(
						'Date' => $date,
						'Host' => 'example.org',
					),
					'key_id'      => 'https://example.org/author/admin#main-key',
					'private_key' => \openssl_pkey_get_private( $keys['private_key'] ),
					'user_id'     => 1,
				),
				'https://example.org/wp-json/activitypub/1.0/inbox'
			);

			$request = new \WP_REST_Request( 'POST', ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
			$request->set_body( $args['body'] );
			$request->set_headers( $args['headers'] );

			return Signature::verify_http_signature( $request );
		};

		$far_past   = $sign( -2 * HOUR_IN_SECONDS );
		$far_future = $sign( 5 * MINUTE_IN_SECONDS );

		$this->assertWPError( $far_past, 'RFC-9421 created more than an hour old must be rejected.' );
		$this->assertSame( 'expired_created', $far_past->get_error_code() );

		$this->assertWPError( $far_future, 'RFC-9421 created more than one minute in the future must be rejected.' );
		$this->assertSame( 'invalid_created', $far_future->get_error_code() );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
		\delete_option( 'activitypub_rfc9421_signature' );
	}

	/**
	 * RFC-9421 signatures without `created` or `expires` must be rejected.
	 *
	 * A signature with neither parameter has no freshness bound inside
	 * the signed base string and could be replayed indefinitely.
	 *
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify_signature_label
	 */
	public function test_verify_rfc9421_rejects_missing_time_anchor() {
		$method = new \ReflectionMethod( \Activitypub\Signature\Http_Message_Signature::class, 'verify_signature_label' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$instance = new \Activitypub\Signature\Http_Message_Signature();

		$data = array(
			'components' => array( '"@method"', '"@target-uri"' ),
			'params'     => array(
				'keyid' => 'https://example.org/author/admin#main-key',
				'alg'   => 'rsa-v1_5-sha256',
			),
			'signature'  => '',
		);

		$result = $method->invoke( $instance, $data, array(), null );

		$this->assertWPError( $result, 'Signature without created or expires must be rejected.' );
		$this->assertSame( 'missing_time_anchor', $result->get_error_code() );
	}

	/**
	 * RFC-9421 `expires` values outside the accepted window must be rejected
	 * with distinct error codes.
	 *
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify_signature_label
	 * @dataProvider rfc9421_expires_provider
	 *
	 * @param int    $offset Seconds offset from now for the `expires` value.
	 * @param string $code   Expected WP_Error code.
	 */
	public function test_verify_rfc9421_rejects_out_of_window_expires( $offset, $code ) {
		$method = new \ReflectionMethod( \Activitypub\Signature\Http_Message_Signature::class, 'verify_signature_label' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$instance = new \Activitypub\Signature\Http_Message_Signature();

		$data = array(
			'components' => array( '"@method"', '"@target-uri"' ),
			'params'     => array(
				'expires' => (string) ( \time() + $offset ),
				'keyid'   => 'https://example.org/author/admin#main-key',
				'alg'     => 'rsa-v1_5-sha256',
			),
			'signature'  => '',
		);

		$result = $method->invoke( $instance, $data, array(), null );

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	/**
	 * Data provider for out-of-window `expires` values.
	 *
	 * @return array[]
	 */
	public function rfc9421_expires_provider() {
		return array(
			'already expired'            => array( -1 * MINUTE_IN_SECONDS, 'expired_signature' ),
			'absurdly far in the future' => array( 7 * DAY_IN_SECONDS, 'invalid_expires' ),
		);
	}

	/**
	 * Test HTTP signature verification with RFC-9421 compliant signatures.
	 *
	 * @covers ::verify_http_signature
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify
	 * @covers \Activitypub\Signature\Http_Message_Signature::parse_signatures
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify_signature_label
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify_content_digest
	 * @covers \Activitypub\Signature\Http_Message_Signature::get_signature_base_string
	 */
	public function test_verify_http_signature_rfc9421() {
		\update_option( 'activitypub_rfc9421_signature', '1' );
		$keys = self::$test_keys['rsa']['4096'];

		$mock_remote_key_retrieval = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'name'      => 'Admin',
				'url'       => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );

		$args = \apply_filters(
			'http_request_args',
			array(
				'method'      => 'POST',
				'body'        => '{"type":"Create","actor":"https://example.org/author/admin","object":{"type":"Note","content":"Test content."}}',
				'headers'     => array(
					'Date' => \gmdate( 'D, d M Y H:i:s T' ),
					'Host' => 'example.org',
				),
				'key_id'      => 'https://example.org/author/admin#main-key',
				'private_key' => \openssl_pkey_get_private( $keys['private_key'] ),
				'user_id'     => 1,
			),
			'https://example.org/wp-json/activitypub/1.0/inbox'
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/wp-json/activitypub/1.0/inbox';
		$_SERVER['HTTP_HOST']      = 'example.org';
		$_SERVER['HTTPS']          = 'on';

		// Create a REST request with RFC-9421 signature headers.
		$request = new \WP_REST_Request( 'POST', ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_body( $args['body'] );
		$request->set_headers( $args['headers'] );

		// The verification should succeed.
		$this->assertNotWPError( Signature::verify_http_signature( $request ) );

		// Create a request with a modified body but the original digest.
		$request->set_body( '{"type":"Create","actor":"https://example.org/author/admin","object":{"type":"Note","content":"Modified content."}}' );

		// The verification should fail with a WP_Error.
		$result = Signature::verify_http_signature( $request );
		$this->assertWPError( $result );
		$this->assertEquals( 'digest_mismatch', $result->get_error_code() );

		// Request array without body.
		$request = array(
			'REQUEST_METHOD'       => 'POST',
			'REQUEST_URI'          => '/' . \rest_get_url_prefix() . '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox',
			'HTTP_HOST'            => 'example.org',
			'HTTP_DATE'            => $args['headers']['Date'],
			'HTTP_CONTENT_DIGEST'  => $args['headers']['Content-Digest'],
			'HTTP_SIGNATURE_INPUT' => $args['headers']['Signature-Input'],
			'HTTP_SIGNATURE'       => $args['headers']['Signature'],
		);

		// The verification should succeed.
		$this->assertNotWPError( Signature::verify_http_signature( $request ) );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
		\delete_option( 'activitypub_rfc9421_signature' );
	}

	/**
	 * A stored key that does not verify is refreshed from the actor's host once, so a rotated key heals.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_refreshes_a_rotated_key() {
		\update_option( 'activitypub_rfc9421_signature', '0' );
		$old = self::$test_keys['rsa']['4096'];
		$new = self::$test_keys['rsa']['2048'];
		$id  = 'https://example.org/users/rotated';

		$document = static function ( $public_key ) use ( $id ) {
			return array(
				'id'                => $id,
				'type'              => 'Person',
				'inbox'             => $id . '/inbox',
				'preferredUsername' => 'rotated',
				'publicKey'         => array(
					'id'           => $id . '#main-key',
					'owner'        => $id,
					'publicKeyPem' => $public_key,
				),
			);
		};
		Remote_Actors::upsert( $document( $old['public_key'] ) );

		// Let the next refresh through, as if the throttle had expired.
		$expire = static function () use ( $id ): void {
			\delete_transient( 'activitypub_key_refresh_' . \md5( $id ) );
		};

		$served  = $document( $new['public_key'] );
		$fetches = 0;
		$mock    = static function ( $pre, $url ) use ( &$fetches, &$served, $id ) {
			if ( $url !== $id ) {
				return $pre;
			}
			++$fetches;
			return $served;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock, 10, 2 );

		$request = static function () use ( $id, $new ) {
			$args    = \apply_filters(
				'http_request_args',
				array(
					'method'      => 'POST',
					'body'        => \wp_json_encode(
						array(
							'type'  => 'Update',
							'actor' => $id,
						)
					),
					'key_id'      => $id . '#main-key',
					'private_key' => \openssl_pkey_get_private( $new['private_key'] ),
					'user_id'     => 1,
					'headers'     => array(
						'Content-Type' => 'application/activity+json',
						'Date'         => \gmdate( 'D, d M Y H:i:s T' ),
						'Host'         => 'example.org',
					),
				),
				'https://example.org/wp-json/activitypub/1.0/inbox'
			);
			$request = new \WP_REST_Request( 'POST', ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
			$request->set_body( $args['body'] );
			$request->set_headers( $args['headers'] );

			return $request;
		};

		// The actor rotated to the new key; its host serves it, the stored record still has the old one.
		$this->assertSame( $id, Signature::verify_http_signature( $request() ), 'A rotated key verifies after one refresh.' );
		$this->assertSame( 1, $fetches );

		// A key its host does not serve either still fails, and is not fetched again at once.
		$served = $document( $old['public_key'] );
		Remote_Actors::upsert( $served );
		$expire();
		$this->assertWPError( Signature::verify_http_signature( $request() ) );
		$this->assertSame( 2, $fetches );
		$this->assertWPError( Signature::verify_http_signature( $request() ) );
		$this->assertSame( 2, $fetches, 'An actor refreshed a moment ago is not fetched again.' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock, 10 );
		\delete_option( 'activitypub_rfc9421_signature' );
		$expire();
	}

	/**
	 * RFC 9421: the keyId returned is the label that actually verified, not merely the first.
	 *
	 * A request can carry several signature labels and the verifier accepts whichever validates.
	 * An attacker pairing a victim-keyed invalid label with their own valid label must not get
	 * the victim keyId surfaced, or the actor host-binding could be bypassed.
	 *
	 * @covers ::verify_http_signature
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify
	 */
	public function test_verify_http_signature_rfc9421_returns_verifying_label_key_id() {
		\update_option( 'activitypub_rfc9421_signature', '1' );
		$keys = self::$test_keys['rsa']['4096'];

		$mock_remote_key_retrieval = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'name'      => 'Admin',
				'url'       => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );

		$args = \apply_filters(
			'http_request_args',
			array(
				'method'      => 'POST',
				'body'        => '{"type":"Create","actor":"https://example.org/author/admin","object":{"type":"Note","content":"Test content."}}',
				'headers'     => array(
					'Date' => \gmdate( 'D, d M Y H:i:s T' ),
					'Host' => 'example.org',
				),
				'key_id'      => 'https://example.org/author/admin#main-key',
				'private_key' => \openssl_pkey_get_private( $keys['private_key'] ),
				'user_id'     => 1,
			),
			'https://example.org/wp-json/activitypub/1.0/inbox'
		);

		/*
		 * Prepend a second label naming a different-host keyId but carrying an invalid signature.
		 * The verifier should skip it and report the keyId of the label that actually validated.
		 */
		$created                    = \time();
		$headers                    = $args['headers'];
		$headers['Signature-Input'] = \sprintf(
			'sig0=("@method");created=%d;keyid="https://victim.example/users/victim#main-key";alg="rsa-v1_5-sha256", ',
			$created
		) . $headers['Signature-Input'];
		$headers['Signature']       = 'sig0=:' . \base64_encode( 'not-a-valid-signature' ) . ':, ' . $headers['Signature'];

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/wp-json/activitypub/1.0/inbox';
		$_SERVER['HTTP_HOST']      = 'example.org';
		$_SERVER['HTTPS']          = 'on';

		$request = new \WP_REST_Request( 'POST', ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_body( $args['body'] );
		$request->set_headers( $headers );

		$result = Signature::verify_http_signature( $request );

		$this->assertSame(
			'https://example.org/author/admin',
			$result,
			'The key owner of the label that actually verified must be returned, not the first label.'
		);

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
		\delete_option( 'activitypub_rfc9421_signature' );
	}

	/**
	 * RFC 9421: Signature::get_key_id() returns the key the verifier checks.
	 *
	 * @covers ::verify_http_signature
	 * @covers ::get_key_id
	 * @covers \Activitypub\Signature\Http_Message_Signature::parse_signatures
	 */
	public function test_get_key_id_matches_the_verified_key() {
		\update_option( 'activitypub_rfc9421_signature', '1' );
		$callback = $this->mock_remote_key();

		$args = \apply_filters(
			'http_request_args',
			array(
				'method'      => 'GET',
				'headers'     => array(
					'Date' => \gmdate( 'D, d M Y H:i:s T' ),
					'Host' => 'example.org',
				),
				'key_id'      => 'https://example.org/author/admin#main-key',
				'private_key' => Actors::get_private_key( 1 ),
				'user_id'     => 1,
			),
			'https://example.org/wp-json/activitypub/1.0/actors/1/followers/sync'
		);

		$headers                    = $args['headers'];
		$headers['Signature-Input'] = \str_replace( ';keyid="', ';keyid="https://victim.example/users/victim#main-key";x-keyid="', $headers['Signature-Input'] );

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/wp-json/activitypub/1.0/actors/1/followers/sync';
		$_SERVER['HTTP_HOST']      = 'example.org';
		$_SERVER['HTTPS']          = 'on';

		$request = new \WP_REST_Request( 'GET', ACTIVITYPUB_REST_NAMESPACE . '/actors/1/followers/sync' );
		$request->set_headers( $headers );

		$result = Signature::verify_http_signature( $request );
		$key_id = Signature::get_key_id( $request );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $callback );
		\delete_option( 'activitypub_rfc9421_signature' );

		$this->assertSame( 'https://victim.example/users/victim#main-key', $key_id );
		$this->assertWPError( $result, 'The signature is checked against the key in keyid.' );
	}

	/**
	 * A repeated header is read like the verifier reads it: its first value.
	 *
	 * @covers ::get_key_id
	 */
	public function test_get_key_id_reads_the_first_header_value() {
		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'signature-input', array( 'sig1=("@method");keyid="https://remote.example/key"', 'sig2=("@method");keyid="https://other.example/key"' ) );
		$request->set_header( 'signature', 'sig1=:AAAA:, sig2=:BBBB:' );

		$this->assertSame( 'https://remote.example/key', Signature::get_key_id( $request ) );
	}

	/**
	 * Test double knock with unrelated requests.
	 *
	 * @covers ::maybe_double_knock
	 */
	public function test_double_knock_with_unrelated_requests() {
		\update_option( 'activitypub_rfc9421_signature', '1' );

		add_filter(
			'pre_http_request',
			function ( $response, $parsed_args, $url ) {
				if ( 'https://example.org/wp-json/activitypub/1.0/inbox' === $url ) {
					\wp_safe_remote_get( 'https://example.org/wp-json/activitypub/1.0/actors/0/inbox' );
				}

				$response = array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => 401,
						'message' => 'Unauthorized',
					),
				);

				return apply_filters( 'http_response', $response, $parsed_args, $url );
			},
			10,
			3
		);

		// This should not throw an error.
		$this->expectNotToPerformAssertions();
		Http::get( 'https://example.org/wp-json/activitypub/1.0/inbox' );

		\delete_option( 'activitypub_rfc9421_signature' );
	}

	/**
	 * Test HTTP signature verification with RFC-9421 compliant signatures using GET requests.
	 *
	 * @covers ::verify_http_signature
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify
	 * @covers \Activitypub\Signature\Http_Message_Signature::parse_signatures
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify_signature_label
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify_content_digest
	 * @covers \Activitypub\Signature\Http_Message_Signature::get_signature_base_string
	 */
	public function test_verify_http_signature_rfc9421_get_request() {
		$keys = self::$test_keys['rsa']['2048'];

		$mock_remote_key_retrieval = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'name'      => 'Admin',
				'url'       => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );

		// Create a date for the request.
		$date = \gmdate( 'D, d M Y H:i:s T' );

		// Create the signature input components.
		$components    = array( '@method', '@target-uri', '@authority', '@query-param";name="per_page', '@query-param";name="page', '@query-param";name="context', 'date' );
		$params_string = \sprintf(
			'(%s);created=%d;keyid="https://example.org/author/admin#main-key";alg="rsa-v1_5-sha256"',
			'"' . \implode( '" "', $components ) . '"',
			\time()
		);

		// Create the signature input header value (includes the label).
		$signature_input = "get-query=$params_string";

		// Generate a signature using the RFC-9421 format.
		$signature_base  = "\"@method\": GET\n";
		$signature_base .= "\"@target-uri\": https://example.org/wp-json/activitypub/1.0/actors/1/outbox?per_page=1&page=2&context=\n";
		$signature_base .= "\"@authority\": example.org\n";
		$signature_base .= "\"@query-param\";name=\"per_page\": 1\n";
		$signature_base .= "\"@query-param\";name=\"page\": 2\n";
		$signature_base .= "\"@query-param\";name=\"context\": \n"; // Empty parameter.
		$signature_base .= "\"date\": $date\n";
		$signature_base .= "\"@signature-params\": $params_string";

		// Sign the signature base.
		$private_key     = \openssl_pkey_get_private( $keys['private_key'] );
		$signature_value = '';
		\openssl_sign( $signature_base, $signature_value, $private_key, \OPENSSL_ALGO_SHA256 );
		$signature_value = \base64_encode( $signature_value );

		// Create the signature header.
		$signature_header = "get-query=:$signature_value:";

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/' . \rest_get_url_prefix() . '/' . ACTIVITYPUB_REST_NAMESPACE . '/actors/1/outbox?per_page=1&page=2&context=';
		$_SERVER['HTTP_HOST']      = 'example.org';
		$_SERVER['HTTPS']          = 'on';

		// Create a REST request with RFC-9421 signature headers.
		$request = new \WP_REST_Request( 'GET', ACTIVITYPUB_REST_NAMESPACE . '/actors/1/outbox?per_page=1&page=2&context=' );
		$request->set_header( 'Date', $date );
		$request->set_header( 'Host', 'example.org' );
		$request->set_header( 'Signature-Input', $signature_input );
		$request->set_header( 'Signature', $signature_header );

		// The verification should succeed.
		$this->assertNotWPError( Signature::verify_http_signature( $request ) );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
	}

	/**
	 * Test HTTP signature verification with RFC-9421 compliant signatures using different algorithms.
	 *
	 * @covers ::verify_http_signature
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify
	 * @covers \Activitypub\Signature\Http_Message_Signature::parse_signatures
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify_signature_label
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify_content_digest
	 * @covers \Activitypub\Signature\Http_Message_Signature::get_signature_base_string
	 */
	public function test_verify_http_signature_rfc9421_algorithms() {
		// Test with RSA keys.
		$rsa_keys = self::$test_keys['rsa']['2048'];
		$this->verify_rfc9421_signature_with_keys( $rsa_keys, 'rsa-v1_5-sha256' );

		$rsa_keys = self::$test_keys['rsa']['2048'];
		$this->verify_rfc9421_signature_with_keys( $rsa_keys, '' );

		// Test with EC keys.
		$ec_keys = self::$test_keys['ec']['prime256v1'];
		$this->verify_rfc9421_signature_with_keys( $ec_keys, 'ecdsa-p256-sha256' );
	}

	/**
	 * Helper method to verify RFC-9421 signatures with different key types.
	 *
	 * @param array  $keys      The keypair to use for signing.
	 * @param string $algorithm The signature algorithm to use.
	 */
	private function verify_rfc9421_signature_with_keys( $keys, $algorithm ) {
		$mock_remote_key_retrieval = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'name'      => 'Admin',
				'url'       => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );

		// Create a request body.
		$body = '{"type":"Create","actor":"https://example.org/author/admin","object":{"type":"Note","content":"Test content."}}';

		// Generate a digest for the body.
		$digest = 'sha-256=:' . \base64_encode( \hash( 'sha256', $body, true ) ) . ':';

		// Create a date for the request.
		$date = \gmdate( 'D, d M Y H:i:s T' );

		// Create the signature input components.
		$components    = array( '@method', '@target-uri', '@authority', 'content-digest', 'date' );
		$params_string = \sprintf(
			'(%s);created=%d;keyid="https://example.org/author/admin#main-key"',
			'"' . \implode( '" "', $components ) . '"',
			\time()
		);

		if ( ! empty( $algorithm ) ) {
			$params_string .= ';alg="' . $algorithm . '"';
		}

		// Create the signature input header value (includes the label).
		$signature_input = "sig1=$params_string";

		// Generate a signature using the RFC-9421 format.
		$signature_base  = "\"@method\": POST\n";
		$signature_base .= "\"@target-uri\": https://example.org/wp-json/activitypub/1.0/inbox\n";
		$signature_base .= "\"@authority\": example.org\n";
		$signature_base .= "\"content-digest\": $digest\n";
		$signature_base .= "\"date\": $date\n";
		$signature_base .= "\"@signature-params\": $params_string";

		// Sign the signature base.
		$private_key     = \openssl_pkey_get_private( $keys['private_key'] );
		$signature_value = '';
		$openssl_algo    = OPENSSL_ALGO_SHA256;
		\openssl_sign( $signature_base, $signature_value, $private_key, $openssl_algo );
		$signature_value = \base64_encode( $signature_value );

		// Create the signature header.
		$signature_header = "sig1=:$signature_value:";

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/' . \rest_get_url_prefix() . '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox';
		$_SERVER['HTTP_HOST']      = 'example.org';
		$_SERVER['HTTPS']          = 'on';

		// Create a REST request with RFC-9421 signature headers.
		$request = new \WP_REST_Request( 'POST', ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_body( $body );
		$request->set_header( 'Date', $date );
		$request->set_header( 'Content-Digest', $digest );
		$request->set_header( 'Host', 'example.org' );
		$request->set_header( 'Signature-Input', $signature_input );
		$request->set_header( 'Signature', $signature_header );

		// The verification should succeed.
		$this->assertNotWPError( Signature::verify_http_signature( $request ) );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
	}

	/**
	 * Test RFC-9421 signature verification when it is unsupported.
	 *
	 * @covers ::could_support_rfc9421
	 */
	public function test_rfc9421_is_unsupported() {
		\add_option( 'activitypub_rfc9421_unsupported', array( 'sub.www.example.org' => \time() + MINUTE_IN_SECONDS ), '', false );
		\update_option( 'activitypub_rfc9421_signature', '1' );

		$test = function ( $args ) {
			$this->assertFalse( isset( $args['headers']['Signature-Input'] ) );
			$this->assertStringContainsString( 'headers="(request-target) host date digest"', $args['headers']['Signature'] );

			return $args;
		};

		\add_filter( 'pre_http_request', '__return_null' );
		\add_filter( 'http_request_args', $test );

		Http::post( 'https://sub.www.example.org/wp-json/activitypub/1.0/inbox', '{"type":"Create","actor":"https://example.org/author/admin","object":{"type":"Note","content":"Test content."}}', 1 );

		// Expired timestamp results in another try.
		\update_option( 'activitypub_rfc9421_unsupported', array( 'sub.www.example.org' => \time() - MINUTE_IN_SECONDS ), '', false );
		\remove_filter( 'http_request_args', $test );

		$test = function ( $args ) {
			$this->assertTrue( isset( $args['headers']['Signature-Input'] ) );
			$this->assertStringStartsWith( 'wp=:', $args['headers']['Signature'] );

			return $args;
		};
		\add_filter( 'http_request_args', $test );

		Http::post( 'https://sub.www.example.org/wp-json/activitypub/1.0/inbox', '{"type":"Create","actor":"https://example.org/author/admin","object":{"type":"Note","content":"Test content."}}', 1 );

		$this->assertEmpty( \get_option( 'activitypub_rfc9421_unsupported' ) );

		// Cleanup.
		\delete_option( 'activitypub_rfc9421_unsupported' );
		\delete_option( 'activitypub_rfc9421_signature' );
		\remove_filter( 'pre_http_request', '__return_null' );
		\remove_filter( 'http_request_args', $test );
	}

	/**
	 * Test HTTP signature verification with a standalone key object (top-level publicKeyPem).
	 *
	 * Some servers use top-level ActivityPub objects as keys instead of fragment identifiers.
	 * For example, `https://activitypub.bot/user/ok/publickey` returns a CryptographicKey
	 * object with `publicKeyPem` and `owner` at the top level.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_with_standalone_key_object() {
		$public_key  = self::$test_keys['rsa'][2048]['public_key'];
		$private_key = \openssl_pkey_get_private( self::$test_keys['rsa'][2048]['private_key'] );

		$date           = \gmdate( 'D, d M Y H:i:s T' );
		$string_to_sign = "(request-target): post /wp-json/activitypub/1.0/inbox\nhost: example.org\ndate: {$date}";

		$signature = '';
		\openssl_sign( $string_to_sign, $signature, $private_key, \OPENSSL_ALGO_SHA256 );

		$request = array(
			'REQUEST_METHOD' => 'POST',
			'REQUEST_URI'    => '/wp-json/activitypub/1.0/inbox',
			'HTTP_HOST'      => 'example.org',
			'HTTP_DATE'      => $date,
			'HTTP_SIGNATURE' => \sprintf(
				'keyId="https://activitypub.bot/user/ok/publickey",algorithm="hs2019",headers="(request-target) host date",signature="%s"',
				\base64_encode( $signature )
			),
		);

		// Mock the remote object retrieval to return different objects based on URL.
		$mock_remote_retrieval = function ( $response, $url ) use ( $public_key ) {
			// Standalone key object (returned when fetching the keyId URL).
			if ( 'https://activitypub.bot/user/ok/publickey' === $url ) {
				return array(
					'@context'     => array( 'https://w3id.org/security/v1', 'https://www.w3.org/ns/activitystreams' ),
					'id'           => 'https://activitypub.bot/user/ok/publickey',
					'type'         => 'CryptographicKey',
					'owner'        => 'https://activitypub.bot/user/ok',
					'publicKeyPem' => $public_key,
				);
			}

			// Owner actor (returned when verifying the key relationship).
			if ( 'https://activitypub.bot/user/ok' === $url ) {
				return array(
					'id'        => 'https://activitypub.bot/user/ok',
					'type'      => 'Person',
					'name'      => 'OK Bot',
					'publicKey' => array(
						'id'           => 'https://activitypub.bot/user/ok/publickey',
						'owner'        => 'https://activitypub.bot/user/ok',
						'publicKeyPem' => $public_key,
					),
				);
			}

			return $response;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_retrieval, 10, 2 );

		try {
			$this->assertNotWPError( Signature::verify_http_signature( $request ), 'Valid signature with standalone key object should verify' );
		} finally {
			\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_retrieval, 10 );
		}
	}

	/**
	 * Test HTTP signature verification rejects standalone key when owner does not reference it.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_rejects_standalone_key_with_mismatched_owner() {
		$public_key  = self::$test_keys['rsa'][2048]['public_key'];
		$private_key = \openssl_pkey_get_private( self::$test_keys['rsa'][2048]['private_key'] );

		$date           = \gmdate( 'D, d M Y H:i:s T' );
		$string_to_sign = "(request-target): post /wp-json/activitypub/1.0/inbox\nhost: example.org\ndate: {$date}";

		$signature = '';
		\openssl_sign( $string_to_sign, $signature, $private_key, \OPENSSL_ALGO_SHA256 );

		$request = array(
			'REQUEST_METHOD' => 'POST',
			'REQUEST_URI'    => '/wp-json/activitypub/1.0/inbox',
			'HTTP_HOST'      => 'example.org',
			'HTTP_DATE'      => $date,
			'HTTP_SIGNATURE' => \sprintf(
				'keyId="https://evil.example/fake/publickey",algorithm="hs2019",headers="(request-target) host date",signature="%s"',
				\base64_encode( $signature )
			),
		);

		// Mock: standalone key claims to be owned by an actor, but the actor's publicKey.id doesn't match.
		$mock_remote_retrieval = function ( $response, $url ) use ( $public_key ) {
			if ( 'https://evil.example/fake/publickey' === $url ) {
				return array(
					'id'           => 'https://evil.example/fake/publickey',
					'type'         => 'CryptographicKey',
					'owner'        => 'https://activitypub.bot/user/ok',
					'publicKeyPem' => $public_key,
				);
			}

			if ( 'https://activitypub.bot/user/ok' === $url ) {
				return array(
					'id'        => 'https://activitypub.bot/user/ok',
					'type'      => 'Person',
					'name'      => 'OK Bot',
					'publicKey' => array(
						'id'           => 'https://activitypub.bot/user/ok/publickey',
						'owner'        => 'https://activitypub.bot/user/ok',
						'publicKeyPem' => $public_key,
					),
				);
			}

			return $response;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_retrieval, 10, 2 );

		try {
			$result = Signature::verify_http_signature( $request );
			$this->assertWPError( $result, 'Standalone key with mismatched owner should be rejected' );
		} finally {
			\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_retrieval, 10 );
		}
	}

	/**
	 * Test HTTP signature verification with standalone key that has a different key ID than owner's.
	 *
	 * Both key and owner are on the same host. The standalone key follows the owner,
	 * and the owner's actual key is used for verification. This is valid because
	 * both are on the same trusted host.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_standalone_key_follows_owner_same_host() {
		$public_key  = self::$test_keys['rsa'][2048]['public_key'];
		$private_key = \openssl_pkey_get_private( self::$test_keys['rsa'][2048]['private_key'] );

		$date           = \gmdate( 'D, d M Y H:i:s T' );
		$string_to_sign = "(request-target): post /wp-json/activitypub/1.0/inbox\nhost: example.org\ndate: {$date}";

		$signature = '';
		\openssl_sign( $string_to_sign, $signature, $private_key, \OPENSSL_ALGO_SHA256 );

		$request = array(
			'REQUEST_METHOD' => 'POST',
			'REQUEST_URI'    => '/wp-json/activitypub/1.0/inbox',
			'HTTP_HOST'      => 'example.org',
			'HTTP_DATE'      => $date,
			'HTTP_SIGNATURE' => \sprintf(
				'keyId="https://activitypub.bot/user/fake/publickey",algorithm="hs2019",headers="(request-target) host date",signature="%s"',
				\base64_encode( $signature )
			),
		);

		// Mock: standalone key follows owner on the same host.
		$mock_remote_retrieval = function ( $response, $url ) use ( $public_key ) {
			if ( 'https://activitypub.bot/user/fake/publickey' === $url ) {
				return array(
					'id'           => 'https://activitypub.bot/user/fake/publickey',
					'type'         => 'CryptographicKey',
					'owner'        => 'https://activitypub.bot/user/ok',
					'publicKeyPem' => $public_key,
				);
			}

			if ( 'https://activitypub.bot/user/ok' === $url ) {
				return array(
					'id'        => 'https://activitypub.bot/user/ok',
					'type'      => 'Person',
					'name'      => 'OK Bot',
					'publicKey' => array(
						'id'           => 'https://activitypub.bot/user/ok/publickey',
						'owner'        => 'https://activitypub.bot/user/ok',
						'publicKeyPem' => $public_key,
					),
				);
			}

			return $response;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_retrieval, 10, 2 );

		try {
			$this->assertNotWPError( Signature::verify_http_signature( $request ), 'Same-host standalone key following owner should verify' );
		} finally {
			\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_retrieval, 10 );
		}
	}

	/**
	 * Test RFC-9421 signature verification when it is unsupported.
	 *
	 * @covers ::rfc9421_add_unsupported_host
	 */
	public function test_set_rfc9421_unsupported() {
		\update_option( 'activitypub_rfc9421_signature', '1' );
		$url = 'https://example.org/wp-json/activitypub/1.0/inbox';

		// Test domain is not unsupported.
		$could_support_rfc9421 = new \ReflectionMethod( Signature::class, 'could_support_rfc9421' );
		if ( \PHP_VERSION_ID < 80100 ) {
			$could_support_rfc9421->setAccessible( true );
		}
		$this->assertTrue( $could_support_rfc9421->invoke( null, $url ) );

		$mock_callback = function ( $response, $args, $url ) {
			$response = array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
			);

			if ( isset( $args['headers']['Signature-Input'] ) ) {
				$response['response'] = array(
					'code'    => 401,
					'message' => 'Unauthorized',
				);
			}

			return \apply_filters( 'http_response', $response, $args, $url );
		};
		\add_filter( 'pre_http_request', $mock_callback, 10, 3 );

		Http::post( $url, '{"type":"Create","actor":"https://example.org/author/admin","object":{"type":"Note","content":"Test content."}}', 1 );

		// Domain is set as unsupported.
		$this->assertFalse( $could_support_rfc9421->invoke( null, $url ) );

		// Cleanup.
		\delete_option( 'activitypub_rfc9421_signature' );
		\remove_filter( 'pre_http_request', $mock_callback );
	}

	/**
	 * The keyId is extracted from both the draft Signature header and the RFC 9421
	 * Signature-Input header, and is null when neither is present.
	 *
	 * @covers ::get_key_id
	 *
	 * @dataProvider get_key_id_provider
	 *
	 * @param string|null $signature       The draft Signature header value, or null.
	 * @param string|null $signature_input The RFC 9421 Signature-Input header value, or null.
	 * @param string|null $expected        The expected keyId.
	 */
	public function test_get_key_id( $signature, $signature_input, $expected ) {
		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		if ( null !== $signature ) {
			$request->set_header( 'signature', $signature );
		}
		if ( null !== $signature_input ) {
			$request->set_header( 'signature-input', $signature_input );
		}

		$this->assertSame( $expected, Signature::get_key_id( $request ) );
	}

	/**
	 * The keyId is read from headers as the fediverse servers and RFC 9421 send them.
	 *
	 * @dataProvider real_signature_headers_provider
	 * @covers ::get_key_id
	 *
	 * @param array  $headers The request headers.
	 * @param string $key_id  The keyId the headers name.
	 */
	public function test_get_key_id_reads_real_headers( $headers, $key_id ) {
		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_headers( $headers );

		$this->assertSame( $key_id, Signature::get_key_id( $request ) );
	}

	/**
	 * Signature headers in the form other servers send them.
	 *
	 * @return array[] Headers and the keyId they name.
	 */
	public function real_signature_headers_provider() {
		return array(
			'Mastodon draft'                => array(
				array( 'Signature' => 'keyId="https://mastodon.example/users/alice#main-key",algorithm="rsa-sha256",headers="(request-target) host date digest content-type",signature="AAAA+/=="' ),
				'https://mastodon.example/users/alice#main-key',
			),
			'Mastodon RFC 9421'             => array(
				array(
					'Signature-Input' => 'sig1=("@method" "@target-uri" "content-digest");created=1735689600;keyid="https://mastodon.example/users/alice#main-key"',
					'Signature'       => 'sig1=:AAAA+/==:',
				),
				'https://mastodon.example/users/alice#main-key',
			),
			'GoToSocial'                    => array(
				array( 'Signature' => 'keyId="https://gts.example/users/alice/main-key",algorithm="hs2019",headers="(request-target) host date digest",signature="AAAA+/=="' ),
				'https://gts.example/users/alice/main-key',
			),
			'Misskey'                       => array(
				array( 'Signature' => 'keyId="https://misskey.example/users/9abcdef#main-key",algorithm="rsa-sha256",headers="(request-target) date host digest",signature="AAAA+/=="' ),
				'https://misskey.example/users/9abcdef#main-key',
			),
			'Pixelfed'                      => array(
				array( 'Signature' => 'keyId="https://pixelfed.example/users/alice#main-key",headers="(request-target) host date digest content-type",algorithm="rsa-sha256",signature="AAAA+/=="' ),
				'https://pixelfed.example/users/alice#main-key',
			),
			'Pleroma and Akkoma'            => array(
				array( 'Signature' => 'keyId="https://pleroma.example/users/alice#main-key",algorithm="rsa-sha256",headers="(request-target) content-length date digest host",signature="AAAA+/=="' ),
				'https://pleroma.example/users/alice#main-key',
			),
			'Friendica, Authorization'      => array(
				array( 'Authorization' => 'Signature keyId="https://friendica.example/profile/alice#main-key",algorithm="rsa-sha256",headers="(request-target) date host",signature="AAAA+/=="' ),
				'https://friendica.example/profile/alice#main-key',
			),
			'WordPress draft'               => array(
				array( 'Signature' => 'keyId="https://wordpress.example/?author=1#main-key",algorithm="rsa-sha256",headers="(request-target) host date digest",signature="AAAA+/=="' ),
				'https://wordpress.example/?author=1#main-key',
			),
			'WordPress RFC 9421'            => array(
				array(
					'Signature-Input' => 'wp=("@method" "@target-uri" "@authority" "content-digest");created=1735689600;keyid="https://wordpress.example/?author=1#main-key";alg="rsa-v1_5-sha256"',
					'Signature'       => 'wp=:AAAA+/==:',
				),
				'https://wordpress.example/?author=1#main-key',
			),
			// RFC 9421, appendix B.2.1: an empty component list and a nonce.
			'RFC 9421 empty components'     => array(
				array(
					'Signature-Input' => 'sig-b21=();created=1618884473;keyid="test-key-rsa-pss";nonce="b3k2pp5k7z-50gnwp.yemd"',
					'Signature'       => 'sig-b21=:d2pmTvmbncD3xQm8E9ZV2828BjQWGgiwAaw5bAkgibUopemLJcWDy/lkbbHAve4cRAtx31Iq786U7it++wgGxbtRxf8Udx7zFZsckzXaJMkA7ChG52eSkFxykJeNqsrWH5S+oxNFlD4dzVuwe8DhTSja8xxbR/Z2cOGdCbzR72rgFWhzx2VjBqJzsPLMIQKhO4DGezXehhWwE56YCE+O6c0mKZsfxVrogUvA4HELjVKWmAvtl6UnCh8jYzuVG5WSb/QEVPnP5TmcAnLH1g+s++v6d4s8m0gCw1fV5/SITLq9mhho8K3+7EPYTU8IU1bLhdxO5Nyt8C8ssinQ98Xw9Q==:',
				),
				'test-key-rsa-pss',
			),
			// RFC 9421, appendix B.2.2: a component with a parameter and a tag.
			'RFC 9421 component parameters' => array(
				array(
					'Signature-Input' => 'sig-b22=("@authority" "content-digest" "@query-param";name="Pet");created=1618884473;keyid="test-key-rsa-pss";tag="header-example"',
					'Signature'       => 'sig-b22=:LjbtqUbfmvjj5C5kr1Ugj4PmLYvx9wVjZvD9GsTT4F7GrcQEdJzgI9qHxICagShLRiLMlAJjtq6N4CDfKtjvuJyE5qH7KT8UCMkSowOB4+ECxCmT8rtAmj/0PIXxi0A0nxKyB09RNrCQibbUjsLS/2YyFYXEu4TRJQzRw1rLEuEfY17SARYhpTlaqwZVtR8NV7+4UKkjqpcAoFqWFQh62s7Cl+H2fjBSpqfZUJcsIk4N6wiKYd4je2U/lankenQ99PZfB4jY3I5rSV2DSBVkSFsURIjYErOs0tFTQosMTAoxk//0RoKUqiYY8Bh0aaUEb0rQl3/XaVe4bXTugEjHSw==:',
				),
				'test-key-rsa-pss',
			),
			// RFC 9421, appendix B.2.3: a label with a hyphen and a list of headers.
			'RFC 9421 full coverage'        => array(
				array(
					'Signature-Input' => 'sig-b23=("date" "@method" "@path" "@query" "@authority" "content-type" "content-digest" "content-length");created=1618884473;keyid="test-key-rsa-pss"',
					'Signature'       => 'sig-b23=:bbN8oArOxYoyylQQUU6QYwrTuaxLwjAC9fbY2F6SVWvh0yBiMIRGOnMYwZ/5MR6fb0Kh1rIRASVxFkeGt683+qRpRRU5p2voTp768ZrCUb38K0fUxN0O0iC59DzYx8DFll5GmydPxSmme9v6ULbMFkl+V5B1TP/yPViV7KsLNmvKiLJH1pFkh/aYA2HXXZzNBXmIkoQoLd7YfW91kE9o/CCoC1xMy7JA1ipwvKvfrs65ldmlu9bpG6A9BmzhuzF8Eim5f8ui9eH8LZH896+QIF61ka39VBrohr9iyMUJpvRX2Zbhl5ZJzSRxpJyoEZAFL2FUo5fTIztsDZKEgM4cUA==:',
				),
				'test-key-rsa-pss',
			),
		);
	}

	/**
	 * A draft signature carried in the Authorization header is also recognized, matching the
	 * verifier's `signature ?? authorization` fallback.
	 *
	 * @covers ::get_key_id
	 */
	public function test_get_key_id_reads_authorization_header() {
		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'authorization', 'Signature keyId="https://remote.example/users/curator#main-key",algorithm="rsa-sha256",signature="abc"' );

		$this->assertSame( 'https://remote.example/users/curator#main-key', Signature::get_key_id( $request ) );
	}

	/**
	 * An OAuth Bearer token in the Authorization header carries no keyId and must not match.
	 *
	 * @covers ::get_key_id
	 */
	public function test_get_key_id_ignores_bearer_authorization() {
		$request = new \WP_REST_Request( 'POST', '/' . ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_header( 'authorization', 'Bearer some-oauth-token' );

		$this->assertNull( Signature::get_key_id( $request ) );
	}

	/**
	 * Data provider for test_get_key_id.
	 *
	 * @return array[]
	 */
	public function get_key_id_provider() {
		return array(
			'draft Signature header'            => array(
				'keyId="https://remote.example/users/curator#main-key",algorithm="rsa-sha256",signature="abc"',
				null,
				'https://remote.example/users/curator#main-key',
			),
			'RFC 9421 Signature-Input'          => array(
				'sig1=:AAAA:',
				'sig1=("@method" "@target-uri");keyid="https://remote.example/users/curator#main-key";created=1700000000',
				'https://remote.example/users/curator#main-key',
			),
			'no signature headers'              => array( null, null, null ),
			// Signature-Input wins over a draft keyId in the Signature header, matching the verifier's choice.
			'mixed headers prefer RFC 9421'     => array(
				'sig1=:AAAA:, keyId="https://victim.example/users/victim#main-key"',
				'sig1=("@method");keyid="https://attacker.example/users/attacker#main-key";created=1700000000',
				'https://attacker.example/users/attacker#main-key',
			),
			// The verifier accepts whichever label validates, so multiple keyIds are ambiguous.
			'ambiguous multiple keyIds'         => array(
				'sig1=:AAAA:, sig2=:BBBB:',
				'sig1=("@method");keyid="https://victim.example/users/victim#main-key", sig2=("@method");keyid="https://attacker.example/users/attacker#main-key";created=1700000000',
				null,
			),
			// One key in several labels is not ambiguous.
			'same keyId in two labels'          => array(
				'sig1=:AAAA:, sig2=:BBBB:',
				'sig1=("@method");keyid="https://remote.example/key", sig2=("@authority");keyid="https://remote.example/key"',
				'https://remote.example/key',
			),
			// Only labels with a signature are verified, so only those count.
			'label without signature'           => array(
				'sig1=:AAAA:',
				'sig1=("@method");keyid="https://remote.example/key", sig2=("@method");keyid="https://other.example/key"',
				'https://remote.example/key',
			),
			// RFC 9421 allows an unquoted keyid value.
			'RFC 9421 unquoted keyid'           => array(
				'sig1=:AAAA:',
				'sig1=("@method");keyid=https://evil.example/actor#key;alg="rsa-v1_5-sha256"',
				'https://evil.example/actor#key',
			),
			// A `keyid=` inside another parameter's quoted value is part of that value.
			'keyid inside other param ignored'  => array(
				'sig1=:AAAA:',
				'sig1=("@method");tag="keyid=https://victim.example/key";keyid=https://evil.example/key',
				'https://evil.example/key',
			),
			// The keyId of every label counts, also one written without a semicolon.
			'RFC 9421 keyid as first parameter' => array(
				'sig1=:AAAA:, sig2=:BBBB:',
				'sig1=("@method")keyid="https://evil.example/key", sig2=("@method");keyid="https://victim.example/key"',
				null,
			),
			// Only the first labels count, as the verifier checks no more.
			'labels beyond the limit'           => array(
				'sig1=:AAAA:, sig2=:BBBB:, sig3=:CCCC:, sig4=:DDDD:',
				'sig1=("@method");keyid="https://remote.example/key", sig2=("@method");keyid="https://remote.example/key", sig3=("@method");keyid="https://remote.example/key", sig4=("@method");keyid="https://other.example/key"',
				'https://remote.example/key',
			),
			// Labels and their signatures are matched by their whole name.
			'RFC 9421 label names'              => array(
				'sig1=:AAAA:',
				'ig1=("@method");keyid="https://other.example/key"',
				null,
			),
			// Fields are matched by their whole name.
			'draft field names'                 => array(
				'xkeyId="https://other.example/key",keyId="https://remote.example/key",signature="abc"',
				null,
				'https://remote.example/key',
			),
			// A comma inside a quoted value does not start another label.
			'comma inside a quoted value'       => array(
				'sig1=:AAAA:, sig2=:BBBB:',
				'sig1=("@method");keyid="https://remote.example/key";tag=", sig2=(\\"@method\\");keyid=\\"https://other.example/key\\""',
				'https://remote.example/key',
			),
			// Parameter names count in lowercase, and the last one wins, as in the verifier.
			'uppercase parameter name'          => array(
				'sig1=:AAAA:',
				'sig1=("@method");keyid="https://other.example/key";KEYID="https://remote.example/key"',
				'https://remote.example/key',
			),
			'camel case keyId'                  => array(
				'sig1=:AAAA:',
				'sig1=("@method");keyId="https://remote.example/key"',
				'https://remote.example/key',
			),
			// Draft fields other than the timestamps are double-quoted.
			'draft single-quoted keyId'         => array(
				"keyId='https://other.example/key',signature=\"abc\"",
				null,
				null,
			),
			'draft unquoted keyId'              => array(
				'keyId=https://other.example/key,signature="abc"',
				null,
				null,
			),
			// A field named signature first is a field, not the Authorization scheme.
			'draft signature field first'       => array(
				'signature ="abc", keyId="https://remote.example/key"',
				null,
				'https://remote.example/key',
			),
			// A quoted draft value loses its enclosing quotes only.
			'draft quote inside the keyId'      => array(
				'keyId="https://remote.example/key\'",signature="abc"',
				null,
				"https://remote.example/key'",
			),
			// Other draft fields before the keyId do not stop the reading.
			'draft other fields first'          => array(
				'x-custom="1", keyId = "https://remote.example/key",signature="abc"',
				null,
				'https://remote.example/key',
			),
			// An empty Signature-Input still selects the RFC 9421 verifier.
			'empty Signature-Input'             => array(
				'keyId="https://other.example/key",signature="abc"',
				'',
				null,
			),
			// The draft verifier trims the keyId.
			'draft keyId with spaces'           => array(
				'keyId=" https://remote.example/key ",signature="abc"',
				null,
				'https://remote.example/key',
			),
			// The draft verifier reads the first keyId, even an empty one.
			'draft empty keyId first'           => array(
				'keyId="",keyId="https://other.example/key",signature="abc"',
				null,
				null,
			),
		);
	}

	/**
	 * A successful verification returns the keyId it validated against, so callers can bind it.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_returns_verified_key_id() {
		/*
		 * Signing takes the derived components from the URL it is given, verification takes them
		 * from `$_SERVER`. A real delivery has both describing the same request; a hand-built one
		 * has to say so. Without this the test only passes under the draft scheme, whose
		 * `(request-target)` is rebuilt from the request object instead.
		 */
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_HOST']      = 'example.org';
		$_SERVER['REQUEST_URI']    = '/wp-json/activitypub/1.0/inbox';
		$_SERVER['HTTPS']          = 'on';

		$keys = Actors::get_keypair( 1 );

		$mock_remote_key_retrieval = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'name'      => 'Admin',
				'url'       => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );

		$args = \apply_filters(
			'http_request_args',
			array(
				'method'      => 'POST',
				'body'        => '{"type":"Create","actor":"https://example.org/author/admin","object":{"type":"Note","content":"Test content."}}',
				'key_id'      => 'https://example.org/author/admin#main-key',
				'private_key' => Actors::get_private_key( 1 ),
				'user_id'     => 1,
				'headers'     => array(
					'Content-Type' => 'application/activity+json',
					'Date'         => \gmdate( 'D, d M Y H:i:s T' ),
					'Host'         => 'example.org',
				),
			),
			'https://example.org/wp-json/activitypub/1.0/inbox'
		);

		$request = new \WP_REST_Request( 'POST', ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_body( $args['body'] );
		$request->set_headers( $args['headers'] );

		$result = Signature::verify_http_signature( $request );

		$this->assertSame( 'https://example.org/author/admin', $result, 'The verified key\'s owner is returned on success.' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock_remote_key_retrieval );
	}

	/**
	 * Test that get_key_pair generates, persists and then reuses a key pair.
	 *
	 * @covers ::get_key_pair
	 */
	public function test_get_key_pair() {
		$option_key = 'activitypub_test_keypair';

		// First call generates and persists a new pair.
		$key_pair = Signature::get_key_pair( $option_key );

		$this->assertNotEmpty( $key_pair['private_key'] );
		$this->assertNotEmpty( $key_pair['public_key'] );
		$this->assertSame( $key_pair, \get_option( $option_key ), 'The generated pair should be persisted.' );

		// Subsequent calls return the stored pair without regenerating.
		$this->assertSame( $key_pair, Signature::get_key_pair( $option_key ) );

		\delete_option( $option_key );
	}

	/**
	 * Test that get_key_pair migrates a legacy key pair instead of generating a new one.
	 *
	 * @covers ::get_key_pair
	 */
	public function test_get_key_pair_migrates_legacy_keys() {
		$option_key = 'activitypub_test_keypair';
		$legacy     = array(
			'private_key' => 'legacy private key',
			'public_key'  => 'legacy public key',
		);

		$key_pair = Signature::get_key_pair(
			$option_key,
			function () use ( $legacy ) {
				return $legacy;
			}
		);

		$this->assertSame( $legacy, $key_pair, 'The legacy pair should be returned as-is.' );
		$this->assertSame( $legacy, \get_option( $option_key ), 'The legacy pair should be persisted under the new option.' );

		\delete_option( $option_key );
	}

	/**
	 * A signature for a server on a non-default port names the port, as `Host` does.
	 *
	 * @covers ::verify_http_signature
	 * @covers \Activitypub\Signature\Http_Signature_Draft::sign
	 * @covers \Activitypub\Signature\Http_Message_Signature::sign
	 * @dataProvider signature_format_provider
	 *
	 * @param string $rfc9421 '1' for RFC 9421, '0' for Draft Cavage.
	 */
	public function test_sign_names_a_non_default_port( $rfc9421 ) {
		\update_option( 'activitypub_rfc9421_signature', $rfc9421 );
		$mock = $this->mock_remote_key();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/wp-json/activitypub/1.0/inbox';
		$_SERVER['HTTP_HOST']      = 'example.org:8443';
		$_SERVER['HTTPS']          = 'on';

		$request = $this->build_replayed_request( 'example.org:8443', 'example.org:8443' );
		$result  = Signature::verify_http_signature( $request );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
		\delete_option( 'activitypub_rfc9421_signature' );

		$this->assertNotWPError( $result, 'A signature has to name the port the request is sent with.' );
	}

	/**
	 * Signature formats.
	 *
	 * @return array[]
	 */
	public function signature_format_provider() {
		return array(
			'draft cavage' => array( '0' ),
			'rfc 9421'     => array( '1' ),
		);
	}

	/**
	 * Build a draft-signed request made out to one host, then present it as arriving at another.
	 *
	 * @param string      $signed_for    Host the signature is made out to.
	 * @param string      $arrived_at    Host the request actually arrives with.
	 * @param string|null $original_host Value for the `X-Original-Host` header, or null to omit it.
	 * @return \WP_REST_Request The request to verify.
	 */
	private function build_replayed_request( $signed_for, $arrived_at, $original_host = null ) {
		$body = '{"type":"Create","actor":"https://example.org/author/admin","object":{"type":"Note","content":"Test content."}}';

		$args = \apply_filters(
			'http_request_args',
			array(
				'method'      => 'POST',
				'body'        => $body,
				'key_id'      => 'https://example.org/author/admin#main-key',
				'private_key' => Actors::get_private_key( 1 ),
				'user_id'     => 1,
				'headers'     => array(
					'Content-Type' => 'application/activity+json',
					'Date'         => \gmdate( 'D, d M Y H:i:s T' ),
					'Host'         => $signed_for,
				),
			),
			'https://' . $signed_for . '/wp-json/activitypub/1.0/inbox'
		);

		$headers         = $args['headers'];
		$headers['Host'] = $arrived_at;
		if ( null !== $original_host ) {
			$headers['X-Original-Host'] = $original_host;
		}

		$request = new \WP_REST_Request( 'POST', ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_body( $body );
		$request->set_headers( $headers );

		return $request;
	}

	/**
	 * Serve the signing user's public key for the remote actor lookup.
	 *
	 * @return callable The filter callback, so the caller can remove it again.
	 */
	private function mock_remote_key() {
		$keys = Actors::get_keypair( 1 );

		$callback = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'name'      => 'Admin',
				'url'       => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};

		\add_filter( 'activitypub_pre_http_get_remote_object', $callback );

		return $callback;
	}

	/**
	 * A signature made out to another host must not verify here.
	 *
	 * `host` is the only part of a Draft Cavage signature base that names this server, since
	 * `(request-target)` carries no scheme or host. `X-Original-Host` is client-supplied, so
	 * honouring an arbitrary value would let a signature issued for delivery elsewhere verify
	 * here whenever the path matches.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_rejects_a_foreign_original_host() {
		\update_option( 'activitypub_rfc9421_signature', '0' );
		$mock = $this->mock_remote_key();

		$request = $this->build_replayed_request( 'evil.example', 'example.org', 'evil.example' );
		$result  = Signature::verify_http_signature( $request );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
		\delete_option( 'activitypub_rfc9421_signature' );

		$this->assertWPError(
			$result,
			'A signature made out to another host must not verify, whatever X-Original-Host claims.'
		);
	}

	/**
	 * The WordPress address is not a host this site answers on for signatures.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_rejects_the_site_url_host() {
		\update_option( 'activitypub_rfc9421_signature', '0' );
		$mock = $this->mock_remote_key();

		$site_url = function () {
			return 'https://shared.example/site';
		};
		\add_filter( 'site_url', $site_url );

		$request = $this->build_replayed_request( 'shared.example', 'internal.local', 'shared.example' );
		$result  = Signature::verify_http_signature( $request );

		\remove_filter( 'site_url', $site_url );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
		\delete_option( 'activitypub_rfc9421_signature' );

		$this->assertWPError( $result, 'A signature made out to the WordPress address host must not verify.' );
	}

	/**
	 * A draft signature made out to another host must not verify when it arrives with that host.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_rejects_a_foreign_host() {
		\update_option( 'activitypub_rfc9421_signature', '0' );
		$mock = $this->mock_remote_key();

		$lookups = 0;
		$count   = function ( $pre ) use ( &$lookups ) {
			++$lookups;

			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $count, 5 );

		$request = $this->build_replayed_request( 'evil.example', 'evil.example' );
		$result  = Signature::verify_http_signature( $request );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $count, 5 );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
		\delete_option( 'activitypub_rfc9421_signature' );

		$this->assertWPError( $result, 'A signature made out to another host must not verify, whatever Host claims.' );
		$this->assertSame( 'invalid_signed_data', $result->get_error_code() );
		$this->assertSame( 0, $lookups, 'The key must not be looked up for a request made out to another host.' );
	}

	/**
	 * A host added through the filter is honoured as Host, for sites reached under another name.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_honours_the_filter_for_host() {
		\update_option( 'activitypub_rfc9421_signature', '0' );
		$mock = $this->mock_remote_key();

		$allow = function ( $hosts ) {
			$hosts[] = 'mapped.example';

			return $hosts;
		};
		\add_filter( 'activitypub_signature_original_hosts', $allow );

		$request = $this->build_replayed_request( 'mapped.example', 'mapped.example' );
		$result  = Signature::verify_http_signature( $request );

		\remove_filter( 'activitypub_signature_original_hosts', $allow );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
		\delete_option( 'activitypub_rfc9421_signature' );

		$this->assertNotWPError( $result, 'A host named by the filter has to be accepted as Host.' );
	}

	/**
	 * An RFC 9421 signature made out to another host must not verify when it arrives with that host.
	 *
	 * The host check runs before the signing key is looked up.
	 *
	 * @covers ::verify_http_signature
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify_signature_label
	 * @covers \Activitypub\Signature\Http_Message_Signature::get_component_values
	 */
	public function test_verify_http_signature_rfc9421_rejects_a_foreign_host() {
		\update_option( 'activitypub_rfc9421_signature', '1' );
		$keys = self::$test_keys['rsa']['2048'];

		$lookups = 0;
		$mock    = function () use ( $keys, &$lookups ) {
			++$lookups;

			return array(
				'id'        => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock );

		$args = \apply_filters(
			'http_request_args',
			array(
				'method'      => 'POST',
				'body'        => '{"type":"Create","actor":"https://example.org/author/admin"}',
				'headers'     => array(
					'Date' => \gmdate( 'D, d M Y H:i:s T' ),
					'Host' => 'evil.example',
				),
				'key_id'      => 'https://example.org/author/admin#main-key',
				'private_key' => \openssl_pkey_get_private( $keys['private_key'] ),
				'user_id'     => 1,
			),
			'https://evil.example/wp-json/activitypub/1.0/inbox'
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/wp-json/activitypub/1.0/inbox';
		$_SERVER['HTTP_HOST']      = 'evil.example';
		$_SERVER['HTTPS']          = 'on';

		$request = new \WP_REST_Request( 'POST', ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_body( $args['body'] );
		$request->set_headers( $args['headers'] );

		$result = Signature::verify_http_signature( $request );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
		\delete_option( 'activitypub_rfc9421_signature' );

		$this->assertWPError( $result, 'A signature made out to another host must not verify, whatever Host claims.' );
		$this->assertSame( 'activitypub_signature_host', $result->get_error_code() );
		$this->assertSame( 0, $lookups, 'The key must not be looked up for a request made out to another host.' );
	}

	/**
	 * An RFC 9421 signature covering the `host` field is bound to this site like `@authority`.
	 *
	 * Signed by hand because this class's own `sign()` covers `@target-uri` and `@authority`.
	 *
	 * @covers ::verify_http_signature
	 * @covers \Activitypub\Signature\Http_Message_Signature::get_component_values
	 */
	public function test_verify_http_signature_rfc9421_binds_the_host_field() {
		$keys = self::$test_keys['rsa']['2048'];

		$mock = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock );

		$verify = function ( $host ) use ( $keys ) {
			$params = \sprintf( '("@method" "host");created=%d;keyid="https://example.org/author/admin#main-key";alg="rsa-v1_5-sha256"', \time() );
			$base   = "\"@method\": POST\n\"host\": {$host}\n\"@signature-params\": {$params}";
			\openssl_sign( $base, $signature, \openssl_pkey_get_private( $keys['private_key'] ), \OPENSSL_ALGO_SHA256 );

			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_SERVER['REQUEST_URI']    = '/wp-json/activitypub/1.0/inbox';
			$_SERVER['HTTP_HOST']      = $host;

			$request = new \WP_REST_Request( 'POST', ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
			$request->set_headers(
				array(
					'Host'            => $host,
					'Signature-Input' => 'sig=' . $params,
					'Signature'       => 'sig=:' . \base64_encode( $signature ) . ':',
				)
			);

			return Signature::verify_http_signature( $request );
		};

		$foreign = $verify( 'evil.example' );
		$own     = $verify( 'example.org' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );

		$this->assertWPError( $foreign, 'A signature over a foreign host field must not verify.' );
		$this->assertSame( 'activitypub_signature_host', $foreign->get_error_code() );
		$this->assertNotWPError( $own, 'A signature over this site\'s host field still verifies.' );
	}

	/**
	 * Data provider for test_verify_http_signature_rfc9421_requires_covered_components.
	 *
	 * @return array[] Covered components, whether a body and a Content-Digest header are sent, the expected error code.
	 */
	public function covered_components_provider() {
		return array(
			'target and digest'       => array( array( '@method', 'host', 'content-digest' ), true, true, null ),
			'target without body'     => array( array( '@method', 'host' ), false, false, null ),
			'no target'               => array( array( '@method', 'content-digest' ), true, true, 'activitypub_signature_components' ),
			'body not covered'        => array( array( '@method', 'host' ), true, true, 'activitypub_signature_components' ),
			'covered digest not sent' => array( array( '@method', 'host', 'content-digest' ), true, false, 'missing_digest' ),
			'digest without body'     => array( array( '@method', 'host', 'content-digest' ), false, true, 'digest_mismatch' ),
			'target uri'              => array( array( '@method', '@target-uri', 'content-digest' ), true, true, null ),
			'authority'               => array( array( '@method', '@authority', 'content-digest' ), true, true, null ),
			'no target and no body'   => array( array( '@method' ), false, false, 'activitypub_signature_components' ),
		);
	}

	/**
	 * An RFC 9421 signature has to cover this site and, with a body, the body's digest.
	 *
	 * Signed by hand because this class's own `sign()` always covers both.
	 *
	 * @dataProvider covered_components_provider
	 * @covers ::verify_http_signature
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify_signature_label
	 * @covers \Activitypub\Signature\Http_Message_Signature::verify_content_digest
	 *
	 * @param string[]    $covered     Covered components.
	 * @param bool        $with_body   Whether the request carries a body.
	 * @param bool        $with_digest Whether the Content-Digest header is sent.
	 * @param string|null $error       The expected error code, null if the signature verifies.
	 */
	public function test_verify_http_signature_rfc9421_requires_covered_components( $covered, $with_body, $with_digest, $error ) {
		$keys = self::$test_keys['rsa']['2048'];

		$mock = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock );

		// The digest is always of the activity, so one sent without a body does not match.
		$activity = '{"type":"Create","actor":"https://example.org/author/admin"}';
		$body     = $with_body ? $activity : '';
		$digest   = $with_digest ? 'sha-256=:' . \base64_encode( \hash( 'sha256', $activity, true ) ) . ':' : '';
		$values   = array(
			'@method'        => 'POST',
			'@target-uri'    => 'https://example.org/wp-json/activitypub/1.0/inbox',
			'@authority'     => 'example.org',
			'host'           => 'example.org',
			'content-digest' => $digest,
		);

		$base = '';
		foreach ( $covered as $component ) {
			$base .= \sprintf( "\"%s\": %s\n", $component, $values[ $component ] );
		}

		$params = \sprintf( '("%s");created=%d;keyid="https://example.org/author/admin#main-key";alg="rsa-v1_5-sha256"', \implode( '" "', $covered ), \time() );
		\openssl_sign( $base . '"@signature-params": ' . $params, $signature, \openssl_pkey_get_private( $keys['private_key'] ), \OPENSSL_ALGO_SHA256 );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/wp-json/activitypub/1.0/inbox';
		$_SERVER['HTTP_HOST']      = 'example.org';
		$_SERVER['HTTPS']          = 'on';

		$headers = array(
			'Host'            => 'example.org',
			'Signature-Input' => 'sig=' . $params,
			'Signature'       => 'sig=:' . \base64_encode( $signature ) . ':',
		);
		if ( $with_digest ) {
			$headers['Content-Digest'] = $digest;
		}

		$request = new \WP_REST_Request( 'POST', ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_body( $body );
		$request->set_headers( $headers );

		$result = Signature::verify_http_signature( $request );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );

		if ( null === $error ) {
			$this->assertNotWPError( $result );
		} else {
			$this->assertWPError( $result );
			$this->assertContains( $error, $result->get_error_codes() );
		}
	}

	/**
	 * Data provider for test_verify_http_signature_draft_requires_signed_headers.
	 *
	 * @return array[] Signed headers, whether a body and a Digest header are sent, the expected error code.
	 */
	public function signed_headers_provider() {
		return array(
			'host and digest'        => array( array( '(request-target)', 'host', 'date', 'digest' ), true, true, null ),
			'host without body'      => array( array( '(request-target)', 'host', 'date' ), false, false, null ),
			'no host'                => array( array( '(request-target)', 'date', 'digest' ), true, true, 'activitypub_signature_components' ),
			'body not signed'        => array( array( '(request-target)', 'host', 'date' ), true, true, 'activitypub_signature_components' ),
			'signed digest not sent' => array( array( '(request-target)', 'host', 'date', 'digest' ), true, false, 'missing_digest' ),
			'digest without body'    => array( array( '(request-target)', 'host', 'date', 'digest' ), false, true, 'digest_mismatch' ),
		);
	}

	/**
	 * A draft signature has to sign the host and, with a body, the body's digest.
	 *
	 * Signed by hand because this class's own `sign()` always signs both.
	 *
	 * @dataProvider signed_headers_provider
	 * @covers ::verify_http_signature
	 * @covers \Activitypub\Signature\Http_Signature_Draft::verify
	 * @covers \Activitypub\Signature\Http_Signature_Draft::verify_content_digest
	 *
	 * @param string[]    $signed      Signed headers.
	 * @param bool        $with_body   Whether the request carries a body.
	 * @param bool        $with_digest Whether the Digest header is sent.
	 * @param string|null $error       The expected error code, null if the signature verifies.
	 */
	public function test_verify_http_signature_draft_requires_signed_headers( $signed, $with_body, $with_digest, $error ) {
		$keys = Actors::get_keypair( 1 );

		$mock = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock );

		// The digest is always of the activity, so one sent without a body does not match.
		$activity = '{"type":"Create","actor":"https://example.org/author/admin"}';
		$body     = $with_body ? $activity : '';
		$date     = \gmdate( 'D, d M Y H:i:s T' );
		$values   = array(
			'(request-target)' => 'post /wp-json/activitypub/1.0/inbox',
			'host'             => 'example.org',
			'date'             => $date,
			'digest'           => 'SHA-256=' . \base64_encode( \hash( 'sha256', $activity, true ) ),
		);

		// A header that is not sent is left out of the signed data.
		$lines = array();
		foreach ( $signed as $header ) {
			if ( 'digest' !== $header || $with_digest ) {
				$lines[] = \sprintf( '%s: %s', $header, $values[ $header ] );
			}
		}
		\openssl_sign( \implode( "\n", $lines ), $signature, $keys['private_key'], \OPENSSL_ALGO_SHA256 );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/wp-json/activitypub/1.0/inbox';
		$_SERVER['HTTP_HOST']      = 'example.org';

		$headers = array(
			'Host'      => 'example.org',
			'Date'      => $date,
			'Signature' => \sprintf(
				'keyId="https://example.org/author/admin#main-key",algorithm="rsa-sha256",headers="%s",signature="%s"',
				\implode( ' ', $signed ),
				\base64_encode( $signature )
			),
		);
		if ( $with_digest ) {
			$headers['Digest'] = $values['digest'];
		}

		$request = new \WP_REST_Request( 'POST', ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_body( $body );
		$request->set_headers( $headers );

		$result = Signature::verify_http_signature( $request );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );

		if ( null === $error ) {
			$this->assertNotWPError( $result );
		} else {
			$this->assertWPError( $result );
			$this->assertContains( $error, $result->get_error_codes() );
		}
	}

	/**
	 * Only the request headers are read from the server array.
	 *
	 * @covers ::format_server_request
	 */
	public function test_format_server_request_reads_only_headers() {
		$headers = Signature::format_server_request(
			array(
				'HTTP_HOST'      => 'example.org',
				'HTTP_SIGNATURE' => 'keyId="https://example.org/author/admin#main-key"',
				'CONTENT_TYPE'   => 'application/activity+json',
				'CONTENT_LENGTH' => '57',
				'REQUEST_METHOD' => 'POST',
				'REQUEST_URI'    => '/wp-json/activitypub/1.0/inbox',
				'DOCUMENT_ROOT'  => '/var/www/html',
				'SERVER_ADDR'    => '192.0.2.1',
				'PATH'           => '/usr/bin',
			)
		);

		$this->assertSame(
			array(
				'host'           => array( 'example.org' ),
				'signature'      => array( 'keyId="https://example.org/author/admin#main-key"' ),
				'content_type'   => array( 'application/activity+json' ),
				'content_length' => array( '57' ),
			),
			$headers
		);
	}

	/**
	 * The server array a request outside the REST API is verified with.
	 *
	 * @param string $body The request body.
	 *
	 * @return array The server array, without the signature headers.
	 */
	private function get_server_request( $body ) {
		return array(
			'HTTP_HOST'           => 'example.org',
			'HTTP_DATE'           => \gmdate( 'D, d M Y H:i:s T' ),
			'HTTP_DIGEST'         => 'SHA-256=' . \base64_encode( \hash( 'sha256', $body, true ) ),
			'HTTP_CONTENT_DIGEST' => 'sha-256=:' . \base64_encode( \hash( 'sha256', $body, true ) ) . ':',
			'CONTENT_TYPE'        => 'application/activity+json',
			'CONTENT_LENGTH'      => (string) \strlen( $body ),
			'REQUEST_METHOD'      => 'POST',
			'REQUEST_URI'         => '/wp-json/activitypub/1.0/inbox',
			'DOCUMENT_ROOT'       => '/var/www/html',
			'SERVER_ADDR'         => '192.0.2.1',
		);
	}

	/**
	 * Data provider for test_verify_http_signature_draft_server_request.
	 *
	 * @return array[] Signed headers, extra server values, whether the signature verifies, the server key of the signature.
	 */
	public function draft_server_request_provider() {
		return array(
			'request target, host and date' => array( array( '(request-target)', 'host', 'date' ), array(), true ),
			'digest and content headers'    => array( array( '(request-target)', 'host', 'date', 'digest', 'content-type', 'content-length' ), array(), true ),
			'host rewritten by a proxy'     => array(
				array( '(request-target)', 'host', 'date' ),
				array(
					'HTTP_HOST'            => 'internal.example',
					'HTTP_X_ORIGINAL_HOST' => 'example.org',
				),
				true,
			),
			'signature in authorization'    => array( array( '(request-target)', 'host', 'date' ), array(), true, 'REDIRECT_HTTP_AUTHORIZATION' ),
			'document root'                 => array( array( '(request-target)', 'host', 'date', 'document-root' ), array(), false ),
			'server address'                => array( array( '(request-target)', 'host', 'date', 'server-addr' ), array(), false ),
			'request target from a header'  => array(
				array( '(request-target)', 'host', 'date' ),
				array(
					'HTTP_REQUEST_METHOD' => 'GET',
					'HTTP_REQUEST_URI'    => '/other',
				),
				false,
			),
		);
	}

	/**
	 * A draft signature on a request outside the REST API covers only the request headers.
	 *
	 * @dataProvider draft_server_request_provider
	 * @covers ::verify_http_signature
	 * @covers ::format_server_request
	 *
	 * @param string[] $signed        Signed headers.
	 * @param array    $extra         Server values that come first, as client headers do, and replace the request's own.
	 * @param bool     $verifies      Whether the signature verifies.
	 * @param string   $signature_key The server key the signature is sent in.
	 */
	public function test_verify_http_signature_draft_server_request( $signed, $extra, $verifies, $signature_key = 'HTTP_SIGNATURE' ) {
		$keys = Actors::get_keypair( 1 );

		$mock = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock );

		$server = \array_merge( $extra, $this->get_server_request( '{"type":"Create","actor":"https://example.org/author/admin"}' ), $extra );
		$values = array(
			'(request-target)' => isset( $extra['HTTP_REQUEST_URI'] ) ? 'get /other' : 'post /wp-json/activitypub/1.0/inbox',
			'host'             => 'example.org',
			'date'             => $server['HTTP_DATE'],
			'digest'           => $server['HTTP_DIGEST'],
			'content-type'     => $server['CONTENT_TYPE'],
			'content-length'   => $server['CONTENT_LENGTH'],
			'document-root'    => $server['DOCUMENT_ROOT'],
			'server-addr'      => $server['SERVER_ADDR'],
		);

		$lines = array();
		foreach ( $signed as $header ) {
			$lines[] = \sprintf( '%s: %s', $header, $values[ $header ] );
		}
		\openssl_sign( \implode( "\n", $lines ), $signature, $keys['private_key'], \OPENSSL_ALGO_SHA256 );

		$server[ $signature_key ] = \sprintf(
			'keyId="https://example.org/author/admin#main-key",algorithm="rsa-sha256",headers="%s",signature="%s"',
			\implode( ' ', $signed ),
			\base64_encode( $signature )
		);

		$_SERVER['HTTP_HOST'] = 'example.org';

		$result = Signature::verify_http_signature( $server );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );

		if ( $verifies ) {
			$this->assertNotWPError( $result );
		} else {
			$this->assertWPError( $result );
		}
	}

	/**
	 * Data provider for test_verify_http_signature_rfc9421_server_request.
	 *
	 * @return array[] Covered components, whether the signature verifies.
	 */
	public function rfc9421_server_request_provider() {
		return array(
			'method, path and host'      => array( array( '@method', '@path', 'host' ), true ),
			'digest and content headers' => array( array( '@method', '@path', 'host', 'content-digest', 'content-type', 'content-length' ), true ),
			'document root'              => array( array( '@method', 'host', 'document-root' ), false ),
			'server address'             => array( array( '@method', 'host', 'server-addr' ), false ),
		);
	}

	/**
	 * An RFC 9421 signature on a request outside the REST API covers only the request headers.
	 *
	 * @dataProvider rfc9421_server_request_provider
	 * @covers ::verify_http_signature
	 * @covers ::format_server_request
	 *
	 * @param string[] $covered  Covered components.
	 * @param bool     $verifies Whether the signature verifies.
	 */
	public function test_verify_http_signature_rfc9421_server_request( $covered, $verifies ) {
		$keys = self::$test_keys['rsa']['2048'];

		$mock = function () use ( $keys ) {
			return array(
				'id'        => 'https://example.org/author/admin',
				'publicKey' => array(
					'id'           => 'https://example.org/author/admin#main-key',
					'owner'        => 'https://example.org/author/admin',
					'publicKeyPem' => $keys['public_key'],
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock );

		$server = $this->get_server_request( '{"type":"Create","actor":"https://example.org/author/admin"}' );
		$values = array(
			'@method'        => $server['REQUEST_METHOD'],
			'@path'          => $server['REQUEST_URI'],
			'host'           => $server['HTTP_HOST'],
			'content-digest' => $server['HTTP_CONTENT_DIGEST'],
			'content-type'   => $server['CONTENT_TYPE'],
			'content-length' => $server['CONTENT_LENGTH'],
			'document-root'  => $server['DOCUMENT_ROOT'],
			'server-addr'    => $server['SERVER_ADDR'],
		);

		$base = '';
		foreach ( $covered as $component ) {
			$base .= \sprintf( "\"%s\": %s\n", $component, $values[ $component ] );
		}

		$params = \sprintf( '("%s");created=%d;keyid="https://example.org/author/admin#main-key";alg="rsa-v1_5-sha256"', \implode( '" "', $covered ), \time() );
		\openssl_sign( $base . '"@signature-params": ' . $params, $signature, \openssl_pkey_get_private( $keys['private_key'] ), \OPENSSL_ALGO_SHA256 );

		$server['HTTP_SIGNATURE_INPUT'] = 'sig=' . $params;
		$server['HTTP_SIGNATURE']       = 'sig=:' . \base64_encode( $signature ) . ':';

		// The derived components are read from the request itself.
		$backup  = $_SERVER;
		$_SERVER = \array_merge( $_SERVER, $server );

		$result = Signature::verify_http_signature( $_SERVER );

		// The tear down only resets core's own keys; the content type would turn later requests into JSON requests.
		$_SERVER = $backup;

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );

		if ( $verifies ) {
			$this->assertNotWPError( $result );
		} else {
			$this->assertWPError( $result );
		}
	}

	/**
	 * RFC 9421: a signature made out to this site still verifies when a proxy rewrote Host.
	 *
	 * @covers ::verify_http_signature
	 * @covers \Activitypub\Signature\Http_Message_Signature::get_component_values
	 */
	public function test_verify_http_signature_rfc9421_accepts_our_own_original_host() {
		\update_option( 'activitypub_rfc9421_signature', '1' );
		$mock = $this->mock_remote_key();

		$own = \wp_parse_url( \home_url(), \PHP_URL_HOST );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/wp-json/activitypub/1.0/inbox';
		$_SERVER['HTTP_HOST']      = 'internal.local';
		$_SERVER['HTTPS']          = 'on';

		// The peer signed our public host; a proxy then rewrote `Host` to an internal name.
		$request = $this->build_replayed_request( $own, 'internal.local', $own );
		$result  = Signature::verify_http_signature( $request );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
		\delete_option( 'activitypub_rfc9421_signature' );

		$this->assertNotWPError( $result, 'A signature made out to this site must still verify when a proxy rewrote Host.' );
	}

	/**
	 * RFC 9421: a foreign X-Original-Host is ignored, so Host has to name this site.
	 *
	 * @covers ::verify_http_signature
	 * @covers \Activitypub\Signature\Http_Message_Signature::get_component_values
	 */
	public function test_verify_http_signature_rfc9421_rejects_a_foreign_original_host() {
		\update_option( 'activitypub_rfc9421_signature', '1' );
		$mock = $this->mock_remote_key();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/wp-json/activitypub/1.0/inbox';
		$_SERVER['HTTPS']          = 'on';

		// Arriving with our host, so the foreign header falls back to it and the signature no longer matches.
		$_SERVER['HTTP_HOST'] = 'example.org';
		$own_host             = Signature::verify_http_signature( $this->build_replayed_request( 'evil.example', 'example.org', 'evil.example' ) );

		// Arriving with an internal name, nothing names this site.
		$_SERVER['HTTP_HOST'] = 'internal.local';
		$internal             = Signature::verify_http_signature( $this->build_replayed_request( 'evil.example', 'internal.local', 'evil.example' ) );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
		\delete_option( 'activitypub_rfc9421_signature' );

		$this->assertWPError( $own_host, 'A signature made out to another host must not verify, whatever X-Original-Host claims.' );
		$this->assertWPError( $internal, 'A foreign X-Original-Host must not stand in for this site.' );
		$this->assertSame( 'activitypub_signature_host', $internal->get_error_code() );
	}

	/**
	 * The reverse-proxy case the header exists for keeps working.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_accepts_our_own_original_host() {
		\update_option( 'activitypub_rfc9421_signature', '0' );
		$mock = $this->mock_remote_key();

		$own = \wp_parse_url( \home_url(), \PHP_URL_HOST );

		// The peer signed our public host; a proxy then rewrote `Host` to an internal name.
		$request = $this->build_replayed_request( $own, 'internal.local', $own );
		$result  = Signature::verify_http_signature( $request );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
		\delete_option( 'activitypub_rfc9421_signature' );

		$this->assertNotWPError(
			$result,
			'A signature made out to this site must still verify when a proxy rewrote Host.'
		);
	}

	/**
	 * A host added through the filter is honoured, for proxies terminating on another name.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_honours_the_original_hosts_filter() {
		\update_option( 'activitypub_rfc9421_signature', '0' );
		$mock = $this->mock_remote_key();

		$allow = function () {
			return array( 'edge.example' );
		};
		\add_filter( 'activitypub_signature_original_hosts', $allow );

		$request = $this->build_replayed_request( 'edge.example', 'internal.local', 'edge.example' );
		$result  = Signature::verify_http_signature( $request );

		\remove_filter( 'activitypub_signature_original_hosts', $allow );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
		\delete_option( 'activitypub_rfc9421_signature' );

		$this->assertNotWPError( $result, 'A host named by the filter has to be accepted.' );
	}

	/**
	 * An authority carrying a port still matches the host this site answers on.
	 *
	 * `Host` and `X-Original-Host` carry an authority, so a peer addressing a site on a
	 * non-default port signs `example.org:8080` while `home_url()` yields the bare host.
	 * Comparing those two spellings directly would turn the proxy case this header exists
	 * for into a rejection. Signed by hand because this class's own `sign()` derives the
	 * host with `wp_parse_url()`, which drops the port.
	 *
	 * @covers ::verify_http_signature
	 */
	public function test_verify_http_signature_accepts_our_own_host_with_a_port() {
		\update_option( 'activitypub_rfc9421_signature', '0' );
		$mock = $this->mock_remote_key();

		$authority = \wp_parse_url( \home_url(), \PHP_URL_HOST ) . ':8080';
		$body      = '{"type":"Create","actor":"https://example.org/author/admin","object":{"type":"Note","content":"Test content."}}';
		$date      = \gmdate( 'D, d M Y H:i:s T' );
		$digest    = 'SHA-256=' . \base64_encode( \hash( 'sha256', $body, true ) );

		$signed_string = \implode(
			"\n",
			array(
				'(request-target): post /wp-json/activitypub/1.0/inbox',
				'host: ' . $authority,
				'date: ' . $date,
				'digest: ' . $digest,
			)
		);

		$signature = null;
		\openssl_sign( $signed_string, $signature, Actors::get_private_key( 1 ), \OPENSSL_ALGO_SHA256 );

		$request = new \WP_REST_Request( 'POST', ACTIVITYPUB_REST_NAMESPACE . '/inbox' );
		$request->set_body( $body );
		$request->set_headers(
			array(
				'Content-Type'    => 'application/activity+json',
				'Date'            => $date,
				'Digest'          => $digest,
				// A proxy rewrote `Host`; the authority the peer signed survives only here.
				'Host'            => 'internal.local',
				'X-Original-Host' => $authority,
				'Signature'       => \sprintf(
					'keyId="%s",algorithm="rsa-sha256",headers="(request-target) host date digest",signature="%s"',
					'https://example.org/author/admin#main-key',
					\base64_encode( $signature )
				),
			)
		);

		$result = Signature::verify_http_signature( $request );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
		\delete_option( 'activitypub_rfc9421_signature' );

		$this->assertNotWPError( $result, 'Our own host with a port has to be accepted.' );
	}
}
