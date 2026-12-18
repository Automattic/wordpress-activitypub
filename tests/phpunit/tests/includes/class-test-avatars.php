<?php
/**
 * Test file for Activitypub Avatars.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

/**
 * Test class for Activitypub Avatars.
 *
 * @coversDefaultClass \Activitypub\Avatars
 */
class Test_Avatars extends \WP_UnitTestCase {
	/**
	 * Tear down the test.
	 */
	public function tear_down() {
		unset( $_SERVER['HTTPS'] );

		parent::tear_down();
	}

	/**
	 * Create a received comment with a stored avatar.
	 *
	 * @param string $avatar_url The avatar URL.
	 *
	 * @return \WP_Comment The comment.
	 */
	private function create_comment( $avatar_url ) {
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::factory()->post->create(),
				'comment_meta'    => array(
					'protocol'   => 'activitypub',
					'avatar_url' => $avatar_url,
				),
			)
		);

		return \get_comment( $comment_id );
	}

	/**
	 * The avatar of a received comment uses https on a secure page.
	 *
	 * @covers ::pre_get_avatar_data
	 */
	public function test_avatar_uses_https_on_a_secure_page() {
		$comment = $this->create_comment( 'http://example.org/wp-content/uploads/activitypub/actors/avatar.png' );

		$_SERVER['HTTPS'] = 'on';

		$this->assertSame(
			'https://example.org/wp-content/uploads/activitypub/actors/avatar.png',
			\get_avatar_url( $comment )
		);
		$this->assertStringNotContainsString( 'http://', \get_avatar( $comment ) );
	}

	/**
	 * The avatar URL is not changed on a page without https.
	 *
	 * @covers ::pre_get_avatar_data
	 *
	 * @dataProvider avatar_url_provider
	 *
	 * @param string $avatar_url The avatar URL.
	 */
	public function test_avatar_url_is_kept_without_https( $avatar_url ) {
		$comment = $this->create_comment( $avatar_url );

		unset( $_SERVER['HTTPS'] );

		$this->assertSame( $avatar_url, \get_avatar_url( $comment ) );
	}

	/**
	 * Avatar URLs with both schemes.
	 *
	 * @return array[]
	 */
	public function avatar_url_provider() {
		return array(
			'http'  => array( 'http://example.org/avatar.png' ),
			'https' => array( 'https://example.org/avatar.png' ),
		);
	}
}
