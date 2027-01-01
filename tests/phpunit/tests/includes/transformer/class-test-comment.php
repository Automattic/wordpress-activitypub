<?php
/**
 * Test file for Comment transformer.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Transformer;

use Activitypub\Tests\Equal_Html;
use Activitypub\Transformer\Comment;

/**
 * Test class for Comment Transformer.
 *
 * @coversDefaultClass \Activitypub\Transformer\Comment
 */
class Test_Comment extends \WP_UnitTestCase {
	use Equal_Html;

	/**
	 * Test post ID.
	 *
	 * @var int
	 */
	protected static $post_id;

	/**
	 * Create fake data before tests run.
	 *
	 * @param \WP_UnitTest_Factory $factory Helper that creates fake data.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::$post_id = $factory->post->create();
	}

	/**
	 * Set up before each test.
	 *
	 * The WebFinger mock is added per test rather than once for the class: WP_UnitTestCase
	 * snapshots the hook table around every test, and a filter added in wpSetUpBeforeClass is
	 * only as durable as whatever an earlier class left in that table.
	 */
	public function set_up() {
		parent::set_up();

		\add_filter( 'pre_http_request', array( self::class, 'pre_http_request' ), 10, 3 );
	}

	/**
	 * Tear down after each test.
	 */
	public function tear_down() {
		\remove_filter( 'pre_http_request', array( self::class, 'pre_http_request' ) );

		parent::tear_down();
	}

	/**
	 * The content map must contain the same visitor-visible text as the comment content.
	 *
	 * @dataProvider data_per_viewer_content_filters
	 * @covers ::to_object
	 *
	 * @param string $hook The filter that renders different text for members.
	 */
	public function test_content_map_renders_as_visitor( $hook ) {
		$user_id    = self::factory()->user->create( array( 'role' => 'author' ) );
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_content' => 'Hello',
				'user_id'         => $user_id,
			)
		);

		$per_viewer = static function ( $content ) {
			return $content . ( \is_user_logged_in() ? ' members only' : ' teaser' );
		};
		\add_filter( $hook, $per_viewer );
		\wp_set_current_user( $user_id );

		$object = ( new Comment( \get_comment( $comment_id ) ) )->to_object();

		\remove_filter( $hook, $per_viewer );

		$this->assertStringContainsString( 'teaser', $object->get_content() );
		$this->assertSame( array( $object->get_content() ), \array_values( $object->get_content_map() ), 'The content map must not render the member-only version.' );
		$this->assertSame( $user_id, \get_current_user_id(), 'The current user is restored afterwards.' );
	}

	/**
	 * Content filters that can vary their output by viewer.
	 *
	 * @return array[] Test parameters.
	 */
	public function data_per_viewer_content_filters() {
		return array(
			'comment text'      => array( 'comment_text' ),
			'federated content' => array( 'activitypub_the_content' ),
		);
	}

	/**
	 * Test content generation with reply context.
	 *
	 * @covers ::to_object
	 */
	public function test_content_with_reply_context() {
		// Create a parent ActivityPub comment.
		$parent_comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'    => self::$post_id,
				'comment_author_url' => 'https://remote.example/@author',
				'comment_meta'       => array(
					'protocol' => 'activitypub',
				),
			)
		);

		// Create a reply comment.
		$reply_comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'    => self::$post_id,
				'comment_parent'     => $parent_comment_id,
				'comment_author_url' => 'https://example.net/@remote',
				'comment_meta'       => array(
					'protocol' => 'activitypub',
				),
			)
		);

		// Create a reply comment.
		$test_comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'    => self::$post_id,
				'comment_parent'     => $reply_comment_id,
				'comment_author_url' => 'https://example.com/@test',
			)
		);

		// Transform comment to ActivityPub object.
		$comment     = get_comment( $test_comment_id );
		$transformer = new Comment( $comment );
		$object      = $transformer->to_object();

		// Get the content.
		$content = $object->get_content();

		// Test that reply context is added.
		$this->assert_equal_html( '<p><span class="h-card"><a href="https://example.net/@remote" class="u-url mention" rel="mention">@<span>remote</span></a></span> <span class="h-card"><a href="https://remote.example/@author" class="u-url mention" rel="mention">@<span>author</span></a></span> This is a comment</p>', $content );
	}

	/**
	 * Test that an ancestor with a stored handle is mentioned without a WebFinger request.
	 *
	 * @covers ::extract_reply_context
	 */
	public function test_reply_context_uses_the_stored_handle() {
		$parent_id = self::factory()->comment->create(
			array(
				'comment_post_ID'      => self::$post_id,
				'comment_author_url'   => 'https://stored.example/@author',
				'comment_author_email' => 'author@stored.example',
				'comment_meta'         => array( 'protocol' => 'activitypub' ),
			)
		);
		$reply_id  = self::factory()->comment->create(
			array(
				'comment_post_ID'    => self::$post_id,
				'comment_parent'     => $parent_id,
				'comment_author_url' => 'https://example.com/@test',
			)
		);

		$requests = 0;
		$count    = static function ( $pre, $args, $url ) use ( &$requests ) {
			if ( \str_contains( $url, 'stored.example' ) ) {
				++$requests;
			}
			return $pre;
		};
		\add_filter( 'pre_http_request', $count, 5, 3 );

		$mentions = ( new Comment( \get_comment( $reply_id ) ) )->extract_reply_context();

		\remove_filter( 'pre_http_request', $count, 5 );

		$this->assertSame( array( '@author@stored.example' => 'https://stored.example/@author' ), $mentions );
		$this->assertSame( 0, $requests, 'No request is made for a stored handle.' );
	}

	/**
	 * Test that an ancestor without a stored handle still falls back to WebFinger.
	 *
	 * @covers ::extract_reply_context
	 */
	public function test_reply_context_falls_back_to_webfinger() {
		$parent_id = self::factory()->comment->create(
			array(
				'comment_post_ID'      => self::$post_id,
				'comment_author_url'   => 'https://remote.example/@author',
				'comment_author_email' => '',
				'comment_meta'         => array( 'protocol' => 'activitypub' ),
			)
		);
		$reply_id  = self::factory()->comment->create(
			array(
				'comment_post_ID'    => self::$post_id,
				'comment_parent'     => $parent_id,
				'comment_author_url' => 'https://example.com/@test',
			)
		);

		$mentions = ( new Comment( \get_comment( $reply_id ) ) )->extract_reply_context();

		$this->assertSame( array( '@author@remote.example' => 'https://remote.example/@author' ), $mentions );
	}

	/**
	 * Test that a mention the author already wrote is not prepended a second time.
	 *
	 * A reply composed through the ActivityPub API arrives with its own mention, as a link to
	 * the actor the way Mastodon writes it, or as a bare handle. The reply context must not
	 * repeat it.
	 *
	 * @dataProvider data_content_with_existing_mention
	 *
	 * @param string $content    The comment content as the author wrote it.
	 * @param string $expected   The federated content.
	 * @param string $author_url The parent author's stored URL.
	 */
	public function test_content_does_not_duplicate_an_existing_mention( $content, $expected, $author_url = 'https://remote.example/@author' ) {
		$parent_comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'    => self::$post_id,
				'comment_author_url' => $author_url,
				'comment_meta'       => array(
					'protocol' => 'activitypub',
				),
			)
		);

		$test_comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'    => self::$post_id,
				'comment_parent'     => $parent_comment_id,
				'comment_author_url' => 'https://example.com/@test',
				'comment_content'    => $content,
			)
		);

		$object = ( new Comment( get_comment( $test_comment_id ) ) )->to_object();

		$this->assert_equal_html( $expected, $object->get_content() );
		$this->assertCount( 1, $object->get_tag(), 'The actor is tagged exactly once.' );
	}

	/**
	 * A mention link whose URL cannot be resolved still suppresses the prefix, by URL alone.
	 *
	 * @covers ::get_content
	 */
	public function test_content_does_not_duplicate_a_mention_link_that_does_not_resolve() {
		// The stored author URL resolves, the authored link (no trailing slash) does not.
		$stub = function ( $pre, $args, $url ) {
			if ( ! \str_starts_with( $url, 'https://silent.example/' ) ) {
				return $pre;
			}
			if ( false === \strpos( $url, 'resource=https%3A%2F%2Fsilent.example%2F%40author%2F' ) ) {
				return array(
					'response' => array( 'code' => 404 ),
					'headers'  => array(),
					'body'     => '',
				);
			}

			return array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => \wp_json_encode(
					array(
						'subject' => 'acct:author@silent.example',
						'links'   => array(
							array(
								'rel'  => 'self',
								'type' => 'application/activity+json',
								'href' => 'https://silent.example/@author/',
							),
						),
					)
				),
			);
		};
		\add_filter( 'pre_http_request', $stub, 5, 3 );

		$post_id   = self::factory()->post->create();
		$parent_id = self::factory()->comment->create(
			array(
				'comment_post_ID'    => $post_id,
				'comment_author_url' => 'https://silent.example/@author/',
				'comment_meta'       => array( 'protocol' => 'activitypub' ),
			)
		);
		$reply_id  = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_parent'  => $parent_id,
				'user_id'         => 1,
				'comment_content' => '<a rel="mention" class="u-url mention" href="https://silent.example/@author">@author</a> thanks',
			)
		);

		$content = Comment::transform( \get_comment( $reply_id ) )->to_object()->get_content();

		\remove_filter( 'pre_http_request', $stub, 5 );

		$this->assertSame( 1, \substr_count( $content, 'https://silent.example/@author' ), 'The author is linked once.' );
	}

	/**
	 * Data provider for content that already mentions the reply target.
	 *
	 * @return array[] Test parameters.
	 */
	public function data_content_with_existing_mention() {
		return array(
			'mention as a link'   => array(
				'<a rel="mention" class="u-url mention" href="https://remote.example/@author">@author</a> thanks',
				'<p><a rel="mention" class="u-url mention" href="https://remote.example/@author">@author</a> thanks</p>',
			),
			'mention as a handle' => array(
				'@author@remote.example thanks',
				'<p>@author@remote.example thanks</p>',
			),
			'stored URL has a trailing slash, link does not' => array(
				'<a rel="mention" class="u-url mention" href="https://remote.example/@author">@author</a> thanks',
				'<p><a rel="mention" class="u-url mention" href="https://remote.example/@author">@author</a> thanks</p>',
				'https://remote.example/@author/',
			),
			'no mention'          => array(
				'thanks',
				'<p><span class="h-card"><a href="https://remote.example/@author" class="u-url mention" rel="mention">@<span>author</span></a></span> thanks</p>',
			),
		);
	}

	/**
	 * Test content generation with reply context.
	 *
	 * @param mixed  $data        The response data.
	 * @param array  $parsed_args The request arguments.
	 * @param string $url         The request URL.
	 * @return mixed The response data.
	 */
	public static function pre_http_request( $data, $parsed_args, $url ) {
		if ( \str_starts_with( $url, 'https://remote.example' ) ) {
			return self::dummy_response(
				\wp_json_encode(
					array(
						'subject' => 'acct:author@remote.example',
						'links'   => array(
							array(
								'rel'  => 'self',
								'type' => 'application/activity+json',
								'href' => 'https://remote.example/@author',
							),
						),
					)
				)
			);
		}

		if ( \str_starts_with( $url, 'https://example.net/' ) ) {
			return self::dummy_response(
				\wp_json_encode(
					array(
						'subject' => 'https://example.net/@remote',
						'aliases' => array(
							'acct:remote@example.net',
						),
						'links'   => array(
							array(
								'rel'  => 'self',
								'type' => 'application/activity+json',
								'href' => 'https://example.net/@remote',
							),
						),
					)
				)
			);
		}

		return $data;
	}

	/**
	 * Test Comment image attachment extraction.
	 *
	 * @covers ::get_attachment
	 */
	public function test_comment_image_attachments() {
		// Create a test image attachment.
		$attachment_id = self::factory()->attachment->create_upload_object(
			AP_TESTS_DIR . '/data/assets/test.jpg',
			self::$post_id
		);

		$attachment_url = \wp_get_attachment_url( $attachment_id );

		// Create a comment with HTML image tag.
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_content' => sprintf(
					'This is a test comment with an image: <img src="%s" alt="Test image" />',
					$attachment_url
				),
			)
		);

		$comment = \get_comment( $comment_id );

		// Test the transformer.
		$transformer        = new Comment( $comment );
		$activitypub_object = $transformer->to_object();

		// Check if attachments are present.
		$attachments = $activitypub_object->get_attachment();

		$this->assertIsArray( $attachments, 'Attachments should be an array' );
		$this->assertNotEmpty( $attachments, 'Comment should have attachments when HTML images are present' );
		$this->assertCount( 1, $attachments, 'Comment should have exactly one attachment' );

		// Verify the attachment structure.
		$attachment = $attachments[0];
		$this->assertEquals( 'Image', $attachment['type'] );
		$this->assertNotEmpty( $attachment['url'] );
		$this->assertEquals( 'Test image', $attachment['name'] );
	}

	/**
	 * Test Comment without images.
	 *
	 * @covers ::get_attachment
	 */
	public function test_comment_without_images() {
		// Create a comment without images.
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_content' => 'This is a test comment without any images.',
			)
		);

		$comment = \get_comment( $comment_id );

		// Test the transformer.
		$transformer        = new Comment( $comment );
		$activitypub_object = $transformer->to_object();

		// Check if attachments are empty.
		$attachments = $activitypub_object->get_attachment();

		$this->assertIsArray( $attachments, 'Attachments should be an array' );
		$this->assertEmpty( $attachments, 'Comment should have no attachments when no images are present' );
	}

	/**
	 * Test Comment with external images (should be ignored).
	 *
	 * @covers ::get_attachment
	 */
	public function test_comment_external_images() {
		// Create a comment with external image (should be ignored).
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_content' => 'This has an external image: <img src="https://external-site.com/image.jpg" alt="External image" />',
			)
		);

		$comment = \get_comment( $comment_id );

		// Test the transformer.
		$transformer        = new Comment( $comment );
		$activitypub_object = $transformer->to_object();

		// Check if attachments are empty (external images should be ignored).
		$attachments = $activitypub_object->get_attachment();

		$this->assertIsArray( $attachments, 'Attachments should be an array' );
		$this->assertEmpty( $attachments, 'Comment should ignore external images' );
	}

	/**
	 * Create a dummy response.
	 *
	 * @param string $body The body of the response.
	 *
	 * @return array The dummy response.
	 */
	private static function dummy_response( $body ) {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array( 'code' => 200 ),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
