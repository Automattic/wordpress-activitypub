<?php
/**
 * Test file for Activitypub Comment.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

use Activitypub\Collection\Interactions;
use Activitypub\Collection\Remote_Posts;
use Activitypub\Comment;
use Activitypub\Emoji;

use function Activitypub\generate_image_block;
use function Activitypub\process_remote_images;

/**
 * Test class for Activitypub Comment.
 *
 * @coversDefaultClass \Activitypub\Comment
 */
class Test_Comment extends \WP_UnitTestCase {
	use Equal_Html;
	use Uri_Test_Cases;

	/**
	 * Set up the test.
	 */
	public function set_up() {
		parent::set_up();

		\update_option( 'activitypub_allow_comment_images', '1' );
	}

	/**
	 * Tear down the test.
	 */
	public function tear_down() {
		\delete_option( 'activitypub_allow_comment_images' );

		parent::tear_down();
	}

	/**
	 * Descriptions survive comment creation and updates with core block-attribute KSES active.
	 *
	 * @covers ::render_blocks
	 */
	public function test_image_descriptions_survive_comment_save_and_update() {
		\wp_set_current_user( 0 );
		\kses_init();
		$post_id    = self::factory()->post->create();
		$comment_id = 0;
		$download   = static function () {
			return new \WP_Error( 'cache_skipped', 'The image cache is unavailable.' );
		};
		$cached     = static function ( $url, $context ) {
			// Stand in for the local cache, comment images are only shown from it.
			return 'comment_media' === $context ? $url . '#cached' : $url;
		};
		\add_filter( 'activitypub_pre_download_url', $download );
		\add_filter( 'activitypub_remote_media_url', $cached, 20, 2 );
		foreach ( array( 'width < height', 'Updated: width < height, "quotes", & and literal &lt;' ) as $description ) {
			$content = process_remote_images(
				'',
				Remote_Posts::extract_attachments(
					array(
						'attachment' => array(
							'type' => 'Image',
							'url'  => 'https://example.com/photo.jpg',
							'name' => $description,
						),
					)
				)
			);
			if ( $comment_id ) {
				$this->assertSame(
					1,
					\wp_update_comment(
						\wp_slash(
							array(
								'comment_ID'      => $comment_id,
								'comment_content' => $content,
							)
						)
					)
				);
			} else {
				$comment_id = \wp_new_comment(
					\wp_slash(
						array(
							'comment_post_ID'      => $post_id,
							'comment_author'       => 'Remote author',
							'comment_author_email' => 'remote@example.com',
							'comment_author_url'   => '',
							'comment_content'      => $content,
							'comment_meta'         => array( 'protocol' => 'activitypub' ),
						)
					),
					true
				);
				$this->assertIsInt( $comment_id );
				\wp_set_comment_status( $comment_id, 'approve' );
			}
			$comment  = \get_comment( $comment_id );
			$rendered = Comment::render_blocks( $comment->comment_content, $comment );
			$image    = new \WP_HTML_Tag_Processor( $rendered );
			$this->assertTrue( $image->next_tag( 'IMG' ) );
			$this->assertSame( $description, $image->get_attribute( 'alt' ) );
			$this->assertSame( 'lazy', $image->get_attribute( 'loading' ) );
		}
		\remove_filter( 'activitypub_remote_media_url', $cached, 20 );
		\remove_filter( 'activitypub_pre_download_url', $download );
	}

	/**
	 * Only leaf image and emoji blocks may invoke render callbacks in comments.
	 *
	 * @covers ::render_blocks
	 */
	public function test_render_blocks_rejects_other_and_nested_blocks() {
		$comment  = self::factory()->comment->create_and_get( array( 'comment_meta' => array( 'protocol' => 'activitypub' ) ) );
		$calls    = 0;
		$callback = static function () use ( &$calls ) {
			++$calls;
			return 'Unexpected callback.';
		};
		\register_block_type( 'activitypub/test-probe', array( 'render_callback' => $callback ) );
		\register_block_type( 'core/test-probe', array( 'render_callback' => $callback ) );
		Comment::render_blocks( '<!-- wp:activitypub/test-probe /-->', $comment );
		Comment::render_blocks( '<!-- wp:activitypub/image --><!-- wp:test-probe /--><!-- /wp:activitypub/image -->', $comment );
		Comment::render_blocks( '<!-- wp:activitypub/emoji --><!-- wp:test-probe /--><!-- /wp:activitypub/emoji -->', $comment );
		\unregister_block_type( 'activitypub/test-probe' );
		\unregister_block_type( 'core/test-probe' );

		$this->assertSame( 0, $calls );
	}

	/**
	 * Images are cached per comment, not with the current global post.
	 *
	 * @group activitypub
	 * @covers ::render_blocks
	 */
	public function test_render_image_with_comment_context() {
		$parent  = self::factory()->post->create();
		$comment = self::factory()->comment->create_and_get(
			array(
				'comment_post_ID' => $parent,
				'comment_meta'    => array( 'protocol' => 'activitypub' ),
			)
		);
		$this->go_to( \get_permalink( self::factory()->post->create() ) );
		$content  = generate_image_block( 'https://example.com/photo.jpg', '<img src="https://example.com/photo.jpg" alt="Cat" />' );
		$seen_id  = null;
		$seen_ctx = null;
		$filter   = static function ( $url, $context, $entity_id ) use ( &$seen_id, &$seen_ctx ) {
			$seen_id  = $entity_id;
			$seen_ctx = $context;
			return 'https://cdn.example.com/photo.jpg';
		};
		$download = static function () {
			return new \WP_Error( 'cache_skipped', 'Test uses a CDN.' );
		};
		\add_filter( 'activitypub_pre_download_url', $download );
		\add_filter( 'activitypub_remote_media_url', $filter, 1, 3 );
		$rendered = Comment::render_blocks( $content, $comment );
		\remove_filter( 'activitypub_remote_media_url', $filter, 1 );
		\remove_filter( 'activitypub_pre_download_url', $download );
		$this->assertSame( (int) $comment->comment_ID, $seen_id );
		$this->assertSame( 'comment_media', $seen_ctx );
		$this->assertStringContainsString( 'https://cdn.example.com/photo.jpg', $rendered );
	}

	/**
	 * Core block filters remain available to extensions when rendering comments.
	 *
	 * @group activitypub
	 * @covers ::render_blocks
	 */
	public function test_render_blocks_preserves_core_filters() {
		$comment = self::factory()->comment->create_and_get( array( 'comment_meta' => array( 'protocol' => 'activitypub' ) ) );
		$content = generate_image_block( 'https://example.com/photo.jpg', '<img src="https://example.com/photo.jpg" alt="Cat" />' );
		$filters = array( 'pre_render_block', 'render_block_data', 'render_block_context' );
		$seen    = array();
		$filter  = static function ( $value ) use ( &$seen ) {
			$seen[] = \current_filter();
			return $value;
		};
		foreach ( $filters as $hook ) {
			\add_filter( $hook, $filter );
		}
		$pre_render = static function () {
			return 'Filtered comment image.';
		};
		Comment::render_blocks( '<!-- wp:activitypub/image /-->', $comment );
		\add_filter( 'pre_render_block', $pre_render, 20 );
		$rendered = Comment::render_blocks( $content, $comment );
		\remove_filter( 'pre_render_block', $pre_render, 20 );
		foreach ( $filters as $hook ) {
			\remove_filter( $hook, $filter );
		}

		$this->assertSame( 'Filtered comment image.', $rendered );
		foreach ( $filters as $hook ) {
			$this->assertContains( $hook, $seen );
		}
	}

	/**
	 * Ordinary comment submission cannot turn block attributes into an image.
	 *
	 * @covers ::render_blocks
	 */
	public function test_ordinary_comment_cannot_render_image_blocks() {
		\wp_set_current_user( 0 );
		\kses_init();
		$content    = '<!-- wp:activitypub/image {"url":"https://example.com/tracker.jpg","alt":""} /-->';
		$comment_id = \wp_new_comment(
			\wp_slash(
				array(
					'comment_post_ID'      => self::factory()->post->create(),
					'comment_author'       => 'Local commenter',
					'comment_author_email' => 'local@example.com',
					'comment_author_url'   => '',
					'comment_content'      => $content,
				)
			),
			true
		);
		$this->assertIsInt( $comment_id );
		$comment = \get_comment( $comment_id );
		$this->assertFalse( Comment::was_received( $comment ) );
		$this->assertStringContainsString( '<!-- wp:activitypub/image', $comment->comment_content );

		$download = static function () {
			return new \WP_Error( 'cache_skipped', 'The image cache is unavailable.' );
		};
		\add_filter( 'activitypub_pre_download_url', $download );
		$rendered = \apply_filters( 'comment_text', $comment->comment_content, $comment );
		\remove_filter( 'activitypub_pre_download_url', $download );

		$this->assertStringNotContainsString( '<img', $rendered );
		$this->assertSame( $comment->comment_content, Comment::render_blocks( $comment->comment_content ) );
	}

	/**
	 * Stored images are not shown or fetched while comment images are disabled.
	 *
	 * @covers ::render_blocks
	 */
	public function test_stored_images_hidden_when_comment_images_disabled() {
		\wp_set_current_user( 0 );
		\kses_init();
		$comment_id = \wp_new_comment(
			\wp_slash(
				array(
					'comment_post_ID'      => self::factory()->post->create(),
					'comment_author'       => 'Remote author',
					'comment_author_email' => 'remote@example.com',
					'comment_author_url'   => '',
					'comment_content'      => generate_image_block( 'https://example.com/photo.jpg', '<img src="https://example.com/photo.jpg" alt="Cat" />' ),
					'comment_meta'         => array( 'protocol' => 'activitypub' ),
				)
			),
			true
		);
		$this->assertIsInt( $comment_id );
		\delete_option( 'activitypub_allow_comment_images' );

		$comment = \get_comment( $comment_id );
		$content = $comment->comment_content;
		$calls   = 0;
		$filter  = static function ( $url ) use ( &$calls ) {
			++$calls;
			return $url;
		};
		\add_filter( 'activitypub_remote_media_url', $filter, 1 );
		$rendered = Comment::render_blocks( $content, $comment );
		\remove_filter( 'activitypub_remote_media_url', $filter, 1 );

		$this->assertStringNotContainsString( '<img', $rendered );
		$this->assertSame( 0, $calls );

		// Comments saved without kses keep the inner img; it is not shown either.
		$unfiltered = generate_image_block( 'https://example.com/photo.jpg', '<img src="https://example.com/photo.jpg" alt="Cat" />' );
		$this->assertStringNotContainsString( '<img', Comment::render_blocks( $unfiltered, $comment ) );
	}

	/**
	 * Comments that are not approved do not show or fetch their images, also not in the admin.
	 *
	 * @dataProvider data_unapproved_status
	 * @covers ::render_blocks
	 *
	 * @param string $status The comment_approved value.
	 */
	public function test_unapproved_comment_images_hidden( $status ) {
		$comment = self::factory()->comment->create_and_get(
			array(
				'comment_approved' => $status,
				'comment_meta'     => array( 'protocol' => 'activitypub' ),
			)
		);
		$content = generate_image_block( 'https://example.com/photo.jpg', '<img src="https://example.com/photo.jpg" alt="Cat" />' );
		$calls   = 0;
		$filter  = static function ( $url ) use ( &$calls ) {
			++$calls;
			return $url;
		};
		\add_filter( 'activitypub_remote_media_url', $filter, 1 );
		$rendered = Comment::render_blocks( $content, $comment );
		\remove_filter( 'activitypub_remote_media_url', $filter, 1 );

		$this->assertStringNotContainsString( '<img', $rendered );
		$this->assertSame( 0, $calls );
	}

	/**
	 * Comment statuses that are not approved.
	 *
	 * @return array Test data.
	 */
	public function data_unapproved_status() {
		return array(
			'spam'    => array( 'spam' ),
			'pending' => array( '0' ),
			'trash'   => array( 'trash' ),
		);
	}

	/**
	 * A hidden image shows its description instead, so an image-only reply is not empty.
	 *
	 * @covers ::render_blocks
	 */
	public function test_hidden_image_shows_description() {
		$comment = self::factory()->comment->create_and_get(
			array(
				'comment_approved' => '0',
				'comment_meta'     => array( 'protocol' => 'activitypub' ),
			)
		);
		$content = generate_image_block( 'https://example.com/photo.jpg', '<img src="https://example.com/photo.jpg" alt="A &quot;cat&quot;" />' )
			. generate_image_block( 'https://example.com/other.jpg', '<img src="https://example.com/other.jpg" />' );

		$rendered = Comment::render_blocks( $content, $comment );

		$this->assertStringNotContainsString( 'example.com', $rendered );
		$this->assertStringContainsString( '<p>Image: A &quot;cat&quot;</p>', $rendered );
		$this->assertStringContainsString( '<p>Image</p>', $rendered );
	}

	/**
	 * An image that cannot be cached is loaded from the remote host.
	 *
	 * @covers ::render_blocks
	 */
	public function test_uncached_image_shows_remote_image() {
		\update_option( 'activitypub_allow_comment_images', '1' );
		$comment   = self::factory()->comment->create_and_get(
			array( 'comment_meta' => array( 'protocol' => 'activitypub' ) )
		);
		$content   = generate_image_block( 'https://example.com/photo.jpg', '<img src="https://example.com/photo.jpg" alt="Cat" />' );
		$downloads = 0;
		$download  = static function () use ( &$downloads ) {
			++$downloads;
			return new \WP_Error( 'http_request_failed', 'The remote host timed out.' );
		};

		\add_filter( 'activitypub_pre_download_url', $download );
		$rendered = Comment::render_blocks( $content, $comment );
		\remove_filter( 'activitypub_pre_download_url', $download );
		\delete_option( 'activitypub_allow_comment_images' );

		$this->assertSame( 1, $downloads, 'The image was shown and its download attempted.' );
		$this->assertStringContainsString( 'src="https://example.com/photo.jpg"', $rendered );
	}

	/**
	 * Without the local cache, images are loaded from the remote host.
	 *
	 * @covers ::render_blocks
	 */
	public function test_images_shown_without_cache() {
		\update_option( 'activitypub_allow_comment_images', '1' );
		$comment = self::factory()->comment->create_and_get(
			array( 'comment_meta' => array( 'protocol' => 'activitypub' ) )
		);
		$content = generate_image_block( 'https://example.com/photo.jpg', '<img src="https://example.com/photo.jpg" alt="Cat" />' );

		\add_filter( 'activitypub_remote_cache_enabled', '__return_false' );
		$rendered = Comment::render_blocks( $content, $comment );
		\remove_filter( 'activitypub_remote_cache_enabled', '__return_false' );
		\delete_option( 'activitypub_allow_comment_images' );

		$this->assertStringContainsString( 'src="https://example.com/photo.jpg"', $rendered );
	}

	/**
	 * A received comment renders its blocks only once it is approved, so showing a pending or spam comment downloads nothing.
	 *
	 * @covers ::render_blocks
	 */
	public function test_unapproved_received_comment_downloads_nothing() {
		$calls = 0;
		$count = static function ( $url ) use ( &$calls ) {
			++$calls;
			return $url;
		};
		\add_filter( 'activitypub_remote_media_url', $count, 0 );

		$content    = '<!-- wp:activitypub/emoji {"url":"https://remote.example/x.png"} -->:x:<!-- /wp:activitypub/emoji -->';
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::factory()->post->create(),
				'comment_content'  => $content,
				'comment_approved' => '0',
				'comment_meta'     => array( 'protocol' => 'activitypub' ),
			)
		);

		foreach ( array( 'hold', 'spam' ) as $status ) {
			\wp_set_comment_status( $comment_id, $status );
			$rendered = Comment::render_blocks( $content, \get_comment( $comment_id ) );
			$this->assertStringNotContainsString( '<img', $rendered, $status );
			$this->assertStringContainsString( ':x:', $rendered, $status );
		}
		$this->assertSame( 0, $calls );

		\wp_set_comment_status( $comment_id, 'approve' );
		$this->assertStringContainsString( '<img', Comment::render_blocks( $content, \get_comment( $comment_id ) ) );
		$this->assertSame( 1, $calls );

		\remove_filter( 'activitypub_remote_media_url', $count, 0 );
	}

	/**
	 * No block of the plugin renders or downloads in a comment that was not received.
	 *
	 * Loops over every registered activitypub/* block, so a new block is covered without a new test.
	 *
	 * @covers ::render_blocks
	 */
	public function test_local_comment_renders_no_plugin_block() {
		$requests = 0;
		$count    = static function ( $result ) use ( &$requests ) {
			++$requests;
			return $result;
		};
		\add_filter( 'activitypub_remote_media_url', $count, 0 );
		\add_filter( 'activitypub_pre_download_url', $count, 0 );

		$names = \array_filter(
			\array_keys( \WP_Block_Type_Registry::get_instance()->get_all_registered() ),
			static function ( $name ) {
				return \str_starts_with( $name, 'activitypub/' );
			}
		);
		$this->assertContains( 'activitypub/emoji', $names );

		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		foreach ( array( 0, $subscriber ) as $user_id ) {
			$comment = self::factory()->comment->create_and_get(
				array(
					'user_id'          => $user_id,
					'comment_approved' => 1,
				)
			);
			foreach ( $names as $name ) {
				$content = \sprintf( '<!-- wp:%s {"url":"https://remote.example/x.png","updated":"2099-01-01T00:00:00Z"} -->:x:<!-- /wp:%s -->', $name, $name );

				$this->assertSame( $content, Comment::render_blocks( $content, $comment ), $name );
				$this->assertStringNotContainsString( '<img', \apply_filters( 'comment_text', $content, $comment, array() ), $name );
			}
		}

		\remove_filter( 'activitypub_remote_media_url', $count, 0 );
		\remove_filter( 'activitypub_pre_download_url', $count, 0 );
		$this->assertSame( 0, $requests );
	}

	/**
	 * Test get source id or url.
	 *
	 * @covers ::get_source_id
	 * @covers ::get_source_url
	 */
	public function test_get_source_id_or_url() {
		$comment_id = wp_insert_comment(
			array(
				'comment_type'         => 'comment id',
				'comment_content'      => 'This is a comment id test',
				'comment_author_url'   => 'https://example.com',
				'comment_author_email' => '',
				'comment_meta'         => array(
					'protocol'  => 'activitypub',
					'source_id' => 'https://example.com/id',
				),
			)
		);

		$this->assertEquals( 'https://example.com/id', Comment::get_source_url( $comment_id ) );
		$this->assertEquals( 'https://example.com/id', Comment::get_source_id( $comment_id ) );
		$this->assertEquals( 'https://example.com/id', Comment::get_source_id( $comment_id, false ) );
		$this->assertEquals( null, Comment::get_source_url( $comment_id, false ) );

		$comment_id = wp_insert_comment(
			array(
				'comment_type'         => 'comment url',
				'comment_content'      => 'This is a comment url test',
				'comment_author_url'   => 'https://example.com',
				'comment_author_email' => '',
				'comment_meta'         => array(
					'protocol'   => 'activitypub',
					'source_url' => 'https://example.com/url',
				),
			)
		);

		$this->assertEquals( 'https://example.com/url', Comment::get_source_id( $comment_id ) );
		$this->assertEquals( 'https://example.com/url', Comment::get_source_url( $comment_id ) );
		$this->assertEquals( 'https://example.com/url', Comment::get_source_url( $comment_id, false ) );
		$this->assertEquals( null, Comment::get_source_id( $comment_id, false ) );

		$comment_id = wp_insert_comment(
			array(
				'comment_type'         => 'comment url and id',
				'comment_content'      => 'This is a comment url and id test',
				'comment_author_url'   => 'https://example.com',
				'comment_author_email' => '',
				'comment_meta'         => array(
					'protocol'   => 'activitypub',
					'source_url' => 'https://example.com/url',
					'source_id'  => 'https://example.com/id',
				),
			)
		);

		$this->assertEquals( 'https://example.com/id', Comment::get_source_id( $comment_id ) );
		$this->assertEquals( 'https://example.com/id', Comment::get_source_id( $comment_id, false ) );
		$this->assertEquals( 'https://example.com/url', Comment::get_source_url( $comment_id ) );
		$this->assertEquals( 'https://example.com/url', Comment::get_source_url( $comment_id, false ) );
	}

	/**
	 * Test ability to federate comment.
	 *
	 * @dataProvider ability_to_federate_comment
	 *
	 * @param array $comment  Comment data.
	 * @param array $expected Expected result.
	 */
	public function test_check_ability_to_federate_comment( $comment, $expected ) {
		$comment_id = wp_insert_comment( $comment );
		$comment    = get_comment( $comment_id );

		$this->assertEquals( $expected['was_sent'], Comment::was_sent( $comment ) );
		$this->assertEquals( $expected['was_received'], Comment::was_received( $comment ) );
		$this->assertEquals( $expected['should_be_federated'], Comment::should_be_federated( $comment ) );
	}

	/**
	 * Test ability to federate threaded comment.
	 *
	 * @dataProvider ability_to_federate_threaded_comment
	 *
	 * @param array $parent_comment Parent comment data.
	 * @param array $comment Comment data.
	 * @param array $expected Expected result.
	 */
	public function test_check_ability_to_federate_threaded_comment( $parent_comment, $comment, $expected ) {
		$parent_comment_id         = wp_insert_comment( $parent_comment );
		$comment['comment_parent'] = $parent_comment_id;
		$comment_id                = wp_insert_comment( $comment );
		$comment                   = get_comment( $comment_id );

		$this->assertEquals( $expected['was_sent'], Comment::was_sent( $parent_comment_id ) );
		$this->assertEquals( $expected['was_received'], Comment::was_received( $parent_comment_id ) );
		$this->assertEquals( $expected['should_be_federated'], Comment::should_be_federated( $comment ) );
	}

	/**
	 * Comments on a post that was never federated must not be federated.
	 *
	 * Regression: an approved reply by an ActivityPub-enabled user on a private or
	 * non-ActivityPub post (one that was never federated itself) was sent to the public
	 * outbox, leaking private content (e.g. a private Sensei LMS message reply).
	 *
	 * @covers ::should_be_federated
	 */
	public function test_does_not_federate_comment_on_non_federated_post() {
		// A private post that was never federated (no activitypub_status meta).
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'private',
				'post_author' => 1,
			)
		);

		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'user_id'          => 1,
				'comment_approved' => '1',
				'comment_content'  => 'SECRET private reply',
			)
		);

		$this->assertFalse(
			Comment::should_be_federated( \get_comment( $comment_id ) ),
			'A comment on a post that was never federated must not be federated.'
		);
	}

	/**
	 * Comments on a federated post are federated.
	 *
	 * @covers ::should_be_federated
	 */
	public function test_federates_comment_on_federated_post() {
		$post_id = self::factory()->post->create( array( 'post_author' => 1 ) );
		\update_post_meta( $post_id, 'activitypub_status', ACTIVITYPUB_OBJECT_STATE_FEDERATED );

		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'user_id'          => 1,
				'comment_approved' => '1',
				'comment_content'  => 'A public reply',
			)
		);

		$this->assertTrue(
			Comment::should_be_federated( \get_comment( $comment_id ) ),
			'A comment on a federated post should be federated.'
		);
	}

	/**
	 * A comment that was already sent still federates even when its parent post
	 * is no longer federated, so its Update and Delete activities can reach
	 * remote copies.
	 *
	 * @covers ::should_be_federated
	 */
	public function test_federates_already_sent_comment_on_non_federated_post() {
		// A post that is not federated.
		$post_id = self::factory()->post->create( array( 'post_status' => 'private' ) );

		// A comment that was already sent to the Fediverse.
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'user_id'          => 1,
				'comment_approved' => '1',
				'comment_meta'     => array( 'activitypub_status' => ACTIVITYPUB_OBJECT_STATE_FEDERATED ),
			)
		);

		$this->assertTrue(
			Comment::should_be_federated( \get_comment( $comment_id ) ),
			'An already-sent comment must still federate even when its parent post is not federated.'
		);
	}

	/**
	 * A comment with a block of the plugin that did not come from the inbox is spam, whatever its status was.
	 *
	 * @covers ::pre_comment_approved
	 */
	public function test_plugin_blocks_from_outside_the_inbox_are_spam() {
		$base     = array(
			'comment_type'    => 'comment',
			'comment_post_ID' => self::factory()->post->create(),
		);
		$received = array( 'comment_meta' => array( 'protocol' => 'activitypub' ) );
		$plugin   = $base + array( 'comment_content' => 'Hi <!-- wp:activitypub/emoji {"url":"https://remote.example/x.png"} -->:x:<!-- /wp:activitypub/emoji -->' );
		$outside  = array(
			$plugin,
			// The parser accepts any whitespace before `wp:`.
			$base + array( 'comment_content' => 'Hi <!--   wp:activitypub/emoji {"url":"https://remote.example/x.png"} -->:x:<!--   /wp:activitypub/emoji -->' ),
			$base + array( 'comment_content' => "Hi <!--\n\twp:activitypub/image {\"url\":\"https://remote.example/x.png\"} /-->" ),
			// Nested in another block.
			$base + array( 'comment_content' => '<!-- wp:group --><div><!-- wp:activitypub/emoji {"url":"https://remote.example/x.png"} -->:x:<!-- /wp:activitypub/emoji --></div><!-- /wp:group -->' ),
		);
		$allowed = array(
			// Comment editors such as Verbum save core blocks.
			$base + array( 'comment_content' => '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' ),
			$base + array( 'comment_content' => 'Hi <!-- a note -->' ),
		);

		foreach ( array( 1, 0, '1' ) as $approved ) {
			foreach ( $outside as $comment_data ) {
				$this->assertSame( 'spam', Comment::pre_comment_approved( $approved, $comment_data ), $comment_data['comment_content'] );
				$this->assertSame( $approved, Comment::pre_comment_approved( $approved, $comment_data + $received ), $comment_data['comment_content'] );
			}
			foreach ( $allowed as $comment_data ) {
				$this->assertSame( $approved, Comment::pre_comment_approved( $approved, $comment_data ), $comment_data['comment_content'] );
			}
		}
		$this->assertSame( 'trash', Comment::pre_comment_approved( 'trash', $plugin ) );

		// Through core's wp_new_comment().
		\wp_set_current_user( 0 );
		\kses_init();
		\update_option( 'comment_moderation', '0' );
		\update_option( 'comment_previously_approved', '0' );
		\remove_action( 'check_comment_flood', 'check_comment_flood_db' );
		$comment_id = \wp_new_comment(
			\wp_slash(
				array(
					'comment_post_ID'      => self::factory()->post->create(),
					'comment_author'       => 'Visitor',
					'comment_author_email' => 'visitor@example.com',
					'comment_author_url'   => '',
					'comment_content'      => $plugin['comment_content'],
				)
			),
			true
		);
		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );

		$this->assertIsInt( $comment_id );
		$this->assertSame( 'spam', \wp_get_comment_status( $comment_id ) );
	}

	/**
	 * Test pre_comment_approved.
	 *
	 * @covers ::pre_comment_approved
	 */
	public function test_pre_comment_approved() {
		// Disable flood control.
		\remove_action( 'check_comment_flood', 'check_comment_flood_db' );

		$post_id = \wp_insert_post(
			array(
				'post_title'   => 'Test Post',
				'post_content' => 'This is a test post.',
				'post_status'  => 'publish',
				'post_author'  => 1,
			)
		);

		$comment_id_to_approve = \wp_new_comment(
			array(
				'comment_type'         => 'comment',
				'comment_content'      => 'This is a comment to approve.',
				'comment_author'       => 'Approved',
				'comment_author_url'   => 'https://example.com/@approved',
				'comment_post_ID'      => $post_id,
				'comment_author_email' => 'approved@example.com',
				'comment_meta'         => array(
					'protocol'                     => 'activitypub',
					'_activitypub_remote_actor_id' => 1,
				),
			)
		);

		$comment_to_approve = \get_comment( $comment_id_to_approve );
		$this->assertEquals( '0', $comment_to_approve->comment_approved );

		\wp_set_comment_status( $comment_id_to_approve, 'approve' );
		$comment_to_approve = \get_comment( $comment_id_to_approve );
		$this->assertEquals( '1', $comment_to_approve->comment_approved );

		$comment_id_autoapproved = \wp_new_comment(
			array(
				'comment_type'         => 'comment',
				'comment_content'      => 'This is another comment to approve.',
				'comment_author'       => 'Approved',
				'comment_author_url'   => 'https://example.com/@approved',
				'comment_post_ID'      => $post_id,
				'comment_author_email' => 'approved@example.com',
				'comment_meta'         => array(
					'protocol'                     => 'activitypub',
					'_activitypub_remote_actor_id' => 1,
				),
			)
		);

		$comment_autoapproved = \get_comment( $comment_id_autoapproved );
		$this->assertEquals( '1', $comment_autoapproved->comment_approved );

		\remove_filter( 'pre_comment_approved', array( 'Activitypub\Comment', 'pre_comment_approved' ), 11 );

		$comment_id_core = \wp_new_comment(
			array(
				'comment_type'         => 'comment',
				'comment_content'      => 'This is final comment.',
				'comment_author'       => 'Approved',
				'comment_author_url'   => 'https://example.com/@approved',
				'comment_post_ID'      => $post_id,
				'comment_author_email' => 'approved@example.com',
				'comment_meta'         => array(
					'protocol'                     => 'activitypub',
					'_activitypub_remote_actor_id' => 1,
				),
			)
		);

		// Core approves it on its own, it matches the name and the email, which is the verified WebFinger handle.
		$comment_core = \get_comment( $comment_id_core );
		$this->assertEquals( '1', $comment_core->comment_approved );

		// Restore flood control.
		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	}

	/**
	 * Test that an approved like does not count as a previously approved comment.
	 *
	 * A previously approved reaction (like, repost, quote) should not cause a
	 * later normal reply from the same actor to be auto-approved.
	 *
	 * @covers ::pre_comment_approved
	 * @covers ::check_previous_comment_approval
	 */
	public function test_pre_comment_approved_ignores_reactions() {
		// Disable flood control.
		\remove_action( 'check_comment_flood', 'check_comment_flood_db' );

		$previous = \get_option( 'comment_previously_approved' );
		\update_option( 'comment_previously_approved', '1' );

		$post_id = \wp_insert_post(
			array(
				'post_title'   => 'Test Post',
				'post_content' => 'This is a test post.',
				'post_status'  => 'publish',
				'post_author'  => 1,
			)
		);

		// Approved like from a remote actor. This must not count as a previously approved comment.
		\wp_insert_comment(
			array(
				'comment_type'         => 'like',
				'comment_approved'     => '1',
				'comment_content'      => 'Liked this!',
				'comment_author'       => 'Approved',
				'comment_author_url'   => 'https://example.com/@approved',
				'comment_post_ID'      => $post_id,
				'comment_author_email' => 'approved@example.com',
				'comment_meta'         => array(
					'protocol'                     => 'activitypub',
					'_activitypub_remote_actor_id' => 1,
				),
			)
		);

		// A normal reply from the same actor must still be held for moderation.
		$reply_id = \wp_new_comment(
			array(
				'comment_type'         => 'comment',
				'comment_content'      => 'This reply should not be auto-approved.',
				'comment_author'       => 'Approved',
				'comment_author_url'   => 'https://example.com/@approved',
				'comment_post_ID'      => $post_id,
				'comment_author_email' => 'approved@example.com',
				'comment_meta'         => array(
					'protocol'                     => 'activitypub',
					'_activitypub_remote_actor_id' => 1,
				),
			)
		);

		$reply = \get_comment( $reply_id );
		$this->assertEquals( '0', $reply->comment_approved );

		// Restore the option and flood control.
		\update_option( 'comment_previously_approved', $previous );
		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	}

	/**
	 * A copied name and URL do not count as previously approved.
	 *
	 * Both come from the actor document. The email is the WebFinger handle of the signed actor,
	 * so another actor has another email.
	 *
	 * @covers ::pre_comment_approved
	 * @covers ::check_previous_comment_approval
	 */
	public function test_pre_comment_approved_ignores_copied_name_and_url() {
		\remove_action( 'check_comment_flood', 'check_comment_flood_db' );
		\update_option( 'comment_previously_approved', '1' );

		$post_id = self::factory()->post->create();

		$this->new_remote_comment( $post_id, 'approved@example.com', 'Hello.', true );

		$spoof = $this->new_remote_comment( $post_id, 'mallory@attacker.example', 'Not from the approved author.' );
		$this->assertSame( '0', \get_comment( $spoof )->comment_approved );

		$genuine = $this->new_remote_comment( $post_id, 'approved@example.com', 'From the approved author.' );
		$this->assertSame( '1', \get_comment( $genuine )->comment_approved );

		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	}

	/**
	 * The name and handle of an approved Fediverse commenter do not approve a comment from the form.
	 *
	 * The handle is the email of a federated comment and it is public, so an email that is the
	 * handle of an approved Fediverse comment approves no comment from the form.
	 *
	 * @covers ::pre_comment_approved
	 * @covers ::check_previous_comment_approval
	 */
	public function test_pre_comment_approved_ignores_federated_history_for_the_form() {
		\remove_action( 'check_comment_flood', 'check_comment_flood_db' );
		\update_option( 'comment_previously_approved', '1' );

		$post_id = self::factory()->post->create();

		$this->new_remote_comment( $post_id, 'approved@example.com', 'Hello.', true );

		$form = array(
			'comment_type'         => 'comment',
			'comment_content'      => 'From the comment form.',
			'comment_author'       => 'Approved',
			'comment_author_email' => 'approved@example.com',
			'comment_author_url'   => '',
			'comment_post_ID'      => $post_id,
		);

		$spoof = \wp_new_comment( $form );
		$this->assertSame( '0', \get_comment( $spoof )->comment_approved, 'Federated history must not approve a comment from the form.' );

		// An approved comment from the form with the same email but another name does not count either.
		$other = \wp_new_comment( \array_merge( $form, array( 'comment_author' => 'Other' ) ) );
		\wp_set_comment_status( $other, 'approve' );
		$form['comment_content'] = 'Under the approved name.';
		$this->assertSame( '0', \get_comment( \wp_new_comment( $form ) )->comment_approved, 'The name has to match, as in core.' );

		// The email is a Fediverse handle, so even a comment from the form that a moderator approved does not count.
		\wp_set_comment_status( $spoof, 'approve' );
		$form['comment_content'] = 'Again from the comment form.';
		$again                   = \wp_new_comment( $form );
		$this->assertSame( '0', \get_comment( $again )->comment_approved );

		// An approval from another filter stays, even without history.
		$approve = static function () {
			return 1;
		};
		\add_filter( 'pre_comment_approved', $approve, 5 );
		\update_option( 'comment_moderation', '1' );
		$form['comment_author_email'] = 'new@example.com';
		$this->assertSame( '1', \get_comment( \wp_new_comment( $form ) )->comment_approved, 'Another filter decides on its own.' );
		\remove_filter( 'pre_comment_approved', $approve, 5 );

		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	}

	/**
	 * Approved comments and new comments for core's previously approved check.
	 *
	 * @return array[] The approved comments, the new comment data and whether the new comment is approved.
	 */
	public function previously_approved_provider() {
		$form = array(
			'comment_type'         => 'comment',
			'comment_author'       => 'Approved',
			'comment_author_email' => 'approved@example.com',
		);

		$fediverse                 = $form;
		$fediverse['comment_meta'] = array(
			'protocol'                     => 'activitypub',
			'_activitypub_remote_actor_id' => 101,
		);

		$other_actor = $fediverse;
		$other_actor['comment_meta']['_activitypub_remote_actor_id'] = 202;

		$unknown_actor = $fediverse;
		unset( $unknown_actor['comment_meta']['_activitypub_remote_actor_id'] );

		$other_handle                         = $fediverse;
		$other_handle['comment_author_email'] = 'mallory@attacker.example';
		$other_handle['comment_meta']['_activitypub_remote_actor_id'] = 303;

		$mallory                   = $other_actor;
		$mallory['comment_author'] = 'Mallory';

		$webmention                 = $form;
		$webmention['comment_meta'] = array( 'protocol' => 'webmention' );

		return array(
			'same actor'                         => array( array( $fediverse ), $fediverse, '1' ),
			'other actor with the same handle'   => array( array( $fediverse ), $other_actor, '0' ),
			'unknown actor'                      => array( array( $fediverse ), $unknown_actor, '0' ),
			'other name'                         => array( array( $fediverse ), \array_merge( $fediverse, array( 'comment_author' => 'Other' ) ), '0' ),
			'copied name with another handle'    => array( array( $fediverse ), $other_handle, '0' ),
			'only a like'                        => array( array( \array_merge( $fediverse, array( 'comment_type' => 'like' ) ) ), $fediverse, '0' ),
			'only a quote'                       => array( array( \array_merge( $fediverse, array( 'comment_type' => 'quote' ) ) ), $fediverse, '0' ),
			'nothing approved'                   => array( array(), $fediverse, '0' ),
			'form with the handle'               => array( array( $fediverse ), $form, '0' ),
			'form with the handle in upper case' => array( array( $fediverse ), \array_merge( $form, array( 'comment_author_email' => 'Approved@Example.com' ) ), '0' ),
			'review with the handle'             => array( array( $fediverse ), \array_merge( $form, array( 'comment_type' => 'review' ) ), '0' ),
			'form after form'                    => array( array( $form ), $form, '1' ),
			'review after form'                  => array( array( $form ), \array_merge( $form, array( 'comment_type' => 'review' ) ), '1' ),
			'form after another name'            => array( array( $form ), \array_merge( $form, array( 'comment_author' => 'Other' ) ), '0' ),
			'fediverse after form'               => array( array( $form ), $fediverse, '0' ),
			'webmention after webmention'        => array( array( $webmention ), $webmention, '1' ),
			'other actor renamed to the name'    => array( array( $fediverse, $mallory ), $other_actor, '0' ),
		);
	}

	/**
	 * Test core's previously approved check with Fediverse and other comments.
	 *
	 * @dataProvider previously_approved_provider
	 * @covers ::check_previous_comment_approval
	 *
	 * @param array[] $approved The approved comments.
	 * @param array   $comment  The new comment data.
	 * @param string  $expected The approval status of the new comment.
	 */
	public function test_previously_approved( $approved, $comment, $expected ) {
		\remove_action( 'check_comment_flood', 'check_comment_flood_db' );
		\update_option( 'comment_previously_approved', '1' );

		$fields = array(
			'comment_post_ID'    => self::factory()->post->create(),
			'comment_author_url' => '',
		);

		foreach ( $approved as $approved_comment ) {
			\wp_insert_comment(
				\array_merge(
					$approved_comment,
					$fields,
					array(
						'comment_content'  => 'Approved earlier.',
						'comment_approved' => '1',
					)
				)
			);
		}

		$comment_id = \wp_new_comment( \array_merge( $comment, $fields, array( 'comment_content' => 'New comment.' ) ) );

		$this->assertSame( $expected, \get_comment( $comment_id )->comment_approved );

		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	}

	/**
	 * Pingbacks have no email and are left to core.
	 *
	 * @covers ::check_previous_comment_approval
	 */
	public function test_previously_approved_leaves_pingbacks_to_core() {
		\update_option( 'comment_previously_approved', '1' );

		$pingback = array(
			'comment_type'         => 'pingback',
			'comment_author'       => 'Example',
			'comment_author_email' => '',
		);

		$this->assertSame( 1, Comment::check_previous_comment_approval( 1, $pingback ) );
	}

	/**
	 * Comments with the type `''` are checked like comments with the type `comment`.
	 *
	 * WordPress.com does not set core's `comment` default, so replies there have the type `''`,
	 * both the stored ones and the new ones.
	 *
	 * @covers ::check_previous_comment_approval
	 */
	public function test_check_previous_comment_approval_with_empty_type() {
		global $wpdb;

		\remove_action( 'check_comment_flood', 'check_comment_flood_db' );
		\update_option( 'comment_previously_approved', '1' );

		$post_id     = self::factory()->post->create();
		$approved_id = $this->new_remote_comment( $post_id, 'approved@example.com', 'Hello.', true );
		$wpdb->update( $wpdb->comments, array( 'comment_type' => '' ), array( 'comment_ID' => $approved_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$comment = array(
			'comment_type'         => '',
			'comment_author'       => 'Approved',
			'comment_author_email' => 'approved@example.com',
			'comment_meta'         => array(
				'protocol'                     => 'activitypub',
				'_activitypub_remote_actor_id' => \get_comment_meta( $approved_id, '_activitypub_remote_actor_id', true ),
			),
		);

		$this->assertSame( 1, Comment::check_previous_comment_approval( 1, $comment ), 'A stored reply with the type "" counts for a Fediverse reply.' );

		unset( $comment['comment_meta'] );
		$this->assertSame( 0, Comment::check_previous_comment_approval( 1, $comment ), 'Federated history must not approve a comment from the form.' );

		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	}

	/**
	 * Core's moderation rules hold for a previously approved author.
	 *
	 * @dataProvider moderation_rule_provider
	 * @covers ::pre_comment_approved
	 *
	 * @param string $option  The option to set.
	 * @param string $value   The option value.
	 * @param string $content The comment content.
	 */
	public function test_pre_comment_approved_keeps_core_moderation( $option, $value, $content ) {
		\remove_action( 'check_comment_flood', 'check_comment_flood_db' );
		\update_option( 'comment_previously_approved', '1' );

		$post_id = self::factory()->post->create();

		$this->new_remote_comment( $post_id, 'approved@example.com', 'Hello.', true );

		\update_option( $option, $value );

		$held = $this->new_remote_comment( $post_id, 'approved@example.com', $content );
		$this->assertSame( '0', \get_comment( $held )->comment_approved );

		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	}

	/**
	 * Core's moderation rules.
	 *
	 * @return array[] The option, its value and the comment content.
	 */
	public function moderation_rule_provider() {
		return array(
			'manual approval' => array( 'comment_moderation', '1', 'A plain reply.' ),
			'moderation key'  => array( 'moderation_keys', 'casino', 'Visit the casino.' ),
			'too many links'  => array( 'comment_max_links', '2', '<a href="https://a.example/">a</a> <a href="https://b.example/">b</a> <a href="https://c.example/">c</a>' ),
		);
	}

	/**
	 * A spam verdict stays for a previously approved author, as it does for a normal comment.
	 *
	 * Only comments on remote posts and auto-approved reactions override it.
	 *
	 * @covers ::pre_comment_approved
	 */
	public function test_pre_comment_approved_keeps_spam_for_approved_author() {
		\remove_action( 'check_comment_flood', 'check_comment_flood_db' );
		\update_option( 'comment_previously_approved', '1' );

		$post_id = self::factory()->post->create();

		$this->new_remote_comment( $post_id, 'approved@example.com', 'Hello.', true );

		$comment_data = array(
			'comment_post_ID'      => $post_id,
			'comment_author'       => 'Approved',
			'comment_author_email' => 'approved@example.com',
			'comment_author_url'   => 'https://example.com/@approved',
			'comment_content'      => 'A reply.',
			'comment_author_IP'    => '',
			'comment_agent'        => '',
			'comment_type'         => 'comment',
			'comment_meta'         => array(
				'protocol' => 'activitypub',
			),
		);

		$this->assertSame( 'spam', Comment::pre_comment_approved( 'spam', $comment_data ) );

		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	}

	/**
	 * Add a federated comment, with the same name and URL for every author.
	 *
	 * @param int    $post_id The post ID.
	 * @param string $email   The comment author email, the WebFinger handle.
	 * @param string $content The comment content.
	 * @param bool   $approve Optional. Whether to approve the comment after it was added. Default false.
	 *
	 * @return int The comment ID.
	 */
	private function new_remote_comment( $post_id, $email, $content, $approve = false ) {
		$comment_id = \wp_new_comment(
			array(
				'comment_type'         => 'comment',
				'comment_content'      => $content,
				'comment_author'       => 'Approved',
				'comment_author_url'   => 'https://example.com/@approved',
				'comment_author_email' => $email,
				'comment_post_ID'      => $post_id,
				'comment_meta'         => array(
					'protocol'                     => 'activitypub',
					'_activitypub_remote_actor_id' => \absint( \crc32( $email ) ),
				),
			)
		);

		if ( $approve ) {
			\wp_set_comment_status( $comment_id, 'approve' );
		}

		return $comment_id;
	}

	/**
	 * Test pre_wp_update_comment_count_now.
	 *
	 * @covers ::pre_wp_update_comment_count_now
	 */
	public function test_pre_wp_update_comment_count_now() {
		$post_id = self::factory()->post->create(
			array(
				'post_author' => 1,
			)
		);

		// Case 1: $new is null, no approved comments of non-ActivityPub types.
		$this->assertSame( 0, Comment::pre_wp_update_comment_count_now( null, 0, $post_id ) );

		// Case 2: $new is null, approved comments of non-ActivityPub types exist.
		self::factory()->comment->create_post_comments( $post_id, 2, array( 'comment_approved' => '1' ) );
		$this->assertSame( 2, Comment::pre_wp_update_comment_count_now( null, 0, $post_id ) );

		// Case 3: $new is null, mix of ActivityPub and non-ActivityPub approved comments.
		self::factory()->comment->create_post_comments(
			$post_id,
			3,
			array(
				'comment_approved' => '1',
				'comment_type'     => 'like',
			)
		);
		self::factory()->comment->create_post_comments( $post_id, 3, array( 'comment_approved' => '1' ) );
		$this->assertSame( 5, Comment::pre_wp_update_comment_count_now( null, 0, $post_id ) );

		// Case 4: $new is not null (set by another filter), should return $new unmodified.
		$this->assertSame( 10, Comment::pre_wp_update_comment_count_now( 10, 0, $post_id ) );

		// Case 5: Other plugins can exclude additional types via the filter.
		$add_note = function ( $types ) {
			$types[] = 'note';
			return $types;
		};
		\add_filter( 'activitypub_excluded_comment_types', $add_note );

		self::factory()->comment->create_post_comments(
			$post_id,
			2,
			array(
				'comment_approved' => '1',
				'comment_type'     => 'note',
			)
		);
		// 5 regular + 2 note + 3 like = 10 total, but like and note excluded = 5.
		$this->assertSame( 5, Comment::pre_wp_update_comment_count_now( null, 0, $post_id ) );

		\remove_filter( 'activitypub_excluded_comment_types', $add_note );

		// Case 6: Without the filter, 'note' types are counted normally.
		// 5 regular + 2 note = 7 (only like excluded).
		$this->assertSame( 7, Comment::pre_wp_update_comment_count_now( null, 0, $post_id ) );
	}

	/**
	 * Data provider for test_check_ability_to_federate_comment.
	 */
	public function ability_to_federate_comment() {
		return array(
			array(
				'comment'  => array(
					'comment_type'         => 'comment',
					'comment_content'      => 'This is a received comment.',
					'comment_author_url'   => 'https://example.com',
					'comment_author_email' => '',
					'comment_meta'         => array(
						'protocol' => 'activitypub',
					),
				),
				'expected' => array(
					'was_sent'            => false,
					'was_received'        => true,
					'should_be_federated' => false,
				),
			),
			array(
				'comment'  => array(
					'user_id'              => 1,
					'comment_type'         => 'comment',
					'comment_content'      => 'This is a sent comment.',
					'comment_author_url'   => 'https://example.com',
					'comment_author_email' => '',
					'comment_meta'         => array(
						'activitypub_status' => ACTIVITYPUB_OBJECT_STATE_PENDING,
					),
				),
				'expected' => array(
					'was_sent'            => true,
					'was_received'        => false,
					'should_be_federated' => true,
				),
			),
			array(
				'comment'  => array(
					'comment_type'         => 'comment',
					'comment_content'      => 'This is a comment that is neither sent nor received.',
					'comment_author_url'   => 'https://example.com',
					'comment_author_email' => '',
				),
				'expected' => array(
					'was_sent'            => false,
					'was_received'        => false,
					'should_be_federated' => false,
				),
			),
		);
	}

	/**
	 * Data provider for test_check_ability_to_federate_threaded_comment.
	 */
	public function ability_to_federate_threaded_comment() {
		return array(
			array(
				'parent_comment' => array(
					'comment_type'         => 'comment',
					'comment_content'      => 'This is a parent comment.',
					'comment_author_url'   => 'https://example.com',
					'comment_author_email' => '',
					'comment_meta'         => array(
						'protocol' => 'activitypub',
					),
				),
				'comment'        => array(
					'comment_type'         => 'comment',
					'comment_content'      => 'This is a regular comment.',
					'comment_author_url'   => 'https://example.com',
					'comment_author_email' => '',
					'comment_meta'         => array(
						'protocol' => 'activitypub',
					),
				),
				'expected'       => array(
					'was_sent'            => false,
					'was_received'        => true,
					'should_be_federated' => false,
				),
			),
			array(
				'parent_comment' => array(
					'comment_type'         => 'comment',
					'comment_content'      => 'This is another parent comment.',
					'comment_author_url'   => 'https://example.com',
					'comment_author_email' => '',
					'comment_meta'         => array(
						'protocol' => 'activitypub',
					),
				),
				'comment'        => array(
					'user_id'              => 1,
					'comment_type'         => 'comment',
					'comment_content'      => 'This is another comment.',
					'comment_author_url'   => 'https://example.com',
					'comment_author_email' => '',
					'comment_meta'         => array(
						'activitypub_status' => ACTIVITYPUB_OBJECT_STATE_PENDING,
					),
				),
				'expected'       => array(
					'was_sent'            => false,
					'was_received'        => true,
					'should_be_federated' => true,
				),
			),
			array(
				'parent_comment' => array(
					'user_id'              => 1,
					'comment_type'         => 'comment',
					'comment_content'      => 'This is yet another parent comment.',
					'comment_author_url'   => 'https://example.com',
					'comment_author_email' => '',
					'comment_meta'         => array(
						'activitypub_status' => ACTIVITYPUB_OBJECT_STATE_FEDERATED,
					),
				),
				'comment'        => array(
					'user_id'              => 1,
					'comment_type'         => 'comment',
					'comment_content'      => 'This is yet another comment.',
					'comment_author_url'   => 'https://example.com',
					'comment_author_email' => '',
					'comment_meta'         => array(
						'activitypub_status' => ACTIVITYPUB_OBJECT_STATE_PENDING,
					),
				),
				'expected'       => array(
					'was_sent'            => true,
					'was_received'        => false,
					'should_be_federated' => true,
				),
			),
			array(
				'parent_comment' => array(
					'comment_type'         => 'comment',
					'comment_content'      => 'This is a fourth parent comment.',
					'comment_author_url'   => 'https://example.com',
					'comment_author_email' => '',
				),
				'comment'        => array(
					'comment_type'         => 'comment',
					'comment_content'      => 'This is a fourth comment.',
					'comment_author_url'   => 'https://example.com',
					'comment_author_email' => '',
				),
				'expected'       => array(
					'was_sent'            => false,
					'was_received'        => false,
					'should_be_federated' => false,
				),
			),
			array(
				'parent_comment' => array(
					'comment_type'         => 'comment',
					'comment_content'      => 'This is a fifth comment I think.',
					'comment_author_url'   => 'https://example.com',
					'comment_author_email' => '',
				),
				'comment'        => array(
					'user_id'              => 1,
					'comment_type'         => 'comment',
					'comment_content'      => 'This is a comment that is not a duplicate.',
					'comment_author_url'   => 'https://example.com',
					'comment_author_email' => '',
				),
				'expected'       => array(
					'was_sent'            => false,
					'was_received'        => false,
					'should_be_federated' => false,
				),
			),
			// This should not be possible, but we test it anyway.
			array(
				'parent_comment' => array(
					'user_id'              => 1,
					'comment_type'         => 'comment',
					'comment_content'      => 'This is a parent comment that should not be possible.',
					'comment_author_url'   => 'https://example.com',
					'comment_author_email' => '',
					'comment_meta'         => array(
						'activitypub_status' => ACTIVITYPUB_OBJECT_STATE_FEDERATED,
					),
				),
				'comment'        => array(
					'comment_type'         => 'comment',
					'comment_content'      => 'This is a comment that should not be possible.',
					'comment_author_url'   => 'https://example.com',
					'comment_author_email' => '',
				),
				'expected'       => array(
					'was_sent'            => true,
					'was_received'        => false,
					'should_be_federated' => false,
				),
			),
		);
	}

	/**
	 * Test get_comment_type_by_activity_type method.
	 *
	 * @covers ::get_comment_type_by_activity_type
	 */
	public function test_get_comment_type_by_activity_type() {
		// Test Like activity type.
		$comment_type = Comment::get_comment_type_by_activity_type( 'Like' );
		$this->assertIsArray( $comment_type );
		$this->assertEquals( 'like', $comment_type['type'] );
		$this->assertEquals( 'Like', $comment_type['singular'] );
		$this->assertEquals( 'Likes', $comment_type['label'] );
		$this->assertContains( 'like', $comment_type['activity_types'] );

		// Test Announce activity type.
		$comment_type = Comment::get_comment_type_by_activity_type( 'Announce' );
		$this->assertIsArray( $comment_type );
		$this->assertEquals( 'repost', $comment_type['type'] );
		$this->assertEquals( 'Repost', $comment_type['singular'] );
		$this->assertEquals( 'Reposts', $comment_type['label'] );
		$this->assertContains( 'announce', $comment_type['activity_types'] );

		// Test case insensitivity.
		$comment_type = Comment::get_comment_type_by_activity_type( 'like' );
		$this->assertIsArray( $comment_type );
		$this->assertEquals( 'like', $comment_type['type'] );

		$comment_type = Comment::get_comment_type_by_activity_type( 'ANNOUNCE' );
		$this->assertIsArray( $comment_type );
		$this->assertEquals( 'repost', $comment_type['type'] );

		// Test invalid activity type.
		$comment_type = Comment::get_comment_type_by_activity_type( 'InvalidType' );
		$this->assertNull( $comment_type );

		// Test empty activity type.
		$comment_type = Comment::get_comment_type_by_activity_type( '' );
		$this->assertNull( $comment_type );
	}

	/**
	 * Test is_registered_comment_type.
	 *
	 * @covers ::is_registered_comment_type
	 */
	public function test_is_registered_comment_type() {
		// Test registered types (these are registered in Comment::register_comment_types()).
		$this->assertTrue( Comment::is_registered_comment_type( 'repost' ) );
		$this->assertTrue( Comment::is_registered_comment_type( 'like' ) );

		// Test case insensitivity.
		$this->assertTrue( Comment::is_registered_comment_type( 'REPOST' ) );
		$this->assertTrue( Comment::is_registered_comment_type( 'Like' ) );

		// Test with spaces and special characters (sanitize_key removes these).
		$this->assertTrue( Comment::is_registered_comment_type( ' repost ' ) );
		$this->assertTrue( Comment::is_registered_comment_type( 'like!' ) );

		// Test unregistered types.
		$this->assertFalse( Comment::is_registered_comment_type( 'nonexistent' ) );
		$this->assertFalse( Comment::is_registered_comment_type( '' ) );
		$this->assertFalse( Comment::is_registered_comment_type( 'comment' ) );
	}

	/**
	 * Test get_comment_type_slugs.
	 *
	 * @covers ::get_comment_type_slugs
	 */
	public function test_get_comment_type_slugs() {
		// Get the registered slugs.
		$slugs = Comment::get_comment_type_slugs();

		// Test that we get an array.
		$this->assertIsArray( $slugs );

		// Test that the array is not empty.
		$this->assertNotEmpty( $slugs );

		// Test that it contains the expected default types.
		$this->assertContains( 'repost', $slugs );
		$this->assertContains( 'like', $slugs );

		// Test that the array only contains strings.
		foreach ( $slugs as $slug ) {
			$this->assertIsString( $slug );
		}

		// Test that there are no duplicate slugs.
		$this->assertEquals( count( $slugs ), count( array_unique( $slugs ) ) );
	}

	/**
	 * Likes and reposts are reactions, a quote has its own content and is not.
	 *
	 * @covers ::get_comment_type_slugs
	 */
	public function test_get_comment_type_slugs_by_reaction() {
		global $activitypub_comment_types;

		$reactions = Comment::get_comment_type_slugs( array( 'reaction' => true ) );
		$this->assertContains( 'like', $reactions );
		$this->assertContains( 'repost', $reactions );
		$this->assertNotContains( 'quote', $reactions );
		$this->assertContains( 'quote', Comment::get_comment_type_slugs( array( 'reaction' => false ) ) );

		// A type registered without the argument stays a reaction, as all types were before.
		\Activitypub\register_comment_type( 'test_reaction' );
		$this->assertContains( 'test_reaction', Comment::get_comment_type_slugs( array( 'reaction' => true ) ) );

		unset( $activitypub_comment_types['test_reaction'] );
	}

	/**
	 * Replies to a quote are shown under it, and the count matches the list.
	 *
	 * @covers ::comment_query
	 * @covers ::pre_wp_update_comment_count_now
	 */
	public function test_replies_to_quote_are_listed_and_counted() {
		$post_id = self::factory()->post->create();

		$comment = array(
			'comment_post_ID'  => $post_id,
			'comment_approved' => '1',
		);

		$quote_id  = self::factory()->comment->create( \array_merge( $comment, array( 'comment_type' => 'quote' ) ) );
		$reply_id  = self::factory()->comment->create( \array_merge( $comment, array( 'comment_parent' => $quote_id ) ) );
		$answer_id = self::factory()->comment->create( \array_merge( $comment, array( 'comment_parent' => $reply_id ) ) );
		$like_id   = self::factory()->comment->create( \array_merge( $comment, array( 'comment_type' => 'like' ) ) );

		$this->go_to( \get_permalink( $post_id ) );

		// The threaded walker drops every comment whose parent is not in the list.
		$html = \wp_list_comments(
			array(
				'echo'      => false,
				'max_depth' => 5,
			),
			\get_comments( array( 'post_id' => $post_id ) )
		);

		foreach ( array( $quote_id, $reply_id, $answer_id ) as $comment_id ) {
			$this->assertStringContainsString( 'id="comment-' . $comment_id . '"', $html );
		}
		$this->assertStringNotContainsString( 'id="comment-' . $like_id . '"', $html );

		$this->assertSame( 3, \substr_count( $html, 'id="comment-' ) );
		$this->assertEquals( 3, \get_comments_number( $post_id ) );
	}

	/**
	 * Regression: get_comment_types() must coerce null to an empty array.
	 *
	 * $activitypub_comment_types can be null until comment types are registered
	 * (for example via Comment::register_comment_types()), which isn't
	 * guaranteed on every request. array_keys( null ) fatals under PHP 8+,
	 * so callers must see an array either way.
	 *
	 * @covers ::get_comment_types
	 * @covers ::get_comment_type_slugs
	 */
	public function test_get_comment_types_returns_array_when_global_is_null() {
		global $activitypub_comment_types;

		$backup                    = $activitypub_comment_types;
		$activitypub_comment_types = null;

		try {
			$result = Comment::get_comment_types();
			$this->assertIsArray( $result );
			$this->assertSame( array(), $result );

			// And the downstream call that triggered the original crash.
			$slugs = Comment::get_comment_type_slugs();
			$this->assertIsArray( $slugs );
			$this->assertSame( array(), $slugs );
		} finally {
			$activitypub_comment_types = $backup;
		}
	}

	/**
	 * Test object_id_to_comment method.
	 *
	 * @covers ::object_id_to_comment
	 */
	public function test_object_id_to_comment() {
		$source_id = 'https://example.com/1';

		// No comment with the same source_id.
		$comment_0 = Comment::object_id_to_comment( $source_id );
		$this->assertFalse( $comment_0 );

		// Create a comment with the same source_id.
		$id_1 = self::factory()->comment->create();
		add_comment_meta( $id_1, 'source_id', $source_id, true );

		// Get the comment with the same source_id.
		$comment_1 = Comment::object_id_to_comment( $source_id );
		$this->assertEquals( $id_1, $comment_1->comment_ID );

		// Create another comment with the same source_id.
		$id_2 = self::factory()->comment->create(
			array(
				'comment_date' => '2024-01-01 00:00:00',
			)
		);
		add_comment_meta( $id_2, 'source_id', $source_id, true );

		// Get the comment with the same source_id.
		$comment_2 = Comment::object_id_to_comment( $source_id );
		$this->assertEquals( $id_1, $comment_2->comment_ID );

		// Create another comment with the same source_id.
		$id_3 = self::factory()->comment->create(
			array(
				'comment_date' => '2024-01-01 00:00:00',
			)
		);
		add_comment_meta( $id_3, 'source_id', $source_id, true );

		// Get the comment with the same source_id.
		$comment_3 = Comment::object_id_to_comment( $source_id );
		$this->assertEquals( $id_1, $comment_3->comment_ID );
	}

	/**
	 * Test that object_id_to_comment only finds the exact ID.
	 *
	 * @covers ::object_id_to_comment
	 * @dataProvider lookalike_uri_provider
	 *
	 * @param string $stored    The stored ID.
	 * @param string $requested The requested ID.
	 */
	public function test_object_id_to_comment_matches_exact_id( $stored, $requested ) {
		$comment_id = self::factory()->comment->create( array( 'comment_date' => '2024-01-01 00:00:00' ) );
		\add_comment_meta( $comment_id, 'source_id', \esc_url_raw( $stored ) );

		$this->assertFalse( Comment::object_id_to_comment( \esc_url_raw( $requested ), array( 'status' => 'any' ) ) );

		// The other host's own comment, older and newer than the first one.
		$other_id = self::factory()->comment->create( array( 'comment_date' => '2023-01-01 00:00:00' ) );
		\add_comment_meta( $other_id, 'source_id', \esc_url_raw( $requested ) );
		$this->assertEquals( $other_id, Comment::object_id_to_comment( \esc_url_raw( $requested ) )->comment_ID );

		\wp_update_comment(
			array(
				'comment_ID'   => $other_id,
				'comment_date' => '2025-01-01 00:00:00',
			)
		);
		$this->assertEquals( $other_id, Comment::object_id_to_comment( \esc_url_raw( $requested ) )->comment_ID );
		$this->assertEquals( $comment_id, Comment::object_id_to_comment( \esc_url_raw( $stored ) )->comment_ID );
	}

	/**
	 * An empty ID finds no comment, even when comments with a source_id exist.
	 *
	 * @covers ::object_id_to_comment
	 */
	public function test_object_id_to_comment_with_empty_id() {
		$comment_id = self::factory()->comment->create();
		\add_comment_meta( $comment_id, 'source_id', 'https://example.com/1' );

		$this->assertFalse( Comment::object_id_to_comment( '' ) );
		$this->assertFalse( Comment::object_id_to_comment( null, array( 'status' => 'any' ) ) );
	}

	/**
	 * Test pre_comment_approved filter.
	 *
	 * @covers ::pre_comment_approved
	 */
	public function test_pre_comment_approved_filter() {
		\add_option( 'activitypub_auto_approve_reactions', '1' );

		$post_id = self::factory()->post->create();

		$comment_data = array(
			'comment_post_ID'      => $post_id,
			'comment_author'       => 'John Doe',
			'comment_author_email' => 'john@example.com',
			'comment_author_url'   => 'https://example.com',
			'comment_type'         => 'like',
			'comment_content'      => 'This is a like.',
			'comment_approved'     => 0,
		);
		$comment_id   = \wp_new_comment( $comment_data );
		\clean_comment_cache( $comment_id );
		$this->assertEquals( 1, \get_comment( $comment_id, 'ARRAY_A' )['comment_approved'] );

		// A quote is shown with its content in the comment list, so it is moderated like a reply.
		\remove_action( 'check_comment_flood', 'check_comment_flood_db' );
		\remove_filter( 'wp_is_comment_flood', 'wp_check_comment_flood' );
		$quote_id = \wp_new_comment(
			\array_merge(
				$comment_data,
				array(
					'comment_type'    => 'quote',
					'comment_content' => 'This is a quote.',
					'comment_meta'    => array(
						'protocol'                     => 'activitypub',
						'_activitypub_remote_actor_id' => 1,
					),
				)
			)
		);
		$this->assertEquals( 0, \get_comment( $quote_id, 'ARRAY_A' )['comment_approved'] );
		\wp_delete_comment( $quote_id, true );
		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );

		\delete_option( 'activitypub_auto_approve_reactions' );
		\wp_delete_comment( $comment_id, true );

		$comment_id = \wp_new_comment( $comment_data );
		$this->assertEquals( 0, \get_comment( $comment_id, 'ARRAY_A' )['comment_approved'] );
	}

	/**
	 * Test comment_feed_where.
	 *
	 * @covers ::comment_feed_where
	 */
	public function test_comment_feed_where() {
		$post_id = self::factory()->post->create();

		$core_comment_types = array(
			'comment',
			'pingback',
			'trackback',
		);

		$activitypub_comment_types = Comment::get_comment_type_slugs();

		$comment_types = \array_merge( $activitypub_comment_types, $core_comment_types );

		// Reactions are left out, types with their own content (quotes) are comments.
		$visible_types = \array_merge( $core_comment_types, Comment::get_comment_type_slugs( array( 'reaction' => false ) ) );
		$this->assertContains( 'quote', $visible_types );

		foreach ( $comment_types as $comment_type ) {
			self::factory()->comment->create(
				array(
					'comment_approved' => '1',
					'comment_content'  => 'This is a comment.',
					'comment_post_ID'  => $post_id,
					'comment_type'     => $comment_type,
				)
			);
		}

		$query = new \WP_Query(
			array(
				'feed'         => 'comments-rss2',
				'withcomments' => true,
			)
		);

		$this->assertSame( count( $visible_types ), $query->comment_count );
		$this->assertEqualSets( $visible_types, \wp_list_pluck( $query->comments, 'comment_type' ) );

		// Test what would happen if we don't filter comment_feed_where.
		\remove_filter( 'comment_feed_where', array( Comment::class, 'comment_feed_where' ) );
		$query->get_posts();

		$this->assertSame( count( $comment_types ), $query->comment_count ); // All comments are included.
		$this->assertEqualSets( $comment_types, \wp_list_pluck( $query->comments, 'comment_type' ) );

		// Restore the filter.
		\add_filter( 'comment_feed_where', array( Comment::class, 'comment_feed_where' ) );

		// Test filtering by comment type.
		foreach ( $activitypub_comment_types as $comment_type ) {
			\set_query_var( 'type', $comment_type );
			$query->get_posts();

			$this->assertSame( 1, $query->comment_count );
			$this->assertSame( $comment_type, $query->comments[0]->comment_type );
		}

		// Test filtering by comment type that doesn't exist.
		\set_query_var( 'type', 'foo_bar_baz_not_a_real_type' );
		$query->get_posts();

		$this->assertSame( count( $visible_types ), $query->comment_count );
		$this->assertEqualSets( $visible_types, \wp_list_pluck( $query->comments, 'comment_type' ) );

		// Clean up.
		\set_query_var( 'type', null );
	}

	/**
	 * Replies to remote posts stay out of the comments feed and the comment widgets.
	 *
	 * @covers ::comment_feed_where
	 * @covers ::widget_comments_args
	 */
	public function test_remote_post_replies_stay_out_of_public_lists() {
		// Comments on post types without comment support stay in the lists.
		\register_post_type( 'no_comment_support', array( 'supports' => array( 'title' ) ) );

		$comment_ids = array();
		foreach ( array( 'post', 'no_comment_support', Remote_Posts::POST_TYPE ) as $post_type ) {
			$comment_ids[ $post_type ] = self::factory()->comment->create(
				array(
					'comment_approved' => '1',
					'comment_post_ID'  => self::factory()->post->create( array( 'post_type' => $post_type ) ),
				)
			);
		}
		$expected = array( (string) $comment_ids['post'], (string) $comment_ids['no_comment_support'] );

		foreach ( array( null, 'all' ) as $type ) {
			\set_query_var( 'type', $type );
			$query = new \WP_Query(
				array(
					'feed'         => 'comments-rss2',
					'withcomments' => true,
				)
			);
			$this->assertEqualSets( $expected, \wp_list_pluck( $query->comments, 'comment_ID' ) );
		}
		\set_query_var( 'type', null );

		$args = \apply_filters( 'widget_comments_args', array( 'post_status' => 'publish' ), array() );
		$this->assertEqualSets( $expected, \wp_list_pluck( \get_comments( $args ), 'comment_ID' ) );

		\unregister_post_type( 'no_comment_support' );
	}

	/**
	 * Test that comments on ap_post are excluded from admin comment queries.
	 *
	 * @covers ::comment_query
	 */
	public function test_exclude_ap_post_comments_in_admin() {
		// Enable the option that activates ap_post comment filtering.
		\update_option( 'activitypub_create_posts', true );

		// Create a regular post.
		$regular_post_id = wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_title'   => 'Regular Post',
				'post_content' => 'Content',
				'post_status'  => 'publish',
			)
		);

		// Create an ap_post.
		$ap_post_id = wp_insert_post(
			array(
				'post_type'    => 'ap_post',
				'post_title'   => 'AP Post',
				'post_content' => 'Content',
				'post_status'  => 'publish',
			)
		);

		// Create comments on both posts.
		$regular_comment_id = wp_insert_comment(
			array(
				'comment_post_ID' => $regular_post_id,
				'comment_content' => 'Comment on regular post',
				'comment_author'  => 'Test User',
			)
		);

		$ap_comment_id = wp_insert_comment(
			array(
				'comment_post_ID' => $ap_post_id,
				'comment_content' => 'Comment on ap_post',
				'comment_author'  => 'Test User',
				'comment_meta'    => array(
					'protocol' => 'activitypub',
				),
			)
		);

		// Simulate admin context.
		\set_current_screen( 'edit-comments' );

		// Query comments in admin context.
		$query    = new \WP_Comment_Query();
		$comments = $query->query( array() );

		// Check that ap_post comment is excluded.
		$comment_ids = wp_list_pluck( $comments, 'comment_ID' );
		$this->assertContains( (string) $regular_comment_id, $comment_ids, 'Regular post comment should be included' );
		$this->assertNotContains( (string) $ap_comment_id, $comment_ids, 'AP post comment should be excluded from admin' );

		// Clean up.
		\set_current_screen( 'front' );
		\delete_option( 'activitypub_create_posts' );
	}

	/**
	 * Test that ap_post comments are NOT excluded from frontend queries.
	 *
	 * @covers ::comment_query
	 */
	public function test_ap_post_comments_shown_on_frontend() {
		// Create an ap_post.
		$ap_post_id = wp_insert_post(
			array(
				'post_type'    => 'ap_post',
				'post_title'   => 'AP Post',
				'post_content' => 'Content',
				'post_status'  => 'publish',
			)
		);

		// Create comment on ap_post.
		$ap_comment_id = wp_insert_comment(
			array(
				'comment_post_ID' => $ap_post_id,
				'comment_content' => 'Comment on ap_post',
				'comment_author'  => 'Test User',
			)
		);

		// Ensure we're in frontend context (not admin).
		\set_current_screen( 'front' );

		// Query comments - should include ap_post comments on frontend.
		$query    = new \WP_Comment_Query();
		$comments = $query->query( array() );

		$comment_ids = wp_list_pluck( $comments, 'comment_ID' );
		$this->assertContains( (string) $ap_comment_id, $comment_ids, 'AP post comment should be shown on frontend' );
	}

	/**
	 * Test that ap_post comments are hidden even when querying for specific post.
	 *
	 * @covers ::comment_query
	 */
	public function test_ap_post_comments_hidden_when_querying_specific_post() {
		// Create an ap_post.
		$ap_post_id = wp_insert_post(
			array(
				'post_type'    => 'ap_post',
				'post_title'   => 'AP Post',
				'post_content' => 'Content',
				'post_status'  => 'publish',
			)
		);

		// Create comment on ap_post.
		$ap_comment_id = wp_insert_comment(
			array(
				'comment_post_ID' => $ap_post_id,
				'comment_content' => 'Comment on ap_post',
				'comment_author'  => 'Test User',
			)
		);

		// Simulate admin context.
		\set_current_screen( 'edit-comments' );

		// Query comments for specific post - should NOT include ap_post comments.
		$query    = new \WP_Comment_Query();
		$comments = $query->query(
			array(
				'post_id' => $ap_post_id,
			)
		);

		$comment_ids = wp_list_pluck( $comments, 'comment_ID' );
		$this->assertNotContains( (string) $ap_comment_id, $comment_ids, 'AP post comment should be hidden even when querying specific post' );

		// Clean up.
		\set_current_screen( 'front' );
	}

	/**
	 * Admin queries name posts in every format core parses, so a hidden post is found in each.
	 *
	 * @covers ::comment_query
	 */
	public function test_ap_post_comments_hidden_for_every_post_id_format() {
		$post_id       = self::factory()->post->create();
		$ap_post_id    = self::factory()->post->create( array( 'post_type' => 'ap_post' ) );
		$ap_comment_id = \wp_insert_comment(
			array(
				'comment_post_ID' => $ap_post_id,
				'comment_content' => 'Comment on ap_post',
			)
		);

		\set_current_screen( 'edit-comments' );

		$by_post_in_string = ( new \WP_Comment_Query() )->query( array( 'post__in' => \sprintf( '%d,%d', $post_id, $ap_post_id ) ) );
		$by_negative_id    = ( new \WP_Comment_Query() )->query( array( 'post_id' => -$ap_post_id ) );

		\set_current_screen( 'front' );

		$this->assertNotContains( (string) $ap_comment_id, \wp_list_pluck( $by_post_in_string, 'comment_ID' ), 'A hidden post in a comma-separated post__in should be found.' );
		$this->assertNotContains( (string) $ap_comment_id, \wp_list_pluck( $by_negative_id, 'comment_ID' ), 'A negative post_id should be read as core reads it.' );
	}

	/**
	 * Admin queries for named posts of other types keep their comments, as WooCommerce order notes.
	 *
	 * @covers ::comment_query
	 */
	public function test_admin_query_for_named_post_of_other_type_keeps_comments() {
		\register_post_type( 'shop_order', array( 'public' => false ) );

		$order_id = self::factory()->post->create( array( 'post_type' => 'shop_order' ) );
		$note_id  = \wp_insert_comment(
			array(
				'comment_post_ID'  => $order_id,
				'comment_content'  => 'Order status changed.',
				'comment_type'     => 'order_note',
				'comment_approved' => 1,
			)
		);

		\set_current_screen( 'edit-comments' );

		$by_post_id = ( new \WP_Comment_Query() )->query(
			array(
				'post_id' => $order_id,
				'type'    => 'order_note',
			)
		);
		$by_post_in = ( new \WP_Comment_Query() )->query(
			array(
				'post__in' => array( $order_id ),
				'type'     => 'order_note',
			)
		);

		\set_current_screen( 'front' );
		\unregister_post_type( 'shop_order' );

		$this->assertContains( (string) $note_id, \wp_list_pluck( $by_post_id, 'comment_ID' ), 'Notes of a named order should be found by post_id.' );
		$this->assertContains( (string) $note_id, \wp_list_pluck( $by_post_in, 'comment_ID' ), 'Notes of a named order should be found by post__in.' );
	}

	/**
	 * Admin queries for named objects that are not posts keep their comments, as orders stored outside wp_posts.
	 *
	 * @covers ::comment_query
	 */
	public function test_admin_query_for_named_object_outside_posts_keeps_comments() {
		$order_id = 987654;
		$this->assertNull( \get_post( $order_id ), 'The order must not exist as a post.' );

		$note_id = \wp_insert_comment(
			array(
				'comment_post_ID'  => $order_id,
				'comment_content'  => 'Payment received.',
				'comment_type'     => 'order_note',
				'comment_approved' => 1,
			)
		);

		\set_current_screen( 'edit-comments' );

		$notes = ( new \WP_Comment_Query() )->query(
			array(
				'post_id' => $order_id,
				'type'    => 'order_note',
			)
		);

		\set_current_screen( 'front' );

		$this->assertContains( (string) $note_id, \wp_list_pluck( $notes, 'comment_ID' ) );
	}

	/**
	 * Test that post comments are still being filtered by `type__not_in`.
	 *
	 * @covers ::comment_query
	 */
	public function test_post_comments_filtered_by_type__not_in() {
		// Create an ap_post.
		$post_id = wp_insert_post(
			array(
				'post_title'   => 'Post',
				'post_content' => 'Content',
				'post_status'  => 'publish',
			)
		);

		// Create comment on ap_post.
		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID' => $post_id,
				'comment_content' => 'Comment on post',
				'comment_author'  => 'Test User',
			)
		);

		// Query comments for specific post - should NOT include ap_post comments.
		$query    = new \WP_Comment_Query();
		$comments = $query->query(
			array(
				'post_id'      => $post_id,
				'type__not_in' => 'comment',
			)
		);

		$comment_ids = wp_list_pluck( $comments, 'comment_ID' );
		$this->assertNotContains( (string) $comment_id, $comment_ids, 'AP post comment should be hidden even when querying specific post' );
	}

	/**
	 * Test that AP exclusion composes with a caller's existing `type__in`.
	 *
	 * Regression for #3306: GatherPress sets `type__in` for its own RSVP
	 * filtering, which previously caused `comment_query` to bail out, and
	 * AP comment types leaked into the front-end comment list. The new
	 * behavior merges AP slugs into `type__not_in` whenever `type__in`
	 * does not request an AP type.
	 *
	 * @covers ::comment_query
	 */
	public function test_comment_query_merges_ap_exclusion_with_existing_type_in() {
		$post_id = self::factory()->post->create();
		$this->go_to( \get_permalink( $post_id ) );

		$this->assertTrue( \is_singular(), 'Sanity: test setup must reach the singular branch.' );

		$query             = new \WP_Comment_Query();
		$query->query_vars = array( 'type__in' => array( 'gatherpress_rsvp' ) );

		\Activitypub\Comment::comment_query( $query );

		$this->assertSame( array( 'gatherpress_rsvp' ), $query->query_vars['type__in'] );
		$this->assertArrayHasKey( 'type__not_in', $query->query_vars );
		$this->assertContains( 'like', $query->query_vars['type__not_in'] );
		$this->assertContains( 'repost', $query->query_vars['type__not_in'] );
	}

	/**
	 * Test that AP exclusion composes with a caller's existing `type__not_in`.
	 *
	 * @covers ::comment_query
	 */
	public function test_comment_query_merges_ap_exclusion_with_existing_type_not_in() {
		$post_id = self::factory()->post->create();
		$this->go_to( \get_permalink( $post_id ) );

		$query             = new \WP_Comment_Query();
		$query->query_vars = array( 'type__not_in' => array( 'pingback' ) );

		\Activitypub\Comment::comment_query( $query );

		$this->assertContains( 'pingback', $query->query_vars['type__not_in'] );
		$this->assertContains( 'like', $query->query_vars['type__not_in'] );
		$this->assertContains( 'repost', $query->query_vars['type__not_in'] );
	}

	/**
	 * The replies to a comment are left out of the comment list while its type is, and comments are threaded.
	 *
	 * @covers ::hides_replies
	 */
	public function test_hides_replies() {
		$post_id = self::factory()->post->create();
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$types   = array();
		foreach ( array( 'like', 'repost', 'quote' ) as $type ) {
			// A pending reaction counts too.
			$types[ $type ] = self::factory()->comment->create(
				array(
					'comment_post_ID'  => $post_id,
					'comment_type'     => $type,
					'comment_approved' => 'quote' === $type ? 0 : 1,
				)
			);
		}
		$threaded = \get_option( 'thread_comments' );
		\update_option( 'thread_comments', '1' );

		$this->assertFalse( \Activitypub\Comment::hides_replies( $comment ) );
		$this->assertFalse( \Activitypub\Comment::hides_replies( 0 ) );
		$this->assertFalse( \Activitypub\Comment::hides_replies( null ), 'No comment hides nothing, also with a comment in scope.' );
		foreach ( $types as $type => $id ) {
			$this->assertTrue( \Activitypub\Comment::hides_replies( $id ), $type );
		}

		// Code that shows quotes as comments takes the type off the list the comment query leaves out.
		$show_quotes = static function ( $query ) {
			$query->query_vars['type__not_in'] = \array_values( \array_diff( (array) $query->query_vars['type__not_in'], array( 'quote' ) ) );
		};
		\add_action( 'pre_get_comments', $show_quotes, 20 );
		$quote_hides = \Activitypub\Comment::hides_replies( $types['quote'] );
		$like_hides  = \Activitypub\Comment::hides_replies( $types['like'] );
		\remove_action( 'pre_get_comments', $show_quotes, 20 );

		$this->assertFalse( $quote_hides );
		$this->assertTrue( $like_hides );

		// In the admin, comments on a stored remote post are hidden, the question is still only about the type.
		$remote = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::factory()->post->create( array( 'post_type' => \Activitypub\Collection\Remote_Posts::POST_TYPE ) ),
				'comment_type'    => 'quote',
			)
		);
		\set_current_screen( 'edit-comments' );
		\add_action( 'pre_get_comments', $show_quotes, 20 );
		$remote_hides = \Activitypub\Comment::hides_replies( $remote );
		\remove_action( 'pre_get_comments', $show_quotes, 20 );
		\set_current_screen( 'front' );
		$this->assertFalse( $remote_hides );

		// Without threads every comment is listed on its own, so no reply is hidden.
		\update_option( 'thread_comments', '0' );
		$flat_hides = \Activitypub\Comment::hides_replies( $types['quote'] );
		\update_option( 'thread_comments', $threaded );
		$this->assertFalse( $flat_hides );
	}

	/**
	 * Test that an explicit request for an AP comment type is respected.
	 *
	 * @covers ::comment_query
	 */
	public function test_comment_query_respects_explicit_ap_type_request() {
		$post_id = self::factory()->post->create();
		$this->go_to( \get_permalink( $post_id ) );

		$query             = new \WP_Comment_Query();
		$query->query_vars = array( 'type__in' => array( 'like' ) );

		\Activitypub\Comment::comment_query( $query );

		$this->assertTrue(
			empty( $query->query_vars['type__not_in'] ),
			'Caller is explicitly asking for AP likes; we must not add likes to type__not_in.'
		);
	}

	/**
	 * Test that the WordPress `'all'` sentinel disables AP exclusion.
	 *
	 * WP_Comment_Query treats `type => 'all'` and `type__in => array('all')`
	 * as "include everything, even types we'd normally hide" (e.g. the
	 * built-in `note` exclusion is also disabled in that case). Our filter
	 * has to honor the same sentinel, otherwise a caller asking for the
	 * full set still can't see ActivityPub Likes / Reposts / Quotes.
	 *
	 * @covers ::comment_query
	 */
	public function test_comment_query_respects_all_sentinel() {
		$post_id = self::factory()->post->create();
		$this->go_to( \get_permalink( $post_id ) );

		$query             = new \WP_Comment_Query();
		$query->query_vars = array( 'type' => 'all' );

		\Activitypub\Comment::comment_query( $query );

		$this->assertTrue(
			empty( $query->query_vars['type__not_in'] ),
			"Caller passed `type => 'all'`; AP slugs must not be appended to type__not_in."
		);

		// Same again via `type__in`.
		$query             = new \WP_Comment_Query();
		$query->query_vars = array( 'type__in' => array( 'all' ) );

		\Activitypub\Comment::comment_query( $query );

		$this->assertTrue(
			empty( $query->query_vars['type__not_in'] ),
			"Caller passed `type__in => array('all')`; AP slugs must not be appended to type__not_in."
		);
	}

	/**
	 * Test auto-approving comments on ap_post when option is enabled.
	 *
	 * @covers ::pre_comment_approved
	 */
	public function test_auto_approve_comments_on_ap_post_when_enabled() {
		// Disable flood control.
		\remove_action( 'check_comment_flood', 'check_comment_flood_db', 10 );

		// Enable the create_posts option.
		\update_option( 'activitypub_create_posts', '1' );

		// Create an ap_post.
		$ap_post_id = self::factory()->post->create(
			array(
				'post_type'   => 'ap_post',
				'post_status' => 'publish',
			)
		);

		// Create a comment on the ap_post with activitypub protocol.
		$comment_id = \wp_new_comment(
			array(
				'comment_type'         => 'comment',
				'comment_content'      => 'This is a comment on ap_post.',
				'comment_author'       => 'Test User',
				'comment_author_url'   => 'https://example.com/@testuser',
				'comment_post_ID'      => $ap_post_id,
				'comment_author_email' => '',
				'comment_meta'         => array(
					'protocol' => 'activitypub',
				),
			)
		);

		// The comment should be auto-approved.
		$comment = \get_comment( $comment_id );
		$this->assertEquals( '1', $comment->comment_approved, 'Comment on ap_post should be auto-approved when option is enabled' );

		// Clean up.
		\delete_option( 'activitypub_create_posts' );
		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	}

	/**
	 * Test auto-approving comments on ap_post regardless of option.
	 *
	 * @covers ::pre_comment_approved
	 */
	public function test_auto_approve_comments_on_ap_post_always() {
		// Disable flood control.
		\remove_action( 'check_comment_flood', 'check_comment_flood_db', 10 );

		// Ensure the create_posts option is disabled.
		\delete_option( 'activitypub_create_posts' );

		// Create an ap_post.
		$ap_post_id = self::factory()->post->create(
			array(
				'post_type'   => 'ap_post',
				'post_status' => 'publish',
			)
		);

		// Create a comment on the ap_post with activitypub protocol.
		$comment_id = \wp_new_comment(
			array(
				'comment_type'         => 'comment',
				'comment_content'      => 'This is a comment on ap_post.',
				'comment_author'       => 'Test User',
				'comment_author_url'   => 'https://example.com/@testuser',
				'comment_post_ID'      => $ap_post_id,
				'comment_author_email' => '',
				'comment_meta'         => array(
					'protocol' => 'activitypub',
				),
			)
		);

		// The comment should be auto-approved on ap_post regardless of option.
		$comment = \get_comment( $comment_id );
		$this->assertEquals( '1', $comment->comment_approved, 'Comment on ap_post should be auto-approved regardless of option' );

		// Clean up.
		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	}

	/**
	 * Test not auto-approving comments on regular posts (even with option enabled).
	 *
	 * @covers ::pre_comment_approved
	 */
	public function test_no_auto_approve_comments_on_regular_posts() {
		// Disable flood control.
		\remove_action( 'check_comment_flood', 'check_comment_flood_db', 10 );

		// Enable the create_posts option.
		\update_option( 'activitypub_create_posts', '1' );

		// Create a regular post.
		$post_id = self::factory()->post->create(
			array(
				'post_author' => 1,
			)
		);

		// Create a comment on the regular post with activitypub protocol.
		$comment_id = \wp_new_comment(
			array(
				'comment_type'         => 'comment',
				'comment_content'      => 'This is a comment on regular post.',
				'comment_author'       => 'Test User',
				'comment_author_url'   => 'https://example.com/@testuser',
				'comment_post_ID'      => $post_id,
				'comment_author_email' => '',
				'comment_meta'         => array(
					'protocol' => 'activitypub',
				),
			)
		);

		// The comment should NOT be auto-approved (regular posts are not affected).
		$comment = \get_comment( $comment_id );
		$this->assertEquals( '0', $comment->comment_approved, 'Comment on regular post should not be auto-approved' );

		// Clean up.
		\delete_option( 'activitypub_create_posts' );
		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	}

	/**
	 * Test auto-approving different comment types on ap_post.
	 *
	 * @covers ::pre_comment_approved
	 */
	public function test_auto_approve_different_comment_types_on_ap_post() {
		// Disable flood control.
		\remove_action( 'check_comment_flood', 'check_comment_flood_db', 10 );

		// Enable the create_posts option.
		\update_option( 'activitypub_create_posts', '1' );

		// Create an ap_post.
		$ap_post_id = self::factory()->post->create(
			array(
				'post_type'   => 'ap_post',
				'post_status' => 'publish',
			)
		);

		// Test different comment types.
		$comment_types = array( 'comment', 'like', 'repost' );

		foreach ( $comment_types as $comment_type ) {
			$comment_id = \wp_new_comment(
				array(
					'comment_type'         => $comment_type,
					'comment_content'      => "This is a {$comment_type} on ap_post.",
					'comment_author'       => 'Test User',
					'comment_author_url'   => 'https://example.com/@testuser',
					'comment_post_ID'      => $ap_post_id,
					'comment_author_email' => '',
					'comment_meta'         => array(
						'protocol' => 'activitypub',
					),
				)
			);

			// All comment types should be auto-approved on ap_post.
			$comment = \get_comment( $comment_id );
			$this->assertEquals( '1', $comment->comment_approved, "Comment type '{$comment_type}' on ap_post should be auto-approved" );
		}

		// Clean up.
		\delete_option( 'activitypub_create_posts' );
		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	}

	/**
	 * Comments on remote posts are closed for the comment form and the REST API.
	 *
	 * @covers ::comments_open
	 */
	public function test_comments_closed_on_remote_posts() {
		$ap_post_id = self::factory()->post->create( array( 'post_type' => Remote_Posts::POST_TYPE ) );
		$post_id    = self::factory()->post->create();

		$this->assertFalse( \comments_open( $ap_post_id ) );
		$this->assertTrue( \comments_open( $post_id ), 'Other posts keep their comment status.' );

		$form = array(
			'comment_post_ID' => $ap_post_id,
			'author'          => 'Visitor',
			'email'           => 'visitor@example.com',
			'comment'         => 'From the comment form.',
		);

		$result = \wp_handle_comment_submission( $form );
		$this->assertWPError( $result );
		$this->assertSame( 'comment_closed', $result->get_error_code() );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new \WP_REST_Request( 'POST', '/wp/v2/comments' );
		$request->set_param( 'post', $ap_post_id );
		$request->set_param( 'content', 'From the REST API.' );
		$response = \rest_do_request( $request );
		$this->assertSame( 'rest_comment_closed', $response->as_error()->get_error_code() );
		$this->assertSame(
			0,
			(int) \get_comments(
				array(
					'post_id' => $ap_post_id,
					'count'   => true,
				)
			)
		);
		\wp_set_current_user( 0 );
	}

	/**
	 * A comment on a remote post that comes neither from the inbox nor from a local user is not approved.
	 *
	 * @covers ::pre_comment_approved
	 */
	public function test_comment_on_remote_post_is_not_approved_without_inbox_or_user() {
		\remove_action( 'check_comment_flood', 'check_comment_flood_db' );
		\update_option( 'comment_previously_approved', '1' );

		$ap_post_id = self::factory()->post->create( array( 'post_type' => Remote_Posts::POST_TYPE ) );
		$comment    = array(
			'comment_type'         => 'comment',
			'comment_author'       => 'Visitor',
			'comment_author_email' => 'visitor@example.com',
			'comment_author_url'   => '',
			'comment_post_ID'      => $ap_post_id,
		);

		$this->assertSame( '0', \get_comment( \wp_new_comment( \array_merge( $comment, array( 'comment_content' => 'Anonymous.' ) ) ) )->comment_approved );

		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	}

	/**
	 * A local user's reply to a remote reply on a remote post is stored and approved.
	 *
	 * @covers ::pre_comment_approved
	 */
	public function test_local_reply_to_remote_post_reply_is_approved() {
		$ap_post_id = self::factory()->post->create( array( 'post_type' => Remote_Posts::POST_TYPE ) );
		$parent_id  = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $ap_post_id,
				'comment_approved' => '1',
			)
		);
		\add_comment_meta( $parent_id, 'protocol', 'activitypub' );
		\add_comment_meta( $parent_id, 'source_id', 'https://remote.example/replies/1' );

		$user_id  = self::factory()->user->create( array( 'role' => 'author' ) );
		$activity = array(
			'type'   => 'Create',
			'actor'  => \get_author_posts_url( $user_id ),
			'object' => array(
				'id'        => 'https://local.example/replies/2',
				'type'      => 'Note',
				'content'   => 'A local reply.',
				'inReplyTo' => 'https://remote.example/replies/1',
			),
		);

		$comment = \get_comment( Interactions::add_comment( $activity, $user_id ) );

		$this->assertSame( (string) $ap_post_id, $comment->comment_post_ID );
		$this->assertSame( '1', $comment->comment_approved );
	}

	/**
	 * Test hide_for returns ap_post by default.
	 *
	 * @covers ::hide_for
	 */
	public function test_hide_for() {
		$post_types = Comment::hide_for();

		$this->assertIsArray( $post_types );
		$this->assertContains( Remote_Posts::POST_TYPE, $post_types, 'ap_post should be in the list of post types to hide comments for' );
		$this->assertCount( 1, $post_types, 'Only ap_post should be in the default list' );
	}

	/**
	 * Test hide_for filter can add post types.
	 *
	 * @covers ::hide_for
	 */
	public function test_hide_for_filter_can_add_post_types() {
		$filter = function ( $post_types ) {
			$post_types[] = 'custom_post_type';
			return $post_types;
		};

		\add_filter( 'activitypub_hide_comments_for', $filter );

		$post_types = Comment::hide_for();

		$this->assertContains( 'custom_post_type', $post_types, 'Filter should be able to add custom post types' );
		$this->assertContains( Remote_Posts::POST_TYPE, $post_types, 'ap_post should still be in the list' );

		\remove_filter( 'activitypub_hide_comments_for', $filter );
	}

	/**
	 * Test hide_for filter can remove post types.
	 *
	 * @covers ::hide_for
	 */
	public function test_hide_for_filter_can_remove_post_types() {
		$filter = function ( $post_types ) {
			return array_diff( $post_types, array( Remote_Posts::POST_TYPE ) );
		};

		\add_filter( 'activitypub_hide_comments_for', $filter );

		$post_types = Comment::hide_for();

		$this->assertNotContains( Remote_Posts::POST_TYPE, $post_types, 'Filter should be able to remove ap_post from the list' );

		\remove_filter( 'activitypub_hide_comments_for', $filter );
	}

	/**
	 * Test hide_for filter affects comment_query behavior.
	 *
	 * @covers ::hide_for
	 * @covers ::comment_query
	 */
	public function test_hide_for_filter_affects_comment_query() {
		// Register a custom post type for testing.
		\register_post_type(
			'custom_hidden',
			array(
				'public'   => true,
				'supports' => array( 'comments' ),
			)
		);

		// Create a custom post.
		$custom_post_id = wp_insert_post(
			array(
				'post_type'   => 'custom_hidden',
				'post_title'  => 'Custom Post',
				'post_status' => 'publish',
			)
		);

		// Create a comment on the custom post.
		$custom_comment_id = wp_insert_comment(
			array(
				'comment_post_ID' => $custom_post_id,
				'comment_content' => 'Comment on custom post',
				'comment_author'  => 'Test User',
			)
		);

		// Simulate admin context.
		\set_current_screen( 'edit-comments' );

		// Without filter, comment should be visible.
		$query       = new \WP_Comment_Query();
		$comments    = $query->query( array() );
		$comment_ids = wp_list_pluck( $comments, 'comment_ID' );
		$this->assertContains( (string) $custom_comment_id, $comment_ids, 'Custom post comment should be visible without filter' );

		// Add filter to hide custom_hidden post type.
		$filter = function ( $post_types ) {
			$post_types[] = 'custom_hidden';
			return $post_types;
		};
		\add_filter( 'activitypub_hide_comments_for', $filter );

		// With filter, comment should be hidden.
		$query       = new \WP_Comment_Query();
		$comments    = $query->query( array() );
		$comment_ids = wp_list_pluck( $comments, 'comment_ID' );
		$this->assertNotContains( (string) $custom_comment_id, $comment_ids, 'Custom post comment should be hidden with filter' );

		// Clean up.
		\remove_filter( 'activitypub_hide_comments_for', $filter );
		\set_current_screen( 'front' );
		\unregister_post_type( 'custom_hidden' );
	}

	/**
	 * Test hide_for filter affects pre_comment_approved behavior.
	 *
	 * @covers ::hide_for
	 * @covers ::pre_comment_approved
	 */
	public function test_hide_for_filter_affects_auto_approval() {
		// Disable flood control.
		\remove_action( 'check_comment_flood', 'check_comment_flood_db', 10 );

		// Register a custom post type for testing.
		\register_post_type(
			'custom_hidden',
			array(
				'public'   => true,
				'supports' => array( 'comments' ),
			)
		);

		// Create a custom post.
		$custom_post_id = self::factory()->post->create(
			array(
				'post_type'   => 'custom_hidden',
				'post_status' => 'publish',
			)
		);

		// Without filter, comment should NOT be auto-approved.
		$comment_id = \wp_new_comment(
			array(
				'comment_type'         => 'comment',
				'comment_content'      => 'Comment without filter.',
				'comment_author'       => 'Test User',
				'comment_author_url'   => 'https://example.com/@testuser',
				'comment_post_ID'      => $custom_post_id,
				'comment_author_email' => '',
				'comment_meta'         => array(
					'protocol' => 'activitypub',
				),
			)
		);
		$comment    = \get_comment( $comment_id );
		$this->assertEquals( '0', $comment->comment_approved, 'Comment should not be auto-approved without filter' );

		// Add filter to include custom_hidden in hide_for list.
		$filter = function ( $post_types ) {
			$post_types[] = 'custom_hidden';
			return $post_types;
		};
		\add_filter( 'activitypub_hide_comments_for', $filter );

		// With filter, comment should be auto-approved.
		$comment_id_2 = \wp_new_comment(
			array(
				'comment_type'         => 'comment',
				'comment_content'      => 'Comment with filter.',
				'comment_author'       => 'Test User 2',
				'comment_author_url'   => 'https://example.com/@testuser2',
				'comment_post_ID'      => $custom_post_id,
				'comment_author_email' => '',
				'comment_meta'         => array(
					'protocol' => 'activitypub',
				),
			)
		);
		$comment_2    = \get_comment( $comment_id_2 );
		$this->assertEquals( '1', $comment_2->comment_approved, 'Comment should be auto-approved with filter' );

		// Clean up.
		\remove_filter( 'activitypub_hide_comments_for', $filter );
		\unregister_post_type( 'custom_hidden' );
		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	}

	/**
	 * Test that multiple ap_post comments are excluded while regular comments remain.
	 *
	 * @covers ::comment_query
	 */
	public function test_multiple_ap_post_comments_excluded() {
		// Enable the option that activates ap_post comment filtering.
		\update_option( 'activitypub_create_posts', true );

		// Create regular posts.
		$regular_post_1 = wp_insert_post(
			array(
				'post_type'   => 'post',
				'post_title'  => 'Regular Post 1',
				'post_status' => 'publish',
			)
		);

		$regular_post_2 = wp_insert_post(
			array(
				'post_type'   => 'post',
				'post_title'  => 'Regular Post 2',
				'post_status' => 'publish',
			)
		);

		// Create ap_posts.
		$ap_post_1 = wp_insert_post(
			array(
				'post_type'   => 'ap_post',
				'post_title'  => 'AP Post 1',
				'post_status' => 'publish',
			)
		);

		$ap_post_2 = wp_insert_post(
			array(
				'post_type'   => 'ap_post',
				'post_title'  => 'AP Post 2',
				'post_status' => 'publish',
			)
		);

		// Create comments on regular posts.
		$regular_comment_ids   = array();
		$regular_comment_ids[] = wp_insert_comment(
			array(
				'comment_post_ID' => $regular_post_1,
				'comment_content' => 'Comment 1',
				'comment_author'  => 'User 1',
			)
		);
		$regular_comment_ids[] = wp_insert_comment(
			array(
				'comment_post_ID' => $regular_post_2,
				'comment_content' => 'Comment 2',
				'comment_author'  => 'User 2',
			)
		);

		// Create comments on ap_posts.
		$ap_comment_ids   = array();
		$ap_comment_ids[] = wp_insert_comment(
			array(
				'comment_post_ID' => $ap_post_1,
				'comment_content' => 'AP Comment 1',
				'comment_author'  => 'AP User 1',
			)
		);
		$ap_comment_ids[] = wp_insert_comment(
			array(
				'comment_post_ID' => $ap_post_2,
				'comment_content' => 'AP Comment 2',
				'comment_author'  => 'AP User 2',
			)
		);

		// Simulate admin context.
		\set_current_screen( 'edit-comments' );

		// Query all comments.
		$query    = new \WP_Comment_Query();
		$comments = $query->query( array() );

		$found_comment_ids = wp_list_pluck( $comments, 'comment_ID' );

		// Assert all regular comments are found.
		foreach ( $regular_comment_ids as $comment_id ) {
			$this->assertContains( (string) $comment_id, $found_comment_ids, 'Regular comment should be included' );
		}

		// Assert all ap_post comments are NOT found.
		foreach ( $ap_comment_ids as $comment_id ) {
			$this->assertNotContains( (string) $comment_id, $found_comment_ids, 'AP post comment should be excluded' );
		}

		// Clean up.
		\set_current_screen( 'front' );
		\delete_option( 'activitypub_create_posts' );
	}

	/**
	 * Test comment_reply_link for local comments.
	 *
	 * @covers ::comment_reply_link
	 */
	public function test_comment_reply_link_local_comment() {
		$post_id = self::factory()->post->create();

		$comment_id = \wp_insert_comment(
			array(
				'comment_post_ID' => $post_id,
				'comment_content' => 'This is a local comment.',
				'comment_author'  => 'Local User',
			)
		);

		$comment  = \get_comment( $comment_id );
		$original = '<a href="#">Reply</a>';
		$result   = Comment::comment_reply_link( $original, array(), $comment );

		$this->assertSame( $original, $result, 'Local comments should return the original reply link unchanged.' );
	}

	/**
	 * Test comment_reply_link for fediverse comment with logged-in user without ActivityPub capability.
	 *
	 * @covers ::comment_reply_link
	 */
	public function test_comment_reply_link_fediverse_comment_user_without_capability() {
		$post_id = self::factory()->post->create();

		// Create a fediverse comment (received via ActivityPub).
		$comment_id = \wp_insert_comment(
			array(
				'comment_post_ID'      => $post_id,
				'comment_content'      => 'This is a fediverse comment.',
				'comment_author'       => 'Fediverse User',
				'comment_author_url'   => 'https://mastodon.social/@user',
				'comment_author_email' => '',
				'comment_meta'         => array(
					'protocol' => 'activitypub',
				),
			)
		);

		// Create a user without ActivityPub capability.
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		\wp_set_current_user( $user_id );

		$comment  = \get_comment( $comment_id );
		$original = '<a href="#">Reply</a>';
		$result   = Comment::comment_reply_link( $original, array(), $comment );

		// Should NOT contain the original link.
		$this->assertStringNotContainsString( $original, $result, 'Should not include the original reply link.' );

		// Should contain the warning with the comment author's name.
		$this->assertStringContainsString( 'activitypub-reply-warning', $result, 'Should include the warning class.' );
		$this->assertStringContainsString( 'Fediverse User is on the Fediverse', $result, 'Should include author name and fediverse mention.' );
		$this->assertStringContainsString( 'ask your administrator', $result, 'Should ask to contact administrator.' );

		\wp_set_current_user( 0 );
	}

	/**
	 * Test comment_reply_link for fediverse comment with user who can ActivityPub.
	 *
	 * @covers ::comment_reply_link
	 */
	public function test_comment_reply_link_fediverse_comment_user_with_capability() {
		$post_id = self::factory()->post->create();

		// Create a fediverse comment (received via ActivityPub).
		$comment_id = \wp_insert_comment(
			array(
				'comment_post_ID'      => $post_id,
				'comment_content'      => 'This is a fediverse comment.',
				'comment_author'       => 'Fediverse User',
				'comment_author_url'   => 'https://mastodon.social/@user',
				'comment_author_email' => '',
				'comment_meta'         => array(
					'protocol' => 'activitypub',
				),
			)
		);

		// Create a user with ActivityPub capability (editor role has publish_posts).
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		\wp_set_current_user( $user_id );

		$comment  = \get_comment( $comment_id );
		$original = '<a href="#">Reply</a>';
		$result   = Comment::comment_reply_link( $original, array(), $comment );

		// Should return the original link unchanged.
		$this->assertSame( $original, $result, 'Users with ActivityPub capability should get the original reply link.' );

		\wp_set_current_user( 0 );
	}

	/**
	 * Test comment_reply_link for fediverse comment with no logged-in user.
	 *
	 * @covers ::comment_reply_link
	 */
	public function test_comment_reply_link_fediverse_comment_not_logged_in() {
		$post_id = self::factory()->post->create();

		// Create a fediverse comment (received via ActivityPub).
		$comment_id = \wp_insert_comment(
			array(
				'comment_post_ID'      => $post_id,
				'comment_content'      => 'This is a fediverse comment.',
				'comment_author'       => 'Fediverse User',
				'comment_author_url'   => 'https://mastodon.social/@user',
				'comment_author_email' => '',
				'comment_meta'         => array(
					'protocol' => 'activitypub',
				),
			)
		);

		// Ensure no user is logged in.
		\wp_set_current_user( 0 );

		$comment  = \get_comment( $comment_id );
		$original = '<a href="#">Reply</a>';
		$result   = Comment::comment_reply_link( $original, array(), $comment );

		// Should NOT contain the original link (remote reply block is shown instead).
		$this->assertStringNotContainsString( $original, $result, 'Non-logged-in users should not see the original reply link.' );

		// Should contain the remote reply block.
		$this->assertStringContainsString( 'activitypub-remote-reply', $result, 'Should show remote reply block for non-logged-in users.' );

		// The reply link is a web action for the comment.
		$tags = new \WP_HTML_Tag_Processor( $result );
		$this->assertTrue( $tags->next_tag( 'indie-action' ) );
		$this->assertSame( 'reply', $tags->get_attribute( 'do' ) );
		$this->assertSame( Comment::generate_id( $comment ), $tags->get_attribute( 'with' ) );
		$this->assertTrue( $tags->next_tag() && $tags->has_class( 'activitypub-remote-reply__link' ), 'The web action wraps the reply link.' );
	}

	/**
	 * Test rest_comment_query excludes comments on ap_post via REST API.
	 *
	 * @covers ::rest_comment_query
	 */
	public function test_rest_comment_query_excludes_ap_post_comments() {
		// Create a regular post and an ap_post.
		$regular_post_id = self::factory()->post->create();
		$ap_post_id      = self::factory()->post->create( array( 'post_type' => 'ap_post' ) );

		// Create comments on both.
		$regular_comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $regular_post_id,
				'comment_content'      => 'Comment on regular post',
				'comment_approved'     => '1',
				'comment_author_email' => 'test@example.com',
			)
		);
		$ap_comment_id      = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $ap_post_id,
				'comment_content'      => 'Comment on ap_post',
				'comment_approved'     => '1',
				'comment_author_email' => 'test2@example.com',
			)
		);

		// Make a REST API request to the comments endpoint.
		$request  = new \WP_REST_Request( 'GET', '/wp/v2/comments' );
		$response = \rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$comment_ids = wp_list_pluck( $data, 'id' );

		$this->assertContains( $regular_comment_id, $comment_ids, 'Regular post comment should be included in REST API' );
		$this->assertNotContains( $ap_comment_id, $comment_ids, 'AP post comment should be excluded from REST API' );
	}

	/**
	 * Test comment_query_filter excludes ActivityPub comment types via REST API.
	 *
	 * @covers ::rest_comment_query
	 */
	public function test_rest_comment_query_excludes_activitypub_comment_types() {
		$post_id = self::factory()->post->create();

		// Create different comment types.
		$regular_comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => 'comment',
				'comment_content'      => 'Regular comment',
				'comment_approved'     => '1',
				'comment_author_email' => 'regular@example.com',
			)
		);
		$like_comment_id    = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => 'like',
				'comment_content'      => 'Like',
				'comment_approved'     => '1',
				'comment_author_email' => 'like@example.com',
			)
		);
		$repost_comment_id  = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => 'repost',
				'comment_content'      => 'Repost',
				'comment_approved'     => '1',
				'comment_author_email' => 'repost@example.com',
			)
		);

		// Make a REST API request to the comments endpoint.
		$request  = new \WP_REST_Request( 'GET', '/wp/v2/comments' );
		$response = \rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$comment_ids = wp_list_pluck( $data, 'id' );

		$this->assertContains( $regular_comment_id, $comment_ids, 'Regular comment should be included in REST API' );
		$this->assertNotContains( $like_comment_id, $comment_ids, 'Like should be excluded from REST API' );
		$this->assertNotContains( $repost_comment_id, $comment_ids, 'Repost should be excluded from REST API' );
	}

	/**
	 * Test the page a comment is reported on matches the page it renders on.
	 *
	 * Reactions the list hides must not be counted when working out the page, or the
	 * `#comment-` permalink points at a page the comment is not on.
	 *
	 * @covers ::get_page_of_comment_query_args
	 */
	public function test_get_page_of_comment_ignores_hidden_reactions() {
		\update_option( 'page_comments', 1 );
		\update_option( 'comments_per_page', 2 );
		\update_option( 'default_comments_page', 'oldest' );
		\update_option( 'comment_order', 'asc' );

		$post_id = self::factory()->post->create();
		$create  = function ( $type, $offset ) use ( $post_id ) {
			$date = \gmdate( 'Y-m-d H:i:s', \time() - 1000 + $offset );

			return self::factory()->comment->create(
				array(
					'comment_post_ID'      => $post_id,
					'comment_type'         => $type,
					'comment_approved'     => '1',
					'comment_content'      => $type,
					'comment_author_email' => $type . $offset . '@example.com',
					'comment_date'         => $date,
					'comment_date_gmt'     => $date,
				)
			);
		};

		// Three hidden reactions older than the one comment the list shows.
		$create( 'like', 1 );
		$create( 'repost', 2 );
		$create( 'quote', 3 );
		$comment_id = $create( 'comment', 10 );

		$this->assertSame( 1, \get_page_of_comment( $comment_id, array( 'per_page' => 2 ) ) );
		$this->assertStringNotContainsString( 'cpage=', \get_comment_link( $comment_id ), 'A page-one comment must not carry a cpage.' );
	}

	/**
	 * Test the page count keeps an exclusion another plugin set first.
	 *
	 * @covers ::get_page_of_comment_query_args
	 */
	public function test_get_page_of_comment_merges_with_existing_type__not_in() {
		\update_option( 'page_comments', 1 );
		\update_option( 'comments_per_page', 2 );
		\update_option( 'default_comments_page', 'oldest' );
		\update_option( 'comment_order', 'asc' );

		$post_id = self::factory()->post->create();
		$create  = function ( $type, $offset ) use ( $post_id ) {
			$date = \gmdate( 'Y-m-d H:i:s', \time() - 1000 + $offset );

			return self::factory()->comment->create(
				array(
					'comment_post_ID'      => $post_id,
					'comment_type'         => $type,
					'comment_approved'     => '1',
					'comment_content'      => $type,
					'comment_author_email' => $type . $offset . '@example.com',
					'comment_date'         => $date,
					'comment_date_gmt'     => $date,
				)
			);
		};

		/*
		 * Two webmentions the other plugin hides and two likes this plugin hides, all older than
		 * the comment. Either set alone fills a page, so the count has to drop both to land on
		 * page one: trunk drops neither, an assignment drops only the likes.
		 */
		$create( 'webmention', 1 );
		$create( 'webmention', 2 );
		$create( 'like', 3 );
		$create( 'like', 4 );
		$comment_id = $create( 'comment', 10 );

		$other_plugin_filter = function ( $comment_args ) {
			$comment_args['type__not_in'] = array( 'webmention' );
			return $comment_args;
		};
		\add_filter( 'get_page_of_comment_query_args', $other_plugin_filter, 5 );

		$page = \get_page_of_comment( $comment_id, array( 'per_page' => 2 ) );

		\remove_filter( 'get_page_of_comment_query_args', $other_plugin_filter, 5 );

		$this->assertSame( 1, $page, 'Neither plugin\'s hidden types may count towards the page.' );
	}

	/**
	 * Test comment_query does not add type__not_in when type is explicitly set.
	 *
	 * @covers ::comment_query
	 */
	public function test_comment_query_respects_explicit_type() {
		$post_id = self::factory()->post->create();

		// Create a like comment.
		$like_comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => 'like',
				'comment_content'      => 'Like',
				'comment_approved'     => '1',
				'comment_author_email' => 'like@example.com',
			)
		);

		// Query with explicit type - should include like comments.
		$query    = new \WP_Comment_Query();
		$comments = $query->query( array( 'type' => 'like' ) );

		$comment_ids = wp_list_pluck( $comments, 'comment_ID' );

		$this->assertContains( (string) $like_comment_id, $comment_ids, 'Like should be included when explicitly requested via type' );
	}

	/**
	 * Test comment_query does not filter when type__in is explicitly set.
	 *
	 * @covers ::comment_query
	 */
	public function test_comment_query_respects_explicit_type_in() {
		$post_id = self::factory()->post->create();

		// Create comments of different types.
		$like_comment_id   = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => 'like',
				'comment_content'      => 'Like',
				'comment_approved'     => '1',
				'comment_author_email' => 'like@example.com',
			)
		);
		$repost_comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => 'repost',
				'comment_content'      => 'Repost',
				'comment_approved'     => '1',
				'comment_author_email' => 'repost@example.com',
			)
		);

		// Query with explicit type__in - should include likes and reposts.
		$query    = new \WP_Comment_Query();
		$comments = $query->query( array( 'type__in' => array( 'like', 'repost' ) ) );

		$comment_ids = wp_list_pluck( $comments, 'comment_ID' );

		$this->assertContains( (string) $like_comment_id, $comment_ids, 'Like should be included when explicitly requested via type__in' );
		$this->assertContains( (string) $repost_comment_id, $comment_ids, 'Repost should be included when explicitly requested via type__in' );
	}

	/**
	 * Test that unescape_emoji() leaves comments that are not ActivityPub comments alone.
	 *
	 * The filter runs on every comment on the site, so it must not decode author names
	 * written by anything else. The substring check alone is not a reliable signal: an
	 * author name that merely contains the literal text trips it.
	 *
	 * @covers ::unescape_emoji
	 */
	public function test_unescape_emoji_ignores_non_activitypub_comments() {
		$post_id    = self::factory()->post->create();
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );

		$escaped = \esc_html( 'Bob class="emoji" Smith' );

		$this->assertSame(
			$escaped,
			Comment::unescape_emoji( $escaped, $comment_id ),
			'A comment without a remote actor should be returned untouched.'
		);
	}

	/**
	 * Test that unescape_emoji() does not decode hostile markup on a non-ActivityPub comment.
	 *
	 * @covers ::unescape_emoji
	 */
	public function test_unescape_emoji_does_not_decode_foreign_author_names() {
		$post_id    = self::factory()->post->create();
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );

		$escaped = \esc_html( '<img class="emoji" src="x" onerror="alert(1)">' );
		$result  = Comment::unescape_emoji( $escaped, $comment_id );

		$this->assertSame( $escaped, $result, 'The value should not be decoded at all.' );
		$this->assertStringNotContainsString( 'onerror="alert(1)"', $result );
	}

	/**
	 * Test that the filter is wired up with the comment ID.
	 *
	 * The guard added to unescape_emoji() depends on `comment_author` passing the comment
	 * ID through. Without the accepted-args bump on the add_filter() call, $comment_id
	 * silently defaults to 0, the guard swallows every comment, and emoji stop rendering
	 * everywhere -- with the direct-call tests below still green. Go through the filter.
	 *
	 * @covers ::unescape_emoji
	 */
	public function test_comment_author_filter_passes_the_comment_id() {
		list( $comment_id ) = $this->create_activitypub_comment();

		list( , $img ) = $this->emoji_img();

		$result = \apply_filters( 'comment_author', \esc_html( 'Party ' . $img ), $comment_id );

		$this->assertStringContainsString( '<img', $result, 'The filter should receive the comment ID and restore the emoji.' );
	}

	/**
	 * Test that markup in the name of an ActivityPub comment stays escaped.
	 *
	 * On comments carrying a remote actor, `comment_author` comes from the remote actor's name.
	 * Only the emoji the plugin writes are restored, anything else is left as text.
	 *
	 * @covers ::unescape_emoji
	 */
	public function test_unescape_emoji_strips_hostile_markup_on_activitypub_comments() {
		list( $comment_id ) = $this->create_activitypub_comment();

		$hostile = '<img class="emoji" src="https://evil.example/x.png" alt="x" title="x" width="20" height="20" draggable="false" onerror="alert(1)"><script>alert(1)</script>';

		$result = Comment::unescape_emoji( \esc_html( $hostile ), $comment_id );

		$this->assertSame( \esc_html( $hostile ), $result, 'The name should stay escaped.' );
	}

	/**
	 * Test that unescape_emoji() still restores emoji images on ActivityPub comments.
	 *
	 * @covers ::unescape_emoji
	 */
	public function test_unescape_emoji_restores_emoji_for_activitypub_comments() {
		list( $comment_id ) = $this->create_activitypub_comment();

		list( $src, $img ) = $this->emoji_img();

		$result = Comment::unescape_emoji( \esc_html( 'Party ' . $img ), $comment_id );

		$this->assertStringContainsString( '<img', $result, 'The emoji image should be restored.' );
		$this->assertStringContainsString( $src, $result, 'The emoji source should survive KSES.' );
	}

	/**
	 * Test that a one-argument caller still gets the emoji restored.
	 *
	 * Core always passes the comment ID, but plugins and themes re-apply the
	 * `comment_author` filter with the name alone. Without a fallback the meta lookup
	 * runs against comment 0, the guard bails, and the reader is left with the escaped
	 * `<img>` as literal text.
	 *
	 * @covers ::unescape_emoji
	 */
	public function test_unescape_emoji_falls_back_to_the_comment_in_scope() {
		list( $comment_id ) = $this->create_activitypub_comment();

		list( $src, $img ) = $this->emoji_img();

		// Put the comment in scope the way the comment loop does, then call with one argument.
		$GLOBALS['comment'] = \get_comment( $comment_id );
		$result             = \apply_filters( 'comment_author', \esc_html( 'Party ' . $img ) );
		unset( $GLOBALS['comment'] );

		$this->assertStringContainsString( '<img', $result, 'The emoji image should be restored for a one-argument caller.' );
		$this->assertStringContainsString( $src, $result, 'The emoji source should survive KSES.' );
	}

	/**
	 * Only the emoji the plugin writes for a name are restored, other markup stays escaped.
	 *
	 * Goes through core's comment_author(), so the escaping is the one core applies.
	 *
	 * @covers ::unescape_emoji
	 * @covers ::render_emoji
	 */
	public function test_unescape_emoji_restores_only_its_own_emoji() {
		list( , $img ) = $this->emoji_img();
		$other         = \str_replace( 'party', 'other', $img );

		list( $comment_id ) = $this->create_activitypub_comment( 'Party :party: ' . $other . ' &lt;b&gt;' );

		$output = \get_echo( 'comment_author', array( $comment_id ) );

		// Only the emoji the plugin wrote is markup, the other img and the entities stay text.
		$this->assert_equal_html( 'Party ' . $img . ' ' . \esc_html( $other ) . ' &lt;b&gt;', $output );
	}

	/**
	 * An img with the name of one of the actor's emoji gets the source of that emoji, not its own.
	 *
	 * @covers ::unescape_emoji
	 */
	public function test_unescape_emoji_takes_the_source_from_the_emoji() {
		list( , $img ) = $this->emoji_img();
		$other         = \str_replace( 'party.png', 'other.png', $img );

		list( $comment_id ) = $this->create_activitypub_comment( 'Party ' . $other );

		$output = \get_echo( 'comment_author', array( $comment_id ) );

		$this->assert_equal_html( 'Party ' . $img, $output, 'The img should carry the source of the emoji.' );
	}

	/**
	 * A stored comment with an emoji block in an attribute renders it as text.
	 *
	 * @covers ::render_blocks
	 */
	public function test_render_blocks_renders_no_emoji_in_attributes() {
		$block   = '<!-- wp:activitypub/emoji {"url":"https://example.com/emoji/blobcat.png"} -->:blobcat:<!-- /wp:activitypub/emoji -->';
		$content = '<p><a href="https://example.com/" title="' . $block . '">x</a> ' . $block . '</p>';

		list( $comment_id ) = $this->create_activitypub_comment();
		\add_comment_meta( $comment_id, 'protocol', 'activitypub' );
		$output = Comment::render_blocks( $content, \get_comment( $comment_id ) );

		$processor = new \WP_HTML_Tag_Processor( $output );
		$this->assertTrue( $processor->next_tag( 'a' ) );
		$this->assertSame( ':blobcat:', $processor->get_attribute( 'title' ) );
		$this->assertStringNotContainsString( 'wp:activitypub/emoji', $output, 'The block in text is still rendered.' );
	}

	/**
	 * Create a comment that looks like it came from a remote actor.
	 *
	 * @param string $author Optional. The stored author name. Default 'Party :party:'.
	 *
	 * @return array The comment ID and the remote actor's post ID.
	 */
	protected function create_activitypub_comment( $author = 'Party :party:' ) {
		$post_id       = self::factory()->post->create();
		$actor_post_id = self::factory()->post->create();
		$comment_id    = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_author'  => $author,
			)
		);

		\add_comment_meta( $comment_id, '_activitypub_remote_actor_id', $actor_post_id );

		list( $src ) = $this->emoji_img();
		\add_post_meta(
			$actor_post_id,
			'_activitypub_emoji',
			\wp_slash(
				\wp_json_encode(
					array(
						array(
							'type' => 'Emoji',
							'name' => ':party:',
							'icon' => array( 'url' => $src ),
						),
					)
				)
			)
		);

		return array( $comment_id, $actor_post_id );
	}

	/**
	 * Build the custom emoji img tag render_emoji() writes, and its source URL.
	 *
	 * The source is already local, so the cache keeps it as it is.
	 *
	 * @return array The source URL and the img tag.
	 */
	protected function emoji_img() {
		$upload_dir = \wp_upload_dir();
		$src        = $upload_dir['baseurl'] . '/activitypub/emoji/party.png';

		return array( $src, Emoji::get_img_tag( $src, 'party' ) );
	}

	/**
	 * Test that url_to_commentid only finds the exact ID or URL.
	 *
	 * @covers ::url_to_commentid
	 * @dataProvider lookalike_uri_provider
	 *
	 * @param string $stored    The stored ID.
	 * @param string $requested The requested ID.
	 */
	public function test_url_to_commentid_matches_exact_id( $stored, $requested ) {
		$comment_id = self::factory()->comment->create();
		\add_comment_meta( $comment_id, 'source_id', \esc_url_raw( $stored ) );
		\add_comment_meta( $comment_id, 'source_url', \esc_url_raw( $stored ) );

		$this->assertNull( Comment::url_to_commentid( $requested ) );

		// The other host's own comment.
		$other_id = self::factory()->comment->create();
		\add_comment_meta( $other_id, 'source_id', \esc_url_raw( $requested ) );

		$this->assertSame( $other_id, Comment::url_to_commentid( $requested ) );
	}
}
