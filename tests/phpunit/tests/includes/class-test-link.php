<?php
/**
 * Test file for Activitypub Link.
 *
 * @package Activitypub
 */

namespace Activitypub\Tests;

/**
 * Test class for Activitypub Link.
 *
 * @coversDefaultClass \Activitypub\Link
 */
class Test_Link extends \WP_UnitTestCase {
	use Equal_Html;

	/**
	 * Test the content.
	 *
	 * @dataProvider the_content_provider
	 * @covers ::the_content
	 *
	 * @param string $content The content.
	 *  @param string $content_with_hashtag The content with hashtag.
	 */
	public function test_the_content( $content, $content_with_hashtag ) {
		$content = \Activitypub\Link::the_content( $content );

		$this->assertEquals( $content_with_hashtag, $content );
	}

	/**
	 * The content provider.
	 *
	 * @return array[] The content.
	 */
	public function the_content_provider() {
		$code     = '<code>text with some https://test.de and <a> tag inside</code>';
		$style    = <<<'ENDSTYLE'
<style type="text/css">
<![CDATA[
color: #ccc;
]]>
</style>
ENDSTYLE;
		$pre      = <<<'ENDPRE'
<pre>
Please don't https://test.de
  this.
</pre>
ENDPRE;
		$textarea = '<textarea name="test" rows="20">color: #ccc</textarea>';
		$a_href   = '<a href="https://test.de">Text</a>';
		return array(
			array( 'https://wordpress.org/plugins/activitypub/', '<a href="https://wordpress.org/plugins/activitypub/" target="_blank" rel="nofollow noopener noreferrer" translate="no"><span class="invisible">https://</span><span class="ellipsis">wordpress.org/plugins/activity</span><span class="invisible">pub/</span></a>' ),
			array( 'http://wordpress.org/', '<a href="http://wordpress.org/" target="_blank" rel="nofollow noopener noreferrer" translate="no"><span class="invisible">http://</span><span class="">wordpress.org/</span><span class="invisible"></span></a>' ),
			array( 'https://test.org/?get=täst', '<a href="https://test.org/?get=täst" target="_blank" rel="nofollow noopener noreferrer" translate="no"><span class="invisible">https://</span><span class="">test.org/?get=täst</span><span class="invisible"></span></a>' ),
			array( 'https://täst.org/', '<a href="https://täst.org/" target="_blank" rel="nofollow noopener noreferrer" translate="no"><span class="invisible">https://</span><span class="">täst.org/</span><span class="invisible"></span></a>' ),
			array( 'https://wordpress.org/index.html', '<a href="https://wordpress.org/index.html" target="_blank" rel="nofollow noopener noreferrer" translate="no"><span class="invisible">https://</span><span class="">wordpress.org/index.html</span><span class="invisible"></span></a>' ),
			array( 'ftp://test.de/', 'ftp://test.de/' ),
			array( 'hello https://www.test.de world https://wordpress.org/ test', 'hello <a href="https://www.test.de" target="_blank" rel="nofollow noopener noreferrer" translate="no"><span class="invisible">https://www.</span><span class="">test.de</span><span class="invisible"></span></a> world <a href="https://wordpress.org/" target="_blank" rel="nofollow noopener noreferrer" translate="no"><span class="invisible">https://</span><span class="">wordpress.org/</span><span class="invisible"></span></a> test' ),
			array( 'hello https://www.test.de test', 'hello <a href="https://www.test.de" target="_blank" rel="nofollow noopener noreferrer" translate="no"><span class="invisible">https://www.</span><span class="">test.de</span><span class="invisible"></span></a> test' ),
			array( 'hello www.test.de test', 'hello <a href="https://www.test.de" target="_blank" rel="nofollow noopener noreferrer" translate="no"><span class="invisible">https://www.</span><span class="">test.de</span><span class="invisible"></span></a> test' ),
			array( 'hello https://test:test@test.de test', 'hello <a href="https://test:test@test.de" target="_blank" rel="nofollow noopener noreferrer" translate="no"><span class="invisible">https://test:test@</span><span class="">test.de</span><span class="invisible"></span></a> test' ),
			array( 'wwwfoocom', 'wwwfoocom' ),
			array( 'www.foo.com', '<a href="https://www.foo.com" target="_blank" rel="nofollow noopener noreferrer" translate="no"><span class="invisible">https://www.</span><span class="">foo.com</span><span class="invisible"></span></a>' ),
			array( $code, $code ),
			array( $style, $style ),
			array( $textarea, $textarea ),
			array( $pre, $pre ),
			array( $a_href, $a_href ),
		);
	}

	/**
	 * A link goes to the whole URL and shows its text.
	 *
	 * @dataProvider whole_url_provider
	 * @covers ::the_content
	 * @covers ::replace_with_links
	 *
	 * @param string $content  The content.
	 * @param string $url      The URL the link goes to.
	 * @param string $display  The visible part of the link.
	 * @param string $after    The text after the link.
	 */
	public function test_links_the_whole_url( $content, $url, $display, $after ) {
		$content = \Activitypub\Link::the_content( $content );

		$this->assertStringContainsString( 'href="' . $url . '"', $content );
		$this->assertMatchesRegularExpression( '#<span class="(ellipsis)?">' . \preg_quote( $display, '#' ) . '</span>#', $content );
		$this->assertStringEndsWith( '</a>' . $after, $content );
	}

	/**
	 * URLs that end in letters outside of ASCII or in parentheses.
	 *
	 * @return array[] The content, the URL, the visible part of the link and the text after it.
	 */
	public function whole_url_provider() {
		return array(
			'ends in Japanese'                   => array( '見て https://ja.wikipedia.org/wiki/日本', 'https://ja.wikipedia.org/wiki/日本', 'ja.wikipedia.org/wiki/日本', '' ),
			'ends in Cyrillic'                   => array( 'https://ru.wikipedia.org/wiki/Заглавная_страница.', 'https://ru.wikipedia.org/wiki/Заглавная_страница', 'ru.wikipedia.org/wiki/Заглавна', '.' ),
			'ends in a combining mark'           => array( 'https://hi.wikipedia.org/wiki/हिन्दी text', 'https://hi.wikipedia.org/wiki/हिन्दी', 'hi.wikipedia.org/wiki/हिन्दी', ' text' ),
			'shortened inside of a character'    => array( 'https://de.example.org/seite/über-Österreich', 'https://de.example.org/seite/über-Österreich', 'de.example.org/seite/über-Öste', '' ),
			'followed by a full stop and text'   => array( 'https://example.com/page。次の文', 'https://example.com/page', 'example.com/page', '。次の文' ),
			'followed by full-width parentheses' => array( 'https://example.com/x（注）', 'https://example.com/x', 'example.com/x', '（注）' ),
			'in full-width parentheses'          => array( '（https://example.com/x）', 'https://example.com/x', 'example.com/x', '）' ),
			'followed by a quotation'            => array( 'https://example.com/x「注」', 'https://example.com/x', 'example.com/x', '「注」' ),
			'in a quotation'                     => array( '「https://example.com/x」', 'https://example.com/x', 'example.com/x', '」' ),
			'followed by a full-width comma'     => array( 'https://example.com/x，次の文', 'https://example.com/x', 'example.com/x', '，次の文' ),
			'followed by lenticular brackets'    => array( 'https://example.com/x【注】', 'https://example.com/x', 'example.com/x', '【注】' ),
			'followed by an ellipsis'            => array( 'https://example.com/x…и', 'https://example.com/x', 'example.com/x', '…и' ),
			'with an apostrophe'                 => array( 'https://example.com/L’Équipe', 'https://example.com/L’Équipe', 'example.com/L’Équipe', '' ),
			'with an en dash'                    => array( 'https://example.com/A–B', 'https://example.com/A–B', 'example.com/A–B', '' ),
			'with a middle dot'                  => array( 'https://example.com/Col·legi', 'https://example.com/Col·legi', 'example.com/Col·legi', '' ),
			'with a katakana middle dot'         => array( 'https://example.com/ジョン・レノン', 'https://example.com/ジョン・レノン', 'example.com/ジョン・レノン', '' ),
			'ends in parentheses'                => array( 'https://en.wikipedia.org/wiki/Mercury_(planet), text', 'https://en.wikipedia.org/wiki/Mercury_(planet)', 'en.wikipedia.org/wiki/Mercury_', ', text' ),
			'ends in parentheses in parentheses' => array( '(https://en.wikipedia.org/wiki/Mercury_(planet))', 'https://en.wikipedia.org/wiki/Mercury_(planet)', 'en.wikipedia.org/wiki/Mercury_', ')' ),
			'ends in nested parentheses'         => array( 'https://example.com/Foo_(bar_(baz)), text', 'https://example.com/Foo_(bar_(baz))', 'example.com/Foo_(bar_(baz))', ', text' ),
			'nested parentheses in parentheses'  => array( '(https://example.com/Foo_(bar_(baz)))', 'https://example.com/Foo_(bar_(baz))', 'example.com/Foo_(bar_(baz))', ')' ),
			'full-width text in parentheses'     => array( 'https://example.com/x(注。次)', 'https://example.com/x(注', 'example.com/x(注', '。次)' ),
			'in parentheses'                     => array( '(https://example.com/page)', 'https://example.com/page', 'example.com/page', ')' ),
		);
	}

	/**
	 * URLs are linked in content with invalid UTF-8, too.
	 *
	 * @covers ::the_content
	 */
	public function test_links_urls_in_invalid_utf8() {
		$this->assertStringContainsString( 'href="https://example.com/page"', \Activitypub\Link::the_content( "\xC3\x28 https://example.com/page" ) );
	}

	/**
	 * Excerpts on the website do not link URLs, like the post does not, as before.
	 *
	 * @covers ::the_content
	 */
	public function test_excerpt_keeps_url_as_text() {
		$post = $this->create_url_post();

		$this->assertSame( 'see https://example.com/page test', \get_the_excerpt( $post ) );
	}

	/**
	 * The summary of a post keeps URLs as text, the content links them, as before.
	 *
	 * @covers ::filter_activity_object
	 */
	public function test_post_summary_keeps_url_as_text() {
		$object = \Activitypub\Transformer\Factory::get_transformer( $this->create_url_post() )->to_object()->to_array();

		$this->assertSame( 'see https://example.com/page test', $object['summary'] );
		$this->assert_equal_html( '<p>see <a href="https://example.com/page" target="_blank" rel="nofollow noopener noreferrer" translate="no"><span class="invisible">https://</span><span class="">example.com/page</span><span class="invisible"></span></a> test</p>', $object['content'] );
	}

	/**
	 * Create a post with a URL in its text.
	 *
	 * @return \WP_Post The post.
	 */
	private function create_url_post() {
		return \get_post(
			self::factory()->post->create(
				array(
					'post_author'  => self::factory()->user->create( array( 'role' => 'author' ) ),
					'post_title'   => 'Title',
					'post_excerpt' => '',
					'post_content' => 'see https://example.com/page test',
				)
			)
		);
	}

	/**
	 * The language maps get the same URL links as `summary` and `content`.
	 *
	 * @covers ::filter_activity_object
	 */
	public function test_filter_activity_object_links_language_maps() {
		$fields = array(
			'summary'    => 'see https://example.com/page',
			'summaryMap' => array(
				'en' => 'see https://example.com/page',
				'de' => 'siehe https://example.com/page',
			),
			'content'    => '<p>see https://example.com/page</p>',
			'contentMap' => array(
				'en' => '<p>see https://example.com/page</p>',
				'de' => '<p>siehe https://example.com/page</p>',
			),
		);

		$actor = \Activitypub\Link::filter_activity_object( \array_merge( array( 'type' => 'Person' ), $fields ) );

		$this->assertSame( $actor['summary'], $actor['summaryMap']['en'] );
		$this->assertSame( $actor['content'], $actor['contentMap']['en'] );
		$this->assertStringContainsString( 'href="https://example.com/page"', $actor['summaryMap']['de'] );
		$this->assertStringContainsString( 'href="https://example.com/page"', $actor['contentMap']['de'] );

		// The summary of a post stays plain text, in every language.
		$note = \Activitypub\Link::filter_activity_object( \array_merge( array( 'type' => 'Note' ), $fields ) );

		$this->assertSame( $fields['summaryMap'], $note['summaryMap'] );
		$this->assertSame( $note['content'], $note['contentMap']['en'] );
	}
}
