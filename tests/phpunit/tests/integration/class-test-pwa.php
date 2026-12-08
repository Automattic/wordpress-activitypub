<?php
/**
 * Test PWA integration.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Integration;

use Activitypub\Integration\Pwa;

/**
 * Test the PWA integration.
 *
 * @group integration
 * @coversDefaultClass \Activitypub\Integration\Pwa
 */
class Test_Pwa extends \WP_UnitTestCase {

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->set_permalink_structure( '/%postname%/' );
	}

	/**
	 * Every supported manifest gets the interaction endpoint as share target.
	 *
	 * @covers ::init
	 * @covers ::add_share_target
	 */
	public function test_every_manifest_gets_the_share_target() {
		foreach ( Pwa::MANIFEST_FILTERS as $filter ) {
			$this->assertSame( 10, \has_filter( $filter, array( Pwa::class, 'add_share_target' ) ), $filter );

			$manifest = \apply_filters( $filter, array( 'name' => 'Test' ) );

			$this->assertSame( 'Test', $manifest['name'], $filter );
			$this->assertSame(
				array(
					'action' => \get_rest_url( null, '/' . ACTIVITYPUB_REST_NAMESPACE . '/interactions' ),
					'method' => 'GET',
					'params' => array( 'text' => 'uri' ),
				),
				$manifest['share_target'],
				$filter
			);
		}
	}

	/**
	 * A share target of the site itself is kept.
	 *
	 * @covers ::add_share_target
	 */
	public function test_existing_share_target_is_kept() {
		$manifest = array( 'share_target' => array( 'action' => '/share' ) );

		$this->assertSame( $manifest, Pwa::add_share_target( $manifest ) );
	}

	/**
	 * Without pretty permalinks the shared value would replace the REST route, so nothing is added.
	 *
	 * @covers ::add_share_target
	 */
	public function test_no_share_target_on_plain_permalinks() {
		$this->set_permalink_structure( '' );

		$this->assertArrayNotHasKey( 'share_target', Pwa::add_share_target( array( 'name' => 'Test' ) ) );
	}
}
