<?php
/**
 * Test the Embed class.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

use Activitypub\Embed;

/**
 * Test the Embed class.
 *
 * @coversDefaultClass \ActivityPub\Embed
 */
class Test_Embed extends \WP_UnitTestCase {
	/**
	 * Test the has_real_oembed method with a URL that has a real oEmbed.
	 *
	 * @covers ::has_real_oembed
	 */
	public function test_has_real_oembed_with_real_oembed() {
		// Define the filter function.
		$iframe_filter = function () {
			return '<iframe src="https://example.com/embed"></iframe>';
		};

		// Add our filter.
		add_filter( 'pre_oembed_result', $iframe_filter, 9, 1 );

		// Call the method.
		$result = Embed::has_real_oembed( 'https://example.com/post' );

		// Remove our filter.
		remove_filter( 'pre_oembed_result', $iframe_filter, 9 );

		$this->assertTrue( $result );
	}

	/**
	 * Test the has_real_oembed method with a URL that doesn't have a real oEmbed.
	 *
	 * @covers ::has_real_oembed
	 */
	public function test_has_real_oembed_without_real_oembed() {
		// Add our filter.
		add_filter( 'pre_oembed_result', '__return_false', 9, 1 );

		// Call the method.
		$result = Embed::has_real_oembed( 'https://example.com/post' );

		// Remove our filter.
		remove_filter( 'pre_oembed_result', '__return_false', 9 );

		$this->assertFalse( $result );
	}

	/**
	 * Test the maybe_use_activitypub_embed method when a result is already provided.
	 *
	 * @covers ::maybe_use_activitypub_embed
	 */
	public function test_maybe_use_activitypub_embed_with_result() {
		// Call the method with a non-null result.
		$result = Embed::maybe_use_activitypub_embed( '<iframe src="https://example.com/embed"></iframe>', 'https://example.com/post', array() );

		$this->assertEquals( '<iframe src="https://example.com/embed"></iframe>', $result );
	}

	/**
	 * Test the maybe_use_activitypub_embed method when no result is provided but a real oEmbed is found.
	 *
	 * @covers ::maybe_use_activitypub_embed
	 */
	public function test_maybe_use_activitypub_embed_with_real_oembed() {
		// Create a test double for Embed that returns true for has_real_oembed.
		$embed = $this->getMockBuilder( Embed::class )
			->setMethods( array( 'has_real_oembed' ) )
			->getMock();

		$embed->method( 'has_real_oembed' )
			->willReturn( true );

		// Call the method.
		$result = $embed::maybe_use_activitypub_embed( null, 'https://example.com/post', array() );

		$this->assertNull( $result );
	}

	/**
	 * Test the handle_filtered_oembed_result method when HTML is already provided.
	 *
	 * @covers ::handle_filtered_oembed_result
	 */
	public function test_handle_filtered_oembed_result_with_html() {
		// Call the method with HTML already provided.
		$result = Embed::handle_filtered_oembed_result( '<iframe src="https://example.com/embed"></iframe>', (object) array(), 'https://example.com/post' );

		$this->assertEquals( '<iframe src="https://example.com/embed"></iframe>', $result );
	}

	/**
	 * Test the handle_filtered_oembed_result method when the data type is not rich or video.
	 *
	 * @covers ::handle_filtered_oembed_result
	 */
	public function test_handle_filtered_oembed_result_with_non_rich_data() {
		// Call the method with a non-rich data type.
		$result = Embed::handle_filtered_oembed_result(
			'',
			(object) array(
				'type' => 'photo',
			),
			'https://example.com/post'
		);

		$this->assertEquals( '', $result );
	}

	/**
	 * Test the handle_filtered_oembed_result method when there's no HTML in the data.
	 *
	 * @covers ::handle_filtered_oembed_result
	 */
	public function test_handle_filtered_oembed_result_without_html() {
		// Call the method with no HTML in the data.
		$result = Embed::handle_filtered_oembed_result(
			'',
			(object) array(
				'type' => 'rich',
			),
			'https://example.com/post'
		);

		$this->assertEquals( '', $result );
	}

	/**
	 * Test the get_html_for_object method.
	 *
	 * @covers ::get_html_for_object
	 */
	public function test_get_html_for_object() {
		// Create a test object.
		$object = array(
			'id'         => 'https://example.com/post',
			'url'        => 'https://example.com/post',
			'content'    => 'This is a test post.',
			'attachment' => array(
				array(
					'type'      => 'Document',
					'url'       => 'https://example.com/image1.jpg',
					'mediaType' => 'image/jpeg',
				),
				array(
					'type'      => 'Image',
					'url'       => 'https://example.com/image2.jpg',
					'mediaType' => 'image/jpeg',
				),
			),
		);

		// Call the method.
		$result = Embed::get_html_for_object( $object );

		$this->assertStringContainsString( 'https://example.com/image1.jpg', $result );
		$this->assertStringContainsString( 'https://example.com/image2.jpg', $result );
	}

	/**
	 * Test get_html_for_object when author fetch returns WP_Error.
	 *
	 * This test ensures that the code handles WP_Error gracefully when fetching
	 * the author object fails, preventing fatal errors.
	 *
	 * @covers ::get_html_for_object
	 */
	public function test_get_html_for_object_with_author_fetch_error() {
		// Mock Http::get_remote_object to return WP_Error for the author URL.
		$filter = function ( $pre, $url_or_object ) {
			$url = \Activitypub\object_to_uri( $url_or_object );
			if ( 'https://example.com/author/1' === $url ) {
				return new \WP_Error( 'http_request_failed', 'Connection failed' );
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $filter, 10, 2 );

		// Create a test object without avatar_url but with author URL (attributedTo).
		$object = array(
			'id'           => 'https://example.com/post/1',
			'url'          => 'https://example.com/post/1',
			'content'      => 'Test content when author fetch fails.',
			'attributedTo' => 'https://example.com/author/1',
		);

		// This should not throw a fatal error even when author fetch fails.
		$result = Embed::get_html_for_object( $object );

		// The result should still contain the content.
		$this->assertStringContainsString( 'Test content when author fetch fails.', $result );
		// The author URL should be used as webfinger fallback.
		$this->assertStringContainsString( 'https://example.com/author/1', $result );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );
	}

	/**
	 * Test get_html_for_object when author fetch succeeds.
	 *
	 * This test ensures that author data (avatar, name, webfinger) is properly
	 * extracted when the remote author fetch succeeds.
	 *
	 * @covers ::get_html_for_object
	 */
	public function test_get_html_for_object_with_successful_author_fetch() {
		// Mock Http::get_remote_object to return author data.
		$filter = function ( $pre, $url_or_object ) {
			$url = \Activitypub\object_to_uri( $url_or_object );
			if ( 'https://example.com/author/2' === $url ) {
				return array(
					'id'                => 'https://example.com/author/2',
					'type'              => 'Person',
					'name'              => 'Test Author',
					'preferredUsername' => 'testauthor',
					'url'               => 'https://example.com/@testauthor',
					'icon'              => array(
						'type' => 'Image',
						'url'  => 'https://example.com/avatar.png',
					),
				);
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $filter, 10, 2 );

		// Create a test object without avatar_url but with author URL.
		$object = array(
			'id'           => 'https://example.com/post/2',
			'url'          => 'https://example.com/post/2',
			'content'      => 'Test content with successful author fetch.',
			'attributedTo' => 'https://example.com/author/2',
		);

		$result = Embed::get_html_for_object( $object );

		// Should contain the fetched author name.
		$this->assertStringContainsString( 'Test Author', $result );
		// Should contain the fetched avatar URL.
		$this->assertStringContainsString( 'https://example.com/avatar.png', $result );
		// Should contain the constructed webfinger.
		$this->assertStringContainsString( '@testauthor@example.com', $result );
		// Should still contain the content.
		$this->assertStringContainsString( 'Test content with successful author fetch.', $result );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );
	}

	/**
	 * A handle that the author's server supplies is shown with its leading "@", however it is written.
	 *
	 * @covers ::get_html_for_object
	 */
	public function test_get_html_for_object_shows_supplied_handle_with_at() {
		foreach ( array( 'testauthor@example.com', '@testauthor@example.com', 'acct:testauthor@example.com' ) as $webfinger ) {
			$filter = function () use ( $webfinger ) {
				return array(
					'id'        => 'https://example.com/author/3',
					'type'      => 'Person',
					'name'      => 'Test Author',
					'webfinger' => $webfinger,
				);
			};
			\add_filter( 'activitypub_pre_http_get_remote_object', $filter );

			$result = Embed::get_html_for_object(
				array(
					'id'           => 'https://example.com/post/3',
					'content'      => 'Test content.',
					'attributedTo' => 'https://example.com/author/3',
				)
			);

			\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );

			$this->assertStringContainsString( '>@testauthor@example.com<', $result, $webfinger );
		}
	}

	/**
	 * Test get_html_for_object with existing avatar URL (no author fetch needed).
	 *
	 * When the activity object already has an avatar URL, no author fetch should occur.
	 *
	 * @covers ::get_html_for_object
	 */
	public function test_get_html_for_object_with_existing_avatar() {
		$fetch_called = false;

		// Mock to track if fetch is called.
		$filter = function ( $pre ) use ( &$fetch_called ) {
			$fetch_called = true;
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $filter, 10, 2 );

		// Create a test object with avatar_url already set.
		$object = array(
			'id'           => 'https://example.com/post/3',
			'url'          => 'https://example.com/post/3',
			'content'      => 'Test content with existing avatar.',
			'attributedTo' => 'https://example.com/author/3',
			'icon'         => array(
				'url' => 'https://example.com/existing-avatar.png',
			),
		);

		$result = Embed::get_html_for_object( $object );

		// The avatar the object carries wins over the actor's.
		$this->assertStringContainsString( 'https://example.com/existing-avatar.png', $result );
		// The actor is still asked, because that is where the author's name comes from.
		$this->assertTrue( $fetch_called );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );
	}

	/**
	 * Test get_html_for_object when attributedTo is a non-string value.
	 *
	 * Per the ActivityStreams spec, `attributedTo` may be a string, an embedded
	 * actor object, or a list of references. When it arrives as an array it must
	 * be normalized to a URI before reaching the template, otherwise esc_url()
	 * fatals with "Argument #1 ($string) must be of type string, array given".
	 *
	 * @covers ::get_html_for_object
	 *
	 * @dataProvider data_attributed_to_non_string
	 *
	 * @param mixed  $attributed_to The attributedTo value to test.
	 * @param string $expected_url  The URI the author link should resolve to.
	 */
	public function test_get_html_for_object_with_non_string_attributed_to( $attributed_to, $expected_url ) {
		// Avoid any remote fetch for the author object.
		$filter = static function () {
			return new \WP_Error( 'http_request_failed', 'Connection failed' );
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $filter );

		$object = array(
			'id'           => 'https://example.com/post/5',
			'url'          => 'https://example.com/post/5',
			'content'      => 'Test content with non-string attributedTo.',
			'attributedTo' => $attributed_to,
		);

		// This should not throw a fatal error in esc_url().
		$result = Embed::get_html_for_object( $object );

		$this->assertStringContainsString( 'Test content with non-string attributedTo.', $result );
		$this->assertStringContainsString( $expected_url, $result );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );
	}

	/**
	 * Data provider for test_get_html_for_object_with_non_string_attributed_to.
	 *
	 * @return array[]
	 */
	public function data_attributed_to_non_string() {
		return array(
			'list of URIs'          => array(
				array( 'https://example.com/author/5' ),
				'https://example.com/author/5',
			),
			'embedded actor object' => array(
				array(
					'type' => 'Person',
					'id'   => 'https://example.com/author/6',
					'name' => 'Embedded Author',
				),
				'https://example.com/author/6',
			),
		);
	}

	/**
	 * Test get_html_for_object when a fetched author's icon URL is a non-string value.
	 *
	 * The remote author object is untrusted input too: its `icon.url` may be a Link
	 * object or a list. It must be normalized before reaching esc_url() in the template.
	 *
	 * @covers ::get_html_for_object
	 */
	public function test_get_html_for_object_with_non_string_author_icon_url() {
		// Mock the author fetch to return an icon whose URL is a Link object rather than a string.
		$filter = static function ( $pre, $url_or_object ) {
			$url = \Activitypub\object_to_uri( $url_or_object );
			if ( 'https://example.com/author/7' === $url ) {
				return array(
					'id'   => 'https://example.com/author/7',
					'type' => 'Person',
					'name' => 'Author With Link Icon',
					'icon' => array(
						'type' => 'Image',
						'url'  => array(
							'type' => 'Link',
							'href' => 'https://example.com/avatar7.png',
						),
					),
				);
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $filter, 10, 2 );

		$object = array(
			'id'           => 'https://example.com/post/7',
			'url'          => 'https://example.com/post/7',
			'content'      => 'Test content with non-string author icon URL.',
			'attributedTo' => 'https://example.com/author/7',
		);

		// This should not throw a fatal error in esc_url().
		$result = Embed::get_html_for_object( $object );

		$this->assertStringContainsString( 'Test content with non-string author icon URL.', $result );
		$this->assertStringContainsString( 'https://example.com/avatar7.png', $result );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );
	}

	/**
	 * Test get_html_for_object webfinger fallback when author has no preferredUsername.
	 *
	 * @covers ::get_html_for_object
	 */
	public function test_get_html_for_object_webfinger_fallback() {
		// Mock Http::get_remote_object to return author without preferredUsername.
		$filter = function ( $pre, $url_or_object ) {
			$url = \Activitypub\object_to_uri( $url_or_object );
			if ( 'https://example.com/author/4' === $url ) {
				return array(
					'id'   => 'https://example.com/author/4',
					'type' => 'Person',
					'name' => 'Author Without Username',
					'icon' => array(
						'type' => 'Image',
						'url'  => 'https://example.com/avatar4.png',
					),
					// No preferredUsername or url - webfinger should fallback.
				);
			}
			return $pre;
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $filter, 10, 2 );

		$object = array(
			'id'           => 'https://example.com/post/4',
			'url'          => 'https://example.com/post/4',
			'content'      => 'Test webfinger fallback.',
			'attributedTo' => 'https://example.com/author/4',
		);

		$result = Embed::get_html_for_object( $object );

		// Should contain the content.
		$this->assertStringContainsString( 'Test webfinger fallback.', $result );
		// Should fallback to author_url for webfinger.
		$this->assertStringContainsString( 'https://example.com/author/4', $result );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );
	}

	/**
	 * Values of the wrong type in a remote object and its author are left out of the card.
	 *
	 * @covers ::get_html_for_object
	 */
	public function test_get_html_for_object_ignores_values_of_wrong_type() {
		$author = static function () {
			return array(
				'id'                => 'https://example.com/author/types',
				'name'              => array( 'x' ),
				'preferredUsername' => array( 'x' ),
				'webfinger'         => array( 'x' ),
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $author );

		$result = Embed::get_html_for_object(
			array(
				'id'           => 'https://example.com/post/types',
				'type'         => 'Note',
				'attributedTo' => 'https://example.com/author/types',
				'name'         => array( 'x' ),
				'content'      => 'Text of the post.',
				'published'    => array( 'x' ),
				'attachment'   => array(
					'not an attachment',
					array(
						'mediaType' => array( 'x' ),
						'url'       => 'https://example.com/a.png',
					),
					array(
						'type' => 'Image',
						'url'  => array( 'x' ),
					),
				),
			)
		);

		\remove_filter( 'activitypub_pre_http_get_remote_object', $author );

		$this->assertStringContainsString( 'Text of the post.', $result );
		$this->assertStringContainsString( 'https://example.com/author/types', $result );
	}

	/**
	 * Data provider for the forms a bracket from another server arrives in.
	 *
	 * @return array[]
	 */
	public function shortcode_text_provider() {
		return array(
			'bracket' => array( '[activitypub_test_tag]' ),
			'entity'  => array( '&#91;activitypub_test_tag&#93;' ),
		);
	}

	/**
	 * Text from other servers in the card does not run local shortcodes.
	 *
	 * The text stays text however often the shortcodes of the content run.
	 *
	 * @covers ::get_html_for_object
	 *
	 * @dataProvider shortcode_text_provider
	 *
	 * @param string $text The text from the other server.
	 */
	public function test_get_html_for_object_runs_no_shortcode( $text ) {
		$runs = 0;
		\add_shortcode(
			'activitypub_test_tag',
			static function () use ( &$runs ) {
				++$runs;

				return '';
			}
		);
		$author = static function () use ( $text ) {
			return array(
				'id'   => 'https://remote.example/users/bob',
				'name' => $text,
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $author );

		$card = Embed::get_html_for_object(
			array(
				'id'           => 'https://remote.example/notes/1',
				'type'         => 'Note',
				'attributedTo' => 'https://remote.example/users/bob',
				'name'         => $text,
				'content'      => $text,
				'attachment'   => array(
					array(
						'type' => 'Image',
						'url'  => 'https://remote.example/a.png',
						'name' => $text,
					),
				),
			)
		);

		\remove_filter( 'activitypub_pre_http_get_remote_object', $author );

		// The card as the output of a shortcode, with the shortcodes of the content run twice.
		\add_shortcode(
			'activitypub_card_tag',
			static function () use ( $card ) {
				return $card;
			}
		);
		$output = \do_shortcode( \do_shortcode( '[activitypub_card_tag]' ) );

		\remove_shortcode( 'activitypub_test_tag' );
		\remove_shortcode( 'activitypub_card_tag' );

		$this->assertSame( 0, $runs );
		$this->assertSame( 4, \substr_count( \html_entity_decode( $output ), '[activitypub_test_tag]' ), 'The name, the title, the content and the image description show the text.' );
	}

	/**
	 * Data provider for the root elements the card had in released versions.
	 *
	 * @return array[]
	 */
	public function card_root_provider() {
		return array(
			'5.7.0 to 9.3.1' => array( '<div class="activitypub-embed u-in-reply-to h-cite">' ),
			'since 9.4.0'    => array( '<div class="activitypub-embed">' ),
		);
	}

	/**
	 * A card that core stored earlier is encoded when core reads it, other embeds are left alone.
	 *
	 * @covers ::encode_embed_html
	 *
	 * @dataProvider card_root_provider
	 *
	 * @param string $root The root element of the card.
	 */
	public function test_encode_embed_html( $root ) {
		$card  = $root . '<h2 class="p-name">[activitypub_test_tag]</h2></div>';
		$other = '<iframe class="activitypub-embed-frame" src="https://video.example/activitypub-embed?list[]=1"></iframe>';

		$this->assertSame(
			$root . '<h2 class="p-name">&#091;activitypub_test_tag]</h2></div>',
			\apply_filters( 'embed_oembed_html', $card, 'https://remote.example/notes/1', array(), 0 )
		);
		$this->assertSame( $other, \apply_filters( 'embed_oembed_html', $other, 'https://video.example/1', array(), 0 ) );
		$this->assertFalse( Embed::encode_embed_html( false ) );
	}

	/**
	 * The check of the editor returns the id of the post, also for a link that another server answered.
	 *
	 * @covers ::oembed_fediverse_fallback
	 */
	public function test_oembed_fediverse_fallback_returns_the_object_id() {
		$link = 'https://a.example/@user@b.example/123';
		$id   = 'https://b.example/users/user/statuses/456';

		$filter = static function ( $pre, $url ) use ( $link, $id ) {
			if ( $link !== $url ) {
				return new \WP_Error( 'test', 'not found' );
			}

			return array(
				'id'      => $id,
				'type'    => 'Note',
				'content' => 'Hello',
			);
		};
		\add_filter( 'activitypub_pre_http_get_remote_object', $filter, 10, 2 );

		$request = new \WP_REST_Request( 'GET', '/oembed/1.0/proxy' );
		$request->set_param( 'url', $link );
		$request->set_param( 'activitypub', true );

		// The other server has an oEmbed answer of its own.
		$oembed   = (object) array(
			'provider_name' => 'Mastodon',
			'html'          => '<iframe src="https://a.example/embed"></iframe>',
		);
		$response = Embed::oembed_fediverse_fallback( $oembed, array(), $request );
		$this->assertSame( $id, $response->activitypub_id );

		// It has none, so the card is built from the object.
		$response = Embed::oembed_fediverse_fallback( new \WP_Error( 'oembed_invalid_url', 'Not Found' ), array(), $request );
		$this->assertSame( $id, $response->get_data()->activitypub_id );

		\remove_filter( 'activitypub_pre_http_get_remote_object', $filter );
	}

	/**
	 * Data provider for the ways an author embeds a post from another server.
	 *
	 * @return array[]
	 */
	public function embed_content_provider() {
		$url = 'https://remote.example/notes/1';

		return array(
			'embed shortcode'     => array( "[embed]{$url}[/embed]" ),
			'URL on its own line' => array( "Before\n\n{$url}\n\nAfter" ),
			'Embed block'         => array( "<!-- wp:embed {\"url\":\"{$url}\"} -->\n<figure class=\"wp-block-embed\"><div class=\"wp-block-embed__wrapper\">\n{$url}\n</div></figure>\n<!-- /wp:embed -->" ),
		);
	}

	/**
	 * An embedded post from another server runs no shortcode, when it is fetched and when core reads it from its cache.
	 *
	 * @covers ::get_html_for_object
	 * @covers ::maybe_use_activitypub_embed
	 *
	 * @dataProvider embed_content_provider
	 *
	 * @param string $content The content of the local post.
	 */
	public function test_embedded_post_runs_no_shortcode( $content ) {
		$runs = 0;
		\add_shortcode(
			'activitypub_test_tag',
			static function () use ( &$runs ) {
				++$runs;

				return '';
			}
		);
		$remote  = static function ( $pre, $url ) {
			if ( 'https://remote.example/users/bob' === $url ) {
				return array(
					'id'   => $url,
					'type' => 'Person',
					'name' => 'Bob [activitypub_test_tag]',
				);
			}

			return array(
				'id'           => 'https://remote.example/notes/1',
				'type'         => 'Note',
				'attributedTo' => 'https://remote.example/users/bob',
				'name'         => 'Title [activitypub_test_tag]',
				'content'      => 'Content [activitypub_test_tag]',
			);
		};
		$post_id = self::factory()->post->create( array( 'post_content' => $content ) );

		$GLOBALS['post'] = \get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		\setup_postdata( $GLOBALS['post'] );

		\add_filter( 'activitypub_pre_http_get_remote_object', $remote, 10, 2 );
		$fetched = \apply_filters( 'the_content', \get_post( $post_id )->post_content );
		\remove_filter( 'activitypub_pre_http_get_remote_object', $remote );

		// The other server is not asked again: the card comes from core's cache.
		$cached = \apply_filters( 'the_content', \get_post( $post_id )->post_content );

		\wp_reset_postdata();
		\remove_shortcode( 'activitypub_test_tag' );

		$this->assertSame( 0, $runs );

		foreach ( array( $fetched, $cached ) as $output ) {
			$this->assertStringContainsString( 'Bob &#091;activitypub_test_tag]', $output );
			$this->assertStringContainsString( 'Title &#091;activitypub_test_tag]', $output );
			$this->assertStringContainsString( 'Content &#091;activitypub_test_tag]', $output );
		}
	}

	/**
	 * A card that core cached for a post before the update runs no shortcode when the post is shown.
	 *
	 * @covers ::encode_embed_html
	 *
	 * @dataProvider card_root_provider
	 *
	 * @param string $root The root element of the card.
	 */
	public function test_cached_card_runs_no_shortcode( $root ) {
		$runs = 0;
		\add_shortcode(
			'activitypub_test_tag',
			static function () use ( &$runs ) {
				++$runs;

				return '';
			}
		);
		$post_id = self::factory()->post->create( array( 'post_content' => '[embed]https://remote.example/notes/1[/embed]' ) );

		$GLOBALS['post'] = \get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		\setup_postdata( $GLOBALS['post'] );

		// Core stores the card as it was returned at the time.
		$stored = static function () use ( $root ) {
			return $root . '<h2 class="p-name">Bob [activitypub_test_tag]</h2><p>&#91;activitypub_test_tag]</p></div>';
		};
		\add_filter( 'pre_oembed_result', $stored, 5 );
		\apply_filters( 'the_content', \get_post( $post_id )->post_content );
		\remove_filter( 'pre_oembed_result', $stored, 5 );

		$cache = \implode( '', \array_merge( ...\array_values( \get_post_meta( $post_id ) ) ) );

		// Now the card comes from the cache.
		$output = \apply_filters( 'the_content', \get_post( $post_id )->post_content );

		\wp_reset_postdata();
		\remove_shortcode( 'activitypub_test_tag' );

		$this->assertStringContainsString( 'Bob [activitypub_test_tag]', $cache, 'Core cached the card with the bracket.' );
		$this->assertSame( 0, $runs );
		$this->assertStringContainsString( 'Bob &#091;activitypub_test_tag]', $output );
		$this->assertStringContainsString( '<p>&#091;activitypub_test_tag]</p>', $output );
	}
}
