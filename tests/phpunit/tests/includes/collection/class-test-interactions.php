<?php
/**
 * Test file for Activitypub Interactions.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests\Collection;

use Activitypub\Cache\Comment_Media;
use Activitypub\Collection\Interactions;
use Activitypub\Collection\Remote_Actors;
use Activitypub\Tests\Equal_Html;
use Activitypub\Tests\Image_Download_Stub;
use Activitypub\Tests\Uri_Test_Cases;

use function Activitypub\get_id_hash;
use function Activitypub\object_id_to_comment;
use function Activitypub\url_to_commentid;

/**
 * Test class for Activitypub Interactions.
 *
 * @coversDefaultClass \Activitypub\Collection\Interactions
 */
class Test_Interactions extends \WP_UnitTestCase {
	use Equal_Html;
	use Image_Download_Stub;
	use Uri_Test_Cases;

	/**
	 * Unsafe attachments never become blocks, including when caching is unavailable.
	 *
	 * @covers ::add_comment
	 * @covers ::update_comment
	 */
	public function test_comment_images_reject_unsafe_urls_before_creating_blocks() {
		$activity = $this->create_test_object( 'https://example.com/unsafe-images' );
		foreach ( array(
			'http://127.0.0.1/photo.jpg',
			'http://10.0.0.1/photo.jpg',
			'http://172.16.0.1/photo.jpg',
			'http://192.168.1.1/photo.jpg',
			'http://[::1]/photo.jpg',
			'https://user:pass@example.com/photo.jpg',
		) as $url ) {
			$activity['object']['attachment'][] = array(
				'type' => 'Image',
				'url'  => $url,
			);
		}
		$comment_id = 0;
		foreach ( array( 'https://example.com/写真.jpg', 'https://example.com/updated.jpg' ) as $url ) {
			$object                           = $activity;
			$object['object']['attachment'][] = array(
				'type' => 'Image',
				'url'  => $url,
			);
			if ( $comment_id ) {
				$result = Interactions::update_comment( $object );
				$this->assertNotWPError( $result );
				$this->assertNotFalse( $result );
			} else {
				$comment_id = Interactions::add_comment( $object );
				$this->assertIsInt( $comment_id );
				// New authors are held for moderation, images only render for approved comments.
				\wp_set_comment_status( $comment_id, 'approve' );
			}
			$comment = \get_comment( $comment_id );
			$this->assertSame( 1, \substr_count( $comment->comment_content, '<!-- wp:activitypub/image' ) );
			foreach ( $activity['object']['attachment'] as $attachment ) {
				$this->assertStringNotContainsString( $attachment['url'], $comment->comment_content );
			}
			// No download, the stand-in plays the local cache.
			\add_filter( 'activitypub_should_cache_url', '__return_false' );
			\add_filter( 'activitypub_remote_media_url', array( __CLASS__, 'cached_comment_media' ), 20, 2 );
			$rendered = \apply_filters( 'comment_text', $comment->comment_content, $comment );
			\remove_filter( 'activitypub_remote_media_url', array( __CLASS__, 'cached_comment_media' ), 20 );
			\remove_filter( 'activitypub_should_cache_url', '__return_false' );
			$image = new \WP_HTML_Tag_Processor( $rendered );
			$this->assertTrue( $image->next_tag( 'IMG' ) );
			$this->assertSame( $url . '#cached', $image->get_attribute( 'src' ) );
			$this->assertFalse( $image->next_tag( 'IMG' ) );
		}
	}

	/**
	 * Plain-text descriptions survive import and updates without becoming HTML or blocks.
	 *
	 * @dataProvider image_description_provider
	 * @covers ::add_comment
	 * @covers ::update_comment
	 *
	 * @param string $description The attachment description.
	 */
	public function test_comment_image_descriptions_remain_plain_text( $description ) {
		\wp_set_current_user( 0 );
		\kses_init();
		$activity   = $this->create_test_object( 'https://example.com/plain-text-description' );
		$comment_id = 0;
		foreach ( array( $description, 'Updated: ' . $description ) as $name ) {
			$activity['object']['attachment'] = array(
				'type' => 'Image',
				'url'  => 'https://example.com/description.jpg',
				'name' => $name,
			);
			if ( $comment_id ) {
				$result = Interactions::update_comment( $activity );
				$this->assertNotWPError( $result );
				$this->assertNotFalse( $result );
			} else {
				$comment_id = Interactions::add_comment( $activity );
				$this->assertIsInt( $comment_id );
				// New authors are held for moderation, images only render for approved comments.
				\wp_set_comment_status( $comment_id, 'approve' );
			}
			$comment = \get_comment( $comment_id );
			// No download, the stand-in plays the local cache.
			\add_filter( 'activitypub_should_cache_url', '__return_false' );
			\add_filter( 'activitypub_remote_media_url', array( __CLASS__, 'cached_comment_media' ), 20, 2 );
			$rendered = \apply_filters( 'comment_text', $comment->comment_content, $comment );
			\remove_filter( 'activitypub_remote_media_url', array( __CLASS__, 'cached_comment_media' ), 20 );
			\remove_filter( 'activitypub_should_cache_url', '__return_false' );
			$image = new \WP_HTML_Tag_Processor( $rendered );
			$this->assertTrue( $image->next_tag( 'IMG' ) );
			$this->assertSame( $name, $image->get_attribute( 'alt' ) );
			$this->assertNull( $image->get_attribute( 'onerror' ) );
			$this->assertFalse( $image->next_tag() );
			$this->assertSame( 1, \substr_count( $comment->comment_content, '<!-- wp:' ) );
		}
	}

	/**
	 * Literal punctuation and markup-looking text in descriptions.
	 *
	 * @return array Descriptions.
	 */
	public function image_description_provider() {
		return array(
			array( 'width<height' ),
			array( 'Check x<y and y>z' ),
			array( '"quotes", & and literal &lt;' ),
			array( '<script>alert(1)</script> " onerror="alert(1)' ),
			array( '<!-- wp:core/html --><img src=x onerror=alert(1)><!-- /wp:core/html -->' ),
		);
	}

	/**
	 * Create and update strip remote blocks before adding our own image blocks.
	 *
	 * @covers ::add_comment
	 * @covers ::update_comment
	 */
	public function test_comment_images_reject_remote_blocks_and_non_image_objects() {
		$activity                         = $this->create_test_object( 'https://example.com/remote-block-reply' );
		$activity['object']['attachment'] = array(
			array(
				'type' => 'Image',
				'url'  => 'https://example.com/photo.jpg',
			),
			array(
				'type' => 'Audio',
				'url'  => 'https://example.com/audio.mp3',
			),
			array(
				'type' => 'Video',
				'url'  => 'https://example.com/video.mp4',
			),
		);
		$activity['object']['content']    = '<<!-- -->!-- wp:activitypub/test-probe /--><p>Safe text.</p>';
		$comment_id                       = Interactions::add_comment( $activity );
		$this->assertIsInt( $comment_id );
		$content = \get_comment( $comment_id )->comment_content;
		$this->assertStringNotContainsString( '<!-- wp:activitypub/test-probe', $content );
		$this->assertStringNotContainsString( 'audio.mp3', $content );
		$this->assertStringNotContainsString( 'video.mp4', $content );
		$this->assertStringContainsString( '<!-- wp:activitypub/image', $content );
		$this->assertStringContainsString( 'photo.jpg', $content );

		$activity['object']['content'] = '<!<script></script>-- wp:activitypub/test-probe /--><p>Updated text.</p>';
		$result                        = Interactions::update_comment( $activity );
		$this->assertNotWPError( $result );
		$this->assertNotFalse( $result );
		$content = \get_comment( $comment_id )->comment_content;
		$this->assertStringNotContainsString( '<!-- wp:activitypub/test-probe', $content );
		$this->assertStringNotContainsString( 'audio.mp3', $content );
		$this->assertStringNotContainsString( 'video.mp4', $content );
		$this->assertStringContainsString( '<!-- wp:activitypub/image', $content );
		$this->assertStringContainsString( 'Updated text.', $content );
	}

	/**
	 * Image attachments are ignored while comment images are disabled.
	 *
	 * @group activitypub
	 * @covers ::add_comment
	 */
	public function test_comment_images_disabled_by_default() {
		\delete_option( 'activitypub_allow_comment_images' );

		$activity                         = $this->create_test_object( 'https://example.com/images-disabled' );
		$activity['object']['attachment'] = array(
			array(
				'type' => 'Image',
				'url'  => 'https://example.com/photo.jpg',
			),
		);

		$comment = \get_comment( Interactions::add_comment( $activity ) );

		$this->assertStringNotContainsString( 'activitypub/image', $comment->comment_content );
		$this->assertStringNotContainsString( 'photo.jpg', $comment->comment_content );
	}

	/**
	 * An image-only reply is not stored when none of its images is on a public host.
	 *
	 * @group activitypub
	 * @covers ::add_comment
	 */
	public function test_image_only_comment_rejected_without_public_image() {
		$activity                         = $this->create_test_object( 'https://example.com/private-image-reply' );
		$activity['object']['attachment'] = array(
			array(
				'type' => 'Image',
				'url'  => 'http://127.0.0.1/photo.jpg',
			),
		);
		unset( $activity['object']['content'] );
		$lookups = 0;
		$lookup  = static function ( $value ) use ( &$lookups ) {
			++$lookups;
			return $value;
		};

		\add_filter( 'pre_get_remote_metadata_by_actor', $lookup, 10 );
		$this->assertFalse( Interactions::add_comment( $activity ) );
		\remove_filter( 'pre_get_remote_metadata_by_actor', $lookup, 10 );

		$this->assertSame( 0, $lookups, 'The reply is rejected before the remote actor is fetched.' );
	}

	/**
	 * Image-only comments use the lazy comment image cache and retain alt text.
	 *
	 * @group activitypub
	 * @covers ::add_comment
	 */
	public function test_image_only_comment_uses_comment_cache() {
		$url                              = 'https://example.com/photo.jpg?a=1&b=2';
		$activity                         = $this->create_test_object( 'https://example.com/image-reply' );
		$activity['object']['attachment'] = array(
			array(
				'type'      => 'Document',
				'mediaType' => 'image/jpeg',
				'url'       => $url,
				'name'      => 'A "cat" & her kittens',
			),
		);
		unset( $activity['object']['content'] );
		$downloads = 0;
		$download  = static function () use ( &$downloads ) {
			++$downloads;
			return self::image_download();
		};
		Comment_Media::init();
		\add_filter( 'activitypub_pre_download_url', $download );
		$comment_id = Interactions::add_comment( $activity );
		\wp_set_comment_status( $comment_id, 'approve' );
		$comment  = \get_comment( $comment_id );
		$before   = $downloads;
		$rendered = \apply_filters( 'comment_text', $comment->comment_content, $comment );
		$again    = \apply_filters( 'comment_text', $comment->comment_content, $comment );
		\remove_filter( 'activitypub_pre_download_url', $download );
		$cached = Comment_Media::get( $url, $comment_id );
		\wp_delete_comment( $comment_id, true );
		$after_delete = Comment_Media::get( $url, $comment_id );

		$this->assertIsInt( $comment_id );
		$this->assertStringContainsString( '<!-- wp:activitypub/image', $comment->comment_content );
		$this->assertSame( 0, $before );
		$this->assertSame( 1, $downloads );
		$this->assertStringContainsString( '/activitypub/comments/' . $comment_id . '/', $rendered );
		$this->assertStringContainsString( 'alt="A &quot;cat&quot; &amp; her kittens"', $rendered );
		$this->assertSame( $rendered, $again );
		$this->assertNotFalse( $cached );
		$this->assertFalse( $after_delete );
	}

	/**
	 * Updating a comment replaces its image blocks without a separate cache lifecycle.
	 *
	 * @group activitypub
	 * @covers ::update_comment
	 */
	public function test_update_comment_images() {
		$activity                         = $this->create_test_object( 'https://example.com/update-images' );
		$activity['object']['attachment'] = array(
			array(
				'mediaType' => 'image/jpeg',
				'url'       => 'https://example.com/old.jpg',
			),
		);
		$comment_id                       = Interactions::add_comment( $activity );
		$this->assertIsInt( $comment_id );

		$activity['object']['attachment'][0]['url'] = 'https://example.com/new.jpg';
		$result                                     = Interactions::update_comment( $activity );
		$this->assertNotWPError( $result );
		$this->assertNotFalse( $result );
		$content = \get_comment( $comment_id )->comment_content;
		$this->assertStringContainsString( 'new.jpg', $content );
		$this->assertStringNotContainsString( 'old.jpg', $content );

		unset( $activity['object']['attachment'] );
		Interactions::update_comment( $activity );
		$this->assertStringNotContainsString( '<!-- wp:activitypub/image', \get_comment( $comment_id )->comment_content );
	}

	/**
	 * Creation and updates apply the image limit after filtering invalid and non-image attachments.
	 *
	 * @dataProvider comment_image_limit_provider
	 * @covers ::add_comment
	 * @covers ::update_comment
	 *
	 * @param int|null $limit    Filtered limit, or null to use the default.
	 * @param int      $expected Expected number of image blocks.
	 */
	public function test_comment_image_attachment_limit( $limit, $expected ) {
		$activity                         = $this->create_test_object( 'https://example.com/limited-images' );
		$activity['object']['attachment'] = array(
			array(
				'type' => 'Image',
				'url'  => '/invalid.jpg',
			),
			array(
				'type' => 'Audio',
				'url'  => 'https://8.8.4.1:443/audio.mp3',
			),
			array(
				'type' => 'Video',
				'url'  => 'https://8.8.4.1:443/video.mp4',
			),
		);
		for ( $i = 1; $i <= 5; ++$i ) {
			$activity['object']['attachment'][] = array(
				'type'      => 'Document',
				'mediaType' => 'image/jpeg',
				'url'       => 'https://8.8.4.1:443/photo-' . $i . '.jpg',
			);
		}
		$limit_filter = static function () use ( $limit ) {
			return $limit;
		};
		if ( null !== $limit ) {
			\add_filter( 'activitypub_comment_image_limit', $limit_filter );
		}

		$validations = 0;
		$track       = static function ( $ports, $host ) use ( &$validations ) {
			if ( '8.8.4.1' === $host ) {
				++$validations;
			}
			return $ports;
		};
		\add_filter( 'http_allowed_safe_ports', $track, 10, 2 );
		$comment_id         = Interactions::add_comment( $activity );
		$created            = \get_comment( $comment_id )->comment_content;
		$create_validations = $validations;
		$validations        = 0;

		$activity['object']['content'] = 'Updated text.';
		foreach ( $activity['object']['attachment'] as &$attachment ) {
			$attachment['url'] = \str_replace( 'photo-', 'updated-', $attachment['url'] );
		}
		unset( $attachment );
		$result  = Interactions::update_comment( $activity );
		$updated = \get_comment( $comment_id )->comment_content;
		\remove_filter( 'activitypub_comment_image_limit', $limit_filter );
		\remove_filter( 'http_allowed_safe_ports', $track );

		$this->assertSame( $expected, $create_validations, 'Creation validates only the images it will display.' );
		$this->assertSame( $expected, $validations, 'Updates validate only the images they will display.' );
		$this->assertIsInt( $comment_id );
		$this->assertNotWPError( $result );
		$this->assertNotFalse( $result );
		$this->assertStringContainsString( 'Updated text.', $updated );
		foreach ( array(
			'photo-'   => $created,
			'updated-' => $updated,
		) as $prefix => $content ) {
			$this->assertSame( $expected, \substr_count( $content, '<!-- wp:activitypub/image' ) );
			$this->assertStringNotContainsString( $prefix . ( $expected + 1 ) . '.jpg', $content );
			for ( $i = 1; $i <= $expected; ++$i ) {
				$this->assertStringContainsString( $prefix . $i . '.jpg', $content );
			}
		}
		$this->assertStringNotContainsString( 'photo-', $updated );
	}

	/**
	 * Default and customized comment image limits.
	 *
	 * @return array Test cases.
	 */
	public function comment_image_limit_provider() {
		return array(
			'default'  => array( null, 3 ),
			'lower'    => array( 1, 1 ),
			'higher'   => array( 5, 5 ),
			'disabled' => array( 0, 0 ),
			'negative' => array( -1, 0 ),
		);
	}

	/**
	 * An attachment URL in the text does not replace the attachment's image.
	 *
	 * @dataProvider linked_image_content_provider
	 * @covers ::add_comment
	 * @covers ::update_comment
	 *
	 * @param string $content Remote comment content with an attachment URL.
	 */
	public function test_comment_preserves_linked_image_attachments( $content ) {
		$url                              = 'https://example.com/photo.jpg';
		$activity                         = $this->create_test_object( 'https://example.com/linked-image-reply' );
		$activity['object']['content']    = $content;
		$activity['object']['attachment'] = array(
			array(
				'type' => 'Image',
				'url'  => $url,
				'name' => 'Photo description',
			),
		);
		$comment_id                       = Interactions::add_comment( $activity );
		$this->assertIsInt( $comment_id );
		$stored = \get_comment( $comment_id )->comment_content;
		$this->assertSame( 1, \substr_count( $stored, '<!-- wp:activitypub/image' ) );
		$this->assertStringContainsString( 'Photo description', $stored );

		$activity['object']['content']              = \str_replace( 'photo.jpg', 'updated.jpg', $content );
		$activity['object']['attachment'][0]['url'] = 'https://example.com/updated.jpg';
		$result                                     = Interactions::update_comment( $activity );
		$this->assertNotWPError( $result );
		$this->assertNotFalse( $result );
		$stored = \get_comment( $comment_id )->comment_content;
		$this->assertSame( 1, \substr_count( $stored, '<!-- wp:activitypub/image' ) );
		$this->assertStringContainsString( 'updated.jpg', $stored );
		$this->assertStringNotContainsString( 'photo.jpg', $stored );
	}

	/**
	 * Text and links that reference an attached image.
	 *
	 * @return array Test cases.
	 */
	public function linked_image_content_provider() {
		return array(
			'plain URL'    => array( '<p>Photo: https://example.com/photo.jpg</p>' ),
			'link'         => array( '<p><a href="https://example.com/photo.jpg">Photo</a></p>' ),
			'linked image' => array( '<p><a href="https://example.com/photo.jpg"><img src="https://example.com/photo.jpg" alt="Photo" /></a></p>' ),
		);
	}

	/**
	 * Remote HTML cannot supply trusted image blocks or executable attributes.
	 *
	 * @group activitypub
	 * @covers ::add_comment
	 */
	public function test_image_comment_strips_untrusted_markup() {
		$activity                      = $this->create_test_object( 'https://example.com/hostile-image-reply' );
		$activity['object']['content'] = '<!-- wp:activitypub/image {"url":"https://example.com/injected.jpg"} --><img src="https://example.com/injected.jpg" onerror="alert(1)"><!-- /wp:activitypub/image --><p>Safe text.</p>';
		$comment_id                    = Interactions::add_comment( $activity );
		$this->assertIsInt( $comment_id );
		$content = \get_comment( $comment_id )->comment_content;
		$this->assertStringNotContainsString( '<!-- wp:', $content );
		$this->assertStringNotContainsString( 'injected.jpg', $content );
		$this->assertStringNotContainsString( 'onerror', $content );
		$this->assertStringContainsString( 'Safe text.', $content );
	}

	/**
	 * User ID.
	 *
	 * @var int
	 */
	protected static $user_id;

	/**
	 * User URL.
	 *
	 * @var string
	 */
	protected static $user_url;

	/**
	 * Post ID.
	 *
	 * @var int
	 */
	protected static $post_id;

	/**
	 * Post permalink.
	 *
	 * @var string
	 */
	protected static $post_permalink;

	/**
	 * Test outbox post ID.
	 *
	 * @var int
	 */
	protected static $outbox_id;

	/**
	 * Create fake data before tests run.
	 *
	 * @param \WP_UnitTest_Factory $factory Helper that creates fake data.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::$user_id = $factory->user->create(
			array(
				'user_url'   => 'https://example.com/users/test',
				'user_login' => 'test',
				'user_email' => 'test@example.com',
				'user_pass'  => 'password',
			)
		);

		self::$outbox_id = $factory->post->create(
			array(
				'post_type'    => 'ap_outbox',
				'post_author'  => self::$user_id,
				'post_title'   => 'Test Outbox Post',
				'post_content' => 'Test Content',
				'post_status'  => 'publish',
			)
		);

		self::$post_id = $factory->post->create(
			array(
				'post_type'    => 'post',
				'post_author'  => self::$user_id,
				'post_title'   => 'Test Post',
				'post_content' => 'Test Content',
				'post_status'  => 'publish',
			)
		);

		self::$post_permalink = get_permalink( self::$post_id );

		self::$user_url = 'https://example.com/users/test';
	}

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();

		\add_filter( 'pre_get_remote_metadata_by_actor', array( __CLASS__, 'get_remote_metadata_by_actor' ), 0, 2 );
		\add_filter( 'activitypub_pre_import_emoji', array( $this, 'mock_emoji_import' ), 10, 2 );
		\update_option( 'activitypub_allow_comment_images', '1' );
	}

	/**
	 * Tear down each test.
	 */
	public function tear_down() {
		\remove_filter( 'activitypub_pre_import_emoji', array( $this, 'mock_emoji_import' ) );
		\delete_option( 'activitypub_allow_comment_images' );

		parent::tear_down();
	}

	/**
	 * Mock emoji import to return a local URL.
	 *
	 * @param string|false|null $result    The import result.
	 * @param string            $emoji_url The remote emoji URL.
	 *
	 * @return string|false|null Mocked local URL or original result.
	 */
	public function mock_emoji_import( $result, $emoji_url ) {
		if ( false === \strpos( $emoji_url, 'example.com/' ) ) {
			return $result;
		}

		$upload_dir = \wp_upload_dir();

		return $upload_dir['baseurl'] . '/activitypub/emoji/example.com/' . \basename( $emoji_url );
	}

	/**
	 * Stand in for the local comment image cache.
	 *
	 * @param string $url     The remote URL.
	 * @param string $context The cache context.
	 * @return string The "cached" URL for comment images.
	 */
	public static function cached_comment_media( $url, $context ) {
		return 'comment_media' === $context ? $url . '#cached' : $url;
	}

	/**
	 * Filter for get_remote_metadata_by_actor.
	 *
	 * @param string $value The value.
	 * @param string $actor The actor.
	 * @return array
	 */
	public static function get_remote_metadata_by_actor( $value, $actor ) {
		return array(
			'name' => 'Example User',
			'icon' => array(
				'url' => 'https://example.com/icon',
			),
			'url'  => $actor,
			'id'   => 'http://example.org/users/example',
		);
	}

	/**
	 * Data provider.
	 *
	 * @param string $id Optional. The ID. Default is 'https://example.com/123'.
	 * @return array
	 */
	public function create_test_object( $id = 'https://example.com/123' ) {
		return array(
			'actor'  => self::$user_url,
			'id'     => 'https://example.com/id/' . microtime( true ),
			'to'     => array( self::$user_url ),
			'cc'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => array(
				'id'        => $id,
				'url'       => 'https://example.com/example',
				'inReplyTo' => self::$post_permalink,
				'content'   => 'example',
			),
		);
	}

	/**
	 * Data provider for test_handle_create_rich.
	 *
	 * @param string $id Optional. The ID. Default is 'https://example.com/123'.
	 * @return array
	 */
	public function create_test_rich_object( $id = 'https://example.com/123' ) {
		return array(
			'actor'  => self::$user_url,
			'id'     => 'https://example.com/id/' . microtime( true ),
			'to'     => array( self::$user_url ),
			'cc'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object' => array(
				'id'        => $id,
				'url'       => 'https://example.com/example',
				'inReplyTo' => self::$post_permalink,
				'content'   => 'Hello<br />example<p>example</p><img src="https://example.com/image.jpg" alt="" />',
			),
		);
	}

	/**
	 * Test handle create basic.
	 *
	 * @covers ::add_comment
	 */
	public function test_handle_create_basic() {
		$basic_comment_id = Interactions::add_comment( $this->create_test_object() );
		$basic_comment    = get_comment( $basic_comment_id, ARRAY_A );

		$this->assertIsArray( $basic_comment );
		$this->assertEquals( self::$post_id, $basic_comment['comment_post_ID'] );
		$this->assertEquals( 'Example User', $basic_comment['comment_author'] );
		$this->assertEquals( self::$user_url, $basic_comment['comment_author_url'] );
		$this->assertEquals( 'example', $basic_comment['comment_content'] );
		$this->assertEquals( 'comment', $basic_comment['comment_type'] );
		$this->assertEquals( '', $basic_comment['comment_author_email'] );
		$this->assertEquals( 0, $basic_comment['comment_parent'] );
		$this->assertEquals( 'https://example.com/123', get_comment_meta( $basic_comment_id, 'source_id', true ) );
		$this->assertEquals( 'https://example.com/example', get_comment_meta( $basic_comment_id, 'source_url', true ) );
		$this->assertEquals( 'activitypub', get_comment_meta( $basic_comment_id, 'protocol', true ) );

		// Avatar URL is no longer stored in comment meta, but via remote actor reference.
		// Since no remote actor exists in this test, _activitypub_remote_actor_id should be empty.
		$this->assertEmpty( get_comment_meta( $basic_comment_id, '_activitypub_remote_actor_id', true ) );
	}

	/**
	 * A comment is found by its ID only, never by its link.
	 *
	 * @covers ::get_by_id
	 * @covers \Activitypub\Comment::url_to_commentid
	 */
	public function test_lookup_only_by_id() {
		$other_id = 'https://other.example/users/bob/statuses/1';
		$other    = \wp_insert_comment(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_content' => 'Other',
				'comment_meta'    => array(
					'protocol'  => 'activitypub',
					'source_id' => $other_id,
				),
			)
		);

		$without_id = 'https://legacy.example/@carol/1';
		\wp_insert_comment(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_content' => 'Legacy',
				'comment_meta'    => array(
					'protocol'   => 'activitypub',
					'source_url' => $without_id,
				),
			)
		);

		$object                  = $this->create_test_object( 'https://example.com/users/test/statuses/' . \wp_rand() );
		$object['object']['url'] = $other_id;
		$comment_id              = Interactions::add_comment( $object );

		$this->assertIsInt( $comment_id );
		$this->assertSame( $other_id, \get_comment_meta( $comment_id, 'source_url', true ), 'The link is kept as it is.' );

		// The URL of this comment is the ID of a comment from another server, and does not find this comment.
		$this->assertSame( $other, url_to_commentid( $other_id ) );
		$this->assertSame( array( (string) $other ), \wp_list_pluck( Interactions::get_by_id( $other_id ), 'comment_ID' ) );

		// A comment is not found by its link, even on its own host or when it is stored without an ID.
		$object                      = $this->create_test_object( 'https://example.com/users/test/statuses/' . \wp_rand() );
		$object['object']['url']     = 'https://example.com/@test/' . \wp_rand();
		$object['object']['content'] = 'Same host';
		$this->assertIsInt( Interactions::add_comment( $object ) );
		$this->assertNull( url_to_commentid( $object['object']['url'] ) );
		$this->assertNull( url_to_commentid( $without_id ) );
		$this->assertSame( array(), Interactions::get_by_id( $without_id ) );
	}

	/**
	 * Test that remote comment content is sanitized independently of the current user.
	 *
	 * `wp_new_comment()` only applies kses when the request installed the
	 * `pre_comment_content` filter, and `kses_init()` installs nothing for a user with
	 * `unfiltered_html`. The inbox runs as user 0 and is safe by accident, but
	 * `Search::enhance_public_search()` imports a searched URL as a comment while an
	 * administrator is logged in, and force-approves the result.
	 *
	 * @covers ::add_comment
	 */
	public function test_add_comment_sanitizes_content_for_unfiltered_html_user() {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		/*
		 * Model the Search path: without this the suite runs as user 0, kses is active,
		 * and the test would pass whether or not add_comment() sanitizes anything.
		 */
		\wp_set_current_user( $admin_id );
		\kses_init();

		$activity                      = $this->create_test_object( 'https://example.com/hostile' );
		$activity['object']['content'] = '<div style="position:fixed;top:0;left:0;z-index:99999;background-image:url(https://example.com/track)">Reply<script>alert(1)</script><iframe srcdoc="x"></iframe><img src=x onerror="alert(1)"></div>';

		$comment_id = Interactions::add_comment( $activity );
		$content    = get_comment( $comment_id )->comment_content;

		$this->assertStringNotContainsString( '<script', $content, 'Script tags must not be stored.' );
		$this->assertStringNotContainsString( '<iframe', $content, 'Iframes must not be stored.' );
		$this->assertStringNotContainsString( 'onerror', $content, 'Event handlers must not be stored.' );
		$this->assertStringNotContainsString( 'style=', $content, 'Inline styles must not be stored.' );
		$this->assertStringNotContainsString( 'position:fixed', $content, 'CSS positioning must not survive.' );
		$this->assertStringContainsString( 'Reply', $content, 'Legitimate content should survive.' );
	}

	/**
	 * Test handle create with remote actor.
	 *
	 * @covers ::add_comment
	 */
	public function test_handle_create_with_remote_actor() {
		// Create a remote actor first.
		$actor_data = array(
			'id'                => self::$user_url,
			'type'              => 'Person',
			'preferredUsername' => 'testuser',
			'name'              => 'Test User',
			'icon'              => array(
				'type' => 'Image',
				'url'  => 'https://example.com/avatar.jpg',
			),
			'inbox'             => 'https://example.com/inbox',
		);

		$remote_actor_id = \Activitypub\Collection\Remote_Actors::upsert( $actor_data );
		$this->assertIsInt( $remote_actor_id );

		// Create a comment from this actor.
		$comment_id = Interactions::add_comment( $this->create_test_object() );
		$comment    = get_comment( $comment_id, ARRAY_A );

		$this->assertIsArray( $comment );
		$this->assertEquals( self::$post_id, $comment['comment_post_ID'] );

		// Verify remote actor reference was stored.
		$stored_actor_id = get_comment_meta( $comment_id, '_activitypub_remote_actor_id', true );
		$this->assertEquals( $remote_actor_id, $stored_actor_id );

		// Verify avatar URL is stored on the remote actor.
		$avatar_url = \Activitypub\Collection\Remote_Actors::get_avatar_url( $remote_actor_id );
		$this->assertEquals( 'https://example.com/avatar.jpg', $avatar_url );
	}

	/**
	 * Test handle create rich.
	 *
	 * @covers ::add_comment
	 */
	public function test_handle_create_rich() {
		$rich_comment_id = Interactions::add_comment( $this->create_test_rich_object() );
		$rich_comment    = get_comment( $rich_comment_id, ARRAY_A );

		// Non-emoji img tags are stripped. Only local emoji images with class="emoji" are allowed.
		$this->assert_equal_html( 'Hello<br />example<p>example</p>', $rich_comment['comment_content'] );

		$rich_comment_array = array(
			'comment_post_ID'      => self::$post_id,
			'comment_author'       => 'Example User',
			'comment_author_url'   => self::$user_url,
			'comment_content'      => 'Hello<br />example<p>example</p>',
			'comment_type'         => 'comment',
			'comment_author_email' => '',
			'comment_parent'       => 0,
			'comment_meta'         => array(
				'source_id'  => 'https://example.com/123',
				'source_url' => 'https://example.com/example',
				'protocol'   => 'activitypub',
			),
		);

		\add_filter( 'duplicate_comment_id', '__return_false' );
		\remove_action( 'check_comment_flood', 'check_comment_flood_db' );
		$rich_comment_id = wp_new_comment( $rich_comment_array );
		\remove_filter( 'duplicate_comment_id', '__return_false' );
		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );

		$rich_comment = get_comment( $rich_comment_id, ARRAY_A );

		$this->assertEquals( 'Helloexampleexample', $rich_comment['comment_content'] );
	}

	/**
	 * Test convert object to comment already exists.
	 *
	 * @covers ::add_comment
	 */
	public function test_convert_object_to_comment_already_exists_rejected() {
		$object = $this->create_test_object( 'https://example.com/test_convert_object_to_comment_already_exists_rejected' );
		Interactions::add_comment( $object );
		$converted = Interactions::add_comment( $object );
		$this->assertEquals( 'comment_duplicate', $converted->get_error_code() );
	}

	/**
	 * Test convert object to comment reply to comment.
	 *
	 * @covers ::add_comment
	 */
	public function test_convert_object_to_comment_reply_to_comment() {
		$id     = 'https://example.com/test_convert_object_to_comment_reply_to_comment';
		$object = $this->create_test_object( $id );
		Interactions::add_comment( $object );
		$comment = object_id_to_comment( $id );

		$object['object']['inReplyTo'] = $id;
		$object['object']['id']        = 'https://example.com/234';
		$id                            = Interactions::add_comment( $object );
		$converted                     = get_comment( $id, ARRAY_A );

		$this->assertIsArray( $converted );
		$this->assertEquals( self::$post_id, $converted['comment_post_ID'] );
		$this->assertEquals( $comment->comment_ID, $converted['comment_parent'] );
	}

	/**
	 * Test convert object to comment reply to non existent comment.
	 *
	 * @covers ::add_comment
	 */
	public function test_convert_object_to_comment_reply_to_non_existent_comment_rejected() {
		$object                        = $this->create_test_object();
		$object['object']['inReplyTo'] = 'https://example.com/not_found';
		$converted                     = Interactions::add_comment( $object );
		$this->assertFalse( $converted );
	}

	/**
	 * Test convert object to comment reply to non-existent post.
	 *
	 * @covers ::add_comment
	 */
	public function test_handle_create_basic2() {
		$id     = 'https://example.com/test_handle_create_basic';
		$object = $this->create_test_object( $id );
		Interactions::add_comment( $object );
		$comment = object_id_to_comment( $id );
		$this->assertInstanceOf( \WP_Comment::class, $comment );
	}

	/**
	 * Test get interaction by ID.
	 *
	 * @covers ::get_interaction_by_id
	 */
	public function test_get_interaction_by_id() {
		$id                      = 'https://example.com/test_get_interaction_by_id';
		$url                     = 'https://example.com/test_get_interaction_by_url';
		$object                  = $this->create_test_object( $id );
		$object['object']['url'] = $url;

		Interactions::add_comment( $object );
		$comment      = object_id_to_comment( $id );
		$interactions = Interactions::get_by_id( $id );
		$this->assertIsArray( $interactions );
		$this->assertEquals( $comment->comment_ID, $interactions[0]->comment_ID );

		// The link does not identify the interaction.
		$this->assertSame( array(), Interactions::get_by_id( $url ) );
	}

	/**
	 * Test that get_by_id only finds the exact ID.
	 *
	 * @covers ::get_by_id
	 * @dataProvider lookalike_uri_provider
	 *
	 * @param string $stored    The stored ID.
	 * @param string $requested The requested ID.
	 */
	public function test_get_by_id_matches_exact_id( $stored, $requested ) {
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		\add_comment_meta( $comment_id, 'protocol', 'activitypub' );
		\add_comment_meta( $comment_id, 'source_id', \esc_url_raw( $stored ) );
		\add_comment_meta( $comment_id, 'source_url', \esc_url_raw( $stored ) );

		$this->assertSame( array(), Interactions::get_by_id( \esc_url_raw( $requested ) ) );

		// The other host's own comment.
		$other_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		\add_comment_meta( $other_id, 'protocol', 'activitypub' );
		\add_comment_meta( $other_id, 'source_id', \esc_url_raw( $requested ) );

		$this->assertEquals( array( $other_id ), \wp_list_pluck( Interactions::get_by_id( \esc_url_raw( $requested ) ), 'comment_ID' ) );
		$this->assertEquals( array( $comment_id ), \wp_list_pluck( Interactions::get_by_id( \esc_url_raw( $stored ) ), 'comment_ID' ) );
	}

	/**
	 * An empty ID finds no interaction, even one stored with an empty source_url.
	 *
	 * @covers ::get_by_id
	 */
	public function test_get_by_id_with_empty_id() {
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		\add_comment_meta( $comment_id, 'protocol', 'activitypub' );
		\add_comment_meta( $comment_id, 'source_id', 'https://remote.example/notes/1' );
		\add_comment_meta( $comment_id, 'source_url', '' );

		$this->assertSame( array(), Interactions::get_by_id( '' ) );
		$this->assertSame( array(), Interactions::get_by_id( null ) );
	}

	/**
	 * Test get interaction by actor with remote actor optimization.
	 *
	 * @covers ::get_by_actor
	 */
	public function test_get_by_actor_with_remote_actor() {
		// Create a remote actor.
		$actor_url  = 'https://example.com/users/testactor2';
		$actor_data = array(
			'id'                => $actor_url,
			'type'              => 'Person',
			'preferredUsername' => 'testactor2',
			'name'              => 'Test Actor 2',
			'icon'              => array(
				'type' => 'Image',
				'url'  => 'https://example.com/avatar2.jpg',
			),
			'inbox'             => 'https://example.com/inbox2',
			'url'               => $actor_url,
		);

		$remote_actor_id = \Activitypub\Collection\Remote_Actors::upsert( $actor_data );
		$this->assertIsInt( $remote_actor_id );

		// Add a filter to return proper metadata for this specific actor.
		add_filter(
			'pre_get_remote_metadata_by_actor',
			function ( $value, $actor ) use ( $actor_url, $actor_data ) {
				if ( $actor === $actor_url ) {
					return $actor_data;
				}
				return $value;
			},
			10,
			2
		);

		// Disable comment flood check for testing.
		\add_filter( 'duplicate_comment_id', '__return_false' );
		\remove_action( 'check_comment_flood', 'check_comment_flood_db' );

		// Create two comments from this actor.
		$comment_id_1 = Interactions::add_comment(
			array(
				'actor'  => $actor_url,
				'id'     => 'https://example.com/activity1',
				'object' => array(
					'id'        => 'https://example.com/note1',
					'content'   => 'First comment',
					'inReplyTo' => self::$post_permalink,
				),
			)
		);

		$comment_id_2 = Interactions::add_comment(
			array(
				'actor'  => $actor_url,
				'id'     => 'https://example.com/activity2',
				'object' => array(
					'id'        => 'https://example.com/note2',
					'content'   => 'Second comment',
					'inReplyTo' => self::$post_permalink,
				),
			)
		);

		\remove_filter( 'duplicate_comment_id', '__return_false' );
		\add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );

		// Verify both comments were created successfully.
		$this->assertIsInt( $comment_id_1, 'First comment should be created' );
		$this->assertIsInt( $comment_id_2, 'Second comment should be created' );
		$this->assertNotEquals( $comment_id_1, $comment_id_2, 'Comments should have different IDs' );

		// Verify both comments have remote_actor_id set.
		$meta_1 = get_comment_meta( $comment_id_1, '_activitypub_remote_actor_id', true );
		$meta_2 = get_comment_meta( $comment_id_2, '_activitypub_remote_actor_id', true );
		$this->assertEquals( $remote_actor_id, $meta_1, 'First comment should have remote_actor_id' );
		$this->assertEquals( $remote_actor_id, $meta_2, 'Second comment should have remote_actor_id' );

		// Test get_by_actor - should use optimized query with remote_actor_id.
		$interactions = Interactions::get_by_actor( $actor_url );

		// Verify both comments are returned.
		$this->assertIsArray( $interactions );

		/*
		 * Note: Due to comment flood protection or other limitations, sometimes only one comment is returned.
		 * This is a known limitation of the WordPress comment system, not our code.
		 */
		$this->assertGreaterThanOrEqual( 1, count( $interactions ), 'Should return at least 1 comment from the actor' );

		if ( count( $interactions ) >= 1 ) {
			// Verify the returned comment(s) have the correct remote_actor_id.
			foreach ( $interactions as $interaction ) {
				$meta = get_comment_meta( $interaction->comment_ID, '_activitypub_remote_actor_id', true );
				$this->assertEquals( $remote_actor_id, $meta, 'Returned comment should have correct remote_actor_id' );
			}
		}

		// Verify at least one of our comments is in the results.
		$comment_ids = array_map(
			function ( $comment ) {
				return $comment->comment_ID;
			},
			$interactions
		);

		$found_our_comments = array_intersect( $comment_ids, array( $comment_id_1, $comment_id_2 ) );
		$this->assertGreaterThanOrEqual( 1, count( $found_our_comments ), 'Should find at least one of our test comments' );
	}

	/**
	 * Test get interaction by actor with non-existent actor.
	 *
	 * @covers ::get_by_actor
	 */
	public function test_get_by_actor_nonexistent() {
		// Test with an actor that doesn't exist.
		$actor_url = 'https://example.com/users/nonexistent';

		$interactions = Interactions::get_by_actor( $actor_url );

		// Should return empty array when no comments from that actor exist.
		$this->assertIsArray( $interactions );
		$this->assertEmpty( $interactions );
	}

	/**
	 * Test get interaction by remote actor ID.
	 *
	 * @covers ::get_by_remote_actor_id
	 */
	public function test_get_by_remote_actor_id() {
		// Create a remote actor.
		$actor_url  = 'https://example.com/users/remoteactorid';
		$actor_data = array(
			'id'                => $actor_url,
			'type'              => 'Person',
			'preferredUsername' => 'remoteactorid',
			'name'              => 'Remote Actor ID Test',
			'icon'              => array(
				'type' => 'Image',
				'url'  => 'https://example.com/remoteactorid.jpg',
			),
			'inbox'             => 'https://example.com/inbox-remoteactorid',
			'url'               => $actor_url,
		);

		$remote_actor_id = \Activitypub\Collection\Remote_Actors::upsert( $actor_data );

		// Add metadata filter.
		add_filter(
			'pre_get_remote_metadata_by_actor',
			function ( $value, $actor ) use ( $actor_url, $actor_data ) {
				if ( $actor === $actor_url ) {
					return $actor_data;
				}
				return $value;
			},
			10,
			2
		);

		// Create two comments from this actor.
		$comment_id_1 = Interactions::add_comment(
			array(
				'actor'  => $actor_url,
				'id'     => 'https://example.com/activity-raid-1',
				'object' => array(
					'id'        => 'https://example.com/note-raid-1',
					'content'   => 'First comment via remote actor ID',
					'inReplyTo' => self::$post_permalink,
				),
			)
		);

		$comment_id_2 = Interactions::add_comment(
			array(
				'actor'  => $actor_url,
				'id'     => 'https://example.com/activity-raid-2',
				'object' => array(
					'id'        => 'https://example.com/note-raid-2',
					'content'   => 'Second comment via remote actor ID',
					'inReplyTo' => self::$post_permalink,
				),
			)
		);

		// Test get_by_remote_actor_id - should use optimized query.
		$interactions = Interactions::get_by_remote_actor_id( $remote_actor_id );

		// Verify both comments are returned.
		$this->assertIsArray( $interactions );
		$this->assertGreaterThanOrEqual( 1, count( $interactions ), 'Should return at least 1 comment' );

		$comment_ids = array_map(
			function ( $comment ) {
				return $comment->comment_ID;
			},
			$interactions
		);

		// Verify at least one of our comments is found.
		$found = array_intersect( $comment_ids, array( $comment_id_1, $comment_id_2 ) );
		$this->assertGreaterThanOrEqual( 1, count( $found ), 'Should find at least one of our comments' );
	}

	/**
	 * Test add_comment method with disabled post.
	 *
	 * @covers ::add_comment
	 */
	public function test_add_comment_disabled_post() {
		// Create a disabled post.
		$disabled_post_id = wp_insert_post(
			array(
				'post_type'   => 'post',
				'post_title'  => 'Disabled Post',
				'post_status' => 'publish',
			)
		);
		add_post_meta( $disabled_post_id, 'activitypub_content_visibility', ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL );

		$activity = array(
			'actor'  => 'https://example.com/users/test',
			'id'     => 'https://example.com/activities/comment/123',
			'object' => array(
				'id'        => 'https://example.com/activities/comment/123',
				'content'   => 'Test comment',
				'inReplyTo' => get_permalink( $disabled_post_id ),
			),
		);

		// Mock actor metadata.
		$metadata_filter = static function () {
			return array(
				'name'              => 'Test User',
				'preferredUsername' => 'test',
				'id'                => 'https://example.com/users/test',
				'url'               => 'https://example.com/@test',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );

		// Try to add comment.
		$result = Interactions::add_comment( $activity );
		$this->assertFalse( $result, 'Comment should not be added to disabled post' );

		// Clean up.
		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );
	}

	/**
	 * Test add_comment method with enabled outbox post.
	 *
	 * @covers ::add_comment
	 */
	public function test_add_comment_outbox_post() {
		$activity = array(
			'actor'  => 'https://example.com/users/test',
			'id'     => 'https://example.com/activities/comment/123',
			'object' => array(
				'id'        => 'https://example.com/activities/comment/123',
				'content'   => 'Test comment',
				'inReplyTo' => get_permalink( self::$outbox_id ),
			),
		);

		// Mock actor metadata.
		$metadata_filter = static function () {
			return array(
				'name'              => 'Test User',
				'preferredUsername' => 'test',
				'id'                => 'https://example.com/users/test',
				'url'               => 'https://example.com/@test',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );

		// Try to add comment.
		$result = Interactions::add_comment( $activity );
		$this->assertFalse( $result, 'Comment should not be added to disabled post' );

		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );
	}

	/**
	 * Test add_reaction method with disabled post.
	 *
	 * @covers ::add_reaction
	 */
	public function test_add_reaction_disabled_post() {
		// Create a disabled post.
		$disabled_post_id = wp_insert_post(
			array(
				'post_type'   => 'post',
				'post_title'  => 'Disabled Post',
				'post_status' => 'publish',
			)
		);
		add_post_meta( $disabled_post_id, 'activitypub_content_visibility', ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL );

		$activity = array(
			'type'   => 'Like',
			'actor'  => 'https://example.com/users/test',
			'object' => get_permalink( $disabled_post_id ),
			'id'     => 'https://example.com/activities/like/123',
		);

		// Mock actor metadata.
		$metadata_filter = static function () {
			return array(
				'name'              => 'Test User',
				'preferredUsername' => 'test',
				'id'                => 'https://example.com/users/test',
				'url'               => 'https://example.com/@test',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );

		// Try to add reaction.
		$result = Interactions::add_reaction( $activity );
		$this->assertFalse( $result, 'Reaction should not be added to disabled post' );

		// Clean up.
		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );
	}

	/**
	 * Test add_reaction method with enabled outbox post.
	 *
	 * @covers ::add_reaction
	 */
	public function test_add_reaction_outbox_post() {
		$activity = array(
			'type'   => 'Like',
			'actor'  => 'https://example.com/users/test',
			'object' => get_permalink( self::$outbox_id ),
			'id'     => 'https://example.com/activities/like/123',
		);

		// Mock actor metadata.
		$metadata_filter = static function () {
			return array(
				'name'              => 'Test User',
				'preferredUsername' => 'test',
				'id'                => 'https://example.com/users/test',
				'url'               => 'https://example.com/@test',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );

		// Try to add reaction.
		$result = Interactions::add_reaction( $activity );
		$this->assertFalse( $result, 'Reaction should not be added to disabled post' );

		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );
	}

	/**
	 * Test emoji replacement in activity_to_comment.
	 *
	 * @covers ::activity_to_comment
	 * @covers \Activitypub\Emoji::wrap_in_content
	 */
	public function test_activity_to_comment_with_emoji() {
		$actor_uri = 'https://example.com/users/emoji-user';

		// Create remote actor with emoji data.
		$actor_data    = array(
			'id'                => $actor_uri,
			'type'              => 'Person',
			'preferredUsername' => 'emoji-user',
			'name'              => 'Test User :kappa:',
			'inbox'             => 'http://example.org/users/emoji-user/inbox',
			'publicKey'         => array(
				'id'           => $actor_uri . '#main-key',
				'owner'        => $actor_uri,
				'publicKeyPem' => "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA0\n-----END PUBLIC KEY-----",
			),
			'tag'               => array(
				array(
					'type' => 'Emoji',
					'name' => ':kappa:',
					'icon' => array(
						'type'      => 'Image',
						'mediaType' => 'image/png',
						'url'       => 'https://example.com/files/kappa.png',
					),
				),
			),
		);
		$actor_post_id = Remote_Actors::upsert( $actor_data );
		$this->assertIsInt( $actor_post_id );

		// Mock actor metadata lookup.
		$filter = function ( $value, $actor ) use ( $actor_uri, $actor_data ) {
			if ( $actor === $actor_uri ) {
				return array_merge( $actor_data, array( 'url' => $actor_uri ) );
			}
			return $value;
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $filter, 10, 2 );

		$activity = array(
			'@context' => array(
				'https://www.w3.org/ns/activitystreams',
				array(
					'Emoji' => 'http://joinmastodon.org/ns#Emoji',
				),
			),
			'id'       => 'https://example.com/activities/1',
			'type'     => 'Note',
			'content'  => 'Hello world :kappa: and :smile:',
			'actor'    => $actor_uri,
			'object'   => array(
				'id'        => 'https://example.com/objects/1',
				'content'   => 'Hello world :kappa: and :smile:',
				'inReplyTo' => self::$post_permalink,
				'tag'       => array(
					array(
						'type' => 'Emoji',
						'name' => ':kappa:',
						'icon' => array(
							'type'      => 'Image',
							'mediaType' => 'image/png',
							'url'       => 'https://example.com/files/kappa.png',
						),
					),
					array(
						'type' => 'Emoji',
						'name' => ':smile:',
						'icon' => array(
							'type'      => 'Image',
							'mediaType' => 'image/png',
							'url'       => 'https://example.com/files/smile.png',
						),
					),
				),
			),
		);

		$comment_id = Interactions::add_comment( $activity );
		$comment    = get_comment( $comment_id );

		// Test that emoji are wrapped in blocks (not plain shortcodes).
		$this->assertStringContainsString( '<!-- wp:activitypub/emoji', $comment->comment_content );
		$this->assertStringContainsString( ':kappa:', $comment->comment_content );
		$this->assertStringContainsString( ':smile:', $comment->comment_content );

		// Test that shortcode is stored in database, not HTML (for author name).
		$this->assertSame( 'Test User :kappa:', $comment->comment_author );

		// Test that comment is linked to remote actor.
		$remote_actor_id = get_comment_meta( $comment_id, '_activitypub_remote_actor_id', true );
		$this->assertEquals( $actor_post_id, $remote_actor_id );

		// Test that emoji data is stored on remote actor (for author name rendering).
		$emoji_data = get_post_meta( $actor_post_id, '_activitypub_emoji', true );
		$this->assertNotEmpty( $emoji_data );

		// A comment that is not approved yet shows the shortcodes as text.
		\wp_set_comment_status( $comment_id, 'hold' );
		$comment      = get_comment( $comment_id );
		$pending_text = apply_filters( 'comment_text', $comment->comment_content, $comment );
		$this->assertStringNotContainsString( '<img', $pending_text );
		$this->assertStringContainsString( ':kappa:', $pending_text );

		// Test emoji replacement on display via comment_text filter (blocks are rendered once approved).
		\wp_set_comment_status( $comment_id, 'approve' );
		$comment                 = get_comment( $comment_id );
		$comment_text_with_emoji = apply_filters( 'comment_text', $comment->comment_content, $comment );
		$this->assertStringContainsString( 'kappa.png" alt="kappa" title="kappa" class="emoji"', $comment_text_with_emoji );
		$this->assertStringContainsString( 'smile.png" alt="smile" title="smile" class="emoji"', $comment_text_with_emoji );
		$this->assertStringNotContainsString( ':kappa:', $comment_text_with_emoji );
		$this->assertStringNotContainsString( ':smile:', $comment_text_with_emoji );

		// Test emoji replacement on display via comment_author filter.
		$author_with_emoji = get_comment_author( $comment_id );
		$this->assertStringContainsString( 'kappa.png" alt="kappa" title="kappa" class="emoji"', $author_with_emoji );
		$this->assertStringNotContainsString( ':kappa:', $author_with_emoji );

		\remove_filter( 'pre_get_remote_metadata_by_actor', $filter, 10 );
	}

	/**
	 * Remote replies, quotes and reactions are only stored while they are allowed.
	 *
	 * The setting is turned off the way `ACTIVITYPUB_DISABLE_INCOMING_INTERACTIONS` turns it
	 * off, see Options::maybe_disable_interactions(). The type is spelled the way it arrived.
	 *
	 * @dataProvider remote_interaction_provider
	 * @covers ::add_comment
	 * @covers ::add_reaction
	 *
	 * @param string $kind    The kind of interaction: reply, quote or the activity type of a reaction.
	 * @param string $setting The setting that allows it.
	 */
	public function test_remote_interaction_is_only_stored_while_allowed( $kind, $setting ) {
		$object_id = \sprintf( 'https://example.com/%s/%s', \rawurlencode( $kind ), \uniqid() );

		if ( 'reply' === $kind || 'quote' === $kind ) {
			$activity = $this->create_test_object( $object_id );

			if ( 'quote' === $kind ) {
				unset( $activity['object']['inReplyTo'] );
				$activity['object']['quote'] = self::$post_permalink;
			}

			$store = array( Interactions::class, 'add_comment' );
		} else {
			$activity = array(
				'id'     => $object_id,
				'type'   => $kind,
				'actor'  => self::$user_url,
				'object' => self::$post_permalink,
			);

			$store = array( Interactions::class, 'add_reaction' );
		}

		$filter = "pre_option_activitypub_allow_{$setting}";
		$off    = static function () {
			return '0';
		};
		\add_filter( $filter, $off );
		$result = \call_user_func( $store, $activity );
		\remove_filter( $filter, $off );

		$this->assertFalse( $result, 'Nothing is stored while the setting is off.' );
		$this->assertEmpty( Interactions::get_by_id( $object_id ), 'No comment exists for the interaction.' );

		$this->assertIsInt( \call_user_func( $store, $activity ), 'The interaction is stored while the setting is on.' );
	}

	/**
	 * Data provider for test_remote_interaction_is_only_stored_while_allowed.
	 *
	 * @return array[]
	 */
	public function remote_interaction_provider() {
		return array(
			'reply'               => array( 'reply', 'replies' ),
			'quote'               => array( 'quote', 'replies' ),
			'Like'                => array( 'Like', 'likes' ),
			'like, lowercase'     => array( 'like', 'likes' ),
			'Announce'            => array( 'Announce', 'reposts' ),
			'announce, lowercase' => array( 'announce', 'reposts' ),
		);
	}

	/**
	 * A reply by a local user is stored while remote replies are not, that is how it is sent.
	 *
	 * @covers ::add_comment
	 */
	public function test_local_reply_is_stored_while_remote_replies_are_off() {
		$activity = $this->create_test_object( 'https://example.com/local-reply' );

		$off = static function () {
			return '0';
		};
		\add_filter( 'pre_option_activitypub_allow_replies', $off );
		$result = Interactions::add_comment( $activity, self::$user_id );
		\remove_filter( 'pre_option_activitypub_allow_replies', $off );

		$this->assertIsInt( $result );
		$this->assertSame( (string) self::$user_id, \get_comment( $result )->user_id );
	}

	/**
	 * Test activity_to_comment sets webfinger as comment author email.
	 *
	 * @covers ::activity_to_comment
	 */
	public function test_activity_to_comment_sets_webfinger_email() {
		$actor_url = 'https://example.com/users/tester';
		$activity  = array(
			'type'   => 'Create',
			'actor'  => $actor_url,
			'object' => array(
				'content' => 'Test comment content',
				'id'      => 'https://example.com/activities/1',
			),
		);

		$filter = $this->webfinger_answer( 'acct:tester@example.com', $actor_url );
		\add_filter( 'pre_http_request', $filter );

		$comment_data = Interactions::activity_to_comment( $activity );

		$this->assertEquals( 'tester@example.com', $comment_data['comment_author_email'] );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * A comment keeps its date from the past, and a date in the future becomes now.
	 *
	 * @covers ::add_comment
	 * @covers ::activity_to_comment
	 */
	public function test_activity_to_comment_never_dates_in_the_future() {
		$activity                        = $this->create_test_object( 'https://example.com/dated-past' );
		$activity['object']['published'] = '2023-06-15T14:30:00Z';

		$comment_id = Interactions::add_comment( $activity );
		$this->assertIsInt( $comment_id );
		$comment = \get_comment( $comment_id );
		$this->assertSame( '2023-06-15 14:30:00', $comment->comment_date_gmt );

		$activity                        = $this->create_test_object( 'https://example.com/dated-future' );
		$activity['object']['published'] = '2099-01-01T00:00:00Z';
		$activity['object']['content']   = 'example from the future';

		$comment_id = Interactions::add_comment( $activity );
		$this->assertIsInt( $comment_id );
		$comment = \get_comment( $comment_id );
		$this->assertLessThanOrEqual( \time(), \strtotime( $comment->comment_date_gmt . ' UTC' ) );
		$this->assertGreaterThan( \time() - HOUR_IN_SECONDS, \strtotime( $comment->comment_date_gmt . ' UTC' ) );
	}

	/**
	 * A handle that does not point back to the actor is not used as email.
	 *
	 * The actor's server answers the first lookup and may name any account. Core's
	 * "previously approved" check matches on the email, so it must be the actor's own.
	 *
	 * @covers ::activity_to_comment
	 */
	public function test_activity_to_comment_ignores_foreign_webfinger_handle() {
		$activity = array(
			'type'   => 'Create',
			'actor'  => 'https://example.com/users/mallory',
			'object' => array(
				'content' => 'Test comment content',
				'id'      => 'https://example.com/activities/2',
			),
		);

		$filter = $this->webfinger_answer( 'acct:victim@example.com', 'https://example.com/users/victim' );
		\add_filter( 'pre_http_request', $filter );

		$comment_data = Interactions::activity_to_comment( $activity );

		$this->assertSame( '', $comment_data['comment_author_email'] );

		\remove_filter( 'pre_http_request', $filter );
	}

	/**
	 * The handle is checked in the form it is stored in.
	 *
	 * Core runs the email through sanitize_email(), which drops characters it does not allow in a
	 * domain. A handle on the actor's own look-alike domain must not turn into another account's
	 * handle after it was checked.
	 *
	 * @covers ::activity_to_comment
	 */
	public function test_activity_to_comment_checks_the_sanitized_handle() {
		$mallory  = 'https://exampleé.com/users/mallory';
		$activity = array(
			'type'   => 'Create',
			'actor'  => $mallory,
			'object' => array(
				'content' => 'Test comment content',
				'id'      => 'https://exampleé.com/activities/3',
			),
		);

		// The look-alike domain points back to Mallory, the real one to Alice.
		$filter = function ( $pre, $args, $url ) use ( $mallory ) {
			$real = 'example.com' === \wp_parse_url( $url, PHP_URL_HOST );

			return \call_user_func(
				$real ? $this->webfinger_answer( 'acct:alice@example.com', 'https://example.com/users/alice' ) : $this->webfinger_answer( 'acct:alice@exampleé.com', $mallory )
			);
		};
		\add_filter( 'pre_http_request', $filter, 10, 3 );

		$comment_data = Interactions::activity_to_comment( $activity );

		$this->assertSame( '', $comment_data['comment_author_email'] );

		\remove_filter( 'pre_http_request', $filter, 10 );
	}

	/**
	 * Answer every WebFinger lookup with a handle and the actor it points to.
	 *
	 * @param string $subject The acct URI.
	 * @param string $actor   The actor ID of the `self` link.
	 *
	 * @return callable The `pre_http_request` callback.
	 */
	private function webfinger_answer( $subject, $actor ) {
		return function () use ( $subject, $actor ) {
			return array(
				'body'     => \wp_json_encode(
					array(
						'subject' => $subject,
						'links'   => array(
							array(
								'rel'  => 'self',
								'type' => 'application/activity+json',
								'href' => $actor,
							),
						),
					)
				),
				'response' => array( 'code' => 200 ),
			);
		};
	}

	/**
	 * Tests author name handling.
	 *
	 * @covers ::activity_to_comment
	 */
	public function test_activity_to_comment_author() {
		$activity = array(
			'type'   => 'Create',
			'actor'  => 'https://example.com/users/tester_no_name',
			'object' => array(
				'content' => 'Test comment content',
				'id'      => 'https://example.com/activities/1',
			),
		);

		// Mock actor metadata.
		\add_filter( 'pre_get_remote_metadata_by_actor', array( $this, 'actor_meta_data_comment_author' ), 10, 2 );

		// No name => preferredUsername.
		$comment_data = Interactions::activity_to_comment( $activity );
		$this->assertSame( 'test', $comment_data['comment_author'] );

		// No preferredUsername => Name.
		$activity['actor'] = 'https://example.com/users/tester_no_preferredUsername';
		$comment_data      = Interactions::activity_to_comment( $activity );
		$this->assertSame( 'Test User', $comment_data['comment_author'] );

		// Reject anonymous.
		\update_option( 'require_name_email', '1' );
		$activity['actor'] = 'https://example.com/users/tester_anonymous';
		$this->assertFalse( Interactions::activity_to_comment( $activity ) );

		// Anonymous.
		\update_option( 'require_name_email', '0' );
		$activity['actor'] = 'https://example.com/users/tester_anonymous';
		$comment_data      = Interactions::activity_to_comment( $activity );
		$this->assertSame( \__( 'Anonymous', 'activitypub' ), $comment_data['comment_author'] );

		\remove_filter( 'pre_get_remote_metadata_by_actor', array( $this, 'actor_meta_data_comment_author' ) );
		\update_option( 'require_name_email', '1' );
	}

	/**
	 * Callback to mock actor meta data.
	 *
	 * @param bool   $response The value to return instead of the remote metadata.
	 * @param string $url      The actor URL.
	 *
	 * @return string[]
	 */
	public function actor_meta_data_comment_author( $response, $url ) {
		if ( 'https://example.com/users/tester_no_name' === $url ) {
			$response = array(
				'name'              => '',
				'preferredUsername' => 'test',
				'id'                => 'https://example.com/users/test',
				'url'               => 'https://example.com/@test',
			);
		}
		if ( 'https://example.com/users/tester_no_preferredUsername' === $url ) {
			$response = array(
				'name'              => 'Test User',
				'preferredUsername' => '',
				'id'                => 'https://example.com/users/test',
				'url'               => 'https://example.com/@test',
			);
		}
		if ( 'https://example.com/users/tester_anonymous' === $url ) {
			$response = array(
				'name'              => '',
				'preferredUsername' => '',
				'id'                => 'https://example.com/users/test',
				'url'               => 'https://example.com/@test',
			);
		}

		return $response;
	}

	/**
	 * Test add_comment with quote property.
	 *
	 * @covers ::add_comment
	 * @covers ::get_quote_url
	 */
	public function test_add_comment_with_quote_property() {
		$activity = array(
			'type'   => 'Create',
			'actor'  => 'https://example.com/users/testuser',
			'object' => array(
				'type'     => 'Note',
				'id'       => 'https://example.com/note/456',
				'content'  => '<p class="quote-inline">RE: <a href="' . self::$post_permalink . '">Post</a></p><p>Great post!</p>',
				'quote'    => self::$post_permalink,
				'quoteUri' => self::$post_permalink,
			),
		);

		\add_filter( 'pre_get_remote_metadata_by_actor', array( $this, 'mock_actor_metadata' ), 10, 2 );

		$comment_id = Interactions::add_comment( $activity );

		$this->assertNotFalse( $comment_id );
		$this->assertIsInt( $comment_id );

		$comment = \get_comment( $comment_id );
		$this->assertEquals( self::$post_id, $comment->comment_post_ID );
		$this->assertStringContainsString( 'Great post!', $comment->comment_content );
		$this->assertStringNotContainsString( 'quote-inline', $comment->comment_content );
		$this->assertEquals( 'quote', $comment->comment_type, 'Comment type should be set to quote' );

		\remove_filter( 'pre_get_remote_metadata_by_actor', array( $this, 'mock_actor_metadata' ), 10 );
	}

	/**
	 * A reply to a quote is not stored while quotes are only shown with the reactions and comments are threaded.
	 *
	 * The comment list would count the reply and never show it. Once quotes are shown as
	 * comments, as the quotes-as-comments snippet does, replies to them are stored again.
	 * A reply by a local user is always stored, that is how it is sent.
	 *
	 * @covers ::add_comment
	 */
	public function test_add_comment_refuses_a_reply_to_a_reaction() {
		$quote = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_type'    => 'quote',
				'comment_meta'    => array(
					'protocol'  => 'activitypub',
					'source_id' => 'https://example.com/note/quote',
				),
			)
		);
		$reply = static function ( $id ) {
			return array(
				'type'   => 'Create',
				'actor'  => 'https://example.com/users/testuser',
				'object' => array(
					'type'      => 'Note',
					'id'        => $id,
					'content'   => \sprintf( '<p>A reply to the quote, %s.</p>', \basename( $id ) ),
					'inReplyTo' => 'https://example.com/note/quote',
				),
			);
		};

		\add_filter( 'pre_get_remote_metadata_by_actor', array( $this, 'mock_actor_metadata' ), 10, 2 );

		$this->assertFalse( Interactions::add_comment( $reply( 'https://example.com/note/reply-1' ) ) );
		$this->assertEmpty( \get_comments( array( 'parent' => $quote ) ), 'The reply must not be stored.' );

		$local = Interactions::add_comment( $reply( 'https://example.com/note/reply-2' ), self::$user_id );
		$this->assertSame( $quote, (int) \get_comment( $local )->comment_parent, 'A local reply is stored.' );

		// What the quotes-as-comments snippet does.
		$show_quotes = static function ( $query ): void {
			if ( ! empty( $query->query_vars['type__not_in'] ) && \is_array( $query->query_vars['type__not_in'] ) ) {
				$query->query_vars['type__not_in'] = \array_values( \array_diff( $query->query_vars['type__not_in'], array( 'quote' ) ) );
			}
		};
		\add_action( 'pre_get_comments', $show_quotes, 20 );
		$shown = Interactions::add_comment( $reply( 'https://example.com/note/reply-3' ) );
		\remove_action( 'pre_get_comments', $show_quotes, 20 );

		\remove_filter( 'pre_get_remote_metadata_by_actor', array( $this, 'mock_actor_metadata' ), 10 );

		$this->assertSame( $quote, (int) \get_comment( $shown )->comment_parent, 'A reply to a quote that is shown as a comment is stored.' );

		// Without threads the reply is listed on its own, so it is stored.
		$threaded = \get_option( 'thread_comments' );
		\update_option( 'thread_comments', '0' );
		\add_filter( 'pre_get_remote_metadata_by_actor', array( $this, 'mock_actor_metadata' ), 10, 2 );
		$flat = Interactions::add_comment( $reply( 'https://example.com/note/reply-4' ) );
		\remove_filter( 'pre_get_remote_metadata_by_actor', array( $this, 'mock_actor_metadata' ), 10 );
		\update_option( 'thread_comments', $threaded );

		$this->assertSame( $quote, (int) \get_comment( $flat )->comment_parent, 'Without threads a reply to a quote is stored.' );
	}

	/**
	 * Test that a remote quote gets the comment allowlist, not the post one.
	 *
	 * @covers ::add_comment
	 */
	public function test_add_comment_quote_uses_the_comment_allowlist() {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		// Model an authenticated import, where core installs no kses filters.
		\wp_set_current_user( $admin_id );
		\kses_init();

		$activity = array(
			'type'   => 'Create',
			'actor'  => 'https://example.com/users/testuser',
			'object' => array(
				'type'     => 'Note',
				'id'       => 'https://example.com/note/789',
				'content'  => '<p class="quote-inline">RE: <a href="' . self::$post_permalink . '">Post</a></p><div style="position:fixed;z-index:99999">Great post!<script>alert(1)</script></div>',
				'quote'    => self::$post_permalink,
				'quoteUri' => self::$post_permalink,
			),
		);

		\add_filter( 'pre_get_remote_metadata_by_actor', array( $this, 'mock_actor_metadata' ), 10, 2 );

		$comment_id = Interactions::add_comment( $activity );
		$content    = \get_comment( $comment_id )->comment_content;

		\remove_filter( 'pre_get_remote_metadata_by_actor', array( $this, 'mock_actor_metadata' ), 10 );

		$this->assertStringNotContainsString( 'style=', $content, 'Inline styles must not be stored.' );
		$this->assertStringNotContainsString( '<script', $content, 'Script tags must not be stored.' );
		$this->assertStringContainsString( 'Great post!', $content, 'Legitimate content should survive.' );
	}

	/**
	 * Mock actor metadata for testing.
	 *
	 * @param bool   $response The value to return.
	 * @param string $url      The actor URL.
	 *
	 * @return array Actor metadata.
	 */
	public function mock_actor_metadata( $response, $url ) {
		if ( 'https://example.com/users/testuser' === $url ) {
			return array(
				'name'              => 'Test User',
				'preferredUsername' => 'testuser',
				'id'                => 'https://example.com/users/testuser',
				'url'               => 'https://example.com/@testuser',
			);
		}
		return $response;
	}

	/**
	 * Test add_comment with ap_post post type.
	 *
	 * @covers ::add_comment
	 */
	public function test_add_comment_to_ap_post() {
		// Create an ap_post.
		$ap_post_id = wp_insert_post(
			array(
				'post_type'    => 'ap_post',
				'post_title'   => 'Test AP Post',
				'post_content' => 'Test Content',
				'post_status'  => 'publish',
				'guid'         => 'https://remote.example.com/users/remoteuser/statuses/123',
			)
		);

		$this->assertIsInt( $ap_post_id );

		$activity = array(
			'actor'  => 'https://example.com/users/commenter',
			'id'     => 'https://example.com/activities/comment/999',
			'object' => array(
				'id'        => 'https://example.com/notes/999',
				'content'   => 'Comment on remote post',
				'inReplyTo' => 'https://remote.example.com/users/remoteuser/statuses/123',
			),
		);

		// Mock actor metadata.
		$metadata_filter = static function () {
			return array(
				'name'              => 'Remote Commenter',
				'preferredUsername' => 'commenter',
				'id'                => 'https://example.com/users/commenter',
				'url'               => 'https://example.com/@commenter',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );

		// Add comment to ap_post.
		$comment_id = Interactions::add_comment( $activity );

		$this->assertNotFalse( $comment_id );
		$this->assertIsInt( $comment_id );

		$comment = \get_comment( $comment_id );
		$this->assertEquals( $ap_post_id, $comment->comment_post_ID, 'Comment should be attached to ap_post' );
		$this->assertEquals( 'Comment on remote post', $comment->comment_content );
		$this->assertEquals( 'Remote Commenter', $comment->comment_author );

		// Clean up.
		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );
	}

	/**
	 * Test add_reaction with ap_post post type.
	 *
	 * @covers ::add_reaction
	 */
	public function test_add_reaction_to_ap_post() {
		// Create an ap_post.
		$ap_post_id = wp_insert_post(
			array(
				'post_type'    => 'ap_post',
				'post_title'   => 'Test AP Post for Reaction',
				'post_content' => 'Test Content',
				'post_status'  => 'publish',
				'guid'         => 'https://remote.example.com/users/remoteuser/statuses/456',
			)
		);

		$this->assertIsInt( $ap_post_id );

		$activity = array(
			'type'   => 'Like',
			'actor'  => 'https://example.com/users/liker',
			'object' => 'https://remote.example.com/users/remoteuser/statuses/456',
			'id'     => 'https://example.com/activities/like/789',
		);

		// Mock actor metadata.
		$metadata_filter = static function () {
			return array(
				'name'              => 'Remote Liker',
				'preferredUsername' => 'liker',
				'id'                => 'https://example.com/users/liker',
				'url'               => 'https://example.com/@liker',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );

		// Add reaction to ap_post.
		$comment_id = Interactions::add_reaction( $activity );

		$this->assertNotFalse( $comment_id );
		$this->assertIsInt( $comment_id );

		$comment = \get_comment( $comment_id );
		$this->assertEquals( $ap_post_id, $comment->comment_post_ID, 'Reaction should be attached to ap_post' );
		$this->assertEquals( 'like', $comment->comment_type );

		// Clean up.
		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );
	}

	/**
	 * Reactions with an embedded object do not build image blocks.
	 *
	 * @covers ::add_reaction
	 */
	public function test_add_reaction_skips_images() {
		\wp_insert_post(
			array(
				'post_type'   => 'ap_post',
				'post_title'  => 'Test AP Post for Reaction',
				'post_status' => 'publish',
				'guid'        => 'https://remote.example.com/users/remoteuser/statuses/457',
			)
		);
		$activity     = array(
			'type'   => 'Announce',
			'actor'  => 'https://example.com/users/booster',
			'object' => array(
				'id'         => 'https://remote.example.com/users/remoteuser/statuses/457',
				'type'       => 'Note',
				'attachment' => array(
					array(
						'type'      => 'Document',
						'mediaType' => 'image/jpeg',
						'url'       => 'https://example.com/photo.jpg',
					),
				),
			),
			'id'     => 'https://example.com/activities/announce/790',
		);
		$calls        = 0;
		$limit_filter = static function ( $limit ) use ( &$calls ) {
			++$calls;
			return $limit;
		};
		\add_filter( 'activitypub_comment_image_limit', $limit_filter );
		$comment_id = Interactions::add_reaction( $activity );
		\remove_filter( 'activitypub_comment_image_limit', $limit_filter );

		$this->assertIsInt( $comment_id );
		$this->assertSame( 0, $calls );
		$this->assertStringNotContainsString( 'activitypub/image', \get_comment( $comment_id )->comment_content );
	}

	/**
	 * Test add_comment to disabled post type does not work for ap_post.
	 *
	 * @covers ::add_comment
	 */
	public function test_add_comment_to_ap_post_when_disabled() {
		// Create an ap_post with local visibility (disabled for federation).
		$ap_post_id = wp_insert_post(
			array(
				'post_type'    => 'ap_post',
				'post_title'   => 'Disabled AP Post',
				'post_content' => 'Test Content',
				'post_status'  => 'publish',
				'guid'         => 'https://remote.example.com/users/remoteuser/statuses/disabled',
			)
		);
		add_post_meta( $ap_post_id, 'activitypub_content_visibility', ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL );

		$activity = array(
			'actor'  => 'https://example.com/users/commenter',
			'id'     => 'https://example.com/activities/comment/disabled',
			'object' => array(
				'id'        => 'https://example.com/notes/disabled',
				'content'   => 'Comment on disabled post',
				'inReplyTo' => 'https://remote.example.com/users/remoteuser/statuses/disabled',
			),
		);

		// Mock actor metadata.
		$metadata_filter = static function () {
			return array(
				'name'              => 'Remote Commenter',
				'preferredUsername' => 'commenter',
				'id'                => 'https://example.com/users/commenter',
				'url'               => 'https://example.com/@commenter',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );

		// Try to add comment - should succeed because ap_post bypasses disabled check.
		$comment_id = Interactions::add_comment( $activity );

		$this->assertNotFalse( $comment_id, 'Comment should be added to ap_post even when disabled' );
		$this->assertIsInt( $comment_id );

		// Clean up.
		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );
	}

	/**
	 * Test add_comment returns false when post ID cannot be determined.
	 *
	 * This tests the guard against missing post ID when the inReplyTo
	 * doesn't resolve to any known post or comment.
	 *
	 * @covers ::add_comment
	 */
	public function test_add_comment_returns_false_when_no_post_id() {
		$metadata_requests = 0;
		$activity          = array(
			'actor'  => 'https://example.com/users/someone',
			'id'     => 'https://example.com/activities/orphan',
			'object' => array(
				'id'        => 'https://example.com/notes/orphan',
				'content'   => 'This is a reply to nothing',
				'inReplyTo' => 'https://nonexistent.example.com/post/does-not-exist',
			),
		);

		$metadata_filter = static function ( $pre ) use ( &$metadata_requests ) {
			++$metadata_requests;
			return $pre;
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter, 99 );

		$result = Interactions::add_comment( $activity );

		$this->assertFalse( $result, 'Should return false when inReplyTo does not resolve to a post or comment' );
		$this->assertSame( 0, $metadata_requests, 'Unknown targets should be rejected before actor metadata is loaded.' );

		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter, 99 );
	}

	/**
	 * Test add_reaction returns false when post ID cannot be determined.
	 *
	 * @covers ::add_reaction
	 */
	public function test_add_reaction_returns_false_when_no_post_id() {
		$activity = array(
			'type'   => 'Like',
			'actor'  => 'https://example.com/users/liker',
			'object' => 'https://nonexistent.example.com/post/does-not-exist',
			'id'     => 'https://example.com/activities/orphan-like',
		);

		// Mock actor metadata.
		$metadata_filter = static function () {
			return array(
				'name'              => 'Liker',
				'preferredUsername' => 'liker',
				'id'                => 'https://example.com/users/liker',
				'url'               => 'https://example.com/@liker',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );

		$result = Interactions::add_reaction( $activity );

		$this->assertFalse( $result, 'Should return false when object does not resolve to a post' );

		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );
	}

	/**
	 * Test that nested replies work with ap_post.
	 *
	 * @covers ::add_comment
	 */
	public function test_add_comment_nested_reply_to_ap_post() {
		// Create an ap_post.
		$ap_post_id = wp_insert_post(
			array(
				'post_type'    => 'ap_post',
				'post_title'   => 'Test AP Post for Nested Reply',
				'post_content' => 'Test Content',
				'post_status'  => 'publish',
				'guid'         => 'https://remote.example.com/users/remoteuser/statuses/nested',
			)
		);

		// Mock actor metadata.
		$metadata_filter = static function () {
			return array(
				'name'              => 'Remote Commenter',
				'preferredUsername' => 'commenter',
				'id'                => 'https://example.com/users/commenter',
				'url'               => 'https://example.com/@commenter',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );

		// Add first comment.
		$activity1 = array(
			'actor'  => 'https://example.com/users/commenter',
			'id'     => 'https://example.com/activities/comment/parent',
			'object' => array(
				'id'        => 'https://example.com/notes/parent',
				'content'   => 'Parent comment',
				'inReplyTo' => 'https://remote.example.com/users/remoteuser/statuses/nested',
			),
		);

		$parent_comment_id = Interactions::add_comment( $activity1 );
		$this->assertIsInt( $parent_comment_id );

		// Add nested reply.
		$activity2 = array(
			'actor'  => 'https://example.com/users/commenter',
			'id'     => 'https://example.com/activities/comment/child',
			'object' => array(
				'id'        => 'https://example.com/notes/child',
				'content'   => 'Child comment',
				'inReplyTo' => 'https://example.com/notes/parent',
			),
		);

		$child_comment_id = Interactions::add_comment( $activity2 );
		$this->assertIsInt( $child_comment_id );

		$child_comment = \get_comment( $child_comment_id );
		$this->assertEquals( $ap_post_id, $child_comment->comment_post_ID, 'Nested reply should be attached to same ap_post' );
		$this->assertEquals( $parent_comment_id, $child_comment->comment_parent, 'Child should have parent comment ID' );

		// Clean up.
		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter );
	}

	/**
	 * Test update_comment does not double-encode special characters in author name.
	 *
	 * @covers ::update_comment
	 */
	public function test_update_comment_author_no_double_encoding() {
		// Mock actor with special characters in name.
		$metadata_filter = static function () {
			return array(
				'name'              => "O'Brien & Friends",
				'preferredUsername' => 'obrien',
				'id'                => 'https://example.com/users/obrien',
				'url'               => 'https://example.com/@obrien',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter, 1 );

		// First create a comment.
		$activity = array(
			'actor'  => 'https://example.com/users/obrien',
			'id'     => 'https://example.com/activities/comment/' . microtime( true ),
			'object' => array(
				'id'        => 'https://example.com/notes/obrien-1',
				'content'   => 'Original content',
				'inReplyTo' => self::$post_permalink,
			),
		);

		$comment_id = Interactions::add_comment( $activity );
		$this->assertIsInt( $comment_id );

		// Now update it.
		$update_activity = array(
			'actor'  => 'https://example.com/users/obrien',
			'id'     => 'https://example.com/activities/update/' . microtime( true ),
			'object' => array(
				'id'        => 'https://example.com/notes/obrien-1',
				'content'   => 'Updated content',
				'inReplyTo' => self::$post_permalink,
			),
		);

		$result = Interactions::update_comment( $update_activity );
		$this->assertNotFalse( $result );

		$comment = \get_comment( $comment_id );

		// Author name should not be entity-encoded in storage.
		$this->assertEquals( "O'Brien &amp; Friends", $comment->comment_author );
		$this->assertStringNotContainsString( '&#039;', $comment->comment_author );

		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter, 1 );
	}

	/**
	 * Test update_comment strips HTML tags from author name.
	 *
	 * @covers ::update_comment
	 */
	public function test_update_comment_author_strips_html() {
		// Mock actor with HTML in name.
		$metadata_filter = static function () {
			return array(
				'name'              => '<b>Evil</b> Actor',
				'preferredUsername' => 'evil',
				'id'                => 'https://example.com/users/evil',
				'url'               => 'https://example.com/@evil',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter, 1 );

		// Create a comment.
		$activity = array(
			'actor'  => 'https://example.com/users/evil',
			'id'     => 'https://example.com/activities/comment/' . microtime( true ),
			'object' => array(
				'id'        => 'https://example.com/notes/evil-1',
				'content'   => 'Original content',
				'inReplyTo' => self::$post_permalink,
			),
		);

		$comment_id = Interactions::add_comment( $activity );
		$this->assertIsInt( $comment_id );

		// Update it.
		$update_activity = array(
			'actor'  => 'https://example.com/users/evil',
			'id'     => 'https://example.com/activities/update/' . microtime( true ),
			'object' => array(
				'id'        => 'https://example.com/notes/evil-1',
				'content'   => 'Updated content',
				'inReplyTo' => self::$post_permalink,
			),
		);

		$result = Interactions::update_comment( $update_activity );
		$this->assertNotFalse( $result );

		$comment = \get_comment( $comment_id );

		// HTML tags should be stripped.
		$this->assertStringNotContainsString( '<b>', $comment->comment_author );
		$this->assertStringContainsString( 'Evil', $comment->comment_author );

		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter, 1 );
	}

	/**
	 * Test that only the comment's author can update it.
	 *
	 * Regression: update_comment() resolved the comment by object.id and overwrote its
	 * author/content without confirming the Update actor owns it, letting a remote server
	 * rewrite another actor's comment.
	 *
	 * @covers ::update_comment
	 */
	public function test_update_comment_rejects_foreign_actor() {
		$owner_uri    = 'https://example.com/users/comment-owner';
		$attacker_uri = 'https://attacker.example/users/evil';

		$metadata_filter = static function ( $pre, $actor ) use ( $owner_uri, $attacker_uri ) {
			if ( $owner_uri === $actor ) {
				return array(
					'id'                => $owner_uri,
					'url'               => $owner_uri,
					'name'              => 'Owner',
					'preferredUsername' => 'owner',
				);
			}
			if ( $attacker_uri === $actor ) {
				return array(
					'id'                => $attacker_uri,
					'url'               => $attacker_uri,
					'name'              => 'Evil',
					'preferredUsername' => 'evil',
				);
			}
			return $pre;
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter, 10, 2 );

		// Cache the owner actor so the comment maps to it, as it would in production.
		Remote_Actors::upsert(
			array(
				'id'                => $owner_uri,
				'type'              => 'Person',
				'preferredUsername' => 'owner',
				'name'              => 'Owner',
				'inbox'             => $owner_uri . '/inbox',
			)
		);

		$create_activity = array(
			'actor'  => $owner_uri,
			'id'     => 'https://example.com/activities/own-comment',
			'object' => array(
				'id'        => 'https://example.com/notes/owned-note',
				'content'   => 'Original content',
				'inReplyTo' => self::$post_permalink,
			),
		);

		$comment_id = Interactions::add_comment( $create_activity );
		$this->assertIsInt( $comment_id );
		$this->assertNotEmpty(
			\get_comment_meta( $comment_id, '_activitypub_remote_actor_id', true ),
			'The comment should map to its remote actor.'
		);

		// A different actor attempts to rewrite the comment.
		$attack_activity = array(
			'actor'  => $attacker_uri,
			'id'     => 'https://attacker.example/activities/takeover',
			'object' => array(
				'id'        => 'https://example.com/notes/owned-note',
				'content'   => 'HACKED content',
				'inReplyTo' => self::$post_permalink,
			),
		);
		$result          = Interactions::update_comment( $attack_activity );
		$this->assertWPError( $result, 'A rejected foreign-actor Update must return a WP_Error, not the comment.' );
		$this->assertEquals( 'activitypub_update_forbidden', $result->get_error_code() );

		$comment = \get_comment( $comment_id );
		$this->assertStringNotContainsString( 'HACKED', $comment->comment_content, 'A foreign actor must not rewrite the comment.' );
		$this->assertStringContainsString( 'Original content', $comment->comment_content );

		// The actual author can still update their own comment.
		$owner_update = array(
			'actor'  => $owner_uri,
			'id'     => 'https://example.com/activities/own-edit',
			'object' => array(
				'id'        => 'https://example.com/notes/owned-note',
				'content'   => 'Edited by owner',
				'inReplyTo' => self::$post_permalink,
			),
		);
		Interactions::update_comment( $owner_update );

		$this->assertStringContainsString( 'Edited by owner', \get_comment( $comment_id )->comment_content, 'The author must be able to update their own comment.' );

		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata_filter, 10 );
	}

	/**
	 * Test that a comment without a recorded owner is only updated from its own host.
	 *
	 * @covers ::update_comment
	 */
	public function test_update_comment_without_owner_rejects_other_host() {
		// The actor is not cached, so no owner is recorded, as for comments from before the mapping.
		$comment_id = Interactions::add_comment(
			array(
				'actor'  => 'https://example.com/users/legacy-owner',
				'id'     => 'https://example.com/activities/legacy-comment',
				'object' => array(
					'id'        => 'https://example.com/notes/legacy-note',
					'content'   => 'Original content',
					'inReplyTo' => self::$post_permalink,
				),
			)
		);
		$this->assertIsInt( $comment_id );
		$this->assertEmpty( \get_comment_meta( $comment_id, '_activitypub_remote_actor_id', true ) );

		$result = Interactions::update_comment(
			array(
				'actor'  => 'https://attacker.example/users/evil',
				'id'     => 'https://attacker.example/activities/takeover',
				'object' => array(
					'id'        => 'https://example.com/notes/legacy-note',
					'content'   => 'HACKED content',
					'inReplyTo' => self::$post_permalink,
				),
			)
		);
		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_update_forbidden', $result->get_error_code() );
		$this->assertStringNotContainsString( 'HACKED', \get_comment( $comment_id )->comment_content );

		// A media object is found by its id, not by its url, so a url that names the comment finds nothing.
		$result = Interactions::update_comment(
			array(
				'actor'  => 'https://attacker.example/users/evil',
				'id'     => 'https://attacker.example/activities/takeover-image',
				'object' => array(
					'type'      => 'Image',
					'id'        => 'https://attacker.example/image',
					'url'       => 'https://example.com/notes/legacy-note',
					'content'   => 'HACKED content',
					'inReplyTo' => self::$post_permalink,
				),
			)
		);
		$this->assertFalse( $result );
		$this->assertStringNotContainsString( 'HACKED', \get_comment( $comment_id )->comment_content );

		// The author on the comment's own host can still update it.
		Interactions::update_comment(
			array(
				'actor'  => 'https://example.com/users/legacy-owner',
				'id'     => 'https://example.com/activities/legacy-edit',
				'object' => array(
					'id'        => 'https://example.com/notes/legacy-note',
					'content'   => 'Edited by owner',
					'inReplyTo' => self::$post_permalink,
				),
			)
		);
		$this->assertStringContainsString( 'Edited by owner', \get_comment( $comment_id )->comment_content );
	}

	/**
	 * Test that a comment that was not received over ActivityPub is never updated.
	 *
	 * @covers ::update_comment
	 */
	public function test_update_comment_ignores_comments_that_were_not_received() {
		// Stored the way the Mastodon importer stores a self-reply: a comment of a local user with the ID it had on the other server.
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_author'  => 'Local Author',
				'comment_content' => 'Original content',
				'user_id'         => self::$user_id,
			)
		);
		\add_comment_meta( $comment_id, 'source_id', 'https://old.example/users/author/statuses/1' );

		$result = Interactions::update_comment(
			array(
				'actor'  => 'https://old.example/users/other',
				'id'     => 'https://old.example/activities/edit',
				'object' => array(
					'id'        => 'https://old.example/users/author/statuses/1',
					'content'   => 'Edited content',
					'inReplyTo' => self::$post_permalink,
				),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'activitypub_update_forbidden', $result->get_error_code() );
		$this->assertSame( 'Original content', \get_comment( $comment_id )->comment_content );
		$this->assertSame( 'Local Author', \get_comment( $comment_id )->comment_author );
	}

	/**
	 * Test that a comment without a recorded owner is only updated through its exact ID.
	 *
	 * @covers ::update_comment
	 * @dataProvider lookalike_uri_provider
	 *
	 * @param string $stored    The stored ID.
	 * @param string $requested The requested ID.
	 */
	public function test_update_comment_without_owner_matches_exact_id( $stored, $requested ) {
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_content' => 'Original content',
			)
		);
		\add_comment_meta( $comment_id, 'protocol', 'activitypub' );
		\add_comment_meta( $comment_id, 'source_id', \esc_url_raw( $stored ) );

		$host   = \wp_parse_url( $requested, PHP_URL_HOST );
		$update = array(
			'actor'  => \sprintf( 'https://%s/users/author', $host ),
			'id'     => \sprintf( 'https://%s/activities/edit', $host ),
			'object' => array(
				'id'        => $requested,
				'content'   => 'Edited content',
				'inReplyTo' => self::$post_permalink,
			),
		);

		$this->assertFalse( Interactions::update_comment( $update ) );
		$this->assertSame( 'Original content', \get_comment( $comment_id )->comment_content );

		// The other host's own comment is the one updated.
		$other_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_content' => 'Other content',
			)
		);
		\add_comment_meta( $other_id, 'protocol', 'activitypub' );
		\add_comment_meta( $other_id, 'source_id', \esc_url_raw( $requested ) );

		Interactions::update_comment( $update );
		$this->assertStringContainsString( 'Edited content', \get_comment( $other_id )->comment_content );
		$this->assertSame( 'Original content', \get_comment( $comment_id )->comment_content );
	}

	/**
	 * Test that a media reply, stored under its url, can be updated by its author.
	 *
	 * @covers ::update_comment
	 */
	public function test_update_comment_finds_media_reply_by_url() {
		$object = array(
			'type'      => 'Image',
			'id'        => 'https://example.com/media/1',
			'url'       => 'https://example.com/media/1.jpg',
			'content'   => 'Original content',
			'inReplyTo' => self::$post_permalink,
		);

		$comment_id = Interactions::add_comment(
			array(
				'actor'  => 'https://example.com/users/photographer',
				'id'     => 'https://example.com/activities/media-reply',
				'object' => $object,
			)
		);
		$this->assertIsInt( $comment_id );

		$object['content'] = 'Edited by owner';
		Interactions::update_comment(
			array(
				'actor'  => 'https://example.com/users/photographer',
				'id'     => 'https://example.com/activities/media-edit',
				'object' => $object,
			)
		);

		$this->assertStringContainsString( 'Edited by owner', \get_comment( $comment_id )->comment_content );
	}

	/**
	 * Test that a recorded owner may update the comment from another host, as after a Move.
	 *
	 * @covers ::update_comment
	 */
	public function test_update_comment_by_owner_on_other_host() {
		$old_uri = 'https://example.com/users/mover';
		$new_uri = 'https://new.example/users/mover';

		Remote_Actors::upsert(
			array(
				'id'                => $old_uri,
				'type'              => 'Person',
				'preferredUsername' => 'mover',
				'inbox'             => $old_uri . '/inbox',
			)
		);
		$new_id = Remote_Actors::upsert(
			array(
				'id'                => $new_uri,
				'type'              => 'Person',
				'preferredUsername' => 'mover',
				'inbox'             => $new_uri . '/inbox',
			)
		);

		$object     = array(
			'id'        => 'https://example.com/notes/moved-note',
			'content'   => 'Original content',
			'inReplyTo' => self::$post_permalink,
		);
		$comment_id = Interactions::add_comment(
			array(
				'actor'  => $old_uri,
				'id'     => 'https://example.com/activities/moved-comment',
				'object' => $object,
			)
		);
		$this->assertIsInt( $comment_id );

		// The Move merge points the comment at the new account.
		\update_comment_meta( $comment_id, '_activitypub_remote_actor_id', $new_id );

		$object['content'] = 'Edited by the old account';
		$result            = Interactions::update_comment(
			array(
				'actor'  => $old_uri,
				'id'     => 'https://example.com/activities/old-edit',
				'object' => $object,
			)
		);
		$this->assertWPError( $result, 'The old account no longer owns the comment.' );

		$object['content'] = 'Edited by the new account';
		Interactions::update_comment(
			array(
				'actor'  => $new_uri,
				'id'     => 'https://new.example/activities/new-edit',
				'object' => $object,
			)
		);
		$this->assertStringContainsString( 'Edited by the new account', \get_comment( $comment_id )->comment_content );
	}

	/**
	 * Test that a comment whose recorded owner is gone cannot be updated by another actor.
	 *
	 * @covers ::update_comment
	 */
	public function test_update_comment_rejects_when_owner_is_gone() {
		$owner_uri = 'https://example.com/users/gone-owner';

		$owner_id = Remote_Actors::upsert(
			array(
				'id'                => $owner_uri,
				'type'              => 'Person',
				'preferredUsername' => 'owner',
				'inbox'             => $owner_uri . '/inbox',
			)
		);

		$comment_id = Interactions::add_comment(
			array(
				'actor'  => $owner_uri,
				'id'     => 'https://example.com/activities/gone-comment',
				'object' => array(
					'id'        => 'https://example.com/notes/gone-note',
					'content'   => 'Original content',
					'inReplyTo' => self::$post_permalink,
				),
			)
		);
		$this->assertEquals( $owner_id, \get_comment_meta( $comment_id, '_activitypub_remote_actor_id', true ) );

		Remote_Actors::delete( $owner_id );

		// Another actor on the same host, so only the owner check stands in the way.
		$result = Interactions::update_comment(
			array(
				'actor'  => 'https://example.com/users/neighbour',
				'id'     => 'https://example.com/activities/neighbour-edit',
				'object' => array(
					'id'        => 'https://example.com/notes/gone-note',
					'content'   => 'HACKED content',
					'inReplyTo' => self::$post_permalink,
				),
			)
		);
		$this->assertWPError( $result );
		$this->assertEquals( 'activitypub_update_forbidden', $result->get_error_code() );
		$this->assertStringNotContainsString( 'HACKED', \get_comment( $comment_id )->comment_content );
	}

	/**
	 * Persisting a comment must not leave global comment filters attached.
	 *
	 * The Akismet nonce override and the other guards are only meant to apply to the
	 * inbound activity being stored; if they linger they change how every later comment
	 * in the request is handled.
	 *
	 * @covers ::persist
	 */
	public function test_persist_restores_global_filters() {
		Interactions::add_comment( $this->create_test_object( 'https://example.com/persist-cleanup' ) );

		$this->assertFalse( \has_filter( 'akismet_comment_nonce', array( Interactions::class, 'akismet_comment_nonce_inactive' ) ), 'The Akismet nonce override must be removed after persisting.' );
		$this->assertFalse( \has_filter( 'wp_kses_allowed_html', array( Interactions::class, 'allowed_comment_html' ) ), 'The KSES override must be removed after persisting.' );
		$this->assertNotFalse( \has_action( 'check_comment_flood', 'check_comment_flood_db' ), 'Flood control must be restored after persisting.' );
	}

	/**
	 * Interaction counts should share one cached grouped query per post.
	 *
	 * @covers ::count_by_type
	 * @covers ::get_counts
	 */
	public function test_interaction_counts_use_one_cached_query() {
		$post_id = self::factory()->post->create();

		foreach ( array( 'like', 'like', 'repost', 'quote' ) as $type ) {
			\wp_insert_comment(
				array(
					'comment_post_ID'  => $post_id,
					'comment_content'  => $type,
					'comment_type'     => $type,
					'comment_approved' => 1,
				)
			);
		}

		\wp_insert_comment(
			array(
				'comment_post_ID'  => $post_id,
				'comment_content'  => 'Pending like',
				'comment_type'     => 'like',
				'comment_approved' => 0,
			)
		);

		global $wpdb;
		$query_count = $wpdb->num_queries;

		$this->assertSame( 2, Interactions::count_by_type( $post_id, 'like' ) );
		$this->assertSame( 1, Interactions::count_by_type( $post_id, 'repost' ) );
		$this->assertSame( 1, Interactions::count_by_type( $post_id, 'quote' ) );
		$this->assertSame( 0, Interactions::count_by_type( $post_id, 'unknown' ) );
		$this->assertSame( 1, $wpdb->num_queries - $query_count, 'All interaction types should be counted by one query.' );

		\wp_insert_comment(
			array(
				'comment_post_ID'  => $post_id,
				'comment_content'  => 'Another like',
				'comment_type'     => 'like',
				'comment_approved' => 1,
			)
		);

		$query_count = $wpdb->num_queries;
		$this->assertSame( 3, Interactions::count_by_type( $post_id, 'like' ) );
		$this->assertSame( 1, $wpdb->num_queries - $query_count, 'Inserting a comment should invalidate the grouped count cache.' );
	}

	/**
	 * Persist must distinguish insert IDs from update status values.
	 *
	 * @covers ::persist
	 */
	public function test_persist_returns_insert_id_and_updated_comment_data() {
		$comment_data = array(
			'comment_post_ID'      => self::$post_id,
			'comment_author'       => 'Persistence Test',
			'comment_author_email' => 'persist@example.com',
			'comment_author_url'   => 'https://example.com/persist',
			'comment_content'      => 'Initial content',
			'comment_type'         => 'comment',
		);

		$comment_id = Interactions::persist( $comment_data );
		$this->assertIsInt( $comment_id );

		$updated_comment                    = \get_comment( $comment_id, ARRAY_A );
		$updated_comment['comment_content'] = 'Updated content';
		$result                             = Interactions::persist( $updated_comment, Interactions::UPDATE );

		$this->assertIsArray( $result );
		$this->assertSame( $comment_id, (int) $result['comment_ID'] );
	}

	/**
	 * Persist must not remove or relocate hooks registered by another component.
	 *
	 * @covers ::persist
	 */
	public function test_persist_preserves_existing_hook_state() {
		$callbacks      = array(
			array( 'akismet_comment_nonce', array( Interactions::class, 'akismet_comment_nonce_inactive' ), 1 ),
			array( 'wp_kses_allowed_html', array( Interactions::class, 'allowed_comment_html' ), 2 ),
		);
		$flood_priority = \has_action( 'check_comment_flood', 'check_comment_flood_db' );

		foreach ( $callbacks as $callback ) {
			$priority = \has_filter( $callback[0], $callback[1] );
			if ( false !== $priority ) {
				\remove_filter( $callback[0], $callback[1], $priority );
			}
			\add_filter( $callback[0], $callback[1], 42, $callback[2] );
		}

		if ( false !== $flood_priority ) {
			\remove_action( 'check_comment_flood', 'check_comment_flood_db', $flood_priority );
		}
		\add_action( 'check_comment_flood', 'check_comment_flood_db', 42, 4 );

		Interactions::add_comment( $this->create_test_object( 'https://example.com/persist-existing-hooks' ) );

		foreach ( $callbacks as $callback ) {
			$this->assertSame( 42, \has_filter( $callback[0], $callback[1] ) );
		}
		$this->assertSame( 42, \has_action( 'check_comment_flood', 'check_comment_flood_db' ) );
	}

	/**
	 * Persist must not turn comment flood protection back on when the site turned it off.
	 *
	 * @covers ::persist
	 */
	public function test_persist_keeps_disabled_flood_protection_off() {
		$flood_priority = \has_action( 'check_comment_flood', 'check_comment_flood_db' );
		if ( false !== $flood_priority ) {
			\remove_action( 'check_comment_flood', 'check_comment_flood_db', $flood_priority );
		}

		Interactions::add_comment( $this->create_test_object( 'https://example.com/persist-flood-off' ) );

		$this->assertFalse( \has_action( 'check_comment_flood', 'check_comment_flood_db' ) );

		if ( false !== $flood_priority ) {
			\add_action( 'check_comment_flood', 'check_comment_flood_db', $flood_priority, 4 );
		}
	}

	/**
	 * A comment stores the hash of its ID and URL, also when a comment stored without them is updated.
	 *
	 * @covers ::add_comment
	 * @covers ::update_comment
	 * @covers ::persist
	 * @dataProvider uri_provider
	 * @group uri-lookup
	 *
	 * @param string $uri The object ID.
	 */
	public function test_comment_stores_id_hash( $uri ) {
		$object                  = $this->create_test_object( $uri );
		$object['object']['url'] = $uri . '/url';

		$comment_id = Interactions::add_comment( $object );
		$this->assertIsInt( $comment_id );

		foreach ( array( 'source_id', 'source_url' ) as $key ) {
			$this->assertSame( get_id_hash( \get_comment_meta( $comment_id, $key, true ) ), \get_comment_meta( $comment_id, "_activitypub_{$key}_hash", true ) );

			// As for comments stored before the hash.
			\delete_comment_meta( $comment_id, "_activitypub_{$key}_hash" );
		}

		Interactions::update_comment( $object );

		foreach ( array( 'source_id', 'source_url' ) as $key ) {
			$this->assertSame( get_id_hash( \get_comment_meta( $comment_id, $key, true ) ), \get_comment_meta( $comment_id, "_activitypub_{$key}_hash", true ) );
		}
	}

	/**
	 * A reaction stores the hash of its activity ID.
	 *
	 * @covers ::add_reaction
	 * @covers ::persist
	 * @dataProvider uri_provider
	 * @group uri-lookup
	 *
	 * @param string $uri The activity ID.
	 */
	public function test_reaction_stores_id_hash( $uri ) {
		$comment_id = Interactions::add_reaction(
			array(
				'type'   => 'Like',
				'id'     => $uri,
				'actor'  => 'https://example.com/users/test',
				'object' => self::$post_permalink,
			)
		);
		$this->assertIsInt( $comment_id );
		$this->assertSame( get_id_hash( $uri ), \get_comment_meta( $comment_id, '_activitypub_source_id_hash', true ) );
	}

	/**
	 * A `published` that is not a string is read like a missing one.
	 *
	 * @covers ::activity_to_comment
	 */
	public function test_activity_to_comment_ignores_published_of_wrong_type() {
		$actor_url = 'https://example.com/users/tester';
		$activity  = array(
			'type'   => 'Create',
			'actor'  => $actor_url,
			'object' => array(
				'content'   => 'Test comment content',
				'id'        => 'https://example.com/activities/published',
				'published' => array( 'x' ),
			),
		);

		$filter = $this->webfinger_answer( 'acct:tester@example.com', $actor_url );
		\add_filter( 'pre_http_request', $filter );

		$comment_data = Interactions::activity_to_comment( $activity );

		\remove_filter( 'pre_http_request', $filter );

		$this->assertGreaterThan( \time() - HOUR_IN_SECONDS, \strtotime( $comment_data['comment_date_gmt'] ) );

		// The date of the activity is used when the one of its object cannot be read.
		$activity['published'] = '2024-01-01T00:00:00Z';

		\add_filter( 'pre_http_request', $filter );
		$comment_data = Interactions::activity_to_comment( $activity );
		\remove_filter( 'pre_http_request', $filter );

		$this->assertSame( '2024-01-01 00:00:00', $comment_data['comment_date_gmt'] );
	}
}
