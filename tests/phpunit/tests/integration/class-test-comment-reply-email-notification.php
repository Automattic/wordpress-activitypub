<?php
/**
 * Test Comment Reply Email Notification integration.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Integration;

use Activitypub\Integration\Comment_Reply_Email_Notification;
use WP_UnitTestCase;

/**
 * Test reply email subscriptions.
 *
 * @group integration
 * @coversDefaultClass \Activitypub\Integration\Comment_Reply_Email_Notification
 */
class Test_Comment_Reply_Email_Notification extends WP_UnitTestCase {
	/**
	 * Register the integration.
	 */
	public function set_up(): void {
		parent::set_up();
		Comment_Reply_Email_Notification::init();
	}

	/**
	 * Remove integration hooks.
	 */
	public function tear_down(): void {
		\remove_filter( 'get_comment_metadata', array( Comment_Reply_Email_Notification::class, 'get_comment_metadata' ), 10 );
		parent::tear_down();
	}

	/**
	 * Existing remote comments must not default to email subscriptions.
	 *
	 * @covers ::get_comment_metadata
	 * @covers ::init
	 */
	public function test_remote_comments_are_unsubscribed() {
		$comment_id = self::factory()->comment->create(
			array(
				'comment_author_email' => 'remote@mastodon.example',
				'comment_meta'         => array( 'protocol' => 'activitypub' ),
			)
		);

		$this->assertSame( 'off', \get_comment_meta( $comment_id, 'cren_subscribe_to_comment', true ) );
		$this->assertSame( array( 'off' ), \get_comment_meta( $comment_id, 'cren_subscribe_to_comment', false ) );
		$this->assertSame( 'activitypub', \get_comment_meta( $comment_id, 'protocol', true ) );

		// Even a stored subscription must not send email to a remote handle.
		\update_comment_meta( $comment_id, 'cren_subscribe_to_comment', 'on' );
		$this->assertSame( 'off', \get_comment_meta( $comment_id, 'cren_subscribe_to_comment', true ) );
	}

	/**
	 * Local commenters retain the notification plugin's subscription behavior.
	 *
	 * @covers ::get_comment_metadata
	 */
	public function test_local_subscriptions_are_preserved() {
		$comment_id = self::factory()->comment->create();

		$this->assertSame( '', \get_comment_meta( $comment_id, 'cren_subscribe_to_comment', true ) );
		\update_comment_meta( $comment_id, 'cren_subscribe_to_comment', 'on' );
		$this->assertSame( 'on', \get_comment_meta( $comment_id, 'cren_subscribe_to_comment', true ) );
		\update_comment_meta( $comment_id, 'cren_subscribe_to_comment', 'off' );
		$this->assertSame( 'off', \get_comment_meta( $comment_id, 'cren_subscribe_to_comment', true ) );
	}
}
