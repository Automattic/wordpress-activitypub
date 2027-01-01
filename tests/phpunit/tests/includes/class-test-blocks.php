<?php
/**
 * Test file for Blocks class.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

use Activitypub\Blocks;
use Activitypub\Collection\Actors;
use Activitypub\Collection\Extra_Fields;
use Activitypub\Collection\Followers;
use Activitypub\Collection\Following;
use Activitypub\Collection\Interactions;
use Activitypub\Collection\Remote_Actors;
use Activitypub\Collection\Remote_Posts;
use Activitypub\Statistics;
use Activitypub\Tests\Remote_Request_Stub;
use Activitypub\Transformer\Post;

use function Activitypub\generate_image_block;
use function Activitypub\get_post_id;
use function Activitypub\object_to_uri;
use function Activitypub\process_remote_images;
use function Activitypub\register_comment_type;

/**
 * Test class for Blocks.
 *
 * @coversDefaultClass \Activitypub\Blocks
 */
class Test_Blocks extends \WP_UnitTestCase {
	use Remote_Request_Stub;

	/**
	 * Tests render as a remote post through the global post; do not leave it to later tests.
	 */
	public function tear_down() {
		unset( $GLOBALS['post'] );
		parent::tear_down();
	}

	/**
	 * URLs supplied by JSON are not HTML entity encoded.
	 *
	 * @covers ::render_image_block
	 */
	public function test_render_image_block_preserves_literal_url_entities() {
		$url             = 'https://example.com/a&amp;b.jpg';
		$seen            = null;
		$filter          = static function ( $value ) use ( &$seen ) {
			$seen = $value;
			return false;
		};
		$content         = '<img src="https://example.com/a&amp;amp;b.jpg" />';
		$GLOBALS['post'] = self::factory()->post->create_and_get( array( 'post_type' => Remote_Posts::POST_TYPE ) );
		\add_filter( 'activitypub_remote_media_url', $filter, 1 );
		Blocks::render_image_block( array( 'url' => $url ), $content );
		\remove_filter( 'activitypub_remote_media_url', $filter, 1 );

		$this->assertSame( $url, $seen );
	}

	/**
	 * No block of the plugin acts on its URL outside the ActivityPub path.
	 *
	 * Renders every registered activitypub/* block that takes a URL in a local post and in a
	 * comment that was not received, so a new block is covered without a new test.
	 *
	 * @covers ::render_emoji_block
	 * @covers ::render_image_block
	 * @covers ::render_audio_block
	 * @covers ::render_video_block
	 */
	public function test_blocks_act_on_urls_only_on_the_activitypub_path() {
		$requests = array();
		$count    = static function ( $url, $context ) use ( &$requests ) {
			$requests[] = $context;
			return $url;
		};
		\add_filter( 'activitypub_remote_media_url', $count, 0, 2 );
		$this->stub_remote_requests();

		$names = array();
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
			if ( \str_starts_with( $name, 'activitypub/' ) && isset( $type->attributes['url'] ) ) {
				$names[] = $name;
			}
		}
		$this->assertContains( 'activitypub/emoji', $names );

		$local_post    = self::factory()->post->create_and_get();
		$local_comment = self::factory()->comment->create( array( 'comment_post_ID' => $local_post->ID ) );
		$remote_post   = self::factory()->post->create_and_get( array( 'post_type' => Remote_Posts::POST_TYPE ) );
		$received      = self::factory()->comment->create(
			array(
				'comment_post_ID' => $local_post->ID,
				'comment_meta'    => array( 'protocol' => 'activitypub' ),
			)
		);
		$block         = static function ( $name ) {
			return \parse_blocks( \sprintf( '<!-- wp:%1$s {"url":"https://remote.example/x.png"} --><img src="https://remote.example/x.png" alt="" />:x:<!-- /wp:%1$s -->', $name ) )[0];
		};

		foreach ( $names as $name ) {
			$GLOBALS['post'] = $local_post;
			\render_block( $block( $name ) );
			( new \WP_Block( $block( $name ), array( 'postId' => $local_post->ID ) ) )->render();
			( new \WP_Block( $block( $name ), array( 'activitypub/commentId' => $local_comment ) ) )->render();
			( new \WP_Block( $block( $name ), array( 'commentId' => $received ) ) )->render();
		}
		$this->assertSame( array(), $requests );
		$this->assertSame( 0, $this->requests );

		// The same blocks act on content of the ActivityPub path.
		$GLOBALS['post'] = $remote_post;
		\render_block( $block( 'activitypub/emoji' ) );
		( new \WP_Block( $block( 'activitypub/emoji' ), array( 'activitypub/commentId' => $received ) ) )->render();

		$this->unstub_remote_requests();
		\remove_filter( 'activitypub_remote_media_url', $count, 0 );
		$this->assertSame( array( 'emoji', 'emoji' ), $requests );
	}

	/**
	 * Image blocks without content or alt text render nothing and fetch nothing.
	 *
	 * @covers ::render_image_block
	 */
	public function test_render_image_block_without_content_skips_cache() {
		$calls  = 0;
		$filter = static function ( $value ) use ( &$calls ) {
			++$calls;
			return $value;
		};
		\add_filter( 'activitypub_remote_media_url', $filter, 1 );
		$rendered = Blocks::render_image_block( array( 'url' => 'https://example.com/photo.jpg' ), '' );
		\remove_filter( 'activitypub_remote_media_url', $filter, 1 );

		$this->assertSame( '', $rendered );
		$this->assertSame( 0, $calls );
	}

	/**
	 * The cached URL replaces srcset too, so browsers do not pick a remote candidate.
	 *
	 * @covers ::render_image_block
	 */
	public function test_render_image_block_drops_remote_srcset() {
		$cached = static function () {
			return 'https://local.example/cached.jpg';
		};

		$GLOBALS['post'] = self::factory()->post->create_and_get( array( 'post_type' => Remote_Posts::POST_TYPE ) );
		\add_filter( 'activitypub_remote_media_url', $cached, 20 );
		$rendered = Blocks::render_image_block(
			array( 'url' => 'https://example.com/photo.jpg' ),
			'<img src="https://example.com/photo.jpg" srcset="https://example.com/photo.jpg 1x, https://example.com/photo-2x.jpg 2x" />'
		);
		\remove_filter( 'activitypub_remote_media_url', $cached, 20 );

		$this->assertStringContainsString( 'src="https://local.example/cached.jpg"', $rendered );
		$this->assertStringNotContainsString( 'example.com', $rendered );
		$this->assertStringNotContainsString( 'style=', $rendered, 'The image of a post is sized by the theme.' );
	}

	/**
	 * Comment images are shown from the local cache, else from the remote host. Without a URL their description is shown.
	 *
	 * @covers ::render_image_block
	 * @covers ::render_image_description
	 */
	public function test_render_image_block_comment_context() {
		$parsed     = \parse_blocks( generate_image_block( 'https://example.com/photo.jpg', '<img src="https://example.com/photo.jpg" alt="Cat" />' ) )[0];
		$context    = array();
		$comment_id = self::factory()->comment->create( array( 'comment_meta' => array( 'protocol' => 'activitypub' ) ) );
		$cached     = static function ( $url, $cache_context, $entity_id ) use ( &$context ) {
			$context = array( $cache_context, $entity_id );
			return 'https://local.example/cached.jpg';
		};

		\add_filter( 'activitypub_remote_media_url', $cached, 20, 3 );
		$with_cache = ( new \WP_Block( $parsed, array( 'activitypub/commentId' => $comment_id ) ) )->render();
		\remove_filter( 'activitypub_remote_media_url', $cached, 20 );
		$uncached = ( new \WP_Block( $parsed, array( 'activitypub/commentId' => $comment_id ) ) )->render();
		$no_url   = Blocks::render_image_block( array( 'alt' => 'Cat' ), '<img src="https://example.com/photo.jpg" alt="Cat" />', new \WP_Block( $parsed, array( 'activitypub/commentId' => $comment_id ) ) );

		$this->assertSame( array( 'comment_media', $comment_id ), $context );
		$this->assertStringContainsString( 'src="https://local.example/cached.jpg"', $with_cache );
		$this->assertStringContainsString( 'src="https://example.com/photo.jpg"', $uncached );
		$this->assertStringContainsString( 'alt="Cat"', $uncached );
		$this->assertSame( '<p>Image: Cat</p>', $no_url );

		// Sanitization drops a reply's img, so it is rebuilt, sized to stay inside its comment.
		$stored = Blocks::render_image_block(
			array(
				'url' => 'https://example.com/photo.jpg',
				'alt' => 'Cat',
			),
			'',
			new \WP_Block( $parsed, array( 'activitypub/commentId' => $comment_id ) )
		);
		$this->assertStringContainsString( 'style="max-width:100%;height:auto"', $stored );
		$this->assertStringContainsString( 'alt="Cat"', $stored );

		// An img that sanitization kept is sized the same way, with or without a cached file, whatever size or style it came with.
		foreach ( array( $with_cache, $uncached ) as $kept ) {
			$this->assertStringContainsString( 'style="max-width:100%;height:auto"', $kept );
		}
		$sized = Blocks::render_image_block(
			array( 'url' => 'https://example.com/photo.jpg' ),
			'<img src="https://example.com/photo.jpg" alt="Cat" width="3000" height="700" style="max-width:none" />',
			new \WP_Block( $parsed, array( 'activitypub/commentId' => $comment_id ) )
		);
		$this->assertStringContainsString( 'style="max-width:100%;height:auto"', $sized );
		$this->assertStringNotContainsString( 'max-width:none', $sized );

		$this->assertSame( '<p>Image</p>', Blocks::render_image_description( array() ) );
	}

	/**
	 * Generated image URLs survive comment KSES without changing the resource.
	 *
	 * @covers ::render_image_block
	 */
	public function test_render_image_block_preserves_generated_urls_through_kses() {
		$seen            = null;
		$filter          = static function ( $value ) use ( &$seen ) {
			$seen = $value;
			return false;
		};
		$GLOBALS['post'] = self::factory()->post->create_and_get( array( 'post_type' => Remote_Posts::POST_TYPE ) );
		\add_filter( 'activitypub_remote_media_url', $filter, 1 );
		$results = array();
		foreach ( array( 'https://example.com/photo.jpg?a=1&b=2', 'https://example.com/a&amp;b.jpg' ) as $url ) {
			$content = process_remote_images( '', array( array( 'url' => $url ) ) );
			$content = \wp_kses( $content, array() );
			$block   = \parse_blocks( \trim( $content ) )[0];
			$output  = Blocks::render_image_block( $block['attrs'], $block['innerHTML'] );
			$img     = new \WP_HTML_Tag_Processor( $output );
			$img->next_tag( 'IMG' );
			$results[] = array( $url, $seen, $img->get_attribute( 'src' ) );
		}
		\remove_filter( 'activitypub_remote_media_url', $filter, 1 );

		foreach ( $results as $result ) {
			$this->assertSame( $result[0], $result[1] );
			$this->assertSame( $result[0], $result[2] );
		}
	}

	/**
	 * User ID for Extra Fields block tests.
	 *
	 * @var int
	 */
	private static $extra_fields_user_id;

	/**
	 * Set up before class.
	 *
	 * @param \WP_UnitTest_Factory $factory Factory instance.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		// Create test user for Extra Fields block tests.
		self::$extra_fields_user_id = $factory->user->create(
			array(
				'user_login' => 'extra_fields_user',
				'user_email' => 'extrafields@example.com',
			)
		);

		// Create some extra fields for the user.
		$factory->post->create(
			array(
				'post_type'    => Extra_Fields::USER_POST_TYPE,
				'post_title'   => 'Website',
				'post_content' => '<!-- wp:paragraph --><p><a href="https://example.com" rel="me">example.com</a></p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
				'post_author'  => self::$extra_fields_user_id,
				'menu_order'   => 10,
			)
		);

		$factory->post->create(
			array(
				'post_type'    => Extra_Fields::USER_POST_TYPE,
				'post_title'   => 'Location',
				'post_content' => '<!-- wp:paragraph --><p>San Francisco, CA</p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
				'post_author'  => self::$extra_fields_user_id,
				'menu_order'   => 20,
			)
		);

		$factory->post->create(
			array(
				'post_type'    => Extra_Fields::USER_POST_TYPE,
				'post_title'   => 'Pronouns',
				'post_content' => '<!-- wp:paragraph --><p>they/them</p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
				'post_author'  => self::$extra_fields_user_id,
				'menu_order'   => 30,
			)
		);

		// Create extra fields for blog.
		$factory->post->create(
			array(
				'post_type'    => Extra_Fields::BLOG_POST_TYPE,
				'post_title'   => 'Blog Website',
				'post_content' => '<!-- wp:paragraph --><p><a href="https://blog.example.com" rel="me">blog.example.com</a></p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
				'post_author'  => self::$extra_fields_user_id,
				'menu_order'   => 10,
			)
		);
	}

	/**
	 * Test register_post_meta.
	 *
	 * @covers \Activitypub\Post_Types::register_activitypub_post_meta
	 */
	public function test_register_post_meta() {
		// Empty option should not trigger _doing_it_wrong() notice.
		\update_option( 'activitypub_max_image_attachments', '' );

		\register_post_meta(
			'post',
			'activitypub_max_image_attachments',
			array(
				'type'              => 'integer',
				'single'            => true,
				'show_in_rest'      => true,
				'default'           => \get_option( 'activitypub_max_image_attachments', ACTIVITYPUB_MAX_IMAGE_ATTACHMENTS ),
				'sanitize_callback' => 'absint',
			)
		);

		$this->expectedDeprecated();
		$this->assertSame( ACTIVITYPUB_MAX_IMAGE_ATTACHMENTS, \get_option( 'activitypub_max_image_attachments' ) );
	}

	/**
	 * The editor learns from the post itself whether the post endpoints will answer for it.
	 *
	 * @covers ::register_rest_fields
	 *
	 * @dataProvider data_publicly_queryable_field
	 *
	 * @param array $post_args Arguments for the post to create.
	 * @param array $meta      Post meta to set.
	 * @param bool  $expected  Whether the post is expected to be publicly queryable.
	 */
	public function test_publicly_queryable_field( $post_args, $meta, $expected ) {
		$post_id = self::factory()->post->create( $post_args );
		foreach ( $meta as $key => $value ) {
			\update_post_meta( $post_id, $key, $value );
		}

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new \WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
		$request->set_param( 'context', 'edit' );
		$data = \rest_get_server()->dispatch( $request )->get_data();

		$this->assertArrayHasKey( 'activitypub_publicly_queryable', $data );
		$this->assertSame( $expected, $data['activitypub_publicly_queryable'] );
	}

	/**
	 * Data provider for the publicly queryable field.
	 *
	 * @return array[]
	 */
	public function data_publicly_queryable_field() {
		return array(
			'published post'     => array( array( 'post_status' => 'publish' ), array(), true ),
			'draft'              => array( array( 'post_status' => 'draft' ), array(), false ),
			'password protected' => array( array( 'post_password' => 'secret' ), array(), false ),
			'local visibility'   => array( array(), array( 'activitypub_content_visibility' => ACTIVITYPUB_CONTENT_VISIBILITY_LOCAL ), false ),
			'quiet public'       => array( array(), array( 'activitypub_content_visibility' => ACTIVITYPUB_CONTENT_VISIBILITY_QUIET_PUBLIC ), true ),
		);
	}

	/**
	 * The field is for the editor only and stays out of public post responses.
	 *
	 * @covers ::register_rest_fields
	 */
	public function test_publicly_queryable_field_is_edit_context_only() {
		$post_id = self::factory()->post->create();

		$request = new \WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
		$data    = \rest_get_server()->dispatch( $request )->get_data();

		$this->assertArrayNotHasKey( 'activitypub_publicly_queryable', $data );
	}

	/**
	 * Test the reply block with a valid URL attribute.
	 *
	 * @covers ::render_reply_block
	 */
	public function test_render_reply_block_with_valid_url() {
		$block_markup = '<!-- wp:activitypub/reply {"url":"https://example.com/post","embedPost":false} /-->';
		$output       = do_blocks( $block_markup );

		$this->assertStringContainsString( 'u-in-reply-to', $output );
		$this->assertStringContainsString( 'https://example.com/post', $output );
		$this->assertStringContainsString( 'example.com/post', $output );
	}

	/**
	 * Test the reply block with a missing URL attribute.
	 *
	 * @covers ::render_reply_block
	 */
	public function test_render_reply_block_with_missing_url() {
		$block_markup = '<!-- wp:activitypub/reply /-->';
		$output       = do_blocks( $block_markup );

		$this->assertEmpty( $output );
	}

	/**
	 * Test the reply block with an empty URL attribute.
	 *
	 * @covers ::render_reply_block
	 */
	public function test_render_reply_block_with_empty_url() {
		$block_markup = '<!-- wp:activitypub/reply {"url":""} /-->';
		$output       = do_blocks( $block_markup );

		$this->assertEmpty( $output );
	}

	/**
	 * Test render_reply_block with Mastodon embed.
	 */
	public function test_render_reply_block_with_mastodon_embed() {
		$url = 'https://mastodon.social/@Gargron/109924476225391570';

		// Mock the ActivityPub object that would be returned by Http::get_remote_object.
		$mock_activity = array(
			'id'           => $url,
			'type'         => 'Note',
			'attributedTo' => 'https://mastodon.social/users/Gargron',
			'content'      => 'Test toot content',
			'published'    => '2023-03-23T12:34:56Z',
			'name'         => 'Test Toot',
			'icon'         => array(
				'url' => 'https://files.mastodon.social/accounts/avatars/000/000/001/original/avatar.jpg',
			),
		);

		$pre_filter = function ( $pre, $url_or_object ) use ( $mock_activity ) {
			$url = object_to_uri( $url_or_object );
			if ( false !== strpos( $url, 'mastodon.social' ) ) {
				return $mock_activity;
			}

			return $pre;
		};

		// Add filter to mock the HTTP response before Http::get_remote_object is called.
		add_filter( 'activitypub_pre_http_get_remote_object', $pre_filter, 10, 2 );

		$block_markup = sprintf(
			'<!-- wp:activitypub/reply {"url":"%s","embedPost":true} /-->',
			$url
		);

		$output = do_blocks( $block_markup );

		// Test the wrapper and microformats.
		$this->assertStringContainsString( 'wp-block-activitypub-reply', $output );
		$this->assertStringContainsString( 'activitypub-embed', $output );
		$this->assertStringContainsString( 'h-cite', $output );

		// Test the embed content.
		$this->assertStringContainsString( 'Test toot content', $output );
		$this->assertStringContainsString( 'Test Toot', $output );
		$this->assertStringContainsString( $url, $output );

		// Test author info.
		$this->assertStringContainsString( 'https://mastodon.social/users/Gargron', $output );
		$this->assertStringContainsString( 'accounts/avatars/000/000/001/original/avatar.jpg', $output );

		// Test microformats classes.
		$this->assertStringContainsString( 'p-author', $output );
		$this->assertStringContainsString( 'h-card', $output );
		$this->assertStringContainsString( 'u-photo', $output );
		$this->assertStringContainsString( 'p-name', $output );
		$this->assertStringContainsString( 'u-url', $output );

		remove_filter( 'activitypub_pre_http_get_remote_object', $pre_filter );
	}

	/**
	 * Test the reply block with a URL that has no available embed.
	 *
	 * @covers ::render_reply_block
	 */
	public function test_render_reply_block_with_no_embed() {
		add_filter( 'pre_oembed_result', '__return_false' );

		$block_markup = '<!-- wp:activitypub/reply {"url":"https://example.com/no-embed","embedPost":false} /-->';
		$output       = do_blocks( $block_markup );

		$this->assertStringNotContainsString( '<blockquote', $output, 'Output should not contain any embedded content.' );
		$this->assertStringContainsString( 'u-in-reply-to', $output, 'Output should contain the reply link.' );
		$this->assertStringContainsString( 'example.com/no-embed', $output, 'Output should contain the formatted URL.' );
	}

	/**
	 * Test reply link generation.
	 *
	 * Pleroma prepends `acct:` to the webfinger identifier, which we'd want to normalize.
	 *
	 * @covers ::generate_reply_link
	 */
	public function test_generate_reply_link() {
		\add_filter( 'activitypub_pre_http_get_remote_object', array( $this, 'filter_pleroma_object' ), 10, 2 );

		$reply_link = Blocks::generate_reply_link( '', array( 'attrs' => array( 'url' => 'https://devs.live/notice/AQ8N0Xl57y8bUQAb6e' ) ) );

		$this->assertSame( '<p class="ap-reply-mention"><a rel="in-reply-to ugc" class="u-in-reply-to" href="https://devs.live/notice/AQ8N0Xl57y8bUQAb6e" title="tester@devs.live">@tester</a></p>', $reply_link );

		\remove_filter( 'activitypub_pre_http_get_remote_object', array( $this, 'filter_pleroma_object' ) );
	}

	/**
	 * Values of the wrong type in the author of the replied-to post are not used for the link.
	 *
	 * @covers ::generate_reply_link
	 */
	public function test_generate_reply_link_ignores_values_of_wrong_type() {
		$author = static function ( $pre, $url ) {
			if ( 'https://example.com/post/types' === $url ) {
				return array(
					'id'           => 'https://example.com/post/types',
					'type'         => 'Note',
					'attributedTo' => 'https://example.com/author/types',
				);
			}

			return array(
				'id'                => 'https://example.com/author/types',
				'type'              => 'Person',
				'preferredUsername' => 'tester',
				'url'               => array( 'https://example.com/@tester' ),
				'webfinger'         => array( 'x' ),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $author, 10, 2 );

		$reply_link = Blocks::generate_reply_link( '', array( 'attrs' => array( 'url' => 'https://example.com/post/types' ) ) );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $author );

		$this->assertStringContainsString( 'title="@tester@example.com"', $reply_link );
	}

	/**
	 * A reply to a post of the site keeps the link to its author in the federated content.
	 *
	 * @covers ::generate_reply_link
	 */
	public function test_generate_reply_link_for_a_post_of_the_site() {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$target    = \get_permalink( self::factory()->post->create( array( 'post_author' => $author_id ) ) );
		$reply_id  = self::factory()->post->create(
			array(
				'post_author'  => self::factory()->user->create( array( 'role' => 'author' ) ),
				'post_content' => \sprintf( '<!-- wp:activitypub/reply {"url":"%s"} /--><!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->', $target ),
			)
		);

		$this->stub_remote_requests();
		$content = ( new Post( \get_post( $reply_id ) ) )->to_object()->get_content();
		$this->unstub_remote_requests();

		$this->assertStringContainsString( \sprintf( 'class="u-in-reply-to" href="%s"', \esc_url( $target ) ), $content );
		$this->assertStringContainsString( \sprintf( '>@%s</a>', \get_userdata( $author_id )->user_login ), $content );
		$this->assertSame( 0, $this->requests );
	}

	/**
	 * A replied-to post that names its author as an object gets no link, like any author that is no URL.
	 *
	 * @covers ::generate_reply_link
	 */
	public function test_generate_reply_link_without_a_plain_author_url() {
		$object = static function ( $pre, $url ) {
			if ( 'https://example.com/post/embedded' !== $url ) {
				return $pre;
			}

			return array(
				'id'           => 'https://example.com/post/embedded',
				'type'         => 'Note',
				'attributedTo' => array(
					'id'   => 'https://example.com/author/embedded',
					'type' => 'Person',
				),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $object, 10, 2 );

		$reply_link = Blocks::generate_reply_link( '', array( 'attrs' => array( 'url' => 'https://example.com/post/embedded' ) ) );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $object );

		$this->assertSame( '', $reply_link );
	}

	/**
	 * Feed renders of the reply block should produce the simple mention link
	 * instead of the embed card, which depends on plugin CSS that feeds don't load.
	 *
	 * @covers ::render_reply_block
	 */
	public function test_feed_renders_reply_block_as_mention_link() {
		$reply_url = 'https://devs.live/notice/AQ8N0Xl57y8bUQAb6e';
		$pre_http  = function ( $response, $url ) use ( $reply_url ) {
			if ( $reply_url === $url ) {
				return array(
					'id'           => $reply_url,
					'type'         => 'Note',
					'attributedTo' => 'https://devs.live/users/tester',
					'content'      => 'Cake day it is',
					'published'    => '2026-01-01T00:00:00Z',
				);
			}
			if ( 'https://devs.live/users/tester' === $url ) {
				return array(
					'id'                => 'https://devs.live/users/tester',
					'type'              => 'Person',
					'preferredUsername' => 'tester',
					'url'               => 'https://devs.live/users/tester',
					'webfinger'         => 'acct:tester@devs.live',
				);
			}
			return $response;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $pre_http, 10, 2 );

		$block_markup = '<!-- wp:activitypub/reply {"url":"' . $reply_url . '","embedPost":true} /-->';

		// Frontend pass: is_feed() is false, so the full embed card is kept.
		$this->go_to( \home_url( '/' ) );
		$this->assertFalse( \is_feed(), 'Precondition: home request must not be a feed.' );
		$front_output = \do_blocks( $block_markup );

		$this->assertStringNotContainsString( 'ap-reply-mention', $front_output, 'Frontend rendering must keep the full embed card.' );
		$this->assertStringContainsString( 'wp-block-activitypub-reply', $front_output, 'Frontend rendering should still emit the embed wrapper.' );

		// Feed pass: is_feed() is true, so the reply block is swapped for the mention link.
		$this->go_to( \home_url( '/?feed=rss2' ) );
		$this->assertTrue( \is_feed(), 'Precondition: feed query.' );
		$feed_output = \do_blocks( $block_markup );

		$this->assertStringContainsString( 'ap-reply-mention', $feed_output, 'Feed rendering should swap the embed for a mention link.' );
		$this->assertStringContainsString( '@tester', $feed_output, 'Feed rendering should include the @username mention.' );
		$this->assertStringNotContainsString( 'wp-block-activitypub-reply', $feed_output, 'Feed rendering should drop the embed card wrapper.' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $pre_http );
	}

	/**
	 * When the remote lookup powering the mention link fails inside a feed, fall back to
	 * the plain `u-in-reply-to` link so the item still surfaces that it's a reply rather
	 * than silently dropping the block.
	 *
	 * @covers ::render_reply_block
	 */
	public function test_feed_falls_back_to_plain_link_when_remote_lookup_fails() {
		$reply_url = 'https://example.com/unreachable-note';
		$pre_http  = function ( $response, $url ) use ( $reply_url ) {
			if ( $reply_url === $url ) {
				return new \WP_Error( 'http_request_failed', 'Simulated failure' );
			}
			return $response;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $pre_http, 10, 2 );

		$block_markup = '<!-- wp:activitypub/reply {"url":"' . $reply_url . '","embedPost":true} /-->';

		$this->go_to( \home_url( '/?feed=rss2' ) );
		$this->assertTrue( \is_feed(), 'Precondition: feed query.' );

		$feed_output = \do_blocks( $block_markup );

		$this->assertStringNotContainsString( 'ap-reply-mention', $feed_output, 'No mention link when the remote lookup fails.' );
		$this->assertStringContainsString( 'u-in-reply-to', $feed_output, 'Feed should fall back to the plain reply link.' );
		$this->assertStringContainsString( $reply_url, $feed_output, 'Plain reply link should include the original URL.' );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $pre_http );
	}

	/**
	 * Test filter_import_mastodon_post_data with regular paragraphs.
	 *
	 * @covers ::filter_import_mastodon_post_data
	 */
	public function test_filter_import_mastodon_post_data_with_paragraphs() {
		$data = array(
			'post_content' => '<p>First paragraph</p><p>Second paragraph</p>',
		);

		$post = array(
			'object' => array(
				'inReplyTo' => null,
			),
		);

		$result = Blocks::filter_import_mastodon_post_data( $data, $post );

		$this->assertSame( "<!-- wp:paragraph -->\n<p>First paragraph</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Second paragraph</p>\n<!-- /wp:paragraph -->", $result['post_content'] );
	}

	/**
	 * Test filter_import_mastodon_post_data with a reply post.
	 *
	 * @covers ::filter_import_mastodon_post_data
	 */
	public function test_filter_import_mastodon_post_data_with_reply() {
		$data = array(
			'post_content' => '<p>This is a reply</p>',
		);

		$reply_url = 'https://mastodon.social/@user/123456';
		$post      = array(
			'object' => array(
				'inReplyTo' => $reply_url,
			),
		);

		$result = Blocks::filter_import_mastodon_post_data( $data, $post );

		$this->assertStringContainsString( '<!-- wp:activitypub/reply {"url":"https://mastodon.social/@user/123456","embedPost":true} /-->', $result['post_content'] );
		$this->assertStringContainsString( "<!-- wp:paragraph -->\n<p>This is a reply</p>\n<!-- /wp:paragraph -->", $result['post_content'] );
	}

	/**
	 * Test filter_import_mastodon_post_data without inReplyTo field.
	 *
	 * @covers ::filter_import_mastodon_post_data
	 */
	public function test_filter_import_mastodon_post_data_without_in_reply_to() {
		$data = array(
			'post_content' => '<p>Regular post without reply</p>',
		);

		$post = array(
			'object' => array(
				// No inReplyTo field.
			),
		);

		$result = Blocks::filter_import_mastodon_post_data( $data, $post );

		$this->assertStringNotContainsString( 'wp:activitypub/reply', $result['post_content'], 'Should not add reply block when no inReplyTo' );
		$this->assertStringContainsString( "<!-- wp:paragraph -->\n<p>Regular post without reply</p>\n<!-- /wp:paragraph -->", $result['post_content'] );
	}

	/**
	 * Test filter_import_mastodon_post_data with an inReplyTo that is not text.
	 *
	 * @covers ::filter_import_mastodon_post_data
	 */
	public function test_filter_import_mastodon_post_data_with_in_reply_to_of_wrong_type() {
		$data = array(
			'post_content' => '<p>Regular post</p>',
		);

		$post = array(
			'object' => array(
				'inReplyTo' => array( 'https://mastodon.social/@user/123456' ),
			),
		);

		$result = Blocks::filter_import_mastodon_post_data( $data, $post );

		$this->assertStringNotContainsString( 'wp:activitypub/reply', $result['post_content'] );
	}

	/**
	 * Test filter_import_mastodon_post_data with multiple paragraphs and a reply.
	 *
	 * @covers ::filter_import_mastodon_post_data
	 */
	public function test_filter_import_mastodon_post_data_with_multiple_paragraphs_and_reply() {
		$data = array(
			'post_content' => '<p>First paragraph</p><p>Second paragraph</p><p>Third paragraph</p>',
		);

		$reply_url = 'https://mastodon.social/@alice/789';
		$post      = array(
			'object' => array(
				'inReplyTo' => $reply_url,
			),
		);

		$result = Blocks::filter_import_mastodon_post_data( $data, $post );

		// Should have reply block at the start.
		$this->assertStringStartsWith( '<!-- wp:activitypub/reply', $result['post_content'], 'Reply block should be at the start' );

		// Should have all three paragraphs as blocks.
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $result['post_content'] );
		$this->assertSame( 3, substr_count( $result['post_content'], '<!-- wp:paragraph -->' ), 'Should have 3 paragraph blocks' );
		$this->assertSame( 3, substr_count( $result['post_content'], '<!-- /wp:paragraph -->' ), 'Should close 3 paragraph blocks' );
	}

	/**
	 * Test filter_import_mastodon_post_data with empty content.
	 *
	 * @covers ::filter_import_mastodon_post_data
	 */
	public function test_filter_import_mastodon_post_data_with_empty_content() {
		$data = array(
			'post_content' => '',
		);

		$post = array(
			'object' => array(
				'inReplyTo' => null,
			),
		);

		$result = Blocks::filter_import_mastodon_post_data( $data, $post );

		// Should handle empty content gracefully.
		$this->assertSame( '', $result['post_content'], 'Should return empty string for empty content' );
	}

	/**
	 * Test filter_import_mastodon_post_data with content but no paragraph tags.
	 *
	 * @covers ::filter_import_mastodon_post_data
	 */
	public function test_filter_import_mastodon_post_data_with_non_paragraph_content() {
		$data = array(
			'post_content' => 'Plain text without paragraph tags',
		);

		$post = array(
			'object' => array(
				'inReplyTo' => null,
			),
		);

		$result = Blocks::filter_import_mastodon_post_data( $data, $post );

		// Should handle content without <p> tags.
		$this->assertSame( '', $result['post_content'], 'Should return empty string when no paragraphs found' );
	}

	/**
	 * Test filter_import_mastodon_post_data preserves data keys.
	 *
	 * @covers ::filter_import_mastodon_post_data
	 */
	public function test_filter_import_mastodon_post_data_preserves_other_data() {
		$data = array(
			'post_content' => '<p>Test content</p>',
			'post_author'  => 123,
			'post_date'    => '2024-01-15T10:30:00Z',
			'post_excerpt' => 'Test excerpt',
			'meta_input'   => array( '_source_id' => 'test-id' ),
		);

		$post = array(
			'object' => array(
				'inReplyTo' => null,
			),
		);

		$result = Blocks::filter_import_mastodon_post_data( $data, $post );

		// Should preserve all other data keys.
		$this->assertArrayHasKey( 'post_author', $result, 'Should preserve post_author' );
		$this->assertSame( 123, $result['post_author'], 'Should preserve post_author value' );
		$this->assertArrayHasKey( 'post_date', $result, 'Should preserve post_date' );
		$this->assertSame( '2024-01-15T10:30:00Z', $result['post_date'], 'Should preserve post_date value' );
		$this->assertArrayHasKey( 'post_excerpt', $result, 'Should preserve post_excerpt' );
		$this->assertArrayHasKey( 'meta_input', $result, 'Should preserve meta_input' );

		// Should only modify post_content.
		$this->assertNotSame( '<p>Test content</p>', $result['post_content'], 'Should modify post_content' );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $result['post_content'], 'Should add block markup' );
	}

	/**
	 * Test filter_import_mastodon_post_data with nested HTML in paragraphs.
	 *
	 * @covers ::filter_import_mastodon_post_data
	 */
	public function test_filter_import_mastodon_post_data_with_nested_html() {
		$data = array(
			'post_content' => '<p>Text with <a href="https://example.com">a link</a> and <strong>bold text</strong></p>',
		);

		$post = array(
			'object' => array(
				'inReplyTo' => null,
			),
		);

		$result = Blocks::filter_import_mastodon_post_data( $data, $post );

		// Should preserve nested HTML.
		$this->assertStringContainsString( '<a href="https://example.com">a link</a>', $result['post_content'], 'Should preserve links' );
		$this->assertStringContainsString( '<strong>bold text</strong>', $result['post_content'], 'Should preserve strong tags' );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $result['post_content'], 'Should add block markup' );
	}

	/**
	 * Test filter_import_mastodon_post_data integration with array-based post data.
	 *
	 * @covers ::filter_import_mastodon_post_data
	 */
	public function test_filter_import_mastodon_post_data_with_complete_activity() {
		$data = array(
			'post_content' => '<p>Complete test</p>',
		);

		// Realistic Mastodon activity structure.
		$post = array(
			'id'        => 'https://mastodon.social/users/example/statuses/123/activity',
			'type'      => 'Create',
			'actor'     => 'https://mastodon.social/users/example',
			'published' => '2024-01-15T10:30:00Z',
			'to'        => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'object'    => array(
				'id'        => 'https://mastodon.social/users/example/statuses/123',
				'type'      => 'Note',
				'content'   => '<p>Complete test</p>',
				'published' => '2024-01-15T10:30:00Z',
				'inReplyTo' => 'https://mastodon.social/@other/456',
			),
		);

		$result = Blocks::filter_import_mastodon_post_data( $data, $post );

		// Should work with complete activity structure.
		$this->assertIsArray( $result, 'Should return array' );
		$this->assertArrayHasKey( 'post_content', $result, 'Should have post_content key' );
		$this->assertStringContainsString( 'wp:activitypub/reply', $result['post_content'], 'Should add reply block' );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $result['post_content'], 'Should add paragraph block' );
	}

	/**
	 * Test the reactions block with v1 deprecated markup (title attribute, no HTML content).
	 *
	 * Block v1 (plugin 1.0.0): Dynamic block with title attribute, self-closing.
	 */
	public function test_render_reactions_block_with_v1_markup() {
		$post_id = $this->get_post_id_with_reactions();

		// v1 with custom title.
		$block_markup = '<!-- wp:activitypub/reactions {"title":"What people think about it on the Fediverse!","postId":' . $post_id . '} /-->';
		$output       = do_blocks( $block_markup );
		$expected     = '<h6 class="wp-block-heading">What people think about it on the Fediverse!</h6>';

		$this->assertStringContainsString( $expected, $output );

		// v1 with default title.
		$block_markup = '<!-- wp:activitypub/reactions {"postId":' . $post_id . '} /-->';
		$output       = do_blocks( $block_markup );
		$expected     = '<h6 class="wp-block-heading">Fediverse Reactions</h6>';

		$this->assertStringContainsString( $expected, $output );
	}

	/**
	 * Test the reactions block with v2 deprecated markup (fragment with separate div).
	 *
	 * Block v2 (plugin 2.0.0): Fragment with InnerBlocks and separate div, no wp-block- prefix.
	 */
	public function test_render_reactions_block_with_v2_markup() {
		$post_id = $this->get_post_id_with_reactions();

		// v2 format: fragment with heading innerBlock and separate div (no wp-block- prefix).
		$block_markup = '<!-- wp:activitypub/reactions {"postId":' . $post_id . '} -->
<!-- wp:heading {"level":6} -->
<h6 class="wp-block-heading">Fediverse reactions</h6>
<!-- /wp:heading -->
<div class="activitypub-reactions-block"></div>
<!-- /wp:activitypub/reactions -->';

		$output = do_blocks( $block_markup );

		// Should render the heading from innerBlocks.
		$this->assertStringContainsString( 'Fediverse reactions', $output );
		// Should have the wrapper with wp-block- prefix (from get_block_wrapper_attributes).
		$this->assertStringContainsString( 'wp-block-activitypub-reactions', $output );
		// Should have reaction content.
		$this->assertStringContainsString( 'activitypub-reactions', $output );
	}

	/**
	 * Test the reactions block with v3 markup (useBlockProps with wp-block- prefix).
	 *
	 * Block v3 (plugin 3.0.0+): Uses useBlockProps.save() with wp-block- prefix class.
	 */
	public function test_render_reactions_block_with_v3_markup() {
		$post_id = $this->get_post_id_with_reactions();

		// v3 format: div with useBlockProps (has wp-block- prefix) wrapping InnerBlocks.
		$block_markup = '<!-- wp:activitypub/reactions {"postId":' . $post_id . '} -->
<div class="wp-block-activitypub-reactions activitypub-reactions-block"><!-- wp:heading {"level":6} -->
<h6 class="wp-block-heading">Fediverse reactions</h6>
<!-- /wp:heading --></div>
<!-- /wp:activitypub/reactions -->';

		$output = do_blocks( $block_markup );

		// Should render the heading from innerBlocks.
		$this->assertStringContainsString( 'Fediverse reactions', $output );
		// Should have the wrapper with wp-block- prefix.
		$this->assertStringContainsString( 'wp-block-activitypub-reactions', $output );
		// Should have reaction content.
		$this->assertStringContainsString( 'activitypub-reactions', $output );
	}

	/**
	 * Test that the reactions block loads the newest 100 reactions, shows the newest avatars and counts all.
	 */
	public function test_render_reactions_block_limits_the_items() {
		$post_id = self::factory()->post->create();

		foreach ( range( 1, 101 ) as $i ) {
			self::factory()->comment->create(
				array(
					'comment_post_ID'      => $post_id,
					'comment_author'       => \sprintf( 'Liker %03d', $i ),
					'comment_author_url'   => 'https://example.com/user',
					'comment_author_email' => '',
					'comment_type'         => 'like',
					'comment_approved'     => 1,
					'comment_date_gmt'     => \gmdate( 'Y-m-d H:i:s', 1700000000 + $i ),
				)
			);
		}

		$output = do_blocks( '<!-- wp:activitypub/reactions {"postId":' . $post_id . ',"displayStyle":"facepile"} /-->' );
		$state  = \wp_interactivity_state( 'activitypub/reactions' );

		$this->assertCount( 100, $state['reactions'][ $post_id ]['like']['items'] );
		$this->assertSame( 101, $state['reactions'][ $post_id ]['like']['count'] );
		$this->assertStringContainsString( '101 likes', $output );
		$this->assertStringContainsString( 'alt="Liker 101"', $output );
		$this->assertStringContainsString( 'alt="Liker 082"', $output );
		$this->assertStringNotContainsString( 'alt="Liker 081"', $output );
	}

	/**
	 * Test the reactions block with facepile style shows avatars.
	 */
	public function test_render_reactions_block_facepile_style_shows_avatars() {
		$post_id = $this->get_post_id_with_reactions();

		$block_markup = '<!-- wp:activitypub/reactions {"postId":' . $post_id . ',"className":"is-style-facepile","displayStyle":"facepile"} /-->';
		$output       = do_blocks( $block_markup );

		$this->assertStringContainsString( 'is-style-facepile', $output );
		$this->assertStringContainsString( 'reaction-avatars', $output );
	}

	/**
	 * Test the reactions block with compact style hides avatars.
	 */
	public function test_render_reactions_block_compact_style_hides_avatars() {
		$post_id = $this->get_post_id_with_reactions();

		$block_markup = '<!-- wp:activitypub/reactions {"postId":' . $post_id . ',"className":"is-style-compact","displayStyle":"compact"} /-->';
		$output       = do_blocks( $block_markup );

		$this->assertStringContainsString( 'is-style-compact', $output );
		$this->assertStringNotContainsString( 'reaction-avatars', $output );
	}

	/**
	 * Test the reactions block defaults to facepile when avatars are enabled.
	 */
	public function test_render_reactions_block_defaults_to_facepile_with_avatars_enabled() {
		\update_option( 'show_avatars', true );

		$post_id = $this->get_post_id_with_reactions();

		// Block without explicit style class.
		$block_markup = '<!-- wp:activitypub/reactions {"postId":' . $post_id . '} /-->';
		$output       = do_blocks( $block_markup );

		$this->assertStringContainsString( 'is-style-facepile', $output );
		$this->assertStringContainsString( 'reaction-avatars', $output );
	}

	/**
	 * Test the reactions block defaults to compact when avatars are disabled.
	 */
	public function test_render_reactions_block_defaults_to_compact_with_avatars_disabled() {
		\update_option( 'show_avatars', false );

		$post_id = $this->get_post_id_with_reactions();

		// Block without explicit style class.
		$block_markup = '<!-- wp:activitypub/reactions {"postId":' . $post_id . '} /-->';
		$output       = do_blocks( $block_markup );

		$this->assertStringContainsString( 'is-style-compact', $output );
		$this->assertStringNotContainsString( 'reaction-avatars', $output );

		// Restore default.
		\update_option( 'show_avatars', true );
	}

	/**
	 * Test the reactions block hides avatars of an explicit facepile when avatars are disabled.
	 */
	public function test_render_reactions_block_facepile_hides_avatars_when_disabled() {
		\update_option( 'show_avatars', false );

		$post_id = $this->get_post_id_with_reactions();

		$block_markup = '<!-- wp:activitypub/reactions {"postId":' . $post_id . ',"className":"is-style-facepile","displayStyle":"facepile"} /-->';
		$output       = do_blocks( $block_markup );

		$this->assertStringContainsString( 'is-style-facepile', $output );
		$this->assertStringNotContainsString( 'reaction-avatars', $output );

		// Restore default.
		\update_option( 'show_avatars', true );
	}

	/**
	 * Test the reactions block with no reactions returns empty comment.
	 */
	public function test_render_reactions_block_with_no_reactions() {
		$post_id = self::factory()->post->create();

		$block_markup = '<!-- wp:activitypub/reactions {"postId":' . $post_id . '} /-->';
		$output       = do_blocks( $block_markup );

		$this->assertStringContainsString( '<!-- Reactions block: No reactions found. -->', $output );
	}

	/**
	 * Test the reactions block with counts style shows plain links with counts.
	 */
	public function test_render_reactions_block_counts_style() {
		$post_id = $this->get_post_id_with_reactions();
		self::factory()->comment->create_post_comments( $post_id, 2 );

		// Numbers instead of labels.
		$block_markup = '<!-- wp:activitypub/reactions {"postId":' . $post_id . ',"className":"is-style-counts","showLabels":false} /-->';
		$output       = do_blocks( $block_markup );

		$this->assertStringContainsString( 'href="' . \esc_url( \get_comments_link( $post_id ) ) . '" aria-label="2 Comments"', $output );
		$this->assertStringContainsString( 'href="' . \esc_url( \get_permalink( $post_id ) ) . '" aria-label="1 like"', $output );
		$this->assertStringContainsString( '<span class="reaction-count__text">2</span>', $output );
		$this->assertSame( 2, \substr_count( $output, '<svg ' ) );
		$this->assertStringNotContainsString( 'repost', $output );
		$this->assertStringNotContainsString( 'data-wp-interactive', $output );
		$this->assertStringNotContainsString( 'wp-block-heading', $output );

		// Labels by default.
		$block_markup = '<!-- wp:activitypub/reactions {"postId":' . $post_id . ',"className":"is-style-counts"} /-->';
		$output       = do_blocks( $block_markup );

		$this->assertStringContainsString( '<span class="reaction-count__text">2 Comments</span>', $output );
		$this->assertStringContainsString( '<span class="reaction-count__text">1 like</span>', $output );
	}

	/**
	 * Test the reactions block with counts style shows the comment count only while comments are open.
	 */
	public function test_render_reactions_block_counts_style_without_reactions() {
		$post_id      = self::factory()->post->create( array( 'comment_status' => 'open' ) );
		$block_markup = '<!-- wp:activitypub/reactions {"postId":' . $post_id . ',"className":"is-style-counts"} /-->';

		$output = do_blocks( $block_markup );
		$this->assertStringContainsString( 'aria-label="No Comments"', $output );
		$this->assertSame( 1, \substr_count( $output, 'class="reaction-count"' ) );

		\wp_update_post(
			array(
				'ID'             => $post_id,
				'comment_status' => 'closed',
			)
		);
		$this->assertStringContainsString( '<!-- Reactions block: No reactions found. -->', do_blocks( $block_markup ) );
	}

	/**
	 * Test the reactions block shows a placeholder for reaction types without an action.
	 */
	public function test_render_reactions_block_placeholder_for_types_without_action() {
		global $activitypub_comment_types;
		$registered = $activitypub_comment_types;

		try {
			$post_id = $this->get_post_id_with_reactions();
			$this->add_mention( $post_id );

			$with_actions    = do_blocks( '<!-- wp:activitypub/reactions {"postId":' . $post_id . ',"showActions":true} /-->' );
			$without_actions = do_blocks( '<!-- wp:activitypub/reactions {"postId":' . $post_id . '} /-->' );

			// A type without a singular label gets no empty placeholder.
			$activitypub_comment_types['mention']['singular'] = '';

			$without_label = do_blocks( '<!-- wp:activitypub/reactions {"postId":' . $post_id . ',"showActions":true} /-->' );
		} finally {
			$activitypub_comment_types = $registered;
		}

		$this->assertStringContainsString( '<span class="reaction-action-placeholder" aria-hidden="true">Mention</span>', $with_actions );
		$this->assertStringContainsString( 'data-intent="like"', $with_actions );
		$this->assertStringNotContainsString( 'reaction-action-placeholder', $without_label );

		// Without actions there is no placeholder.
		$this->assertStringNotContainsString( 'reaction-action-placeholder', $without_actions );
	}

	/**
	 * Test that every button that starts a Fediverse action is marked as a web action.
	 */
	public function test_action_buttons_are_web_actions() {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );
		$post_id = $this->get_post_id_with_reactions();

		$follow = new \WP_HTML_Tag_Processor( do_blocks( '<!-- wp:activitypub/follow-me {"selectedUser":"' . $user_id . '"} /-->' ) );
		$this->assertTrue( $follow->next_tag( 'indie-action' ) );
		$this->assertSame( 'follow', $follow->get_attribute( 'do' ) );
		$this->assertSame( Actors::get_by_id( $user_id )->get_url(), $follow->get_attribute( 'with' ) );
		$this->assertTrue( $follow->next_tag() && $follow->has_class( 'wp-block-button' ), 'The web action wraps the button.' );

		// The post has a like, so its button is in the row of the likes and the others are in the row of buttons.
		$reactions = do_blocks( '<!-- wp:activitypub/reactions {"postId":' . $post_id . ',"showActions":true} /-->' );
		$tags      = new \WP_HTML_Tag_Processor( $reactions );
		$verbs     = array();
		while ( $tags->next_tag( 'indie-action' ) ) {
			$verbs[] = $tags->get_attribute( 'do' );
			$this->assertSame( get_post_id( $post_id ), $tags->get_attribute( 'with' ) );
		}

		$this->assertSame( array( 'like', 'repost', 'repost' ), $verbs, 'Repost and quote are both a repost.' );
		$this->assertSame( \substr_count( $reactions, 'data-intent=' ), \count( $verbs ), 'Every action button is a web action.' );
	}

	/**
	 * Register a mention comment type and add a mention to a post.
	 *
	 * @param int $post_id Post ID.
	 */
	private function add_mention( $post_id ) {
		register_comment_type(
			'mention',
			array(
				'label'        => 'Mentions',
				'singular'     => 'Mention',
				'count_single' => '%d mention',
				'count_plural' => '%d mentions',
			)
		);

		self::factory()->comment->create(
			array(
				'comment_post_ID'    => $post_id,
				'comment_type'       => 'mention',
				'comment_approved'   => 1,
				'comment_author'     => 'Jane',
				'comment_author_url' => 'https://example.org/jane',
			)
		);
	}

	/**
	 * Get a post ID with reactions.
	 *
	 * @return int Post ID.
	 */
	private function get_post_id_with_reactions() {
		$post_id = self::factory()->post->create();

		$activity = array(
			'type'   => 'Like',
			'actor'  => 'https://example.com/users/test',
			'object' => get_permalink( $post_id ),
			'id'     => 'https://example.com/activities/like/123',
		);

		// Mock actor metadata.
		$mock_actor_metadata = function () {
			return array(
				'name'              => 'Test User',
				'preferredUsername' => 'test',
				'id'                => 'https://example.com/users/test',
				'url'               => 'https://example.com/@test',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $mock_actor_metadata );

		$approve_comment = function () {
			return '1';
		};
		\add_filter( 'pre_comment_approved', $approve_comment );

		Interactions::add_reaction( $activity );

		// Clean up.
		remove_filter( 'pre_get_remote_metadata_by_actor', $mock_actor_metadata );
		remove_filter( 'pre_comment_approved', $approve_comment );

		return $post_id;
	}

	/**
	 * Filter pleroma object.
	 *
	 * @param array|string|null $response The response.
	 * @param array|string|null $url      The Object URL.
	 * @return string[]
	 */
	public function filter_pleroma_object( $response, $url ) {
		if ( 'https://devs.live/notice/AQ8N0Xl57y8bUQAb6e' === $url ) {
			$response = array(
				'type'         => 'Note',
				'attributedTo' => 'https://devs.live/users/tester',
				'content'      => 'Cake day it is',
			);
		}
		if ( 'https://devs.live/users/tester' === $url ) {
			$response = array(
				'id'                => 'https://devs.live/users/tester',
				'type'              => 'Person',
				'preferredUsername' => 'tester',
				'url'               => 'https://devs.live/users/tester',
				'webfinger'         => 'acct:tester@devs.live',
			);
		}

		return $response;
	}

	/**
	 * Test Extra Fields block rendering with blog user.
	 *
	 * @covers ::get_user_id
	 * @covers \Activitypub\Collection\Extra_Fields::get_actor_fields
	 * @covers \Activitypub\Collection\Extra_Fields::get_formatted_content
	 */
	public function test_render_extra_fields_block_with_blog_user() {
		$block_markup = '<!-- wp:activitypub/extra-fields {"selectedUser":"blog"} /-->';
		$output       = do_blocks( $block_markup );

		$this->assertStringContainsString( 'activitypub-extra-fields-block-wrapper', $output );
		$this->assertStringContainsString( 'Blog Website', $output );
		$this->assertStringContainsString( 'blog.example.com', $output );
	}

	/**
	 * Test Extra Fields block rendering with specific user ID.
	 *
	 * @covers ::get_user_id
	 * @covers \Activitypub\Collection\Extra_Fields::get_actor_fields
	 * @covers \Activitypub\Collection\Extra_Fields::get_formatted_content
	 */
	public function test_render_extra_fields_block_with_specific_user() {
		$block_markup = sprintf(
			'<!-- wp:activitypub/extra-fields {"selectedUser":"%d"} /-->',
			self::$extra_fields_user_id
		);
		$output       = do_blocks( $block_markup );

		$this->assertStringContainsString( 'Website', $output );
		$this->assertStringContainsString( 'example.com', $output );
		$this->assertStringContainsString( 'Location', $output );
		$this->assertStringContainsString( 'San Francisco, CA', $output );
		$this->assertStringContainsString( 'Pronouns', $output );
		$this->assertStringContainsString( 'they/them', $output );
	}

	/**
	 * Test Extra Fields block maxFields attribute limits output.
	 *
	 * @covers ::get_user_id
	 * @covers \Activitypub\Collection\Extra_Fields::get_actor_fields
	 */
	public function test_render_extra_fields_block_with_max_fields() {
		$block_markup = sprintf(
			'<!-- wp:activitypub/extra-fields {"selectedUser":"%d","maxFields":2} /-->',
			self::$extra_fields_user_id
		);
		$output       = do_blocks( $block_markup );

		// Should contain first two fields.
		$this->assertStringContainsString( 'Website', $output );
		$this->assertStringContainsString( 'Location', $output );

		// Should not contain third field.
		$this->assertStringNotContainsString( 'Pronouns', $output );
		$this->assertStringNotContainsString( 'they/them', $output );
	}

	/**
	 * Test Extra Fields block with no extra fields returns empty.
	 *
	 * @covers ::get_user_id
	 * @covers \Activitypub\Collection\Extra_Fields::get_actor_fields
	 */
	public function test_render_extra_fields_block_with_no_fields() {
		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'empty_user',
				'user_email' => 'empty@example.com',
			)
		);

		// Prevent default extra fields from being created.
		$prevent_extra_fields = function ( $fields, $uid ) use ( $user_id ) {
			if ( $uid === $user_id ) {
				return array();
			}
			return $fields;
		};
		add_filter( 'activitypub_get_actor_extra_fields', $prevent_extra_fields, 10, 2 );

		$block_markup = sprintf(
			'<!-- wp:activitypub/extra-fields {"selectedUser":"%d"} /-->',
			$user_id
		);
		$output       = do_blocks( $block_markup );

		$this->assertEmpty( $output );

		remove_filter( 'activitypub_get_actor_extra_fields', $prevent_extra_fields );
	}

	/**
	 * Test Extra Fields block with cards style and background color.
	 *
	 * @covers ::get_user_id
	 * @covers \Activitypub\Collection\Extra_Fields::get_actor_fields
	 */
	public function test_render_extra_fields_block_with_cards_style() {
		$block_markup = sprintf(
			'<!-- wp:activitypub/extra-fields {"selectedUser":"%d","className":"is-style-cards","backgroundColor":"primary"} /-->',
			self::$extra_fields_user_id
		);
		$output       = do_blocks( $block_markup );

		$this->assertStringContainsString( 'is-style-cards', $output );
		$this->assertStringContainsString( 'var(--wp--preset--color--primary)', $output );
	}

	/**
	 * Test the reply block with embedPost uses proper width for same-site embeds.
	 *
	 * When rendering same-site embeds, WordPress Core's get_oembed_response_data()
	 * clamps width to min=200 if no width is provided. This test verifies that
	 * render_reply_block() passes an explicit width to wp_oembed_get() to avoid
	 * the 200x200 minimum dimension issue.
	 *
	 * @covers ::render_reply_block
	 */
	public function test_render_reply_block_embed_uses_proper_width() {
		// Create a post to embed.
		$post_id  = self::factory()->post->create(
			array(
				'post_title'   => 'Test Embed Post',
				'post_content' => 'Test content for embedding.',
				'post_status'  => 'publish',
			)
		);
		$post_url = get_permalink( $post_id );

		// Track the width passed to wp_oembed_get via the pre_oembed_result filter.
		$captured_width = null;
		$capture_width  = function ( $result, $url, $args ) use ( &$captured_width, $post_url ) {
			if ( false !== strpos( $url, $post_url ) || false !== strpos( $post_url, $url ) ) {
				$captured_width = isset( $args['width'] ) ? $args['width'] : null;
			}
			// Return a mock embed to avoid actual HTTP request.
			return '<iframe src="' . esc_url( $url ) . '" width="600" height="338"></iframe>';
		};

		add_filter( 'pre_oembed_result', $capture_width, 5, 3 ); // Priority 5 to run before wp_filter_pre_oembed_result.

		$block_markup = sprintf(
			'<!-- wp:activitypub/reply {"url":"%s","embedPost":true} /-->',
			esc_url( $post_url )
		);

		do_blocks( $block_markup );

		remove_filter( 'pre_oembed_result', $capture_width, 5 );

		// Width should be set (not null) and should be a reasonable value (not 0).
		$this->assertNotNull( $captured_width, 'Width should be passed to wp_oembed_get()' );
		$this->assertGreaterThan( 200, $captured_width, 'Width should be greater than the 200px minimum to avoid squished embeds' );
	}

	/**
	 * Test the reply block embed respects content_width global when set.
	 *
	 * @covers ::render_reply_block
	 */
	public function test_render_reply_block_embed_respects_content_width() {
		// Set a custom content_width.
		$original_content_width   = isset( $GLOBALS['content_width'] ) ? $GLOBALS['content_width'] : null;
		$GLOBALS['content_width'] = 800;

		// Create a post to embed.
		$post_id  = self::factory()->post->create(
			array(
				'post_title'   => 'Test Content Width Post',
				'post_content' => 'Test content.',
				'post_status'  => 'publish',
			)
		);
		$post_url = get_permalink( $post_id );

		// Track the width passed to wp_oembed_get.
		$captured_width = null;
		$capture_width  = function ( $result, $url, $args ) use ( &$captured_width, $post_url ) {
			if ( false !== strpos( $url, $post_url ) || false !== strpos( $post_url, $url ) ) {
				$captured_width = isset( $args['width'] ) ? $args['width'] : null;
			}
			return '<iframe src="' . esc_url( $url ) . '" width="800" height="450"></iframe>';
		};

		add_filter( 'pre_oembed_result', $capture_width, 5, 3 );

		$block_markup = sprintf(
			'<!-- wp:activitypub/reply {"url":"%s","embedPost":true} /-->',
			esc_url( $post_url )
		);

		do_blocks( $block_markup );

		remove_filter( 'pre_oembed_result', $capture_width, 5 );

		// Restore original content_width.
		if ( null === $original_content_width ) {
			unset( $GLOBALS['content_width'] );
		} else {
			$GLOBALS['content_width'] = $original_content_width;
		}

		// Width should match the content_width we set.
		$this->assertSame( 800, $captured_width, 'Width should use $content_width when available' );
	}

	/**
	 * Data provider for convert_from_html tests.
	 *
	 * @return array[] Each entry: [ html, expected_output ].
	 */
	public function data_convert_from_html() {
		return array(
			'empty string'        => array(
				'',
				'',
			),
			'single paragraph'    => array(
				'<p>Hello world</p>',
				'<!-- wp:paragraph --><p>Hello world</p><!-- /wp:paragraph -->',
			),
			'two paragraphs'      => array(
				'<p>First</p><p>Second</p>',
				'<!-- wp:paragraph --><p>First</p><!-- /wp:paragraph -->'
				. '<!-- wp:paragraph --><p>Second</p><!-- /wp:paragraph -->',
			),
			'heading h1'          => array(
				'<h1>Title</h1>',
				'<!-- wp:heading --><h1>Title</h1><!-- /wp:heading -->',
			),
			'heading h3'          => array(
				'<h3>Subtitle</h3>',
				'<!-- wp:heading --><h3>Subtitle</h3><!-- /wp:heading -->',
			),
			'unordered list'      => array(
				'<ul><li>One</li><li>Two</li></ul>',
				'<!-- wp:list --><ul><li>One</li><li>Two</li></ul><!-- /wp:list -->',
			),
			'ordered list'        => array(
				'<ol><li>First</li><li>Second</li></ol>',
				'<!-- wp:list {"ordered":true} --><ol><li>First</li><li>Second</li></ol><!-- /wp:list -->',
			),
			'blockquote'          => array(
				'<blockquote><p>A quote</p></blockquote>',
				'<!-- wp:quote --><blockquote><p>A quote</p></blockquote><!-- /wp:quote -->',
			),
			'separator'           => array(
				'<hr>',
				'<!-- wp:separator --><hr><!-- /wp:separator -->',
			),
			'image'               => array(
				'<img src="https://example.com/photo.jpg" alt="A photo">',
				'<!-- wp:image --><img src="https://example.com/photo.jpg" alt="A photo"><!-- /wp:image -->',
			),
			'figure with caption' => array(
				'<figure><img src="https://example.com/photo.jpg"><figcaption>Caption</figcaption></figure>',
				'<!-- wp:image --><figure><img src="https://example.com/photo.jpg"><figcaption>Caption</figcaption></figure><!-- /wp:image -->',
			),
			'inline in paragraph' => array(
				'<p>Visit <a href="https://example.com">my site</a> and <strong>enjoy</strong></p>',
				'<!-- wp:paragraph --><p>Visit <a href="https://example.com">my site</a> and <strong>enjoy</strong></p><!-- /wp:paragraph -->',
			),
			'skips br'            => array(
				'<p>Hello</p><br><p>World</p>',
				'<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->'
				. '<!-- wp:paragraph --><p>World</p><!-- /wp:paragraph -->',
			),
			'nested list'         => array(
				'<ul><li>Parent<ul><li>Child</li></ul></li></ul>',
				'<!-- wp:list --><ul><li>Parent<ul><li>Child</li></ul></li></ul><!-- /wp:list -->',
			),
			'bare inline span'    => array(
				'<span>Some text</span>',
				'<!-- wp:paragraph --><span>Some text</span><!-- /wp:paragraph -->',
			),
			'unknown tag'         => array(
				'<div>Custom content</div>',
				'<!-- wp:html --><div>Custom content</div><!-- /wp:html -->',
			),
			'mixed content'       => array(
				'<h2>Title</h2><p>Text</p><ul><li>Item</li></ul><hr><blockquote><p>Quote</p></blockquote>',
				'<!-- wp:heading --><h2>Title</h2><!-- /wp:heading -->'
				. '<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->'
				. '<!-- wp:list --><ul><li>Item</li></ul><!-- /wp:list -->'
				. '<!-- wp:separator --><hr><!-- /wp:separator -->'
				. '<!-- wp:quote --><blockquote><p>Quote</p></blockquote><!-- /wp:quote -->',
			),
		);
	}

	/**
	 * Test convert_from_html.
	 *
	 * @dataProvider data_convert_from_html
	 * @covers ::convert_from_html
	 *
	 * @param string $html     The input HTML.
	 * @param string $expected The expected block markup.
	 */
	public function test_convert_from_html( $html, $expected ) {
		$this->assertSame( $expected, Blocks::convert_from_html( $html ) );
	}

	/**
	 * Test Extra Fields block preserves HTML in field content.
	 *
	 * @covers ::get_user_id
	 * @covers \Activitypub\Collection\Extra_Fields::get_actor_fields
	 * @covers \Activitypub\Collection\Extra_Fields::get_formatted_content
	 */
	public function test_render_extra_fields_block_preserves_html() {
		self::factory()->post->create(
			array(
				'post_type'    => Extra_Fields::USER_POST_TYPE,
				'post_title'   => 'Rich Content',
				'post_content' => '<!-- wp:paragraph --><p>Visit <strong>my site</strong> at <a href="https://test.com">test.com</a></p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
				'post_author'  => self::$extra_fields_user_id,
				'menu_order'   => 40,
			)
		);

		$block_markup = sprintf(
			'<!-- wp:activitypub/extra-fields {"selectedUser":"%d"} /-->',
			self::$extra_fields_user_id
		);
		$output       = do_blocks( $block_markup );

		$this->assertStringContainsString( '<strong>my site</strong>', $output );
		$this->assertStringContainsString( '<a href="https://test.com"', $output );
	}

	/**
	 * Test add_stats_image_attachment adds image for stats block.
	 *
	 * @covers ::add_stats_image_attachment
	 */
	public function test_add_stats_image_attachment() {
		if ( ! \Activitypub\Cache\Stats_Image::is_available() ) {
			$this->markTestSkipped( 'GD library is not available.' );
		}

		// Seed stats so get_url() can generate the image.
		\update_option(
			'activitypub_stats_0_2025_annual',
			array(
				'posts_count'          => 10,
				'followers_start'      => 0,
				'followers_end'        => 5,
				'followers_net_change' => 5,
				'most_active_month'    => 1,
				'top_multiplicator'    => null,
				'top_posts'            => array(),
				'compiled_at'          => \gmdate( 'Y-m-d H:i:s' ),
				'like_count'           => 5,
				'repost_count'         => 2,
				'comment_count'        => 1,
				'quote_count'          => 0,
			),
			false
		);

		$post = self::factory()->post->create_and_get(
			array(
				'post_content' => '<!-- wp:activitypub/stats {"selectedUser":"blog","year":2025} /-->',
				'post_status'  => 'publish',
			)
		);

		$attachments = Blocks::add_stats_image_attachment( array(), $post );

		$this->assertCount( 1, $attachments );
		$this->assertSame( 'Image', $attachments[0]['type'] );
		$this->assertStringContainsString( 'stats', $attachments[0]['url'] );
		$this->assertStringContainsString( '2025', $attachments[0]['name'] );
	}

	/**
	 * Test add_stats_image_attachment with no stats block.
	 *
	 * @covers ::add_stats_image_attachment
	 */
	public function test_add_stats_image_attachment_no_block() {
		$post = self::factory()->post->create_and_get(
			array(
				'post_content' => '<!-- wp:paragraph --><p>Hello world</p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
			)
		);

		$attachments = Blocks::add_stats_image_attachment( array(), $post );

		$this->assertCount( 0, $attachments );
	}

	/**
	 * Test add_stats_image_attachment preserves existing attachments.
	 *
	 * @covers ::add_stats_image_attachment
	 */
	public function test_add_stats_image_attachment_preserves_existing() {
		if ( ! \Activitypub\Cache\Stats_Image::is_available() ) {
			$this->markTestSkipped( 'GD library is not available.' );
		}

		// Seed stats.
		\update_option(
			'activitypub_stats_0_2025_annual',
			array(
				'posts_count'          => 10,
				'followers_start'      => 0,
				'followers_end'        => 5,
				'followers_net_change' => 5,
				'most_active_month'    => 1,
				'top_multiplicator'    => null,
				'top_posts'            => array(),
				'compiled_at'          => \gmdate( 'Y-m-d H:i:s' ),
				'like_count'           => 5,
				'repost_count'         => 2,
				'comment_count'        => 1,
				'quote_count'          => 0,
			),
			false
		);

		$post = self::factory()->post->create_and_get(
			array(
				'post_content' => '<!-- wp:activitypub/stats {"selectedUser":"blog","year":2025} /-->',
				'post_status'  => 'publish',
			)
		);

		$existing = array(
			array(
				'type' => 'Image',
				'url'  => 'https://example.com/photo.jpg',
			),
		);

		$attachments = Blocks::add_stats_image_attachment( $existing, $post );

		$this->assertCount( 2, $attachments );
		$this->assertSame( 'https://example.com/photo.jpg', $attachments[0]['url'] );
		$this->assertStringContainsString( 'stats', $attachments[1]['url'] );
	}

	/**
	 * Test add_stats_image_attachment with user ID.
	 *
	 * @covers ::add_stats_image_attachment
	 */
	public function test_add_stats_image_attachment_with_user_id() {
		if ( ! \Activitypub\Cache\Stats_Image::is_available() ) {
			$this->markTestSkipped( 'GD library is not available.' );
		}

		// Seed stats for user 1.
		\update_option(
			'activitypub_stats_1_2024_annual',
			array(
				'posts_count'          => 10,
				'followers_start'      => 0,
				'followers_end'        => 5,
				'followers_net_change' => 5,
				'most_active_month'    => 1,
				'top_multiplicator'    => null,
				'top_posts'            => array(),
				'compiled_at'          => \gmdate( 'Y-m-d H:i:s' ),
				'like_count'           => 5,
				'repost_count'         => 2,
				'comment_count'        => 1,
				'quote_count'          => 0,
			),
			false
		);

		$post = self::factory()->post->create_and_get(
			array(
				'post_content' => '<!-- wp:activitypub/stats {"selectedUser":"1","year":2024} /-->',
				'post_status'  => 'publish',
			)
		);

		$attachments = Blocks::add_stats_image_attachment( array(), $post );

		$this->assertCount( 1, $attachments );
		$this->assertStringContainsString( 'stats', $attachments[0]['url'] );
		$this->assertStringContainsString( '2024', $attachments[0]['name'] );
	}

	/**
	 * Test Stats_Image::get_url generates valid URL.
	 *
	 * @covers \Activitypub\Cache\Stats_Image::get_url
	 */
	public function test_get_stats_image_url() {
		$url = \Activitypub\Cache\Stats_Image::get_url( 0, 2025 );

		if ( \is_wp_error( $url ) ) {
			// GD not available; fall back to REST endpoint URL.
			$url = \get_rest_url( null, ACTIVITYPUB_REST_NAMESPACE . '/stats/image/0/2025' );
		}

		// URL contains the stats path (either cached file or REST endpoint).
		$this->assertStringContainsString( 'stats', $url );
		$this->assertStringContainsString( '2025', $url );
	}

	/**
	 * Test Stats_Image::get_url works with plain permalinks.
	 *
	 * @covers \Activitypub\Cache\Stats_Image::get_url
	 */
	public function test_get_stats_image_url_plain_permalinks() {
		$original = \get_option( 'permalink_structure' );
		\update_option( 'permalink_structure', '' );

		$url = \Activitypub\Cache\Stats_Image::get_url( 1, 2024 );

		if ( \is_wp_error( $url ) ) {
			// GD not available; fall back to REST endpoint URL.
			$url = \get_rest_url( null, ACTIVITYPUB_REST_NAMESPACE . '/stats/image/1/2024' );
		}

		$this->assertStringContainsString( 'stats', $url );
		$this->assertStringContainsString( '2024', $url );

		\update_option( 'permalink_structure', $original );
	}

	/**
	 * Admin main queries must not attach the reply-exclusion filter, even when ?filter=posts is set.
	 *
	 * @covers ::filter_query_loop_vars
	 */
	public function test_filter_query_loop_vars_does_not_touch_admin_queries() {
		\remove_filter( 'posts_where', array( Blocks::class, 'exclude_replies_where' ) );

		// Land on the frontend so $GLOBALS['wp_query'] is a real main query.
		$this->go_to( \home_url( '/' ) );
		\remove_filter( 'posts_where', array( Blocks::class, 'exclude_replies_where' ) );

		$_GET['filter'] = 'posts';
		\set_current_screen( 'edit-post' );
		$this->assertTrue( \is_admin(), 'Precondition: set_current_screen must make is_admin() true.' );

		Blocks::filter_query_loop_vars( $GLOBALS['wp_query'] );

		$attached = false !== \has_filter( 'posts_where', array( Blocks::class, 'exclude_replies_where' ) );

		unset( $_GET['filter'] );
		\remove_filter( 'posts_where', array( Blocks::class, 'exclude_replies_where' ) );
		\set_current_screen( 'front' );

		$this->assertFalse( $attached, 'Admin queries must never attach the posts_where exclusion filter.' );
	}

	/**
	 * Feed queries must not attach the reply-exclusion filter.
	 *
	 * @covers ::filter_query_loop_vars
	 */
	public function test_filter_query_loop_vars_does_not_touch_feed_queries() {
		\remove_filter( 'posts_where', array( Blocks::class, 'exclude_replies_where' ) );

		$this->go_to( \home_url( '/?feed=rss2' ) );
		\remove_filter( 'posts_where', array( Blocks::class, 'exclude_replies_where' ) );

		$_GET['filter'] = 'posts';

		$this->assertTrue( $GLOBALS['wp_query']->is_feed(), 'Precondition: the main query must be a feed query.' );

		Blocks::filter_query_loop_vars( $GLOBALS['wp_query'] );

		$attached = false !== \has_filter( 'posts_where', array( Blocks::class, 'exclude_replies_where' ) );

		unset( $_GET['filter'] );
		\remove_filter( 'posts_where', array( Blocks::class, 'exclude_replies_where' ) );

		$this->assertFalse( $attached, 'Feed queries must never attach the posts_where exclusion filter.' );
	}

	/**
	 * Frontend main queries must not attach the exclusion filter without an explicit ?filter=posts opt-in.
	 *
	 * @covers ::filter_query_loop_vars
	 */
	public function test_filter_query_loop_vars_skips_without_explicit_filter_param() {
		\remove_filter( 'posts_where', array( Blocks::class, 'exclude_replies_where' ) );

		$this->go_to( \home_url( '/' ) );
		\remove_filter( 'posts_where', array( Blocks::class, 'exclude_replies_where' ) );

		unset( $_GET['filter'] );
		Blocks::filter_query_loop_vars( $GLOBALS['wp_query'] );
		$attached_default = false !== \has_filter( 'posts_where', array( Blocks::class, 'exclude_replies_where' ) );
		\remove_filter( 'posts_where', array( Blocks::class, 'exclude_replies_where' ) );

		$_GET['filter'] = 'posts-and-replies';
		Blocks::filter_query_loop_vars( $GLOBALS['wp_query'] );
		$attached_all = false !== \has_filter( 'posts_where', array( Blocks::class, 'exclude_replies_where' ) );

		unset( $_GET['filter'] );
		\remove_filter( 'posts_where', array( Blocks::class, 'exclude_replies_where' ) );

		$this->assertFalse( $attached_default, 'Without ?filter the exclusion filter must not be attached.' );
		$this->assertFalse( $attached_all, 'With ?filter=posts-and-replies the exclusion filter must not be attached.' );
	}

	/**
	 * An explicit ?filter=posts opt-in attaches the filter and hides reply-block posts.
	 *
	 * @covers ::filter_query_loop_vars
	 * @covers ::exclude_replies_where
	 */
	public function test_filter_query_loop_vars_applies_on_explicit_posts_filter() {
		$reply_post = self::factory()->post->create(
			array(
				'post_title'   => 'Reply post',
				'post_content' => '<!-- wp:activitypub/reply {"url":"https://example.com/c"} /-->',
				'post_status'  => 'publish',
			)
		);
		$plain_post = self::factory()->post->create(
			array(
				'post_title'   => 'Plain post',
				'post_content' => '<!-- wp:paragraph --><p>Hi.</p><!-- /wp:paragraph -->',
				'post_status'  => 'publish',
			)
		);

		$this->go_to( \home_url( '/?filter=posts' ) );

		$ids = \wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' );

		\remove_filter( 'posts_where', array( Blocks::class, 'exclude_replies_where' ) );
		\wp_delete_post( $reply_post, true );
		\wp_delete_post( $plain_post, true );

		$this->assertContains( $plain_post, $ids, 'Plain posts must stay visible under ?filter=posts.' );
		$this->assertNotContains( $reply_post, $ids, 'Reply-block posts must be hidden under ?filter=posts.' );
	}

	/**
	 * The embed URL is escaped so it can't inject markup as the link text.
	 *
	 * @covers ::revert_embed_links
	 */
	public function test_revert_embed_links_escapes_url() {
		$block  = array( 'attrs' => array( 'url' => 'https://example.com/<script>alert(1)</script>' ) );
		$output = Blocks::revert_embed_links( '', $block );

		$this->assertStringNotContainsString( '<script>', $output );
	}

	/**
	 * The quote block renders the IndieWeb quotation markup, when a post context is available.
	 *
	 * @covers ::render_quote_block
	 */
	public function test_render_quote_block_markup() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => '<!-- wp:activitypub/quote {"url":"https://remote.example/notes/1","embedPost":false} /-->',
				'post_status'  => 'publish',
			)
		);

		$GLOBALS['post'] = \get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		\setup_postdata( $GLOBALS['post'] );
		$output = \do_blocks( \get_post( $post_id )->post_content );
		\wp_reset_postdata();

		$this->assertStringContainsString( 'activitypub-quote-block', $output );
		$this->assertStringContainsString( 'data-quotation-of="https://remote.example/notes/1"', $output );
		$this->assertStringContainsString( 'activitypub-quote-block u-quotation-of h-cite', $output );
		$this->assertStringContainsString( 'class="u-url"', $output );
		$this->assertStringContainsString( 'href="https://remote.example/notes/1"', $output );
	}

	/**
	 * Without a URL the quote block renders nothing.
	 *
	 * @covers ::render_quote_block
	 */
	public function test_render_quote_block_without_url() {
		$this->assertEmpty( \do_blocks( '<!-- wp:activitypub/quote /-->' ) );
	}

	/**
	 * Without a resolvable post, the site can't check the rejection meta, so it fails closed to a plain link.
	 *
	 * @covers ::render_quote_block
	 */
	public function test_render_quote_block_without_post_context_is_link_only() {
		\wp_reset_postdata();
		unset( $GLOBALS['post'] );

		$stub = function () {
			return '<div class="activitypub-embed">Quoted post</div>';
		};
		\add_filter( 'pre_oembed_result', $stub, 5 );
		$output = \do_blocks( '<!-- wp:activitypub/quote {"url":"https://remote.example/notes/1","embedPost":true} /-->' );
		\remove_filter( 'pre_oembed_result', $stub, 5 );

		$this->assertStringContainsString( 'href="https://remote.example/notes/1"', $output );
		$this->assertStringContainsString( 'activitypub-quote-block', $output );
		$this->assertStringNotContainsString( 'activitypub-embed', $output );
	}

	/**
	 * The block context's postId resolves the post outside the loop, e.g. inside a Query Loop.
	 *
	 * @covers ::render_quote_block
	 */
	public function test_render_quote_block_uses_block_context() {
		\wp_reset_postdata();
		unset( $GLOBALS['post'] );

		$rejected_post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		\update_post_meta( $rejected_post_id, '_activitypub_quote_request', 'https://remote.example/notes/1' );
		\update_post_meta( $rejected_post_id, '_activitypub_quote_rejected', '1' );
		$accepted_post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$parsed_block = \parse_blocks( '<!-- wp:activitypub/quote {"url":"https://remote.example/notes/1","embedPost":true} /-->' )[0];

		$stub = function () {
			return '<div class="activitypub-embed">Quoted post</div>';
		};
		\add_filter( 'pre_oembed_result', $stub, 5 );
		$rejected_output = ( new \WP_Block( $parsed_block, array( 'postId' => $rejected_post_id ) ) )->render();
		$accepted_output = ( new \WP_Block( $parsed_block, array( 'postId' => $accepted_post_id ) ) )->render();
		\remove_filter( 'pre_oembed_result', $stub, 5 );

		$this->assertStringNotContainsString( 'activitypub-embed', $rejected_output );
		$this->assertStringContainsString( 'activitypub-embed', $accepted_output );
	}

	/**
	 * A declined quote keeps the link, and the citation, but drops the card.
	 *
	 * @covers ::render_quote_block
	 */
	public function test_render_quote_block_rejected() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => '<!-- wp:activitypub/quote {"url":"https://remote.example/notes/1","embedPost":true} /-->',
				'post_status'  => 'publish',
			)
		);
		\update_post_meta( $post_id, '_activitypub_quote_request', 'https://remote.example/notes/1' );
		\update_post_meta( $post_id, '_activitypub_quote_rejected', '1' );

		$GLOBALS['post'] = \get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		\setup_postdata( $GLOBALS['post'] );
		$stub = function () {
			return '<div class="activitypub-embed">Quoted post</div>';
		};
		\add_filter( 'pre_oembed_result', $stub, 5 );
		$output = \do_blocks( \get_post( $post_id )->post_content );
		\remove_filter( 'pre_oembed_result', $stub, 5 );
		\wp_reset_postdata();

		$this->assertStringNotContainsString( 'activitypub-embed', $output );
		$this->assertStringContainsString( 'href="https://remote.example/notes/1"', $output );
	}

	/**
	 * In the ActivityPub representation the quote block becomes a plain link.
	 *
	 * @covers ::generate_quote_link
	 */
	public function test_quote_block_becomes_link_in_activitypub_content() {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => '<!-- wp:paragraph --><p>Take.</p><!-- /wp:paragraph -->' . PHP_EOL .
									'<!-- wp:activitypub/quote {"url":"https://remote.example/notes/1","embedPost":true} /-->',
				'post_status'  => 'publish',
			)
		);

		$content = Post::transform( \get_post( $post_id ) )->to_object()->get_content();

		$this->assertStringContainsString( '<a href="https://remote.example/notes/1">', $content );
		$this->assertStringNotContainsString( 'u-quotation-of', $content );
		$this->assertStringNotContainsString( 'wp-embed', $content );
	}

	/**
	 * The editor gets the quote handshake state through the REST field.
	 *
	 * @covers ::register_rest_fields
	 */
	public function test_quote_rest_field() {
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		\update_post_meta( $post_id, '_activitypub_quote_request', 'https://remote.example/notes/1' );
		\update_post_meta( $post_id, '_activitypub_quote_authorization', 'https://remote.example/stamps/1' );

		\do_action( 'rest_api_init' );
		$request = new \WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id );
		$request->set_param( 'context', 'edit' );
		$data = \rest_get_server()->dispatch( $request )->get_data();

		$this->assertSame(
			array(
				'request'       => 'https://remote.example/notes/1',
				'authorization' => 'https://remote.example/stamps/1',
				'rejected'      => false,
			),
			$data['activitypub_quote']
		);
	}

	/**
	 * Test that a post with an emoji block in an attribute renders it as text.
	 *
	 * Blocks::init() turns such blocks back into text before do_blocks() renders them.
	 *
	 * @covers \Activitypub\Emoji::remove_blocks_in_tags
	 */
	public function test_the_content_renders_no_emoji_in_attributes() {
		$block   = '<!-- wp:activitypub/emoji {"url":"https://example.com/emoji/blobcat.png"} -->:blobcat:<!-- /wp:activitypub/emoji -->';
		$content = \apply_filters( 'the_content', '<p><a href="https://example.com/" title="' . $block . '">x</a></p>' );

		$processor = new \WP_HTML_Tag_Processor( $content );
		$this->assertTrue( $processor->next_tag( 'a' ) );
		$this->assertSame( ':blobcat:', $processor->get_attribute( 'title' ) );
		$this->assertFalse( $processor->next_tag( 'img' ) );
	}

	/**
	 * Data provider for the blocks that show content from other servers or the address of the request.
	 *
	 * @return array[]
	 */
	public function remote_block_provider() {
		return array(
			'reply'             => array( 'reply' ),
			'quote'             => array( 'quote' ),
			'emoji'             => array( 'emoji' ),
			'image'             => array( 'image' ),
			'audio'             => array( 'audio' ),
			'video'             => array( 'video' ),
			'stats'             => array( 'stats' ),
			'posts-and-replies' => array( 'posts-and-replies' ),
		);
	}

	/**
	 * Every block of the plugin is decided.
	 *
	 * A block is encoded as a whole, encodes what it prints from other servers itself, or prints
	 * nothing that another server or the request can set. A new block fails until it is on a list.
	 *
	 * @covers \Activitypub\Blocks::init
	 */
	public function test_every_block_handles_shortcode_brackets() {
		$encoded = \array_column( $this->remote_block_provider(), 0 );
		$decided = array(
			// Encode their items and their context themselves.
			'followers',
			'following',
			'reactions',
			// Print the profile of an account of this site only.
			'extra-fields',
			'follow-me',
			// Printed into the reply link of a comment, and only registered when one is shown.
			'remote-reply',
		);
		$checked = 0;

		foreach ( \array_keys( \WP_Block_Type_Registry::get_instance()->get_all_registered() ) as $name ) {
			if ( 0 !== \strpos( $name, 'activitypub/' ) ) {
				continue;
			}

			$slug = \substr( $name, 12 );
			++$checked;

			if ( \in_array( $slug, $encoded, true ) ) {
				$this->assertSame( 20, \has_filter( 'render_block_' . $name, 'Activitypub\encode_shortcode_brackets' ), $name );
			} else {
				$this->assertContains( $slug, $decided, $name );
			}
		}

		$this->assertGreaterThanOrEqual( 12, $checked );
	}

	/**
	 * The name of the top supporter runs no shortcode in the Stats block.
	 *
	 * @covers \Activitypub\Blocks::init
	 */
	public function test_stats_block_runs_no_shortcode() {
		$runs = 0;
		\add_shortcode(
			'activitypub_test_tag',
			static function () use ( &$runs ) {
				++$runs;

				return '';
			}
		);
		Statistics::save_annual_summary(
			Actors::BLOG_USER_ID,
			2025,
			array(
				'posts_count'       => 1,
				'top_multiplicator' => array(
					'name'  => 'Bob [activitypub_test_tag]',
					'url'   => 'https://remote.example/users/bob',
					'count' => 2,
				),
			)
		);

		$output = \apply_filters( 'the_content', '<!-- wp:activitypub/stats {"selectedUser":"blog","year":2025} /-->' );

		\remove_shortcode( 'activitypub_test_tag' );

		$this->assertSame( 0, $runs );
		$this->assertStringContainsString( 'Bob &#091;activitypub_test_tag]', $output );
	}

	/**
	 * Data provider for the places a bracket can have in the address of a request.
	 *
	 * @return array[]
	 */
	public function request_uri_provider() {
		return array(
			'query value' => array( '/?s=[activitypub_test_tag]' ),
			'query key'   => array( '/?[activitypub_test_tag]=1' ),
			'bare query'  => array( '/?[activitypub_test_tag]' ),
			'path'        => array( '/[activitypub_test_tag]/' ),
			'path, query' => array( '/[activitypub_test_tag]/?s=1' ),
			'host'        => array( '//[activitypub_test_tag]/' ),
			'host, query' => array( '//[activitypub_test_tag]/?s=1' ),
			'full URL'    => array( 'http://[activitypub_test_tag]/?s=1' ),
		);
	}

	/**
	 * A bracket in the address of the request runs no shortcode in the Posts and Replies block.
	 *
	 * @covers \Activitypub\Blocks::init
	 *
	 * @dataProvider request_uri_provider
	 *
	 * @param string $uri The address of the request.
	 */
	public function test_posts_and_replies_block_runs_no_shortcode( $uri ) {
		$runs = 0;
		\add_shortcode(
			'activitypub_test_tag',
			static function () use ( &$runs ) {
				++$runs;

				return '';
			}
		);
		$request_uri            = $_SERVER['REQUEST_URI'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Kept as it is, to put it back.
		$_SERVER['REQUEST_URI'] = $uri;

		$output = \apply_filters( 'the_content', '<!-- wp:activitypub/posts-and-replies /-->' );

		$_SERVER['REQUEST_URI'] = $request_uri;
		\remove_shortcode( 'activitypub_test_tag' );

		$this->assertSame( 0, $runs, $output );
	}

	/**
	 * Text from other servers in these blocks does not run local shortcodes.
	 *
	 * Core runs do_shortcode() on the_content after the blocks are rendered. The encoding also
	 * applies to HTML that a callback rebuilds, as the federation callbacks do.
	 *
	 * @dataProvider remote_block_provider
	 * @covers \Activitypub\encode_shortcode_brackets
	 *
	 * @param string $name The block name without the namespace.
	 */
	public function test_remote_text_in_blocks_runs_no_shortcode( $name ) {
		\add_shortcode( 'activitypub_test_tag', '__return_empty_string' );

		$html    = '<figure><img src="https://remote.example/a.png" alt="Photo [activitypub_test_tag]" /><figcaption>[activitypub_test_tag]</figcaption></figure>';
		$rebuild = static function () use ( $html ) {
			return $html;
		};
		\add_filter( 'render_block_activitypub/' . $name, $rebuild );

		$rendered = \apply_filters( 'render_block_activitypub/' . $name, '', array( 'blockName' => 'activitypub/' . $name ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core names this hook after the block.
		$output   = \do_shortcode( $rendered );

		\remove_filter( 'render_block_activitypub/' . $name, $rebuild );
		\remove_shortcode( 'activitypub_test_tag' );

		$this->assertStringContainsString( '&#091;activitypub_test_tag]', $output, 'The shortcode stays as text.' );
		$this->assertSame( \html_entity_decode( $html ), \html_entity_decode( $output ), 'The text a browser shows is the same.' );
	}

	/**
	 * Data provider for the blocks that list accounts of other servers.
	 *
	 * @return array[]
	 */
	public function actor_list_block_provider() {
		return array(
			'followers' => array( 'followers' ),
			'following' => array( 'following' ),
		);
	}

	/**
	 * Names of other servers' accounts in the Followers and Following blocks do not run local shortcodes.
	 *
	 * The blocks render their list on the server; core renders the content's shortcodes after it.
	 *
	 * @dataProvider actor_list_block_provider
	 * @covers ::render_actor_list
	 *
	 * @param string $endpoint The block, followers or following.
	 */
	public function test_actor_list_names_run_no_shortcode( $endpoint ) {
		\update_option( 'activitypub_actor_mode', ACTIVITYPUB_ACTOR_AND_BLOG_MODE );
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		\get_user_by( 'id', $user_id )->add_cap( 'activitypub' );

		$actor = array(
			'id'                => 'https://remote.example/users/fan',
			'type'              => 'Person',
			'url'               => 'https://remote.example/@fan',
			'inbox'             => 'https://remote.example/users/fan/inbox',
			'name'              => 'Fan [activitypub_test_tag]',
			'preferredUsername' => 'fan',
		);

		if ( 'followers' === $endpoint ) {
			$metadata = static function () use ( $actor ) {
				return $actor;
			};
			\add_filter( 'pre_get_remote_metadata_by_actor', $metadata );
			Followers::add( $user_id, $actor['id'] );
			\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata );
		} else {
			\add_post_meta( Remote_Actors::upsert( $actor ), Following::FOLLOWING_META_KEY, $user_id );
			\register_block_type_from_metadata( ACTIVITYPUB_PLUGIN_DIR . '/build/following' );
		}

		\add_shortcode( 'activitypub_test_tag', array( $this, 'shortcode_ran' ) );
		$output = \apply_filters( 'the_content', '<!-- wp:activitypub/' . $endpoint . ' {"selectedUser":"' . $user_id . '"} /-->' );
		\remove_shortcode( 'activitypub_test_tag' );

		if ( 'following' === $endpoint ) {
			\unregister_block_type( 'activitypub/following' );
		}

		$this->assertStringContainsString( 'Fan [activitypub_test_tag]', \html_entity_decode( $output ), 'The name is shown as text.' );
		$this->assertStringNotContainsString( 'shortcode ran', $output );
	}

	/**
	 * Names of other servers' accounts in the Reactions block do not run local shortcodes.
	 */
	public function test_reaction_names_run_no_shortcode() {
		$post_id = self::factory()->post->create();

		$metadata = static function () {
			return array(
				'name'              => 'Fan [activitypub_test_tag]',
				'preferredUsername' => 'fan',
				'id'                => 'https://remote.example/users/fan',
				'url'               => 'https://remote.example/@fan',
			);
		};
		\add_filter( 'pre_get_remote_metadata_by_actor', $metadata );
		\add_filter( 'pre_comment_approved', '__return_true' );
		Interactions::add_reaction(
			array(
				'type'   => 'Like',
				'actor'  => 'https://remote.example/users/fan',
				'object' => \get_permalink( $post_id ),
				'id'     => 'https://remote.example/activities/like/1',
			)
		);
		\remove_filter( 'pre_comment_approved', '__return_true' );
		\remove_filter( 'pre_get_remote_metadata_by_actor', $metadata );

		\add_shortcode( 'activitypub_test_tag', array( $this, 'shortcode_ran' ) );
		$output = \apply_filters( 'the_content', '<!-- wp:activitypub/reactions {"postId":' . $post_id . '} /-->' );
		\remove_shortcode( 'activitypub_test_tag' );

		$this->assertStringContainsString( 'Fan [activitypub_test_tag]', \html_entity_decode( $output ), 'The name is shown as text.' );
		$this->assertStringNotContainsString( 'shortcode ran', $output );
	}

	/**
	 * Data provider for the forms an actor's icon can take.
	 *
	 * @return array[]
	 */
	public function actor_icon_provider() {
		return array(
			'url'               => array( 'https://remote.example/a.png' ),
			'image'             => array(
				array(
					'type' => 'Image',
					'url'  => 'https://remote.example/a.png',
				),
			),
			'image with link'   => array(
				array(
					'type' => 'Image',
					'url'  => array(
						'type' => 'Link',
						'href' => 'https://remote.example/a.png',
					),
				),
			),
			'list of images'    => array(
				array(
					array(
						'type' => 'Image',
						'url'  => 'https://remote.example/a.png',
					),
					array(
						'type' => 'Image',
						'url'  => 'https://remote.example/b.png',
					),
				),
			),
			'image with a list' => array(
				array(
					'type' => 'Image',
					'url'  => array( 'https://remote.example/a.png', 'https://remote.example/b.png' ),
				),
			),
		);
	}

	/**
	 * The avatar of an account is rendered on the server whatever form its icon has.
	 *
	 * @dataProvider actor_icon_provider
	 * @covers ::render_actor_list
	 *
	 * @param mixed $icon The icon of the account.
	 */
	public function test_actor_list_renders_every_icon_form( $icon ) {
		\ob_start();
		Blocks::render_actor_list(
			array(
				'show_avatars' => true,
				'namespace'    => 'activitypub/followers',
				'items'        => array(
					array(
						'handle' => '@fan@remote.example',
						'icon'   => $icon,
						'name'   => 'Fan',
						'url'    => 'https://remote.example/@fan',
					),
				),
			)
		);
		$output = \ob_get_clean();

		$this->assertStringContainsString( 'src="https://remote.example/a.png"', $output );
	}

	/**
	 * Test shortcode callback that marks the output when it runs.
	 *
	 * @return string The marker.
	 */
	public function shortcode_ran() {
		return 'shortcode ran';
	}
}
