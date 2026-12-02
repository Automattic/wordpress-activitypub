<?php
/**
 * Test file for Activitypub Emoji.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

use Activitypub\Emoji;

/**
 * Test class for Activitypub Emoji.
 *
 * @coversDefaultClass \Activitypub\Emoji
 */
class Test_Emoji extends \WP_UnitTestCase {

	/**
	 * Set up each test.
	 */
	public function set_up() {
		parent::set_up();

		// Mock emoji caching to return a local URL.
		\add_filter( 'activitypub_remote_media_url', array( $this, 'mock_emoji_cache' ), 10, 2 );
	}

	/**
	 * Tear down each test.
	 */
	public function tear_down() {
		\remove_filter( 'activitypub_remote_media_url', array( $this, 'mock_emoji_cache' ), 10 );

		parent::tear_down();
	}

	/**
	 * Mock emoji caching to return a local URL.
	 *
	 * @param string $url     The remote emoji URL.
	 * @param string $context The context.
	 *
	 * @return string Mocked local URL based on the remote URL.
	 */
	public function mock_emoji_cache( $url, $context ) {
		if ( 'emoji' !== $context ) {
			return $url;
		}

		// Only mock emoji URLs from example.com.
		if ( false === \strpos( $url, 'example.com' ) ) {
			return $url;
		}

		// Return a mock local URL that preserves the filename.
		$filename = \basename( $url );
		return 'http://example.org/wp-content/uploads/activitypub/emoji/example.com/' . $filename;
	}

	/**
	 * Test wrapping multiple emoji in content.
	 *
	 * @covers ::wrap_in_content
	 */
	public function test_wrap_multiple_emoji() {
		$text = 'Hello :wave: world :earth:';

		$activity = array(
			'tag' => array(
				array(
					'type' => 'Emoji',
					'name' => ':wave:',
					'icon' => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/wave.png',
					),
				),
				array(
					'type' => 'Emoji',
					'name' => ':earth:',
					'icon' => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/earth.png',
					),
				),
			),
		);

		$result = Emoji::wrap_in_content( $text, $activity );

		// Verify blocks are added.
		$this->assertStringContainsString( '<!-- wp:activitypub/emoji', $result );
		$this->assertStringContainsString( 'wave.png', $result );
		$this->assertStringContainsString( 'earth.png', $result );
		$this->assertStringContainsString( ':wave:', $result );
		$this->assertStringContainsString( ':earth:', $result );

		// Count the blocks.
		$this->assertEquals( 2, substr_count( $result, '<!-- wp:activitypub/emoji' ) );
	}

	/**
	 * Test wrapping same emoji multiple times.
	 *
	 * @covers ::wrap_in_content
	 */
	public function test_wrap_same_emoji_multiple_times() {
		$text = ':kappa: I said :kappa: again';

		$activity = array(
			'tag' => array(
				array(
					'type' => 'Emoji',
					'name' => ':kappa:',
					'icon' => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/kappa.png',
					),
				),
			),
		);

		$result = Emoji::wrap_in_content( $text, $activity );

		// Verify all occurrences are wrapped.
		$this->assertEquals( 2, substr_count( $result, '<!-- wp:activitypub/emoji' ) );
	}

	/**
	 * Test emoji not in tags are not wrapped.
	 *
	 * @covers ::wrap_in_content
	 */
	public function test_unknown_emoji_not_wrapped() {
		$text = 'Hello :known: and :unknown:';

		$activity = array(
			'tag' => array(
				array(
					'type' => 'Emoji',
					'name' => ':known:',
					'icon' => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/known.png',
					),
				),
			),
		);

		$result = Emoji::wrap_in_content( $text, $activity );

		// Known emoji is wrapped.
		$this->assertStringContainsString( '<!-- wp:activitypub/emoji', $result );
		$this->assertStringContainsString( 'known.png', $result );

		// Unknown emoji remains as plain text.
		$this->assertStringContainsString( ':unknown:', $result );
		$this->assertEquals( 1, substr_count( $result, '<!-- wp:activitypub/emoji' ) );
	}

	/**
	 * Test replace_from_json works correctly.
	 *
	 * @covers ::replace_from_json
	 */
	public function test_replace_from_json() {
		$text = 'Hello :wave: world';

		$emoji_json = \wp_json_encode(
			array(
				array(
					'type' => 'Emoji',
					'name' => ':wave:',
					'icon' => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/wave.png',
					),
				),
			)
		);

		$result = Emoji::replace_from_json( $text, $emoji_json );

		$this->assertStringNotContainsString( ':wave:', $result );
		$this->assertStringContainsString( 'wave.png', $result );
		$this->assertStringContainsString( 'class="emoji"', $result );
	}

	/**
	 * Emoji tags with names that are not valid shortcodes.
	 *
	 * @return array Emoji tags with invalid names.
	 */
	private function get_invalid_emoji_tags() {
		$tags = array();
		foreach ( array( '" title="', ':wave<!-- note -->:', ':' . \str_repeat( 'a', 101 ) . ':' ) as $i => $name ) {
			$tags[] = array(
				'type' => 'Emoji',
				'name' => $name,
				'icon' => array(
					'type' => 'Image',
					'url'  => 'https://example.com/emoji/invalid' . $i . '.png',
				),
			);
		}

		return $tags;
	}

	/**
	 * Build emoji tags with valid names.
	 *
	 * @param int $count  The number of tags.
	 * @param int $length Optional. The length of the name prefix. Default 0.
	 *
	 * @return array The emoji tags.
	 */
	private function get_emoji_tags( $count, $length = 0 ) {
		$tags = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$tags[] = array(
				'type' => 'Emoji',
				'name' => ':' . \str_repeat( 'a', $length ) . 'emoji_' . $i . ':',
				'icon' => array(
					'type' => 'Image',
					'url'  => 'https://example.com/emoji/' . $i . '.png',
				),
			);
		}

		return $tags;
	}

	/**
	 * Test replace_from_json ignores names that are not valid shortcodes.
	 *
	 * @covers ::replace_from_json
	 */
	public function test_replace_from_json_ignores_invalid_names() {
		$tags   = \array_merge( $this->get_emoji_tags( 1 ), $this->get_invalid_emoji_tags() );
		$result = Emoji::replace_from_json( ':emoji_0: " title="', \wp_json_encode( $tags ) );

		$this->assertSame( Emoji::get_img_tag( 'http://example.org/wp-content/uploads/activitypub/emoji/example.com/0.png', 'emoji_0' ) . ' " title="', $result );
	}

	/**
	 * Test replace_from_json handles many long names, the pattern does not grow with them.
	 *
	 * @covers ::replace_from_json
	 */
	public function test_replace_from_json_with_many_long_names() {
		$tags   = $this->get_emoji_tags( 3000, 80 );
		$result = Emoji::replace_from_json( $tags[2000]['name'], \wp_json_encode( $tags ) );

		$this->assertSame( Emoji::get_img_tag( 'http://example.org/wp-content/uploads/activitypub/emoji/example.com/2000.png', \trim( $tags[2000]['name'], ':' ) ), $result );
	}

	/**
	 * Test wrap_in_content ignores a name that is not a valid shortcode.
	 *
	 * @covers ::wrap_in_content
	 */
	public function test_wrap_ignores_name_with_slash() {
		$activity = array(
			'tag' => array(
				array(
					'type' => 'Emoji',
					'name' => ':wave:',
					'icon' => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/wave.png',
					),
				),
				array(
					'type' => 'Emoji',
					'name' => 'activitypub/emoji',
					'icon' => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/block.png',
					),
				),
			),
		);

		$result = Emoji::wrap_in_content( 'Hello :wave:', $activity );

		$this->assertSame( 'Hello <!-- wp:activitypub/emoji {"url":"https://example.com/emoji/wave.png"} -->:wave:<!-- /wp:activitypub/emoji -->', $result );
	}

	/**
	 * Test wrap_in_content ignores names that are not valid shortcodes.
	 *
	 * @covers ::wrap_in_content
	 */
	public function test_wrap_ignores_invalid_names() {
		$tags   = \array_merge( $this->get_emoji_tags( 1 ), $this->get_invalid_emoji_tags() );
		$result = Emoji::wrap_in_content( 'Hello :emoji_0: " title="', array( 'tag' => $tags ) );

		$this->assertSame( 'Hello <!-- wp:activitypub/emoji {"url":"https://example.com/emoji/0.png"} -->:emoji_0:<!-- /wp:activitypub/emoji --> " title="', $result );
	}

	/**
	 * Test wrap_in_content handles many emoji, there is no limit.
	 *
	 * @covers ::wrap_in_content
	 */
	public function test_wrap_with_many_emoji() {
		$result = Emoji::wrap_in_content( ':emoji_0: :emoji_2000:', array( 'tag' => $this->get_emoji_tags( 3000 ) ) );

		$this->assertSame( '<!-- wp:activitypub/emoji {"url":"https://example.com/emoji/0.png"} -->:emoji_0:<!-- /wp:activitypub/emoji --> <!-- wp:activitypub/emoji {"url":"https://example.com/emoji/2000.png"} -->:emoji_2000:<!-- /wp:activitypub/emoji -->', $result );
	}

	/**
	 * Test replace_from_json only prepares emoji the text uses.
	 *
	 * @covers ::replace_from_json
	 */
	public function test_replace_from_json_skips_unused_emoji() {
		$count = 0;
		$track = static function ( $url, $context ) use ( &$count ) {
			if ( 'emoji' === $context ) {
				++$count;
			}
			return $url;
		};
		\add_filter( 'activitypub_remote_media_url', $track, 5, 2 );
		Emoji::replace_from_json( 'Alice :emoji_1:', \wp_json_encode( $this->get_emoji_tags( 50 ) ) );
		\remove_filter( 'activitypub_remote_media_url', $track, 5 );

		$this->assertSame( 1, $count );
	}

	/**
	 * A blobcat emoji tag for the colon tests.
	 *
	 * @return array The emoji tags.
	 */
	private function get_blobcat_tags() {
		return array(
			array(
				'type' => 'Emoji',
				'name' => ':blobcat:',
				'icon' => array(
					'type' => 'Image',
					'url'  => 'https://example.com/emoji/blobcat.png',
				),
			),
		);
	}

	/**
	 * The blobcat emoji img, as replace_from_json() writes it with the cached file.
	 *
	 * @return string The img tag.
	 */
	private function get_blobcat_img() {
		return Emoji::get_img_tag( 'http://example.org/wp-content/uploads/activitypub/emoji/example.com/blobcat.png', 'blobcat' );
	}

	/**
	 * The blobcat emoji block, as wrap_in_content() writes it.
	 *
	 * @return string The block.
	 */
	private function get_blobcat_block() {
		return '<!-- wp:activitypub/emoji {"url":"https://example.com/emoji/blobcat.png"} -->:blobcat:<!-- /wp:activitypub/emoji -->';
	}

	/**
	 * Texts with the blobcat shortcode, and whether it has a boundary on both sides.
	 *
	 * @return array[] The text and whether the shortcode is replaced.
	 */
	public function boundary_provider() {
		return array(
			'alone'                  => array( ':blobcat:', true ),
			'between words'          => array( 'Hi :blobcat: there', true ),
			'other case'             => array( 'Hi :Blobcat: there', true ),
			'in parentheses'         => array( '(:blobcat:)', true ),
			'before punctuation'     => array( ':blobcat:!', true ),
			'in a paragraph'         => array( '<p>:blobcat:</p>', true ),
			'after a line break'     => array( "Hi\n:blobcat:", true ),
			'twice with a space'     => array( ':blobcat: :blobcat:', true ),
			'after a digit'          => array( 'At 12:30:blobcat:', false ),
			'after a letter'         => array( 'cat:blobcat:', false ),
			'after another code'     => array( ':aa:blobcat:', false ),
			'before a letter'        => array( ':blobcat:s', false ),
			'twice without a space'  => array( ':blobcat::blobcat:', false ),
			'after a unicode letter' => array( 'über:blobcat:', false ),
			'before a unicode digit' => array( ':blobcat:٣', false ),
			'missing colon'          => array( ':blobcat', false ),
		);
	}

	/**
	 * Test replace_from_json only replaces a shortcode with a boundary on both sides.
	 *
	 * @dataProvider boundary_provider
	 * @covers ::replace_from_json
	 *
	 * @param string $text     The text.
	 * @param bool   $replaced Whether the shortcode is replaced.
	 */
	public function test_replace_from_json_needs_boundaries( $text, $replaced ) {
		$img      = $this->get_blobcat_img();
		$expected = $replaced ? \str_ireplace( ':blobcat:', $img, $text ) : $text;

		$this->assertSame( $expected, Emoji::replace_from_json( $text, \wp_json_encode( $this->get_blobcat_tags() ) ) );
	}

	/**
	 * Test wrap_in_content only wraps a shortcode with a boundary on both sides.
	 *
	 * @dataProvider boundary_provider
	 * @covers ::wrap_in_content
	 *
	 * @param string $text    The text.
	 * @param bool   $wrapped Whether the shortcode is wrapped.
	 */
	public function test_wrap_needs_boundaries( $text, $wrapped ) {
		$block    = $this->get_blobcat_block();
		$expected = $wrapped ? \str_ireplace( ':blobcat:', $block, $text ) : $text;

		$this->assertSame( $expected, Emoji::wrap_in_content( $text, array( 'tag' => $this->get_blobcat_tags() ) ) );
	}

	/**
	 * Texts with the blobcat shortcode inside and outside of markup, with `%s` where it is replaced.
	 *
	 * @return array[] The text and the expected result.
	 */
	public function markup_provider() {
		return array(
			'in an attribute'          => array( '<p><a title=":blobcat:">x</a></p>', '<p><a title=":blobcat:">x</a></p>' ),
			'in an unquoted attribute' => array( '<a title=:blobcat:>x</a>', '<a title=:blobcat:>x</a>' ),
			'in an HTML comment'       => array( '<!-- :blobcat: -->', '<!-- :blobcat: -->' ),
			'in an attribute and text' => array( '<a title=":blobcat:">:blobcat:</a>', '<a title=":blobcat:">%s</a>' ),
			'between tags'             => array( '<p>Hi</p>:blobcat:<p>there</p>', '<p>Hi</p>%s<p>there</p>' ),
		);
	}

	/**
	 * Test replace_from_json only replaces shortcodes outside of tags and HTML comments.
	 *
	 * @dataProvider markup_provider
	 * @covers ::replace_from_json
	 *
	 * @param string $text     The text.
	 * @param string $expected The expected result, `%s` for the replacement.
	 */
	public function test_replace_from_json_skips_markup( $text, $expected ) {
		$img = $this->get_blobcat_img();

		$this->assertSame( \str_replace( '%s', $img, $expected ), Emoji::replace_from_json( $text, \wp_json_encode( $this->get_blobcat_tags() ) ) );
	}

	/**
	 * Test wrap_in_content only wraps shortcodes outside of tags and HTML comments.
	 *
	 * @dataProvider markup_provider
	 * @covers ::wrap_in_content
	 *
	 * @param string $text     The text.
	 * @param string $expected The expected result, `%s` for the replacement.
	 */
	public function test_wrap_skips_markup( $text, $expected ) {
		$block = $this->get_blobcat_block();

		$this->assertSame( \str_replace( '%s', $block, $expected ), Emoji::wrap_in_content( $text, array( 'tag' => $this->get_blobcat_tags() ) ) );
	}

	/**
	 * Stored content with emoji blocks in markup, and the expected result.
	 *
	 * @return array[] The content and the expected result.
	 */
	public function stored_blocks_provider() {
		$block = $this->get_blobcat_block();

		return array(
			'in an attribute'       => array( '<p><a title="' . $block . '">x</a></p>', '<p><a title=":blobcat:">x</a></p>' ),
			'in an HTML comment'    => array( '<!-- a ' . $block . ' -->', '<!-- a :blobcat: -->' ),
			'in text'               => array( '<p>Hi ' . $block . '</p>', '<p>Hi ' . $block . '</p>' ),
			'in an attribute, text' => array( '<a title="' . $block . '">' . $block . '</a>', '<a title=":blobcat:">' . $block . '</a>' ),
			'no emoji block'        => array( '<p>Hi :blobcat:</p>', '<p>Hi :blobcat:</p>' ),
		);
	}

	/**
	 * Test remove_blocks_in_tags keeps emoji blocks only in text.
	 *
	 * @dataProvider stored_blocks_provider
	 * @covers ::remove_blocks_in_tags
	 *
	 * @param string $content  The stored content.
	 * @param string $expected The expected result.
	 */
	public function test_remove_blocks_in_tags( $content, $expected ) {
		$this->assertSame( $expected, Emoji::remove_blocks_in_tags( $content ) );
	}

	/**
	 * Test replace_from_json matches names case-insensitively.
	 *
	 * @covers ::replace_from_json
	 */
	public function test_replace_from_json_case_insensitive() {
		$emoji_json = \wp_json_encode(
			array(
				array(
					'type' => 'Emoji',
					'name' => ':blobcat:',
					'icon' => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/blobcat.png',
					),
				),
			)
		);

		$this->assertSame(
			'Alice ' . $this->get_blobcat_img(),
			Emoji::replace_from_json( 'Alice :Blobcat:', $emoji_json )
		);
	}

	/**
	 * Test prepare_actor_meta stores only emoji with valid names.
	 *
	 * @covers ::prepare_actor_meta
	 */
	public function test_prepare_actor_meta_drops_invalid_names() {
		$tags    = \array_merge( $this->get_emoji_tags( 1 ), $this->get_invalid_emoji_tags() );
		$decoded = \json_decode( Emoji::prepare_actor_meta( array( 'tag' => $tags ) )['_activitypub_emoji'], true );

		$this->assertCount( 1, $decoded );
		$this->assertSame( ':emoji_0:', $decoded[0]['name'] );
	}

	/**
	 * Test prepare_actor_meta extracts emoji tags.
	 *
	 * @covers ::prepare_actor_meta
	 */
	public function test_prepare_actor_meta() {
		$actor = array(
			'id'   => 'https://example.com/users/test',
			'name' => 'Test :emoji:',
			'tag'  => array(
				array(
					'type' => 'Emoji',
					'name' => ':emoji:',
					'icon' => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/emoji.png',
					),
				),
				array(
					'type' => 'Hashtag',
					'name' => '#test',
				),
			),
		);

		$result = Emoji::prepare_actor_meta( $actor );

		$this->assertArrayHasKey( '_activitypub_emoji', $result );

		$decoded = \json_decode( $result['_activitypub_emoji'], true );
		$this->assertCount( 1, $decoded );
		$this->assertEquals( 'Emoji', $decoded[0]['type'] );
		$this->assertEquals( ':emoji:', $decoded[0]['name'] );
	}

	/**
	 * Test prepare_actor_meta returns empty for actors without emoji.
	 *
	 * @covers ::prepare_actor_meta
	 */
	public function test_prepare_actor_meta_no_emoji() {
		$actor = array(
			'id'   => 'https://example.com/users/test',
			'name' => 'Test User',
		);

		$result = Emoji::prepare_actor_meta( $actor );

		$this->assertEmpty( $result );
	}

	/**
	 * Test wrap_in_content preserves updated timestamp in block attributes.
	 *
	 * @covers ::wrap_in_content
	 */
	public function test_wrap_preserves_updated_timestamp() {
		$text = 'Hello :wave:';

		$activity = array(
			'tag' => array(
				array(
					'type'    => 'Emoji',
					'name'    => ':wave:',
					'icon'    => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/wave.png',
					),
					'updated' => '2024-01-15T12:00:00Z',
				),
			),
		);

		$result = Emoji::wrap_in_content( $text, $activity );

		$this->assertStringContainsString( '"updated":"2024-01-15T12:00:00Z"', $result );
		$this->assertStringContainsString( '"url":', $result );
	}

	/**
	 * Test wrap_in_content omits updated when not present.
	 *
	 * @covers ::wrap_in_content
	 */
	public function test_wrap_omits_updated_when_absent() {
		$text = 'Hello :wave:';

		$activity = array(
			'tag' => array(
				array(
					'type' => 'Emoji',
					'name' => ':wave:',
					'icon' => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/wave.png',
					),
				),
			),
		);

		$result = Emoji::wrap_in_content( $text, $activity );

		$this->assertStringNotContainsString( 'updated', $result );
	}

	/**
	 * Test wrap_in_content discards invalid updated timestamps.
	 *
	 * @covers ::wrap_in_content
	 */
	public function test_wrap_discards_invalid_updated_timestamp() {
		$text = 'Hello :wave:';

		$activity = array(
			'tag' => array(
				array(
					'type'    => 'Emoji',
					'name'    => ':wave:',
					'icon'    => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/wave.png',
					),
					'updated' => 'not-a-date-' . str_repeat( 'x', 500 ),
				),
			),
		);

		$result = Emoji::wrap_in_content( $text, $activity );

		// Invalid timestamp should be discarded.
		$this->assertStringNotContainsString( 'updated', $result );
		// Emoji should still be wrapped.
		$this->assertStringContainsString( '<!-- wp:activitypub/emoji', $result );
	}

	/**
	 * Test emoji wrapping is case-insensitive.
	 *
	 * @covers ::wrap_in_content
	 */
	public function test_wrap_emoji_case_insensitive() {
		$text = ':vmastop: :KannaWave:';

		$activity = array(
			'tag' => array(
				array(
					'type' => 'Emoji',
					'name' => ':vmastop:',
					'icon' => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/vmastop.png',
					),
				),
				array(
					'type' => 'Emoji',
					'name' => ':kannawave:', // Lowercase in tag.
					'icon' => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/kannawave.png',
					),
				),
			),
		);

		$result = Emoji::wrap_in_content( $text, $activity );

		// Both should be wrapped despite case difference.
		$this->assertStringContainsString( 'vmastop.png', $result );
		$this->assertStringContainsString( 'kannawave.png', $result );
		$this->assertEquals( 2, substr_count( $result, '<!-- wp:activitypub/emoji' ) );
	}

	/**
	 * Test emoji names with preg_replace backreference characters are handled safely.
	 *
	 * @covers ::wrap_in_content
	 */
	public function test_wrap_emoji_with_backreference_characters() {
		$text = 'Hello :te$0st: world';

		$activity = array(
			'tag' => array(
				array(
					'type' => 'Emoji',
					'name' => ':te$0st:',
					'icon' => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/test.png',
					),
				),
			),
		);

		$result = Emoji::wrap_in_content( $text, $activity );

		// Not a valid shortcode: the text stays literal, not expanded as a backreference, and is not wrapped.
		$this->assertSame( $text, $result );
	}

	/**
	 * Test emoji names with backslash sequences are handled safely.
	 *
	 * @covers ::wrap_in_content
	 */
	public function test_wrap_emoji_with_backslash_sequences() {
		$text = 'Hello :te\\1st: world';

		$activity = array(
			'tag' => array(
				array(
					'type' => 'Emoji',
					'name' => ':te\\1st:',
					'icon' => array(
						'type' => 'Image',
						'url'  => 'https://example.com/emoji/test.png',
					),
				),
			),
		);

		$result = Emoji::wrap_in_content( $text, $activity );

		// Not a valid shortcode: the text stays literal, not treated as a backreference, and is not wrapped.
		$this->assertSame( $text, $result );
	}

	/**
	 * Test validate_emoji_src allows local emoji URLs by default.
	 *
	 * @covers ::validate_emoji_src
	 */
	public function test_validate_emoji_src_allows_local_urls() {
		$upload_dir = \wp_upload_dir();
		$local_url  = $upload_dir['baseurl'] . '/activitypub/emoji/example.com/test.png';

		$result = Emoji::validate_emoji_src( $local_url );

		$this->assertTrue( $result );
	}

	/**
	 * Test validate_emoji_src rejects remote URLs by default.
	 *
	 * @covers ::validate_emoji_src
	 */
	public function test_validate_emoji_src_rejects_remote_urls_by_default() {
		$remote_url = 'https://remote.example.com/emoji/test.png';

		$result = Emoji::validate_emoji_src( $remote_url );

		$this->assertFalse( $result );
	}

	/**
	 * Test validate_emoji_src respects activitypub_validate_emoji_src filter.
	 *
	 * @covers ::validate_emoji_src
	 */
	public function test_validate_emoji_src_respects_filter() {
		$remote_url = 'https://cdn.example.com/emoji/test.png';

		// By default, remote URL should be rejected.
		$this->assertFalse( Emoji::validate_emoji_src( $remote_url ) );

		// Add filter to allow CDN URLs.
		$allow_cdn = function ( $is_valid, $url ) {
			if ( \str_starts_with( $url, 'https://cdn.example.com/' ) ) {
				return true;
			}
			return $is_valid;
		};
		\add_filter( 'activitypub_validate_emoji_src', $allow_cdn, 10, 2 );

		// Now CDN URL should be allowed.
		$this->assertTrue( Emoji::validate_emoji_src( $remote_url ) );

		// Other remote URLs should still be rejected.
		$this->assertFalse( Emoji::validate_emoji_src( 'https://other.example.com/emoji/test.png' ) );

		\remove_filter( 'activitypub_validate_emoji_src', $allow_cdn );

		// After removing filter, CDN URL should be rejected again.
		$this->assertFalse( Emoji::validate_emoji_src( $remote_url ) );
	}

	/**
	 * Test prepare_actor_meta keeps `updated` only when it is a date.
	 *
	 * @covers ::prepare_actor_meta
	 */
	public function test_prepare_actor_meta_drops_updated_of_wrong_type() {
		$tags               = $this->get_emoji_tags( 3 );
		$tags[0]['updated'] = array( 'x' );
		$tags[1]['updated'] = 'not a date';
		$tags[2]['updated'] = '2026-01-01T00:00:00Z';

		$decoded = \json_decode( Emoji::prepare_actor_meta( array( 'tag' => $tags ) )['_activitypub_emoji'], true );

		$this->assertArrayNotHasKey( 'updated', $decoded[0] );
		$this->assertArrayNotHasKey( 'updated', $decoded[1] );
		$this->assertSame( '2026-01-01T00:00:00Z', $decoded[2]['updated'] );
	}
}
