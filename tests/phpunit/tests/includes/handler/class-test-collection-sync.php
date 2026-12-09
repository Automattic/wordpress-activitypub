<?php
/**
 * Test file for the Collection Sync handler.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Handler;

use Activitypub\Handler\Collection_Sync;

/**
 * Test class for the Collection Sync handler.
 *
 * @coversDefaultClass \Activitypub\Handler\Collection_Sync
 */
class Test_Collection_Sync extends \WP_UnitTestCase {

	/**
	 * The sync header only counts when the request was signed by the server of the actor.
	 *
	 * @covers ::handle_collection_synchronization
	 * @dataProvider signer_provider
	 *
	 * @param string $key_id   The keyId of the request signature.
	 * @param int    $expected How often the sync is triggered.
	 */
	public function test_sync_header_needs_the_signature_of_the_actor_host( $key_id, $expected ) {
		$actor = 'https://remote.example/users/alice';
		$fetch = static function ( $pre, $url_or_object ) use ( $actor ) {
			if ( $actor !== $url_or_object ) {
				return $pre;
			}

			return array(
				'id'                => $actor,
				'type'              => 'Person',
				'preferredUsername' => 'alice',
				'inbox'             => $actor . '/inbox',
				'followers'         => $actor . '/followers',
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10, 2 );

		$server                                     = $_SERVER;
		$_SERVER['HTTP_COLLECTION_SYNCHRONIZATION'] = \sprintf( 'collectionId="%1$s/followers", url="%1$s/followers/sync", digest="abc"', $actor );
		$_SERVER['HTTP_SIGNATURE']                  = \sprintf( 'keyId="%s",headers="(request-target) host date digest collection-synchronization",signature="abc"', $key_id );

		$sync = new \MockAction();
		\add_action( 'activitypub_collection_sync', array( $sync, 'action' ) );

		Collection_Sync::handle_collection_synchronization(
			array(
				'type'  => 'Create',
				'actor' => $actor,
			),
			1
		);

		\remove_action( 'activitypub_collection_sync', array( $sync, 'action' ) );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $fetch, 10 );
		$_SERVER = $server;

		$this->assertSame( $expected, $sync->get_call_count() );
	}

	/**
	 * Data provider for test_sync_header_needs_the_signature_of_the_actor_host.
	 *
	 * @return array[]
	 */
	public function signer_provider() {
		return array(
			'signed by the server of the actor' => array( 'https://remote.example/users/alice#main-key', 1 ),
			'signed by another server'          => array( 'https://booster.example/users/bob#main-key', 0 ),
		);
	}
}
