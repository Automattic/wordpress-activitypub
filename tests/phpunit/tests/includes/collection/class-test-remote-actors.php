<?php
/**
 * Test file for Activitypub Remote Actors Collection.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Collection;

use Activitypub\Cache\Avatar;
use Activitypub\Collection\Followers;
use Activitypub\Collection\Remote_Actors;
use Activitypub\Http;
use Activitypub\Mention;
use Activitypub\Tests\Remote_Request_Stub;
use Activitypub\Tests\Uri_Test_Cases;

use function Activitypub\get_id_hash;

/**
 * Class Test_Remote_Actors
 *
 * @coversDefaultClass \Activitypub\Collection\Remote_Actors
 */
class Test_Remote_Actors extends \WP_UnitTestCase {
	use Remote_Request_Stub;
	use Uri_Test_Cases;

	/**
	 * Saving an actor must allow lookup by the original ID.
	 *
	 * @covers ::create
	 * @covers ::get_by_uri
	 * @dataProvider uri_provider
	 * @group uri-lookup
	 * @param string $uri Original actor ID.
	 */
	public function test_get_by_uri_with_special_characters( $uri ) {
		$post_id = Remote_Actors::create( $this->actor_for_uri( $uri ) );
		$this->assertIsInt( $post_id );
		$found = Remote_Actors::get_by_uri( $uri );
		$this->assertInstanceOf( 'WP_Post', $found );
		$this->assertSame( $post_id, $found->ID );
	}

	/**
	 * Bulk lookups must return the original IDs of saved actors.
	 *
	 * @covers ::get_existing_uris
	 * @dataProvider uri_provider
	 * @group uri-lookup
	 * @param string $uri Original actor ID.
	 */
	public function test_get_existing_uris_with_special_characters( $uri ) {
		$this->assertIsInt( Remote_Actors::create( $this->actor_for_uri( $uri ) ) );
		$this->assertSame( array( $uri => true ), Remote_Actors::get_existing_uris( array( $uri, 'https://example.com/absent' ) ) );
	}

	/**
	 * Repeated upserts must reuse the same actor for the original ID.
	 *
	 * @covers ::upsert
	 * @dataProvider uri_provider
	 * @group uri-lookup
	 * @param string $uri Original actor ID.
	 */
	public function test_upsert_with_special_characters( $uri ) {
		$actor  = $this->actor_for_uri( $uri );
		$first  = Remote_Actors::upsert( $actor );
		$second = Remote_Actors::upsert( $actor );
		$this->assertIsInt( $first );
		$this->assertIsInt( $second );
		$this->assertSame( $first, $second );
	}

	/**
	 * An actor is stored under its `id`, keys are case-sensitive.
	 *
	 * @covers ::upsert
	 */
	public function test_upsert_stores_the_actor_under_its_id() {
		$other   = Remote_Actors::upsert( $this->actor_for_uri( 'https://b.example/users/two' ) );
		$actor   = $this->actor_for_uri( 'https://a.example/users/one' );
		$post_id = Remote_Actors::upsert( \array_merge( $actor, array( 'Id' => 'https://b.example/users/two' ) ) );

		$this->assertIsInt( $post_id );
		$this->assertNotSame( $other, $post_id, 'Each actor keeps its own entry.' );
		$this->assertSame( 'https://a.example/users/one', \get_post_field( 'guid', $post_id, 'raw' ) );
	}

	/**
	 * An actor is still found after an update, which stores the guid in its `esc_url()` form.
	 *
	 * @covers ::get_by_uri
	 * @covers ::get_existing_uris
	 * @dataProvider uri_provider
	 * @group uri-lookup
	 * @param string $uri Original actor ID.
	 */
	public function test_lookup_after_update_with_special_characters( $uri ) {
		$actor   = $this->actor_for_uri( $uri );
		$post_id = Remote_Actors::create( $actor );
		Remote_Actors::update( $post_id, $actor );

		$found = Remote_Actors::get_by_uri( $uri );
		$this->assertInstanceOf( 'WP_Post', $found );
		$this->assertSame( $post_id, $found->ID );
		$this->assertSame( array( $uri => true ), Remote_Actors::get_existing_uris( array( $uri ) ) );
		$this->assertSame( $post_id, Remote_Actors::upsert( $actor ), 'A third write must not create a second actor.' );
	}

	/**
	 * Following a key or owner reference must not change the signing authority.
	 *
	 * @dataProvider redirected_key_reference_provider
	 * @covers ::get_public_key
	 *
	 * @param bool $owner_redirect Whether discovery starts with a standalone key.
	 * @param bool $same_host Whether the reference stays on the original host.
	 */
	public function test_get_public_key_redirected_reference( $owner_redirect, $same_host ) {
		$this->stub_remote_requests();
		$actor_url = 'https://example.com/actor';
		$key_url   = 'https://example.com/key';
		$host      = $same_host ? 'example.com' : 'example.org';
		$actor     = array(
			'id'        => $actor_url,
			'type'      => 'Person',
			'publicKey' => $key_url,
		);
		$key       = array(
			'id'           => $key_url,
			'owner'        => $actor_url,
			'publicKeyPem' => $this->x509_key,
		);

		if ( $owner_redirect ) {
			$actor['id']                   = 'https://' . $host . '/canonical-actor';
			$actor['publicKey']            = $key;
			$this->responses[ $key_url ]   = $key;
			$this->responses[ $actor_url ] = $this->redirected( $actor['id'], $actor );
			$key_id                        = $key_url;
		} else {
			$key['id']                     = 'https://' . $host . '/canonical-key';
			$this->responses[ $actor_url ] = $actor;
			$this->responses[ $key_url ]   = $this->redirected( $key['id'], $key );
			$key_id                        = $actor_url . '#main-key';
		}

		$result = Remote_Actors::get_public_key( $key_id );
		$this->unstub_remote_requests();

		if ( $same_host ) {
			$this->assertNotWPError( $result );
			$this->assertSame( $this->x509_key, \openssl_pkey_get_details( $result )['key'] );
		} else {
			$this->assertWPError( $result );
			$this->assertSame( 'activitypub_no_remote_key_found', $result->get_error_code() );
		}
	}

	/**
	 * The key's owner is the actor the key was taken from: stored, fetched, or a standalone key's owner.
	 *
	 * @covers ::get_public_key
	 */
	public function test_get_public_key_sets_owner() {
		$stored = 'https://example.com/users/stored';
		Remote_Actors::upsert(
			array(
				'id'                => $stored,
				'type'              => 'Person',
				'inbox'             => $stored . '/inbox',
				'preferredUsername' => 'stored',
				'publicKey'         => array(
					'id'           => $stored . '#main-key',
					'owner'        => $stored,
					'publicKeyPem' => $this->x509_key,
				),
			)
		);

		$this->stub_remote_requests();
		$fetched                                       = 'https://example.com/users/fetched';
		$this->responses[ $fetched ]                   = array(
			'id'        => $fetched,
			'type'      => 'Person',
			'publicKey' => array(
				'id'           => $fetched . '#main-key',
				'owner'        => $fetched,
				'publicKeyPem' => $this->x509_key,
			),
		);
		$this->responses['https://example.com/keys/1'] = array(
			'id'           => 'https://example.com/keys/1',
			'owner'        => $fetched,
			'publicKeyPem' => $this->x509_key,
		);

		$owners = array();
		foreach ( array( $stored . '#main-key', $fetched . '#main-key', 'https://example.com/keys/1' ) as $key_id ) {
			$owner = null;
			$this->assertNotWPError( Remote_Actors::get_public_key( $key_id, $owner ) );
			$owners[] = $owner;
		}
		$this->unstub_remote_requests();

		$this->assertSame( array( $stored, $fetched, $fetched ), $owners );
	}

	/**
	 * A keyId without a host cannot name the actor it belongs to, so it gets no key and no owner.
	 *
	 * @covers ::get_public_key
	 */
	public function test_get_public_key_rejects_a_key_id_without_host() {
		$actor = array(
			'id'        => 'https://attacker.example/users/mallory',
			'type'      => 'Person',
			'publicKey' => array(
				'id'           => 'https://attacker.example/users/mallory#main-key',
				'owner'        => 'https://attacker.example/users/mallory',
				'publicKeyPem' => $this->x509_key,
			),
		);
		$mock  = static function () use ( $actor ) {
			return $actor;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock );

		$owner  = null;
		$result = Remote_Actors::get_public_key( 'acct:mallory@attacker.example', $owner );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );

		$this->assertWPError( $result );
		$this->assertSame( 'activitypub_no_remote_key_found', $result->get_error_code() );
		$this->assertNull( $owner );
	}

	/**
	 * A stored actor whose key failed is refreshed from its host, at most once every few minutes.
	 *
	 * @covers ::refresh_public_key
	 */
	public function test_refresh_public_key() {
		global $wpdb;

		$id      = 'https://example.com/users/rotated';
		$actor   = array(
			'id'                => $id,
			'type'              => 'Person',
			'inbox'             => $id . '/inbox',
			'preferredUsername' => 'rotated',
			'publicKey'         => array(
				'id'           => $id . '#main-key',
				'owner'        => $id,
				'publicKeyPem' => $this->x509_key,
			),
		);
		$post_id = Remote_Actors::upsert( $actor );

		$fetches = 0;
		$served  = $actor;

		$served['publicKey']['publicKeyPem'] = $this->pkcs1_key;

		$mock = static function ( $pre, $url ) use ( &$fetches, &$served, $id ) {
			if ( $url !== $id ) {
				return $pre;
			}
			++$fetches;
			return $served;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $mock, 10, 2 );

		// Let the next refresh through, as if the throttle had expired.
		$expire = static function () use ( $id ) {
			\delete_transient( 'activitypub_key_refresh_' . \md5( $id ) );
		};

		// A new key is stored, and a second failing signature right after does not fetch again.
		$this->assertTrue( Remote_Actors::refresh_public_key( $id . '#main-key' ) );
		$this->assertFalse( Remote_Actors::refresh_public_key( $id . '#main-key' ) );
		$this->assertSame( 1, $fetches, 'A refreshed actor is not fetched again at once.' );
		$this->assertSame( $this->pkcs1_key, \json_decode( \get_post( $post_id )->post_content, true )['publicKey']['publicKeyPem'] );

		// The same document again is no change, and leaves the record's modified date to the scheduler.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2020-01-01 00:00:00' ), array( 'ID' => $post_id ) );
		\clean_post_cache( $post_id );
		$expire();
		$this->assertFalse( Remote_Actors::refresh_public_key( $id . '#main-key' ) );
		$this->assertSame( 2, $fetches );
		$this->assertSame( '2020-01-01 00:00:00', \get_post( $post_id )->post_modified_gmt, 'An unchanged document is not written.' );

		// A changed profile with the same key is stored.
		$served['name'] = 'Renamed';
		$expire();
		$this->assertTrue( Remote_Actors::refresh_public_key( $id . '#main-key' ) );
		$this->assertSame( 3, $fetches );
		$this->assertSame( 'Renamed', \json_decode( \get_post( $post_id )->post_content, true )['name'] );

		// A failed fetch changes nothing and is not retried at once.
		$served = new \WP_Error( 'activitypub_not_found', 'Not found' );
		$expire();
		$this->assertFalse( Remote_Actors::refresh_public_key( $id . '#main-key' ) );
		$this->assertFalse( Remote_Actors::refresh_public_key( $id . '#main-key' ) );
		$this->assertSame( 4, $fetches, 'A failed fetch is not retried at once.' );
		$this->assertSame( $this->pkcs1_key, \json_decode( \get_post( $post_id )->post_content, true )['publicKey']['publicKeyPem'] );

		// An actor that is not stored is left to the proxy cache.
		$this->assertFalse( Remote_Actors::refresh_public_key( 'https://example.com/users/unknown#main-key' ) );
		$this->assertSame( 4, $fetches );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock, 10 );
		$expire();
	}

	/**
	 * Key and owner reference redirects.
	 *
	 * @return array Test cases.
	 */
	public function redirected_key_reference_provider() {
		return array(
			'foreign owner' => array( true, false ),
			'owner alias'   => array( true, true ),
			'foreign key'   => array( false, false ),
			'key alias'     => array( false, true ),
		);
	}

	/**
	 * A key or actor without a string id cannot establish its signing authority.
	 *
	 * @dataProvider missing_key_identity_provider
	 * @covers ::get_public_key
	 *
	 * @param bool  $reference Whether the actor links to a separate key document.
	 * @param mixed $id The malformed identity.
	 */
	public function test_get_public_key_requires_resolved_identity( $reference, $id ) {
		$this->stub_remote_requests();
		$actor_url = 'https://example.com/actor';
		$key_url   = 'https://example.com/key';
		$key       = array(
			'id'           => $id,
			'owner'        => $actor_url,
			'publicKeyPem' => $this->x509_key,
		);
		$actor     = array(
			'id'        => $id,
			'type'      => 'Person',
			'publicKey' => $key,
		);
		if ( $reference ) {
			$actor['id']                 = $actor_url;
			$actor['publicKey']          = $key_url;
			$this->responses[ $key_url ] = $key;
		}
		$this->responses[ $actor_url ] = $actor;

		$result = Remote_Actors::get_public_key( $actor_url . '#main-key' );
		$this->unstub_remote_requests();
		$this->assertWPError( $result );
		$this->assertSame( 'activitypub_no_remote_key_found', $result->get_error_code() );
	}

	/**
	 * Documents with missing or malformed identities.
	 *
	 * @return array Test cases.
	 */
	public function missing_key_identity_provider() {
		return array(
			'missing actor id' => array( false, null ),
			'missing key id'   => array( true, null ),
			'array actor id'   => array( false, array( 'id' => 'https://example.com/actor' ) ),
			'array key id'     => array( true, array( 'id' => 'https://example.com/key' ) ),
		);
	}

	/**
	 * The public key in PKCS#1 format.
	 *
	 * @var string
	 */
	private $pkcs1_key = '-----BEGIN RSA PUBLIC KEY-----
MIIBCgKCAQEAtAVnFFbWG+6NBFKhMZdt59Gx2/vKxWxbxOAYyi/ypZ/9aDY6C/UB
Rei8SqnhKcKXQaiSwme/wpqgCdkrf53H85OioBitCEvKNA6uDxkCtcdgtQ3X55QD
XmatWd32ln6elRmKG45U9R386j82OHzff8Ju65QxGL1LlyCKQ/XFx/pgvblF3cGj
shk0dhNcyGAztODN5HFp9Qzf9d7+gi+xdKeGNhXBAulXoaDzx8FvLEXNfPJb3jUM
1Ug0STFsiICcf7VxmQow6N6d0+HtWxrdtjUBdXrPxz998Ns/cu9jjg06d+XV3TcS
U+AOldmGLJuB/AWV/+F9c9DlczqmnXqd1QIDAQAB
-----END RSA PUBLIC KEY-----
';

	/**
	 * The public key in X.509 format.
	 *
	 * @var string
	 */
	private $x509_key = '-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAtAVnFFbWG+6NBFKhMZdt
59Gx2/vKxWxbxOAYyi/ypZ/9aDY6C/UBRei8SqnhKcKXQaiSwme/wpqgCdkrf53H
85OioBitCEvKNA6uDxkCtcdgtQ3X55QDXmatWd32ln6elRmKG45U9R386j82OHzf
f8Ju65QxGL1LlyCKQ/XFx/pgvblF3cGjshk0dhNcyGAztODN5HFp9Qzf9d7+gi+x
dKeGNhXBAulXoaDzx8FvLEXNfPJb3jUM1Ug0STFsiICcf7VxmQow6N6d0+HtWxrd
tjUBdXrPxz998Ns/cu9jjg06d+XV3TcSU+AOldmGLJuB/AWV/+F9c9DlczqmnXqd
1QIDAQAB
-----END PUBLIC KEY-----
';

	/**
	 * The public key in EC format.
	 *
	 * @var string
	 */
	private $ec_key = '-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE/jw3kftaHGIB2OTKTYFUTTqyzDs0
eWKe+6k1Kh6HSrinXriBLbIhMPY9pQsvqkeT6wW975NDn7+8awb8kHRmIg==
-----END PUBLIC KEY-----';

	/**
	 * The public key in PKCS#8 format.
	 *
	 * @var string
	 */
	private $pkcs8_key = '-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAtAVnFFbWG+6NBFKhMZdt
59Gx2/vKxWxbxOAYyi/ypZ/9aDY6C/UBRei8SqnhKcKXQaiSwme/wpqgCdkrf53H
85OioBitCEvKNA6uDxkCtcdgtQ3X55QDXmatWd32ln6elRmKG45U9R386j82OHzf
f8Ju65QxGL1LlyCKQ/XFx/pgvblF3cGjshk0dhNcyGAztODN5HFp9Qzf9d7+gi+x
dKeGNhXBAulXoaDzx8FvLEXNfPJb3jUM1Ug0STFsiICcf7VxmQow6N6d0+HtWxrd
tjUBdXrPxz998Ns/cu9jjg06d+XV3TcSU+AOldmGLJuB/AWV/+F9c9DlczqmnXqd
1QIDAQAB
-----END PUBLIC KEY-----
';

	/**
	 * Test that search finds an actor by a URL with `&` after the actor was updated.
	 *
	 * @covers ::search
	 */
	public function test_search_matches_updated_uri() {
		$uri     = 'https://remote.example.com/actor/?id=1&type=person';
		$actor   = $this->actor_for_uri( $uri );
		$post_id = Remote_Actors::create( $actor );
		Remote_Actors::update( $post_id, $actor );

		$results = Remote_Actors::search( 'https://remote.example.com/actor/?id=1&type' );

		$this->assertCount( 1, $results );
		$this->assertSame( $post_id, $results[0]->ID );
		$this->assertCount( 0, Remote_Actors::search( 'foo://x' ), 'A query that is no URL must not match every actor.' );
	}

	/**
	 * Test that search finds an actor whose stored name is entity-escaped.
	 *
	 * @covers ::search
	 */
	public function test_search_matches_escaped_name() {
		Remote_Actors::create(
			array(
				'id'                => 'https://remote.example.com/actor/tom',
				'type'              => 'Person',
				'name'              => 'Tom & Jerry',
				'url'               => 'https://remote.example.com/actor/tom',
				'inbox'             => 'https://remote.example.com/actor/tom/inbox',
				'preferredUsername' => 'tom',
			)
		);

		$results = Remote_Actors::search( 'Tom & Jerry' );

		$this->assertCount( 1, $results );
	}

	/**
	 * Test the create() method for remote actors.
	 *
	 * @covers ::create
	 */
	public function test_create_actor() {
		$actor   = array(
			'id'                => 'https://remote.example.com/actor/jane-create',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/jane-create',
			'inbox'             => 'https://remote.example.com/actor/jane-create/inbox',
			'name'              => 'Jane',
			'preferredUsername' => 'jane',
			'endpoints'         => array(
				'sharedInbox' => 'https://remote.example.com/inbox',
			),
		);
		$post_id = Remote_Actors::create( $actor );
		$this->assertIsInt( $post_id );
		$this->assertGreaterThan( 0, $post_id );
		$post = \get_post( $post_id );
		$this->assertInstanceOf( '\WP_Post', $post );
		$this->assertEquals( 'https://remote.example.com/actor/jane-create', $post->guid );
	}

	/**
	 * Storage serialization must restore only the outbound filters that existed.
	 *
	 * @covers ::create
	 * @covers ::serialize_for_storage
	 */
	public function test_create_restores_registered_object_filters() {
		$callbacks = array(
			array( 'Activitypub\Mention', 'filter_activity_object' ),
			array( 'Activitypub\Hashtag', 'filter_activity_object' ),
			array( 'Activitypub\Link', 'filter_activity_object' ),
		);

		foreach ( $callbacks as $callback ) {
			$priority = \has_filter( 'activitypub_activity_object_array', $callback );
			if ( false !== $priority ) {
				\remove_filter( 'activitypub_activity_object_array', $callback, $priority );
			}
		}

		\add_filter( 'activitypub_activity_object_array', $callbacks[0], 42 );

		$post_id = Remote_Actors::create(
			array(
				'id'                => 'https://remote.example.com/actor/filter-restore',
				'type'              => 'Person',
				'inbox'             => 'https://remote.example.com/actor/filter-restore/inbox',
				'name'              => 'Filter Restore',
				'preferredUsername' => 'filter-restore',
			)
		);

		$this->assertIsInt( $post_id );
		$this->assertSame( 42, \has_filter( 'activitypub_activity_object_array', $callbacks[0] ) );
		$this->assertFalse( \has_filter( 'activitypub_activity_object_array', $callbacks[1] ) );
		$this->assertFalse( \has_filter( 'activitypub_activity_object_array', $callbacks[2] ) );
	}

	/**
	 * Non-actor objects must never be cached, even when they carry the fields the
	 * cache otherwise needs. The type guard lives at the persistence chokepoint so
	 * every caller is covered without its own check.
	 *
	 * @covers ::create
	 * @covers ::upsert
	 */
	public function test_does_not_cache_non_actor_objects() {
		$before = ( new \WP_Query() )->query(
			array(
				'post_type'   => Remote_Actors::POST_TYPE,
				'post_status' => 'any',
				'fields'      => 'ids',
				'nopaging'    => true,
			)
		);

		// A Note with an inbox: passes every other check, only the type guard rejects it.
		$note = array(
			'id'    => 'https://remote.example.com/objects/note-1',
			'type'  => 'Note',
			'inbox' => 'https://remote.example.com/inbox',
		);

		$created  = Remote_Actors::create( $note );
		$upserted = Remote_Actors::upsert( $note );

		$this->assertWPError( $created, 'create() must reject a non-actor object.' );
		$this->assertSame( 'activitypub_invalid_actor_data', $created->get_error_code() );
		$this->assertWPError( $upserted, 'upsert() must reject a non-actor object.' );

		$after = ( new \WP_Query() )->query(
			array(
				'post_type'   => Remote_Actors::POST_TYPE,
				'post_status' => 'any',
				'fields'      => 'ids',
				'nopaging'    => true,
			)
		);
		$this->assertCount( \count( $before ), $after, 'A non-actor object must not be cached.' );
	}

	/**
	 * Test the update() method for remote actors.
	 *
	 * @covers ::update
	 */
	public function test_update_actor() {
		$actor   = array(
			'id'                => 'https://remote.example.com/actor/jane-update',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/jane-update',
			'inbox'             => 'https://remote.example.com/actor/jane-update/inbox',
			'name'              => 'Jane',
			'preferredUsername' => 'jane',
			'endpoints'         => array(
				'sharedInbox' => 'https://remote.example.com/inbox',
			),
		);
		$post_id = Remote_Actors::create( $actor );
		$this->assertIsInt( $post_id );
		$updated_actor         = $actor;
		$updated_actor['name'] = 'Jane Doe';
		$update_result         = Remote_Actors::update( $post_id, $updated_actor );
		$this->assertEquals( $post_id, $update_result );
		$updated_post = \get_post( $post_id );
		$this->assertInstanceOf( '\WP_Post', $updated_post );
		$actor_obj = Remote_Actors::get_actor( $updated_post );
		$this->assertEquals( 'Jane Doe', $actor_obj->get_name() );
	}

	/**
	 * Actor persistence invalidates global and follower-specific inbox caches.
	 *
	 * @covers ::create
	 * @covers ::update
	 * @covers ::delete
	 * @covers ::get_inboxes
	 * @covers ::clear_inbox_caches
	 */
	public function test_actor_changes_invalidate_inbox_caches() {
		$actor = array(
			'id'                => 'https://remote.example.com/actor/cache-invalidation',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/cache-invalidation',
			'inbox'             => 'https://remote.example.com/actor/cache-invalidation/inbox',
			'name'              => 'Cache Invalidation',
			'preferredUsername' => 'cache-invalidation',
		);

		\wp_cache_delete( Remote_Actors::CACHE_KEY_INBOXES, 'activitypub' );
		$this->assertSame( array(), Remote_Actors::get_inboxes() );

		$post_id = Remote_Actors::create( $actor );
		$this->assertIsInt( $post_id );
		$this->assertSame( array( $actor['inbox'] ), Remote_Actors::get_inboxes() );

		$user_id = 42;
		\add_post_meta( $post_id, Followers::FOLLOWER_META_KEY, $user_id );
		$this->assertSame( array( $actor['inbox'] ), Followers::get_inboxes( $user_id ) );

		$actor['inbox'] = 'https://remote.example.com/actor/cache-invalidation/new-inbox';
		$this->assertSame( $post_id, Remote_Actors::update( $post_id, $actor ) );
		$this->assertSame( array( $actor['inbox'] ), Remote_Actors::get_inboxes() );
		$this->assertSame( array( $actor['inbox'] ), Followers::get_inboxes( $user_id ) );

		$this->assertInstanceOf( '\WP_Post', Remote_Actors::delete( $post_id ) );
		$this->assertSame( array(), Remote_Actors::get_inboxes() );
		$this->assertSame( array(), Followers::get_inboxes( $user_id ) );
	}

	/**
	 * The global inbox cache excludes unrelated and unpublished posts and caches an empty result.
	 *
	 * @covers ::get_inboxes
	 */
	public function test_get_inboxes_caches_empty_published_actor_query() {
		$non_actor = self::factory()->post->create();
		\add_post_meta( $non_actor, '_activitypub_inbox', 'https://remote.example.com/non-actor/inbox' );

		$draft_actor = self::factory()->post->create(
			array(
				'post_type'   => Remote_Actors::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		\add_post_meta( $draft_actor, '_activitypub_inbox', 'https://remote.example.com/draft/inbox' );

		\wp_cache_delete( Remote_Actors::CACHE_KEY_INBOXES, 'activitypub' );

		global $wpdb;
		$query_count = $wpdb->num_queries;

		$this->assertSame( array(), Remote_Actors::get_inboxes() );
		$this->assertSame( 1, $wpdb->num_queries - $query_count );

		$query_count = $wpdb->num_queries;

		$this->assertSame( array(), Remote_Actors::get_inboxes() );
		$this->assertSame( 0, $wpdb->num_queries - $query_count );
	}

	/**
	 * Test the delete (wp_delete_post) operation for remote actors.
	 *
	 * @covers ::delete
	 */
	public function test_delete_actor() {
		$actor   = array(
			'id'                => 'https://remote.example.com/actor/jane-delete',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/jane-delete',
			'inbox'             => 'https://remote.example.com/actor/jane-delete/inbox',
			'name'              => 'Jane',
			'preferredUsername' => 'jane',
			'endpoints'         => array(
				'sharedInbox' => 'https://remote.example.com/inbox',
			),
		);
		$post_id = Remote_Actors::create( $actor );
		$this->assertIsInt( $post_id );
		$delete_result = \wp_delete_post( $post_id, true );
		$this->assertInstanceOf( '\WP_Post', $delete_result );
		$deleted_post = \get_post( $post_id );
		$this->assertNull( $deleted_post );
	}

	/**
	 * Test fetch_by_uri.
	 *
	 * @covers ::fetch_by_uri
	 */
	public function test_fetch_by_uri() {
		// Create a remote actor.
		$actor = array(
			'id'                => 'https://remote.example.com/actor/bob',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/bob',
			'inbox'             => 'https://remote.example.com/actor/bob/inbox',
			'name'              => 'Bob',
			'preferredUsername' => 'bob',
			'endpoints'         => array(
				'sharedInbox' => 'https://remote.example.com/inbox',
			),
		);

		$id = Remote_Actors::create( $actor );
		$this->assertNotWPError( $id );

		// Test 1: Should find the actor locally.
		$post = Remote_Actors::fetch_by_uri( 'https://remote.example.com/actor/bob' );
		$this->assertInstanceOf( 'WP_Post', $post );
		$this->assertEquals( 'https://remote.example.com/actor/bob', $post->guid );
		$this->assertEquals( $id, $post->ID );

		// Test 2: Delete local post, mock remote fetch.
		\wp_delete_post( $id );

		$actor_callback_test2 = function ( $pre, $url_or_object ) use ( $actor ) {
			if ( $url_or_object === $actor['id'] ) {
				return $actor;
			}
			return $pre;
		};
		add_filter( 'activitypub_pre_http_get_remote_object', $actor_callback_test2, 10, 2 );

		$post = Remote_Actors::fetch_by_uri( 'https://remote.example.com/actor/bob' );
		$this->assertInstanceOf( 'WP_Post', $post );
		$this->assertEquals( 'https://remote.example.com/actor/bob', $post->guid );

		remove_filter( 'activitypub_pre_http_get_remote_object', $actor_callback_test2 );

		// Test 3: Should return WP_Error for empty URI.
		$empty_uri = Remote_Actors::fetch_by_uri( '' );
		$this->assertWPError( $empty_uri );

		// Test 4: Should return WP_Error when remote fetch fails.
		$actor_callback_test4 = function () {
			return new \WP_Error( 'http_request_failed', 'Request failed' );
		};
		add_filter( 'activitypub_pre_http_get_remote_object', $actor_callback_test4, 10, 2 );

		$failed_fetch = Remote_Actors::fetch_by_uri( 'https://nonexistent.example.com/actor/missing' );
		$this->assertWPError( $failed_fetch );

		remove_filter( 'activitypub_pre_http_get_remote_object', $actor_callback_test4 );

		// Test 5: Should return WP_Error when remote object is not an actor.
		$actor_callback_test5 = function () {
			return array(
				'id'      => 'https://remote.example.com/note/123',
				'type'    => 'Note',
				'content' => 'This is not an actor',
			);
		};
		add_filter( 'activitypub_pre_http_get_remote_object', $actor_callback_test5, 10, 2 );

		$not_actor = Remote_Actors::fetch_by_uri( 'https://remote.example.com/note/123' );
		$this->assertWPError( $not_actor );
		$this->assertEquals( 'activitypub_no_actor', $not_actor->get_error_code() );

		remove_filter( 'activitypub_pre_http_get_remote_object', $actor_callback_test5 );
	}

	/**
	 * Mock the HTTP layer to serve JSON documents per requested URL.
	 *
	 * Unlike the `activitypub_pre_http_get_remote_object` filter (a trusted
	 * in-process override), this mocks the actual network fetch, so the self-
	 * confirmation in Http::get_remote_object() runs. Pass $effective_url to
	 * simulate a redirect: every response then reports it as the URL it was
	 * served from.
	 *
	 * @param array  $documents     Map of requested URL => document array.
	 * @param string $effective_url Optional. URL every response was "served from".
	 * @return callable The registered filter callback (pass to remove_filter).
	 */
	private function mock_remote_documents( $documents, $effective_url = '' ) {
		$callback = function ( $pre, $args, $url ) use ( $documents, $effective_url ) {
			if ( ! \array_key_exists( $url, $documents ) ) {
				return $pre;
			}

			$response = array(
				'headers'  => array( 'content-type' => 'application/activity+json' ),
				'body'     => \wp_json_encode( $documents[ $url ] ),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
			);

			if ( $effective_url ) {
				$requests_response         = new \WpOrg\Requests\Response();
				$requests_response->url    = $effective_url;
				$response['http_response'] = new \WP_HTTP_Requests_Response( $requests_response );
			}

			return $response;
		};

		\add_filter( 'pre_http_request', $callback, 10, 3 );

		return $callback;
	}

	/**
	 * A document that claims another host's id must not overwrite that host's actor.
	 *
	 * Following Mastodon's `fetch_resource` pattern, when a fetched document declares
	 * a different id it is re-fetched from its own host and only that self-confirmed
	 * copy is trusted. So a document served elsewhere that claims the canonical id
	 * causes the canonical actor's genuine document to be re-fetched from its own
	 * server — the other document's key is discarded.
	 *
	 * @covers ::fetch_by_uri
	 */
	public function test_fetch_by_uri_cross_host_id_refetches_canonical_actor() {
		$canonical_id   = 'https://example.com/users/alice';
		$mismatched_url = 'https://example.org/mismatched';

		$remove = $this->mock_remote_documents(
			array(
				// The other host: claims the canonical id, serves a different key.
				$mismatched_url => array(
					'id'                => $canonical_id,
					'type'              => 'Person',
					'preferredUsername' => 'alice',
					'inbox'             => 'https://example.org/inbox',
					'publicKey'         => array( 'id' => $canonical_id . '#main-key', 'owner' => $canonical_id, 'publicKeyPem' => 'OTHER-KEY' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				),
				// The canonical host: serves the genuine key.
				$canonical_id   => array(
					'id'                => $canonical_id,
					'type'              => 'Person',
					'preferredUsername' => 'alice',
					'inbox'             => $canonical_id . '/inbox',
					'publicKey'         => array( 'id' => $canonical_id . '#main-key', 'owner' => $canonical_id, 'publicKeyPem' => 'CANONICAL-KEY' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				),
			)
		);

		$result = Remote_Actors::fetch_by_uri( $mismatched_url );

		remove_filter( 'pre_http_request', $remove );

		// The declared id was re-fetched from its own host; the genuine actor wins.
		$this->assertInstanceOf( 'WP_Post', $result );
		$this->assertEquals( $canonical_id, $result->guid );
		$data = \json_decode( $result->post_content, true );
		$this->assertSame( 'CANONICAL-KEY', $data['publicKey']['publicKeyPem'], 'The re-fetched canonical actor must win; the other key must be discarded.' );
	}

	/**
	 * An error reached via a cross-host redirect must not be cached under the
	 * requested URL's key: otherwise an open redirect could turn a transient failure
	 * into a repeatable federation outage (every later key/actor fetch
	 * would read back the cached error).
	 *
	 * @covers \Activitypub\Http::get
	 */
	public function test_get_does_not_cache_cross_host_redirected_error() {
		$canonical_url = 'https://example.com/users/alice';
		$other_host    = 'https://example.org/404';

		$filter = function ( $pre, $args, $url ) use ( $canonical_url, $other_host ) {
			if ( $url !== $canonical_url ) {
				return $pre;
			}

			$requests_response      = new \WpOrg\Requests\Response();
			$requests_response->url = $other_host;

			return array(
				'headers'       => array(),
				'body'          => 'Not Found',
				'response'      => array(
					'code'    => 404,
					'message' => 'Not Found',
				),
				'cookies'       => array(),
				'http_response' => new \WP_HTTP_Requests_Response( $requests_response ),
			);
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		$result = Http::get( $canonical_url );

		\remove_filter( 'pre_http_request', $filter );

		$this->assertWPError( $result );
		$this->assertFalse(
			\get_transient( Http::generate_cache_key( $canonical_url ) ),
			'A cross-host-redirected error must not be cached under the requested URL.'
		);
	}

	/**
	 * An open redirect on the requested host must not let a document from another
	 * host overwrite the actor cache. Self-confirmation compares the declared id
	 * against the URL the document was actually served from (post-redirect), so a
	 * bounce to JSON declaring the canonical id is rejected.
	 *
	 * @covers ::fetch_by_uri
	 */
	public function test_fetch_by_uri_rejects_redirected_document() {
		$canonical_id = 'https://example.com/users/alice';
		$other_host   = 'https://example.org/mismatched';

		// Every fetch is redirected to another host, which serves the canonical id.
		$remove = $this->mock_remote_documents(
			array(
				$canonical_id => array(
					'id'                => $canonical_id,
					'type'              => 'Person',
					'preferredUsername' => 'alice',
					'inbox'             => 'https://example.org/inbox',
					'publicKey'         => array( 'id' => $canonical_id . '#main-key', 'owner' => $canonical_id, 'publicKeyPem' => 'OTHER-KEY' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				),
			),
			$other_host
		);

		$result = Remote_Actors::fetch_by_uri( $canonical_id );

		remove_filter( 'pre_http_request', $remove );

		$this->assertWPError( $result, 'A redirected document declaring the requested id must be rejected.' );
		$this->assertWPError( Remote_Actors::get_by_uri( $canonical_id ), 'The canonical actor must not be cached from a redirected response.' );
	}

	/**
	 * A non-canonical URL (e.g. a WebFinger self-link) resolves to the actor's
	 * canonical id via a re-fetch and is cached under that id.
	 *
	 * @covers ::fetch_by_uri
	 */
	public function test_fetch_by_uri_resolves_non_canonical_url() {
		$fetch_url = 'https://example.com/@carol';
		$canonical = 'https://example.com/users/carol';

		$actor  = array(
			'id'                => $canonical,
			'type'              => 'Person',
			'preferredUsername' => 'carol',
			'inbox'             => $canonical . '/inbox',
		);
		$remove = $this->mock_remote_documents(
			array(
				$fetch_url => $actor,
				$canonical => $actor,
			)
		);

		$post = Remote_Actors::fetch_by_uri( $fetch_url );

		remove_filter( 'pre_http_request', $remove );

		$this->assertInstanceOf( 'WP_Post', $post, 'A non-canonical URL must resolve via re-fetch of the declared id.' );
		$this->assertEquals( $canonical, $post->guid, 'The actor is cached under its canonical id.' );
	}

	/**
	 * A declared id that does not self-confirm when re-fetched is rejected — the
	 * re-fetch happens once, with no further chasing (mirrors Mastodon's terminal).
	 *
	 * @covers ::fetch_by_uri
	 */
	public function test_fetch_by_uri_rejects_unconfirmed_id() {
		$fetch_url = 'https://example.org/a';
		$declared  = 'https://example.org/b';

		$remove = $this->mock_remote_documents(
			array(
				$fetch_url => array( 'id' => $declared, 'type' => 'Person', 'preferredUsername' => 'x', 'inbox' => $declared . '/inbox' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				// The re-fetch declares yet another id — it does not self-confirm.
				$declared  => array( 'id' => 'https://example.org/c', 'type' => 'Person', 'preferredUsername' => 'x', 'inbox' => 'https://example.org/c/inbox' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			)
		);

		$result = Remote_Actors::fetch_by_uri( $fetch_url );

		remove_filter( 'pre_http_request', $remove );

		$this->assertWPError( $result, 'A declared id that does not self-confirm on re-fetch must be rejected.' );
	}

	/**
	 * An actor fetched from its own canonical id is cached normally.
	 *
	 * @covers ::fetch_by_uri
	 */
	public function test_fetch_by_uri_accepts_canonical_id() {
		$actor_id = 'https://example.com/users/dave';

		$remove = $this->mock_remote_documents(
			array(
				$actor_id => array(
					'id'                => $actor_id,
					'type'              => 'Person',
					'preferredUsername' => 'dave',
					'inbox'             => $actor_id . '/inbox',
				),
			)
		);

		$post = Remote_Actors::fetch_by_uri( $actor_id );

		remove_filter( 'pre_http_request', $remove );

		$this->assertInstanceOf( 'WP_Post', $post, 'An actor fetched from its own id must resolve.' );
		$this->assertEquals( $actor_id, $post->guid );
	}

	/**
	 * Test fetch_by_various method.
	 *
	 * @covers ::fetch_by_various
	 */
	public function test_fetch_by_various() {
		// Test 1: Valid URL should call fetch_by_uri.
		$actor = array(
			'id'                => 'https://remote.example.com/actor/charlie',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/charlie',
			'inbox'             => 'https://remote.example.com/actor/charlie/inbox',
			'name'              => 'Charlie',
			'preferredUsername' => 'charlie',
			'endpoints'         => array(
				'sharedInbox' => 'https://remote.example.com/inbox',
			),
		);

		$webfinger_callback = function ( $preempt, $parsed_args, $url ) {
			if ( strpos( $url, '.well-known/webfinger' ) !== false ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'subject' => 'acct:charlie@remote.example.com',
							'links'   => array(
								array(
									'rel'  => 'self',
									'type' => 'application/activity+json',
									'href' => 'https://remote.example.com/actor/charlie',
								),
							),
						)
					),
				);
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $webfinger_callback, 10, 3 );

		$id = Remote_Actors::create( $actor );
		$this->assertNotWPError( $id );

		$post = Remote_Actors::fetch_by_various( 'https://remote.example.com/actor/charlie' );
		$this->assertInstanceOf( 'WP_Post', $post );
		$this->assertEquals( 'https://remote.example.com/actor/charlie', $post->guid );

		\wp_delete_post( $id );

		// Test 2: Acct identifier should call fetch_by_acct.
		$actor_callback = function ( $pre, $url_or_object ) use ( $actor ) {
			if ( $url_or_object === $actor['id'] ) {
				return $actor;
			}
			return $pre;
		};
		add_filter( 'activitypub_pre_http_get_remote_object', $actor_callback, 10, 2 );

		$post = Remote_Actors::fetch_by_various( 'charlie@remote.example.com' );
		$this->assertInstanceOf( 'WP_Post', $post );
		$this->assertEquals( 'https://remote.example.com/actor/charlie', $post->guid );

		// Verify acct meta was stored.
		$stored_acct = \get_post_meta( $post->ID, '_activitypub_acct', true );
		$this->assertEquals( 'charlie@remote.example.com', $stored_acct );

		remove_filter( 'pre_http_request', $webfinger_callback );
		remove_filter( 'activitypub_pre_http_get_remote_object', $actor_callback );
		\wp_delete_post( $post->ID );

		// Test 3: Invalid input returns WP_Error.
		$invalid = Remote_Actors::fetch_by_various( '' );
		$this->assertWPError( $invalid );

		// Test 4: URL without scheme.
		$no_scheme = Remote_Actors::fetch_by_various( 'example.com/actor/test' );
		$this->assertWPError( $no_scheme );

		// Test 5: Malformed acct.
		$malformed_acct = Remote_Actors::fetch_by_various( 'not-an-email-or-url' );
		$this->assertWPError( $malformed_acct );
	}

	/**
	 * Resolving an alias to a cached actor does not give that actor the alias as its stored handle.
	 *
	 * @covers ::fetch_by_acct
	 */
	public function test_fetch_by_acct_does_not_store_one_way_alias() {
		$id      = 'https://remote.example.org/users/alice';
		$post_id = Remote_Actors::create( $this->actor_for_uri( $id ) );
		$this->assertIsInt( $post_id );

		$this->stub_remote_requests();
		$this->responses['https://alias.example.org/.well-known/webfinger?resource=acct%3Aalias%40alias.example.org'] = array(
			'subject' => 'acct:alias@alias.example.org',
			'links'   => array(
				array(
					'rel'  => 'self',
					'type' => 'application/activity+json',
					'href' => $id,
				),
			),
		);
		$found = Remote_Actors::fetch_by_acct( 'alias@alias.example.org' );
		$this->unstub_remote_requests();

		$this->assertInstanceOf( \WP_Post::class, $found );
		$this->assertSame( $post_id, $found->ID );
		$this->assertSame( '', \get_post_meta( $post_id, '_activitypub_acct', true ) );
	}

	/**
	 * Test fetch_by_acct method.
	 *
	 * @covers ::fetch_by_acct
	 */
	public function test_fetch_by_acct() {
		// Test 1: Find existing actor by acct meta.
		$actor = array(
			'id'                => 'https://remote.example.com/actor/diana',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/diana',
			'inbox'             => 'https://remote.example.com/actor/diana/inbox',
			'name'              => 'Diana',
			'preferredUsername' => 'diana',
			'endpoints'         => array(
				'sharedInbox' => 'https://remote.example.com/inbox',
			),
		);

		$webfinger_callback2 = function ( $preempt, $parsed_args, $url ) {
			if ( strpos( $url, '.well-known/webfinger' ) !== false ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'subject' => 'acct:diana@remote.example.com',
							'links'   => array(
								array(
									'rel'  => 'self',
									'type' => 'application/activity+json',
									'href' => 'https://remote.example.com/actor/diana',
								),
							),
						)
					),
				);
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $webfinger_callback2, 10, 3 );

		$id = Remote_Actors::create( $actor );
		$this->assertNotWPError( $id );
		\update_post_meta( $id, '_activitypub_acct', 'diana@remote.example.com' );

		$post = Remote_Actors::fetch_by_acct( 'diana@remote.example.com' );
		$this->assertInstanceOf( 'WP_Post', $post );
		$this->assertEquals( $id, $post->ID );

		\wp_delete_post( $id );

		// Test 2: Webfinger resolution and remote fetch.

		$actor_callback2 = function ( $pre, $url_or_object ) use ( $actor ) {
			if ( $url_or_object === $actor['id'] ) {
				return $actor;
			}
			return $pre;
		};
		add_filter( 'activitypub_pre_http_get_remote_object', $actor_callback2, 10, 2 );

		$post = Remote_Actors::fetch_by_acct( 'diana@remote.example.com' );
		$this->assertInstanceOf( 'WP_Post', $post );
		$this->assertEquals( 'https://remote.example.com/actor/diana', $post->guid );

		// Verify acct meta was stored after remote fetch.
		$stored_acct = \get_post_meta( $post->ID, '_activitypub_acct', true );
		$this->assertEquals( 'diana@remote.example.com', $stored_acct );

		\wp_delete_post( $post->ID );
		remove_filter( 'pre_http_request', $webfinger_callback2 );
		remove_filter( 'activitypub_pre_http_get_remote_object', $actor_callback2 );

		// Test 3: Webfinger resolution failure.
		$webfinger_callback3 = function ( $preempt, $parsed_args, $url ) {
			if ( strpos( $url, '.well-known/webfinger' ) !== false ) {
				return array(
					'response' => array( 'code' => 404 ),
					'body'     => 'Not Found',
				);
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $webfinger_callback3, 10, 3 );

		$not_found = Remote_Actors::fetch_by_acct( 'notfound@example.com' );
		$this->assertWPError( $not_found );

		remove_filter( 'pre_http_request', $webfinger_callback3 );

		// Test 4: Invalid acct format.
		$invalid = Remote_Actors::fetch_by_acct( 'invalid-acct-format' );
		$this->assertWPError( $invalid );

		// Test 5: Empty acct.
		$empty = Remote_Actors::fetch_by_acct( '' );
		$this->assertWPError( $empty );

		// Test 6: Acct sanitization (with @acct: prefix).
		$webfinger_callback6 = function ( $preempt, $parsed_args, $url ) {
			if ( strpos( $url, '.well-known/webfinger' ) !== false ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'subject' => 'acct:diana@remote.example.com',
							'links'   => array(
								array(
									'rel'  => 'self',
									'type' => 'application/activity+json',
									'href' => 'https://remote.example.com/actor/diana',
								),
							),
						)
					),
				);
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $webfinger_callback6, 10, 3 );

		$actor_callback6 = function ( $pre, $url_or_object ) use ( $actor ) {
			if ( $url_or_object === $actor['id'] ) {
				return $actor;
			}
			return $pre;
		};
		add_filter( 'activitypub_pre_http_get_remote_object', $actor_callback6, 10, 2 );

		// Test with @acct: prefix - should be sanitized.
		$post = Remote_Actors::fetch_by_acct( '@acct:diana@remote.example.com' );
		$this->assertInstanceOf( 'WP_Post', $post );

		// Verify acct was properly sanitized and stored.
		$stored_acct = \get_post_meta( $post->ID, '_activitypub_acct', true );
		$this->assertEquals( 'diana@remote.example.com', $stored_acct );

		\wp_delete_post( $post->ID );
		remove_filter( 'pre_http_request', $webfinger_callback6 );
		remove_filter( 'activitypub_pre_http_get_remote_object', $actor_callback6 );

		// Test 7: Webfinger succeeds but remote fetch fails.
		$webfinger_callback7 = function ( $preempt, $parsed_args, $url ) {
			if ( strpos( $url, '.well-known/webfinger' ) !== false ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'subject' => 'acct:broken@remote.example.com',
							'links'   => array(
								array(
									'rel'  => 'self',
									'type' => 'application/activity+json',
									'href' => 'https://broken.example.com/actor/broken',
								),
							),
						)
					),
				);
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $webfinger_callback7, 10, 3 );

		$actor_callback7 = function () {
			return new \WP_Error( 'http_request_failed', 'Actor fetch failed' );
		};
		add_filter( 'activitypub_pre_http_get_remote_object', $actor_callback7, 10, 2 );

		$fetch_failed = Remote_Actors::fetch_by_acct( 'broken@remote.example.com' );
		$this->assertWPError( $fetch_failed );

		remove_filter( 'pre_http_request', $webfinger_callback7 );
		remove_filter( 'activitypub_pre_http_get_remote_object', $actor_callback7 );
	}

	/**
	 * An actor URI containing a quote must still be found.
	 *
	 * `$wpdb->prepare()` escapes the values it is given, so escaping them beforehand as well
	 * leaves the lookup key no longer matching what was stored.
	 *
	 * @covers ::get_by_uri
	 */
	public function test_get_by_uri_with_quote() {
		$uris = array(
			"https://remote.example.com/actor/o'brien",
			'https://remote.example.com/actor/say"hi',
			'https://remote.example.com/actor/a b',
		);

		foreach ( $uris as $actor_uri ) {
			$actor = array(
				'id'                => $actor_uri,
				'type'              => 'Person',
				'inbox'             => 'https://remote.example.com/inbox',
				'preferredUsername' => 'quoted',
			);

			$post_id = \Activitypub\Collection\Remote_Actors::upsert( $actor );
			$this->assertIsInt( $post_id );

			$found = \Activitypub\Collection\Remote_Actors::get_by_uri( $actor_uri );

			$this->assertInstanceOf( 'WP_Post', $found, "An actor URI must be found: $actor_uri" );
			$this->assertSame( $post_id, $found->ID );
		}
	}

	/**
	 * Test get_by_uri.
	 *
	 * @covers ::get_by_uri
	 */
	public function test_get_by_uri() {
		// Create a remote actor.
		$actor = array(
			'id'                => 'https://remote.example.com/actor/alice',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/alice',
			'inbox'             => 'https://remote.example.com/actor/alice/inbox',
			'name'              => 'Alice',
			'preferredUsername' => 'alice',
			'endpoints'         => array(
				'sharedInbox' => 'https://remote.example.com/inbox',
			),
		);

		$id = Remote_Actors::create( $actor );
		$this->assertNotWPError( $id );

		// Should find the actor by guid.
		$post = Remote_Actors::get_by_uri( 'https://remote.example.com/actor/alice' );
		$this->assertInstanceOf( 'WP_Post', $post );
		$this->assertEquals( 'https://remote.example.com/actor/alice', $post->guid );

		// Should return WP_Error for non-existent URI.
		$not_found = Remote_Actors::get_by_uri( 'https://remote.example.com/actor/doesnotexist' );
		$this->assertWPError( $not_found );

		// Should return WP_Error for empty URI.
		$empty = Remote_Actors::get_by_uri( '' );
		$this->assertWPError( $empty );
	}

	/**
	 * Test get_existing_uris returns the cached subset of input URIs.
	 *
	 * @covers ::get_existing_uris
	 */
	public function test_get_existing_uris() {
		$alice = array(
			'id'                => 'https://remote.example.com/actor/alice-batch',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/alice-batch',
			'inbox'             => 'https://remote.example.com/actor/alice-batch/inbox',
			'name'              => 'Alice',
			'preferredUsername' => 'alice-batch',
		);
		$bob   = array(
			'id'                => 'https://remote.example.com/actor/bob-batch',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/bob-batch',
			'inbox'             => 'https://remote.example.com/actor/bob-batch/inbox',
			'name'              => 'Bob',
			'preferredUsername' => 'bob-batch',
		);
		$this->assertNotWPError( Remote_Actors::create( $alice ) );
		$this->assertNotWPError( Remote_Actors::create( $bob ) );

		$result = Remote_Actors::get_existing_uris(
			array(
				$alice['id'],
				$bob['id'],
				'https://nowhere.example/never-cached',
			)
		);

		$this->assertSame(
			array(
				$alice['id'] => true,
				$bob['id']   => true,
			),
			$result
		);
	}

	/**
	 * Test get_existing_uris returns an empty array when given no input.
	 *
	 * @covers ::get_existing_uris
	 */
	public function test_get_existing_uris_empty_input() {
		$this->assertSame( array(), Remote_Actors::get_existing_uris( array() ) );
	}

	/**
	 * Tests clear_errors.
	 *
	 * @covers ::clear_errors
	 */
	public function test_clear_errors() {
		$actor = array(
			'id'                => 'https://example.com/author/jon',
			'type'              => 'Person',
			'url'               => 'https://example.com/author/jon',
			'inbox'             => 'https://example.com/author/jon/inbox',
			'name'              => 'jon',
			'preferredUsername' => 'jon',
			'endpoints'         => array(
				'sharedInbox' => 'https://example.com/inbox',
			),
		);

		$id = Remote_Actors::upsert( $actor );
		$this->assertNotWPError( $id );

		// Add some errors.
		Remote_Actors::add_error( $id, 'Test error 1' );
		Remote_Actors::add_error( $id, 'Test error 2' );

		// Verify errors were added.
		$errors = \get_post_meta( $id, '_activitypub_errors', false );
		$this->assertCount( 2, $errors );

		// Clear errors.
		$cleared = Remote_Actors::clear_errors( $id );
		$this->assertTrue( $cleared );

		// Verify errors were cleared.
		$errors = \get_post_meta( $id, '_activitypub_errors', false );
		$this->assertEmpty( $errors );
	}

	/**
	 * Tests clear_errors with no errors.
	 *
	 * @covers ::clear_errors
	 */
	public function test_clear_errors_no_errors() {
		$actor = array(
			'type'              => 'Person',
			'id'                => 'https://example.com/author/jon',
			'url'               => 'https://example.com/author/jon',
			'inbox'             => 'https://example.com/author/jon/inbox',
			'name'              => 'jon',
			'preferredUsername' => 'jon',
		);

		$id = Remote_Actors::upsert( $actor );
		$this->assertNotWPError( $id );

		// Clear errors when none exist.
		$cleared = Remote_Actors::clear_errors( $id );
		$this->assertFalse( $cleared );

		// Verify no errors exist.
		$errors = \get_post_meta( $id, '_activitypub_errors', false );
		$this->assertEmpty( $errors );
	}

	/**
	 * Tests clear_errors with invalid follower ID.
	 *
	 * @covers ::clear_errors
	 */
	public function test_clear_errors_invalid_id() {
		// Try to clear errors for non-existent follower.
		$cleared = Remote_Actors::clear_errors( 99999 );
		$this->assertFalse( $cleared );
	}

	/**
	 * Tests get_outdated.
	 *
	 * @covers ::get_outdated
	 */
	public function test_get_outdated() {
		$uris = array( 'https://example.com/author/jon', 'https://example.org/author/doe', 'http://sally.example.org' );
		$ids  = array();

		foreach ( $uris as $uri ) {
			$ids[ $uri ] = Remote_Actors::upsert(
				array(
					'type'              => 'Person',
					'id'                => $uri,
					'inbox'             => $uri . '/inbox',
					'preferredUsername' => 'user',
				)
			);
		}

		// Age one actor well beyond the default one-day window.
		global $wpdb;
		$modified = \gmdate( 'Y-m-d H:i:s', \time() - 9 * DAY_IN_SECONDS );
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"UPDATE $wpdb->posts SET post_modified = %s, post_modified_gmt = %s WHERE ID = %d",
				array( $modified, $modified, $ids['https://example.com/author/jon'] )
			)
		);
		\clean_post_cache( $ids['https://example.com/author/jon'] );

		$outdated = Remote_Actors::get_outdated();
		$this->assertCount( 1, $outdated );
		$this->assertEquals( 'https://example.com/author/jon', $outdated[0]->guid );
	}

	/**
	 * Tests get_faulty.
	 *
	 * @covers ::get_faulty
	 */
	public function test_get_faulty() {
		$uris = array( 'https://example.com/author/jon', 'https://example.org/author/doe', 'http://sally.example.org' );
		$ids  = array();

		foreach ( $uris as $uri ) {
			$ids[ $uri ] = Remote_Actors::upsert(
				array(
					'type'              => 'Person',
					'id'                => $uri,
					'inbox'             => $uri . '/inbox',
					'preferredUsername' => 'user',
				)
			);
		}

		$faulty_id = $ids['http://sally.example.org'];
		for ( $i = 1; $i <= 15; $i++ ) {
			Remote_Actors::add_error( $faulty_id, 'error ' . $i );
		}

		$faulty = Remote_Actors::get_faulty();
		$this->assertCount( 1, $faulty );
		$this->assertEquals( 'http://sally.example.org', $faulty[0]->guid );

		// Clearing the errors removes it from the faulty set.
		Remote_Actors::clear_errors( $faulty_id );
		$this->assertCount( 0, Remote_Actors::get_faulty() );
	}

	/**
	 * Test handling of different public key formats.
	 *
	 * @covers ::get_public_key
	 */
	public function test_key_format_handling() {
		$expected = '-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAtAVnFFbWG+6NBFKhMZdt
59Gx2/vKxWxbxOAYyi/ypZ/9aDY6C/UBRei8SqnhKcKXQaiSwme/wpqgCdkrf53H
85OioBitCEvKNA6uDxkCtcdgtQ3X55QDXmatWd32ln6elRmKG45U9R386j82OHzf
f8Ju65QxGL1LlyCKQ/XFx/pgvblF3cGjshk0dhNcyGAztODN5HFp9Qzf9d7+gi+x
dKeGNhXBAulXoaDzx8FvLEXNfPJb3jUM1Ug0STFsiICcf7VxmQow6N6d0+HtWxrd
tjUBdXrPxz998Ns/cu9jjg06d+XV3TcSU+AOldmGLJuB/AWV/+F9c9DlczqmnXqd
1QIDAQAB
-----END PUBLIC KEY-----
';

		\add_filter( 'activitypub_pre_http_get_remote_object', array( $this, 'pre_http_get_remote_object' ), 10, 2 );

		// X.509 key should remain unchanged.
		$result       = Remote_Actors::get_public_key( 'https://example.com/author/x509' );
		$key_resource = \openssl_pkey_get_details( $result );
		$this->assertNotFalse( $key_resource );
		$this->assertSame( $this->x509_key, $key_resource['key'] );

		// PKCS#1 key should be converted to X.509 format.
		$result       = Remote_Actors::get_public_key( 'https://example.com/author/pkcs1' );
		$key_resource = \openssl_pkey_get_details( $result );
		$this->assertNotFalse( $key_resource );
		$this->assertSame( $expected, $key_resource['key'] );

		// EC key should be handled correctly.
		$result       = Remote_Actors::get_public_key( 'https://example.com/author/ec' );
		$key_resource = \openssl_pkey_get_details( $result );
		$this->assertNotFalse( $key_resource );

		// PKCS#8 key should be handled correctly.
		$result       = Remote_Actors::get_public_key( 'https://example.com/author/pkcs8' );
		$key_resource = \openssl_pkey_get_details( $result );
		$this->assertNotFalse( $key_resource );

		// Test with invalid key.
		$result = Remote_Actors::get_public_key( 'https://example.com/author/invalid' );
		$this->assertWPError( $result );

		// Test GoToSocial-style /main-key path suffix is stripped correctly.
		$result       = Remote_Actors::get_public_key( 'https://example.com/author/x509/main-key' );
		$key_resource = \openssl_pkey_get_details( $result );
		$this->assertSame( $this->x509_key, $key_resource['key'] );

		\remove_filter( 'activitypub_pre_http_get_remote_object', array( $this, 'pre_http_get_remote_object' ) );
	}

	/**
	 * Test the get_acct method.
	 *
	 * @covers ::get_acct
	 */
	public function test_get_acct_guess_is_not_stored() {
		$actor   = array(
			'id'                => 'https://remote.example.com/actors/alice',
			'type'              => 'Person',
			'inbox'             => 'https://remote.example.com/actors/alice/inbox',
			'preferredUsername' => 'alice',
			'webfinger'         => 'claimed@elsewhere.example',
		);
		$post_id = Remote_Actors::create( $actor );

		$this->assertIsInt( $post_id );
		$this->assertSame( 'alice@remote.example.com', Remote_Actors::get_acct( $post_id ) );
		$this->assertSame( 'alice@remote.example.com', Remote_Actors::get_actor( $post_id )->get_webfinger() );
		$this->assertSame( '', \get_post_meta( $post_id, '_activitypub_acct', true ) );
	}

	/**
	 * Test the get_acct method.
	 *
	 * @covers ::get_acct
	 */
	public function test_get_acct() {
		// Test 1: Return cached acct from post meta.
		$actor   = array(
			'id'                => 'https://remote.example.com/actor/cached-user',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/cached-user',
			'inbox'             => 'https://remote.example.com/actor/cached-user/inbox',
			'name'              => 'Cached User',
			'preferredUsername' => 'cached',
		);
		$post_id = Remote_Actors::create( $actor );
		\update_post_meta( $post_id, '_activitypub_acct', 'cached@example.com' );

		$result = Remote_Actors::get_acct( $post_id );
		$this->assertEquals( 'cached@example.com', $result );

		// Test 2: Return empty string for non-existent post.
		$result = Remote_Actors::get_acct( 99999 );
		$this->assertEquals( '', $result );
	}

	/**
	 * A summary is sanitized before it is slashed for storage.
	 *
	 * Inside a tag, wp_kses() un-escapes the double quote of a slashed value, so slashing first
	 * stores something other than the sanitized summary. What wp_kses() makes of the markup differs
	 * between WordPress versions, so the expectation is derived rather than written out.
	 *
	 * @covers ::create
	 */
	public function test_create_actor_slashes_the_summary_after_sanitizing() {
		$summary = '<a href="https://example.com/?q=\"x\"">y</a>';
		$actor   = array(
			'id'                => 'https://remote.example.com/actor/slashes',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/slashes',
			'inbox'             => 'https://remote.example.com/actor/slashes/inbox',
			'name'              => 'Slashes',
			'preferredUsername' => 'slashes',
			'summary'           => $summary,
		);

		$post_id = Remote_Actors::create( $actor );
		$this->assertIsInt( $post_id );

		$this->assertSame( \wp_kses( $summary, 'user_description' ), \get_post( $post_id )->post_excerpt );
	}

	/**
	 * Test that saving a remote actor with a self-mention doesn't cause infinite recursion.
	 *
	 * @covers ::create
	 * @covers ::prepare_custom_post_type
	 */
	public function test_create_actor_with_self_mention_no_recursion() {
		// Ensure the Mention filter is active to test for recursion.
		Mention::init();

		// Create an actor with a self-mention in their summary.
		$actor = array(
			'id'                => 'https://remote.example.com/actor/self-mention',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/self-mention',
			'inbox'             => 'https://remote.example.com/actor/self-mention/inbox',
			'name'              => 'Self Mention User',
			'preferredUsername' => 'selfmention',
			'summary'           => 'Hello, I am @selfmention@remote.example.com and I like to mention myself!',
			'endpoints'         => array(
				'sharedInbox' => 'https://remote.example.com/inbox',
			),
		);

		// Mock webfinger to resolve the mention.
		$webfinger_callback = function ( $preempt, $parsed_args, $url ) {
			if ( strpos( $url, '.well-known/webfinger' ) !== false ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'subject' => 'acct:selfmention@remote.example.com',
							'links'   => array(
								array(
									'rel'  => 'self',
									'type' => 'application/activity+json',
									'href' => 'https://remote.example.com/actor/self-mention',
								),
							),
						)
					),
				);
			}

			return $preempt;
		};
		\add_filter( 'pre_http_request', $webfinger_callback, 10, 3 );

		// Mock remote actor fetch to return the same actor (creating potential recursion).
		$actor_fetch_callback = function ( $pre, $url_or_object ) use ( $actor ) {
			if ( $url_or_object === $actor['id'] ) {
				return $actor;
			}

			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $actor_fetch_callback, 10, 2 );

		// This should not cause infinite recursion.
		$post_id = Remote_Actors::create( $actor );

		$this->assertIsInt( $post_id );
		$this->assertGreaterThan( 0, $post_id );

		$post = \get_post( $post_id );
		$this->assertInstanceOf( '\WP_Post', $post );
		$this->assertEquals( 'https://remote.example.com/actor/self-mention', $post->guid );

		// Verify the summary was stored correctly (without being processed for mentions).
		$this->assertStringContainsString( '@selfmention@remote.example.com', $post->post_excerpt );

		// Clean up - remove only the specific filters we added.
		\remove_filter( 'pre_http_request', $webfinger_callback );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $actor_fetch_callback );
		\remove_filter( 'activitypub_activity_object_array', array( 'Activitypub\Mention', 'filter_activity_object' ), 99 );
		\remove_filter( 'activitypub_activity_object_array', array( 'Activitypub\Hashtag', 'filter_activity_object' ), 99 );
		\remove_filter( 'activitypub_activity_object_array', array( 'Activitypub\Link', 'filter_activity_object' ), 99 );
	}

	/**
	 * Test that saving a remote actor with mentions of other actors doesn't cause recursion.
	 *
	 * @covers ::create
	 * @covers ::prepare_custom_post_type
	 */
	public function test_create_actor_with_cross_mentions_no_recursion() {
		// Ensure the Mention filter is active to test for recursion.
		Mention::init();

		// Create two actors that mention each other in their bios.
		$actor_a = array(
			'id'                => 'https://remote.example.com/actor/alice-cross',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/alice-cross',
			'inbox'             => 'https://remote.example.com/actor/alice-cross/inbox',
			'name'              => 'Alice',
			'preferredUsername' => 'alice',
			'summary'           => 'Best friends with @bob@remote.example.com',
			'endpoints'         => array(
				'sharedInbox' => 'https://remote.example.com/inbox',
			),
		);

		$actor_b = array(
			'id'                => 'https://remote.example.com/actor/bob-cross',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/bob-cross',
			'inbox'             => 'https://remote.example.com/actor/bob-cross/inbox',
			'name'              => 'Bob',
			'preferredUsername' => 'bob',
			'summary'           => 'Best friends with @alice@remote.example.com',
			'endpoints'         => array(
				'sharedInbox' => 'https://remote.example.com/inbox',
			),
		);

		// Mock webfinger to resolve the mentions.
		$webfinger_callback = function ( $preempt, $parsed_args, $url ) {
			if ( strpos( $url, '.well-known/webfinger' ) !== false ) {
				if ( strpos( $url, 'bob@remote.example.com' ) !== false ) {
					return array(
						'response' => array( 'code' => 200 ),
						'body'     => wp_json_encode(
							array(
								'subject' => 'acct:bob@remote.example.com',
								'links'   => array(
									array(
										'rel'  => 'self',
										'type' => 'application/activity+json',
										'href' => 'https://remote.example.com/actor/bob-cross',
									),
								),
							)
						),
					);
				} elseif ( strpos( $url, 'alice@remote.example.com' ) !== false ) {
					return array(
						'response' => array( 'code' => 200 ),
						'body'     => wp_json_encode(
							array(
								'subject' => 'acct:alice@remote.example.com',
								'links'   => array(
									array(
										'rel'  => 'self',
										'type' => 'application/activity+json',
										'href' => 'https://remote.example.com/actor/alice-cross',
									),
								),
							)
						),
					);
				}
			}

			return $preempt;
		};
		\add_filter( 'pre_http_request', $webfinger_callback, 10, 3 );

		// Mock the remote fetch to return the cross-mentioned actors.
		$actor_fetch_callback = function ( $pre, $url_or_object ) use ( $actor_a, $actor_b ) {
			if ( $url_or_object === $actor_a['id'] ) {
				return $actor_a;
			}
			if ( $url_or_object === $actor_b['id'] ) {
				return $actor_b;
			}

			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $actor_fetch_callback, 10, 2 );

		// This should not cause infinite recursion when creating both actors.
		$post_id_a = Remote_Actors::create( $actor_a );
		$this->assertIsInt( $post_id_a );

		$post_id_b = Remote_Actors::create( $actor_b );
		$this->assertIsInt( $post_id_b );

		// Verify both were created successfully.
		$this->assertGreaterThan( 0, $post_id_a );
		$this->assertGreaterThan( 0, $post_id_b );

		// Clean up - remove only the specific filters we added.
		\remove_filter( 'pre_http_request', $webfinger_callback );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $actor_fetch_callback );
		\remove_filter( 'activitypub_activity_object_array', array( 'Activitypub\Mention', 'filter_activity_object' ), 99 );
		\remove_filter( 'activitypub_activity_object_array', array( 'Activitypub\Hashtag', 'filter_activity_object' ), 99 );
		\remove_filter( 'activitypub_activity_object_array', array( 'Activitypub\Link', 'filter_activity_object' ), 99 );
	}

	/**
	 * Pre get remote metadata by actor.
	 *
	 * @param mixed  $value The value.
	 * @param string $url   The URL.
	 * @return array|\WP_Error
	 */
	public function pre_get_remote_metadata_by_actor( $value, $url ) {
		if ( 'https://example.com/author/invalid' === $url ) {
			return array(
				'id'        => 'https://example.com/author/invalid',
				'name'      => 'Test Actor',
				'url'       => 'https://example.com/author/invalid',
				'publicKey' => array(
					'id'           => 'https://example.com/author#main-key',
					'owner'        => 'https://example.com/author',
					'publicKeyPem' => 'INVALID KEY DATA',
				),
			);
		}

		return new \WP_Error( 'invalid_url', $url );
	}

	/**
	 * Test get_public_key with a standalone key object that has an owner.
	 *
	 * When key_id URL returns a CryptographicKey object (no publicKey, has owner),
	 * get_public_key should follow the owner to get the actor.
	 *
	 * @covers ::get_public_key
	 * @group activitypub
	 */
	public function test_get_public_key_standalone_key_follows_owner() {
		$mock = function ( $pre, $url ) {
			// Standalone key object.
			if ( 'https://example.com/user/publickey' === $url ) {
				return array(
					'id'           => 'https://example.com/user/publickey',
					'type'         => 'CryptographicKey',
					'owner'        => 'https://example.com/user',
					'publicKeyPem' => $this->x509_key,
				);
			}

			// Owner actor with nested publicKey.
			if ( 'https://example.com/user' === $url ) {
				return array(
					'id'        => 'https://example.com/user',
					'type'      => 'Person',
					'publicKey' => array(
						'id'           => 'https://example.com/user#main-key',
						'owner'        => 'https://example.com/user',
						'publicKeyPem' => $this->x509_key,
					),
				);
			}

			return $pre;
		};

		\add_filter( 'activitypub_pre_http_get_remote_object', $mock, 10, 2 );

		$result = Remote_Actors::get_public_key( 'https://example.com/user/publickey' );
		$this->assertNotWPError( $result );

		$details = \openssl_pkey_get_details( $result );
		$this->assertSame( $this->x509_key, $details['key'] );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
	}

	/**
	 * Test get_public_key rejects standalone key with cross-origin owner.
	 *
	 * @covers ::get_public_key
	 * @group activitypub
	 */
	public function test_get_public_key_rejects_standalone_key_cross_origin_owner() {
		$mock = function ( $pre, $url ) {
			if ( 'https://evil.example/publickey' === $url ) {
				return array(
					'id'           => 'https://evil.example/publickey',
					'type'         => 'CryptographicKey',
					'owner'        => 'https://example.com/user',
					'publicKeyPem' => $this->x509_key,
				);
			}

			return $pre;
		};

		\add_filter( 'activitypub_pre_http_get_remote_object', $mock, 10, 2 );

		$result = Remote_Actors::get_public_key( 'https://evil.example/publickey' );
		$this->assertWPError( $result );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
	}

	/**
	 * Test get_public_key with actor whose publicKey is a URL reference.
	 *
	 * When an actor has publicKey as a URL string (like tags.pub),
	 * the URL should be dereferenced to get the actual key.
	 *
	 * @covers ::get_public_key
	 * @group activitypub
	 */
	public function test_get_public_key_url_reference() {
		$mock = function ( $pre, $url ) {
			// Actor with publicKey as URL.
			if ( 'https://example.com/actor' === $url ) {
				return array(
					'id'        => 'https://example.com/actor',
					'type'      => 'Service',
					'publicKey' => 'https://example.com/actor/publickey',
				);
			}

			// Key object at the referenced URL.
			if ( 'https://example.com/actor/publickey' === $url ) {
				return array(
					'id'           => 'https://example.com/actor/publickey',
					'type'         => 'CryptographicKey',
					'owner'        => 'https://example.com/actor',
					'publicKeyPem' => $this->x509_key,
				);
			}

			return $pre;
		};

		\add_filter( 'activitypub_pre_http_get_remote_object', $mock, 10, 2 );

		// Store actor in cache so get_by_uri finds it.
		$actor_data = array(
			'id'                => 'https://example.com/actor',
			'type'              => 'Service',
			'inbox'             => 'https://example.com/actor/inbox',
			'preferredUsername' => 'actor',
			'publicKey'         => 'https://example.com/actor/publickey',
		);
		Remote_Actors::upsert( $actor_data );

		$result = Remote_Actors::get_public_key( 'https://example.com/actor#main-key' );
		$this->assertNotWPError( $result );

		$details = \openssl_pkey_get_details( $result );
		$this->assertSame( $this->x509_key, $details['key'] );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
	}

	/**
	 * Test get_public_key rejects publicKey URL on a different host than the actor.
	 *
	 * @covers ::get_public_key
	 * @group activitypub
	 */
	public function test_get_public_key_rejects_cross_origin_key_url() {
		$mock = function ( $pre, $url ) {
			if ( 'https://example.com/actor' === $url ) {
				return array(
					'id'        => 'https://example.com/actor',
					'type'      => 'Service',
					'publicKey' => 'https://evil.example/publickey',
				);
			}

			return $pre;
		};

		\add_filter( 'activitypub_pre_http_get_remote_object', $mock, 10, 2 );

		$actor_data = array(
			'id'                => 'https://example.com/actor',
			'type'              => 'Service',
			'inbox'             => 'https://example.com/actor/inbox',
			'preferredUsername' => 'crossorigin',
			'publicKey'         => 'https://evil.example/publickey',
		);
		Remote_Actors::upsert( $actor_data );

		$result = Remote_Actors::get_public_key( 'https://example.com/actor#main-key' );
		$this->assertWPError( $result );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
	}

	/**
	 * Test get_public_key rejects when key owner doesn't match actor.
	 *
	 * @covers ::get_public_key
	 * @group activitypub
	 */
	public function test_get_public_key_rejects_owner_mismatch() {
		$mock = function ( $pre, $url ) {
			if ( 'https://example.com/actor' === $url ) {
				return array(
					'id'        => 'https://example.com/actor',
					'type'      => 'Service',
					'publicKey' => 'https://example.com/actor/publickey',
				);
			}

			if ( 'https://example.com/actor/publickey' === $url ) {
				return array(
					'id'           => 'https://example.com/actor/publickey',
					'type'         => 'CryptographicKey',
					'owner'        => 'https://example.com/other-actor',
					'publicKeyPem' => $this->x509_key,
				);
			}

			return $pre;
		};

		\add_filter( 'activitypub_pre_http_get_remote_object', $mock, 10, 2 );

		$actor_data = array(
			'id'                => 'https://example.com/actor',
			'type'              => 'Service',
			'inbox'             => 'https://example.com/actor/inbox',
			'preferredUsername' => 'ownermismatch',
			'publicKey'         => 'https://example.com/actor/publickey',
		);
		Remote_Actors::upsert( $actor_data );

		$result = Remote_Actors::get_public_key( 'https://example.com/actor#main-key' );
		$this->assertWPError( $result );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $mock );
	}

	/**
	 * Pre http get remote object.
	 *
	 * @param mixed  $pre           The preempted value.
	 * @param string $url_or_object The URL or object.
	 * @return array|\WP_Error
	 */
	public function pre_http_get_remote_object( $pre, $url_or_object ) {

		if ( 'https://example.com/author/x509' === $url_or_object ) {
			return array(
				'id'        => 'https://example.com/author/x509',
				'name'      => 'Test Actor',
				'url'       => 'https://example.com/author/x509',
				'publicKey' => array(
					'id'           => 'https://example.com/author#main-key',
					'owner'        => 'https://example.com/author',
					'publicKeyPem' => $this->x509_key,
				),
			);
		}

		if ( 'https://example.com/author/pkcs1' === $url_or_object ) {
			return array(
				'id'        => 'https://example.com/author/pkcs1',
				'name'      => 'Test Actor',
				'url'       => 'https://example.com/author/pkcs1',
				'publicKey' => array(
					'id'           => 'https://example.com/author#main-key',
					'owner'        => 'https://example.com/author',
					'publicKeyPem' => $this->pkcs1_key,
				),
			);
		}

		if ( 'https://example.com/author/ec' === $url_or_object ) {
			return array(
				'id'        => 'https://example.com/author/ec',
				'name'      => 'Test Actor',
				'url'       => 'https://example.com/author/ec',
				'publicKey' => array(
					'id'           => 'https://example.com/author#main-key',
					'owner'        => 'https://example.com/author',
					'publicKeyPem' => $this->ec_key,
				),
			);
		}

		if ( 'https://example.com/author/pkcs8' === $url_or_object ) {
			return array(
				'id'        => 'https://example.com/author/pkcs8',
				'name'      => 'Test Actor',
				'url'       => 'https://example.com/author/pkcs8',
				'publicKey' => array(
					'id'           => 'https://example.com/author#main-key',
					'owner'        => 'https://example.com/author',
					'publicKeyPem' => $this->pkcs8_key,
				),
			);
		}

		if ( 'https://example.com/author/x509/main-key' === $url_or_object ) {
			return array(
				'id'        => 'https://example.com/author/x509',
				'type'      => 'Person',
				'publicKey' => array(
					'id'           => 'https://example.com/author#main-key',
					'owner'        => 'https://example.com/author',
					'publicKeyPem' => $this->x509_key,
				),
			);
		}

		return $pre;
	}

	/**
	 * Test get_avatar_url lazy caching behavior.
	 *
	 * Avatar is not cached until get_avatar_url() is called (lazy loading).
	 *
	 * @covers ::get_avatar_url
	 */
	public function test_get_avatar_url_from_meta() {
		// Create a remote actor.
		$actor_data = array(
			'id'                => 'https://example.com/users/avatar-test',
			'type'              => 'Person',
			'preferredUsername' => 'avatartest',
			'name'              => 'Avatar Test',
			'icon'              => array(
				'type' => 'Image',
				'url'  => 'https://example.com/avatar-test.jpg',
			),
			'inbox'             => 'https://example.com/inbox-avatar',
		);

		$remote_actor_id = Remote_Actors::upsert( $actor_data );
		$this->assertIsInt( $remote_actor_id );

		// Calling get_avatar_url() returns the avatar URL from the actor JSON.
		$retrieved_avatar = Remote_Actors::get_avatar_url( $remote_actor_id );
		$this->assertEquals( 'https://example.com/avatar-test.jpg', $retrieved_avatar );
	}

	/**
	 * Test get_avatar_url extracts URL from actor JSON.
	 *
	 * @covers ::get_avatar_url
	 */
	public function test_get_avatar_url_from_json() {
		// Create a remote actor.
		$actor_data = array(
			'id'                => 'https://example.com/users/json-avatar',
			'type'              => 'Person',
			'preferredUsername' => 'jsonavatar',
			'name'              => 'JSON Avatar',
			'icon'              => array(
				'type' => 'Image',
				'url'  => 'https://example.com/json-avatar.jpg',
			),
			'inbox'             => 'https://example.com/inbox-json',
		);

		$remote_actor_id = Remote_Actors::upsert( $actor_data );
		$this->assertIsInt( $remote_actor_id );

		// Test get_avatar_url extracts from JSON.
		$retrieved_avatar = Remote_Actors::get_avatar_url( $remote_actor_id );
		$this->assertEquals( 'https://example.com/json-avatar.jpg', $retrieved_avatar );
	}

	/**
	 * Test get_avatar_url with array of URLs.
	 *
	 * @covers ::get_avatar_url
	 */
	public function test_get_avatar_url_with_array() {
		// Create a remote actor with array of avatar URLs.
		$actor_data = array(
			'id'                => 'https://example.com/users/array-avatar',
			'type'              => 'Person',
			'preferredUsername' => 'arrayavatar',
			'name'              => 'Array Avatar',
			'icon'              => array(
				'type' => 'Image',
				'url'  => array(
					'https://example.com/avatar1.jpg',
					'https://example.com/avatar2.jpg',
				),
			),
			'inbox'             => 'https://example.com/inbox-array',
		);

		$remote_actor_id = Remote_Actors::upsert( $actor_data );
		$this->assertIsInt( $remote_actor_id );

		// Test get_avatar_url retrieves first URL from array.
		$retrieved_avatar = Remote_Actors::get_avatar_url( $remote_actor_id );
		$this->assertEquals( 'https://example.com/avatar1.jpg', $retrieved_avatar );

		// Clean up.
	}

	/**
	 * Test get_avatar_url with no avatar returns default.
	 *
	 * @covers ::get_avatar_url
	 */
	public function test_get_avatar_url_empty() {
		// Create a remote actor without avatar.
		$actor_data = array(
			'id'                => 'https://example.com/users/no-avatar',
			'type'              => 'Person',
			'preferredUsername' => 'noavatar',
			'name'              => 'No Avatar',
			'inbox'             => 'https://example.com/inbox-no-avatar',
		);

		$remote_actor_id = Remote_Actors::upsert( $actor_data );
		$this->assertIsInt( $remote_actor_id );

		// Test get_avatar_url returns default avatar URL.
		$retrieved_avatar = Remote_Actors::get_avatar_url( $remote_actor_id );
		$this->assertNotEmpty( $retrieved_avatar );
		$this->assertStringContainsString( 'assets/img/mp.jpg', $retrieved_avatar );

		// Clean up.
	}

	/**
	 * An acct-only server can confirm a username, including a handle on a second domain.
	 *
	 * @dataProvider preferred_username_handles
	 * @covers ::create
	 *
	 * @param string $subject  The canonical handle.
	 * @param string $actor_id The actor named by the canonical handle.
	 * @param string $expected The handle that may be stored.
	 */
	public function test_verify_preferred_username( $subject, $actor_id, $expected ) {
		$id    = 'https://social.example.org/actors/42';
		$actor = array(
			'id'                => $id,
			'type'              => 'Person',
			'inbox'             => $id . '/inbox',
			'preferredUsername' => 'alice',
		);

		$this->stub_remote_requests();
		$document = array(
			'subject' => 'acct:' . $subject,
			'links'   => array(
				array(
					'rel'  => 'self',
					'type' => 'application/activity+json',
					'href' => $id,
				),
			),
		);
		$this->responses['https://social.example.org/.well-known/webfinger?resource=acct%3Aalice%40social.example.org'] = $document;
		$document['links'][0]['href'] = $actor_id;
		$host                         = \substr( \strstr( $subject, '@' ), 1 );
		$this->responses[ 'https://' . $host . '/.well-known/webfinger?resource=' . \rawurlencode( 'acct:' . $subject ) ] = $document;

		$post_id = Remote_Actors::create( $actor );
		$this->unstub_remote_requests();

		$this->assertIsInt( $post_id );
		$this->assertSame( $expected, \get_post_meta( $post_id, '_activitypub_acct', true ) );
	}

	/**
	 * WebFinger subject, its self link, and the handle that may be stored.
	 *
	 * @return array[]
	 */
	public function preferred_username_handles() {
		return array(
			'same host'       => array( 'alice@social.example.org', 'https://social.example.org/actors/42', 'alice@social.example.org' ),
			'second domain'   => array( 'alice@example.org', 'https://social.example.org/actors/42', 'alice@example.org' ),
			'different actor' => array( 'alice@example.org', 'https://social.example.org/actors/99', '' ),
		);
	}

	/**
	 * An invalid preferredUsername must neither create nor overwrite an actor.
	 *
	 * @covers ::create
	 * @covers ::upsert
	 */
	public function test_reject_invalid_preferred_username() {
		$id    = 'https://social.example.org/users/alice';
		$actor = array(
			'id'    => $id,
			'type'  => 'Person',
			'inbox' => $id . '/inbox',
		);

		$this->assertWPError( Remote_Actors::create( $actor ) );
		foreach ( array( '@alice', 'alice%40victim.example', '', array( 'alice' ) ) as $invalid ) {
			$result = Remote_Actors::create( $actor + array( 'preferredUsername' => $invalid ) );
			$this->assertWPError( $result );
			$this->assertSame( 'activitypub_invalid_actor_data', $result->get_error_code() );
		}
		$this->assertWPError( Remote_Actors::get_by_uri( $id ) );

		$post_id = Remote_Actors::create( $actor + array( 'preferredUsername' => 'alice' ) );
		$this->assertIsInt( $post_id );
		$this->assertSame( 'alice@social.example.org', Remote_Actors::get_acct( $post_id ) );
		$before = \get_post( $post_id )->post_content;
		$this->assertWPError( Remote_Actors::upsert( $actor + array( 'preferredUsername' => 'alice@example.org' ) ) );
		$this->assertSame( $before, \get_post( $post_id )->post_content );
	}

	/**
	 * Test that webfinger acct is stored when creating an actor.
	 *
	 * @covers ::create
	 */
	public function test_webfinger_acct_stored_on_create() {
		// Create an actor with webfinger.
		$actor = array(
			'id'                => 'https://example.com/users/webfinger-store',
			'type'              => 'Person',
			'url'               => 'https://example.com/users/webfinger-store',
			'inbox'             => 'https://example.com/users/webfinger-store/inbox',
			'name'              => 'Webfinger Store',
			'preferredUsername' => 'webfinger',
		);

		// Mock webfinger resolution.
		$webfinger_callback = function ( $preempt, $parsed_args, $url ) {
			if ( strpos( $url, '.well-known/webfinger' ) !== false ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'subject' => 'acct:webfinger@example.com',
							'links'   => array(
								array(
									'rel'  => 'self',
									'type' => 'application/activity+json',
									'href' => 'https://example.com/users/webfinger-store',
								),
							),
						)
					),
				);
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $webfinger_callback, 10, 3 );

		$post_id = Remote_Actors::create( $actor );
		$this->assertIsInt( $post_id );

		// Verify acct was stored.
		$stored_acct = \get_post_meta( $post_id, '_activitypub_acct', true );
		$this->assertEquals( 'webfinger@example.com', $stored_acct );

		\remove_filter( 'pre_http_request', $webfinger_callback );
	}

	/**
	 * Test that webfinger is populated when loading an actor from database.
	 *
	 * @covers ::get_actor
	 */
	public function test_webfinger_populated_on_load() {
		// Create an actor.
		$actor = array(
			'id'                => 'https://example.com/users/webfinger-load',
			'type'              => 'Person',
			'url'               => 'https://example.com/users/webfinger-load',
			'inbox'             => 'https://example.com/users/webfinger-load/inbox',
			'name'              => 'Webfinger Load',
			'preferredUsername' => 'webfingerload',
		);

		$post_id = Remote_Actors::create( $actor );
		$this->assertIsInt( $post_id );

		// Store acct manually.
		\update_post_meta( $post_id, '_activitypub_acct', 'webfingerload@example.com' );

		// Load the actor.
		$actor_obj = Remote_Actors::get_actor( $post_id );

		// Verify webfinger was populated.
		$this->assertEquals( 'webfingerload@example.com', $actor_obj->get_webfinger() );
	}

	/**
	 * Test that webfinger is generated from actor URL when not available.
	 *
	 * @covers ::get_actor
	 */
	public function test_webfinger_generated_from_url() {
		// Create an actor without stored webfinger.
		$actor = array(
			'id'                => 'https://example.com/users/generate-webfinger',
			'type'              => 'Person',
			'url'               => 'https://example.com/users/generate-webfinger',
			'inbox'             => 'https://example.com/users/generate-webfinger/inbox',
			'name'              => 'Generate Webfinger',
			'preferredUsername' => 'generatewf',
		);

		$post_id = Remote_Actors::create( $actor );
		$this->assertIsInt( $post_id );

		// Don't store acct meta.
		\delete_post_meta( $post_id, '_activitypub_acct' );

		// Mock webfinger resolution failure (will fall back to guess).
		$webfinger_callback = function ( $preempt, $parsed_args, $url ) {
			if ( strpos( $url, '.well-known/webfinger' ) !== false ) {
				return array(
					'response' => array( 'code' => 404 ),
					'body'     => 'Not Found',
				);
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $webfinger_callback, 10, 3 );

		// Load the actor.
		$actor_obj = Remote_Actors::get_actor( $post_id );

		// Verify webfinger was guessed from URL.
		$expected = 'generatewf@example.com';
		$this->assertEquals( $expected, $actor_obj->get_webfinger() );

		\remove_filter( 'pre_http_request', $webfinger_callback );
	}

	/**
	 * Test that webfinger acct is updated when actor is updated.
	 *
	 * @covers ::update
	 */
	public function test_webfinger_acct_updated_on_update() {
		// Create an actor.
		$actor = array(
			'id'                => 'https://example.com/users/webfinger-update',
			'type'              => 'Person',
			'url'               => 'https://example.com/users/webfinger-update',
			'inbox'             => 'https://example.com/users/webfinger-update/inbox',
			'name'              => 'Webfinger Update',
			'preferredUsername' => 'webfingerupdate',
		);

		// Mock webfinger resolution.
		$webfinger_callback = function ( $preempt, $parsed_args, $url ) {
			if ( strpos( $url, '.well-known/webfinger' ) !== false ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'subject' => 'acct:webfingerupdate@example.com',
							'links'   => array(
								array(
									'rel'  => 'self',
									'type' => 'application/activity+json',
									'href' => 'https://example.com/users/webfinger-update',
								),
							),
						)
					),
				);
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $webfinger_callback, 10, 3 );

		$post_id = Remote_Actors::create( $actor );
		$this->assertIsInt( $post_id );

		// Verify initial acct.
		$stored_acct = \get_post_meta( $post_id, '_activitypub_acct', true );
		$this->assertEquals( 'webfingerupdate@example.com', $stored_acct );

		// Update the actor with modified name.
		$updated_actor         = $actor;
		$updated_actor['name'] = 'Webfinger Updated Name';

		Remote_Actors::update( $post_id, $updated_actor );

		// Verify acct is still stored correctly after update.
		$updated_acct = \get_post_meta( $post_id, '_activitypub_acct', true );
		$this->assertEquals( 'webfingerupdate@example.com', $updated_acct );

		\remove_filter( 'pre_http_request', $webfinger_callback );
	}

	/**
	 * A declared handle alone does not establish ownership.
	 *
	 * @covers ::create
	 */
	public function test_webfinger_from_actor_data() {
		// Create an actor with webfinger in the data.
		$actor = array(
			'id'                => 'https://example.com/users/actor-data-wf',
			'type'              => 'Person',
			'url'               => 'https://example.com/users/actor-data-wf',
			'inbox'             => 'https://example.com/users/actor-data-wf/inbox',
			'name'              => 'Actor Data Webfinger',
			'preferredUsername' => 'actordatawf',
			'webfinger'         => 'custom@example.org',
		);

		$post_id = Remote_Actors::create( $actor );
		$this->assertIsInt( $post_id );

		// The claim is unverified; only the display guess is available.
		$stored_acct = \get_post_meta( $post_id, '_activitypub_acct', true );
		$this->assertSame( '', $stored_acct );
		$this->assertSame( 'actordatawf@example.com', Remote_Actors::get_acct( $post_id ) );
	}

	/**
	 * Test get_by_uri returns WP_Error when post is deleted after ID lookup.
	 *
	 * This is a regression test for the fix that prevents PHP warnings like:
	 * "Attempt to read property 'post_content' on null"
	 *
	 * The scenario: A post ID exists in the database but get_post() returns null
	 * (e.g., due to race condition or database inconsistency).
	 *
	 * @covers ::get_by_uri
	 */
	public function test_get_by_uri_returns_wp_error_when_post_deleted_after_id_lookup() {
		global $wpdb;

		// Create a remote actor.
		$actor = array(
			'id'                => 'https://remote.example.com/actor/disappearing',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/disappearing',
			'inbox'             => 'https://remote.example.com/actor/disappearing/inbox',
			'name'              => 'Disappearing Actor',
			'preferredUsername' => 'disappearing',
			'endpoints'         => array(
				'sharedInbox' => 'https://remote.example.com/inbox',
			),
		);

		$post_id = Remote_Actors::create( $actor );
		$this->assertIsInt( $post_id );

		// Verify actor exists.
		$post = Remote_Actors::get_by_uri( 'https://remote.example.com/actor/disappearing' );
		$this->assertInstanceOf( 'WP_Post', $post );

		// Simulate a race condition: delete the post directly from DB and clear cache.
		// This mimics the scenario where the post is deleted between the guid lookup
		// and the get_post() call.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->posts, array( 'ID' => $post_id ) );
		\clean_post_cache( $post_id );

		// Now get_by_uri should return WP_Error, not null (which would cause PHP warnings).
		$result = Remote_Actors::get_by_uri( 'https://remote.example.com/actor/disappearing' );
		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_actor_not_found', $result->get_error_code() );
	}

	/**
	 * Test fetch_by_acct returns WP_Error when post is deleted after ID lookup.
	 *
	 * This is a regression test for the fix that prevents PHP warnings when
	 * get_post() returns null after finding a post ID via meta query.
	 *
	 * @covers ::fetch_by_acct
	 */
	public function test_fetch_by_acct_returns_wp_error_when_post_deleted_after_id_lookup() {
		global $wpdb;

		// Create a remote actor.
		$actor = array(
			'id'                => 'https://remote.example.com/actor/disappearing-acct',
			'type'              => 'Person',
			'url'               => 'https://remote.example.com/actor/disappearing-acct',
			'inbox'             => 'https://remote.example.com/actor/disappearing-acct/inbox',
			'name'              => 'Disappearing Acct Actor',
			'preferredUsername' => 'disappearingacct',
			'endpoints'         => array(
				'sharedInbox' => 'https://remote.example.com/inbox',
			),
		);

		$post_id = Remote_Actors::create( $actor );
		$this->assertIsInt( $post_id );

		// Store the acct meta.
		\update_post_meta( $post_id, '_activitypub_acct', 'disappearingacct@remote.example.com' );

		// Verify actor exists via acct.
		$post = Remote_Actors::fetch_by_acct( 'disappearingacct@remote.example.com' );
		$this->assertInstanceOf( 'WP_Post', $post );

		// Simulate a race condition: delete the post directly from DB and clear cache,
		// but leave the postmeta intact (this is the scenario that triggers the bug).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->posts, array( 'ID' => $post_id ) );
		\clean_post_cache( $post_id );

		// Mock webfinger to fail, so it doesn't try to re-fetch.
		$webfinger_callback = function ( $preempt, $parsed_args, $url ) {
			if ( strpos( $url, '.well-known/webfinger' ) !== false ) {
				return array(
					'response' => array( 'code' => 404 ),
					'body'     => 'Not Found',
				);
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $webfinger_callback, 10, 3 );

		// Now fetch_by_acct should return WP_Error, not null.
		$result = Remote_Actors::fetch_by_acct( 'disappearingacct@remote.example.com' );
		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_actor_not_found', $result->get_error_code() );

		\remove_filter( 'pre_http_request', $webfinger_callback );
	}

	/**
	 * An actor is only found by its exact ID.
	 *
	 * @covers ::get_by_uri
	 * @dataProvider lookalike_uri_provider
	 *
	 * @param string $stored    The stored ID.
	 * @param string $requested The requested ID.
	 */
	public function test_get_by_uri_matches_exact_id( $stored, $requested ) {
		$post_id = Remote_Actors::create( $this->actor_for_uri( $stored ) );
		$this->assertIsInt( $post_id );

		$this->assertWPError( Remote_Actors::get_by_uri( $requested ) );

		// The other host's own actor is stored separately.
		$other_id = Remote_Actors::upsert( $this->actor_for_uri( $requested ) );
		$this->assertIsInt( $other_id );
		$this->assertNotSame( $post_id, $other_id );

		$this->assertSame( $other_id, Remote_Actors::get_by_uri( $requested )->ID );
		$this->assertSame( $post_id, Remote_Actors::get_by_uri( $stored )->ID );
	}

	/**
	 * An actor stores the hash of its ID, also when an actor stored without it is updated.
	 *
	 * @covers ::create
	 * @covers ::update
	 * @dataProvider uri_provider
	 * @group uri-lookup
	 *
	 * @param string $uri The actor ID.
	 */
	public function test_stores_id_hash( $uri ) {
		global $wpdb;

		$post_id = Remote_Actors::create( $this->actor_for_uri( $uri ) );
		$this->assertSame( get_id_hash( $uri ), \get_post_field( 'post_name', $post_id ) );

		// As for actors stored before the hash.
		$wpdb->update( $wpdb->posts, array( 'post_name' => 'uri-test' ), array( 'ID' => $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		\clean_post_cache( $post_id );

		Remote_Actors::update( $post_id, $this->actor_for_uri( $uri ) );
		$this->assertSame( get_id_hash( $uri ), \get_post_field( 'post_name', $post_id ) );
	}

	/**
	 * An actor is only found by its exact handle.
	 *
	 * @covers ::fetch_by_acct
	 * @dataProvider lookalike_acct_provider
	 *
	 * @param string $stored    The stored handle.
	 * @param string $requested The requested handle.
	 */
	public function test_fetch_by_acct_matches_exact_handle( $stored, $requested ) {
		$post_id = Remote_Actors::create( $this->actor_for_uri( 'https://example.com/uri-test/acct' ) );
		\update_post_meta( $post_id, '_activitypub_acct', $stored );

		// No WebFinger answer for the requested handle.
		$no_webfinger = static function ( $preempt, $args, $url ) {
			return false !== \strpos( $url, '.well-known/webfinger' ) ? new \WP_Error( 'http_request_failed', 'No WebFinger.' ) : $preempt;
		};
		\add_filter( 'pre_http_request', $no_webfinger, 10, 3 );

		$found = Remote_Actors::fetch_by_acct( $requested );

		\remove_filter( 'pre_http_request', $no_webfinger, 10 );

		$this->assertWPError( $found );
		$this->assertSame( $post_id, Remote_Actors::fetch_by_acct( $stored )->ID );
	}

	/**
	 * An actor is found by its handle regardless of case, without asking WebFinger.
	 *
	 * @covers ::fetch_by_acct
	 * @dataProvider same_acct_provider
	 *
	 * @param string $stored    The stored handle.
	 * @param string $requested The requested handle.
	 */
	public function test_fetch_by_acct_ignores_case( $stored, $requested ) {
		$post_id = Remote_Actors::create( $this->actor_for_uri( 'https://example.com/uri-test/acct' ) );
		\update_post_meta( $post_id, '_activitypub_acct', $stored );

		$requests = 0;
		$count    = static function ( $preempt ) use ( &$requests ) {
			++$requests;
			return $preempt;
		};
		\add_filter( 'pre_http_request', $count );

		$found = Remote_Actors::fetch_by_acct( $requested );

		\remove_filter( 'pre_http_request', $count );

		$this->assertSame( $post_id, $found->ID );
		$this->assertSame( 0, $requests );
		$this->assertSame( $stored, \get_post_meta( $post_id, '_activitypub_acct', true ), 'The stored handle must keep its case.' );
	}

	/**
	 * Followers, comments and Reader posts of the old actor go to the new one, and the old one is deleted.
	 *
	 * @covers ::merge
	 */
	public function test_merge() {
		$origin_id = Remote_Actors::upsert(
			array(
				'id'                => 'https://old.example.com/users/ben',
				'type'              => 'Person',
				'inbox'             => 'https://old.example.com/users/ben/inbox',
				'preferredUsername' => 'ben',
			)
		);
		$target_id = Remote_Actors::upsert(
			array(
				'id'                => 'https://new.example.com/users/ben',
				'type'              => 'Person',
				'inbox'             => 'https://new.example.com/users/ben/inbox',
				'preferredUsername' => 'ben',
			)
		);
		\add_post_meta( $origin_id, Followers::FOLLOWER_META_KEY, '1' );
		$comment_id = self::factory()->comment->create( array( 'comment_meta' => array( '_activitypub_remote_actor_id' => (string) $origin_id ) ) );
		$reader_id  = self::factory()->post->create( array( 'meta_input' => array( '_activitypub_remote_actor_id' => (string) $origin_id ) ) );

		Remote_Actors::merge( $origin_id, $target_id );

		$this->assertNull( \get_post( $origin_id ), 'The old actor must be deleted.' );
		$this->assertSame( array( '1' ), \get_post_meta( $target_id, Followers::FOLLOWER_META_KEY, false ) );
		$this->assertSame( (string) $target_id, \get_comment_meta( $comment_id, '_activitypub_remote_actor_id', true ) );
		$this->assertSame( (string) $target_id, \get_post_meta( $reader_id, '_activitypub_remote_actor_id', true ) );
	}

	/**
	 * Build an actor document for the re-identification tests.
	 *
	 * @param string $id            The actor id.
	 * @param array  $also_known_as The aliases.
	 *
	 * @return array The actor document.
	 */
	private function reidentified_actor( $id, $also_known_as = array() ) {
		return array(
			'type'              => 'Person',
			'id'                => $id,
			'inbox'             => $id . '&inbox',
			'preferredUsername' => 'alice',
			'name'              => 'Alice',
			'alsoKnownAs'       => $also_known_as,
		);
	}

	/**
	 * Serve the given documents for Proxy::get().
	 *
	 * @param array $documents Documents by URL.
	 *
	 * @return callable The filter, to remove it again.
	 */
	private function serve_documents( $documents ) {
		$filter = static function ( $pre, $url ) use ( $documents ) {
			return \is_string( $url ) && isset( $documents[ $url ] ) ? $documents[ $url ] : $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $filter, 10, 2 );

		return $filter;
	}

	/**
	 * A new id on the same origin, confirmed by the alias, re-identifies the stored actor (FEP-d1cb).
	 *
	 * @covers ::upsert
	 * @covers ::reidentify
	 */
	public function test_upsert_reidentifies_a_stored_actor() {
		$alias = 'https://example.com/@alice';
		$id    = 'https://example.com/?author=5&lang=en';
		$user  = self::factory()->user->create();

		$post_id = Remote_Actors::upsert( $this->reidentified_actor( $alias ) );
		\add_post_meta( $post_id, Followers::FOLLOWER_META_KEY, $user );

		// The avatar cached for the actor is stored under its old id.
		$avatar = Avatar::get_storage_paths( $alias )['basedir'];
		\wp_mkdir_p( $avatar );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		\file_put_contents( $avatar . '/avatar.jpg', 'avatar' );

		$actor  = $this->reidentified_actor( $id, array( $alias ) );
		$filter = $this->serve_documents( array( $alias => $actor ) );

		$result = Remote_Actors::upsert( $actor );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter, 10 );

		$this->assertSame( $post_id, $result, 'The stored actor keeps its post.' );
		$this->assertSame( $post_id, Remote_Actors::get_by_uri( $id )->ID, 'The actor is found under its new id, also after the update.' );
		$this->assertWPError( Remote_Actors::get_by_uri( $alias ), 'The alias is no longer stored as an id.' );
		$this->assertSame( array( (string) $user ), \get_post_meta( $post_id, Followers::FOLLOWER_META_KEY, false ), 'The relationships stay with the actor.' );
		$this->assertDirectoryDoesNotExist( $avatar, 'No avatar is left behind under the old id.' );

		// A later Update of the same actor is a normal update.
		$this->assertSame( $post_id, Remote_Actors::upsert( $actor ) );
	}

	/**
	 * An actor that lists a stored actor in alsoKnownAs does not take it over when the alias does not resolve to it.
	 *
	 * @covers ::upsert
	 * @covers ::reidentify
	 */
	public function test_upsert_does_not_reidentify_when_the_alias_resolves_elsewhere() {
		$alias = 'https://example.com/@alice';
		$id    = 'https://example.com/@mallory';

		$post_id = Remote_Actors::upsert( $this->reidentified_actor( $alias ) );
		$filter  = $this->serve_documents( array( $alias => $this->reidentified_actor( $alias ) ) );

		$result = Remote_Actors::upsert( $this->reidentified_actor( $id, array( $alias ) ) );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter, 10 );

		$this->assertNotSame( $post_id, $result, 'The other actor gets its own post.' );
		$this->assertSame( $post_id, Remote_Actors::get_by_uri( $alias )->ID, 'The stored actor keeps its id.' );
	}

	/**
	 * An alias on another origin, including another port, is not a re-identification.
	 *
	 * @covers ::reidentify
	 * @dataProvider other_origin_provider
	 *
	 * @param string $alias The stored actor id.
	 * @param string $id    The new id.
	 */
	public function test_reidentify_requires_the_same_origin( $alias, $id ) {
		$post_id = Remote_Actors::upsert( $this->reidentified_actor( $alias ) );
		$actor   = $this->reidentified_actor( $id, array( $alias ) );
		$filter  = $this->serve_documents( array( $alias => $actor ) );

		$result = Remote_Actors::reidentify( $actor );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter, 10 );

		$this->assertWPError( $result );
		$this->assertSame( $post_id, Remote_Actors::get_by_uri( $alias )->ID );
	}

	/**
	 * Pairs of a stored id and a new id on another origin.
	 *
	 * @return array[]
	 */
	public function other_origin_provider() {
		return array(
			'other host'   => array( 'https://example.com/@alice', 'https://other.example/?author=5' ),
			'other scheme' => array( 'http://example.com/@alice', 'https://example.com/?author=5' ),
			'other port'   => array( 'https://example.com/@alice', 'https://example.com:8443/?author=5' ),
		);
	}
}
